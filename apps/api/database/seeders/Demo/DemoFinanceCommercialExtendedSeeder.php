<?php

declare(strict_types=1);

namespace Database\Seeders\Demo;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class DemoFinanceCommercialExtendedSeeder
{
    public function run(DemoContext $ctx): void
    {
        $now = $ctx->asOfUtc->toDateTimeString();
        $admin = $ctx->entities['admin'];
        $adminId = $admin->getKey();
        $financeMaker = $ctx->entities['staff']['finance_maker'] ?? $admin;
        $financeChecker = $ctx->entities['staff']['finance_checker'] ?? $admin;
        $commercialLead = $ctx->entities['staff']['commercial_lead'] ?? $admin;
        $period = $ctx->asOfDhaka->format('Y-m');

        $payments = array_values($ctx->entities['verified_payments'] ?? []);
        $subscriptions = array_values($ctx->entities['subscriptions'] ?? []);
        $customers = array_values($ctx->entities['customers'] ?? []);
        $movies = array_values($ctx->entities['movies'] ?? []);

        // 1. finance_ap_ar_documents (UUID PK)
        if (Schema::hasTable('finance_ap_ar_documents')) {
            $docs = [
                ['ap', 'AP-2026-001', 'Bengal Studio Licensing Ltd.', 4500000, 675000, 'approved'],
                ['ap', 'AP-2026-002', 'Dhaka Cloud & CDN Services', 2200000, 330000, 'pending_approval'],
                ['ar', 'AR-2026-001', 'Bengal Halal Foods Ltd.', 1800000, 270000, 'approved'],
                ['ar', 'AR-2026-002', 'Grameen Digital Media Agency', 950000, 142500, 'pending_approval'],
            ];
            foreach ($docs as $idx => [$type, $num, $party, $subMinor, $taxMinor, $status]) {
                $id = $ctx->deterministicUuid("ap-ar:{$num}");
                if (! DB::table('finance_ap_ar_documents')->where('id', $id)->exists()) {
                    DB::table('finance_ap_ar_documents')->insert([
                        'id' => $id,
                        'doc_type' => $type,
                        'doc_number' => $num,
                        'counterparty_name' => $party,
                        'counterparty_ref' => "REF-{$num}",
                        'currency' => 'BDT',
                        'subtotal_minor' => $subMinor,
                        'tax_minor' => $taxMinor,
                        'total_minor' => $subMinor + $taxMinor,
                        'settled_minor' => 0,
                        'status' => $status,
                        'due_date' => $ctx->asOfDhaka->copy()->addDays(15 + $idx * 5)->toDateString(),
                        'period' => $period,
                        'submitted_by' => $financeMaker->getKey(),
                        'reviewed_by' => $status === 'approved' ? $financeChecker->getKey() : null,
                        'reviewed_at' => $status === 'approved' ? $now : null,
                        'review_note' => $status === 'approved' ? 'Verified demo invoice schedule.' : null,
                        'idempotency_key' => "demo-apar-{$num}",
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                    $ctx->track('finance_ap_ar_documents', $id);
                }
            }
        }

        // 2. finance_accounting_policies (UUID PK)
        if (Schema::hasTable('finance_accounting_policies')) {
            $policies = [
                ['vat_rate_bd_bps', ['bps' => 1500], 'Standard Bangladesh VAT rate (15.00%)'],
                ['revenue_recognition_mode', ['mode' => 'cash_basis_prepaid'], 'Bangladesh BDT prepaid cash & settlement reporting'],
                ['settlement_tolerance_minor', ['minor' => 100], 'Allowed rounding variance in BDT paisa per batch'],
            ];
            foreach ($policies as [$key, $val, $desc]) {
                $id = $ctx->deterministicUuid("acct-policy:{$key}");
                DB::table('finance_accounting_policies')->updateOrInsert(['policy_key' => $key], [
                    'id' => $id,
                    'policy_value' => json_encode($val, JSON_THROW_ON_ERROR),
                    'description' => $desc,
                    'updated_by' => $financeChecker->getKey(),
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                $ctx->track('finance_accounting_policies', $id);
            }
        }

        // 3. finance_accounting_adjustments (UUID PK)
        if (Schema::hasTable('finance_accounting_adjustments')) {
            $adjId = $ctx->deterministicUuid("acct-adj:{$period}:1");
            if (! DB::table('finance_accounting_adjustments')->where('id', $adjId)->exists()) {
                DB::table('finance_accounting_adjustments')->insert([
                    'id' => $adjId,
                    'period' => $period,
                    'entry_date' => $ctx->asOfDhaka->toDateString(),
                    'adjustment_type' => 'accrual',
                    'currency' => 'BDT',
                    'reason' => 'Month-end SSLCOMMERZ gateway fee accrual (synthetic demo)',
                    'lines' => json_encode([
                        ['account' => '5100-Gateway-Fees', 'debit_minor' => 15000, 'credit_minor' => 0],
                        ['account' => '2100-Accrued-Payables', 'debit_minor' => 0, 'credit_minor' => 15000],
                    ], JSON_THROW_ON_ERROR),
                    'total_minor' => 15000,
                    'status' => 'approved',
                    'submitted_by' => $financeMaker->getKey(),
                    'reviewed_by' => $financeChecker->getKey(),
                    'reviewed_at' => $now,
                    'review_note' => 'Balanced accrual verified.',
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                $ctx->track('finance_accounting_adjustments', $adjId);
            }
        }

        // 4. payment_disputes & payment_reconciliation_runs (int AI PK)
        $paidSlice = array_slice($payments, 0, 5);
        foreach ($paidSlice as $pIdx => $vp) {
            if (Schema::hasTable('payment_disputes') && $pIdx < 2) {
                $provRef = "demo-dispute-{$pIdx}";
                $existingPdId = DB::table('payment_disputes')->where('provider_dispute_id', $provRef)->value('id');
                if (! $existingPdId) {
                    $pdId = DB::table('payment_disputes')->insertGetId([
                        'gateway' => 'sslcommerz',
                        'provider_dispute_id' => $provRef,
                        'provider_reference' => $vp['ref'] ?? $provRef,
                        'verified_payment_id' => $vp['id'],
                        'amount_minor' => $vp['amount_minor'],
                        'currency' => 'BDT',
                        'status' => $pIdx === 0 ? 'under_review' : 'won',
                        'reason' => 'Customer card issuer inquiry (demo)',
                        'evidence_due_at' => $ctx->asOfUtc->copy()->addDays(7)->toDateTimeString(),
                        'resolved_at' => $pIdx === 1 ? $now : null,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                    $ctx->track('payment_disputes', (string) $pdId);
                }
            }

            if (Schema::hasTable('payment_reconciliation_runs')) {
                $existingPr = DB::table('payment_reconciliation_runs')->where('verified_payment_id', $vp['id'])->value('id');
                if (! $existingPr) {
                    $prId = DB::table('payment_reconciliation_runs')->insertGetId([
                        'verified_payment_id' => $vp['id'],
                        'performed_by' => $financeChecker->getKey(),
                        'provider_status' => 'VALIDATED',
                        'provider_amount_minor' => $vp['amount_minor'],
                        'provider_currency' => 'BDT',
                        'provider_refunded_minor' => 0,
                        'local_refunded_minor' => 0,
                        'amount_matches' => 1,
                        'currency_matches' => 1,
                        'status_matches' => 1,
                        'refunds_match' => 1,
                        'result' => 'matched',
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                    $ctx->track('payment_reconciliation_runs', (string) $prId);
                }
            }
        }

        // 5. taxes & plan_regional_prices (int AI PK)
        if (Schema::hasTable('taxes')) {
            foreach ([['BD VAT', 'percentage', 15.0], ['Supplementary Duty', 'percentage', 5.0]] as [$tName, $tType, $tVal]) {
                $existingTax = DB::table('taxes')->where('title', $tName)->value('id');
                if (! $existingTax) {
                    $tId = DB::table('taxes')->insertGetId([
                        'title' => $tName,
                        'type' => $tType,
                        'value' => $tVal,
                        'status' => 1,
                        'created_by' => $adminId,
                        'updated_by' => $adminId,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                    $ctx->track('taxes', (string) $tId);
                }
            }
        }

        $planRows = collect($ctx->entities['plans'] ?? [])->map(fn (array $p): object => (object) $p)->values();
        if (Schema::hasTable('plan_regional_prices')) {
            foreach ($planRows as $pr) {
                $existingRp = DB::table('plan_regional_prices')->where('plan_id', $pr->id)->where('country_code', 'BD')->value('id');
                if (! $existingRp) {
                    $rpId = DB::table('plan_regional_prices')->insertGetId([
                        'plan_id' => $pr->id,
                        'country_code' => 'BD',
                        'currency_code' => 'BDT',
                        'amount' => $pr->price ?? 0,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                    $ctx->track('plan_regional_prices', (string) $rpId);
                }
            }
        }

        // 6. analytics_revenue_snapshots (UUID PK)
        if (Schema::hasTable('analytics_revenue_snapshots') && $movies !== []) {
            foreach (array_slice($movies, 0, 6) as $mIdx => $mov) {
                $snapId = $ctx->deterministicUuid("rev-snap:{$period}:movie:{$mov['id']}");
                if (! DB::table('analytics_revenue_snapshots')->where('id', $snapId)->exists()) {
                    DB::table('analytics_revenue_snapshots')->insert([
                        'id' => $snapId,
                        'period' => $period,
                        'policy_key' => 'watch_time_proportional_v1',
                        'policy_version' => 1,
                        'content_type' => 'movie',
                        'content_id' => $mov['id'],
                        'currency' => 'BDT',
                        'direct_revenue_minor' => ($mIdx + 1) * 45000,
                        'attributed_subscription_minor' => ($mIdx + 2) * 32000,
                        'attributed_advertising_minor' => ($mIdx + 1) * 5000,
                        'subscription_pool_minor' => 2500000,
                        'advertising_pool_minor' => 150300,
                        'calculation_inputs' => json_encode(['source' => 'demo_seeder', 'period' => $period], JSON_THROW_ON_ERROR),
                        'approved_by' => $financeChecker->getKey(),
                        'approved_at' => $now,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                    $ctx->track('analytics_revenue_snapshots', $snapId);
                }
            }
        }

        // 7. royalty_adjustments & royalty_disputes (UUID PK)
        $ownedStatementIds = $ctx->ownedIds('royalty_statements');
        $statementRows = $ownedStatementIds !== []
            ? DB::table('royalty_statements')->whereIn('id', array_slice($ownedStatementIds, 0, 5))->get(['id', 'partner_id', 'currency', 'adjustments_minor', 'net_payable_minor'])
            : collect();
        if ($statementRows->isNotEmpty()) {
            foreach ($statementRows->take(3) as $sIdx => $st) {
                if (Schema::hasTable('royalty_adjustments')) {
                    $raId = $ctx->deterministicUuid("royalty-adj:{$st->id}:{$sIdx}");
                    $adjMinor = 2500 * ($sIdx + 1);
                    if (! DB::table('royalty_adjustments')->where('id', $raId)->exists()) {
                        DB::table('royalty_adjustments')->insert([
                            'id' => $raId,
                            'statement_id' => $st->id,
                            'amount_minor' => $adjMinor,
                            'currency' => $st->currency ?? 'BDT',
                            'reason' => 'Promotional minimum-guarantee top-up (demo)',
                            'created_by' => $financeMaker->getKey(),
                            'created_at' => $now,
                            'updated_at' => $now,
                        ]);
                        $ctx->track('royalty_adjustments', $raId);
                        $newAdjTotal = (int) ($st->adjustments_minor ?? 0) + $adjMinor;
                        $newNet = max(0, (int) ($st->net_payable_minor ?? 0) + $adjMinor);
                        DB::table('royalty_statements')->where('id', $st->id)->update([
                            'adjustments_minor' => $newAdjTotal,
                            'net_payable_minor' => $newNet,
                            'updated_at' => $now,
                        ]);
                    }
                }
            }
            foreach ($statementRows->take(2) as $dIdx => $st) {
                if (Schema::hasTable('royalty_disputes')) {
                    $rdId = $ctx->deterministicUuid("royalty-dispute:{$st->id}:{$dIdx}");
                    if (! DB::table('royalty_disputes')->where('id', $rdId)->exists()) {
                        DB::table('royalty_disputes')->insert([
                            'id' => $rdId,
                            'partner_id' => $st->partner_id,
                            'statement_id' => $st->id,
                            'summary' => 'Licensor question on withholding tax line #' . ($dIdx + 1),
                            'status' => $dIdx === 0 ? 'open' : 'resolved',
                            'resolution_note' => $dIdx === 1 ? 'Confirmed 10% AIT deduction.' : null,
                            'opened_by' => $commercialLead->getKey(),
                            'resolved_by' => $dIdx === 1 ? $financeChecker->getKey() : null,
                            'resolved_at' => $dIdx === 1 ? $now : null,
                            'created_at' => $now,
                            'updated_at' => $now,
                        ]);
                        $ctx->track('royalty_disputes', $rdId);
                    }
                }
            }
        }

        // 8. content_acquisition_commercials & content_acquisition_obligations (UUID PK)
        $ownedOppIds = $ctx->ownedIds('content_acquisition_opportunities');
        $oppRows = $ownedOppIds !== []
            ? DB::table('content_acquisition_opportunities')->whereIn('id', array_slice($ownedOppIds, 0, 4))->get(['id', 'content_title'])
            : collect();
        foreach ($oppRows as $oIdx => $opp) {
            if (Schema::hasTable('content_acquisition_commercials')) {
                $commId = $ctx->deterministicUuid("acq-comm:{$opp->id}");
                if (! DB::table('content_acquisition_commercials')->where('id', $commId)->exists()) {
                    DB::table('content_acquisition_commercials')->insert([
                        'id' => $commId,
                        'opportunity_id' => $opp->id,
                        'budget_minor' => 5000000 + ($oIdx * 1000000),
                        'approved_cost_minor' => 4500000 + ($oIdx * 800000),
                        'currency' => 'BDT',
                        'licensor_document_ref' => "DOC-ACQ-2026-00" . ($oIdx + 1),
                        'contract_version' => 1,
                        'obligations' => json_encode(['Bangla & English subtitles', '4K master delivery'], JSON_THROW_ON_ERROR),
                        'approval_status' => $oIdx % 2 === 0 ? 'approved' : 'pending_approval',
                        'submitted_by' => $commercialLead->getKey(),
                        'approved_by' => $oIdx % 2 === 0 ? $financeChecker->getKey() : null,
                        'approved_at' => $oIdx % 2 === 0 ? $now : null,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                    $ctx->track('content_acquisition_commercials', $commId);
                }

                if (Schema::hasTable('content_acquisition_obligations')) {
                    $obId = $ctx->deterministicUuid("acq-ob:{$commId}");
                    DB::table('content_acquisition_obligations')->insertOrIgnore([
                        'id' => $obId,
                        'commercial_id' => $commId,
                        'opportunity_id' => $opp->id,
                        'title' => 'Deliver mezzanine ProRes & Bangla SRT — ' . $opp->content_title,
                        'due_date' => $ctx->asOfDhaka->copy()->addDays(20 + $oIdx * 5)->toDateString(),
                        'status' => $oIdx === 0 ? 'fulfilled' : 'pending',
                        'fulfilled_by' => $oIdx === 0 ? $commercialLead->getKey() : null,
                        'fulfilled_at' => $oIdx === 0 ? $now : null,
                        'evidence_ref' => $oIdx === 0 ? 'QC-PASS-2026-01' : null,
                        'created_by' => $commercialLead->getKey(),
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                    $ctx->track('content_acquisition_obligations', $obId);
                }
            }
        }

        // 9. subscription_entitlement_periods (int AI PK)
        if (Schema::hasTable('subscription_entitlement_periods')) {
            $usedVpIds = [];
            foreach (array_slice($subscriptions, 0, 10) as $sub) {
                $subId = is_array($sub) ? ($sub['id'] ?? null) : ($sub->id ?? null);
                $uid = is_array($sub) ? ($sub['user_id'] ?? null) : ($sub->user_id ?? null);
                if (! $subId || ! $uid) {
                    continue;
                }
                $vpMatch = null;
                foreach ($payments as $candidateVp) {
                    if (in_array($candidateVp['id'], $usedVpIds, true)) {
                        continue;
                    }
                    if ((int) $candidateVp['user_id'] === (int) $uid) {
                        $vpMatch = $candidateVp;
                        break;
                    }
                }
                if (! $vpMatch) {
                    foreach ($payments as $candidateVp) {
                        if (! in_array($candidateVp['id'], $usedVpIds, true)) {
                            $vpMatch = $candidateVp;
                            break;
                        }
                    }
                }
                if (! $vpMatch) {
                    continue;
                }
                $usedVpIds[] = $vpMatch['id'];
                $existingEp = DB::table('subscription_entitlement_periods')->where('subscription_id', $subId)->value('id');
                if (! $existingEp) {
                    $subStart = is_array($sub) && isset($sub['start_at']) ? $sub['start_at'] : $ctx->asOfUtc->copy()->subDays(10);
                    $subEnd = is_array($sub) && isset($sub['end_at']) ? $sub['end_at'] : $ctx->asOfUtc->copy()->addDays(20);
                    $epId = DB::table('subscription_entitlement_periods')->insertGetId([
                        'verified_payment_id' => $vpMatch['id'],
                        'subscription_id' => $subId,
                        'user_id' => $uid,
                        'duration_seconds' => max(86400, (int) $subStart->diffInSeconds($subEnd)),
                        'period_start_at' => $subStart->toDateTimeString(),
                        'period_end_at' => $subEnd->toDateTimeString(),
                        'created_at' => $subStart->toDateTimeString(),
                        'updated_at' => $now,
                    ]);
                    $ctx->track('subscription_entitlement_periods', (string) $epId);
                }
            }
        }

        // 10. trial_policies, trial_enrollments, trial_redemptions
        if (Schema::hasTable('trial_policies') && $planRows->isNotEmpty()) {
            $firstPlanId = $planRows->first()->id;
            $tpId = DB::table('trial_policies')->where('name', 'Bangladesh 7-Day Welcome Trial')->value('id')
                ?: DB::table('trial_policies')->insertGetId([
                    'name' => 'Bangladesh 7-Day Welcome Trial',
                    'plan_id' => $firstPlanId,
                    'trial_days' => 7,
                    'eligibility_rule' => 'first_time_users',
                    'requires_payment_method' => 0,
                    'allowed_country_codes' => json_encode(['BD'], JSON_THROW_ON_ERROR),
                    'max_redemptions' => 5000,
                    'per_user_limit' => 1,
                    'is_active' => 1,
                    'description' => 'No-card local promotional trial for new Bangladesh accounts.',
                    'created_by' => $adminId,
                    'updated_by' => $adminId,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            $ctx->track('trial_policies', (string) $tpId);

            foreach (array_slice($customers, 0, 4) as $tIdx => $cust) {
                $uid = $cust['user']->getKey();
                $teId = $ctx->deterministicUuid("trial-enroll:{$uid}");
                if (Schema::hasTable('trial_enrollments')) {
                    DB::table('trial_enrollments')->updateOrInsert(['id' => $teId], [
                        'user_id' => $uid,
                        'plan_id' => $firstPlanId,
                        'stripe_customer_id' => "demo_nocard_{$uid}",
                        'setup_intent_id' => "demo_setup_{$tIdx}",
                        'expires_at' => $ctx->asOfUtc->copy()->addDays(7)->toDateTimeString(),
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                    $ctx->track('trial_enrollments', $teId);
                }

                $subRow = collect($subscriptions)->firstWhere('user_id', $uid);
                $subRowId = is_array($subRow) ? ($subRow['id'] ?? null) : ($subRow->id ?? null);
                if (Schema::hasTable('trial_redemptions') && $subRowId) {
                    $existingTr = DB::table('trial_redemptions')->where('user_id', $uid)->where('policy_id', $tpId)->value('id');
                    if (! $existingTr) {
                        $trId = DB::table('trial_redemptions')->insertGetId([
                            'policy_id' => $tpId,
                            'user_id' => $uid,
                            'plan_id' => $firstPlanId,
                            'subscription_id' => $subRowId,
                            'enrollment_id' => $teId,
                            'created_at' => $now,
                        ]);
                        $ctx->track('trial_redemptions', (string) $trId);
                    }
                }
            }
        }

        // 11. coupon_subscription_plan & user_coupon_redeem
        $couponInfo = $ctx->entities['coupons'][0] ?? null;
        if ($couponInfo && $planRows->isNotEmpty()) {
            $firstPlanId = $planRows->first()->id;
            if (Schema::hasTable('coupon_subscription_plan')) {
                $existingCsp = DB::table('coupon_subscription_plan')
                    ->where('coupon_id', $couponInfo['id'])
                    ->where('subscription_plan_id', $firstPlanId)
                    ->value('id');
                if (! $existingCsp) {
                    $cspId = DB::table('coupon_subscription_plan')->insertGetId([
                        'coupon_id' => $couponInfo['id'],
                        'subscription_plan_id' => $firstPlanId,
                    ]);
                    $ctx->track('coupon_subscription_plan', (string) $cspId);
                }
            }
            if (Schema::hasTable('user_coupon_redeem') && $customers !== []) {
                $firstCustId = $customers[0]['user']->getKey();
                $firstCustSub = collect($subscriptions)->firstWhere('user_id', $firstCustId) ?? ($subscriptions[0] ?? null);
                $subId = is_array($firstCustSub) ? ($firstCustSub['id'] ?? null) : ($firstCustSub->id ?? null);
                if ($subId) {
                    $existingUcr = DB::table('user_coupon_redeem')->where('coupon_id', $couponInfo['id'])->where('user_id', $firstCustId)->value('id');
                    if (! $existingUcr) {
                        $ucrId = DB::table('user_coupon_redeem')->insertGetId([
                            'coupon_code' => $couponInfo['code'] ?? 'DEMO20',
                            'discount' => 20,
                            'user_id' => $firstCustId,
                            'coupon_id' => $couponInfo['id'],
                            'booking_id' => $subId,
                            'created_by' => $firstCustId,
                            'updated_by' => $firstCustId,
                            'created_at' => $now,
                            'updated_at' => $now,
                        ]);
                        $ctx->track('user_coupon_redeem', (string) $ucrId);
                    }
                }
            }
        }

        // 12. Support SLA policies, templates, notes, surveys
        if (Schema::hasTable('support_sla_policies')) {
            foreach ([['billing', 'high', 30, 240], ['playback', 'medium', 60, 480], ['account', 'low', 120, 1440]] as [$cat, $prio, $fr, $res]) {
                $spId = $ctx->deterministicUuid("sla:{$cat}:{$prio}");
                DB::table('support_sla_policies')->updateOrInsert(['category' => $cat, 'priority' => $prio], [
                    'id' => $spId,
                    'first_response_minutes' => $fr,
                    'resolution_minutes' => $res,
                    'is_active' => 1,
                    'updated_by' => $adminId,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                $ctx->track('support_sla_policies', $spId);
            }
        }

        if (Schema::hasTable('support_response_templates')) {
            $templates = [
                ['SSLCOMMERZ Verification', 'SSLCOMMERZ যাচাইকরণ', 'billing', 'We have verified your SSLCOMMERZ payment reference.', 'আমরা আপনার SSLCOMMERZ পেমেন্ট রেফারেন্স যাচাই করেছি।'],
                ['Playback Bitrate Guide', 'প্লেব্যাক মান নির্দেশিকা', 'playback', 'Please switch video quality to Auto for smooth streaming.', 'নিরবচ্ছিন্ন স্ট্রিমিংয়ের জন্য অনুগ্রহ করে Auto কোয়ালিটি নির্বাচন করুন।'],
            ];
            foreach ($templates as $idx => [$tEn, $tBn, $cat, $bEn, $bBn]) {
                $tplId = $ctx->deterministicUuid("support-tpl:{$idx}");
                DB::table('support_response_templates')->updateOrInsert(['id' => $tplId], [
                    'title' => $tEn,
                    'title_bn' => $tBn,
                    'category' => $cat,
                    'body_en' => $bEn,
                    'body_bn' => $bBn,
                    'is_active' => 1,
                    'created_by' => $adminId,
                    'updated_by' => $adminId,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                $ctx->track('support_response_templates', $tplId);
            }
        }

        $ownedTicketIds = $ctx->entities['tickets'] ?? [];
        $ticketRows = $ownedTicketIds !== []
            ? collect(array_slice($ownedTicketIds, 0, 6))->map(fn ($id): object => (object) ['id' => $id])
            : collect();
        foreach ($ticketRows as $tkIdx => $tk) {
            if (Schema::hasTable('support_ticket_notes')) {
                $tnId = DB::table('support_ticket_notes')->where('ticket_id', $tk->id)->value('id')
                    ?: DB::table('support_ticket_notes')->insertGetId([
                        'ticket_id' => $tk->id,
                        'author_id' => $adminId,
                        'note' => 'Verified customer subscription & SSLCOMMERZ payment history (demo).',
                        'is_internal' => 1,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                $ctx->track('support_ticket_notes', (string) $tnId);
            }
            if (Schema::hasTable('support_ticket_surveys')) {
                $tsId = $ctx->deterministicUuid("ticket-survey:{$tk->id}");
                DB::table('support_ticket_surveys')->updateOrInsert(['ticket_id' => $tk->id], [
                    'id' => $tsId,
                    'rating' => 4 + ($tkIdx % 2),
                    'feedback' => 'Quick and helpful support response.',
                    'submitted_at' => $now,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                $ctx->track('support_ticket_surveys', $tsId);
            }
        }
    }
}
