<?php

namespace App\Http\Controllers\API;

use App\Contracts\Services\AdminContentWorkflowServiceInterface;
use App\Http\Controllers\Controller;
use App\Http\Requests\API\Content\ApproveContentSubmissionRequest;
use App\Http\Requests\API\Content\FindContentDuplicatesRequest;
use App\Http\Requests\API\Content\InspectPublicationReadinessRequest;
use App\Http\Requests\API\Content\ListContentWorkflowQueueRequest;
use App\Http\Requests\API\Content\PublishContentSubmissionRequest;
use App\Http\Requests\API\Content\RejectContentSubmissionRequest;
use App\Http\Requests\API\Content\SearchPublishedContentRequest;
use App\Http\Requests\API\Content\SubmitContentWorkflowRequest;
use App\Http\Requests\API\Content\SubmitPublishedRevisionRequest;
use App\Http\Resources\API\Content\ContentWorkflowQueueItemResource;
use App\Http\Resources\API\Content\ContentWorkflowSubmissionResource;
use App\Http\Resources\API\Content\PublishedContentSearchResource;
use App\Http\Resources\API\Content\WorkflowContentSummaryResource;
use Illuminate\Http\JsonResponse;

final class AdminContentWorkflowController extends Controller
{
    public function __construct(
        private readonly AdminContentWorkflowServiceInterface $workflow,
    ) {}

    public function searchPublishedContent(SearchPublishedContentRequest $request): JsonResponse
    {
        $filters = $request->validated();
        $contentType = $filters['content_type'];
        $items = $this->workflow->searchPublished($contentType, $filters['search']);

        return response()->json([
            'data' => $items->map(
                fn ($item): array => (new PublishedContentSearchResource($item, $contentType))->resolve($request)
            )->values(),
        ]);
    }

    public function queue(ListContentWorkflowQueueRequest $request): JsonResponse
    {
        $result = $this->workflow->queue($request->validated());
        $submissions = $result['submissions'];
        $contentMap = $result['content_map'];
        $contentType = $result['content_type'];

        return response()->json([
            'data' => collect($submissions->items())->map(
                fn ($submission): array => (new ContentWorkflowQueueItemResource($submission, $contentMap, $contentType))->resolve($request)
            )->values(),
            'meta' => [
                'current_page' => $submissions->currentPage(),
                'last_page' => $submissions->lastPage(),
                'per_page' => $submissions->perPage(),
                'total' => $submissions->total(),
            ],
        ]);
    }

    public function findDuplicates(FindContentDuplicatesRequest $request): JsonResponse
    {
        return response()->json([
            'data' => $this->workflow->findDuplicates($request->validated()),
        ]);
    }

    public function submit(SubmitContentWorkflowRequest $request, string $content): JsonResponse
    {
        $data = $request->validated();
        $result = $this->workflow->submit(
            $request->user(),
            $content,
            $data['content_type'] ?? 'entertainment',
            substr((string) $request->header('X-Request-ID', ''), 0, 64) ?: null
        );

        return response()->json([
            'data' => (new ContentWorkflowSubmissionResource($result['submission'], $result['item'], $result['content_type']))->resolve($request),
        ], 201);
    }

    public function submitPublishedRevision(SubmitPublishedRevisionRequest $request, string $contentType, string $content): JsonResponse
    {
        $result = $this->workflow->submitPublishedRevision(
            $request->user(),
            $contentType,
            $content,
            $request->validated(),
            substr((string) $request->header('X-Request-ID', ''), 0, 64) ?: null
        );

        return response()->json([
            'data' => (new ContentWorkflowSubmissionResource($result['submission'], $result['item'], $result['content_type']))->resolve($request),
        ], 201);
    }

    public function approve(ApproveContentSubmissionRequest $request, int $submission): JsonResponse
    {
        $data = $request->validated();
        $result = $this->workflow->approve(
            $request->user(),
            $submission,
            $data['note'] ?? null,
            substr((string) $request->header('X-Request-ID', ''), 0, 64) ?: null
        );

        return response()->json([
            'data' => (new ContentWorkflowSubmissionResource($result['submission'], $result['item'], $result['content_type']))->resolve($request),
        ]);
    }

    public function reject(RejectContentSubmissionRequest $request, int $submission): JsonResponse
    {
        $data = $request->validated();
        $result = $this->workflow->reject(
            $request->user(),
            $submission,
            $data['note'],
            substr((string) $request->header('X-Request-ID', ''), 0, 64) ?: null
        );

        return response()->json([
            'data' => (new ContentWorkflowSubmissionResource($result['submission'], $result['item'], $result['content_type']))->resolve($request),
        ]);
    }

    public function publish(PublishContentSubmissionRequest $request, int $submission): JsonResponse
    {
        $result = $this->workflow->publish(
            $request->user(),
            $submission,
            substr((string) $request->header('X-Request-ID', ''), 0, 64) ?: null
        );

        return response()->json([
            'data' => (new ContentWorkflowSubmissionResource($result['submission'], $result['item'], $result['content_type']))->resolve($request),
        ]);
    }

    public function publicationReadiness(InspectPublicationReadinessRequest $request, int $submission): JsonResponse
    {
        $result = $this->workflow->publicationReadiness($submission);
        $record = $result['record'];

        return response()->json([
            'data' => [
                'submission_id' => $record->id,
                'content' => (new WorkflowContentSummaryResource($result['item'], $record->content_type))->resolve($request),
                ...$result['readiness'],
                'checked_at' => $result['checked_at'],
                'final_publish_revalidates' => true,
            ],
        ]);
    }
}
