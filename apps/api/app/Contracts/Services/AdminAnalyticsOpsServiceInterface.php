<?php

namespace App\Contracts\Services;

use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Symfony\Component\HttpFoundation\StreamedResponse;

interface AdminAnalyticsOpsServiceInterface
{
    public function dashboard(User $actor, array $filters): array;

    public function realtime(): array;

    public function exportCsv(User $actor, array $data): StreamedResponse;

    public function reports(User $actor): LengthAwarePaginator;

    public function scheduleReport(User $actor, array $data): ?object;

    public function cancelReport(User $actor, int $report): object;

    public function report(User $actor, int $report): object;

    public function downloadReportRun(User $actor, int $run): StreamedResponse;
}
