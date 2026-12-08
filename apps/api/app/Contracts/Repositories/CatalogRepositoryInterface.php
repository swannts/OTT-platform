<?php

namespace App\Contracts\Repositories;

use App\Models\AdminContentReviewSubmission;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Modules\CastCrew\Models\CastCrew;
use Modules\Entertainment\Models\Entertainment;
use Modules\Episode\Models\Episode;
use Modules\Genres\Models\Genres;
use Modules\Season\Models\Season;

interface CatalogRepositoryInterface
{
    /** @param array<string, mixed> $filters */
    public function paginateEntertainments(array $filters): LengthAwarePaginator;

    /** @return array<string, mixed> */
    public function entertainmentRelations(Entertainment $entertainment): array;

    /** @return array<int, string> */
    public function entertainmentGenreIds(string $entertainmentId): array;

    /** @return array<int, string> */
    public function entertainmentTalentIds(string $entertainmentId): array;

    /** @param array<int, string> $genreIds @param array<int, string> $talentIds */
    public function syncEntertainmentAssignments(Entertainment $item, array $genreIds, array $talentIds, int $actorId): void;

    public function lockEntertainmentForUpdate(string $id): Entertainment;

    /** @param array<string, mixed> $filters */
    public function paginateSeasons(array $filters): LengthAwarePaginator;

    public function lockSeasonForUpdate(string $id): Season;

    /** @param array<string, mixed> $filters */
    public function paginateEpisodes(array $filters): LengthAwarePaginator;

    public function lockEpisodeForUpdate(string $id): Episode;

    /** @param array<string, mixed> $filters */
    public function paginateGenres(array $filters): LengthAwarePaginator;

    public function lockGenreForUpdate(string $id): Genres;

    /** @param array<string, mixed> $filters */
    public function paginateCastCrew(array $filters): LengthAwarePaginator;

    public function lockCastCrewForUpdate(string $id): CastCrew;

    public function latestReviewStatus(string $contentType, string $contentId): ?string;

    /** @return Collection<string, AdminContentReviewSubmission> */
    public function latestReviewStatuses(string $contentType, Collection $contentIds): Collection;

    public function findReadyMediaAssetForUpdate(mixed $assetId): ?object;

    /** @param array<string, mixed> $attributes */
    public function insertCatalogImportRun(array $attributes): void;

    public function markImportRunDispatchUnknown(string $runId): void;

    public function getImportRunStatus(string $runId): ?string;
}
