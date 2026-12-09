<?php

namespace App\Services\Analytics;

use App\Contracts\Repositories\AnalyticsReportRepositoryInterface;
use App\Contracts\Services\AdminAnalyticsOpsServiceInterface;
use App\Models\User;
use App\Services\AdminAnalyticsService;
use App\Support\Rbac\AdminAuditLogger;
use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AdminAnalyticsOpsService implements AdminAnalyticsOpsServiceInterface
{
    public function __construct(
        private readonly AnalyticsReportRepositoryInterface $repository,
        private readonly AdminAnalyticsService $analytics,
        private readonly AdminAuditLogger $audit,
    ) {
    }

    public function dashboard(User $actor, array $filters): array
    {
        $permissions = array_values(array_filter(
            AdminAnalyticsService::GROUP_PERMISSIONS,
            fn (string $permission): bool => ExplicitPermission::allows($actor, $permission)
        ));
        abort_if(! $permissions, 403);

        [$from, $to] = $this->resolveDateRange($filters['from'] ?? null, $filters['to'] ?? null);

        return $this->analytics->dashboard($from, $to, $permissions, $filters);
    }

    public function realtime(): array
    {
        return $this->analytics->realtime();
    }

    public function exportCsv(User $actor, array $data): StreamedResponse
    {
        $group = $data['group'];
        abort_unless(ExplicitPermission::allows($actor, AdminAnalyticsService::GROUP_PERMISSIONS[$group]), 403);
        abort_unless(ExplicitPermission::allows($actor, Permissions::ANALYTICS_EXPORT), 403);

        [$from, $to] = $this->resolveDateRange($data['from'] ?? null, $data['to'] ?? null);
        $rows = $this->analytics->group($group, $from, $to, $data);
        $this->audit->record($actor, 'analytics.exported', 'analytics_report', null, null, [
            'group' => $group,
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
        ]);

        return $this->streamMetricsCsv($rows, 'ott-'.$group.'-analytics-'.$from->format('Ymd').'-'.$to->format('Ymd').'.csv');
    }

    public function reports(User $actor): LengthAwarePaginator
    {
        return $this->repository->paginateForUser($actor->id, 25);
    }

    public function scheduleReport(User $actor, array $data): ?object
    {
        $permission = AdminAnalyticsService::GROUP_PERMISSIONS[$data['group']];
        abort_unless(ExplicitPermission::allows($actor, $permission), 403);

        [$from, $to] = $this->resolveDateRange($data['from'], $data['to']);
        $id = $this->repository->createRun([
            'requested_by' => $actor->id,
            'metric_group' => $data['group'],
            'date_from' => $from->toDateString(),
            'date_to' => $to->toDateString(),
            'scheduled_at' => CarbonImmutable::parse($data['scheduled_at']),
            'status' => 'queued',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->audit->record($actor, 'analytics.report.scheduled', 'analytics_report', $id, null, [
            'group' => $data['group'],
            'scheduled_at' => $data['scheduled_at'],
        ]);

        return $this->repository->findRunById($id);
    }

    public function cancelReport(User $actor, int $report): object
    {
        return DB::transaction(function () use ($actor, $report): object {
            $run = $this->repository->findRunForUser($report, $actor->id, true);
            abort_if(! $run, 404);
            abort_unless(ExplicitPermission::allows($actor, AdminAnalyticsService::GROUP_PERMISSIONS[$run->metric_group] ?? ''), 403);
            abort_unless($run->status === 'queued', 409, 'Only reports that have not started can be cancelled.');

            $this->repository->cancelQueuedRun($report);
            $this->audit->record($actor, 'analytics.report.cancelled', 'analytics_report', $report, [
                'status' => 'queued',
            ], [
                'status' => 'cancelled',
                'group' => $run->metric_group,
            ]);

            return $this->repository->findRunById($report);
        }, 3);
    }

    public function report(User $actor, int $report): object
    {
        $item = $this->repository->findRunForUser($report, $actor->id);
        abort_if(! $item, 404);
        abort_unless(ExplicitPermission::allows($actor, AdminAnalyticsService::GROUP_PERMISSIONS[$item->metric_group] ?? ''), 403);

        return $item;
    }

    public function downloadReportRun(User $actor, int $run): StreamedResponse
    {
        $item = $this->repository->findRunForUser($run, $actor->id);
        abort_if(! $item, 404);
        abort_unless(ExplicitPermission::allows($actor, AdminAnalyticsService::GROUP_PERMISSIONS[$item->metric_group] ?? ''), 403);
        abort_unless($item->status === 'ready' && $item->result !== null, 409, 'Report run is not ready for download.');

        $rows = json_decode((string) $item->result, true);
        abort_unless(is_array($rows), 500, 'Stored report payload is invalid.');

        $this->audit->record($actor, 'analytics.report.downloaded', 'analytics_report', $run, null, [
            'group' => $item->metric_group,
        ]);

        return $this->streamMetricsCsv($rows, 'ott-'.$item->metric_group.'-report-'.$item->id.'.csv');
    }

    private function resolveDateRange(?string $from, ?string $to): array
    {
        $start = CarbonImmutable::parse($from ?? now()->subDays(29))->startOfDay();
        $end = CarbonImmutable::parse($to ?? now())->startOfDay();
        abort_if(
            $start->greaterThan($end) || $start->diffInDays($end) > 365 || $end->greaterThan(now()->endOfDay()),
            422,
            'Choose a date range of at most 366 days ending today or earlier.'
        );

        return [$start, $end];
    }

    private function streamMetricsCsv(array $rows, string $filename): StreamedResponse
    {
        return response()->streamDownload(function () use ($rows): void {
            $output = fopen('php://output', 'w');
            fputcsv($output, ['metric', 'value']);
            foreach ($rows as $metric => $value) {
                if (is_array($value)) {
                    foreach ($value as $index => $item) {
                        fputcsv($output, [
                            $this->csvCell((string) $metric.'.'.$index),
                            $this->csvCell(is_array($item) ? json_encode($item) : (string) $item),
                        ]);
                    }
                } else {
                    fputcsv($output, [$this->csvCell((string) $metric), $this->csvCell((string) $value)]);
                }
            }
            fclose($output);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function csvCell(string $value): string
    {
        return preg_match('/^[\s]*[=+@\-]/', $value) ? "'".$value : $value;
    }
}
