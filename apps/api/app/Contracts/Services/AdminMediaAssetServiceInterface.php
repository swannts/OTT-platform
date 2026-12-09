<?php

namespace App\Contracts\Services;

use App\Models\MediaAsset;
use App\Models\User;
use Illuminate\Support\Collection;

interface AdminMediaAssetServiceInterface
{
    public function index(User $actor, array $filters): array;

    public function show(User $actor, MediaAsset $asset): array;

    public function update(User $actor, MediaAsset $asset, array $data): array;

    public function storage(): array;

    public function archived(array $filters): array;

    public function contentOptions(string $search): Collection;

    public function restore(User $actor, int $assetId): array;

    public function destroy(User $actor, MediaAsset $asset, ?string $reason): array;

    public function drmConfiguration(): array;

    public function attachToContent(User $actor, MediaAsset $asset, array $data): array;

    public function history(MediaAsset $asset): array;

    public function renditions(MediaAsset $asset): array;
}
