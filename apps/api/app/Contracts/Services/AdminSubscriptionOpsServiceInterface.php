<?php

namespace App\Contracts\Services;

use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Modules\Frontend\Models\PayPerView;

interface AdminSubscriptionOpsServiceInterface
{
    public function adjustments(?string $status): LengthAwarePaginator;

    /**
     * @return array{data: object, status_code: int}
     */
    public function requestAdjustment(User $actor, array $data): array;

    public function reviewAdjustment(User $actor, string $adjustmentId, array $data): object;

    public function extendPpvRental(User $actor, int $ppvId, array $data): PayPerView;

    public function ppvRevenueReport(): LengthAwarePaginator;

    public function submitSupportSurvey(User $actor, int $ticketId, array $data): void;
}
