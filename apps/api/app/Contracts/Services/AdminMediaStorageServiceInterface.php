<?php

namespace App\Contracts\Services;

use App\Models\MediaAsset;
use App\Models\User;
use Illuminate\Http\JsonResponse;

interface AdminMediaStorageServiceInterface
{
    public function beginMultipartUpload(User $actor, array $data): JsonResponse;

    public function completeMultipartUpload(User $actor, MediaAsset $asset, array $data): JsonResponse;

    public function abortMultipartUpload(User $actor, MediaAsset $asset, array $data): JsonResponse;

    public function probeProvider(string $provider): array;
}
