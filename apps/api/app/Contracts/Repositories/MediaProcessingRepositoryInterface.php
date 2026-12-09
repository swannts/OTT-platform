<?php

namespace App\Contracts\Repositories;

use App\Models\MediaAsset;
use App\Models\MediaProcessingJob;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

interface MediaProcessingRepositoryInterface
{
    public function paginateProcessingJobs(array $filters, array $assetColumns, int $perPage): LengthAwarePaginator;

    public function findProcessingJobForUpdateOrFail(int $jobId): MediaProcessingJob;

    public function findAssetForUpdateOrFail(int $assetId): MediaAsset;

    public function lastBunnySyncedAt(): mixed;

    public function lastWebhookAt(string $provider): mixed;

    public function createProcessingJob(array $attributes): MediaProcessingJob;

    public function dailyUploadsSince(CarbonInterface $since): Collection;

    public function jobStatusCounts(): Collection;

    public function dailyJobThroughputSince(CarbonInterface $since): Collection;

    public function failureBreakdown(): Collection;

    public function completedJobDurationsSince(CarbonInterface $since): Collection;

    public function totalSourceBytes(): int;
}
