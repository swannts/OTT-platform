<?php

namespace App\Console;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;

class Kernel extends ConsoleKernel
{
    protected $commands = [

        'Modules\Subscriptions\Console\Commands\CheckSubscription',
        \App\Console\Commands\OptimizeImages::class,
        \App\Console\Commands\CleanLatestMovies::class,
        \App\Console\Commands\CleanExpiredMediaUploads::class,
        \App\Console\Commands\RecoverInterruptedMultipartUploads::class,
        \App\Console\Commands\PublishMarketingCampaigns::class,
        \App\Console\Commands\ExpireContentRights::class,
        \App\Console\Commands\ReconcilePayments::class,
        \App\Console\Commands\PurgeArchivedMedia::class,
        \App\Console\Commands\PruneAnalyticsEvents::class,
        \App\Console\Commands\PublishCdnSessionRevocations::class,
        \App\Console\Commands\SendAdminTaskReminders::class,
        \App\Console\Commands\EscalateOverdueAdminTasks::class,
        \App\Console\Commands\NotifyFailedMediaJobs::class,
    ];

    /**
     * Define the application's command schedule.
     *
     * @return void
     */
    protected function schedule(Schedule $schedule)
    {
        $schedule->command('queue:work --tries=3 --stop-when-empty')->name('queue-worker')->withoutOverlapping();

        
        
        // Notification commands - run daily
        $schedule->command('subscriptions:notify')->dailyAt('09:00')->description('Send subscription expiry reminders');
        $schedule->command('subscriptions:check')->name('subscriptions-check')->hourly()->withoutOverlapping()->description('Deactivate expired and cancel-at-period-end subscriptions');
        $schedule->command('reminder:notify')->dailyAt('10:00')->description('Send upcoming content reminders');
        $schedule->command('continuewatch:notify')->dailyAt('11:00')->description('Send continue watching reminders');
        $schedule->command('swann:clean-latest-movies')->dailyAt('11:00')->description('Remove old movies from latest-movies list');
        $schedule->command('media:uploads-clean-expired')->name('media-upload-cleanup')->hourly()->withoutOverlapping()->description('Clean expired private media upload chunks');
        $schedule->command('cdn:publish-revocations')->name('cdn-session-revocations')->everyMinute()->withoutOverlapping()->description('Publish playback session revocations to the CDN');
        $schedule->command('media:bunny-reconcile --limit=50')->name('media-bunny-reconcile')->everyFiveMinutes()->withoutOverlapping()->description('Reconcile recent active Bunny Stream processing records');
        $schedule->command('media:recover-interrupted-jobs')->name('media-recover-interrupted-jobs')->everyFiveMinutes()->withoutOverlapping()->description('Recover interrupted or queue-unavailable media processing jobs');
        $schedule->command('media:recover-multipart-uploads')->name('media-recover-multipart-uploads')->everyFiveMinutes()->withoutOverlapping()->description('Recover interrupted S3/R2 multipart upload completions');
        $schedule->command('marketing:publish-scheduled')->name('marketing:publish-scheduled')->everyMinute()->withoutOverlapping()->description('Publish and expire approved marketing campaigns');
        $schedule->command('marketing:publish-homepage')->name('marketing:publish-homepage')->everyMinute()->withoutOverlapping()->description('Publish scheduled homepage configurations');
        $schedule->command('content:publish-scheduled')->name('content:publish-scheduled')->everyFiveMinutes()->withoutOverlapping()->description('Publish approved scheduled catalog content');
        $schedule->command('analytics:generate-scheduled-reports')->name('analytics:generate-scheduled-reports')->everyMinute()->withoutOverlapping()->description('Generate due privacy-preserving analytics reports');
        $schedule->command('analytics:rollup --batch=2000')->name('analytics-rollup')->everyTenMinutes()->withoutOverlapping()->description('Incrementally aggregate analytics events into daily content and retention tables');
        $schedule->command('analytics:evaluate-alerts')->name('analytics-evaluate-alerts')->everyFiveMinutes()->withoutOverlapping()->description('Evaluate independent analytics and operational alert rules');
        $schedule->command('admin:automation-run')->name('admin-automation-run')->everyMinute()->withoutOverlapping()->description('Run allowlisted administrative automation rules');
        $schedule->command('admin:approvals-escalate-overdue --limit=100')->name('admin-approval-sla-escalations')->everyFiveMinutes()->withoutOverlapping()->description('Notify configured roles about overdue pending approval items');
        $schedule->command('admin:tasks-send-reminders --limit=200')->name('admin-task-reminders')->everyMinute()->withoutOverlapping()->description('Deliver due administrative task reminders');
        $schedule->command('admin:tasks-escalate-overdue --limit=200')->name('admin-task-escalations')->everyFiveMinutes()->withoutOverlapping()->description('Escalate overdue tasks to their active creators');
        $schedule->command('admin:tasks-spawn-recurring --limit=50')->name('admin-recurring-tasks')->hourly()->withoutOverlapping()->description('Spawn due administrative tasks from recurring schedules');
        $schedule->command('admin:media-failure-alerts --limit=200')->name('admin-media-failure-alerts')->everyMinute()->withoutOverlapping()->description('Notify authorized media operators about failed processing jobs');
        $schedule->command('operations:prune-events')->name('operations:prune-events')->dailyAt('03:15')->withoutOverlapping();
        $schedule->command('content:expire-rights')->name('content:expire-rights')->dailyAt('00:15')->withoutOverlapping()->description('Expire past-due content rights contracts');
        $schedule->command('finance:reconcile-payments')->name('finance:reconcile-payments')->hourly()->withoutOverlapping()->description('Check stale pending verified payments');
        $schedule->command('payments:recover-sslcommerz')->name('payments:recover-sslcommerz')->everyFiveMinutes()->withoutOverlapping()->description('Recover pending SSLCOMMERZ payments via provider query');
        $schedule->command('media:purge-archived')->name('media:purge-archived')->dailyAt('03:45')->withoutOverlapping()->description('Purge expired archived unattached media assets');
        $schedule->command('media:clean-orphans')->name('media:clean-orphans')->dailyAt('04:30')->withoutOverlapping()->description('Clean unreferenced local media files and expired upload sessions');
        $schedule->command('analytics:prune-events')->name('analytics:prune-events')->dailyAt('04:15')->withoutOverlapping()->description('Prune old diagnostic and visitor analytics events');
        $schedule->command('backup:run')->name('production-backup')->dailyAt('01:30')->withoutOverlapping();
        $schedule->command('backup:clean')->name('production-backup-cleanup')->dailyAt('02:15')->withoutOverlapping();
        $schedule->command('backup:monitor')->name('production-backup-monitor')->dailyAt('02:45')->withoutOverlapping();
        $schedule->call(function () {
            if (\Illuminate\Support\Facades\Schema::hasTable('subscription_coupon_reservations')) {
                \Illuminate\Support\Facades\DB::table('subscription_coupon_reservations')
                    ->where('status', 'pending')->where('expires_at', '<=', now())
                    ->update(['status' => 'expired', 'updated_at' => now()]);
            }
        })->name('expire-subscription-coupon-reservations')->hourly()->withoutOverlapping()->description('Expire unused subscription coupon checkout reservations');

        $schedule->call(function () {
            \App\Models\Device::whereNotNull('session_id')
                ->where('last_activity', '<', now()->subMinutes(config('session.lifetime')))
                ->delete();
        })->everyMinute();
    }

    /**
     * Register the commands for the application.
     *
     * @return void
     */
    protected function commands()
    {
        $this->load(__DIR__.'/Commands');

        require base_path('routes/console.php');
    }
}
