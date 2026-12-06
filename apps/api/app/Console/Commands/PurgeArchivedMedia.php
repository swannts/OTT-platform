<?php

namespace App\Console\Commands;

use App\Models\MediaAsset;
use App\Models\MediaUploadSession;
use App\Services\Media\BunnyStreamProvider;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

class PurgeArchivedMedia extends Command
{
    protected $signature = 'media:purge-archived {--days=30 : Minimum archive age in days before purging} {--dry-run : Report eligible assets without deleting files or records}';

    protected $description = 'Purge soft-deleted unattached media assets archived longer than the retention period.';

    public function handle(): int
    {
        if (! Schema::hasTable('media_assets')) {
            return self::SUCCESS;
        }

        $days = max(1, (int) $this->option('days'));
        $dryRun = (bool) $this->option('dry-run');
        $cutoff = now('UTC')->subDays($days);

        $query = MediaAsset::onlyTrashed()
            ->where(function ($builder) use ($cutoff): void {
                $builder->where('archived_at', '<', $cutoff)
                    ->orWhere(function ($fallback) use ($cutoff): void {
                        $fallback->whereNull('archived_at')->where('deleted_at', '<', $cutoff);
                    });
            })
            ->whereNull('purging_at')
            ->whereDoesntHave('entertainments')
            ->whereDoesntHave('episodes')
            ->whereDoesntHave('videos')
            ->whereDoesntHave('replacements')
            ->with(['assetTracks' => fn ($tracks) => $tracks->withTrashed()]);

        $eligibleCount = 0;
        $purgedCount = 0;
        $skippedCount = 0;

        $query->chunkById(100, function ($assets) use ($dryRun, $cutoff, &$eligibleCount, &$purgedCount, &$skippedCount): void {
            foreach ($assets as $candidate) {
                $eligibleCount++;
                if ($dryRun) {
                    continue;
                }

                // Phase 1: Short transaction with lockForUpdate() to verify eligibility and claim asset
                $claimed = DB::transaction(function () use ($candidate, $cutoff, &$skippedCount): ?MediaAsset {
                    $asset = MediaAsset::withTrashed()
                        ->whereKey($candidate->id)
                        ->with(['assetTracks' => fn ($tracks) => $tracks->withTrashed()])
                        ->lockForUpdate()
                        ->first();

                    if (! $asset || ! $asset->trashed() || $asset->purging_at !== null) {
                        return null;
                    }

                    $archivedAt = $asset->archived_at ?? $asset->deleted_at;
                    if (! $archivedAt || ! $archivedAt->lt($cutoff)) {
                        return null;
                    }

                    if (
                        $asset->entertainments()->exists()
                        || $asset->episodes()->exists()
                        || $asset->videos()->exists()
                    ) {
                        $skippedCount++;
                        return null;
                    }

                    if (MediaAsset::withTrashed()->where('replaces_asset_id', $asset->id)->exists()) {
                        $skippedCount++;
                        return null;
                    }

                    if ($asset->processingJobs()->whereIn('status', ['pending', 'queued', 'processing'])->exists()) {
                        $skippedCount++;
                        return null;
                    }

                    if (Schema::hasTable('media_upload_sessions')) {
                        $hasActiveSession = MediaUploadSession::query()
                            ->where(function ($q) use ($asset): void {
                                $q->where('media_asset_id', $asset->id)
                                    ->orWhere('replaces_asset_id', $asset->id);
                            })
                            ->whereIn('status', ['uploading', 'assembling'])
                            ->where('expires_at', '>', now('UTC'))
                            ->exists();

                        if ($hasActiveSession) {
                            $skippedCount++;
                            return null;
                        }
                    }

                    $asset->forceFill(['purging_at' => now('UTC')])->save();

                    return $asset;
                }, 3);

                if (! $claimed) {
                    continue;
                }

                // Phase 2: Outside DB transaction, execute irreversible remote and storage deletions
                $allDeleted = $this->deleteExternalArtifacts($claimed);

                if (! $allDeleted) {
                    Log::error('Archived media purge stopped after partial/failed external deletion; leaving purging_at set for safe retry.', [
                        'media_asset_id' => $claimed->id,
                    ]);
                    $skippedCount++;
                    continue;
                }

                // Phase 3: Short transaction to permanently delete DB records only after all external deletions succeeded
                $purged = DB::transaction(function () use ($claimed): bool {
                    $asset = MediaAsset::withTrashed()
                        ->whereKey($claimed->id)
                        ->lockForUpdate()
                        ->first();

                    if (! $asset || ! $asset->trashed() || $asset->purging_at === null) {
                        return false;
                    }

                    $asset->assetTracks()->withTrashed()->forceDelete();
                    $asset->forceDelete();

                    return true;
                }, 3);

                if ($purged) {
                    $purgedCount++;
                }
            }
        });

        if ($dryRun) {
            $this->info("[Dry run] Found {$eligibleCount} archived unattached media asset(s) older than {$days} day(s).");
        } else {
            $this->info("Purged {$purgedCount} archived unattached media asset(s) older than {$days} day(s); skipped {$skippedCount}.");
        }

        return self::SUCCESS;
    }

