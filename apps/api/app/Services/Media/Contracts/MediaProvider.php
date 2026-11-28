<?php

namespace App\Services\Media\Contracts;

use App\Models\MediaAsset;

interface MediaProvider
{
    public function key(): string;

    /** @return array<string, bool> */
    public function capabilities(): array;

    /** @return array<string, mixed> */
    public function createVideo(MediaAsset $asset): array;

    /** @return array<string, mixed> */
    public function authorizeUpload(MediaAsset $asset): array;

    /** @return array<string, mixed> */
    public function getVideo(MediaAsset $asset): array;

    /** @return array<string, mixed> */
    public function authorizePlayback(MediaAsset $asset, int $ttlSeconds): array;

    public function deleteVideo(MediaAsset $asset): void;
}
