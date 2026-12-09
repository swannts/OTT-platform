<?php

namespace App\Contracts\Services;

use App\Models\User;
use Illuminate\Http\UploadedFile;
use Modules\Video\Models\Video;

interface AdminVideoCatalogServiceInterface
{
    public function uploadArtwork(UploadedFile $image): string;

    /**
     * @param array<string, mixed> $filters
     * @return array{videos: \Illuminate\Contracts\Pagination\LengthAwarePaginator, review_statuses: \Illuminate\Support\Collection, plans: \Illuminate\Database\Eloquent\Collection}
     */
    public function listVideos(array $filters): array;

    /**
     * @param array<string, mixed> $data
     */
    public function createVideo(User $actor, array $data): Video;

    public function getVideo(Video $video): Video;

    /**
     * @param array<string, mixed> $data
     */
    public function updateVideo(User $actor, Video $video, array $data): Video;

    public function deleteVideo(User $actor, Video $video): mixed;
}
