<?php

namespace App\Repositories\Content;

use App\Contracts\Repositories\CatalogRepositoryInterface;
use App\Models\AdminContentReviewSubmission;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Modules\CastCrew\Models\CastCrew;
use Modules\Entertainment\Models\Entertainment;
use Modules\Episode\Models\Episode;
use Modules\Genres\Models\Genres;
use Modules\Season\Models\Season;

final class CatalogRepository implements CatalogRepositoryInterface
{
    public function paginateEntertainments(array $filters): LengthAwarePaginator
    {
        $query = Entertainment::query()->with('plan:id,name,level');

        if (! empty($filters['search'])) {
            $term = $this->likeTerm((string) $filters['search']);
            $query->where(fn (Builder $builder) => $builder
                ->where('name', 'like', $term)
                ->orWhere('name_bn', 'like', $term)
                ->orWhere('slug', 'like', $term));
        }
        if (isset($filters['type'])) {
            $query->where('type', $filters['type']);
        }
        if (isset($filters['status'])) {
            $query->where('status', $filters['status'] === 'published');
        }

        $query->orderByDesc('updated_at')->orderBy('entertainments.id');

        return $query->paginate($filters['per_page'] ?? 25)->withQueryString();
    }

    public function entertainmentRelations(Entertainment $entertainment): array
    {
        $id = (string) $entertainment->getKey();

        return [
            'genre_ids' => $this->entertainmentGenreIds($id),
            'talent_ids' => $this->entertainmentTalentIds($id),
            'genres' => DB::table('entertainment_gener_mapping as mapping')->join('genres', 'genres.id', '=', 'mapping.genre_id')
                ->where('mapping.entertainment_id', $id)->whereNull('mapping.deleted_at')->whereNull('genres.deleted_at')
                ->orderBy('genres.name')->get(['genres.id', 'genres.name', 'genres.name_bn', 'genres.status']),
            'talents' => DB::table('entertainment_talent_mapping as mapping')->join('cast_crew', 'cast_crew.id', '=', 'mapping.talent_id')
                ->where('mapping.entertainment_id', $id)->whereNull('mapping.deleted_at')->whereNull('cast_crew.deleted_at')
                ->orderBy('cast_crew.name')->get(['cast_crew.id', 'cast_crew.name', 'cast_crew.type', 'cast_crew.status']),
        ];
    }

    public function entertainmentGenreIds(string $entertainmentId): array
    {
        return DB::table('entertainment_gener_mapping')
            ->where('entertainment_id', $entertainmentId)
            ->whereNull('deleted_at')
            ->orderBy('genre_id')
            ->pluck('genre_id')
            ->all();
    }

    public function entertainmentTalentIds(string $entertainmentId): array
    {
        return DB::table('entertainment_talent_mapping')
            ->where('entertainment_id', $entertainmentId)
            ->whereNull('deleted_at')
            ->orderBy('talent_id')
            ->pluck('talent_id')
            ->all();
    }

    public function syncEntertainmentAssignments(Entertainment $item, array $genreIds, array $talentIds, int $actorId): void
    {
        DB::table('entertainment_gener_mapping')->where('entertainment_id', $item->getKey())->delete();
        DB::table('entertainment_talent_mapping')->where('entertainment_id', $item->getKey())->delete();
        $now = now();
        if ($genreIds !== []) {
            DB::table('entertainment_gener_mapping')->insert(array_map(static fn (string $genreId): array => [
                'entertainment_id' => $item->getKey(), 'genre_id' => $genreId, 'created_by' => $actorId,
                'updated_by' => $actorId, 'created_at' => $now, 'updated_at' => $now,
            ], $genreIds));
        }
        if ($talentIds !== []) {
            DB::table('entertainment_talent_mapping')->insert(array_map(static fn (string $talentId): array => [
                'entertainment_id' => $item->getKey(), 'talent_id' => $talentId, 'created_by' => $actorId,
                'updated_by' => $actorId, 'created_at' => $now, 'updated_at' => $now,
            ], $talentIds));
        }
    }

    public function lockEntertainmentForUpdate(string $id): Entertainment
    {
        return Entertainment::query()->whereKey($id)->lockForUpdate()->firstOrFail();
    }

    public function paginateSeasons(array $filters): LengthAwarePaginator
    {
        $query = Season::query()->with('entertainmentdata:id,name,type');

        if (! empty($filters['entertainment_id'])) {
            $query->where('entertainment_id', $filters['entertainment_id']);
        }
        if (! empty($filters['search'])) {
            $term = $this->likeTerm((string) $filters['search']);
            $query->where(fn (Builder $builder) => $builder
                ->where('name', 'like', $term)
                ->orWhere('slug', 'like', $term));
        }
        if (isset($filters['status'])) {
            $query->where('status', $filters['status'] === 'published');
        }

        $query->orderBy('season_number')->orderByDesc('updated_at')->orderBy('seasons.id');

        return $query->paginate($filters['per_page'] ?? 25)->withQueryString();
    }

