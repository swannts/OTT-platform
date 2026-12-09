<?php

namespace App\Contracts\Services;

use App\Models\User;
use Illuminate\Support\Collection;

interface AdminMediaSavedSearchServiceInterface
{
    public function index(User $actor): Collection;

    public function store(User $actor, array $data): array;

    public function updateSharing(User $actor, string $savedSearchId, bool $isShared): array;

    public function destroy(User $actor, string $savedSearchId): array;
}
