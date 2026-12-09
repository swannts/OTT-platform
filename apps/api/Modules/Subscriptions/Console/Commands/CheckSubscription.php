<?php

namespace Modules\Subscriptions\Console\Commands;

use App\Models\User;
use App\Services\Subscriptions\SubscriptionEntitlementLifecycleService;
use Illuminate\Console\Command;
use Modules\Subscriptions\Models\Subscription;

class CheckSubscription extends Command
{
    protected $signature = 'subscriptions:check';

    protected $description = 'Transactionally activate due scheduled subscriptions, deactivate expired subscriptions, and sync user flags.';

    public function handle(SubscriptionEntitlementLifecycleService $lifecycle): int
    {
        $now = now('UTC');
        $activeStatus = config('constant.SUBSCRIPTION_STATUS.ACTIVE', 'active');

        $dueUserIds = Subscription::query()
            ->where('status', 'scheduled')
            ->whereNotNull('start_date')
            ->where('start_date', '<=', $now)
            ->pluck('user_id');

        $expiredUserIds = Subscription::query()
            ->whereIn('status', [$activeStatus, 'scheduled'])
            ->whereNotNull('end_date')
            ->where('end_date', '<=', $now)
            ->pluck('user_id');

        $subscribedUserIds = User::query()
            ->where('is_subscribe', 1)
            ->pluck('id');

        $candidateUserIds = $dueUserIds
            ->merge($expiredUserIds)
            ->merge($subscribedUserIds)
            ->map(static fn ($id): int => (int) $id)
            ->filter(static fn (int $id): bool => $id > 0)
            ->unique()
            ->values();

        foreach ($candidateUserIds as $userId) {
            $lifecycle->reconcileUserEntitlements($userId);
        }

        return self::SUCCESS;
    }
}
