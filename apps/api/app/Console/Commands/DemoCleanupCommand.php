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
        (new DemoContext(datasetId: $datasetId))->assertSafeEnvironment(requirePassword: false);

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
            'web_homepage_config_revisions',
            'analytics_report_runs',
            'admin_media_saved_searches',
            'media_quality_reviews',
            'platform_translation_overrides',
            'platform_feature_flags',
            'admin_automation_executions',
            'admin_automation_rule_versions',
            'admin_automation_rules',
            'admin_privacy_request_events',
            'admin_privacy_requests',
            'admin_security_case_events',
            'admin_security_cases',
            'operations_events',
            'operations_alert_thresholds',
            'playback_diagnostic_events',
            'support_ticket_surveys',
            'support_ticket_notes',
            'support_response_templates',
            'support_sla_policies',
            'user_coupon_redeem',
            'coupon_subscription_plan',
            'trial_redemptions',
            'trial_enrollments',
            'trial_policies',
            'subscription_entitlement_periods',
            'content_acquisition_obligations',
            'content_acquisition_commercials',
            'royalty_disputes',
            'royalty_adjustments',
            'analytics_revenue_snapshots',
            'plan_regional_prices',
            'taxes',
            'payment_reconciliation_runs',
            'payment_disputes',
            'finance_accounting_adjustments',
            'finance_accounting_policies',
            'finance_ap_ar_documents',
            'notifications',
            'visitor_analytics_events',
            'devices',
            'entertainment_views',
            'user_reminder',
            'user_search_histories',
            'user_watch_histories',
            'continue_watch',
            'likes',
            'watchlists',
            'media_asset_tracks',
            'subtitles',
            'entertainment_talent_mapping',
            'entertainment_gener_mapping',
            'clips',
            'banners',
            'homepage_experiments',
            'marketing_campaigns',
            'finance_budget_scopes',
            'finance_expense_claims',
            'subscription_adjustments',
            'commercial_partners',
            'content_acquisition_opportunities',
            'admin_cms_page_revisions',
            'pages',
            'faqs',
            'blogs',
            'custom_ads_setting',
            'vast_ads_setting',
            'admin_content_archive_events',
            'content_suitability_criteria',
            'admin_cms_faq_revisions',
            'admin_vast_campaign_revisions',
            'payment_provider_events',
            'planlimitation_mapping',
            'plan',
            'reviews',
            'content_acquisition_contract_versions',
            'admin_task_comments',
            'admin_recurring_tasks',
            'admin_tasks',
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
            if (($epIds = $ownedIds('subscription_entitlement_periods')) !== []) {
                foreach (array_chunk($epIds, 500) as $chunk) {
                    DB::table('subscription_entitlement_periods')->whereIn('id', $chunk)->delete();
                }
            }
            if (($vpIds = $ownedIds('verified_payments')) !== []) {
                foreach (array_chunk($vpIds, 500) as $chunk) {
                    DB::table('subscription_entitlement_periods')->whereIn('verified_payment_id', $chunk)->delete();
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
                    if (Schema::hasTable('analytics_retention_viewer_reach')) {
                        DB::table('analytics_retention_viewer_reach')->whereIn('content_id', function ($q) use ($chunk): void {
                            $q->select('content_id')->from('playback_sessions')->whereIn('session_id', $chunk);
                        })->delete();
                    }
                }
            }
            if (($custIds = $ownedIds('users')) !== [] && Schema::hasTable('analytics_customer_daily')) {
                foreach (array_chunk($custIds, 500) as $chunk) {
                    DB::table('analytics_customer_daily')->whereIn('user_id', $chunk)->delete();
                }
            }
            if (($entIds = $ownedIds('entertainments')) !== []) {
                foreach (array_chunk($entIds, 500) as $chunk) {
                    DB::table('analytics_content_daily')->whereIn('content_id', $chunk)->delete();
                    DB::table('analytics_daily_viewer_uniques')->whereIn('content_id', $chunk)->delete();
                    DB::table('analytics_content_retention')->whereIn('content_id', $chunk)->delete();
                    DB::table('analytics_content_retention_daily')->whereIn('content_id', $chunk)->delete();
                    DB::table('analytics_retention_viewer_reach')->whereIn('content_id', $chunk)->delete();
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
            if (($oppIds = $ownedIds('content_acquisition_opportunities')) !== []) {
                foreach (array_chunk($oppIds, 500) as $chunk) {
                    DB::table('content_acquisition_negotiation_logs')->whereIn('opportunity_id', $chunk)->delete();
                    DB::table('content_acquisition_contract_versions')->whereIn('opportunity_id', $chunk)->delete();
                }
            }
            if (($partIds = $ownedIds('commercial_partners')) !== []) {
                foreach (array_chunk($partIds, 500) as $chunk) {
                    DB::table('commercial_partner_commissions')->whereIn('partner_id', $chunk)->delete();
                    DB::table('commercial_partner_contacts')->whereIn('partner_id', $chunk)->delete();
                }
            }
            if (($scopeIds = $ownedIds('finance_budget_scopes')) !== []) {
                foreach (array_chunk($scopeIds, 500) as $chunk) {
                    DB::table('finance_budget_versions')->whereIn('scope_id', $chunk)->delete();
                }
            }
            if (($mcIds = $ownedIds('marketing_campaigns')) !== []) {
                foreach (array_chunk($mcIds, 500) as $chunk) {
                    DB::table('marketing_campaign_deliveries')->whereIn('campaign_id', $chunk)->delete();
                }
            }
            if (($pageIds = $ownedIds('pages')) !== []) {
                foreach (array_chunk($pageIds, 500) as $chunk) {
                    DB::table('admin_cms_page_revisions')->whereIn('page_id', $chunk)->delete();
                }
            }
            if (($faqIds = $ownedIds('faqs')) !== []) {
                foreach (array_chunk($faqIds, 500) as $chunk) {
                    DB::table('admin_cms_faq_revisions')->whereIn('faq_id', $chunk)->delete();
                }
            }
            if (($blogIds = $ownedIds('blogs')) !== []) {
                foreach (array_chunk($blogIds, 500) as $chunk) {
                    DB::table('admin_cms_blog_revisions')->whereIn('blog_id', $chunk)->delete();
                }
            }
            if (($vastIds = $ownedIds('vast_ads_setting')) !== []) {
                foreach (array_chunk($vastIds, 500) as $chunk) {
                    DB::table('admin_vast_campaign_revisions')->whereIn('campaign_id', $chunk)->delete();
                }
            }
            if (($taskIds = $ownedIds('admin_tasks')) !== []) {
                foreach (array_chunk($taskIds, 500) as $chunk) {
                    DB::table('admin_task_comments')->whereIn('task_id', $chunk)->delete();
                }
            }
            if (($userIds = $ownedIds('users')) !== []) {
                foreach (array_chunk($userIds, 500) as $chunk) {
                    DB::table('admin_department_staff')->whereIn('user_id', $chunk)->delete();
                    DB::table('marketing_consents')->whereIn('user_id', $chunk)->delete();
                    DB::table('analytics_events')->whereIn('user_id', $chunk)->delete();
                    DB::table('reviews')->whereIn('user_id', $chunk)->delete();
                    DB::table('admin_customer_notes')->whereIn('customer_id', $chunk)->orWhereIn('author_id', $chunk)->delete();
                    DB::table('admin_approval_assignments')->whereIn('assigned_to', $chunk)->orWhereIn('assigned_by', $chunk)->delete();
                    DB::table('admin_content_review_submissions')->whereIn('submitted_by', $chunk)->delete();
                    DB::table('admin_task_comments')->whereIn('author_id', $chunk)->delete();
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
