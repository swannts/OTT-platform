<?php

namespace App\Http\Controllers\API;

use App\Contracts\Services\AdminContentLicensingServiceInterface;
use App\Http\Controllers\Controller;
use App\Http\Requests\API\Content\ShowContentLicenseWindowRequest;
use App\Http\Requests\API\Content\UpdateContentLicenseWindowRequest;
use App\Http\Resources\API\Content\ContentLicenseWindowResource;
use Illuminate\Http\JsonResponse;

final class AdminContentLicensingController extends Controller
{
    public function __construct(
        private readonly AdminContentLicensingServiceInterface $licensing,
    ) {}

    public function show(ShowContentLicenseWindowRequest $request, string $contentType, string $contentId): JsonResponse
    {
        $result = $this->licensing->getWindow($contentType, $contentId);

        return response()->json([
            'data' => (new ContentLicenseWindowResource($result['window'], $result['country_codes']))->resolve($request),
        ]);
    }

    public function update(UpdateContentLicenseWindowRequest $request, string $contentType, string $contentId): JsonResponse
    {
        $result = $this->licensing->updateWindow($request->user(), $contentType, $contentId, $request->validated());

        return response()->json([
            'data' => (new ContentLicenseWindowResource($result['window'], $result['country_codes']))->resolve($request),
        ]);
    }
}
