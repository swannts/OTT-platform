<?php

namespace App\Repositories\Content;

use App\Contracts\Repositories\VideoCatalogRepositoryInterface;
use App\Models\AdminContentReviewSubmission;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Modules\Subscriptions\Models\Plan;
use Modules\Video\Models\Video;

final class VideoCatalogRepository implements VideoCatalogRepositoryInterface
{
    public function paginateVideos(array $filters): LengthAwarePaginator
    {
        $query = Video::query()->where('type', 'video')->with(['plan:id,name,level', 'genres:id,name,name_bn,status']);

        if (! empty($filters['search'])) {
            $term = '%'.addcslashes((string) $filters['search'], '%_\\').'%';
            $query->where(fn (Builder $builder) => $builder
                ->where('name', 'like', $term)
                ->orWhere('name_bn', 'like', $term)
                ->orWhere('slug', 'like', $term));
        }

        if (isset($filters['status'])) {
            $query->where('status', $filters['status'] === 'published');
        }
        if (isset($filters['access'])) {
            $query->where('access', $filters['access']);
        }
        if (isset($filters['media_source'])) {
            if ($filters['media_source'] === 'linked') {
                $query->whereNotNull('media_asset_id');
            } else {
                $query->whereNull('media_asset_id');
            }
        }
        if (($filters['artwork'] ?? null) === 'missing') {
            $query->whereNull('poster_url')->whereNull('poster_tv_url')->whereNull('thumbnail_url');
        } elseif (($filters['artwork'] ?? null) === 'complete') {
            $query->where(fn (Builder $builder) => $builder->whereNotNull('poster_url')->orWhereNotNull('poster_tv_url')->orWhereNotNull('thumbnail_url'));
        }

        if (($filters['review_status'] ?? null) === 'not_submitted') {
            $query->whereNotExists(fn ($review) => $review->selectRaw('1')
                ->from('admin_content_review_submissions as latest_review')
                ->where('latest_review.content_type', 'video')
                ->whereColumn('latest_review.content_id', 'videos.id'));
        } elseif (isset($filters['review_status'])) {
            $reviewStatus = $filters['review_status'];
            $query->whereExists(fn ($review) => $review->selectRaw('1')
                ->from('admin_content_review_submissions as latest_review')
                ->where('latest_review.content_type', 'video')
                ->whereColumn('latest_review.content_id', 'videos.id')
                ->where('latest_review.status', $reviewStatus)
                ->whereRaw('latest_review.revision = (SELECT MAX(newest_review.revision) FROM admin_content_review_submissions AS newest_review WHERE newest_review.content_type = latest_review.content_type AND newest_review.content_id = latest_review.content_id)'));
        }

        match ($filters['sort_by'] ?? 'recently_updated') {
            'oldest_updated' => $query->orderBy('updated_at'),
            'title_asc' => $query->orderBy('name')->orderByDesc('updated_at'),
            'title_desc' => $query->orderByDesc('name')->orderByDesc('updated_at'),
            'release_newest' => $query->orderByDesc('release_date')->orderByDesc('updated_at'),
            'release_oldest' => $query->orderBy('release_date')->orderByDesc('updated_at'),
            default => $query->orderByDesc('updated_at'),
        };
        $query->orderBy('videos.id');

        return $query->paginate((int) ($filters['per_page'] ?? 25))->withQueryString();
    }

    public function getLatestReviewStatuses(array $videoIds): Collection
    {
        return AdminContentReviewSubmission::query()
            ->where('content_type', 'video')
            ->whereIn('content_id', $videoIds)
            ->orderByDesc('revision')
            ->get(['content_id', 'status', 'revision'])
            ->unique('content_id')
            ->keyBy('content_id');
    }

    public function getActivePlans(): EloquentCollection
    {
        return Plan::query()->where('status', 1)->orderBy('level')->get(['id', 'name', 'level']);
    }

    public function findForUpdate(mixed $id): Video
    {
        return Video::query()->whereKey($id)->lockForUpdate()->firstOrFail();
    }

    public function getLatestReviewStatus(string $videoId): ?string
    {
        return AdminContentReviewSubmission::query()
            ->where('content_type', 'video')
            ->where('content_id', $videoId)
            ->latest('revision')
            ->value('status');
    }

    public function findReadyMediaAssetForUpdate(mixed $assetId): ?object
    {
        return DB::table('media_assets')
            ->where('id', $assetId)
            ->where('status', 'ready')
            ->whereIn('category', ['standalone_video', 'video'])
            ->whereNull('deleted_at')
            ->lockForUpdate()
            ->first();
    }
}
