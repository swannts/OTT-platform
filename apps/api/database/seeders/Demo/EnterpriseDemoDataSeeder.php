<?php

declare(strict_types=1);

namespace Database\Seeders\Demo;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class EnterpriseDemoDataSeeder extends Seeder
{
    public function run(
        string $profile = 'small',
        int $seed = 2026,
        ?string $asOf = null,
        ?int $days = null,
        string $datasetId = 'noor-enterprise-demo-v1',
        ?string $onlyModule = null,
        bool $skipMedia = false,
        bool $skipAnalytics = false,
    ): array {
        $ctx = new DemoContext(
            datasetId: $datasetId,
            datasetVersion: '1.0',
            profile: $profile,
            seed: $seed,
            asOfDate: $asOf,
            days: $days,
        );

        $runId = (string) Str::uuid7();
        $startedAt = now('UTC');
        DB::table('demo_seed_runs')->insert([
            'id' => $runId,
            'dataset_id' => $ctx->datasetId,
            'dataset_version' => $ctx->datasetVersion,
            'profile' => $ctx->profile,
            'random_seed' => $ctx->seed,
            'as_of_date' => $ctx->asOfDhaka->toDateString(),
            'status' => 'running',
            'started_at' => $startedAt->toDateTimeString(),
            'created_at' => $startedAt->toDateTimeString(),
            'updated_at' => $startedAt->toDateTimeString(),
        ]);

        $completed = [];
        $modules = [
            'reference' => fn () => (new DemoReferenceDataSeeder())->run($ctx),
            'organization' => fn () => (new DemoOrganizationSeeder())->run($ctx),
            'catalog_media' => fn () => (new DemoCatalogAndMediaSeeder())->run($ctx, $skipMedia),
            'commercial_rights' => fn () => (new DemoCommercialAndRightsSeeder())->run($ctx),
            'customers_subs' => fn () => (new DemoCustomerAndSubscriptionSeeder())->run($ctx),
            'payments_ppv' => fn () => (new DemoPaymentAndPpvSeeder())->run($ctx),
            'playback_analytics' => fn () => (new DemoPlaybackAndAnalyticsSeeder())->run($ctx, $skipAnalytics),
            'livetv_ad_marketing_support' => fn () => (new DemoLiveTvAdMarketingSupportSeeder())->run($ctx),
            'cms_ads_acquisition' => fn () => (new DemoCmsAdsAcquisitionSeeder())->run($ctx),
            'finance_governance_ops' => fn () => (new DemoFinanceGovernanceOpsSeeder())->run($ctx, $skipAnalytics),
            'approvals_tasks_partners_finance_marketing' => fn () => (new DemoApprovalsTasksPartnersFinanceMarketingSeeder())->run($ctx),
            'web_engagement_mappings' => fn () => (new DemoWebEngagementAndMappingsSeeder())->run($ctx),
            'finance_commercial_extended' => fn () => (new DemoFinanceCommercialExtendedSeeder())->run($ctx),
            'governance_qoe_platform' => fn () => (new DemoGovernanceQoePlatformSeeder())->run($ctx),
        ];

        try {
            foreach ($modules as $name => $runner) {
                if ($onlyModule !== null && $onlyModule !== '' && $onlyModule !== $name && ! in_array($name, ['reference', 'organization'], true)) {
                    continue;
                }
                $runner();
                $completed[] = $name;
            }
            $ctx->flushOwnership();

            $finishedAt = now('UTC');
            DB::table('demo_seed_runs')->where('id', $runId)->update([
                'status' => 'completed',
                'completed_modules' => json_encode($completed),
                'blocked_modules' => json_encode([]),
                'summary' => json_encode($ctx->counters),
                'finished_at' => $finishedAt->toDateTimeString(),
                'updated_at' => $finishedAt->toDateTimeString(),
            ]);

            return [
                'run_id' => $runId,
                'dataset_id' => $ctx->datasetId,
                'profile' => $ctx->profile,
                'completed_modules' => $completed,
                'counters' => $ctx->counters,
            ];
        } catch (\Throwable $e) {
            $ctx->flushOwnership();
            DB::table('demo_seed_runs')->where('id', $runId)->update([
                'status' => 'failed',
                'completed_modules' => json_encode($completed),
                'summary' => json_encode(['error' => $e->getMessage()]),
                'finished_at' => now('UTC')->toDateTimeString(),
                'updated_at' => now('UTC')->toDateTimeString(),
            ]);
            throw $e;
        }
    }
}
