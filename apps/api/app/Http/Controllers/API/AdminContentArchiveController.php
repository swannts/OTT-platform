<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Content\AdminContentArchiveService;
use App\Support\Rbac\ExplicitPermission;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Modules\Entertainment\Models\Entertainment;
use Modules\Episode\Models\Episode;
use Modules\Video\Models\Video;

final class AdminContentArchiveController extends Controller
{
    private const MODELS = [
        'entertainment' => Entertainment::class,
        'episode' => Episode::class,
        'video' => Video::class,
    ];

    public function index(Request $request): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'content.view'), 403);
        $filters = $request->validate([
            'content_type' => ['sometimes', 'in:entertainment,episode,video'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:50'],
        ]);
        $page = DB::table('admin_content_archive_events')->whereNull('restored_at')
            ->when(isset($filters['content_type']), fn ($query) => $query->where('content_type', $filters['content_type']))
            ->orderByDesc('archived_at')->paginate($filters['per_page'] ?? 20);
        $archives = collect($page->items());

        $content = collect(self::MODELS)->mapWithKeys(function (string $model, string $type) use ($archives): array {
            $ids = $archives->where('content_type', $type)->pluck('content_id');
            return [$type => $ids->isEmpty() ? collect() : $model::query()->whereIn('id', $ids)->get()->keyBy(fn ($item) => (string) $item->getKey())];
        });
        $actorIds = $archives->pluck('archived_by')->filter()->unique();
        $actors = $actorIds->isEmpty() ? collect() : User::query()->whereIn('id', $actorIds)->get(['id', 'first_name', 'last_name', 'email'])->keyBy('id');

        return response()->json([
            'data' => $archives->map(function (object $archive) use ($content, $actors): array {
                $item = $content->get($archive->content_type)?->get((string) $archive->content_id);
                $actor = $actors->get($archive->archived_by);
                return [
                    'id' => $archive->id,
                    'content_type' => $archive->content_type,
                    'content_id' => $archive->content_id,
                    'title' => $item?->getAttribute('name') ?? '[Content record unavailable]',
                    'title_bn' => $item?->getAttribute('name_bn'),
                    'item_type' => $archive->content_type === 'episode' ? 'episode' : $item?->getAttribute('type'),
                    'archived_by' => $actor ? (trim(($actor->first_name ?? '').' '.($actor->last_name ?? '')) ?: $actor->email) : 'Former staff member',
                    'archived_at' => $archive->archived_at,
                    'archive_reason' => $archive->archive_reason,
                    'previously_published' => (bool) $archive->previous_status,
                ];
            })->values(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ]);
    }

    public function search(Request $request, AdminContentArchiveService $archive): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'content.view'), 403);
        $filters = $request->validate([
            'content_type' => ['required', 'in:entertainment,episode,video'],
            'search' => ['required', 'string', 'min:2', 'max:120'],
        ]);
        $search = trim($filters['search']);
        abort_if(mb_strlen($search) < 2, 422, 'Enter at least two non-space characters to search.');
        return response()->json(['data' => $archive->search($filters['content_type'], $search)]);
    }

    public function archive(Request $request, string $contentType, string $contentId, AdminContentArchiveService $archive): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'content.archive'), 403);
        abort_unless(in_array($contentType, array_keys(self::MODELS), true), 404);
        $data = $request->validate(['reason' => ['required', 'string', 'min:8', 'max:1000']]);
        $reason = trim($data['reason']);
        abort_if(mb_strlen($reason) < 8, 422, 'Provide an archive reason with at least eight non-space characters.');
        $record = $archive->archive($request->user(), $contentType, $contentId, $reason, $this->requestId($request));
        return response()->json(['data' => ['id' => $record->id, 'content_type' => $record->content_type, 'content_id' => $record->content_id, 'archived_at' => $record->archived_at]], 201);
    }

    public function archiveMany(Request $request, string $contentType, AdminContentArchiveService $archive): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'content.archive'), 403);
        abort_unless(in_array($contentType, array_keys(self::MODELS), true), 404);
        $data = $request->validate([
            'content_ids' => ['required', 'array', 'min:1', 'max:25'],
            'content_ids.*' => ['required', 'string', 'distinct'],
            'reason' => ['required', 'string', 'min:8', 'max:1000'],
        ]);
        $reason = trim($data['reason']);
        abort_if(mb_strlen($reason) < 8, 422, 'Provide an archive reason with at least eight non-space characters.');
        $records = $archive->archiveMany($request->user(), $contentType, $data['content_ids'], $reason, $this->requestId($request));

        return response()->json(['data' => array_map(fn (object $record): array => [
            'id' => $record->id,
            'content_type' => $record->content_type,
            'content_id' => $record->content_id,
            'archived_at' => $record->archived_at,
        ], $records)], 201);
    }

    public function restore(Request $request, string $archiveId, AdminContentArchiveService $archive): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'content.archive.restore'), 403);
        $data = $request->validate(['reason' => ['required', 'string', 'min:8', 'max:1000']]);
        $reason = trim($data['reason']);
        abort_if(mb_strlen($reason) < 8, 422, 'Provide a restoration reason with at least eight non-space characters.');
        $record = $archive->restore($request->user(), $archiveId, $reason, $this->requestId($request));
        return response()->json(['data' => ['id' => $record->id, 'content_type' => $record->content_type, 'content_id' => $record->content_id, 'restored_at' => $record->restored_at, 'publication_status' => 'draft']], 200);
    }

    private function requestId(Request $request): ?string
    {
        return substr((string) $request->header('X-Request-ID', ''), 0, 64) ?: null;
    }
}
