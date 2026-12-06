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
        $disk = Storage::disk('private');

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
            ->whereDoesntHave('replacements')
            ->with(['assetTracks' => fn ($tracks) => $tracks->withTrashed()]);

        $eligibleCount = 0;
        $purgedCount = 0;
        $skippedCount = 0;

        $query->chunkById(100, function ($assets) use ($dryRun, $disk, $cutoff, &$eligibleCount, &$purgedCount, &$skippedCount): void {
            foreach ($assets as $candidate) {
                $eligibleCount++;
                if ($dryRun) {
                    continue;
                }

                $purged = DB::transaction(function () use ($candidate, $disk, $cutoff, &$skippedCount): bool {
                    $asset = MediaAsset::withTrashed()
                        ->whereKey($candidate->id)
                        ->with(['assetTracks' => fn ($tracks) => $tracks->withTrashed()])
                        ->lockForUpdate()
                        ->first();

                    if (! $asset || ! $asset->trashed()) {
                        return false;
                    }

                    $archivedAt = $asset->archived_at ?? $asset->deleted_at;
                    if (! $archivedAt || ! $archivedAt->lt($cutoff)) {
                        return false;
                    }

                    if (
                        $asset->entertainments()->exists()
                        || $asset->episodes()->exists()
                        || $asset->videos()->exists()
                    ) {
                        $skippedCount++;
                        return false;
                    }

                    if (MediaAsset::withTrashed()->where('replaces_asset_id', $asset->id)->exists()) {
                        $skippedCount++;
                        return false;
                    }

                    if ($asset->processingJobs()->whereIn('status', ['pending', 'queued', 'processing'])->exists()) {
                        $skippedCount++;
                        return false;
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
                            return false;
                        }
                    }

                    if ($asset->processing_provider === 'bunny' && filled($asset->provider_video_id)) {
                        if (! config('media_providers.bunny.enabled')) {
                            Log::error('Skipping archived Bunny media purge because Bunny Stream is disabled or unconfigured.', [
                                'media_asset_id' => $asset->id,
                            ]);
                            $skippedCount++;
                            return false;
                        }

                        try {
                            app(BunnyStreamProvider::class)->deleteVideoGuid((string) $asset->provider_video_id);
                        } catch (\Throwable $exception) {
                            Log::error('Skipping archived Bunny media purge because remote deletion failed.', [
                                'media_asset_id' => $asset->id,
                                'exception' => $exception::class,
                            ]);
                            $skippedCount++;
                            return false;
                        }
                    }

                    if ($asset->disk === 'private') {
                        $sourcePath = $asset->getRawOriginal('source_path');
                        if (is_string($sourcePath) && $sourcePath !== '' && $disk->exists($sourcePath)) {
                            $deleted = $disk->delete($sourcePath);
                            if (! $deleted || $disk->exists($sourcePath)) {
                                Log::error('Aborting archived media purge: failed to delete source file.', [
                                    'media_asset_id' => $asset->id,
                                    'path' => $sourcePath,
                                ]);
                                $skippedCount++;
                                return false;
                            }
                        }

                        $renditionPath = $asset->getRawOriginal('rendition_path');
                        if (is_string($renditionPath) && $renditionPath !== '') {
                            $trimmed = trim($renditionPath, '/');
                            if ($disk->exists($renditionPath)) {
                                $deleted = $disk->delete($renditionPath);
                                if (! $deleted || $disk->exists($renditionPath)) {
                                    Log::error('Aborting archived media purge: failed to delete rendition file.', [
                                        'media_asset_id' => $asset->id,
                                        'path' => $renditionPath,
                                    ]);
                                    $skippedCount++;
                                    return false;
                                }
                            } elseif ($trimmed !== '' && $disk->directoryExists($trimmed)) {
                                $deleted = $disk->deleteDirectory($trimmed);
                                if (! $deleted || $disk->directoryExists($trimmed)) {
                                    Log::error('Aborting archived media purge: failed to delete rendition directory.', [
                                        'media_asset_id' => $asset->id,
                                        'path' => $trimmed,
                                    ]);
                                    $skippedCount++;
                                    return false;
                                }
                            }
                        }
                    }

                    foreach ($asset->assetTracks as $track) {
                        $trackPath = $track->getRawOriginal('path');
                        if ($track->disk === 'private' && is_string($trackPath) && $trackPath !== '' && $disk->exists($trackPath)) {
                            $deleted = $disk->delete($trackPath);
                            if (! $deleted || $disk->exists($trackPath)) {
                                Log::error('Aborting archived media purge: failed to delete track file.', [
                                    'media_asset_id' => $asset->id,
                                    'track_id' => $track->id,
                                    'path' => $trackPath,
                                ]);
                                $skippedCount++;
                                return false;
                            }
                        }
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
}
