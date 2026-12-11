<?php

declare(strict_types=1);

namespace Database\Seeders\Demo;

use Illuminate\Support\Facades\DB;

final class DemoApprovalsTasksPartnersFinanceMarketingSeeder
{
    public function run(DemoContext $ctx): void
    {
        $now = $ctx->asOfUtc;
        $admin = $ctx->entities['admin'];
        $contentMgr = $ctx->entities['staff']['content_manager'];
        $reviewer = $ctx->entities['staff']['content_reviewer'];
        $financeMaker = $ctx->entities['staff']['finance_maker'];
        $financeChecker = $ctx->entities['staff']['finance_checker'];
        $commercialLead = $ctx->entities['staff']['commercial_lead'];
        $marketingLead = $ctx->entities['staff']['marketing_lead'];
        $opsLead = $ctx->entities['staff']['ops_lead'];
        $supportAgent = $ctx->entities['staff']['support_agent'];
        $depts = $ctx->entities['departments'] ?? [];
        $customers = array_values($ctx->entities['customers'] ?? []);
        $subs = $ctx->entities['subscriptions'] ?? [];
        $plans = $ctx->entities['plans'] ?? [];

        // 1. Admin Tasks, Comments, Escalations & Recurring Tasks (/dashboard/tasks/)
        $taskSpecs = [
            ['Verify SSLCOMMERZ settlement line variance', 'open', 'high', -12, $financeMaker->getKey(), $financeChecker->getKey(), $depts['finance'] ?? null],
            ['Complete editorial review for scheduled titles', 'in_progress', 'normal', 24, $contentMgr->getKey(), $reviewer->getKey(), $depts['editorial'] ?? null],
            ['Investigate evening CDN manifest timeout', 'open', 'urgent', -4, $opsLead->getKey(), $opsLead->getKey(), $depts['streaming'] ?? null],
            ['Review Q4 commercial partner commission rates', 'completed', 'normal', -48, $commercialLead->getKey(), $financeChecker->getKey(), $depts['commercial'] ?? null],
        ];
        foreach ($taskSpecs as $idx => [$title, $status, $prio, $dueHours, $creatorId, $assigneeId, $deptId]) {
            $tId = $ctx->deterministicUuid("admin-task:{$idx}");
            DB::table('admin_tasks')->updateOrInsert(
                ['id' => $tId],
                [
                    'title' => $title,
                    'description' => "Operational task fixture: {$title}.",
                    'status' => $status,
                    'priority' => $prio,
                    'due_at' => $now->copy()->addHours($dueHours)->toDateTimeString(),
                    'completed_at' => $status === 'completed' ? $now->copy()->subHours(6)->toDateTimeString() : null,
                    'created_by' => $creatorId,
                    'assigned_to' => $assigneeId,
                    'department_id' => $deptId,
                    'created_at' => $now->copy()->subDays(3)->toDateTimeString(),
                    'updated_at' => $now->toDateTimeString(),
                ]
            );
            $ctx->track('admin_tasks', $tId, 'tasks');

            if ($idx === 0) {
                $cId = $ctx->deterministicUuid("task-comment:{$idx}");
                DB::table('admin_task_comments')->updateOrInsert(
                    ['id' => $cId],
                    [
                        'task_id' => $tId,
                        'author_id' => $financeChecker->getKey(),
                        'body' => 'Cross-checking bank_tran_id against sandbox batch.',
                        'created_at' => $now->copy()->subHours(5)->toDateTimeString(),
                    ]
                );
                $ctx->track('admin_task_comments', $cId, 'tasks');
            }
        }

        $recId = $ctx->deterministicUuid('recurring-task:weekly-reconcile');
        DB::table('admin_recurring_tasks')->updateOrInsert(
            ['id' => $recId],
            [
                'title' => 'Weekly SSLCOMMERZ Settlement Reconciliation',
                'cadence' => 'weekly',
                'priority' => 'high',
                'assigned_to' => $financeMaker->getKey(),
                'next_run_at' => $now->copy()->addDays(3)->toDateTimeString(),
                'is_active' => 1,
                'created_by' => $financeChecker->getKey(),
                'created_at' => $now->copy()->subDays(14)->toDateTimeString(),
                'updated_at' => $now->toDateTimeString(),
            ]
        );
        $ctx->track('admin_recurring_tasks', $recId, 'tasks');

        // 2. Approval Policies & Central Approval Assignments (/dashboard/approvals/)
        foreach (['content', 'refunds', 'cms_pages', 'finance_budgets'] as $dom) {
            $polId = DB::table('admin_approval_policies')->where('domain', $dom)->value('id')
                ?: $ctx->deterministicUuid("approval-policy:{$dom}");
            DB::table('admin_approval_policies')->updateOrInsert(
                ['domain' => $dom],
                [
                    'id' => $polId,
                    'default_sla_hours' => 24,
                    'escalation_role' => 'super-admin',
                    'is_active' => 1,
                    'updated_by' => $admin->getKey(),
                    'created_at' => $now->copy()->subDays(30)->toDateTimeString(),
                    'updated_at' => $now->toDateTimeString(),
                ]
            );
        }

        $ownedReviewIds = $ctx->ownedIds('admin_content_review_submissions');
        $inReviewContentIds = $ownedReviewIds !== []
            ? DB::table('admin_content_review_submissions')
                ->whereIn('id', $ownedReviewIds)
                ->where('status', 'in_review')
                ->limit(3)
                ->pluck('id')
            : collect();
        foreach ($inReviewContentIds as $subId) {
            DB::table('admin_approval_assignments')->updateOrInsert(
                ['domain' => 'content', 'subject_id' => (string) $subId],
                [
                    'id' => $ctx->deterministicUuid("assign:content:{$subId}"),
                    'assigned_to' => $reviewer->getKey(),
                    'assigned_by' => $admin->getKey(),
                    'created_at' => $now->copy()->subDay()->toDateTimeString(),
                    'updated_at' => $now->toDateTimeString(),
                ]
            );
        }

        // Pending refund for approval inbox
        $firstVp = $ctx->entities['verified_payments'][0]['id'] ?? null;
        if ($firstVp) {
            $pendingRefundIdem = $ctx->deterministicUuid('refund:pending-approval');
            DB::table('refund_requests')->updateOrInsert(
                ['idempotency_key' => $pendingRefundIdem],
                [
                    'verified_payment_id' => $firstVp,
                    'amount_minor' => 19900,
                    'currency' => 'BDT',
                    'reason' => 'Pending partial refund awaiting Finance Checker approval.',
                    'status' => 'pending',
                    'requested_by' => $financeMaker->getKey(),
                    'created_at' => $now->copy()->subHours(6)->toDateTimeString(),
                    'updated_at' => $now->toDateTimeString(),
                ]
            );
        }

        // 3. Customer 360 Notes (/dashboard/support/customer-360/)
        foreach (array_slice($customers, 0, 5) as $idx => $cust) {
            $uid = $cust['user']->getKey();
            DB::table('admin_customer_notes')->updateOrInsert(
                ['customer_id' => $uid, 'author_id' => $supportAgent->getKey()],
                [
                    'note' => "Demo CRM note #{$idx}: verified household preferences and SSLCOMMERZ receipt.",
                    'created_at' => $now->copy()->subDays(3)->toDateTimeString(),
                    'updated_at' => $now->toDateTimeString(),
                ]
            );
        }

        // 4. Commercial Partners (/dashboard/partners/)
        $partners = [
            ['Bengal Distribution Network', 'Bangladesh', 'approved'],
            ['Sylhet ISP & Telco Bundle Partner', 'Bangladesh', 'approved'],
            ['Chattogram Digital Reseller', 'Bangladesh', 'pending_approval'],
        ];
        foreach ($partners as $idx => [$pName, $country, $pStatus]) {
            $pId = $ctx->deterministicUuid("comm-partner:{$idx}");
            DB::table('commercial_partners')->updateOrInsert(
                ['id' => $pId],
                [
                    'legal_name' => "{$pName} Ltd.",
                    'display_name' => $pName,
                    'partner_type' => $idx === 1 ? 'telco' : 'distributor',
                    'country_code' => 'BD',
                    'overview' => "Synthetic partner fixture for {$pName}.",
                    'status' => $pStatus,
                    'submission_reason' => 'Bangladesh distribution expansion.',
                    'created_by' => $commercialLead->getKey(),
                    'submitted_by' => $commercialLead->getKey(),
                    'reviewed_by' => $pStatus === 'approved' ? $financeChecker->getKey() : null,
                    'submitted_at' => $now->copy()->subDays(10)->toDateTimeString(),
                    'reviewed_at' => $pStatus === 'approved' ? $now->copy()->subDays(7)->toDateTimeString() : null,
                    'created_at' => $now->copy()->subDays(10)->toDateTimeString(),
                    'updated_at' => $now->toDateTimeString(),
                ]
            );
            $ctx->track('commercial_partners', $pId, 'partners');

            $contactId = $ctx->deterministicUuid("comm-partner-contact:{$idx}");
            DB::table('commercial_partner_contacts')->updateOrInsert(
                ['id' => $contactId],
                [
                    'partner_id' => $pId,
                    'name' => "Partner Contact {$idx}",
                    'role_title' => 'Commercial Director',
                    'email' => "partner{$idx}@example.test",
                    'is_primary' => 1,
                    'created_at' => $now->copy()->subDays(10)->toDateTimeString(),
                    'updated_at' => $now->toDateTimeString(),
                ]
            );

            $commId = $ctx->deterministicUuid("comm-partner-comm:{$idx}");
            DB::table('commercial_partner_commissions')->updateOrInsert(
                ['id' => $commId],
                [
                    'partner_id' => $pId,
                    'commission_type' => 'percentage',
                    'rate_bps' => 1200, // 12%
                    'currency' => 'BDT',
                    'effective_from' => $ctx->asOfDhaka->copy()->subDays(30)->toDateString(),
                    'status' => $pStatus === 'approved' ? 'active' : 'pending_approval',
                    'created_by' => $commercialLead->getKey(),
                    'approved_by' => $pStatus === 'approved' ? $financeChecker->getKey() : null,
                    'approved_at' => $pStatus === 'approved' ? $now->copy()->subDays(6)->toDateTimeString() : null,
                    'created_at' => $now->copy()->subDays(8)->toDateTimeString(),
                    'updated_at' => $now->toDateTimeString(),
                ]
            );
        }

        // 5. Subscription Adjustments (/dashboard/subscriptions/adjustments/)
        foreach (array_slice($subs, 0, min(3, count($subs))) as $idx => $sub) {
            $adjId = $ctx->deterministicUuid("sub-adj:{$sub['id']}");
            $status = $idx === 0 ? 'pending_approval' : 'applied';
            DB::table('subscription_adjustments')->updateOrInsert(
                ['idempotency_key' => $adjId],
                [
                    'id' => $adjId,
                    'user_id' => $sub['user_id'],
                    'subscription_id' => $sub['id'],
                    'plan_id' => $sub['plan_id'],
                    'adjustment_type' => $idx === 1 ? 'complimentary_grant' : 'extension',
                    'days' => 7,
                    'reason' => 'Goodwill service recovery extension (demo).',
                    'status' => $status,
                    'submitted_by' => $supportAgent->getKey(),
                    'reviewed_by' => $status === 'applied' ? $financeChecker->getKey() : null,
                    'reviewed_at' => $status === 'applied' ? $now->copy()->subDay()->toDateTimeString() : null,
                    'applied_at' => $status === 'applied' ? $now->copy()->subDay()->toDateTimeString() : null,
                    'created_at' => $now->copy()->subDays(2)->toDateTimeString(),
                    'updated_at' => $now->toDateTimeString(),
                ]
            );
            $ctx->track('subscription_adjustments', $adjId, 'sub_adjustments');
        }

        // 6. Finance Expense Claims (/dashboard/finance/expenses/)
        $expenses = [
            ['Cloudflare CDN Bangladesh Edge', 'INV-CDN-2026-12', 'cdn_delivery', 8500000, 'paid'],
            ['Bangla Subtitle Localization Studio', 'INV-SUB-2026-12', 'localization', 3200000, 'approved'],
            ['Ramadan Digital Campaign Spend', 'INV-MKT-2026-12', 'marketing', 4500000, 'pending_approval'],
        ];
        foreach ($expenses as $idx => [$sup, $invNo, $cat, $amtMinor, $st]) {
            $expId = $ctx->deterministicUuid("expense:{$invNo}");
            if (! DB::table('finance_expense_claims')->where('idempotency_key', $expId)->exists()) {
                DB::table('finance_expense_claims')->insert([
                    'id' => $expId,
                    'idempotency_key' => $expId,
                    'supplier_name' => $sup,
                    'supplier_invoice_number' => $invNo,
                    'supplier_invoice_key' => hash('sha256', $invNo),
                    'category' => $cat,
                    'description' => "Monthly {$cat} expense claim fixture.",
                    'amount_minor' => $amtMinor,
                    'currency' => 'BDT',
                    'incurred_on' => $ctx->asOfDhaka->copy()->subDays(5 - $idx)->toDateString(),
                    'submission_reason' => 'Routine monthly operational invoice.',
                    'status' => $st,
                    'request_hash' => hash('sha256', "{$sup}:{$invNo}"),
                    'submitted_by' => $financeMaker->getKey(),
                    'reviewed_by' => $st !== 'pending_approval' ? $financeChecker->getKey() : null,
                    'reviewed_at' => $st !== 'pending_approval' ? $now->copy()->subDays(2)->toDateTimeString() : null,
                    'paid_at' => $st === 'paid' ? $now->copy()->subDay()->toDateTimeString() : null,
                    'paid_by' => $st === 'paid' ? $financeChecker->getKey() : null,
                    'payment_reference' => $st === 'paid' ? "PAY-{$invNo}" : null,
                    'created_at' => $now->copy()->subDays(4)->toDateTimeString(),
                    'updated_at' => $now->toDateTimeString(),
                ]);
                $ctx->track('finance_expense_claims', $expId, 'expenses');
            }
        }

        // 7. Finance Budgets (/dashboard/finance/budgets/)
        $period = $ctx->asOfDhaka->format('Y-m');
        $budgets = [
            ['content_acquisition', 50000000, 'approved'],
            ['marketing', 15000000, 'approved'],
            ['infrastructure', 20000000, 'pending_approval'],
        ];
        foreach ($budgets as $idx => [$cat, $amtMinor, $st]) {
            $scopeId = DB::table('finance_budget_scopes')->where('period', $period)->where('category', $cat)->value('id')
                ?: $ctx->deterministicUuid("budget-scope:{$period}:{$cat}");
            DB::table('finance_budget_scopes')->updateOrInsert(
                ['period' => $period, 'category' => $cat, 'currency' => 'BDT'],
                [
                    'id' => $scopeId,
                    'next_revision' => 2,
                    'created_at' => $now->copy()->subDays(15)->toDateTimeString(),
                    'updated_at' => $now->toDateTimeString(),
                ]
            );
            $ctx->track('finance_budget_scopes', $scopeId, 'budgets');

            $verId = $ctx->deterministicUuid("budget-ver:{$period}:{$cat}:1");
            DB::table('finance_budget_versions')->insertOrIgnore([
                'id' => $verId,
                'idempotency_key' => $verId,
                'scope_id' => $scopeId,
                'revision' => 1,
                'amount_minor' => $amtMinor,
                'status' => $st,
                'submission_reason' => "Monthly {$cat} budget allocation.",
                'request_hash' => hash('sha256', "{$scopeId}:1:{$amtMinor}"),
                'submitted_by' => $financeMaker->getKey(),
                'reviewed_by' => $st === 'approved' ? $financeChecker->getKey() : null,
                'reviewed_at' => $st === 'approved' ? $now->copy()->subDays(10)->toDateTimeString() : null,
                'created_at' => $now->copy()->subDays(12)->toDateTimeString(),
                'updated_at' => $now->toDateTimeString(),
            ]);
        }

        // 8. Marketing Campaigns, Deliveries & Homepage Experiments (/dashboard/marketing/)
        $couponId = $ctx->entities['coupons'][0]['id'] ?? null;
        $campaigns = [
            ['Bangladesh Family Streaming Launch', 'demo-bd-family-launch', 'acquisition', 'email', 'published', 'all_registered'],
            ['Prepaid Renewal Reminder Push', 'demo-renewal-push', 'retention', 'push', 'published', 'expiring_subscribers'],
            ['Win-Back Documentary Spotlight', 'demo-winback-docs', 'winback', 'email', 'pending_approval', 'churned'],
        ];
        foreach ($campaigns as $idx => [$cName, $cSlug, $kind, $chan, $cStatus, $seg]) {
            $campId = DB::table('marketing_campaigns')->where('slug', $cSlug)->value('id');
            if (! $campId) {
                $campId = (int) DB::table('marketing_campaigns')->insertGetId([
                    'name' => $cName,
                    'slug' => $cSlug,
                    'kind' => $kind,
                    'channel' => $chan,
                    'status' => $cStatus,
                    'audience_segment' => $seg,
                    'subject' => "{$cName} — NOOR Islamic Cinema",
                    'body' => "Explore curated Islamic documentaries and family dramas in Bangla and English.",
                    'call_to_action' => 'Watch Now',
                    'destination_url' => 'https://noor.example.test/browse',
                    'coupon_id' => $couponId,
                    'variant_b' => json_encode(['subject' => "{$cName} (20% Off with DEMO20)"]),
                    'variant_b_percent' => 50,
                    'created_by' => $marketingLead->getKey(),
                    'approved_by' => $cStatus === 'published' ? $reviewer->getKey() : null,
                    'approved_at' => $cStatus === 'published' ? $now->copy()->subDays(8)->toDateTimeString() : null,
                    'published_at' => $cStatus === 'published' ? $now->copy()->subDays(7)->toDateTimeString() : null,
                    'created_at' => $now->copy()->subDays(10)->toDateTimeString(),
                    'updated_at' => $now->toDateTimeString(),
                ]);
                $ctx->track('marketing_campaigns', $campId, 'marketing');
            }

            if ($cStatus === 'published') {
                foreach (array_slice($customers, 0, 8) as $cIdx => $cust) {
                    $uid = $cust['user']->getKey();
                    DB::table('marketing_campaign_deliveries')->insertOrIgnore([
                        'campaign_id' => $campId,
                        'user_id' => $uid,
                        'channel' => $chan,
                        'variant' => $cIdx % 2 === 0 ? 'A' : 'B',
                        'status' => $cIdx % 4 === 0 ? 'clicked' : 'sent',
                        'sent_at' => $now->copy()->subDays(6)->toDateTimeString(),
                        'opened_at' => $cIdx % 2 === 0 ? $now->copy()->subDays(5)->toDateTimeString() : null,
                        'clicked_at' => $cIdx % 4 === 0 ? $now->copy()->subDays(5)->toDateTimeString() : null,
                        'tracking_token_hash' => hash('sha256', "trk:{$campId}:{$uid}"),
                        'unsubscribe_token_hash' => hash('sha256', "unsub:{$campId}:{$uid}"),
                        'created_at' => $now->copy()->subDays(6)->toDateTimeString(),
                        'updated_at' => $now->toDateTimeString(),
                    ]);
                }
            }
        }

        $expId = $ctx->deterministicUuid('hp-exp:bd-web');
        DB::table('homepage_experiments')->updateOrInsert(
            ['id' => $expId],
            [
                'name' => 'Bangladesh Web Hero Layout A/B (Demo)',
                'target_region' => 'BD',
                'target_device' => 'web',
                'traffic_split_pct' => 50,
                'variant_a' => json_encode(['hero_style' => 'editorial_featured']),
                'variant_b' => json_encode(['hero_style' => 'trending_carousel']),
                'status' => 'active',
                'created_by' => $marketingLead->getKey(),
                'created_at' => $now->copy()->subDays(10)->toDateTimeString(),
                'updated_at' => $now->toDateTimeString(),
            ]
        );
        $ctx->track('homepage_experiments', $expId, 'marketing');
    }
}
