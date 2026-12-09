<?php

namespace App\Services\Content;

use App\Contracts\Repositories\CatalogRepositoryInterface;
use App\Contracts\Services\CatalogServiceInterface;
use App\Jobs\RunCatalogImportJob;
use App\Models\User;
use App\Support\Rbac\AdminAuditLogger;
use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Modules\CastCrew\Models\CastCrew;
use Modules\Entertainment\Models\Entertainment;
use Modules\Episode\Models\Episode;
use Modules\Genres\Models\Genres;
use Modules\Season\Models\Season;

final class CatalogService implements CatalogServiceInterface
{
    public function __construct(
        private readonly CatalogRepositoryInterface $repository,
        private readonly AdminAuditLogger $audit,
        private readonly CatalogImportPreflightService $preflight,
    ) {}

    public function listEntertainments(array $filters): array
    {
        $items = $this->repository->paginateEntertainments($filters);
        $reviewStatuses = $this->repository->latestReviewStatuses(
            'entertainment',
            $items->getCollection()->map(fn (Entertainment $e): string => (string) $e->getKey()),
        );

        return [
            'items' => $items,
            'review_statuses' => $reviewStatuses,
            'meta' => $this->paginationMeta($items),
        ];
    }

    public function createEntertainment(array $data, User $actor): Entertainment
    {
        $this->authorizeMediaAssetAssignment($actor, $data);
        $genreIds = $data['genre_ids'] ?? [];
        $talentIds = $data['talent_ids'] ?? [];
        unset($data['genre_ids'], $data['talent_ids']);

        $this->validateAccessRequirements(
            $data['movie_access'] ?? 'free',
            $data['plan_id'] ?? null,
            $data['price'] ?? null,
            $data['purchase_type'] ?? null,
            $data['available_for'] ?? null,
            $data['access_duration'] ?? null,
        );

        $entertainment = DB::transaction(function () use ($actor, $data, $genreIds, $talentIds): Entertainment {
            $this->assertReadyMediaAsset($data['media_asset_id'] ?? null);
            $entertainment = new Entertainment();
            $slug = $data['slug'] ?? Str::slug(trim($data['name']));
            $entertainment->forceFill($data + [
                'slug' => $slug,
                'status' => false,
                'created_by' => $actor->getKey(),
                'updated_by' => $actor->getKey(),
            ]);
            $entertainment->save();
            $this->repository->syncEntertainmentAssignments($entertainment, $genreIds, $talentIds, (int) $actor->getKey());

            $this->audit->record(
                $actor,
                'entertainment.draft.created',
                Entertainment::class,
                $entertainment->getKey(),
                null,
                $this->entertainmentAuditSummary($entertainment),
            );

            return $entertainment;
        });

        return $entertainment->load('plan:id,name,level');
    }

    public function showEntertainmentRelations(Entertainment $entertainment): array
    {
        return $this->repository->entertainmentRelations($entertainment);
    }

    public function updateEntertainment(Entertainment $entertainment, array $data, User $actor): Entertainment
    {
        abort_if((bool) $entertainment->status, 409, 'Published content must be changed through a reviewed content revision.');

        $this->authorizeMediaAssetAssignment($actor, $data);
        $genreIds = $data['genre_ids'] ?? null;
        $talentIds = $data['talent_ids'] ?? null;
        unset($data['genre_ids'], $data['talent_ids']);

        $this->validateAccessRequirements(
            $data['movie_access'] ?? $entertainment->movie_access ?? 'free',
            $data['plan_id'] ?? $entertainment->plan_id,
            $data['price'] ?? $entertainment->price,
            $data['purchase_type'] ?? $entertainment->purchase_type,
            $data['available_for'] ?? $entertainment->available_for,
            $data['access_duration'] ?? $entertainment->access_duration,
        );

        DB::transaction(function () use ($actor, $entertainment, $data, $genreIds, $talentIds): void {
            $locked = $this->repository->lockEntertainmentForUpdate((string) $entertainment->getKey());
            if (array_key_exists('media_asset_id', $data)) {
                $this->assertReadyMediaAsset($data['media_asset_id']);
            }
            abort_if((bool) $locked->status, 409, 'This content was published while you were editing it.');
            $this->abortIfReviewLocked('entertainment', (string) $locked->getKey());

            $before = $this->entertainmentAuditSummary($locked);
            $locked->forceFill($data + ['updated_by' => $actor->getKey()])->save();
            if ($genreIds !== null || $talentIds !== null) {
                $this->repository->syncEntertainmentAssignments(
                    $locked,
                    $genreIds ?? $this->repository->entertainmentGenreIds((string) $locked->getKey()),
                    $talentIds ?? $this->repository->entertainmentTalentIds((string) $locked->getKey()),
                    (int) $actor->getKey(),
                );
            }

            $this->audit->record(
                $actor,
                'entertainment.draft.updated',
                Entertainment::class,
                $locked->getKey(),
                $before,
                $this->entertainmentAuditSummary($locked),
            );
        });

        return $entertainment->fresh()->load('plan:id,name,level');
    }

