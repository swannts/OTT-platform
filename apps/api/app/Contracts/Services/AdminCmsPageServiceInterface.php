<?php

namespace App\Contracts\Services;

use App\Models\AdminCmsPageRevision;
use App\Models\User;

interface AdminCmsPageServiceInterface
{
    /** @param array<string, mixed> $filters @return array<string, mixed> */
    public function pages(array $filters): array;

    /** @return array<string, mixed> */
    public function showPage(string $slug): array;

    /** @param array<string, mixed> $filters @return array<string, mixed> */
    public function revisions(array $filters): array;

    /** @param array<string, mixed> $data */
    public function createRevision(User $actor, array $data): AdminCmsPageRevision;

    /** @param array<string, mixed> $data */
    public function updateRevision(User $actor, string $revisionId, array $data): AdminCmsPageRevision;

    public function submit(User $actor, string $revisionId): AdminCmsPageRevision;

    public function approve(User $actor, string $revisionId, ?string $reviewNote): AdminCmsPageRevision;

    public function reject(User $actor, string $revisionId, string $reviewNote): AdminCmsPageRevision;
}
