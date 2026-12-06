<?php

namespace App\Services\Media;

use App\Models\MediaAsset;
use App\Models\MediaAssetTrack;
use App\Models\MediaUploadSession;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

class OrphanMediaService
{
    /** @return array<string, mixed> */
    public function scan(): array
    {
        $disk = Storage::disk('private');

        $referencedRenditions = [];
        $referencedOriginals = [];
        $referencedAssetIds = [];

        if (Schema::hasTable('media_assets')) {
            MediaAsset::withTrashed()
                ->select(['id', 'source_path', 'rendition_path'])
                ->chunkById(500, function ($assets) use (&$referencedRenditions, &$referencedOriginals, &$referencedAssetIds): void {
                    foreach ($assets as $asset) {
                        $referencedAssetIds[(string) $asset->id] = true;

                        $rendition = $asset->getRawOriginal('rendition_path');
                        if (is_string($rendition) && $rendition !== '') {
                            $dir = $this->topLevelSubdir(trim($rendition, '/'), 'media/renditions');
                            if ($dir !== null) {
                                $referencedRenditions[$dir] = true;
                            }
                        }

                        $source = $asset->getRawOriginal('source_path');
                        if (is_string($source) && $source !== '') {
                            $dir = $this->topLevelSubdir(trim($source, '/'), 'media/originals');
                            if ($dir !== null) {
                                $referencedOriginals[$dir] = true;
                            }
                        }
                    }
                });
        }

        $referencedTrackDirs = [];
        if (Schema::hasTable('media_asset_tracks')) {
            MediaAssetTrack::withTrashed()
                ->select(['id', 'media_asset_id', 'path'])
                ->chunkById(500, function ($tracks) use (&$referencedTrackDirs): void {
                    foreach ($tracks as $track) {
                        if ($track->media_asset_id) {
                            $referencedTrackDirs['media/tracks/'.$track->media_asset_id] = true;
                        }
                        $path = $track->getRawOriginal('path');
                        if (is_string($path) && $path !== '') {
                            $dir = $this->topLevelSubdir(trim($path, '/'), 'media/tracks');
                            if ($dir !== null) {
                                $referencedTrackDirs[$dir] = true;
                            }
                        }
                    }
                });
        }

        $orphanRenditions = $this->scanOrphanDirs($disk, 'media/renditions', $referencedRenditions);
        $orphanOriginals = $this->scanOrphanDirs($disk, 'media/originals', $referencedOriginals);
        $orphanTracks = $this->scanOrphanDirs($disk, 'media/tracks', array_merge(
            $referencedTrackDirs,
            collect(array_keys($referencedAssetIds))->mapWithKeys(fn (string $id): array => ['media/tracks/'.$id => true])->all(),
        ));

        $staleSessions = [];
        if (Schema::hasTable('media_upload_sessions')) {
            MediaUploadSession::query()
                ->where(function ($query): void {
                    $query->whereIn('status', ['expired', 'cancelled'])
                        ->orWhere(function ($expired): void {
                            $expired->whereIn('status', ['uploading', 'assembling'])
                                ->where('expires_at', '<', now('UTC'));
                        });
                })
                ->select(['id', 'status', 'expires_at'])
                ->chunkById(200, function ($rows) use ($disk, &$staleSessions): void {
                    foreach ($rows as $row) {
                        $uploadDir = "media/uploads/{$row->id}";
                        $bytes = $disk->directoryExists($uploadDir) ? $this->directoryBytes($disk, $uploadDir) : 0;
                        $staleSessions[] = [
                            'id' => $row->id,
                            'status' => $row->status,
                            'path' => $uploadDir,
                            'bytes' => $bytes,
                        ];
                    }
                }, 'id');
        }

        $totalBytes = array_sum(array_column($orphanRenditions, 'bytes'))
            + array_sum(array_column($orphanOriginals, 'bytes'))
            + array_sum(array_column($orphanTracks, 'bytes'))
            + array_sum(array_column($staleSessions, 'bytes'));

        return [
            'renditions' => $orphanRenditions,
            'originals' => $orphanOriginals,
            'tracks' => $orphanTracks,
            'stale_upload_sessions' => $staleSessions,
            'counts' => [
                'renditions' => count($orphanRenditions),
                'originals' => count($orphanOriginals),
                'tracks' => count($orphanTracks),
                'stale_upload_sessions' => count($staleSessions),
            ],
            'total_orphan_bytes' => $totalBytes,
        ];
    }

    /** @return array<string, mixed> */
    public function clean(bool $dryRun = false): array
    {
        $scan = $this->scan();
        if ($dryRun) {
            return [
                ...$scan,
                'dry_run' => true,
                'deleted' => [
                    'renditions' => 0,
                    'originals' => 0,
                    'tracks' => 0,
                    'stale_upload_sessions' => 0,
                    'bytes_freed' => 0,
                ],
            ];
        }

        $disk = Storage::disk('private');
        $deletedCounts = [
            'renditions' => 0,
            'originals' => 0,
            'tracks' => 0,
            'stale_upload_sessions' => 0,
            'bytes_freed' => 0,
        ];

        foreach (['renditions', 'originals', 'tracks'] as $bucket) {
            foreach ($scan[$bucket] as $entry) {
                $dir = $entry['path'];
                if ($disk->directoryExists($dir) && $disk->deleteDirectory($dir) && ! $disk->directoryExists($dir)) {
                    $deletedCounts[$bucket]++;
                    $deletedCounts['bytes_freed'] += (int) $entry['bytes'];
                }
            }
        }

        if ($scan['stale_upload_sessions'] !== [] && Schema::hasTable('media_upload_sessions')) {
            $sessionIds = [];
            foreach ($scan['stale_upload_sessions'] as $session) {
                $uploadDir = $session['path'];
                if ($disk->directoryExists($uploadDir)) {
                    if ($disk->deleteDirectory($uploadDir) && ! $disk->directoryExists($uploadDir)) {
                        $deletedCounts['bytes_freed'] += (int) $session['bytes'];
                    } else {
                        continue;
                    }
                }
                $sessionIds[] = $session['id'];
            }

            if ($sessionIds !== []) {
                foreach (array_chunk($sessionIds, 200) as $chunk) {
                    $deletedCounts['stale_upload_sessions'] += MediaUploadSession::query()->whereIn('id', $chunk)->delete();
                }
            }
        }

        return [
            ...$scan,
            'dry_run' => false,
            'deleted' => $deletedCounts,
        ];
    }

    private function topLevelSubdir(string $path, string $prefix): ?string
    {
        if (! str_starts_with($path, $prefix.'/')) {
            return null;
        }
        $rest = substr($path, strlen($prefix) + 1);
        $segment = explode('/', $rest)[0] ?? '';

        return $segment !== '' ? $prefix.'/'.$segment : null;
    }

    /**
     * @param  array<string, bool>  $referenced
     * @return array<int, array{path: string, bytes: int}>
     */
    private function scanOrphanDirs($disk, string $root, array $referenced): array
    {
        if (! $disk->directoryExists($root)) {
            return [];
        }

        $orphans = [];
        foreach ($disk->directories($root) as $dir) {
            $normalized = trim($dir, '/');
            if (! isset($referenced[$normalized])) {
                $orphans[] = [
                    'path' => $normalized,
                    'bytes' => $this->directoryBytes($disk, $normalized),
                ];
            }
        }

        return $orphans;
    }

    private function directoryBytes($disk, string $dir): int
    {
        $bytes = 0;
        foreach ($disk->allFiles($dir) as $file) {
            $bytes += (int) $disk->size($file);
        }

        return $bytes;
    }
}