    public function deleteEntertainment(Entertainment $entertainment, User $actor): void
    {
        DB::transaction(function () use ($actor, $entertainment): void {
            $locked = $this->repository->lockEntertainmentForUpdate((string) $entertainment->getKey());
            abort_if((bool) $locked->status, 409, 'Published content cannot be deleted from the draft catalog.');
            $this->abortIfReviewLocked('entertainment', (string) $locked->getKey());

            $before = $this->entertainmentAuditSummary($locked);
            $locked->delete();

            $this->audit->record(
                $actor,
                'entertainment.draft.deleted',
                Entertainment::class,
                $locked->getKey(),
                $before,
                ['deleted' => true],
            );
        });
    }

    public function listSeasons(array $filters): array
    {
        $items = $this->repository->paginateSeasons($filters);

        return [
            'items' => $items,
            'meta' => $this->paginationMeta($items),
        ];
    }

    public function createSeason(array $data, User $actor): Season
    {
        $season = DB::transaction(function () use ($actor, $data): Season {
            $season = new Season();
            $season->forceFill($data + [
                'status' => $data['status'] ?? false,
                'created_by' => $actor->getKey(),
                'updated_by' => $actor->getKey(),
            ]);
            $season->save();

            $this->audit->record(
                $actor,
                'season.created',
                Season::class,
                $season->getKey(),
                null,
                $season->only(['name', 'entertainment_id', 'season_number', 'status']),
            );

            return $season;
        });

        return $season->load('entertainmentdata:id,name,type');
    }

    public function updateSeason(Season $season, array $data, User $actor): Season
    {
        DB::transaction(function () use ($actor, $season, $data): void {
            $locked = $this->repository->lockSeasonForUpdate((string) $season->getKey());
            $before = $locked->only(['name', 'entertainment_id', 'season_number', 'status']);
            $locked->forceFill($data + ['updated_by' => $actor->getKey()])->save();

            $this->audit->record(
                $actor,
                'season.updated',
                Season::class,
                $locked->getKey(),
                $before,
                $locked->only(['name', 'entertainment_id', 'season_number', 'status']),
            );
        });

        return $season->fresh()->load('entertainmentdata:id,name,type');
    }

    public function deleteSeason(Season $season, User $actor): void
    {
        DB::transaction(function () use ($actor, $season): void {
            $locked = $this->repository->lockSeasonForUpdate((string) $season->getKey());
            $before = $locked->only(['name', 'entertainment_id', 'season_number', 'status']);
            $locked->delete();

            $this->audit->record(
                $actor,
                'season.deleted',
                Season::class,
                $locked->getKey(),
                $before,
                ['deleted' => true],
            );
        });
    }

    public function listEpisodes(array $filters): array
    {
        $items = $this->repository->paginateEpisodes($filters);
        $reviewStatuses = $this->repository->latestReviewStatuses(
            'episode',
            $items->getCollection()->map(fn (Episode $e): string => (string) $e->getKey()),
        );

        return [
            'items' => $items,
            'review_statuses' => $reviewStatuses,
            'meta' => $this->paginationMeta($items),
        ];
    }

