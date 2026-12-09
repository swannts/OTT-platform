<?php

namespace App\Repositories\Customers;

use App\Contracts\Repositories\AdminCustomerRepositoryInterface;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class AdminCustomerRepository implements AdminCustomerRepositoryInterface
{
    public function paginateCustomers(array $filters, int $perPage): LengthAwarePaginator
    {
        $query = User::query()->whereDoesntHave('roles');
        if (! empty($filters['search'])) {
            $term = trim($filters['search']);
            $query->where(function ($builder) use ($term): void {
                if (ctype_digit($term)) {
                    $builder->orWhere('id', (int) $term);
                }
                $builder->orWhere('email', 'like', '%'.$term.'%')
                    ->orWhere('username', 'like', '%'.$term.'%')
                    ->orWhere('first_name', 'like', '%'.$term.'%')
                    ->orWhere('last_name', 'like', '%'.$term.'%')
                    ->orWhere('mobile', 'like', '%'.$term.'%');
            });
        }
        if (($filters['status'] ?? null) === 'active') {
            $query->where('status', 1)->where('is_banned', 0);
        }
        if (($filters['status'] ?? null) === 'suspended') {
            $query->where('status', 0)->where('is_banned', 0);
        }
        if (($filters['status'] ?? null) === 'banned') {
            $query->where('is_banned', 1);
        }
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

        return $query->orderByDesc('created_at')->paginate($perPage, [
            'id', 'first_name', 'last_name', 'username', 'email', 'mobile', 'status', 'is_banned', 'is_subscribe', 'created_at',
        ]);
    }

    public function findCustomerOrFail(int $customerId, bool $lockForUpdate = false): User
    {
        $query = User::query()->whereDoesntHave('roles');
        if ($lockForUpdate) {
            $query->lockForUpdate();
        }

        return $query->findOrFail($customerId);
    }

    public function getProfiles(int $customerId, array $columns): Collection
    {
        return DB::table('user_multi_profiles')
            ->where('user_id', $customerId)
            ->whereNull('deleted_at')
            ->orderBy('id')
            ->get($columns);
    }

    public function getDevices(int $customerId): Collection
    {
        return DB::table('devices')
            ->where('user_id', $customerId)
            ->whereNull('deleted_at')
            ->orderByDesc('last_activity')
            ->limit(50)
            ->get(['id', 'device_name', 'platform', 'active_profile', 'last_activity', 'created_at']);
    }

    public function getNotes(int $customerId): Collection
    {
        return DB::table('admin_customer_notes')
            ->where('customer_id', $customerId)
            ->orderByDesc('id')
            ->limit(100)
            ->get(['id', 'author_id', 'note', 'created_at']);
    }

    public function paginateNotes(int $customerId, int $perPage = 50): LengthAwarePaginator
    {
        return DB::table('admin_customer_notes')
            ->where('customer_id', $customerId)
            ->orderByDesc('id')
            ->paginate($perPage);
    }

    public function insertNote(int $customerId, int $authorId, string $note): int
    {
        return DB::table('admin_customer_notes')->insertGetId([
            'customer_id' => $customerId,
            'author_id' => $authorId,
            'note' => $note,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function findNote(int $noteId): ?object
    {
        return DB::table('admin_customer_notes')->find($noteId);
    }

    public function getMarketingConsents(int $customerId): Collection
    {
        return DB::table('marketing_consents')
            ->where('user_id', $customerId)
            ->orderBy('channel')
            ->get(['channel', 'consented', 'consented_at', 'source', 'updated_at']);
    }

    public function getMarketingConsentEvents(int $customerId): Collection
    {
        return DB::table('marketing_consent_events')
            ->where('user_id', $customerId)
            ->orderByDesc('changed_at')
            ->orderByDesc('id')
            ->limit(20)
            ->get(['id', 'channel', 'consented', 'source', 'actor_type', 'changed_at']);
    }

    public function getSubscriptions(int $customerId): Collection
    {
        return DB::table('subscriptions')
            ->where('user_id', $customerId)
            ->whereNull('deleted_at')
            ->orderByDesc('id')
            ->limit(50)
            ->get(['id', 'plan_id', 'name', 'identifier', 'status', 'is_trial', 'start_date', 'end_date', 'amount', 'total_amount', 'level']);
    }

    public function getEntitlementPeriods(int $customerId): Collection
    {
        return DB::table('subscription_entitlement_periods')
            ->where('user_id', $customerId)
            ->orderByDesc('period_start_at')
            ->limit(100)
            ->get(['id', 'verified_payment_id', 'subscription_id', 'duration_seconds', 'period_start_at', 'period_end_at', 'refunded_at']);
    }

    public function getRentals(int $customerId): Collection
    {
        $latestPpvTransactions = DB::table('payperviewstransactions')
            ->select('pay_per_view_id')
            ->selectRaw('MAX(id) as latest_id')
            ->where('user_id', $customerId)
            ->groupBy('pay_per_view_id');

        return DB::table('pay_per_views')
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
            ->where('pay_per_views.user_id', $customerId)
            ->orderByDesc('pay_per_views.created_at')
            ->limit(50)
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

    public function getVerifiedPayments(int $customerId): Collection
    {
        return DB::table('verified_payments')
            ->where('user_id', $customerId)
            ->orderByDesc('id')
            ->limit(50)
            ->get(['id', 'gateway', 'provider_reference', 'purchase_type', 'amount_minor', 'currency', 'fulfilled_at', 'created_at']);
    }

    public function getLegacySubscriptionTransactions(int $customerId): Collection
    {
        return DB::table('subscriptions_transactions')
            ->where('user_id', $customerId)
            ->whereNull('deleted_at')
            ->orderByDesc('id')
            ->limit(50)
            ->get(['id', 'payment_type', 'transaction_id', 'amount', 'currency_code', 'payment_status', 'created_at']);
    }

    public function getSecurityEvents(int $customerId): Collection
    {
        return DB::table('admin_audit_logs')
            ->where('resource_id', (string) $customerId)
            ->whereIn('resource_type', ['customer', User::class])
            ->orderByDesc('id')
            ->limit(50)
            ->get(['id', 'actor_id', 'action', 'outcome', 'created_at']);
    }

    public function getSupportTickets(int $customerId): Collection
    {
        return DB::table('support_tickets')
            ->where('customer_id', $customerId)
            ->orderByDesc('created_at')
            ->limit(50)
            ->get(['id', 'public_id', 'subject', 'category', 'priority', 'status', 'assigned_to', 'created_at', 'resolved_at']);
    }

    public function clearDeviceSessions(int $userId): void
    {
        DB::table('devices')->where('user_id', $userId)->update(['sanctum_token_id' => null, 'session_id' => null]);
    }

    public function endActivePlaybackSessions(int $userId): void
    {
        DB::table('playback_sessions')
            ->where('user_id', $userId)
            ->whereNull('ended_at')
            ->update(['ended_at' => now(), 'updated_at' => now()]);
    }

    private function customerSubscriptions(?\Closure $constraints = null): \Closure
    {
        return static function ($subscriptions) use ($constraints): void {
            $subscriptions->selectRaw('1')
                ->from('subscriptions as customer_subscriptions')
                ->whereColumn('customer_subscriptions.user_id', 'users.id')
                ->whereNull('customer_subscriptions.deleted_at');
            if ($constraints !== null) {
                $constraints($subscriptions);
            }
        };
    }
}
