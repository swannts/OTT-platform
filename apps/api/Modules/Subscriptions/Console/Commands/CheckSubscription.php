<?php

namespace Modules\Subscriptions\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Modules\Subscriptions\Models\Subscription;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputOption;

class CheckSubscription extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $name = 'checkSubscriptions';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Command description.';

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

    /**
     * Get the console command arguments.
     *
     * @return array
     */
    protected function getArguments()
    {
        return [
            ['example', InputArgument::REQUIRED, 'An example argument.'],
        ];
    }

    /**
     * Get the console command options.
     *
     * @return array
     */
    protected function getOptions()
    {
        return [
            ['example', null, InputOption::VALUE_OPTIONAL, 'An example option.', null],
        ];
    }
}
