<?php

namespace App\Console\Commands;

use App\Models\MediaAsset;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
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
            ->with(['assetTracks' => fn ($tracks) => $tracks->withTrashed()]);

        $eligibleCount = 0;
        $purgedCount = 0;

        $query->chunkById(100, function ($assets) use ($dryRun, $disk, &$eligibleCount, &$purgedCount): void {
            foreach ($assets as $asset) {
                $eligibleCount++;
                if ($dryRun) {
                    continue;
                }

                if ($asset->disk === 'private') {
                    $sourcePath = $asset->getRawOriginal('source_path');
                    if (is_string($sourcePath) && $sourcePath !== '' && $disk->exists($sourcePath)) {
                        $disk->delete($sourcePath);
                    }

                    $renditionPath = $asset->getRawOriginal('rendition_path');
                    if (is_string($renditionPath) && $renditionPath !== '') {
                        $trimmed = trim($renditionPath, '/');
                        if ($disk->exists($renditionPath)) {
                            $disk->delete($renditionPath);
                        } elseif ($trimmed !== '' && $disk->directoryExists($trimmed)) {
                            $disk->deleteDirectory($trimmed);
                        }
                    }
                }

                foreach ($asset->assetTracks as $track) {
                    $trackPath = $track->getRawOriginal('path');
                    if ($track->disk === 'private' && is_string($trackPath) && $trackPath !== '' && $disk->exists($trackPath)) {
                        $disk->delete($trackPath);
                    }
                }

                DB::transaction(function () use ($asset): void {
                    $asset->assetTracks()->withTrashed()->forceDelete();
                    $asset->forceDelete();
                }, 3);

                $purgedCount++;
            }
        });

        if ($dryRun) {
            $this->info("[Dry run] Found {$eligibleCount} archived unattached media asset(s) older than {$days} day(s).");
        } else {
            $this->info("Purged {$purgedCount} archived unattached media asset(s) older than {$days} day(s).");
        }

        return self::SUCCESS;
    }
}
