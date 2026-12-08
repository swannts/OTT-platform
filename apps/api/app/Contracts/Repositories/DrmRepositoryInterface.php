<?php

namespace App\Contracts\Repositories;

interface DrmRepositoryInterface
{
    public function hasActiveDevice(int|string $userId, int|string $tokenId): bool;

    public function findActivePlaybackSession(string $sessionId, int|string $userId, int|string $tokenId): ?object;

    public function saveSetting(string $key, string $value): void;
}
