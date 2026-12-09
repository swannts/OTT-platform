<?php

namespace App\Repositories\Media;

use App\Contracts\Repositories\MediaProcessingRepositoryInterface;
use App\Models\MediaAsset;
use App\Models\MediaProcessingJob;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class MediaProcessingRepository implements MediaProcessingRepositoryInterface
{
    public function paginateProcessingJobs(array $filters, array $assetColumns, int $perPage): LengthAwarePaginator
    {
        $query = MediaProcessingJob::query()
            ->with(['asset:'.implode(',', $assetColumns)])
            ->orderByDesc('created_at');

        foreach (['status' => 'status', 'type' => 'type', 'media_asset_id' => 'asset_id'] as $column => $filter) {
            if (isset($filters[$filter])) {
                $query->where($column, $filters[$filter]);
            }
        }

        return $query->paginate($perPage)->withQueryString();
    }

    public function findProcessingJobForUpdateOrFail(int $jobId): MediaProcessingJob
    {
        return MediaProcessingJob::query()->whereKey($jobId)->lockForUpdate()->firstOrFail();
    }

    public function findAssetForUpdateOrFail(int $assetId): MediaAsset
    {
        return MediaAsset::query()->whereKey($assetId)->lockForUpdate()->firstOrFail();
    }

    public function lastBunnySyncedAt(): mixed
    {
        return MediaAsset::query()->where('processing_provider', 'bunny')->max('provider_synced_at');
    }

    public function lastWebhookAt(string $provider): mixed
    {
        return DB::table('media_provider_webhook_events')->where('provider', $provider)->max('created_at');
    }

    public function createProcessingJob(array $attributes): MediaProcessingJob
    {
        return MediaProcessingJob::query()->create($attributes);
    }

    public function dailyUploadsSince(CarbonInterface $since): Collection
    {
        return MediaAsset::query()
            ->where('created_at', '>=', $since)
            ->selectRaw('DATE(created_at) as date, COUNT(*) as uploads, COALESCE(SUM(size_bytes), 0) as bytes')
            ->groupByRaw('DATE(created_at)')
            ->orderBy('date')
            ->get();
    }

    public function jobStatusCounts(): Collection
    {
        return MediaProcessingJob::query()
            ->selectRaw('status, COUNT(*) as count')
            ->groupBy('status')
            ->pluck('count', 'status');
    }

    public function dailyJobThroughputSince(CarbonInterface $since): Collection
    {
        return MediaProcessingJob::query()
            ->where('created_at', '>=', $since)
            ->selectRaw("DATE(created_at) as date, COUNT(*) as total, SUM(CASE WHEN status = 'completed' THEN 1 ELSE 0 END) as completed, SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) as failed")
            ->groupByRaw('DATE(created_at)')
            ->orderBy('date')
            ->get();
    }

    public function failureBreakdown(): Collection
    {
        return MediaProcessingJob::query()
            ->where('status', 'failed')
            ->whereNotNull('failure_code')
            ->selectRaw('failure_code, COUNT(*) as count')
            ->groupBy('failure_code')
            ->orderByDesc('count')
            ->get();
    }

    public function completedJobDurationsSince(CarbonInterface $since): Collection
    {
        return MediaProcessingJob::query()
            ->where('status', 'completed')
            ->whereNotNull('started_at')
            ->whereNotNull('completed_at')
            ->where('completed_at', '>=', $since)
            ->get(['started_at', 'completed_at']);
    }

    public function totalSourceBytes(): int
    {
        return (int) MediaAsset::query()->sum('size_bytes');
    }
}
