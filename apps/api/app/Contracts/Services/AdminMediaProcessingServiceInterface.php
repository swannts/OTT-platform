<?php

namespace App\Contracts\Services;

use App\Models\MediaAsset;
use App\Models\MediaProcessingJob;
use App\Models\User;

interface AdminMediaProcessingServiceInterface
{
    public function processingJobs(array $filters): array;

    public function cancelProcessingJob(User $actor, MediaProcessingJob $job): array;

    public function providerStatus(): array;

    public function refreshProvider(MediaAsset $asset): array;

    public function retry(User $actor, MediaAsset $asset, int $priority): array;

    public function updateJobPriority(User $actor, MediaProcessingJob $job, int $priority): array;

    public function analytics(int $days): array;

    public function orphans(): array;

    public function cleanOrphans(User $actor, bool $dryRun): array;
}
