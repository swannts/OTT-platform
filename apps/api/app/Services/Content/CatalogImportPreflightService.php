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

    /** @return array{valid: bool, message: string, errors: list<string>, invalid_rows: ?int} */
    public function validate(string $entityType, string $filePath): array
    {
        [$job, $validKey] = self::VALIDATORS[$entityType] ?? throw new \InvalidArgumentException('Unsupported catalog import type.');

        try {
            $result = $job::validateImportData($filePath);
        } catch (Throwable) {
            return ['valid' => false, 'message' => 'The import file could not be validated. Check its format and required columns.', 'errors' => [], 'invalid_rows' => null];
        }

        $valid = ($result[$validKey] ?? false) === true;
        $allErrors = collect($result['errors'] ?? [])
            ->filter(fn (mixed $error): bool => is_string($error) && trim($error) !== '')
            ->map(fn (string $error): string => mb_substr(trim($error), 0, 500))
            ->values()
            ->all();
        $invalidRows = isset($result['error_count']) ? max(0, (int) $result['error_count']) : null;
        $errors = array_slice($allErrors, 0, 20);
        if ($invalidRows !== null && $invalidRows > count($errors)) {
            $errors[] = 'Additional invalid rows: '.($invalidRows - count($errors)).'.';
        }

        return [
            'valid' => $valid,
            'message' => $valid
                ? 'Full-file import validation passed.'
                : ($invalidRows !== null
                    ? "Full-file validation found {$invalidRows} invalid row(s)."
                    : (string) ($result['message'] ?? 'The import file did not pass validation.')),
            'errors' => $errors,
            'invalid_rows' => $invalidRows,
        ];
    }
}
