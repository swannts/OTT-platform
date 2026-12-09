<?php

namespace App\Http\Controllers\API;

use App\Contracts\Services\AdminCmsFaqServiceInterface;
use App\Http\Controllers\Controller;
use App\Http\Requests\API\Cms\ApproveCmsRevisionRequest;
use App\Http\Requests\API\Cms\ListCmsFaqRevisionsRequest;
use App\Http\Requests\API\Cms\ListCmsFaqsRequest;
use App\Http\Requests\API\Cms\RejectCmsRevisionRequest;
use App\Http\Requests\API\Cms\RestoreCmsFaqRevisionRequest;
use App\Http\Requests\API\Cms\StoreCmsFaqRevisionRequest;
use App\Http\Requests\API\Cms\UpdateCmsFaqRevisionRequest;
use App\Http\Resources\API\Cms\CmsFaqResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;

final class AdminCmsFaqController extends Controller
{
    public function __construct(
        private readonly AdminCmsFaqServiceInterface $faqs,
    ) {}

    public function faqs(ListCmsFaqsRequest $request): JsonResponse
    {
        return response()->json($this->faqs->faqs($request->validated()));
    }

    public function revisions(ListCmsFaqRevisionsRequest $request): JsonResponse
    {
        return response()->json($this->faqs->revisions($request->validated()));
    }

    public function createRevision(StoreCmsFaqRevisionRequest $request): JsonResponse
    {
        return (new CmsFaqResource(
            $this->faqs->createRevision($request->user(), $request->sanitizedPayload())
        ))->response()->setStatusCode(201);
    }

    public function updateRevision(UpdateCmsFaqRevisionRequest $request, string $revision): CmsFaqResource
    {
        return new CmsFaqResource(
            $this->faqs->updateRevision($request->user(), $revision, $request->sanitizedPayload())
        );
    }

    public function submit(string $revision): CmsFaqResource
    {
        return new CmsFaqResource($this->faqs->submit(Auth::user(), $revision));
    }

    public function approve(ApproveCmsRevisionRequest $request, string $revision): CmsFaqResource
    {
        $data = $request->validated();

        return new CmsFaqResource(
            $this->faqs->approve($request->user(), $revision, $data['review_note'] ?? null)
        );
    }

    public function reject(RejectCmsRevisionRequest $request, string $revision): CmsFaqResource
    {
        return new CmsFaqResource(
            $this->faqs->reject($request->user(), $revision, $request->trimmedNote())
        );
    }

    public function restoreAsDraft(RestoreCmsFaqRevisionRequest $request, string $revision): JsonResponse
    {
        return (new CmsFaqResource(
            $this->faqs->restoreAsDraft($request->user(), $revision, $request->trimmedReason())
        ))->response()->setStatusCode(201);
    }
}
