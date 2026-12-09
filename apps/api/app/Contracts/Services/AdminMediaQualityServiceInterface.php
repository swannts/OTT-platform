<?php

namespace App\Contracts\Services;

use App\Models\MediaAsset;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

interface AdminMediaQualityServiceInterface
{
    public function quality(MediaAsset $asset): array;

    public function versions(MediaAsset $asset): Collection;

    public function activateVersion(Request $request, MediaAsset $asset): JsonResponse;

    public function rollbackVersion(Request $request, MediaAsset $asset, MediaAsset $version): JsonResponse;

    public function reviewQuality(User $actor, MediaAsset $asset, array $data): array;

    public function proposeReplacement(User $actor, MediaAsset $asset, array $data): ?object;

    public function replacementRequests(array $filters): array;

    public function approveReplacement(User $actor, int $replacement, ?string $notes): ?object;

    public function rejectReplacement(User $actor, int $replacement, string $notes): ?object;
}