    public function lockSeasonForUpdate(string $id): Season
    {
        return Season::query()->whereKey($id)->lockForUpdate()->firstOrFail();
    }

    public function paginateEpisodes(array $filters): LengthAwarePaginator
    {
        $query = Episode::query()->with(['seasondata:id,name,season_number', 'plan:id,name,level']);

        if (! empty($filters['entertainment_id'])) {
            $query->where('entertainment_id', $filters['entertainment_id']);
        }
        if (! empty($filters['season_id'])) {
            $query->where('season_id', $filters['season_id']);
        }
        if (! empty($filters['search'])) {
            $term = $this->likeTerm((string) $filters['search']);
            $query->where(fn (Builder $builder) => $builder
                ->where('name', 'like', $term)
                ->orWhere('name_bn', 'like', $term)
                ->orWhere('slug', 'like', $term));
        }
        if (isset($filters['status'])) {
            $query->where('status', $filters['status'] === 'published');
        }

        $query->orderBy('episode_number')->orderByDesc('updated_at')->orderBy('episodes.id');

        return $query->paginate($filters['per_page'] ?? 25)->withQueryString();
    }

    public function lockEpisodeForUpdate(string $id): Episode
    {
        return Episode::query()->whereKey($id)->lockForUpdate()->firstOrFail();
    }

    public function paginateGenres(array $filters): LengthAwarePaginator
    {
        $query = Genres::query();

        if (! empty($filters['search'])) {
            $term = $this->likeTerm((string) $filters['search']);
            $query->where(fn (Builder $builder) => $builder
                ->where('name', 'like', $term)
                ->orWhere('name_bn', 'like', $term)
                ->orWhere('slug', 'like', $term));
        }
        if (array_key_exists('status', $filters)) {
            $query->where('status', (bool) $filters['status']);
        }

        $query->orderBy('name')->orderBy('genres.id');

        return $query->paginate($filters['per_page'] ?? 25)->withQueryString();
    }

    public function lockGenreForUpdate(string $id): Genres
    {
        return Genres::query()->whereKey($id)->lockForUpdate()->firstOrFail();
    }

    public function paginateCastCrew(array $filters): LengthAwarePaginator
    {
        $query = CastCrew::query();

        if (! empty($filters['search'])) {
            $term = $this->likeTerm((string) $filters['search']);
            $query->where('name', 'like', $term);
        }
        if (isset($filters['type'])) {
            $query->where('type', $filters['type']);
        }
        if (array_key_exists('status', $filters)) {
            $query->where('status', (bool) $filters['status']);
        }

        $query->orderBy('name')->orderBy('cast_crew.id');

        return $query->paginate($filters['per_page'] ?? 25)->withQueryString();
    }

    public function lockCastCrewForUpdate(string $id): CastCrew
    {
        return CastCrew::query()->whereKey($id)->lockForUpdate()->firstOrFail();
    }

    public function latestReviewStatus(string $contentType, string $contentId): ?string
    {
        return AdminContentReviewSubmission::query()
            ->where('content_type', $contentType)
            ->where('content_id', $contentId)
            ->latest('revision')
            ->value('status');
    }

    public function latestReviewStatuses(string $contentType, Collection $contentIds): Collection
    {
        if ($contentIds->isEmpty()) {
            return collect();
        }

        return AdminContentReviewSubmission::query()
            ->where('content_type', $contentType)
            ->whereIn('content_id', $contentIds)
            ->orderByDesc('revision')
            ->get(['content_id', 'status', 'revision'])
            ->unique('content_id')
            ->keyBy('content_id');
    }

    public function findReadyMediaAssetForUpdate(mixed $assetId): ?object
    {
        return DB::table('media_assets')
            ->where('id', $assetId)
            ->where('status', 'ready')
            ->whereIn('category', ['movie', 'episode', 'video', 'standalone_video'])
            ->whereNull('deleted_at')
            ->lockForUpdate()
            ->first();
    }

    public function insertCatalogImportRun(array $attributes): void
    {
        DB::table('catalog_import_runs')->insert($attributes);
    }

    public function markImportRunDispatchUnknown(string $runId): void
    {
        DB::table('catalog_import_runs')
            ->where('id', $runId)
            ->where('status', 'queued')
            ->update([
                'status' => 'dispatch_unknown',
                'error_code' => 'queue_delivery_uncertain',
                'updated_at' => now(),
            ]);
    }

    public function getImportRunStatus(string $runId): ?string
    {
        return DB::table('catalog_import_runs')->where('id', $runId)->value('status');
    }

    private function likeTerm(string $search): string
    {
        return '%'.addcslashes($search, '%_\\').'%';
    }
}