    public function createEpisode(array $data, User $actor): Episode
    {
        $this->authorizeMediaAssetAssignment($actor, $data);
        $this->validateAccessRequirements(
            $data['access'] ?? 'free',
            $data['plan_id'] ?? null,
            $data['price'] ?? null,
            $data['purchase_type'] ?? null,
            $data['available_for'] ?? null,
            $data['access_duration'] ?? null,
        );

        $episode = DB::transaction(function () use ($actor, $data): Episode {
            $this->assertReadyMediaAsset($data['media_asset_id'] ?? null);
            $episode = new Episode();
            $episode->forceFill($data + [
                'status' => false,
                'created_by' => $actor->getKey(),
                'updated_by' => $actor->getKey(),
            ]);
            $episode->save();

            $this->audit->record(
                $actor,
                'episode.draft.created',
                Episode::class,
                $episode->getKey(),
                null,
                $this->episodeAuditSummary($episode),
            );

            return $episode;
        });

        return $episode->load(['seasondata:id,name,season_number', 'plan:id,name,level']);
    }

    public function updateEpisode(Episode $episode, array $data, User $actor): Episode
    {
        abort_if((bool) $episode->status, 409, 'Published episodes must be changed through a reviewed content revision.');

        $this->authorizeMediaAssetAssignment($actor, $data);
        $this->validateAccessRequirements(
            $data['access'] ?? $episode->access ?? 'free',
            $data['plan_id'] ?? $episode->plan_id,
            $data['price'] ?? $episode->price,
            $data['purchase_type'] ?? $episode->purchase_type,
            $data['available_for'] ?? $episode->available_for,
            $data['access_duration'] ?? $episode->access_duration,
        );

        DB::transaction(function () use ($actor, $episode, $data): void {
            $locked = $this->repository->lockEpisodeForUpdate((string) $episode->getKey());
            if (array_key_exists('media_asset_id', $data)) {
                $this->assertReadyMediaAsset($data['media_asset_id']);
            }
            abort_if((bool) $locked->status, 409, 'This episode was published while you were editing it.');
            $this->abortIfReviewLocked('episode', (string) $locked->getKey());

            $before = $this->episodeAuditSummary($locked);
            $locked->forceFill($data + ['updated_by' => $actor->getKey()])->save();

            $this->audit->record(
                $actor,
                'episode.draft.updated',
                Episode::class,
                $locked->getKey(),
                $before,
                $this->episodeAuditSummary($locked),
            );
        });

        return $episode->fresh()->load(['seasondata:id,name,season_number', 'plan:id,name,level']);
    }

    public function deleteEpisode(Episode $episode, User $actor): array
    {
        DB::transaction(function () use ($actor, $episode): void {
            $locked = $this->repository->lockEpisodeForUpdate((string) $episode->getKey());
            abort_if((bool) $locked->status, 409, 'Published episodes cannot be deleted from the draft catalog.');
            $this->abortIfReviewLocked('episode', (string) $locked->getKey());

            $before = $this->episodeAuditSummary($locked);
            $locked->delete();

            $this->audit->record(
                $actor,
                'episode.draft.deleted',
                Episode::class,
                $locked->getKey(),
                $before,
                ['deleted' => true],
            );
        });

        return ['deleted' => true, 'retained_media_asset_id' => $episode->media_asset_id];
    }

    public function listGenres(array $filters): array
    {
        $items = $this->repository->paginateGenres($filters);

        return [
            'items' => $items,
            'meta' => $this->paginationMeta($items),
        ];
    }

    public function createGenre(array $data, User $actor): Genres
    {
        return DB::transaction(function () use ($actor, $data): Genres {
            $genre = new Genres();
            $genre->forceFill($data + [
                'slug' => $data['slug'] ?? Str::slug(trim($data['name'])),
                'status' => $data['status'] ?? true,
                'created_by' => $actor->getKey(),
                'updated_by' => $actor->getKey(),
            ]);
            $genre->save();

            $this->audit->record(
                $actor,
                'genre.created',
                Genres::class,
                $genre->getKey(),
                null,
                $genre->only(['name', 'slug', 'status']),
            );

            return $genre;
        });
    }