    private function deleteExternalArtifacts(MediaAsset $asset): bool
    {
        if ($asset->processing_provider === 'bunny' && filled($asset->provider_video_id)) {
            if (! config('media_providers.bunny.enabled')) {
                Log::error('Skipping archived Bunny media purge because Bunny Stream is disabled or unconfigured.', [
                    'media_asset_id' => $asset->id,
                ]);
                return false;
            }

            try {
                app(BunnyStreamProvider::class)->deleteVideoGuid((string) $asset->provider_video_id);
            } catch (\Throwable $exception) {
                Log::error('Skipping archived Bunny media purge because remote deletion failed.', [
                    'media_asset_id' => $asset->id,
                    'exception' => $exception::class,
                ]);
                return false;
            }
        }

        $allSucceeded = true;

        if ($asset->disk !== 'bunny-stream' && filled($asset->disk)) {
            $disk = Storage::disk($asset->disk);

            $sourcePath = $asset->getRawOriginal('source_path');
            if (is_string($sourcePath) && $sourcePath !== '' && $disk->exists($sourcePath)) {
                $deleted = $disk->delete($sourcePath);
                if (! $deleted || $disk->exists($sourcePath)) {
                    Log::error('Failed to delete archived media source file.', [
                        'media_asset_id' => $asset->id,
                        'path' => $sourcePath,
                    ]);
                    $allSucceeded = false;
                }
            }

            $renditionPath = $asset->getRawOriginal('rendition_path');
            if (is_string($renditionPath) && $renditionPath !== '') {
                $trimmed = trim($renditionPath, '/');
                if ($disk->exists($renditionPath)) {
                    $deleted = $disk->delete($renditionPath);
                    if (! $deleted || $disk->exists($renditionPath)) {
                        Log::error('Failed to delete archived media rendition file.', [
                            'media_asset_id' => $asset->id,
                            'path' => $renditionPath,
                        ]);
                        $allSucceeded = false;
                    }
                } elseif ($trimmed !== '' && $disk->directoryExists($trimmed)) {
                    $deleted = $disk->deleteDirectory($trimmed);
                    if (! $deleted || $disk->directoryExists($trimmed)) {
                        Log::error('Failed to delete archived media rendition directory.', [
                            'media_asset_id' => $asset->id,
                            'path' => $trimmed,
                        ]);
                        $allSucceeded = false;
                    }
                }
            }
        }

        foreach ($asset->assetTracks as $track) {
            $trackPath = $track->getRawOriginal('path');
            if ($track->disk !== 'bunny-stream' && filled($track->disk) && is_string($trackPath) && $trackPath !== '') {
                $trackDisk = Storage::disk($track->disk);
                if ($trackDisk->exists($trackPath)) {
                    $deleted = $trackDisk->delete($trackPath);
                    if (! $deleted || $trackDisk->exists($trackPath)) {
                        Log::error('Failed to delete archived media track file.', [
                            'media_asset_id' => $asset->id,
                            'track_id' => $track->id,
                            'path' => $trackPath,
                        ]);
                        $allSucceeded = false;
                    }
                }
            }
        }

        return $allSucceeded;
    }
}
