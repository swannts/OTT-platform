<?php

namespace App\Repositories\Analytics;

use App\Contracts\Repositories\AnalyticsReportRepositoryInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

class AnalyticsReportRepository implements AnalyticsReportRepositoryInterface
{
    public function paginateForUser(int $userId, int $perPage = 25): LengthAwarePaginator
    {
        return DB::table('analytics_report_runs')
            ->where('requested_by', $userId)
            ->orderByDesc('id')
            ->paginate($perPage, [
                'id',
                'metric_group',
                'date_from',
                'date_to',
                'scheduled_at',
                'status',
                'attempts',
                'claimed_at',
                'error_code',
                'generated_at',
                'created_at',
            ]);
    }

    public function createRun(array $attributes): int
    {
        return DB::table('analytics_report_runs')->insertGetId($attributes);
    }

    public function findRunById(int $id): ?object
    {
        return DB::table('analytics_report_runs')->find($id);
    }

    public function findRunForUser(int $id, int $userId, bool $lockForUpdate = false): ?object
    {
        $query = DB::table('analytics_report_runs')
            ->where('id', $id)
            ->where('requested_by', $userId);

        if ($lockForUpdate) {
            $query->lockForUpdate();
        }

        return $query->first();
    }

    public function cancelQueuedRun(int $id): void
    {
        DB::table('analytics_report_runs')
            ->where('id', $id)
            ->where('status', 'queued')
            ->update([
                'status' => 'cancelled',
                'updated_at' => now(),
            ]);
    }
}
