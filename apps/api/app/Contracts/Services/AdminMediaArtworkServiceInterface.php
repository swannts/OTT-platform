<?php

namespace App\Contracts\Services;

use App\Models\MediaAsset;
use App\Models\User;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

interface AdminMediaArtworkServiceInterface
{
    public function preview(MediaAsset $asset): array;

    public function previewFile(MediaAsset $asset, string $file): BinaryFileResponse|Response;

    public function addTrack(User $actor, MediaAsset $asset, array $data, UploadedFile $file): array;

    public function deleteTrack(User $actor, MediaAsset $asset, int $trackId, int $priority): array;

    public function artworkIndex(array $filters): array;

    public function uploadArtwork(User $actor, array $data, UploadedFile $file): array;
}
