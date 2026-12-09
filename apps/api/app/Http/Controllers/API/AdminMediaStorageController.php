<?php

namespace App\Http\Controllers\API;

use App\Contracts\Services\AdminMediaStorageServiceInterface;
use App\Http\Controllers\Controller;
use App\Http\Requests\API\Media\AbortMultipartUploadRequest;
use App\Http\Requests\API\Media\BeginMultipartUploadRequest;
use App\Http\Requests\API\Media\CompleteMultipartUploadRequest;
use App\Http\Requests\API\Media\ProbeMediaProviderRequest;
use App\Models\MediaAsset;
use Illuminate\Http\JsonResponse;

class AdminMediaStorageController extends Controller
{
    public function __construct(
        private readonly AdminMediaStorageServiceInterface $service,
    ) {
    }

    public function beginMultipartUpload(BeginMultipartUploadRequest $request): JsonResponse
    {
        return $this->service->beginMultipartUpload($request->user(), $request->validated());
    }

    public function completeMultipartUpload(CompleteMultipartUploadRequest $request, MediaAsset $asset): JsonResponse
    {
        return $this->service->completeMultipartUpload($request->user(), $asset, $request->validated());
    }

    public function abortMultipartUpload(AbortMultipartUploadRequest $request, MediaAsset $asset): JsonResponse
    {
        return $this->service->abortMultipartUpload($request->user(), $asset, $request->validated());
    }

    public function probeProvider(ProbeMediaProviderRequest $request): JsonResponse
    {
        return response()->json([
            'data' => $this->service->probeProvider((string) ($request->validated('provider') ?? 'bunny')),
        ]);
    }
}
