<?php

namespace App\Services\Executive;

use App\Contracts\Repositories\ExecutiveAnalyticsRepositoryInterface;
use App\Contracts\Services\ExecutiveAnalyticsServiceInterface;
use Illuminate\Support\Carbon;

final class ExecutiveAnalyticsService implements ExecutiveAnalyticsServiceInterface
{
    public function __construct(
        private readonly ExecutiveAnalyticsRepositoryInterface $repository,
    ) {}

    /** @return array<string, mixed> */
    public function overview(string $period): array
    {
        $periodStart = Carbon::createFromFormat('!Y-m', $period, 'Asia/Dhaka')->startOfMonth()->utc();
        $periodEnd = Carbon::createFromFormat('!Y-m', $period, 'Asia/Dhaka')->addMonth()->startOfMonth()->utc();
        $asOf = now('UTC');

        $collectedMinor = $this->repository->collectedGrossMinor($period);
        $refundedMinor = $this->repository->confirmedRefundsMinor($period);
        $settledMinor = $this->repository->settledNetMinor($period);
        $marketingSpendMinor = $this->repository->marketingSpendMinor($period);
        $newPaidSubscribers = $this->repository->newPaidSubscribersCount($periodStart, $periodEnd);
        $customers = $this->repository->customerCounts($periodStart, $periodEnd);
        $lifecycle = $this->repository->subscriptionLifecycleCounts($asOf);

        $cacMinor = ($marketingSpendMinor > 0 && $newPaidSubscribers > 0)
            ? (int) intdiv($marketingSpendMinor, $newPaidSubscribers)
            : null;
        $clv = $this->repository->clvEstimate();
        $forecast = $this->repository->revenueForecast($period);

        return [
            'period' => $period,
            'customer_metrics' => [
                'registered_customers' => $customers['registered'],
                'new_customers_in_period' => $customers['new_in_period'],
                'active_paid_subscribers' => $lifecycle['active_paid'],
                'trial_subscribers' => $lifecycle['trial'],
                'expired_paid_subscribers' => $lifecycle['expired_paid'],
                'as_of' => $asOf->toIso8601String(),
            ],
            'revenue_distinction' => [
                'collected_gross_minor' => $collectedMinor,
                'confirmed_refunds_minor' => $refundedMinor,
                'net_collected_minor' => max(0, $collectedMinor - $refundedMinor),
                'settled_net_minor' => $settledMinor,
                'recognized_revenue_status' => 'requires_accounting_schedule',
                'currency' => 'BDT',
            ],
            'advertising_revenue' => $this->repository->advertisingRevenueSummary($period),
            'content_profitability' => $this->repository->contentProfitability($period),
            'revenue_forecast' => $forecast,
            'unit_economics' => [
                'marketing_paid_spend_minor' => $marketingSpendMinor,
                'new_paid_subscribers' => $newPaidSubscribers,
                'cac_estimate_minor' => $cacMinor,
                'clv_estimate_minor' => $clv['clv_estimate_minor'],
                'clv_estimate_status' => $clv['status'],
            ],
            'cohorts' => $this->repository->subscriberCohorts(),
            'targets' => $this->repository->targetsForPeriod($period),
            'metric_registry' => $this->metricDefinitions(),
        ];
    }

    /** @param array{period: string, department: string, metric_key: string, target_value: int|string, currency?: ?string} $data */
    public function saveTarget(array $data, int|string $actorId): void
    {
        $this->repository->upsertTarget($data, $actorId);
    }

    /** @return list<array<string,string>> */
    private function metricDefinitions(): array
    {
        return [
            ['key' => 'collected_gross_minor', 'classification' => 'actual_collected', 'source' => 'verified_payments (fulfilled_at not null)'],
            ['key' => 'settled_net_minor', 'classification' => 'settled_revenue', 'source' => 'finance_settlement_batches (total_net_minor)'],
            ['key' => 'recognized_revenue', 'classification' => 'accounting_recognized', 'source' => 'Requires period deferral schedule over subscription_entitlement_periods'],
            ['key' => 'new_paid_subscribers', 'classification' => 'actual_paid_customers', 'source' => 'Distinct customers with a first paid subscription transaction in the selected month; excludes free grants and renewals'],
            ['key' => 'cac_estimate_minor', 'classification' => 'estimate', 'source' => 'Paid marketing expense claims divided by first-time paid subscription customers'],
        ];
    }
}
