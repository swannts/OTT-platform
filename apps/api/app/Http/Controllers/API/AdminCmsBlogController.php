<?php

namespace App\Http\Controllers\API;

use App\Contracts\Services\AdminCmsBlogServiceInterface;
use App\Http\Controllers\Controller;
use App\Http\Requests\API\Cms\ApproveCmsRevisionRequest;
use App\Http\Requests\API\Cms\ListCmsBlogRevisionsRequest;
use App\Http\Requests\API\Cms\ListCmsBlogsRequest;
use App\Http\Requests\API\Cms\RejectCmsRevisionRequest;
use App\Http\Requests\API\Cms\StoreCmsBlogRevisionRequest;
use App\Http\Requests\API\Cms\UpdateCmsBlogRevisionRequest;
use App\Http\Resources\API\Cms\CmsBlogResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;

final class AdminCmsBlogController extends Controller
{
    public function __construct(
        private readonly AdminCmsBlogServiceInterface $blogs,
    ) {}

    public function index(ListCmsBlogsRequest $request): JsonResponse
    {
        return response()->json($this->blogs->blogs($request->validated()));
    }

    public function revisions(ListCmsBlogRevisionsRequest $request): JsonResponse
    {
        return response()->json($this->blogs->revisions($request->validated()));
    }

    public function show(string $slug): CmsBlogResource
    {
        return new CmsBlogResource($this->blogs->blogBySlug($slug));
    }

    public function showRevision(string $revision): CmsBlogResource
    {
        return new CmsBlogResource($this->blogs->revisionById($revision));
    }

    public function createRevision(StoreCmsBlogRevisionRequest $request): JsonResponse
    {
        return (new CmsBlogResource(
            $this->blogs->createDraft($request->user(), $request->sanitizedPayload())
        ))->response()->setStatusCode(201);
    }

    public function updateRevision(UpdateCmsBlogRevisionRequest $request, string $revision): CmsBlogResource
    {
        return new CmsBlogResource(
            $this->blogs->updateDraft($request->user(), $revision, $request->sanitizedPayload())
        );
    }

    public function submit(string $revision): CmsBlogResource
    {
        return new CmsBlogResource($this->blogs->submit(Auth::user(), $revision));
    }

    public function approve(ApproveCmsRevisionRequest $request, string $revision): CmsBlogResource
    {
        $data = $request->validated();

        return new CmsBlogResource(
            $this->blogs->decide($request->user(), $revision, 'approve', $data['review_note'] ?? null)
        );
    }

    public function reject(RejectCmsRevisionRequest $request, string $revision): CmsBlogResource
    {
        return new CmsBlogResource(
            $this->blogs->decide($request->user(), $revision, 'reject', $request->trimmedNote())
        );
    }
}
