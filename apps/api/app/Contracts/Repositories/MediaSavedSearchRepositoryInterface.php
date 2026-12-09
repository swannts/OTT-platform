<?php

namespace App\Contracts\Repositories;

use Illuminate\Support\Collection;

interface MediaSavedSearchRepositoryInterface
{
    public function listVisibleForUser(string $userId): Collection;

    public function insert(array $attributes): void;

    public function findOwnedForUpdate(string $savedSearchId, string $userId): ?object;

    public function updateSharing(string $savedSearchId, bool $isShared): void;

    public function deleteById(string $savedSearchId): void;
}
