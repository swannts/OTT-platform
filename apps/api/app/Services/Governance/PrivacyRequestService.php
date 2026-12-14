<?php

namespace App\Services\Governance;

use App\Models\Setting;
use App\Models\User;
use App\Services\Analytics\AnalyticsProcessingLease;
use App\Services\Cache\SubscriptionEntitlementCache;
use App\Support\Rbac\AdminAuditLogger;
use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class PrivacyRequestService
{
    public function forCustomer(User $customer): array
    {
        return DB::table('admin_privacy_requests')->where('user_id', $customer->getKey())
            ->latest()->limit(50)->get(['id', 'request_type', 'status', 'customer_note', 'created_at', 'updated_at', 'resolution_summary'])
            ->map(fn ($request): array => (array) $request)->all();
    }

    public function create(User $customer, string $type, ?string $note): object
    {
        return DB::transaction(function () use ($customer, $type, $note): object {
            $lockedCustomer = User::query()->lockForUpdate()->findOrFail($customer->getKey());
            if (! $lockedCustomer->email_verified_at) {
                throw ValidationException::withMessages(['email' => 'Verify your account email before submitting a privacy request.']);
            }

            $activeKey = hash('sha256', 'privacy-request:'.$lockedCustomer->getKey());
            if (DB::table('admin_privacy_requests')->where('active_key', $activeKey)->exists()) {
                throw ValidationException::withMessages(['request' => 'You already have an open privacy request.']);
            }

            $id = (string) Str::uuid7();
            DB::table('admin_privacy_requests')->insert([
                'id' => $id, 'user_id' => $lockedCustomer->getKey(), 'request_type' => $type,
                'status' => 'received', 'customer_note' => $note, 'identity_verified_at' => now('UTC'),
                'active_key' => $activeKey, 'created_at' => now('UTC'), 'updated_at' => now('UTC'),
            ]);
            $this->event($id, null, 'customer', 'submitted', null, 'received', null);

            return DB::table('admin_privacy_requests')->where('id', $id)->first();
        });
    }

    public function queue(array $filters): LengthAwarePaginator
    {
        return DB::table('admin_privacy_requests as requests')
            ->join('users', 'users.id', '=', 'requests.user_id')
            ->select(['requests.*', 'users.first_name', 'users.last_name', 'users.email'])
            ->when($filters['status'] ?? null, fn ($query, $status) => $query->where('requests.status', $status))
            ->when($filters['request_type'] ?? null, fn ($query, $type) => $query->where('requests.request_type', $type))
            ->when($filters['search'] ?? null, function ($query, string $search): void {
                $query->where(function ($match) use ($search): void {
                    $match->where('requests.id', $search)->orWhere('users.email', $search);
                });
            })
            ->orderBy('requests.created_at')->paginate(min(max((int) ($filters['per_page'] ?? 25), 1), 100));
    }

    public function show(string $id): array
    {
        $request = DB::table('admin_privacy_requests as requests')
            ->join('users', 'users.id', '=', 'requests.user_id')
            ->where('requests.id', $id)
            ->select(['requests.*', 'users.first_name', 'users.last_name', 'users.email'])->first();
        abort_if(! $request, 404);

        return ['request' => (array) $request, 'events' => DB::table('admin_privacy_request_events')->where('request_id', $id)->orderBy('created_at')->get()->all()];
    }

    public function startReview(User $actor, string $id, AdminAuditLogger $audit): object
    {
        return $this->transition($actor, $id, 'received', 'in_review', function (object $request) use ($actor): array {
            return ['review_owner_id' => $actor->getKey(), 'review_started_at' => now('UTC')];
        }, 'review_started', null, $audit);
    }

    public function decide(User $actor, string $id, string $decision, string $note, AdminAuditLogger $audit): object
    {
        $target = $decision === 'approve' ? 'approved' : 'rejected';
        return $this->transition($actor, $id, 'in_review', $target, function (object $request) use ($actor, $decision, $note): array {
            if ($decision === 'approve' && (int) $request->review_owner_id === (int) $actor->getKey()) {
                throw ValidationException::withMessages(['review' => 'A different administrator must approve the request.']);
            }
            return ['decision_by' => $actor->getKey(), 'decision_at' => now('UTC'), 'review_note' => $note, ...($decision === 'reject' ? ['active_key' => null] : [])];
        }, $decision === 'approve' ? 'approved' : 'rejected', $note, $audit);
    }

    public function resolve(User $actor, string $id, string $summary, string $evidence, AdminAuditLogger $audit): object
    {
        $row = DB::table('admin_privacy_requests')->where('id', $id)->first(['request_type']);
        $lease = null;
        if ($row && $row->request_type === 'account_deletion') {
            $leaseService = app(AnalyticsProcessingLease::class);
            $lease = $leaseService->acquireWithWait('privacy_account_deletion', 10, 3000);
            abort_if($lease === null, 409, 'Analytics processing is currently active; retry privacy account deletion shortly.');
        }

        try {
            return $this->transition($actor, $id, 'approved', 'resolved', function (object $request) use ($actor, $summary, $evidence): array {
                if ((int) $request->decision_by === (int) $actor->getKey()) {
                    throw ValidationException::withMessages(['resolution' => 'A different administrator must attest the resolution.']);
                }

                $now = now('UTC');
                $userId = (int) $request->user_id;
                abort_if($userId <= 0, 422, 'Privacy request has no valid user_id.');

                $extra = [
                    'resolved_by' => $actor->getKey(),
                    'resolved_at' => $now,
                    'executed_at' => $now,
                    'execution_status' => 'completed',
                    'execution_error' => null,
                    'resolution_summary' => $summary,
                    'evidence_reference' => $evidence,
                    'active_key' => null,
                ];

                if ($request->request_type === 'access_export') {
                    $retentionDays = max(1, min(365, (int) Setting::get('privacy_export_retention_days', '14')));
                    $exportPath = $this->executeDataExport($request->id, $userId);
                    $extra['export_path'] = $exportPath;
                    $extra['export_expires_at'] = $now->copy()->addDays($retentionDays);
                } elseif ($request->request_type === 'account_deletion') {
                    $this->executeAccountDeletion($userId, $now);
                }

                return $extra;
            }, 'resolved', $summary, $audit);
        } finally {
            if ($lease !== null) {
                app(AnalyticsProcessingLease::class)->release($lease);
            }
        }
    }

    public function retryExecution(User $actor, string $id, AdminAuditLogger $audit): object
    {
        $row = DB::table('admin_privacy_requests')->where('id', $id)->first(['request_type']);
        $lease = null;
        if ($row && $row->request_type === 'account_deletion') {
            $leaseService = app(AnalyticsProcessingLease::class);
            $lease = $leaseService->acquireWithWait('privacy_account_deletion', 10, 3000);
            abort_if($lease === null, 409, 'Analytics processing is currently active; retry privacy account deletion shortly.');
        }

        try {
            return DB::transaction(function () use ($actor, $id, $audit): object {
                $request = DB::table('admin_privacy_requests')->where('id', $id)->lockForUpdate()->first();
                abort_if(! $request, 404, 'Privacy request not found.');
                abort_unless(in_array($request->status, ['approved', 'resolved'], true), 409, 'Only approved or resolved requests can re-run execution.');

                $now = now('UTC');
                $userId = (int) $request->user_id;
                abort_if($userId <= 0, 422, 'Privacy request has no valid user_id.');

                $updates = [
                    'executed_at' => $now,
                    'execution_status' => 'completed',
                    'execution_error' => null,
                    'updated_at' => $now,
                ];

                if ($request->request_type === 'access_export') {
                    $retentionDays = max(1, min(365, (int) Setting::get('privacy_export_retention_days', '14')));
                    $updates['export_path'] = $this->executeDataExport($request->id, $userId);
                    $updates['export_expires_at'] = $now->copy()->addDays($retentionDays);
                } elseif ($request->request_type === 'account_deletion') {
                    $this->executeAccountDeletion($userId, $now);
                }

                DB::table('admin_privacy_requests')->where('id', $id)->update($updates);
                $this->event($id, $actor->getKey(), 'staff', 'execution_retried', $request->status, $request->status, 'Re-executed privacy operation.');
                $audit->record($actor, 'privacy.request.execution_retried', 'admin_privacy_requests', $id, null, ['execution_status' => 'completed']);

                return DB::table('admin_privacy_requests')->where('id', $id)->first();
            }, 3);
        } finally {
            if ($lease !== null) {
                app(AnalyticsProcessingLease::class)->release($lease);
            }
        }
    }

    public function downloadExport(User $actor, string $id, bool $customerScoped = false): StreamedResponse
    {
        $row = DB::table('admin_privacy_requests')->where('id', $id)->first();
        abort_unless((bool) $row, 404, 'Privacy request not found.');
        if ($customerScoped) {
            abort_unless((int) $row->user_id === (int) $actor->getKey(), 403, 'You are not authorized to download this privacy export.');
        } else {
            abort_unless(ExplicitPermission::allows($actor, Permissions::PRIVACY_REQUESTS_VIEW), 403);
        }
        abort_unless($row->request_type === 'access_export' && $row->status === 'resolved' && ($row->execution_status ?? 'completed') === 'completed', 409, 'Export is not completed.');
        abort_unless(! empty($row->export_path), 404, 'Export archive is not available.');
        if (! empty($row->export_expires_at) && now('UTC')->gt(Carbon::parse((string) $row->export_expires_at, 'UTC'))) {
            abort(410, 'This privacy export has expired under the configured retention policy.');
        }
        abort_unless(Storage::disk('local')->exists((string) $row->export_path), 404, 'Export file not found on storage.');

        return Storage::disk('local')->download((string) $row->export_path, "privacy-export-{$id}.json", [
            'Content-Type' => 'application/json',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function executeDataExport(string $requestId, int $userId): string
    {
        $user = DB::table('users')
            ->where('id', $userId)
            ->first(['id', 'username', 'first_name', 'last_name', 'email', 'mobile', 'country_code', 'status', 'created_at']);
        if (! $user) {
            throw new RuntimeException("Cannot export data: user [{$userId}] not found.");
        }

        $payload = [
            'generated_at' => now('UTC')->toIso8601String(),
            'request_id' => $requestId,
            'user_id' => $userId,
            'profile' => $user,
            'subscriptions' => DB::table('subscriptions')
                ->where('user_id', $userId)
                ->get(['id', 'name', 'plan_id', 'status', 'start_date', 'end_date', 'amount', 'total_amount', 'created_at']),
            'verified_payments' => DB::table('verified_payments')
                ->where('user_id', $userId)
                ->get(['id', 'purchase_type', 'purchase_id', 'amount_minor', 'currency', 'gateway', 'fulfilled_at', 'created_at']),
            'pay_per_views' => DB::table('pay_per_views')
                ->where('user_id', $userId)
                ->get(['id', 'movie_id', 'type', 'content_price', 'price', 'discount_percentage', 'first_play_date', 'view_expiry_date', 'access_duration', 'available_for', 'created_at']),
            'devices' => DB::table('devices')
                ->where('user_id', $userId)
                ->whereNull('deleted_at')
                ->get(['id', 'device_id', 'device_name', 'platform', 'last_activity', 'created_at']),
            'support_tickets' => DB::table('support_tickets')
                ->where('customer_id', $userId)
                ->get(['id', 'public_id', 'subject', 'category', 'priority', 'status', 'created_at']),
            'privacy_requests' => DB::table('admin_privacy_requests')
                ->where('user_id', $userId)
                ->get(['id', 'request_type', 'status', 'created_at', 'resolved_at']),
        ];

        $encoded = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $path = "privacy-exports/{$requestId}.json";
        $stored = Storage::disk('local')->put($path, $encoded);
        if (! $stored || ! Storage::disk('local')->exists($path) || (int) Storage::disk('local')->size($path) === 0) {
            throw new RuntimeException("Failed to durably write privacy export archive [{$path}].");
        }

        return $path;
    }

    private function executeAccountDeletion(int $userId, Carbon $now): void
    {
        $user = DB::table('users')->where('id', $userId)->lockForUpdate()->first();
        if (! $user) {
            throw new RuntimeException("Cannot execute deletion: user [{$userId}] not found.");
        }

        $stamp = time();
        DB::table('users')->where('id', $userId)->update([
            'username' => "deleted-{$userId}-{$stamp}",
            'first_name' => 'Deleted',
            'last_name' => 'User',
            'email' => "deleted-{$userId}-{$stamp}@redacted.local",
            'mobile' => null,
            'address' => null,
            'date_of_birth' => null,
            'file_url' => null,
            'pin' => null,
            'pin_hash' => null,
            'otp' => null,
            'remember_token' => null,
            'password' => Hash::make(Str::random(48)),
            'status' => 0,
            'is_banned' => 0,
            'is_subscribe' => 0,
            'deleted_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('personal_access_tokens')
            ->where('tokenable_type', User::class)
            ->where('tokenable_id', $userId)
            ->delete();

        if (Schema::hasTable('sessions')) {
            DB::table('sessions')->where('user_id', $userId)->delete();
        }

        DB::table('devices')
            ->where('user_id', $userId)
            ->update([
                'sanctum_token_id' => null,
                'session_id' => null,
                'deleted_at' => $now,
                'updated_at' => $now,
            ]);

        DB::table('playback_sessions')
            ->where('user_id', $userId)
            ->whereNull('ended_at')
            ->update(['ended_at' => $now, 'updated_at' => $now]);

        DB::table('subscriptions')
            ->where('user_id', $userId)
            ->whereIn('status', ['active', 'scheduled'])
            ->whereNull('deleted_at')
            ->update([
                'status' => 'cancelled',
                'cancelled_at' => $now,
                'cancellation_reason' => 'Privacy account deletion request executed',
                'updated_at' => $now,
            ]);

        // Irreversible random erasure token that cannot be re-derived from user_id even with APP_KEY.
        $erasedViewerKey = 'anon:erased:'.str_replace('-', '', (string) Str::uuid7());

        if (Schema::hasTable('analytics_events')) {
            DB::table('analytics_events')
                ->where(function ($q) use ($userId): void {
                    $q->where('user_id', $userId)->orWhere('viewer_key', 'user:'.$userId);
                })
                ->update([
                    'user_id' => null,
                    'profile_id' => null,
                    'search_query' => null,
                    'viewer_key' => $erasedViewerKey,
                ]);
        }

        foreach (['analytics_session_rollups', 'analytics_session_rollups_staging'] as $tbl) {
            if (Schema::hasTable($tbl)) {
                DB::table($tbl)
                    ->where(function ($q) use ($userId): void {
                        $q->where('user_id', $userId)->orWhere('viewer_key', 'user:'.$userId);
                    })
                    ->update([
                        'user_id' => null,
                        'viewer_key' => $erasedViewerKey,
                        'updated_at' => $now,
                    ]);
            }
        }

        foreach (['analytics_daily_viewer_uniques', 'analytics_daily_viewer_uniques_staging'] as $tbl) {
            if (Schema::hasTable($tbl)) {
                DB::table($tbl)
                    ->where('viewer_key', 'user:'.$userId)
                    ->update(['viewer_key' => $erasedViewerKey, 'is_authenticated' => false]);
            }
        }

        foreach (['analytics_retention_viewer_reach', 'analytics_retention_viewer_reach_staging'] as $tbl) {
            if (Schema::hasTable($tbl)) {
                DB::table($tbl)
                    ->where('viewer_key', 'user:'.$userId)
                    ->update(['viewer_key' => $erasedViewerKey]);
            }
        }

        foreach (['analytics_customer_daily', 'analytics_customer_daily_staging'] as $tbl) {
            if (Schema::hasTable($tbl)) {
                DB::table($tbl)
                    ->where(function ($q) use ($userId): void {
                        $q->where('user_id', $userId)->orWhere('viewer_key', 'user:'.$userId);
                    })
                    ->update(['user_id' => null, 'viewer_key' => $erasedViewerKey, 'updated_at' => $now]);
            }
        }

        DB::afterCommit(static function () use ($userId): void {
            SubscriptionEntitlementCache::invalidateFor($userId);
        });
    }

    private function transition(User $actor, string $id, string $from, string $to, callable $changes, string $action, ?string $note, AdminAuditLogger $audit): object
    {
        return DB::transaction(function () use ($actor, $id, $from, $to, $changes, $action, $note, $audit): object {
            $request = DB::table('admin_privacy_requests')->where('id', $id)->lockForUpdate()->first();
            abort_if(! $request, 404);
            if ($request->status !== $from) {
                throw ValidationException::withMessages(['status' => "This request is {$request->status}; the action requires {$from}."]);
            }
            $before = ['status' => $request->status];
            DB::table('admin_privacy_requests')->where('id', $id)->update([...$changes($request), 'status' => $to, 'updated_at' => now('UTC')]);
            $this->event($id, $actor->getKey(), 'staff', $action, $from, $to, $note);
            $audit->record($actor, 'privacy.request.'.$action, 'admin_privacy_requests', $id, $before, ['status' => $to]);

            return DB::table('admin_privacy_requests')->where('id', $id)->first();
        });
    }

    private function event(string $requestId, ?int $actorId, string $kind, string $action, ?string $from, ?string $to, ?string $note): void
    {
        DB::table('admin_privacy_request_events')->insert([
            'id' => (string) Str::uuid7(), 'request_id' => $requestId, 'actor_id' => $actorId,
            'actor_kind' => $kind, 'action' => $action, 'from_status' => $from, 'to_status' => $to,
            'note' => $note, 'created_at' => now('UTC'), 'updated_at' => now('UTC'),
        ]);
    }
}
