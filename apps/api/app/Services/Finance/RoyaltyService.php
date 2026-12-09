<?php

namespace App\Services\Finance;

use App\Models\User;
use App\Support\Rbac\AdminAuditLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

class RoyaltyService
{
    public function __construct(
        private readonly AdminAuditLogger $audit,
        private readonly FinanceAccountingService $accounting,
    ) {}

    public function generateStatement(User $actor, string $ruleId, string $period, int $deductionsMinor = 0): object
    {
        return DB::transaction(function () use ($actor, $ruleId, $period, $deductionsMinor): object {
            $this->accounting->assertPeriodWritable($period);

            $rule = DB::table('royalty_rules')->where('id', $ruleId)->lockForUpdate()->first();
            if (! $rule || ! in_array($rule->status, ['approved', 'superseded'], true)) {
                throw new RuntimeException('Royalty statement generation requires an approved rule version.');
            }

            $periodStart = \Illuminate\Support\Carbon::createFromFormat('Y-m-d', $period.'-01', 'UTC')->startOfMonth();
            $periodEnd = $periodStart->copy()->endOfMonth();
            $effectiveFrom = \Illuminate\Support\Carbon::parse((string) $rule->effective_from, 'UTC')->startOfDay();
            if ($periodEnd->lt($effectiveFrom)) {
                throw new RuntimeException("Period [{$period}] precedes the rule effective_from date [{$rule->effective_from}].");
            }
            $effectiveStart = $effectiveFrom->gt($periodStart) ? $effectiveFrom : $periodStart;
            $effectiveEnd = $periodEnd;
            if ($rule->effective_to !== null) {
                $effectiveTo = \Illuminate\Support\Carbon::parse((string) $rule->effective_to, 'UTC')->endOfDay();
                if ($periodStart->gt($effectiveTo)) {
                    throw new RuntimeException("Period [{$period}] is after the rule effective_to date [{$rule->effective_to}].");
                }
                if ($effectiveTo->lt($effectiveEnd)) {
                    $effectiveEnd = $effectiveTo;
                }
            }
            if ($effectiveEnd->lt($effectiveStart)) {
                throw new RuntimeException("Period [{$period}] is outside the effective window for royalty rule [{$rule->id}].");
            }

            $contentScopeKey = ($rule->content_type && $rule->content_id)
                ? "{$rule->content_type}:{$rule->content_id}"
                : "rule:{$rule->id}";

            $existing = DB::table('royalty_statements')
                ->where('partner_id', $rule->partner_id)
                ->where('rule_id', $rule->id)
                ->where('period', $period)
                ->first();
            if ($existing) {
                throw new RuntimeException('A royalty statement already exists for this partner, rule, and period.');
            }

            if ($rule->content_type && $rule->content_id) {
                $duplicateScope = DB::table('royalty_statements as s')
                    ->join('royalty_rules as r', 'r.id', '=', 's.rule_id')
                    ->where('s.partner_id', $rule->partner_id)
                    ->where('s.period', $period)
                    ->where('r.content_type', $rule->content_type)
                    ->where('r.content_id', (int) $rule->content_id)
                    ->exists();
                if ($duplicateScope) {
                    throw new RuntimeException('A royalty statement already exists for this partner, content, and period.');
                }
            }

            $revenueSource = (string) ($rule->revenue_source ?? 'ppv');
            $allocationWeightBps = $rule->allocation_weight_bps !== null ? (int) $rule->allocation_weight_bps : null;

            $grossRevenue = 0;
            $refundedMinor = 0;
            $paymentIds = [];
            $subscriptionPaymentIds = [];
            $advertisingInvoiceIds = [];
            $ppvEligibleMinor = 0;
            $subscriptionPoolMinor = 0;
            $subscriptionAllocatedMinor = 0;
            $advertisingPoolMinor = 0;
            $advertisingAllocatedMinor = 0;

            if (in_array($revenueSource, ['ppv', 'all'], true) && $rule->content_type && $rule->content_id) {
                $typeCandidates = $rule->content_type === 'tvshow' ? ['tvshow', 'tv_show'] : [$rule->content_type];
                $paymentQuery = DB::table('verified_payments as vp')
                    ->leftJoin('pay_per_views as ppv', function ($join): void {
                        $join->on('ppv.id', '=', 'vp.fulfillment_id')
                            ->where('vp.fulfillment_type', '=', 'pay_per_view');
                    })
                    ->where('vp.purchase_type', 'pay_per_view')
                    ->where('vp.purchase_id', (int) $rule->content_id)
                    ->where('vp.currency', $rule->currency)
                    ->whereNotNull('vp.fulfilled_at')
                    ->whereBetween('vp.fulfilled_at', [$effectiveStart->toDateTimeString(), $effectiveEnd->toDateTimeString()])
                    ->where(function ($typeFilter) use ($typeCandidates): void {
                        $typeFilter->whereIn('ppv.type', $typeCandidates)
                            ->orWhereIn('vp.gateway_metadata->content_type', $typeCandidates);
                    });

                $paymentIds = (clone $paymentQuery)->pluck('vp.id')->all();
                if ($paymentIds !== []) {
                    $ppvGross = (int) DB::table('verified_payments')->whereIn('id', $paymentIds)->sum('amount_minor');
                    $ppvRefunded = (int) DB::table('refund_requests')
                        ->whereIn('verified_payment_id', $paymentIds)
                        ->where('status', 'succeeded')
                        ->sum('amount_minor');
                    $grossRevenue += $ppvGross;
                    $refundedMinor += $ppvRefunded;
                    $ppvEligibleMinor = max(0, $ppvGross - $ppvRefunded);
                }
            }

            if (in_array($revenueSource, ['subscription', 'all'], true)) {
                if ($allocationWeightBps === null || $allocationWeightBps <= 0) {
                    throw new RuntimeException('Subscription revenue allocation requires an explicit allocation_weight_bps on the royalty rule.');
                }
                $subPaymentIds = DB::table('verified_payments')
                    ->where('purchase_type', 'subscription')
                    ->where('currency', $rule->currency)
                    ->whereNotNull('fulfilled_at')
                    ->whereBetween('fulfilled_at', [$effectiveStart->toDateTimeString(), $effectiveEnd->toDateTimeString()])
                    ->pluck('id')
                    ->all();
                if ($subPaymentIds !== []) {
                    $subscriptionPaymentIds = $subPaymentIds;
                    $subGross = (int) DB::table('verified_payments')->whereIn('id', $subPaymentIds)->sum('amount_minor');
                    $subRefunded = (int) DB::table('refund_requests')
                        ->whereIn('verified_payment_id', $subPaymentIds)
                        ->where('status', 'succeeded')
                        ->sum('amount_minor');
                    $subscriptionPoolMinor = max(0, $subGross - $subRefunded);
                    $subscriptionAllocatedMinor = (int) intdiv($subscriptionPoolMinor * $allocationWeightBps, 10000);
                }
            }

            if (in_array($revenueSource, ['advertising', 'all'], true)) {
                if ($allocationWeightBps === null || $allocationWeightBps <= 0) {
                    throw new RuntimeException('Advertising revenue allocation requires an explicit allocation_weight_bps on the royalty rule.');
                }
                $adInvoices = DB::table('ad_invoices')
                    ->where('currency', $rule->currency)
                    ->where('status', 'paid')
                    ->whereRaw('COALESCE(paid_at, updated_at) BETWEEN ? AND ?', [$effectiveStart->toDateTimeString(), $effectiveEnd->toDateTimeString()])
                    ->get(['id', 'amount_minor']);
                $advertisingInvoiceIds = $adInvoices->pluck('id')->all();
                $advertisingPoolMinor = (int) $adInvoices->sum('amount_minor');
                $advertisingAllocatedMinor = (int) intdiv($advertisingPoolMinor * $allocationWeightBps, 10000);
            }

            $eligibleRevenue = $ppvEligibleMinor + $subscriptionAllocatedMinor + $advertisingAllocatedMinor;
            $netEligible = max(0, $eligibleRevenue - max(0, $deductionsMinor));
            $calculated = 0;
            if ($rule->licensing_model === 'fixed_fee') {
                $calculated = (int) $rule->fixed_fee_minor;
            } elseif ($rule->licensing_model === 'revenue_share') {
                if ($rule->percentage_bps === null) {
                    throw new RuntimeException('Revenue-share rule has no configured percentage_bps.');
                }
                $calculated = (int) intdiv($netEligible * (int) $rule->percentage_bps, 10000);
            } elseif ($rule->licensing_model === 'minimum_guarantee') {
                $pctPart = $rule->percentage_bps !== null ? (int) intdiv($netEligible * (int) $rule->percentage_bps, 10000) : 0;
                $calculated = max((int) $rule->minimum_guarantee_minor, $pctPart);
            }

            $inputs = [
                'period' => $period,
                'effective_window' => [$effectiveStart->toIso8601String(), $effectiveEnd->toIso8601String()],
                'rule_id' => $rule->id,
                'rule_version' => (int) $rule->rule_version,
                'content_type' => $rule->content_type,
                'content_id' => $rule->content_id ? (int) $rule->content_id : null,
                'revenue_source' => $revenueSource,
                'allocation_weight_bps' => $allocationWeightBps,
                'payment_ids' => $paymentIds,
                'subscription_payment_ids' => $subscriptionPaymentIds,
                'advertising_invoice_ids' => $advertisingInvoiceIds,
                'licensing_model' => $rule->licensing_model,
                'percentage_bps' => $rule->percentage_bps,
                'fixed_fee_minor' => (int) $rule->fixed_fee_minor,
                'minimum_guarantee_minor' => (int) $rule->minimum_guarantee_minor,
                'gross_revenue_minor' => $grossRevenue,
                'refunded_minor' => $refundedMinor,
                'ppv_eligible_minor' => $ppvEligibleMinor,
                'subscription_pool_minor' => $subscriptionPoolMinor,
                'subscription_allocated_minor' => $subscriptionAllocatedMinor,
                'advertising_pool_minor' => $advertisingPoolMinor,
                'advertising_allocated_minor' => $advertisingAllocatedMinor,
                'eligible_revenue_minor' => $eligibleRevenue,
                'deductions_minor' => max(0, $deductionsMinor),
                'captured_at' => now('UTC')->toIso8601String(),
            ];
            $inputsJson = (string) json_encode($inputs);
            $inputsHash = hash('sha256', $inputsJson);

            $id = (string) Str::uuid7();
            $now = now('UTC');
            DB::table('royalty_statements')->insert([
                'id' => $id,
                'partner_id' => $rule->partner_id,
                'rule_id' => $rule->id,
                'rule_version' => (int) $rule->rule_version,
                'content_scope_key' => $contentScopeKey,
                'period' => $period,
                'currency' => $rule->currency,
                'eligible_revenue_minor' => $eligibleRevenue,
                'deductions_minor' => max(0, $deductionsMinor),
                'calculated_royalty_minor' => $calculated,
                'adjustments_minor' => 0,
                'net_payable_minor' => $calculated,
                'calculation_inputs' => $inputsJson,
                'inputs_hash' => $inputsHash,
                'status' => 'pending_approval',
                'generated_by' => $actor->getKey(),
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $this->audit->record($actor, 'finance.royalty.statement_generated', 'royalty_statement', $id, null, [
                'partner_id' => $rule->partner_id,
                'period' => $period,
                'net_payable_minor' => $calculated,
                'inputs_hash' => $inputsHash,
            ]);

            return DB::table('royalty_statements')->where('id', $id)->first();
        }, 3);
    }
}
