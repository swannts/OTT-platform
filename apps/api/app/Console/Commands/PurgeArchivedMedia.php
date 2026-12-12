<?php

namespace App\Console\Commands;

use App\Models\MediaAsset;
use App\Services\Media\BunnyStreamProvider;
use App\Services\Media\S3MediaProvider;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class PurgeArchivedMedia extends Command
{
    private const MAX_PURGE_ATTEMPTS = 5;

    private const LEASE_MINUTES = 10;

    protected $signature = 'media:purge-archived {--days=30 : Minimum archive age in days before purging} {--dry-run : Report eligible assets without deleting files or records}';

    protected $description = 'Purge soft-deleted unattached media assets archived longer than the retention period using durable deletion states.';

    public function handle(BunnyStreamProvider $bunny): int
    {
        if (! Schema::hasTable('media_assets')) {
            return self::SUCCESS;
        }

        $days = max(1, (int) $this->option('days'));
        $dryRun = (bool) $this->option('dry-run');
        $cutoff = now('UTC')->subDays($days);
        $now = now('UTC');
        $ownerId = (string) Str::uuid();

        $hasLifecycleCols = Schema::hasColumn('media_assets', 'deletion_state')
            && Schema::hasColumn('media_assets', 'purge_lease_expires_at')
            && Schema::hasColumn('media_assets', 'purge_attempts');

        $query = MediaAsset::onlyTrashed()
            ->where(function ($builder) use ($cutoff): void {
                $builder->where('archived_at', '<', $cutoff)
                    ->orWhere(function ($fallback) use ($cutoff): void {
                        $fallback->whereNull('archived_at')->where('deleted_at', '<', $cutoff);
                    });
            })
            ->whereDoesntHave('entertainments')
            ->whereDoesntHave('episodes')
            ->whereDoesntHave('videos')
            ->whereNotExists(function ($sub): void {
                $sub->selectRaw('1')
                    ->from('media_assets as child_assets')
                    ->whereColumn('child_assets.replaces_asset_id', 'media_assets.id');
            })
            ->whereDoesntHave('processingJobs', fn ($jobs) => $jobs->whereIn('status', ['queued', 'processing']));

        if (Schema::hasTable('media_replacement_requests')) {
            $query->whereNotExists(function ($sub): void {
                $sub->selectRaw('1')
                    ->from('media_replacement_requests')
                    ->where('status', 'pending')
                    ->where(function ($ref): void {
                        $ref->whereColumn('proposed_media_asset_id', 'media_assets.id')
                            ->orWhereColumn('current_media_asset_id', 'media_assets.id');
                    });
            });
        }

        if ($hasLifecycleCols) {
            $query->where(function ($builder) use ($now): void {
                $builder->whereNull('deletion_state')
                    ->orWhere('deletion_state', 'failed')
                    ->orWhere(function ($expiredLease) use ($now): void {
                        $expiredLease->where('deletion_state', 'deleting')
                            ->where(function ($lease) use ($now): void {
                                $lease->whereNull('purge_lease_expires_at')
                                    ->orWhere('purge_lease_expires_at', '<', $now);
                            });
                    });
            })
                ->where('purge_attempts', '<', self::MAX_PURGE_ATTEMPTS)
                ->where(function ($backoff) use ($now): void {
                    $backoff->whereNull('next_purge_at')
                        ->orWhere('next_purge_at', '<=', $now);
                });
        }

        $eligibleCount = 0;
        $purgedCount = 0;
        $failedCount = 0;

        $query->chunkById(100, function ($assets) use (
            $dryRun,
            $cutoff,
            $bunny,
            $ownerId,
            $hasLifecycleCols,
            &$eligibleCount,
            &$purgedCount,
            &$failedCount
        ): void {
            foreach ($assets as $asset) {
                $eligibleCount++;
                if ($dryRun) {
                    continue;
                }

                // Phase 1: Short locked transaction to claim asset with an expiring lease.
                $claimed = DB::transaction(function () use ($asset, $cutoff, $ownerId, $hasLifecycleCols): ?MediaAsset {
                    $locked = MediaAsset::onlyTrashed()->lockForUpdate()->find($asset->id);
                    if (! $locked) {
                        return null;
                    }

                    $archiveDate = $locked->archived_at ?? $locked->deleted_at;
                    if (! $archiveDate || $archiveDate->greaterThanOrEqualTo($cutoff)) {
                        return null;
                    }

                    if ($hasLifecycleCols) {
                        $now = now('UTC');
                        $leaseActive = $locked->deletion_state === 'deleting'
                            && $locked->purge_lease_expires_at !== null
                            && $locked->purge_lease_expires_at->isFuture();
                        if ($leaseActive || (int) $locked->purge_attempts >= self::MAX_PURGE_ATTEMPTS) {
                            return null;
                        }
                        if ($locked->next_purge_at !== null && $locked->next_purge_at->isFuture()) {
                            return null;
                        }
                    }

                    $hasActiveReferences = $locked->entertainments()->exists()
                        || $locked->episodes()->exists()
                        || $locked->videos()->exists()
                        || MediaAsset::withTrashed()->where('replaces_asset_id', $locked->id)->exists()
                        || $locked->processingJobs()->whereIn('status', ['queued', 'processing'])->exists()
                        || DB::table('media_upload_sessions')
                            ->where('media_asset_id', $locked->id)
                            ->whereIn('status', ['uploading', 'assembling', 'completing'])
                            ->where('expires_at', '>', now('UTC'))
                            ->exists()
                        || (Schema::hasTable('media_replacement_requests') && DB::table('media_replacement_requests')
                            ->where('status', 'pending')
                            ->where(function ($ref) use ($locked): void {
                                $ref->where('proposed_media_asset_id', $locked->id)
                                    ->orWhere('current_media_asset_id', $locked->id);
                            })
                            ->exists());

                    if ($hasActiveReferences) {
                        return null;
                    }

                    $claimFields = ['purging_at' => now('UTC')];
                    if ($hasLifecycleCols) {
                        $claimFields['deletion_state'] = 'deleting';
                        $claimFields['purge_lease_owner'] = $ownerId;
                        $claimFields['purge_lease_expires_at'] = now('UTC')->addMinutes(self::LEASE_MINUTES);
                    }
                    $locked->forceFill($claimFields)->save();

                    return $locked->load(['assetTracks' => fn ($tracks) => $tracks->withTrashed()]);
                }, 3);

                if (! $claimed) {
                    continue;
                }

                // Phase 2: Irreversible provider & storage deletions outside any DB transaction.
                $errorMessage = $this->deleteExternalArtifacts($claimed, $bunny);

                // Phase 3: Short locked transaction to finalize forceDelete or schedule bounded retry.
                $finalized = DB::transaction(function () use ($claimed, $errorMessage, $ownerId, $hasLifecycleCols): bool {
                    $locked = MediaAsset::onlyTrashed()->lockForUpdate()->find($claimed->id);
                    if (! $locked) {
                        return false;
                    }

                    if ($hasLifecycleCols && $locked->purge_lease_owner !== $ownerId) {
                        return false;
                    }

                    if ($errorMessage === null) {
                        $locked->assetTracks()->withTrashed()->forceDelete();
                        $locked->forceDelete();

                        return true;
                    }

                    if ($hasLifecycleCols) {
                        $attempts = ((int) $locked->purge_attempts) + 1;
                        $backoffMinutes = min(1440, (int) pow(2, $attempts) * 5);
                        $locked->forceFill([
                            'deletion_state' => 'failed',
                            'purge_lease_owner' => null,
                            'purge_lease_expires_at' => null,
                            'purge_attempts' => $attempts,
                            'next_purge_at' => now('UTC')->addMinutes($backoffMinutes),
                            'last_purge_error' => substr($errorMessage, 0, 2000),
                        ])->save();
                    }

                    return false;
                }, 3);

                if ($finalized) {
                    $purgedCount++;
                } elseif ($errorMessage !== null) {
                    $failedCount++;
                    Log::warning('Archived media purge failed; scheduled bounded retry.', [
                        'media_asset_id' => $claimed->id,
                        'error' => $errorMessage,
                    ]);
                }
            }
        });

        if ($dryRun) {
            $this->info("[Dry run] Found {$eligibleCount} archived unattached media asset(s) older than {$days} day(s).");
        } else {
            $this->info("Purged {$purgedCount} archived unattached media asset(s) older than {$days} day(s) (failed/deferred: {$failedCount}).");
        }

        return self::SUCCESS;
    }

    private function deleteExternalArtifacts(MediaAsset $asset, BunnyStreamProvider $bunny): ?string
    {
        if ($asset->processing_provider === 'bunny' && $asset->provider_video_id) {
            if (! app(\App\Services\Integrations\IntegrationSettingsService::class)->bunny('enabled')) {
                return 'Bunny Stream provider is disabled; cannot delete remote video.';
            }

            try {
                $bunny->deleteVideoGuid((string) $asset->provider_video_id);
            } catch (\Throwable $exception) {
                return 'Bunny remote deletion failed: '.$exception->getMessage();
            }
        }

        if (in_array($asset->disk, ['s3', 'r2'], true) && $asset->getRawOriginal('source_path')) {
            try {
                $s3 = new S3MediaProvider((string) $asset->disk);
                $s3->deleteVideo($asset);
            } catch (\Throwable $exception) {
                return 'S3/R2 source deletion failed: '.$exception->getMessage();
            }
        }

        if (in_array($asset->disk, ['private', 's3', 'r2'], true)) {
            try {
                $disk = Storage::disk($asset->disk);

                $sourcePath = $asset->getRawOriginal('source_path');
                if (is_string($sourcePath) && $sourcePath !== '' && $disk->exists($sourcePath)) {
                    if (! $disk->delete($sourcePath) && $disk->exists($sourcePath)) {
                        return "Failed to delete source file '{$sourcePath}'.";
                    }
                }

                $renditionPath = $asset->getRawOriginal('rendition_path');
                if (is_string($renditionPath) && $renditionPath !== '') {
                    $trimmed = trim($renditionPath, '/');
                    if ($disk->exists($renditionPath)) {
                        if (! $disk->delete($renditionPath) && $disk->exists($renditionPath)) {
                            return "Failed to delete rendition file '{$renditionPath}'.";
                        }
                    } elseif ($trimmed !== '' && $disk->directoryExists($trimmed)) {
                        if (! $disk->deleteDirectory($trimmed) && $disk->directoryExists($trimmed)) {
                            return "Failed to delete rendition directory '{$trimmed}'.";
                        }
                    }
                }
            } catch (\Throwable $exception) {
                return 'Storage deletion error: '.$exception->getMessage();
            }
        }

        foreach ($asset->assetTracks as $track) {
            $trackPath = $track->getRawOriginal('path');
            if (! is_string($trackPath) || $trackPath === '' || ! in_array($track->disk, ['private', 's3', 'r2'], true)) {
                continue;
            }

            try {
                $trackDisk = Storage::disk($track->disk);
                if ($trackDisk->exists($trackPath) && ! $trackDisk->delete($trackPath) && $trackDisk->exists($trackPath)) {
                    return "Failed to delete track file '{$trackPath}'.";
                }
            } catch (\Throwable $exception) {
                return 'Track storage deletion error: '.$exception->getMessage();
            }
        }

        return null;
    }
}
