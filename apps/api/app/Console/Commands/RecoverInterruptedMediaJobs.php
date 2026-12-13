<?php

namespace App\Console\Commands;

use App\Models\MediaAsset;
use App\Models\MediaProcessingJob;
use App\Services\Media\MediaQueueDispatcher;
use App\Support\Operations\OperationsEventLogger;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class RecoverInterruptedMediaJobs extends Command
{
    protected $signature = 'media:recover-interrupted-jobs {--minutes=15 : Stale processing threshold in minutes}';

    protected $description = 'Recover stale processing media jobs or queue-unavailable jobs by re-publishing or failing exhausted jobs.';

    public function handle(OperationsEventLogger $operationsLogger): int
    {
        if (! Schema::hasTable('media_processing_jobs') || ! Schema::hasTable('media_assets')) {
            return self::SUCCESS;
        }

        $minutes = max(1, (int) $this->option('minutes'));
        $cutoff = now('UTC')->subMinutes($minutes);

        $recovered = 0;
        $failed = 0;

        MediaProcessingJob::query()
            ->where(function ($query) use ($cutoff): void {
                $query->where(function ($processing) use ($cutoff): void {
                    $processing->where('status', 'processing')
                        ->where('updated_at', '<', $cutoff);
                })->orWhere(function ($unavailable): void {
                    $unavailable->where('status', 'failed')
                        ->where('failure_code', 'queue_unavailable');
                });
            })
            ->whereHas('asset', function ($asset): void {
                $asset->where(function ($provider): void {
                    $provider->whereNull('processing_provider')
                        ->orWhere('processing_provider', '!=', 'bunny');
                });
            })
            ->orderBy('id')
            ->chunkById(100, function ($jobs) use ($cutoff, $operationsLogger, &$recovered, &$failed): void {
                foreach ($jobs as $candidate) {
                    $action = DB::transaction(function () use ($candidate, $cutoff): string {
                        $job = MediaProcessingJob::query()->whereKey($candidate->id)->lockForUpdate()->first();
                        if (! $job) {
                            return 'skip';
                        }

                        $isStaleProcessing = $job->status === 'processing' && $job->updated_at && $job->updated_at->lt($cutoff);
                        $isQueueUnavailable = $job->status === 'failed' && $job->failure_code === 'queue_unavailable';

                        if (! $isStaleProcessing && ! $isQueueUnavailable) {
                            return 'skip';
                        }

                        $asset = MediaAsset::query()->whereKey($job->media_asset_id)->lockForUpdate()->first();
                        if (! $asset || $asset->processing_provider === 'bunny') {
                            return 'skip';
                        }

                        if ((int) $job->attempts < (int) $job->max_attempts) {
                            $job->forceFill([
                                'status' => 'queued',
                                'stage' => 'recovery_queued',
                                'processing_token' => null,
                                'failure_code' => null,
                                'failure_message' => null,
                                'completed_at' => null,
                            ])->save();

                            if ($asset->status !== 'ready') {
                                $asset->forceFill([
                                    'status' => 'queued',
                                    'failure_code' => null,
                                ])->save();
                            }

                            return 'republish';
                        }

                        $job->forceFill([
                            'status' => 'failed',
                            'processing_token' => null,
                            'failure_code' => 'interrupted_max_attempts',
                            'failure_message' => 'Interrupted processing job exceeded maximum recovery attempts.',
                            'completed_at' => now('UTC'),
                        ])->save();

                        if ($asset->status !== 'ready' && ! filled($asset->rendition_path)) {
                            $asset->forceFill([
                                'status' => 'failed',
                                'failure_code' => 'interrupted_max_attempts',
                            ])->save();
                        }

                        return 'exhausted';
                    }, 3);

                    if ($action === 'skip') {
                        continue;
                    }

                    if ($action === 'exhausted') {
                        $operationsLogger->record('media.job.recovery_failed');
                        $failed++;
                        continue;
                    }

                    $priority = max(1, min(255, (int) ($candidate->priority ?? 100)));
                    $published = MediaQueueDispatcher::publish(
                        'media.transcode.requested',
                        [
                            'media_asset_id' => $candidate->media_asset_id,
                            'job_id' => $candidate->id,
                            'priority' => $priority,
                        ],
                        'media-job-'.$candidate->id,
                        $priority,
                    );

                    if ($published) {
                        $operationsLogger->record('media.job.recovered');
                        $recovered++;
                    } else {
                        DB::transaction(function () use ($candidate): void {
                            $job = MediaProcessingJob::query()->whereKey($candidate->id)->lockForUpdate()->first();
                            if ($job && $job->status === 'queued') {
                                $job->forceFill([
                                    'status' => 'failed',
                                    'processing_token' => null,
                                    'attempts' => (int) $job->attempts + 1,
                                    'failure_code' => 'queue_unavailable',
                                    'failure_message' => 'Recovery re-publish failed: queue unavailable.',
                                    'completed_at' => now('UTC'),
                                ])->save();
                            }
                        }, 3);
                        $operationsLogger->record('media.job.recovery_failed');
                        $failed++;
                    }
                }
            });

        $this->info("Recovered {$recovered} interrupted media job(s); marked {$failed} as failed.");

        return self::SUCCESS;
    }
}
