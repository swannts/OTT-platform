<?php

namespace Modules\Subscriptions\Console\Commands;

use App\Models\User;
use App\Services\Cache\SubscriptionEntitlementCache;
use Illuminate\Console\Command;
use Modules\Subscriptions\Models\Subscription;

class CheckSubscription extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'subscriptions:check';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Deactivate expired subscriptions and sync user subscription flags.';

    /**
     * Create a new command instance.
     *
     * @return void
     */
    public function __construct()
    {
        parent::__construct();
    }

    /**
     * Execute the console command.
     *
     * @return mixed
     */
    public function handle(): int
    {
        $now = now('UTC');
        $activeStatus = config('constant.SUBSCRIPTION_STATUS.ACTIVE');
        $inactiveStatus = config('constant.SUBSCRIPTION_STATUS.INACTIVE');

        Subscription::query()
            ->where('status', 'scheduled')
            ->whereNotNull('start_date')
            ->where('start_date', '<=', $now)
            ->where(function ($query) use ($now): void {
                $query->whereNull('end_date')->orWhere('end_date', '>', $now);
            })
            ->chunkById(200, function ($dueSubscriptions): void {
                foreach ($dueSubscriptions as $subscription) {
                    $subscription->status = config('constant.SUBSCRIPTION_STATUS.ACTIVE');
                    $subscription->save();
                    User::query()->whereKey($subscription->user_id)->update(['is_subscribe' => 1]);
                    SubscriptionEntitlementCache::invalidateFor((int) $subscription->user_id);
                }
            });

        Subscription::query()
            ->where('status', $activeStatus)
            ->whereNotNull('end_date')
            ->where('end_date', '<=', $now)
            ->chunkById(200, function ($expiredSubscriptions) use ($inactiveStatus): void {
                foreach ($expiredSubscriptions as $subscription) {
                    $subscription->status = $inactiveStatus;
                    $subscription->save();
                    SubscriptionEntitlementCache::invalidateFor((int) $subscription->user_id);
                }
            });

        User::query()
            ->where('is_subscribe', 1)
            ->chunkById(200, function ($users) use ($activeStatus, $now): void {
                foreach ($users as $user) {
                    $hasActiveUnexpired = Subscription::query()
                        ->where('user_id', $user->id)
                        ->where('status', $activeStatus)
                        ->where(function ($query) use ($now): void {
                            $query->whereNull('start_date')->orWhere('start_date', '<=', $now);
                        })
                        ->where(function ($query) use ($now): void {
                            $query->whereNull('end_date')
                                ->orWhere('end_date', '>', $now);
                        })
                        ->exists();

                    if (! $hasActiveUnexpired) {
                        $user->is_subscribe = 0;
                        $user->save();
                    }
                }
            });

        return self::SUCCESS;
    }
}
