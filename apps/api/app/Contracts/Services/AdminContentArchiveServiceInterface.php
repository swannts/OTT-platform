<?php

namespace App\Contracts\Services;

use App\Models\User;

interface AdminContentArchiveServiceInterface
{
    /**
     * @param array<string, mixed> $filters
     * @return array{items: list<array<string, mixed>>, meta: array<string, int>}
     */
    public function listArchived(array $filters): array;

    public function search(string $type, string $search): array;

    public function archive(User $actor, string $type, string $contentId, string $reason, ?string $requestId = null): object;

    /**
     * @param list<string> $contentIds
     * @return list<object>
     */
    public function archiveMany(User $actor, string $type, array $contentIds, string $reason, ?string $requestId = null): array;

    public function restore(User $actor, string $archiveId, string $reason, ?string $requestId = null): object;
}
