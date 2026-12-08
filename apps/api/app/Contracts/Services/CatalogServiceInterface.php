<?php

namespace App\Contracts\Services;

use App\Models\User;
use Illuminate\Http\UploadedFile;
use Modules\CastCrew\Models\CastCrew;
use Modules\Entertainment\Models\Entertainment;
use Modules\Episode\Models\Episode;
use Modules\Genres\Models\Genres;
use Modules\Season\Models\Season;

interface CatalogServiceInterface
{
    /** @param array<string, mixed> $filters @return array{data: mixed, meta: array<string, int>} */
    public function listEntertainments(array $filters): array;

    /** @param array<string, mixed> $data */
    public function createEntertainment(array $data, User $actor): Entertainment;

    /** @return array<string, mixed> */
    public function showEntertainmentRelations(Entertainment $entertainment): array;

    /** @param array<string, mixed> $data */
    public function updateEntertainment(Entertainment $entertainment, array $data, User $actor): Entertainment;

    public function deleteEntertainment(Entertainment $entertainment, User $actor): void;

    /** @param array<string, mixed> $filters @return array{data: mixed, meta: array<string, int>} */
    public function listSeasons(array $filters): array;

    /** @param array<string, mixed> $data */
    public function createSeason(array $data, User $actor): Season;

    /** @param array<string, mixed> $data */
    public function updateSeason(Season $season, array $data, User $actor): Season;

    public function deleteSeason(Season $season, User $actor): void;

    /** @param array<string, mixed> $filters @return array{data: mixed, meta: array<string, int>} */
    public function listEpisodes(array $filters): array;

    /** @param array<string, mixed> $data */
    public function createEpisode(array $data, User $actor): Episode;

    /** @param array<string, mixed> $data */
    public function updateEpisode(Episode $episode, array $data, User $actor): Episode;

    /** @return array{deleted: bool, retained_media_asset_id: mixed} */
    public function deleteEpisode(Episode $episode, User $actor): array;

    /** @param array<string, mixed> $filters @return array{data: mixed, meta: array<string, int>} */
    public function listGenres(array $filters): array;

    /** @param array<string, mixed> $data */
    public function createGenre(array $data, User $actor): Genres;

    /** @param array<string, mixed> $data */
    public function updateGenre(Genres $genre, array $data, User $actor): Genres;

    public function deleteGenre(Genres $genre, User $actor): void;

    /** @param array<string, mixed> $filters @return array{data: mixed, meta: array<string, int>} */
    public function listCastCrew(array $filters): array;

    /** @param array<string, mixed> $data */
    public function createCastCrew(array $data, User $actor): CastCrew;

    /** @param array<string, mixed> $data */
    public function updateCastCrew(CastCrew $castCrew, array $data, User $actor): CastCrew;

    public function deleteCastCrew(CastCrew $castCrew, User $actor): void;

    /** @param array<string, mixed> $data @return array<string, mixed> */
    public function bulkImport(array $data, UploadedFile $file, User $actor): array;
}
