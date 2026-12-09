<?php

namespace App\Services\Governance;

use App\Models\User;
use App\Support\Rbac\AdminAuditLogger;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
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
        return $this->transition($actor, $id, 'approved', 'resolved', function (object $request) use ($actor, $summary, $evidence): array {
            if ((int) $request->decision_by === (int) $actor->getKey()) {
                throw ValidationException::withMessages(['resolution' => 'A different administrator must attest the resolution.']);
            }

            $now = now('UTC');
            $extra = [
                'resolved_by' => $actor->getKey(),
                'resolved_at' => $now,
                'executed_at' => $now,
                'resolution_summary' => $summary,
                'evidence_reference' => $evidence,
                'active_key' => null,
            ];

            $customerId = (int) $request->customer_id;
            if ($request->request_type === 'export') {
                $exportPath = $this->executeDataExport($request->id, $customerId);
                $extra['export_path'] = $exportPath;
            } elseif ($request->request_type === 'deletion') {
                $this->executeAccountDeletion($customerId);
            }

            return $extra;
        }, 'resolved', $summary, $audit);
    }

    public function downloadExport(User $actor, string $id, bool $customerScoped = false): StreamedResponse
    {
        $row = DB::table('admin_privacy_requests')->where('id', $id)->first();
        abort_unless((bool) $row, 404, 'Privacy request not found.');
        if ($customerScoped) {
            abort_unless((int) $row->customer_id === (int) $actor->getKey(), 403);
        }
        abort_unless($row->request_type === 'export' && ! empty($row->export_path), 404, 'Export archive is not available.');
        abort_unless(Storage::disk('local')->exists((string) $row->export_path), 404, 'Export file not found on storage.');

        return Storage::disk('local')->download((string) $row->export_path, "privacy-export-{$id}.json", [
            'Content-Type' => 'application/json',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function executeDataExport(string $requestId, int $customerId): string
    {
        $user = DB::table('users')
            ->where('id', $customerId)
            ->first(['id', 'first_name', 'last_name', 'email', 'mobile', 'country_code', 'status', 'created_at']);

        $payload = [
            'generated_at' => now('UTC')->toIso8601String(),
            'request_id' => $requestId,
            'profile' => $user,
            'subscriptions' => DB::table('subscriptions')
                ->where('user_id', $customerId)
                ->get(['id', 'name', 'plan_id', 'status', 'start_date', 'end_date', 'amount', 'created_at']),
            'verified_payments' => DB::table('verified_payments')
                ->where('user_id', $customerId)
                ->get(['id', 'purchase_type', 'purchase_id', 'amount_minor', 'currency', 'gateway', 'fulfilled_at', 'created_at']),
            'pay_per_views' => DB::table('pay_per_views')
                ->where('user_id', $customerId)
                ->get(['id', 'movie_id', 'type', 'view_price', 'first_play_at', 'created_at']),
            'devices' => DB::table('devices')
                ->where('user_id', $customerId)
                ->get(['id', 'device_name', 'device_type', 'platform', 'last_active_at', 'created_at']),
            'support_tickets' => DB::table('support_tickets')
                ->where('customer_id', $customerId)
                ->get(['id', 'public_id', 'subject', 'category', 'priority', 'status', 'created_at']),
            'privacy_requests' => DB::table('admin_privacy_requests')
                ->where('customer_id', $customerId)
                ->get(['id', 'request_type', 'status', 'created_at', 'resolved_at']),
        ];

        $path = "privacy-exports/{$requestId}.json";
        Storage::disk('local')->put($path, (string) json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        return $path;
    }

    private function executeAccountDeletion(int $customerId): void
    {
        $user = DB::table('users')->where('id', $customerId)->lockForUpdate()->first();
        if (! $user) {
            return;
        }

        $stamp = time();
        DB::table('users')->where('id', $customerId)->update([
            'first_name' => 'Deleted',
            'last_name' => 'User',
            'email' => "deleted-{$customerId}-{$stamp}@redacted.local",
            'mobile' => null,
            'password' => Hash::make(Str::random(48)),
            'status' => 0,
            'is_banned' => 0,
            'updated_at' => now('UTC'),
        ]);

        DB::table('personal_access_tokens')
            ->where('tokenable_type', User::class)
            ->where('tokenable_id', $customerId)
            ->delete();

        DB::table('devices')
            ->where('user_id', $customerId)
            ->update([
                'sanctum_token_id' => null,
                'session_id' => null,
                'updated_at' => now('UTC'),
            ]);

        DB::table('playback_sessions')
            ->where('user_id', $customerId)
            ->whereNull('ended_at')
            ->update(['ended_at' => now('UTC'), 'updated_at' => now('UTC')]);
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
