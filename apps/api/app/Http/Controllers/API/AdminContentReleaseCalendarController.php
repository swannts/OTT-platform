<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Support\Rbac\ExplicitPermission;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class AdminContentReleaseCalendarController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'content.view'), 403);
        $filters = $request->validate([
            'from' => ['sometimes', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'date_format:Y-m-d'],
            'content_type' => ['sometimes', 'in:entertainment,video,episode'],
            'publication' => ['sometimes', 'in:draft,published'],
            'search' => ['sometimes', 'string', 'max:160'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        if (isset($filters['from'], $filters['to']) && $filters['to'] < $filters['from']) {
            throw ValidationException::withMessages(['to' => ['The end date must be on or after the start date.']]);
        }

        $queries = [];
        if (! isset($filters['content_type']) || $filters['content_type'] === 'entertainment') {
            $queries[] = DB::table('entertainments')->selectRaw("CAST(id AS CHAR) as content_id, 'entertainment' as content_type, name as title, type as subtype, release_date, status, COALESCE(poster_url, thumbnail_url) as artwork_url, NULL as series_title")
                ->whereNull('deleted_at')->whereNotNull('release_date');
        }
        if (! isset($filters['content_type']) || $filters['content_type'] === 'video') {
            $queries[] = DB::table('videos')->selectRaw("CAST(id AS CHAR) as content_id, 'video' as content_type, name as title, type as subtype, release_date, status, poster_url as artwork_url, NULL as series_title")
                ->whereNull('deleted_at')->whereNotNull('release_date');
        }
        if (! isset($filters['content_type']) || $filters['content_type'] === 'episode') {
            $queries[] = DB::table('episodes')->selectRaw("CAST(episodes.id AS CHAR) as content_id, 'episode' as content_type, episodes.name as title, episodes.episode_number as subtype, episodes.release_date, episodes.status, episodes.poster_url as artwork_url, series.name as series_title")
                ->leftJoin('entertainments as series', 'series.id', '=', 'episodes.entertainment_id')
                ->whereNull('episodes.deleted_at')->whereNotNull('episodes.release_date');
        }
        $union = array_shift($queries);
        foreach ($queries as $query) $union->unionAll($query);

        $calendar = DB::query()->fromSub($union, 'releases');
        if (isset($filters['from'])) $calendar->where('release_date', '>=', $filters['from']);
        if (isset($filters['to'])) $calendar->where('release_date', '<=', $filters['to']);
        if (isset($filters['publication'])) $calendar->where('status', $filters['publication'] === 'published');
        if (! empty($filters['search'])) {
            $term = '%'.addcslashes(trim($filters['search']), '%_\\').'%';
            $calendar->where(fn ($query) => $query->where('title', 'like', $term)->orWhere('series_title', 'like', $term));
        }
        $page = $calendar->orderBy('release_date')->orderBy('title')->paginate(min(max((int) ($filters['per_page'] ?? 25), 1), 100));

        return response()->json([
            'data' => collect($page->items())->map(fn (object $item): array => [
                'content_id' => $item->content_id,
                'content_type' => $item->content_type,
                'title' => $item->title,
                'subtype' => $item->subtype,
                'series_title' => $item->series_title ?? null,
                'release_date' => $item->release_date,
                'publication_status' => (bool) $item->status ? 'published' : 'draft',
                'artwork_url' => $item->artwork_url,
            ])->values(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
            'basis' => 'catalog_release_date_not_a_separate_publication_timestamp',
        ]);
    }
}
