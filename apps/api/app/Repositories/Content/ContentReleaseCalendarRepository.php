<?php

namespace App\Repositories\Content;

use App\Contracts\Repositories\ContentReleaseCalendarRepositoryInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

final class ContentReleaseCalendarRepository implements ContentReleaseCalendarRepositoryInterface
{
    public function paginateReleases(array $filters): LengthAwarePaginator
    {
        $queries = [];

        if (! isset($filters['content_type']) || $filters['content_type'] === 'entertainment') {
            $queries[] = DB::table('entertainments')
                ->selectRaw("CAST(id AS CHAR) as content_id, 'entertainment' as content_type, name as title, type as subtype, release_date, status, COALESCE(poster_url, thumbnail_url) as artwork_url, NULL as series_title")
                ->whereNull('deleted_at')
                ->whereNotNull('release_date');
        }

        if (! isset($filters['content_type']) || $filters['content_type'] === 'video') {
            $queries[] = DB::table('videos')
                ->selectRaw("CAST(id AS CHAR) as content_id, 'video' as content_type, name as title, type as subtype, release_date, status, poster_url as artwork_url, NULL as series_title")
                ->whereNull('deleted_at')
                ->whereNotNull('release_date');
        }

        if (! isset($filters['content_type']) || $filters['content_type'] === 'episode') {
            $queries[] = DB::table('episodes')
                ->selectRaw("CAST(episodes.id AS CHAR) as content_id, 'episode' as content_type, episodes.name as title, episodes.episode_number as subtype, episodes.release_date, episodes.status, episodes.poster_url as artwork_url, series.name as series_title")
                ->leftJoin('entertainments as series', 'series.id', '=', 'episodes.entertainment_id')
                ->whereNull('episodes.deleted_at')
                ->whereNotNull('episodes.release_date');
        }

        $union = array_shift($queries);
        foreach ($queries as $query) {
            $union->unionAll($query);
        }

        $calendar = DB::query()->fromSub($union, 'releases');

        if (isset($filters['from'])) {
            $calendar->where('release_date', '>=', $filters['from']);
        }
        if (isset($filters['to'])) {
            $calendar->where('release_date', '<=', $filters['to']);
        }
        if (isset($filters['publication'])) {
            $calendar->where('status', $filters['publication'] === 'published');
        }
        if (! empty($filters['search'])) {
            $term = '%'.addcslashes(trim((string) $filters['search']), '%_\\').'%';
            $calendar->where(fn ($query) => $query->where('title', 'like', $term)->orWhere('series_title', 'like', $term));
        }

        return $calendar
            ->orderBy('release_date')
            ->orderBy('title')
            ->paginate(min(max((int) ($filters['per_page'] ?? 25), 1), 100));
    }
}
