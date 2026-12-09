<?php

namespace App\Contracts\Services;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\UploadedFile;

interface AdminMediaUploadServiceInterface
{
    public function beginUpload(User $actor, array $data): JsonResponse;

    public function uploadChunk(User $actor, string $sessionId, int $index, UploadedFile $chunk, ?string $chunkSha256): JsonResponse;

    public function cancelUpload(User $actor, string $sessionId): JsonResponse;

    public function completeUpload(User $actor, string $sessionId, int $priority): JsonResponse;
}