    public function updateGenre(Genres $genre, array $data, User $actor): Genres
    {
        DB::transaction(function () use ($actor, $genre, $data): void {
            $locked = $this->repository->lockGenreForUpdate((string) $genre->getKey());
            $before = $locked->only(['name', 'slug', 'status']);
            $locked->forceFill($data + ['updated_by' => $actor->getKey()])->save();

            $this->audit->record(
                $actor,
                'genre.updated',
                Genres::class,
                $locked->getKey(),
                $before,
                $locked->only(['name', 'slug', 'status']),
            );
        });

        return $genre->fresh();
    }

    public function deleteGenre(Genres $genre, User $actor): void
    {
        DB::transaction(function () use ($actor, $genre): void {
            $locked = $this->repository->lockGenreForUpdate((string) $genre->getKey());
            $before = $locked->only(['name', 'slug', 'status']);
            $locked->delete();

            $this->audit->record(
                $actor,
                'genre.deleted',
                Genres::class,
                $locked->getKey(),
                $before,
                ['deleted' => true],
            );
        });
    }

    public function listCastCrew(array $filters): array
    {
        $items = $this->repository->paginateCastCrew($filters);

        return [
            'items' => $items,
            'meta' => $this->paginationMeta($items),
        ];
    }

    public function createCastCrew(array $data, User $actor): CastCrew
    {
        return DB::transaction(function () use ($actor, $data): CastCrew {
            $member = new CastCrew();
            $member->forceFill($data + [
                'status' => $data['status'] ?? true,
                'created_by' => $actor->getKey(),
                'updated_by' => $actor->getKey(),
            ]);
            $member->save();

            $this->audit->record(
                $actor,
                'cast_crew.created',
                CastCrew::class,
                $member->getKey(),
                null,
                $member->only(['name', 'type', 'status']),
            );

            return $member;
        });
    }

    public function updateCastCrew(CastCrew $castCrew, array $data, User $actor): CastCrew
    {
        DB::transaction(function () use ($actor, $castCrew, $data): void {
            $locked = $this->repository->lockCastCrewForUpdate((string) $castCrew->getKey());
            $before = $locked->only(['name', 'type', 'status']);
            $locked->forceFill($data + ['updated_by' => $actor->getKey()])->save();

            $this->audit->record(
                $actor,
                'cast_crew.updated',
                CastCrew::class,
                $locked->getKey(),
                $before,
                $locked->only(['name', 'type', 'status']),
            );
        });

        return $castCrew->fresh();
    }

    public function deleteCastCrew(CastCrew $castCrew, User $actor): void
    {
        DB::transaction(function () use ($actor, $castCrew): void {
            $locked = $this->repository->lockCastCrewForUpdate((string) $castCrew->getKey());
            $before = $locked->only(['name', 'type', 'status']);
            $locked->delete();

            $this->audit->record(
                $actor,
                'cast_crew.deleted',
                CastCrew::class,
                $locked->getKey(),
                $before,
                ['deleted' => true],
            );
        });
    }

