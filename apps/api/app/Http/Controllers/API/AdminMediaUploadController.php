<?php

namespace App\Http\Controllers\API;

use App\Contracts\Services\AdminMediaUploadServiceInterface;
use App\Http\Controllers\Controller;
use App\Http\Requests\API\Media\BeginMediaUploadRequest;
use App\Http\Requests\API\Media\CancelMediaUploadRequest;
use App\Http\Requests\API\Media\CompleteMediaUploadRequest;
use App\Http\Requests\API\Media\UploadMediaChunkRequest;
use Illuminate\Http\JsonResponse;

class AdminMediaUploadController extends Controller
{
    public function __construct(
        private readonly AdminMediaUploadServiceInterface $service,
    ) {
    }

    public function beginUpload(BeginMediaUploadRequest $request): JsonResponse
    {
        return $this->service->beginUpload($request->user(), $request->validated());
    }

    public function uploadChunk(UploadMediaChunkRequest $request, string $sessionId, int $index): JsonResponse
    {
        $chunkSha256 = $request->filled('chunk_sha256') ? $request->string('chunk_sha256')->toString() : null;

        return $this->service->uploadChunk($request->user(), $sessionId, $index, $request->file('chunk'), $chunkSha256);
    }

    public function cancelUpload(CancelMediaUploadRequest $request, string $session): JsonResponse
    {
        return $this->service->cancelUpload($request->user(), $session);
    }

    public function completeUpload(CompleteMediaUploadRequest $request, string $sessionId): JsonResponse
    {
        $priority = (int) ($request->validated('priority') ?? 100);

        return $this->service->completeUpload($request->user(), $sessionId, $priority);
    }
}
