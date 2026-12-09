<?php

namespace App\Http\Controllers\API;

use App\Contracts\Services\AdminContentArchiveServiceInterface;
use App\Http\Controllers\Controller;
use App\Http\Requests\API\Content\ArchiveContentRequest;
use App\Http\Requests\API\Content\ArchiveManyContentRequest;
use App\Http\Requests\API\Content\ListContentArchivesRequest;
use App\Http\Requests\API\Content\RestoreContentArchiveRequest;
use App\Http\Requests\API\Content\SearchContentArchiveRequest;
use App\Http\Resources\API\Content\ContentArchiveMutationResource;
use App\Http\Resources\API\Content\ContentArchiveRestoreResource;
use Illuminate\Http\JsonResponse;

final class AdminContentArchiveController extends Controller
{
    private const CONTENT_TYPES = ['entertainment', 'episode', 'video'];

    public function __construct(
        private readonly AdminContentArchiveServiceInterface $archive,
    ) {}

    public function index(ListContentArchivesRequest $request): JsonResponse
    {
        $result = $this->archive->listArchived($request->validated());

        return response()->json([
            'data' => $result['items'],
            'meta' => $result['meta'],
        ]);
    }

    public function search(SearchContentArchiveRequest $request): JsonResponse
    {
        $filters = $request->validated();
        $search = trim($filters['search']);
        abort_if(mb_strlen($search) < 2, 422, 'Enter at least two non-space characters to search.');

        return response()->json([
            'data' => $this->archive->search($filters['content_type'], $search),
        ]);
    }

    public function archive(ArchiveContentRequest $request, string $contentType, string $contentId): JsonResponse
    {
        abort_unless(in_array($contentType, self::CONTENT_TYPES, true), 404);
        $data = $request->validated();
        $reason = trim($data['reason']);
        abort_if(mb_strlen($reason) < 8, 422, 'Provide an archive reason with at least eight non-space characters.');

        $record = $this->archive->archive($request->user(), $contentType, $contentId, $reason, $this->requestId($request));

        return response()->json([
            'data' => (new ContentArchiveMutationResource($record))->resolve(),
        ], 201);
    }

    public function archiveMany(ArchiveManyContentRequest $request, string $contentType): JsonResponse
    {
        abort_unless(in_array($contentType, self::CONTENT_TYPES, true), 404);
        $data = $request->validated();
        $reason = trim($data['reason']);
        abort_if(mb_strlen($reason) < 8, 422, 'Provide an archive reason with at least eight non-space characters.');

        $records = $this->archive->archiveMany($request->user(), $contentType, $data['content_ids'], $reason, $this->requestId($request));

        return response()->json([
            'data' => ContentArchiveMutationResource::collection($records)->resolve(),
        ], 201);
    }

    public function restore(RestoreContentArchiveRequest $request, string $archiveId): JsonResponse
    {
        $data = $request->validated();
        $reason = trim($data['reason']);
        abort_if(mb_strlen($reason) < 8, 422, 'Provide a restoration reason with at least eight non-space characters.');

        $record = $this->archive->restore($request->user(), $archiveId, $reason, $this->requestId($request));

        return response()->json([
            'data' => (new ContentArchiveRestoreResource($record))->resolve(),
        ], 200);
    }

    private function requestId(ArchiveContentRequest|ArchiveManyContentRequest|RestoreContentArchiveRequest $request): ?string
    {
        return substr((string) $request->header('X-Request-ID', ''), 0, 64) ?: null;
    }
}