    public function bulkImport(array $data, UploadedFile $file, User $actor): array
    {
        $userId = $actor->getKey();
        $path = $file->store('imports', 'local');
        abort_if(! $path, 500, 'The import file could not be stored.');
        $sourceFilename = mb_substr($file->getClientOriginalName(), 0, 255);

        $validation = $this->preflight->validate($data['entity_type'], $path);

        if (! $validation['valid']) {
            Storage::disk('local')->delete($path);

            return [
                'rejected' => true,
                'validation' => $validation,
                'entity_type' => $data['entity_type'],
            ];
        }

        $runId = (string) Str::uuid7();
        $this->repository->insertCatalogImportRun([
            'id' => $runId,
            'requested_by' => $userId,
            'entity_type' => $data['entity_type'],
            'cast_crew_type' => $data['entity_type'] === 'cast_crew' ? ($data['cast_crew_type'] ?? 'actor') : null,
            'source_filename' => $sourceFilename,
            'file_path' => $path,
            'status' => 'queued',
            'queued_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        try {
            RunCatalogImportJob::dispatch($runId);
        } catch (\Throwable $exception) {
            $this->repository->markImportRunDispatchUnknown($runId);
            Log::error('Catalog import queue delivery is uncertain.', ['run_id' => $runId, 'exception' => $exception::class]);
        }

        $dispatchStatus = $this->repository->getImportRunStatus($runId) ?? 'queued';

        $this->audit->record(
            $actor,
            'catalog.bulk_import.dispatched',
            'catalog_import',
            $runId,
            null,
            ['entity_type' => $data['entity_type'], 'source_filename' => $sourceFilename, 'status' => $dispatchStatus],
        );

        return [
            'rejected' => false,
            'data' => [
                'entity_type' => $data['entity_type'],
                'id' => $runId,
                'file_name' => $sourceFilename,
                'file_path' => $path,
                'status' => $dispatchStatus,
                'validation' => [
                    'status' => 'sample_passed',
                    'scope' => 'full_file',
                    'message' => $validation['message'],
                    'errors' => [],
                    'invalid_rows' => 0,
                ],
            ],
        ];
    }

    private function validateAccessRequirements(
        string $access,
        mixed $planId,
        mixed $price,
        mixed $purchaseType,
        mixed $availableFor,
        mixed $accessDuration,
    ): void {
        if ($access === 'paid') {
            abort_unless(! empty($planId), 422, 'Choose an active subscription plan for paid access.');
        }
        if ($access === 'pay-per-view') {
            abort_unless(
                is_numeric($price)
                    && in_array($purchaseType, ['rental', 'onetime'], true)
                    && (int) $availableFor > 0
                    && ($purchaseType !== 'rental' || (int) $accessDuration > 0),
                422,
                'Pay-per-view content needs a price, purchase type, availability window, and rental duration when applicable.',
            );
        }
    }

    /** @param array<string, mixed> $data */
    private function authorizeMediaAssetAssignment(User $actor, array $data): void
    {
        if (array_key_exists('media_asset_id', $data)) {
            abort_unless(
                ExplicitPermission::allows($actor, Permissions::MEDIA_UPDATE),
                403,
                'Media update permission is required to attach a source asset to catalog content.',
            );
        }
    }

    private function assertReadyMediaAsset(mixed $assetId): void
    {
        if ($assetId === null) {
            return;
        }
        abort_unless(
            $this->repository->findReadyMediaAssetForUpdate($assetId) !== null,
            422,
            'Choose a ready media asset that supports this catalog content.',
        );
    }

    private function abortIfReviewLocked(string $contentType, string $contentId): void
    {
        $reviewStatus = $this->repository->latestReviewStatus($contentType, $contentId);

        abort_if(
            in_array($reviewStatus, ['in_review', 'approved'], true),
            409,
            'This content is locked while it is awaiting review or publication.',
        );
    }

    /** @return array<string, int> */
    private function paginationMeta(LengthAwarePaginator $paginator): array
    {
        return [
            'current_page' => $paginator->currentPage(),
            'last_page' => $paginator->lastPage(),
            'per_page' => $paginator->perPage(),
            'total' => $paginator->total(),
        ];
    }

    /** @return array<string, mixed> */
    private function entertainmentAuditSummary(Entertainment $item): array
    {
        $id = (string) $item->getKey();

        return $item->only(['name', 'type', 'movie_access', 'plan_id', 'release_date', 'status', 'media_asset_id']) + [
            'genre_ids' => $this->repository->entertainmentGenreIds($id),
            'talent_ids' => $this->repository->entertainmentTalentIds($id),
        ];
    }

    /** @return array<string, mixed> */
    private function episodeAuditSummary(Episode $episode): array
    {
        return $episode->only(['name', 'entertainment_id', 'season_id', 'episode_number', 'access', 'plan_id', 'release_date', 'status', 'media_asset_id']);
    }
}
