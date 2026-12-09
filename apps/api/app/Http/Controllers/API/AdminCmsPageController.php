<?php

namespace App\Http\Controllers\API;

use App\Contracts\Services\AdminCmsPageServiceInterface;
use App\Http\Controllers\Controller;
use App\Http\Requests\API\Cms\ApproveCmsRevisionRequest;
use App\Http\Requests\API\Cms\ListCmsPageRevisionsRequest;
use App\Http\Requests\API\Cms\ListCmsPagesRequest;
use App\Http\Requests\API\Cms\RejectCmsRevisionRequest;
use App\Http\Requests\API\Cms\StoreCmsPageRevisionRequest;
use App\Http\Requests\API\Cms\UpdateCmsPageRevisionRequest;
use App\Http\Resources\API\Cms\CmsPageResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;

final class AdminCmsPageController extends Controller
{
    public function __construct(
        private readonly AdminCmsPageServiceInterface $pages,
    ) {}

    public function pages(ListCmsPagesRequest $request): JsonResponse
    {
        return response()->json($this->pages->pages($request->validated()));
    }

    public function showPage(string $slug): CmsPageResource
    {
        return new CmsPageResource($this->pages->showPage($slug));
    }

    public function revisions(ListCmsPageRevisionsRequest $request): JsonResponse
    {
        return response()->json($this->pages->revisions($request->validated()));
    }

    public function createRevision(StoreCmsPageRevisionRequest $request): JsonResponse
    {
        return (new CmsPageResource(
            $this->pages->createRevision($request->user(), $request->sanitizedPayload())
        ))->response()->setStatusCode(201);
    }

    public function updateRevision(UpdateCmsPageRevisionRequest $request, string $revision): CmsPageResource
    {
        return new CmsPageResource(
            $this->pages->updateRevision($request->user(), $revision, $request->sanitizedPayload())
        );
    }

    public function submit(string $revision): CmsPageResource
    {
        return new CmsPageResource($this->pages->submit(Auth::user(), $revision));
    }

    public function approve(ApproveCmsRevisionRequest $request, string $revision): CmsPageResource
    {
        $data = $request->validated();

        return new CmsPageResource(
            $this->pages->approve($request->user(), $revision, $data['review_note'] ?? null)
        );
    }

    public function reject(RejectCmsRevisionRequest $request, string $revision): CmsPageResource
    {
        return new CmsPageResource(
            $this->pages->reject($request->user(), $revision, $request->trimmedNote())
        );
    }
}
