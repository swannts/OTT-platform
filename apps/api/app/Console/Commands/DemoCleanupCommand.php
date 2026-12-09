<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Database\Seeders\Demo\DemoContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class DemoCleanupCommand extends Command
{
    protected $signature = 'demo:cleanup
        {--dataset=noor-enterprise-demo-v1 : Dataset ownership identifier to clean up}
        {--preview : Preview affected record counts without deleting}
        {--force : Execute deletion of tracked demo-owned records}';

    protected $description = 'Safely remove only records owned by a specific synthetic demo dataset (local/testing only)';

    public function handle(): int
    {
        $datasetId = (string) $this->option('dataset');
        (new DemoContext(datasetId: $datasetId))->assertSafeEnvironment();

        $counts = DB::table('demo_seed_ownership')
            ->where('dataset_id', $datasetId)
            ->selectRaw('table_name, COUNT(*) as total')
            ->groupBy('table_name')
            ->orderBy('table_name')
            ->pluck('total', 'table_name')
            ->all();

        if ($this->option('preview') || ! $this->option('force')) {
            $this->info("Preview for dataset '{$datasetId}' (pass --force to execute):");
            $this->line(json_encode($counts, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        }

        // Delete in child-before-parent order
        $deleteOrder = [
            'analytics_alert_rules',
            'analytics_dashboard_views',
            'analytics_content_cost_allocations',
            'royalty_statements',
            'royalty_rules',
            'finance_gl_entries',
            'finance_settlement_batches',
            'ad_invoices',
            'ad_display_campaigns',
            'ad_advertisers',
            'ad_agencies',
            'support_tickets',
            'coupons',
            'playback_sessions',
            'pay_per_views',
            'verified_payments',
            'subscriptions',
            'user_multi_profiles',
            'content_rights_contracts',
            'content_acquisition_licensors',
            'episodes',
            'seasons',
            'videos',
            'entertainments',
            'live_tv_channel',
            'live_tv_category',
            'media_assets',
            'admin_access_review_campaign_items',
            'admin_access_review_campaigns',
            'admin_approval_delegations',
            'admin_temporary_permissions',
            'admin_departments',
            'cast_crew',
            'genres',
            'security_cases',
            'users',
        ];

        $deleted = [];
        DB::transaction(function () use ($datasetId, $deleteOrder, &$deleted): void {
            $ownedIds = function (string $table) use ($datasetId): array {
                return DB::table('demo_seed_ownership')
                    ->where('dataset_id', $datasetId)
                    ->where('table_name', $table)
                    ->pluck('record_id')
                    ->all();
            };

            // Clean child rows tied to demo-owned parents before deleting parents (preserving FK integrity)
            if (($vpIds = $ownedIds('verified_payments')) !== []) {
                foreach (array_chunk($vpIds, 500) as $chunk) {
                    DB::table('refund_requests')->whereIn('verified_payment_id', $chunk)->delete();
                    DB::table('finance_settlement_lines')->whereIn('verified_payment_id', $chunk)->delete();
                }
            }
            if (($batchIds = $ownedIds('finance_settlement_batches')) !== []) {
                foreach (array_chunk($batchIds, 500) as $chunk) {
                    DB::table('finance_settlement_lines')->whereIn('batch_id', $chunk)->delete();
                }
            }
            if (($campIds = $ownedIds('ad_display_campaigns')) !== []) {
                foreach (array_chunk($campIds, 500) as $chunk) {
                    DB::table('ad_delivery_events')->whereIn('campaign_id', $chunk)->delete();
                    DB::table('ad_delivery_tokens')->whereIn('campaign_id', $chunk)->delete();
                }
            }
            if (($subIds = $ownedIds('subscriptions')) !== []) {
                foreach (array_chunk($subIds, 500) as $chunk) {
                    DB::table('governed_entitlement_periods')->whereIn('subscription_id', $chunk)->delete();
                    DB::table('subscription_coupon_reservations')->whereIn('subscription_id', $chunk)->delete();
                }
            }
            if (($pbIds = $ownedIds('playback_sessions')) !== []) {
                foreach (array_chunk($pbIds, 500) as $chunk) {
                    DB::table('analytics_events')->whereIn('playback_session_id', $chunk)->delete();
                    DB::table('analytics_session_rollups')->whereIn('playback_session_id', $chunk)->delete();
                }
            }
            if (($chIds = $ownedIds('live_tv_channel')) !== []) {
                foreach (array_chunk($chIds, 500) as $chunk) {
                    DB::table('live_tv_stream_content_mapping')->whereIn('tv_channel_id', $chunk)->delete();
                    DB::table('live_tv_program_schedules')->whereIn('channel_id', $chunk)->delete();
                }
            }
            if (($assetIds = $ownedIds('media_assets')) !== []) {
                foreach (array_chunk($assetIds, 500) as $chunk) {
                    DB::table('media_processing_jobs')->whereIn('media_asset_id', $chunk)->delete();
                }
            }
            if (($userIds = $ownedIds('users')) !== []) {
                foreach (array_chunk($userIds, 500) as $chunk) {
                    DB::table('admin_department_staff')->whereIn('user_id', $chunk)->delete();
                    DB::table('marketing_consents')->whereIn('user_id', $chunk)->delete();
                    DB::table('analytics_events')->whereIn('user_id', $chunk)->delete();
                    DB::table('reviews')->whereIn('user_id', $chunk)->delete();
                    DB::table('admin_content_review_submissions')->whereIn('submitted_by', $chunk)->delete();
                    DB::table('admin_tasks')->whereIn('created_by', $chunk)->orWhereIn('assigned_to', $chunk)->delete();
                    DB::table('analytics_alert_events')->whereIn('acknowledged_by', $chunk)->orWhereIn('resolved_by', $chunk)->update(['acknowledged_by' => null, 'resolved_by' => null]);
                }
            }
            if (($ruleIds = $ownedIds('analytics_alert_rules')) !== []) {
                foreach (array_chunk($ruleIds, 500) as $chunk) {
                    DB::table('analytics_alert_events')->whereIn('rule_id', $chunk)->delete();
                }
            }

            foreach ($deleteOrder as $table) {
                $ids = $ownedIds($table);

                if ($ids === []) {
                    continue;
                }

                $pk = match ($table) {
                    'playback_sessions' => 'session_id',
                    'support_tickets' => 'public_id',
                    default => 'id',
                };

                $count = 0;
                foreach (array_chunk($ids, 500) as $chunk) {
                    $count += DB::table($table)->whereIn($pk, $chunk)->delete();
                }
                $deleted[$table] = $count;
            }

            DB::table('demo_seed_ownership')->where('dataset_id', $datasetId)->delete();
        });

        $this->info("Cleaned up demo dataset '{$datasetId}':");
        $this->line(json_encode($deleted, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}
