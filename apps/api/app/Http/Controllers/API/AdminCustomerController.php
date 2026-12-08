<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Rbac\AdminAuditLogger;
use App\Support\Rbac\ExplicitPermission;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class AdminCustomerController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $this->authorizePermission($request, 'admin.users.view');
        $filters = $request->validate([
            'search' => ['sometimes', 'nullable', 'string', 'max:120'], 'status' => ['sometimes', 'nullable', 'in:active,suspended,banned'],
            'registered_from' => ['sometimes', 'nullable', 'date_format:Y-m-d'], 'registered_to' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'subscription_lifecycle' => ['sometimes', 'nullable', Rule::in(['active', 'expiring_7_days', 'expired', 'trial', 'none'])],
            'device_presence' => ['sometimes', 'nullable', Rule::in(['registered', 'none'])],
            'page' => ['sometimes', 'integer', 'min:1'], 'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        if (! empty($filters['registered_from']) && ! empty($filters['registered_to']) && $filters['registered_to'] < $filters['registered_from']) {
            throw ValidationException::withMessages(['registered_to' => ['The registration end date must be on or after the start date.']]);
        }
        $query = User::query()->whereDoesntHave('roles');
        if (! empty($filters['search'])) {
            $term = trim($filters['search']);
            $query->where(function ($builder) use ($term): void {
                if (ctype_digit($term)) $builder->orWhere('id', (int) $term);
                $builder->orWhere('email', 'like', '%'.$term.'%')->orWhere('username', 'like', '%'.$term.'%')
                    ->orWhere('first_name', 'like', '%'.$term.'%')->orWhere('last_name', 'like', '%'.$term.'%')
                    ->orWhere('mobile', 'like', '%'.$term.'%');
            });
        }
        if (($filters['status'] ?? null) === 'active') $query->where('status', 1)->where('is_banned', 0);
        if (($filters['status'] ?? null) === 'suspended') $query->where('status', 0)->where('is_banned', 0);
        if (($filters['status'] ?? null) === 'banned') $query->where('is_banned', 1);
        if (! empty($filters['registered_from'])) {
            $query->where('created_at', '>=', CarbonImmutable::createFromFormat('!Y-m-d', $filters['registered_from'], 'UTC'));
        }
        if (! empty($filters['registered_to'])) {
            $query->where('created_at', '<', CarbonImmutable::createFromFormat('!Y-m-d', $filters['registered_to'], 'UTC')->addDay());
        }

        $now = now('UTC');
        $subscriptionLifecycle = $filters['subscription_lifecycle'] ?? null;
        if ($subscriptionLifecycle === 'none') {
            $query->whereNotExists($this->customerSubscriptions());
        } elseif ($subscriptionLifecycle === 'trial') {
            if (Schema::hasColumn('subscriptions', 'is_trial')) {
                $query->whereExists($this->customerSubscriptions(static function ($subscriptions) use ($now): void {
                    $subscriptions->where('customer_subscriptions.is_trial', true)
                        ->whereIn('customer_subscriptions.status', ['active', 'trialing'])
                        ->whereNotNull('customer_subscriptions.end_date')
                        ->where('customer_subscriptions.end_date', '>', $now);
                }));
            } else {
                $query->whereRaw('1 = 0');
            }
        } elseif (in_array($subscriptionLifecycle, ['active', 'expiring_7_days', 'expired'], true)) {
            $hasCurrentNonTrial = fn ($subscriptions) => $subscriptions
                ->where('customer_subscriptions.status', 'active')
                ->where(function ($dates) use ($now): void {
                    $dates->whereNull('customer_subscriptions.end_date')->orWhere('customer_subscriptions.end_date', '>', $now);
                })
                ->when(Schema::hasColumn('subscriptions', 'is_trial'), fn ($builder) => $builder->where('customer_subscriptions.is_trial', false));

            if ($subscriptionLifecycle === 'active') {
                $query->whereExists($this->customerSubscriptions($hasCurrentNonTrial));
            } elseif ($subscriptionLifecycle === 'expiring_7_days') {
                $query->whereExists($this->customerSubscriptions(static function ($subscriptions) use ($now): void {
                    $subscriptions->where('customer_subscriptions.status', 'active')
                        ->whereNotNull('customer_subscriptions.end_date')
                        ->whereBetween('customer_subscriptions.end_date', [$now, $now->copy()->addDays(7)])
                        ->when(Schema::hasColumn('subscriptions', 'is_trial'), fn ($builder) => $builder->where('customer_subscriptions.is_trial', false));
                }));
            } else {
                $query->whereNotExists($this->customerSubscriptions($hasCurrentNonTrial))
                    ->whereExists($this->customerSubscriptions(static function ($subscriptions) use ($now): void {
                        $subscriptions->where(function ($expired) use ($now): void {
                            $expired->where('customer_subscriptions.status', 'expired')
                                ->orWhere(fn ($end) => $end->whereNotNull('customer_subscriptions.end_date')->where('customer_subscriptions.end_date', '<=', $now));
                        });
                    }));
            }
        }

        if (($filters['device_presence'] ?? null) === 'registered') {
            $query->whereExists(fn ($devices) => $devices->selectRaw('1')->from('devices as customer_devices')
                ->whereColumn('customer_devices.user_id', 'users.id')->whereNull('customer_devices.deleted_at'));
        } elseif (($filters['device_presence'] ?? null) === 'none') {
            $query->whereNotExists(fn ($devices) => $devices->selectRaw('1')->from('devices as customer_devices')
                ->whereColumn('customer_devices.user_id', 'users.id')->whereNull('customer_devices.deleted_at'));
        }

        return response()->json($query->orderByDesc('created_at')->paginate($filters['per_page'] ?? 25, [
            'id', 'first_name', 'last_name', 'username', 'email', 'mobile', 'status', 'is_banned', 'is_subscribe', 'created_at',
        ]));
    }

    public function show(Request $request, int $customer, AdminAuditLogger $audit): JsonResponse
    {
        $this->authorizePermission($request, 'admin.users.view');
        $actor = $request->user();
        $user = $this->customer($customer);
        $profileColumns = ['id', 'name', 'avatar', 'created_at'];
        if (Schema::hasColumn('user_multi_profiles', 'is_child_profile')) $profileColumns[] = 'is_child_profile';

        $canSubscriptions = ExplicitPermission::allows($actor, 'subscriptions.view') || ExplicitPermission::allows($actor, 'subscriptions.subscribers.view');
        $canPayments = ExplicitPermission::allows($actor, 'finance.payments.view') || ExplicitPermission::allows($actor, 'support.payments.view');
        $canRentals = $canPayments || ExplicitPermission::allows($actor, 'ppv.operations.view');
        $canSupport = ExplicitPermission::allows($actor, 'support.tickets.manage');
        $canSecurity = ExplicitPermission::allows($actor, 'audit.view');
        $canMarketing = ExplicitPermission::allows($actor, 'marketing.campaigns.manage') || ExplicitPermission::allows($actor, 'admin.users.update');

        $data = [
            'customer' => $user->only(['id', 'first_name', 'last_name', 'username', 'email', 'mobile', 'country_code', 'status', 'is_banned', 'is_subscribe', 'email_verified_at', 'created_at', 'updated_at']),
            'profiles' => DB::table('user_multi_profiles')->where('user_id', $customer)->whereNull('deleted_at')->orderBy('id')->get($profileColumns),
            'devices' => DB::table('devices')->where('user_id', $customer)->whereNull('deleted_at')->orderByDesc('last_activity')->limit(50)->get(['id', 'device_name', 'platform', 'active_profile', 'last_activity', 'created_at']),
            'notes' => DB::table('admin_customer_notes')->where('customer_id', $customer)->orderByDesc('id')->limit(100)->get(['id', 'author_id', 'note', 'created_at']),
        ];

        if ($canMarketing) {
            $data['marketing_consents'] = DB::table('marketing_consents')->where('user_id', $customer)->orderBy('channel')
                ->get(['channel', 'consented', 'consented_at', 'source', 'updated_at']);
            $data['marketing_consent_events'] = Schema::hasTable('marketing_consent_events')
                ? DB::table('marketing_consent_events')->where('user_id', $customer)->orderByDesc('changed_at')->orderByDesc('id')->limit(20)
                    ->get(['id', 'channel', 'consented', 'source', 'actor_type', 'changed_at'])
                : collect();
        }
        if ($canSubscriptions) {
            $data['subscriptions'] = DB::table('subscriptions')->where('user_id', $customer)->whereNull('deleted_at')->orderByDesc('id')->limit(50)->get(['id', 'plan_id', 'name', 'identifier', 'status', 'is_trial', 'start_date', 'end_date', 'amount', 'total_amount', 'level']);
            $data['entitlement_periods'] = Schema::hasTable('subscription_entitlement_periods')
                ? DB::table('subscription_entitlement_periods')->where('user_id', $customer)->orderByDesc('period_start_at')->limit(100)->get(['id', 'verified_payment_id', 'subscription_id', 'duration_seconds', 'period_start_at', 'period_end_at', 'refunded_at']) : collect();
        }
        if ($canRentals) {
            $latestPpvTransactions = DB::table('payperviewstransactions')->select('pay_per_view_id')
                ->selectRaw('MAX(id) as latest_id')->where('user_id', $customer)->groupBy('pay_per_view_id');
            $data['rentals'] = DB::table('pay_per_views')
                ->leftJoin('entertainments', function ($join): void {
                    $join->on('entertainments.id', '=', 'pay_per_views.movie_id')
                        ->whereIn('pay_per_views.type', ['movie', 'tvshow', 'tv_show']);
                })
                ->leftJoin('episodes', function ($join): void {
                    $join->on('episodes.id', '=', 'pay_per_views.movie_id')
                        ->where('pay_per_views.type', '=', 'episode');
                })
                ->leftJoin('videos', function ($join): void {
                    $join->on('videos.id', '=', 'pay_per_views.movie_id')
                        ->where('pay_per_views.type', '=', 'video');
                })
                ->leftJoinSub($latestPpvTransactions, 'latest_ppv', 'latest_ppv.pay_per_view_id', '=', 'pay_per_views.id')
                ->leftJoin('payperviewstransactions as ppv_payment', 'ppv_payment.id', '=', 'latest_ppv.latest_id')
                ->where('pay_per_views.user_id', $customer)->orderByDesc('pay_per_views.created_at')->limit(50)
                ->get([
                    'pay_per_views.id',
                    'pay_per_views.movie_id',
                    DB::raw('COALESCE(entertainments.name, episodes.name, videos.name) as content_name'),
                    'pay_per_views.type',
                    'pay_per_views.price',
                    'ppv_payment.payment_status',
                    'pay_per_views.view_expiry_date',
                    'pay_per_views.created_at',
                ]);
        }
        if ($canPayments) {
            $data['transactions'] = $this->transactions($customer);
        }
        if ($canSecurity) {
            $data['security_events'] = DB::table('admin_audit_logs')->where('resource_id', (string) $customer)->whereIn('resource_type', ['customer', User::class])
                ->orderByDesc('id')->limit(50)->get(['id', 'actor_id', 'action', 'outcome', 'created_at']);
        }
        if ($canSupport) {
            $data['support_tickets'] = DB::table('support_tickets')->where('customer_id', $customer)->orderByDesc('created_at')->limit(50)
                ->get(['id', 'public_id', 'subject', 'category', 'priority', 'status', 'assigned_to', 'created_at', 'resolved_at']);
        }

        $data['authorized_sections'] = array_keys($data);
        $audit->record($request->user(), 'admin.customer.viewed', 'customer', $customer, null, ['sections' => $data['authorized_sections']]);

        return response()->json(['data' => $data]);
    }

    public function update(Request $request, int $customer, AdminAuditLogger $audit): JsonResponse
    {
        $this->authorizePermission($request, 'admin.users.update');
        $user = $this->customer($customer);
        $data = $request->validate([
            'first_name' => ['sometimes', 'nullable', 'string', 'max:100'], 'last_name' => ['sometimes', 'nullable', 'string', 'max:100'],
            'username' => ['sometimes', 'nullable', 'string', 'max:100', Rule::unique('users', 'username')->ignore($customer)],
            'email' => ['sometimes', 'email', 'max:191', Rule::unique('users', 'email')->ignore($customer)],
            'mobile' => ['sometimes', 'nullable', 'string', 'max:32'], 'reason' => ['required', 'string', 'min:5', 'max:1000'],
        ]);
        $reason = trim($data['reason']); unset($data['reason']);
        $result = DB::transaction(function () use ($user, $data, $reason, $request, $audit): User {
            $locked = User::query()->whereDoesntHave('roles')->lockForUpdate()->findOrFail($user->id);
            $before = $locked->only(array_keys($data));
            if (isset($data['email']) && $data['email'] !== $locked->email) $data['email_verified_at'] = null;
            $locked->forceFill($data)->save();
            $audit->record($request->user(), 'admin.customer.updated', 'customer', $locked->id, $before, ['fields' => array_keys($data), 'reason' => $reason]);
            return $locked->fresh();
        });

        return response()->json(['data' => $result->only(['id', 'first_name', 'last_name', 'username', 'email', 'mobile', 'status', 'is_banned'])]);
    }

    public function setStatus(Request $request, int $customer, AdminAuditLogger $audit): JsonResponse
    {
        $this->authorizePermission($request, 'admin.users.suspend');
        $data = $request->validate(['status' => ['required', 'in:active,suspended,banned'], 'reason' => ['required', 'string', 'min:5', 'max:1000']]);
        if ($data['status'] === 'banned') $this->authorizePermission($request, 'admin.users.ban');
        $result = DB::transaction(function () use ($customer, $data, $request, $audit): array {
            $user = User::query()->whereDoesntHave('roles')->lockForUpdate()->findOrFail($customer);
            if ((bool) $user->is_banned && $data['status'] !== 'banned') {
                $this->authorizePermission($request, 'admin.users.ban');
            }
            $before = ['status' => (int) $user->status, 'is_banned' => (bool) $user->is_banned];
            $user->forceFill(['status' => $data['status'] === 'active' ? 1 : 0, 'is_banned' => $data['status'] === 'banned' ? 1 : 0])->save();
            if ($data['status'] !== 'active') {
                $user->tokens()->delete();
                DB::table('devices')->where('user_id', $user->id)->update(['sanctum_token_id' => null, 'session_id' => null]);
                DB::table('playback_sessions')->where('user_id', $user->id)->whereNull('ended_at')->update(['ended_at' => now(), 'updated_at' => now()]);
            }
            $audit->record($request->user(), 'admin.customer.status_changed', 'customer', $user->id, $before, [
                'status' => $data['status'], 'reason' => trim($data['reason']),
            ]);
            return ['id' => $user->id, 'status' => $data['status']];
        }, 3);

        return response()->json(['data' => $result]);
    }

    public function sendPasswordReset(Request $request, int $customer, AdminAuditLogger $audit): JsonResponse
    {
        $this->authorizePermission($request, 'admin.users.update');
        $user = $this->customer($customer);
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:1000']]);
        $status = $user->email ? Password::sendResetLink(['email' => $user->email]) : null;
        $audit->record($request->user(), 'admin.customer.password_reset_assisted', 'customer', $customer, null, [
            'reason' => trim($data['reason']), 'reset_link_requested' => $status === Password::RESET_LINK_SENT,
        ]);
        return response()->json(['message' => 'If the account can receive password reset messages, instructions have been sent.']);
    }

    public function notes(Request $request, int $customer): JsonResponse
    {
        $this->authorizePermission($request, 'admin.users.view'); $this->customer($customer);
        return response()->json(['data' => DB::table('admin_customer_notes')->where('customer_id', $customer)->orderByDesc('id')->paginate(50)]);
    }

    public function addNote(Request $request, int $customer, AdminAuditLogger $audit): JsonResponse
    {
        $this->authorizePermission($request, 'admin.users.update'); $this->customer($customer);
        $data = $request->validate(['note' => ['required', 'string', 'min:3', 'max:4000']]);
        $id = DB::transaction(function () use ($customer, $data, $request, $audit): int {
            $id = DB::table('admin_customer_notes')->insertGetId(['customer_id' => $customer, 'author_id' => $request->user()->id, 'note' => trim($data['note']), 'created_at' => now(), 'updated_at' => now()]);
            $audit->record($request->user(), 'admin.customer.note_added', 'customer', $customer, null, ['note_id' => $id]);
            return $id;
        });
        return response()->json(['data' => DB::table('admin_customer_notes')->find($id)], 201);
    }

    private function customer(int $id): User { return User::query()->whereDoesntHave('roles')->findOrFail($id); }
    private function authorizePermission(Request $request, string $permission): void { abort_unless($request->user() && ExplicitPermission::allows($request->user(), $permission), 403); }

    private function customerSubscriptions(?\Closure $constraints = null): \Closure
    {
        return static function ($subscriptions) use ($constraints): void {
            $subscriptions->selectRaw('1')->from('subscriptions as customer_subscriptions')
                ->whereColumn('customer_subscriptions.user_id', 'users.id')
                ->whereNull('customer_subscriptions.deleted_at');
            if ($constraints !== null) $constraints($subscriptions);
        };
    }

    private function transactions(int $customer): object
    {
        $verified = DB::table('verified_payments')->where('user_id', $customer)->orderByDesc('id')->limit(50)
            ->get(['id', 'gateway', 'provider_reference', 'purchase_type', 'amount_minor', 'currency', 'fulfilled_at', 'created_at'])
            ->map(fn ($row): array => ['id' => $row->id, 'source' => 'verified_payment', 'gateway' => $row->gateway, 'reference' => $this->mask((string) $row->provider_reference), 'purchase_type' => $row->purchase_type, 'amount_minor' => (int) $row->amount_minor, 'currency' => $row->currency, 'status' => $row->fulfilled_at ? 'fulfilled' : 'verified', 'created_at' => $row->created_at]);
        $legacy = DB::table('subscriptions_transactions')->where('user_id', $customer)->whereNull('deleted_at')->orderByDesc('id')->limit(50)
            ->get(['id', 'payment_type', 'transaction_id', 'amount', 'currency_code', 'payment_status', 'created_at'])
            ->map(fn ($row): array => ['id' => $row->id, 'source' => 'subscription_transaction', 'gateway' => $row->payment_type, 'reference' => $this->mask((string) $row->transaction_id), 'purchase_type' => 'subscription', 'amount_minor' => (int) round((float) $row->amount * 100), 'currency' => $row->currency_code ?: 'BDT', 'status' => $row->payment_status, 'created_at' => $row->created_at]);
        return $verified->concat($legacy)->sortByDesc('created_at')->take(100)->values();
    }

    private function mask(string $value): ?string
    {
        if ($value === '') return null;
        return strlen($value) <= 4 ? str_repeat('*', strlen($value)) : substr($value, 0, 2).str_repeat('*', min(12, strlen($value) - 4)).substr($value, -2);
    }
}
