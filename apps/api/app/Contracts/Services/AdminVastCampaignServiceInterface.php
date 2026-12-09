<?php

namespace App\Contracts\Services;

use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

interface AdminVastCampaignServiceInterface
{
    public function campaigns(array $filters): LengthAwarePaginator;

    public function revisions(array $filters): LengthAwarePaginator;

    public function targets(array $filters): LengthAwarePaginator;

    public function createRevision(User $actor, array $data): array;

    public function updateRevision(User $actor, string $revisionId, array $data): array;

    public function submit(User $actor, string $revisionId): array;

    public function approve(User $actor, string $revisionId, ?string $reviewNote): array;

    public function reject(User $actor, string $revisionId, string $reviewNote): array;

    public function pause(User $actor, string $campaignPublicId, string $reason): array;
}
