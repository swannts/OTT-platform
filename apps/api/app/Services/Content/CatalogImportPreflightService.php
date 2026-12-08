<?php

namespace App\Services\Content;

use App\Jobs\ImportCastCrewJob;
use App\Jobs\ImportEpisodesJob;
use App\Jobs\ImportGenresJob;
use App\Jobs\ImportMoviesJob;
use App\Jobs\ImportSeasonsJob;
use App\Jobs\ImportTvShowsJob;
use App\Jobs\ImportVideosJob;
use Throwable;

final class CatalogImportPreflightService
{
    private const VALIDATORS = [
        'movies' => [ImportMoviesJob::class, 'valid'],
        'tvshows' => [ImportTvShowsJob::class, 'valid'],
        'seasons' => [ImportSeasonsJob::class, 'valid'],
        'episodes' => [ImportEpisodesJob::class, 'valid'],
        'videos' => [ImportVideosJob::class, 'success'],
        'cast_crew' => [ImportCastCrewJob::class, 'success'],
        'genres' => [ImportGenresJob::class, 'success'],
    ];

    /** @return array{valid: bool, message: string, errors: list<string>} */
    public function validate(string $entityType, string $filePath): array
    {
        [$job, $validKey] = self::VALIDATORS[$entityType] ?? throw new \InvalidArgumentException('Unsupported catalog import type.');

        try {
            $result = $job::validateImportData($filePath);
        } catch (Throwable) {
            return ['valid' => false, 'message' => 'The import file could not be validated. Check its format and required columns.', 'errors' => []];
        }

        $valid = ($result[$validKey] ?? false) === true;
        $errors = collect($result['errors'] ?? [])
            ->filter(fn (mixed $error): bool => is_string($error) && trim($error) !== '')
            ->map(fn (string $error): string => mb_substr(trim($error), 0, 500))
            ->take(20)
            ->values()
            ->all();

        return [
            'valid' => $valid,
            'message' => $valid ? 'Initial import validation passed.' : (string) ($result['message'] ?? 'The import file did not pass validation.'),
            'errors' => $errors,
        ];
    }
}
