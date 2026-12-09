<?php

namespace App\Contracts\Services;

use App\Models\User;

interface AdminCmsFaqServiceInterface
{
    /** @param array<string, mixed> $filters @return array<string, mixed> */
    public function faqs(array $filters): array;

    /** @param array<string, mixed> $filters @return array<string, mixed> */
    public function revisions(array $filters): array;

    /** @param array<string, mixed> $data @return array<string, mixed> */
    public function createRevision(User $actor, array $data): array;

    /** @param array<string, mixed> $data @return array<string, mixed> */
    public function updateRevision(User $actor, string $revisionId, array $data): array;

    /** @return array<string, mixed> */
    public function submit(User $actor, string $revisionId): array;

    /** @return array<string, mixed> */
    public function approve(User $actor, string $revisionId, ?string $reviewNote): array;

    /** @return array<string, mixed> */
    public function reject(User $actor, string $revisionId, string $reviewNote): array;

    /** @return array<string, mixed> */
    public function restoreAsDraft(User $actor, string $revisionId, string $reason): array;
}
