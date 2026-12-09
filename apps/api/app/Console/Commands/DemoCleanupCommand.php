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
            foreach ($deleteOrder as $table) {
                $ids = DB::table('demo_seed_ownership')
                    ->where('dataset_id', $datasetId)
                    ->where('table_name', $table)
                    ->pluck('record_id')
                    ->all();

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
