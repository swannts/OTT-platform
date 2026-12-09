<?php

namespace App\Http\Controllers\API;

use App\Contracts\Services\PublicBlogServiceInterface;
use App\Http\Controllers\Controller;
use App\Http\Requests\API\Public\ListPublicBlogsRequest;
use App\Http\Responses\ApiResponse;
use Illuminate\Http\JsonResponse;

class BlogApiController extends Controller
{
    public function __construct(
        private readonly PublicBlogServiceInterface $service,
    ) {
    }

    public function index(ListPublicBlogsRequest $request): JsonResponse
    {
        return ApiResponse::success($this->service->index($request->validated()), 'Blog articles retrieved successfully');
    }

    public function show(string $slugOrId): JsonResponse
    {
        $payload = $this->service->show($slugOrId);
        if (! $payload) {
            return ApiResponse::error('Blog article not found', 404);
        }

        return ApiResponse::success($payload, 'Blog article details retrieved successfully');
    }

    public function categories(): JsonResponse
    {
        return ApiResponse::success($this->service->categories(), 'Blog categories retrieved successfully');
    }
}
