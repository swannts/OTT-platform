<?php

namespace App\Contracts\Repositories;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

interface ExecutiveAnalyticsRepositoryInterface
{
    public function collectedGrossMinor(string $period): int;

    public function confirmedRefundsMinor(string $period): int;

    public function settledNetMinor(string $period): int;

    public function marketingSpendMinor(string $period): int;

    public function newPaidSubscribersCount(Carbon $periodStart, Carbon $periodEnd): int;

    /** @return array{registered: int, new_in_period: int} */
    public function customerCounts(Carbon $periodStart, Carbon $periodEnd): array;

    /** @return array{active_paid: int, trial: int, expired_paid: int} */
    public function subscriptionLifecycleCounts(Carbon $asOf): array;

    /** @return Collection<int, object> */
    public function subscriberCohorts(int $limit = 12): Collection;

    /** @return Collection<int, object> */
    public function targetsForPeriod(string $period): Collection;

    /** @param array{period: string, department: string, metric_key: string, target_value: int|string, currency?: ?string} $data */
    public function upsertTarget(array $data, int|string $actorId): void;

    /** @return array<int, array<string, mixed>> */
    public function contentProfitability(string $period): array;

    /** @return array<string, mixed> */
    public function advertisingRevenueSummary(string $period): array;

    /** @return array{clv_estimate_minor: int|null, paid_subscriber_count: int, total_subscription_net_minor: int, status: string} */
    public function clvEstimate(): array;

    /** @return array{next_period_estimate_minor: int|null, historical_months: int, status: string} */
    public function revenueForecast(string $period): array;
}
