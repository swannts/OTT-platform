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
        $this->accounting->assertPeriodWritable($period);

        return DB::transaction(function () use ($actor, $ruleId, $period, $deductionsMinor): object {
            $rule = DB::table('royalty_rules')->where('id', $ruleId)->lockForUpdate()->first();
            if (! $rule || $rule->status !== 'approved') {
                throw new RuntimeException('Royalty statement generation requires an approved royalty rule.');
            }

            $existing = DB::table('royalty_statements')
                ->where('partner_id', $rule->partner_id)
                ->where('rule_id', $rule->id)
                ->where('period', $period)
                ->first();
            if ($existing) {
                throw new RuntimeException('A royalty statement already exists for this partner, rule, and period.');
            }

            $eligibleRevenue = 0;
            if ($rule->content_type && $rule->content_id) {
                $eligibleRevenue = (int) DB::table('verified_payments as vp')
                    ->where('vp.purchase_type', 'pay_per_view')
                    ->where('vp.purchase_id', (int) $rule->content_id)
                    ->where('vp.currency', $rule->currency)
                    ->whereNotNull('vp.fulfilled_at')
                    ->whereRaw("DATE_FORMAT(vp.fulfilled_at, '%Y-%m') = ?", [$period])
                    ->where(function ($q): void {
                        $q->whereNull('vp.gateway_metadata->status')
                            ->orWhere('vp.gateway_metadata->status', '<>', 'refunded');
                    })
                    ->sum('vp.amount_minor');
            }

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
                'rule_id' => $rule->id,
                'rule_version' => (int) $rule->rule_version,
                'licensing_model' => $rule->licensing_model,
                'percentage_bps' => $rule->percentage_bps,
                'fixed_fee_minor' => (int) $rule->fixed_fee_minor,
                'minimum_guarantee_minor' => (int) $rule->minimum_guarantee_minor,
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
