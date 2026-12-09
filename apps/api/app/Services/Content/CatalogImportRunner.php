<?php

namespace App\Services\Content;

use App\Jobs\ImportCastCrewJob;
use App\Jobs\ImportEpisodesJob;
use App\Jobs\ImportGenresJob;
use App\Jobs\ImportMoviesJob;
use App\Jobs\ImportSeasonsJob;
use App\Jobs\ImportTvShowsJob;
use App\Jobs\ImportVideosJob;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

final class CatalogImportRunner
{
    /** @var array<string, class-string> */
    private const JOBS = [
        'movies' => ImportMoviesJob::class,
        'tvshows' => ImportTvShowsJob::class,
        'seasons' => ImportSeasonsJob::class,
        'episodes' => ImportEpisodesJob::class,
        'videos' => ImportVideosJob::class,
        'cast_crew' => ImportCastCrewJob::class,
        'genres' => ImportGenresJob::class,
    ];

    public function run(string $runId, int $queueAttempt): void
    {
        $queueAttempt = max(1, $queueAttempt);
        $claimToken = (string) Str::uuid7();
        $run = DB::transaction(function () use ($runId, $queueAttempt, $claimToken): ?object {
            $run = DB::table('catalog_import_runs')->where('id', $runId)->lockForUpdate()->first();
            if (! $run) return null;
            $newRun = in_array($run->status, ['queued', 'dispatch_unknown'], true) && (int) $run->attempts === 0;
            $retry = in_array($run->status, ['retrying', 'processing'], true) && (int) $run->attempts < $queueAttempt;
            if (! $newRun && ! $retry) return null;

            DB::table('catalog_import_runs')->where('id', $runId)->update([
                'status' => 'processing',
                'attempts' => $queueAttempt,
                'claim_token' => $claimToken,
                'started_at' => $run->started_at ?? now(),
                'error_code' => null,
                'total_rows' => null,
                'successful_rows' => null,
                'failed_rows' => null,
                'updated_at' => now(),
            ]);

            return $run;
        }, 3);

        if (! $run) return;

        try {
            $user = $run->requested_by === null ? null : User::query()->find($run->requested_by);
            $jobClass = self::JOBS[$run->entity_type] ?? null;
            if (! $user || ! $jobClass || ! is_file(storage_path('app/'.$run->file_path))) {
                throw new RuntimeException('The import run could not be resumed.');
            }

            $job = $run->entity_type === 'cast_crew'
                ? new $jobClass($run->file_path, $user->getKey(), $run->cast_crew_type ?: 'actor', $runId, $claimToken)
                : new $jobClass($run->file_path, $user->getKey(), $runId, $claimToken);
            $job->handle();

            DB::table('catalog_import_runs')->where('id', $runId)->where('status', 'processing')->where('claim_token', $claimToken)->update([
                'status' => 'finished', 'finished_at' => now(), 'error_code' => null, 'claim_token' => null, 'updated_at' => now(),
            ]);
        } catch (Throwable $exception) {
            DB::table('catalog_import_runs')->where('id', $runId)->where('status', 'processing')->where('claim_token', $claimToken)->update([
                'status' => 'retrying', 'error_code' => 'processing_failed', 'claim_token' => null, 'updated_at' => now(),
            ]);

            throw $exception;
        }
    }

    public function fail(string $runId, int $queueAttempt): void
    {
        $queueAttempt = max(1, $queueAttempt);
        DB::table('catalog_import_runs')->where('id', $runId)->where('attempts', '<=', $queueAttempt)
            ->whereIn('status', ['queued', 'processing', 'retrying'])->update([
                'status' => 'failed', 'error_code' => 'retry_limit_reached', 'claim_token' => null, 'finished_at' => now(), 'updated_at' => now(),
        ]);
    }
}
