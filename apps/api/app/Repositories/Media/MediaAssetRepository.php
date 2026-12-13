<?php

namespace App\Repositories\Media;

use App\Contracts\Repositories\MediaAssetRepositoryInterface;
use App\Models\AdminAuditLog;
use App\Models\MediaAsset;
use App\Models\MediaAssetTrack;
use App\Models\MediaUploadSession;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Entertainment\Models\Entertainment;
use Modules\Episode\Models\Episode;
use Modules\Video\Models\Video;

class MediaAssetRepository implements MediaAssetRepositoryInterface
{
    public function paginateAssets(array $filters, array $contentRelations, int $perPage): LengthAwarePaginator
    {
        $query = MediaAsset::query()
            ->with(array_merge(['assetTracks', 'latestProcessingJob'], $contentRelations))
            ->withCount('processingJobs');

        if (isset($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (isset($filters['provider'])) {
            $query->where('processing_provider', $filters['provider']);
        }
        if (isset($filters['category'])) {
            $query->where('category', $filters['category']);
        }
        if (isset($filters['resolution'])) {
            $resolution = strtolower($filters['resolution']);
            $heightExpr = "COALESCE(CAST(JSON_UNQUOTE(JSON_EXTRACT(provider_metadata, '$.height')) AS UNSIGNED), CAST(JSON_UNQUOTE(JSON_EXTRACT(metadata, '$.Streams[0].height')) AS UNSIGNED), CAST(JSON_UNQUOTE(JSON_EXTRACT(metadata, '$.Streams[1].height')) AS UNSIGNED))";
            $widthExpr = "COALESCE(CAST(JSON_UNQUOTE(JSON_EXTRACT(provider_metadata, '$.width')) AS UNSIGNED), CAST(JSON_UNQUOTE(JSON_EXTRACT(metadata, '$.Streams[0].width')) AS UNSIGNED), CAST(JSON_UNQUOTE(JSON_EXTRACT(metadata, '$.Streams[1].width')) AS UNSIGNED))";
            if (preg_match('/^(\d+)x(\d+)$/', $resolution, $matches) === 1) {
                $query->whereRaw("{$widthExpr} = ? AND {$heightExpr} = ?", [(int) $matches[1], (int) $matches[2]]);
            } else {
                match ($resolution) {
                    'sd' => $query->whereRaw("{$heightExpr} > 0 AND {$heightExpr} < 720"),
                    'hd' => $query->whereRaw("{$heightExpr} >= 720 AND {$heightExpr} < 1080"),
                    'fhd' => $query->whereRaw("{$heightExpr} >= 1080 AND {$heightExpr} < 2160"),
                    '4k', 'uhd' => $query->whereRaw("{$heightExpr} >= 2160"),
                    default => null,
                };
            }
        }
        if (isset($filters['quality_status'])) {
            $query->where('quality_status', $filters['quality_status']);
        }
        if (! empty($filters['search'])) {
            $term = '%'.addcslashes($filters['search'], '%_\\').'%';
            $query->where(function (Builder $builder) use ($term): void {
                $builder->where('original_name', 'like', $term)
                    ->orWhere('display_name', 'like', $term)
                    ->orWhereHas('entertainments', fn (Builder $content) => $content->where('name', 'like', $term)->orWhere('name_bn', 'like', $term))
                    ->orWhereHas('episodes', fn (Builder $content) => $content->where('name', 'like', $term))
                    ->orWhereHas('videos', fn (Builder $content) => $content->where('name', 'like', $term));
            });
        }
        if (isset($filters['language'])) {
            $query->whereHas('assetTracks', fn (Builder $tracks) => $tracks->where('language', $filters['language']));
        }
        if (array_key_exists('has_tracks', $filters)) {
            $hasTracks = filter_var($filters['has_tracks'], FILTER_VALIDATE_BOOLEAN);
            if ($hasTracks) {
                $query->whereHas('assetTracks');
            } else {
                $query->whereDoesntHave('assetTracks');
            }
        }
        if (isset($filters['track_kind'])) {
            $query->whereHas('assetTracks', fn (Builder $tracks) => $tracks->where('kind', $filters['track_kind']));
        }
        if (isset($filters['content_type'], $filters['content_id'])) {
            $relation = match ($filters['content_type']) {
                'episode' => 'episodes',
                'video' => 'videos',
                default => 'entertainments',
            };
            $query->whereHas($relation, fn (Builder $content) => $content->whereKey($filters['content_id']));
        }
        if (isset($filters['attached'])) {
            if ($filters['attached']) {
                $query->where(fn (Builder $builder) => $builder->whereHas('entertainments')->orWhereHas('episodes')->orWhereHas('videos'));
            } else {
                $query->whereDoesntHave('entertainments')->whereDoesntHave('episodes')->whereDoesntHave('videos');
            }
        }
        if (isset($filters['uploaded_from'])) {
            $query->whereDate('created_at', '>=', $filters['uploaded_from']);
        }
        if (isset($filters['uploaded_to'])) {
            $query->whereDate('created_at', '<=', $filters['uploaded_to']);
        }

        $sort = $filters['sort'] ?? 'created_at';
        $direction = $filters['sort_dir'] ?? 'desc';
        if ($sort === 'duration') {
            $query->orderByRaw("CAST(JSON_UNQUOTE(JSON_EXTRACT(metadata, '$.Format.duration')) AS DECIMAL(14,3)) {$direction}");
        } else {
            $query->orderBy($sort, $direction);
        }

        return $query->paginate($perPage)->withQueryString();
    }

    public function loadAssetDetails(MediaAsset $asset, array $relations): MediaAsset
    {
        return $asset->load($relations);
    }

    public function findAssetForUpdateOrFail(int $assetId, bool $withTrashed = false): MediaAsset
    {
        $query = $withTrashed ? MediaAsset::withTrashed() : MediaAsset::query();

        return $query->whereKey($assetId)->lockForUpdate()->firstOrFail();
    }

    public function storageSummary(): array
    {
        $assets = MediaAsset::query();

        return [
            'totals' => (clone $assets)->selectRaw('category, disk, SUM(size_bytes) AS bytes, COUNT(*) AS asset_count')
                ->groupBy('category', 'disk')
                ->get(),
            'estimated_source_bytes' => (int) (clone $assets)->sum('size_bytes'),
            'largest_assets' => (clone $assets)->orderByDesc('size_bytes')->limit(10)
                ->get(['id', 'display_name', 'original_name', 'category', 'disk', 'size_bytes', 'status']),
            'unattached_assets' => (clone $assets)->whereDoesntHave('entertainments')->whereDoesntHave('episodes')->whereDoesntHave('videos')->count(),
            'incomplete_uploads' => MediaUploadSession::query()->where('status', 'uploading')->where('expires_at', '>', now())->count(),
        ];
    }

    public function chunkPrivateAssets(int $chunkSize, callable $callback): void
    {
        MediaAsset::query()
            ->where('disk', 'private')
            ->select(['id', 'source_path', 'rendition_path'])
            ->chunkById($chunkSize, $callback);
    }

    public function chunkPrivateTracks(int $chunkSize, callable $callback): void
    {
        MediaAssetTrack::query()
            ->where('disk', 'private')
            ->whereNotNull('path')
            ->select(['id', 'path'])
            ->chunkById($chunkSize, $callback);
    }

    public function paginateArchived(?string $search, int $perPage): LengthAwarePaginator
    {
        $query = MediaAsset::onlyTrashed()
            ->with([
                'uploader:id,username,first_name,last_name,email',
                'archiver:id,username,first_name,last_name,email',
            ])
            ->orderByDesc('archived_at')
            ->orderByDesc('deleted_at');

        if ($search !== null && $search !== '') {
            $term = '%'.addcslashes($search, '%_\\').'%';
            $query->where(fn (Builder $builder) => $builder->where('original_name', 'like', $term)->orWhere('display_name', 'like', $term));
        }

        return $query->paginate($perPage)->withQueryString();
    }

    public function searchContentOptions(string $search): Collection
    {
        $term = '%'.addcslashes($search, '%_\\').'%';
        $results = collect();

        foreach ([
            ['entertainment', Entertainment::query()],
            ['episode', Episode::query()],
            ['video', Video::query()],
        ] as [$type, $query]) {
            $results = $results->concat($query->where(function (Builder $builder) use ($term): void {
                $builder->where('name', 'like', $term);
                if (Schema::hasColumn($builder->getModel()->getTable(), 'name_bn')) {
                    $builder->orWhere('name_bn', 'like', $term);
                }
            })->orderBy('name')->limit(20)->get(['id', 'name', 'status'])->map(fn ($content) => [
                'id' => (string) $content->id,
                'title' => (string) $content->name,
                'type' => $type,
                'status' => (bool) $content->status ? 'published' : 'draft',
            ]));
        }

        return $results->values();
    }

    public function hasReplacementVersion(int $assetId): bool
    {
        return MediaAsset::withTrashed()->where('replaces_asset_id', $assetId)->exists();
    }

    public function hasPendingReplacementRequest(int $assetId): bool
    {
        return DB::table('media_replacement_requests')
            ->where('status', 'pending')
            ->where(function ($ref) use ($assetId): void {
                $ref->where('proposed_media_asset_id', $assetId)->orWhere('current_media_asset_id', $assetId);
            })
            ->exists();
    }

    public function findContentForUpdateOrFail(string $contentType, string $contentId): object
    {
        $contentModel = match ($contentType) {
            'episode' => Episode::class,
            'video' => Video::class,
            default => Entertainment::class,
        };

        return $contentModel::query()->whereKey($contentId)->lockForUpdate()->firstOrFail();
    }

    public function getQualityReviewsForAsset(int $assetId): Collection
    {
        return DB::table('media_quality_reviews')
            ->where('media_asset_id', $assetId)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();
    }

    public function getAuditLogsForAsset(int $assetId, int $limit = 100): Collection
    {
        return AdminAuditLog::query()
            ->with('actor:id,username,first_name,last_name')
            ->whereIn('resource_type', ['media_asset', MediaAsset::class])
            ->where('resource_id', (string) $assetId)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit($limit)
            ->get();
    }
}
