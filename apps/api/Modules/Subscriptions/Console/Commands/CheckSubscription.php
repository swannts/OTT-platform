<?php

namespace Modules\Subscriptions\Console\Commands;

use App\Models\User;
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
        $now = now();
        $activeStatus = config('constant.SUBSCRIPTION_STATUS.ACTIVE');
        $inactiveStatus = config('constant.SUBSCRIPTION_STATUS.INACTIVE');

        Subscription::query()
            ->where('status', $activeStatus)
            ->whereNotNull('end_date')
            ->where('end_date', '<', $now)
            ->chunkById(200, function ($expiredSubscriptions) use ($inactiveStatus): void {
                foreach ($expiredSubscriptions as $subscription) {
                    $subscription->status = $inactiveStatus;
                    $subscription->save();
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
                            $query->whereNull('end_date')
                                ->orWhere('end_date', '>=', $now);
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
