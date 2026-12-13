<?php

namespace App\Jobs;

use App\Models\MediaAsset;
use App\Models\MediaProcessingJob;
use App\Support\CpuCoreDetector;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

final class ProcessMediaTranscode implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;
    public int $timeout = 21600;
    public bool $failOnTimeout = true;

    /** @param array<string, mixed>|null $transcodeProfile */
    public function __construct(
        private readonly int $assetId,
        private readonly int $jobId,
        private readonly ?array $transcodeProfile = null,
    ) {
    }

    public function handle(): void
    {
        $claim = DB::transaction(function (): ?array {
            $job = MediaProcessingJob::query()->whereKey($this->jobId)->lockForUpdate()->first();
            $asset = MediaAsset::query()->whereKey($this->assetId)->lockForUpdate()->first();
            if (! $job || ! $asset || (int) $job->media_asset_id !== $asset->id || $asset->deleted_at !== null) {
                return null;
            }
            if (in_array($job->status, ['completed', 'failed', 'cancelled'], true)) {
                return null;
            }
            if ($job->status === 'processing' && $job->updated_at && $job->updated_at->gt(now()->subMinutes(15))) {
                return null;
            }
            if ($asset->processing_provider === 'bunny') {
                return null;
            }

            $token = Str::random(32);
            $job->forceFill([
                'status' => 'processing',
                'processing_token' => $token,
                'attempts' => (int) $job->attempts + 1,
                'worker_name' => gethostname() ?: 'laravel-queue',
                'stage' => 'claiming',
                'progress' => 1,
                'started_at' => now('UTC'),
                'completed_at' => null,
                'failure_code' => null,
                'failure_message' => null,
            ])->save();

            $preserveActive = $asset->status === 'ready' && filled($asset->rendition_path);
            if (! $preserveActive) {
                $asset->forceFill(['status' => 'processing', 'failure_code' => null])->save();
            }

            return ['token' => $token, 'preserve_active' => $preserveActive];
        }, 3);

        if ($claim === null) {
            return;
        }

        $temporaryDirectory = null;
        $renditionDisk = null;
        $renditionRelative = null;
        try {
            $asset = MediaAsset::query()->findOrFail($this->assetId);
            $job = MediaProcessingJob::query()->findOrFail($this->jobId);
            if ($asset->drm_required) {
                throw new MediaTranscodeFailure('drm_packager_unavailable', 'Commercial DRM packaging is not configured for the Laravel media queue.');
            }
            $diskName = (string) $asset->disk;
            if (! in_array($diskName, ['private', 's3', 'r2'], true)) {
                throw new MediaTranscodeFailure('unsupported_storage', 'The configured storage disk cannot hold private renditions.');
            }
            $disk = Storage::disk($diskName);
            $temporaryDirectory = storage_path('app/temp/media-transcode/'.Str::uuid());
            $source = $this->materialize($diskName, (string) $asset->source_path, $temporaryDirectory.'/source.'.($asset->extension ?: 'mp4'));
            $probe = $this->probe($source);
            $video = collect($probe['streams'] ?? [])->firstWhere('codec_type', 'video');
            if (! is_array($video) || (int) ($video['height'] ?? 0) < 1 || empty($probe['format']['duration'])) {
                throw new MediaTranscodeFailure('invalid_media_metadata', 'The source has no valid video stream or duration.');
            }

            $tracks = [];
            foreach ($asset->assetTracks()->whereIn('kind', ['audio', 'subtitle'])->orderBy('sort_order')->orderBy('id')->get() as $track) {
                $trackPath = $this->materialize((string) $track->disk, (string) $track->path, $temporaryDirectory.'/track-'.$track->id.'.'.pathinfo($track->path, PATHINFO_EXTENSION));
                $tracks[] = ['record' => $track, 'path' => $trackPath];
            }

            $renditionRelative = 'media/renditions/'.$asset->id.'/'.$job->id.'/'.$claim['token'];
            $renditionDisk = $disk;
            $outputDirectory = $temporaryDirectory.'/renditions';
            if (! is_dir($outputDirectory) && ! mkdir($outputDirectory, 0750, true) && ! is_dir($outputDirectory)) {
                throw new MediaTranscodeFailure('output_unavailable', 'Could not create a temporary rendition directory.');
            }

            $hlsKeyInfo = $this->prepareHlsKeyInfo($temporaryDirectory);
            $this->progress($claim['token'], 'probing_source', 5);
            $heights = $this->targetHeights((int) $video['height']);
            if ($heights === []) {
                throw new MediaTranscodeFailure('invalid_media_metadata', 'The source video is too small for the configured rendition profile.');
            }
            $this->packageHls($source, $outputDirectory, $probe, $tracks, $heights, $claim['token'], $hlsKeyInfo);
            $this->progress($claim['token'], 'packaging_dash', 65);
            $this->packageDash($source, $outputDirectory, $tracks, $claim['token']);
            $this->progress($claim['token'], 'generating_poster', 90);
            $this->runFfmpeg(['-ss', '2', '-i', $source, '-frames:v', '1', '-vf', 'scale=640:-2', $outputDirectory.'/poster.jpg'], $claim['token']);

            $this->progress($claim['token'], 'uploading_renditions', 95);
            $this->storeDirectory($disk, $outputDirectory, $renditionRelative, $claim['token']);
            $metadata = $probe + [
                'renditions' => array_map(static fn (int $height): array => ['height' => $height, 'path' => $height.'p.m3u8'], $heights),
                'packaged_at' => now('UTC')->toIso8601String(),
            ];

            $completed = DB::transaction(function () use ($claim, $renditionRelative, $metadata): bool {
                $job = MediaProcessingJob::query()->whereKey($this->jobId)->lockForUpdate()->first();
                $asset = MediaAsset::query()->whereKey($this->assetId)->lockForUpdate()->first();
                if (! $job || ! $asset || $job->status !== 'processing' || ! hash_equals((string) $job->processing_token, $claim['token'])) {
                    return false;
                }
                $asset->forceFill([
                    'status' => 'ready',
                    'metadata' => $metadata,
                    'rendition_path' => $renditionRelative,
                    'ready_at' => now('UTC'),
                    'failure_code' => null,
                    'quality_status' => 'awaiting_manual_review',
                ])->save();
                $job->forceFill([
                    'status' => 'completed',
                    'stage' => 'complete',
                    'progress' => 100,
                    'processing_token' => null,
                    'completed_at' => now('UTC'),
                    'failure_code' => null,
                    'failure_message' => null,
                ])->save();
                $this->audit('media.transcode.completed', 'success', ['status' => 'ready']);
                $this->operationalEvent('transcode_completed', 'info', "Completed transcode job {$this->jobId} for media asset {$this->assetId}");
                return true;
            }, 3);
            if (! $completed) {
                $renditionDisk->deleteDirectory($renditionRelative);
            }
        } catch (MediaTranscodeFailure $failure) {
            $this->markFailed($claim['token'], $claim['preserve_active'], $failure->failureCode, $failure->getMessage());
            if ($renditionDisk && $renditionRelative) $renditionDisk->deleteDirectory($renditionRelative);
        } catch (\Throwable $failure) {
            Log::error('Laravel media transcoding failed.', [
                'media_asset_id' => $this->assetId,
                'job_id' => $this->jobId,
                'exception' => $failure::class,
            ]);
            $this->markFailed($claim['token'], $claim['preserve_active'], 'transcode_failed', $failure->getMessage());
            if ($renditionDisk && $renditionRelative) $renditionDisk->deleteDirectory($renditionRelative);
        } finally {
            if (is_string($temporaryDirectory) && is_dir($temporaryDirectory)) {
                $this->removeDirectory($temporaryDirectory);
            }
        }
    }

    /** @return array<string, mixed> */
    private function probe(string $source): array
    {
        $process = new Process([
            config('media.ffprobe_binary', 'ffprobe'), '-v', 'error', '-show_entries',
            'format=duration,format_name:stream=index,codec_type,codec_name,width,height:stream_tags=language',
            '-of', 'json', $source,
        ]);
        $process->setTimeout(120);
        $process->run();
        if (! $process->isSuccessful()) {
            throw new MediaTranscodeFailure('probe_failed', 'ffprobe could not read the uploaded media.');
        }
        $data = json_decode($process->getOutput(), true);
        if (! is_array($data)) {
            throw new MediaTranscodeFailure('invalid_media_metadata', 'ffprobe returned invalid metadata.');
        }

        return $data;
    }

    /** @param list<array{record: \App\Models\MediaAssetTrack, path: string}> $tracks */
    private function packageHls(string $source, string $output, array $probe, array $tracks, array $heights, string $token, ?string $keyInfo): void
    {
        $audio = [];
        foreach ($probe['streams'] ?? [] as $stream) {
            if (($stream['codec_type'] ?? null) === 'audio') {
                $index = (int) ($stream['index'] ?? 0);
                $name = 'audio-source-'.$index;
                $this->packageAudio($source, "0:{$index}", $output, $name, $token, $keyInfo);
                $audio[] = ['name' => $name, 'language' => $stream['tags']['language'] ?? 'und', 'label' => $stream['tags']['language'] ?? 'Audio', 'default' => count($audio) === 0];
            }
        }
        $subtitles = [];
        foreach ($tracks as $item) {
            $track = $item['record'];
            $name = 'track-'.$track->id;
            if ($track->kind === 'audio') {
                $this->packageAudio($item['path'], '0:a:0', $output, $name, $token, $keyInfo);
                $audio[] = ['name' => $name, 'language' => $track->language ?: 'und', 'label' => $track->display_name ?: $track->language, 'default' => (bool) $track->is_default];
            } elseif ($track->kind === 'subtitle') {
                $this->runFfmpeg(['-i', $item['path'], '-map', '0:s:0', '-c:s', 'webvtt', '-f', 'hls', '-hls_time', '6', '-hls_playlist_type', 'vod', '-hls_segment_filename', $output.'/'.$name.'_%05d.vtt', $output.'/'.$name.'.m3u8'], $token);
                $subtitles[] = ['name' => $name, 'language' => $track->language ?: 'und', 'label' => $track->display_name ?: $track->language, 'forced' => (bool) $track->is_forced];
            }
        }

        $master = ['#EXTM3U', '#EXT-X-VERSION:3'];
        $defaultAudio = collect($audio)->firstWhere('default', true)['name'] ?? ($audio[0]['name'] ?? null);
        foreach ($audio as $item) {
            $master[] = sprintf('#EXT-X-MEDIA:TYPE=AUDIO,GROUP-ID="audios",NAME="%s",LANGUAGE="%s",DEFAULT=%s,AUTOSELECT=YES,URI="%s.m3u8"', $this->hlsAttribute($item['label']), $this->hlsAttribute($item['language']), $item['name'] === $defaultAudio ? 'YES' : 'NO', $item['name']);
        }
        foreach ($subtitles as $item) {
            $master[] = sprintf('#EXT-X-MEDIA:TYPE=SUBTITLES,GROUP-ID="subs",NAME="%s",LANGUAGE="%s",DEFAULT=NO,AUTOSELECT=YES,FORCED=%s,URI="%s.m3u8"', $this->hlsAttribute($item['label']), $this->hlsAttribute($item['language']), $item['forced'] ? 'YES' : 'NO', $item['name']);
        }
        foreach ($heights as $height) {
            $name = $height.'p';
            $bitrate = (int) (config('media.transcode_bitrates')[$height] ?? max(400, $height * 4));
            $this->runFfmpeg([
                '-i', $source,
                '-map', '0:v:0', '-an', '-vf', "scale=-2:{$height}:force_original_aspect_ratio=decrease",
                '-c:v', 'libx264', '-preset', config('media.h264_preset', 'veryfast'), '-threads', (string) CpuCoreDetector::ffmpegThreads(),
                '-pix_fmt', 'yuv420p', '-b:v', "{$bitrate}k", '-f', 'hls', '-hls_time', '6', '-hls_playlist_type', 'vod',
                ...($keyInfo ? ['-hls_key_info_file', $keyInfo] : []),
                '-hls_segment_filename', $output.'/'.$name.'_%05d.ts', $output.'/'.$name.'.m3u8',
            ], $token);
            $stream = collect($probe['streams'] ?? [])->firstWhere('codec_type', 'video');
            $sourceWidth = max(2, (int) ($stream['width'] ?? 16));
            $sourceHeight = max(1, (int) ($stream['height'] ?? 9));
            $width = max(2, (int) floor(($height * $sourceWidth / $sourceHeight) / 2) * 2);
            $attributes = 'BANDWIDTH='.($bitrate * 1000).",RESOLUTION={$width}x{$height}";
            if ($audio !== []) $attributes .= ',AUDIO="audios"';
            if ($subtitles !== []) $attributes .= ',SUBTITLES="subs"';
            $master[] = '#EXT-X-STREAM-INF:'.$attributes;
            $master[] = $name.'.m3u8';
        }
        file_put_contents($output.'/master.m3u8', implode("\n", $master)."\n");
    }

    private function packageAudio(string $source, string $map, string $output, string $name, string $token, ?string $keyInfo): void
    {
        $this->runFfmpeg(['-i', $source, '-map', $map, '-vn', '-c:a', 'aac', '-b:a', '128k', '-f', 'hls', '-hls_time', '6', '-hls_playlist_type', 'vod', ...($keyInfo ? ['-hls_key_info_file', $keyInfo] : []), '-hls_segment_filename', $output.'/'.$name.'_%05d.ts', $output.'/'.$name.'.m3u8'], $token);
    }

    private function prepareHlsKeyInfo(string $temporaryDirectory): ?string
    {
        $keyHex = trim((string) config('media.hls_encryption_key_hex', ''));
        $keyUrl = trim((string) config('media.hls_encryption_key_url', ''));
        if ($keyHex === '' && $keyUrl === '') return null;
        if (! preg_match('/^[a-fA-F0-9]{32}$/', $keyHex) || $keyUrl === '' || str_contains($keyUrl, "\n") || str_contains($keyUrl, "\r")) {
            throw new MediaTranscodeFailure('hls_key_invalid', 'HLS encryption requires a 16-byte hex key and a valid key URL.');
        }

        $keyPath = $temporaryDirectory.'/hls.key';
        $keyInfoPath = $temporaryDirectory.'/hls-keyinfo';
        if (file_put_contents($keyPath, hex2bin($keyHex), LOCK_EX) === false || file_put_contents($keyInfoPath, $keyUrl."\n".$keyPath."\n", LOCK_EX) === false) {
            throw new MediaTranscodeFailure('hls_key_invalid', 'HLS encryption key material could not be staged securely.');
        }
        chmod($keyPath, 0600);
        chmod($keyInfoPath, 0600);

        return $keyInfoPath;
    }

    /** @param list<array{record: \App\Models\MediaAssetTrack, path: string}> $tracks */
    private function packageDash(string $source, string $output, array $tracks, string $token): void
    {
        $args = ['-i', $source];
        $audioIndex = 0;
        foreach ($tracks as $item) {
            if ($item['record']->kind !== 'audio') continue;
            $args = [...$args, '-i', $item['path']];
            $audioIndex++;
        }
        $args = [...$args, '-map', '0:v:0', '-map', '0:a?', '-c:v', 'libx264', '-preset', config('media.h264_preset', 'veryfast'), '-threads', (string) CpuCoreDetector::ffmpegThreads(), '-pix_fmt', 'yuv420p', '-c:a', 'aac'];
        for ($index = 1; $index <= $audioIndex; $index++) $args = [...$args, '-map', "{$index}:a:0"];
        $args = [...$args, '-f', 'dash', '-seg_duration', '6', $output.'/manifest.mpd'];
        $this->runFfmpeg($args, $token);
    }

    /** @param list<string> $arguments */
    private function runFfmpeg(array $arguments, string $token): void
    {
        $process = new Process([config('media.ffmpeg_binary', 'ffmpeg'), '-hide_banner', '-loglevel', 'error', '-nostdin', '-y', '-progress', 'pipe:1', '-nostats', ...$arguments]);
        $process->setTimeout($this->timeout);
        $lastHeartbeat = 0;
        $leaseLost = false;
        $process->run(function (string $type, string $buffer) use ($token, &$lastHeartbeat, &$process, &$leaseLost): void {
            if ($type === Process::ERR && trim($buffer) !== '') {
                Log::debug('FFmpeg diagnostic output.', ['output' => trim($buffer)]);
            }
            if (microtime(true) - $lastHeartbeat >= 5) {
                if (! $this->heartbeat($token)) {
                    $leaseLost = true;
                    $process->stop(0);
                    return;
                }
                $lastHeartbeat = microtime(true);
            }
        });
        if ($leaseLost) {
            throw new MediaTranscodeFailure('processing_cancelled', 'The media processing lease was cancelled.');
        }
        if (! $process->isSuccessful()) {
            throw new MediaTranscodeFailure('ffmpeg_failed', 'FFmpeg could not package the uploaded media.');
        }
    }

    private function materialize(string $diskName, string $relativePath, string $destination): string
    {
        if ($relativePath === '' || str_starts_with($relativePath, '/') || str_contains($relativePath, "\0") || in_array('..', explode('/', str_replace('\\', '/', $relativePath)), true)) {
            throw new MediaTranscodeFailure('invalid_source_path', 'A media source path is invalid.');
        }
        $disk = Storage::disk($diskName);
        if ($diskName === 'private' && method_exists($disk, 'path')) {
            $fullPath = $disk->path($relativePath);
            if (! is_file($fullPath) || ! is_readable($fullPath)) {
                throw new MediaTranscodeFailure('source_unavailable', 'A media source file is unavailable.');
            }

            return $fullPath;
        }
        if (! is_dir(dirname($destination)) && ! mkdir(dirname($destination), 0750, true) && ! is_dir(dirname($destination))) {
            throw new MediaTranscodeFailure('source_unavailable', 'Could not create a temporary media directory.');
        }
        $stream = $disk->readStream($relativePath);
        if (! is_resource($stream)) {
            throw new MediaTranscodeFailure('source_unavailable', 'A media source file is unavailable in object storage.');
        }
        $target = fopen($destination, 'wb');
        if (! is_resource($target)) {
            fclose($stream);
            throw new MediaTranscodeFailure('source_unavailable', 'Could not stage the media source for processing.');
        }
        stream_copy_to_stream($stream, $target);
        fclose($stream);
        fclose($target);

        return $destination;
    }

    /** @param list<int> $heights */
    private function targetHeights(int $sourceHeight): array
    {
        $configured = $this->transcodeProfile['heights'] ?? config('media.transcode_heights', [360, 720, 1080]);
        if (is_string($configured)) $configured = json_decode($configured, true);
        if (! is_array($configured)) $configured = [360, 720, 1080];
        $heights = array_values(array_unique(array_filter(array_map('intval', $configured), static fn (int $height): bool => $height > 0 && $height <= $sourceHeight)));

        return $heights !== [] ? $heights : [$sourceHeight - ($sourceHeight % 2)];
    }

    private function storeDirectory(\Illuminate\Contracts\Filesystem\Filesystem $disk, string $source, string $prefix, string $token): void
    {
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($source, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if (! $file->isFile()) continue;
            $relative = ltrim(substr($file->getPathname(), strlen($source)), DIRECTORY_SEPARATOR);
            $stream = fopen($file->getPathname(), 'rb');
            if (! is_resource($stream)) throw new MediaTranscodeFailure('upload_failed', 'Could not read a generated rendition.');
            $stored = $disk->writeStream($prefix.'/'.str_replace(DIRECTORY_SEPARATOR, '/', $relative), $stream);
            fclose($stream);
            if (! $stored) throw new MediaTranscodeFailure('upload_failed', 'Could not save generated renditions.');
            if (! $this->heartbeat($token)) throw new MediaTranscodeFailure('processing_cancelled', 'The media processing lease was cancelled.');
        }
    }

    private function progress(string $token, string $stage, int $percent): void
    {
        $query = MediaProcessingJob::query()->whereKey($this->jobId)->where('status', 'processing')->where('processing_token', $token);
        $updated = $query->update([
            'stage' => $stage, 'progress' => $percent, 'updated_at' => now('UTC'),
        ]);
        if ($updated !== 1 && ! MediaProcessingJob::query()->whereKey($this->jobId)->where('status', 'processing')->where('processing_token', $token)->exists()) {
            throw new MediaTranscodeFailure('processing_cancelled', 'The media processing lease was cancelled.');
        }
    }

    private function heartbeat(string $token): bool
    {
        $updated = MediaProcessingJob::query()->whereKey($this->jobId)->where('status', 'processing')->where('processing_token', $token)->update(['updated_at' => now('UTC')]);

        return $updated === 1 || MediaProcessingJob::query()->whereKey($this->jobId)->where('status', 'processing')->where('processing_token', $token)->exists();
    }

    private function markFailed(string $token, bool $preserveActive, string $code, string $message): void
    {
        DB::transaction(function () use ($token, $preserveActive, $code, $message): void {
            $job = MediaProcessingJob::query()->whereKey($this->jobId)->where('status', 'processing')->where('processing_token', $token)->lockForUpdate()->first();
            if (! $job) return;
            $job->forceFill([
                'status' => 'failed', 'processing_token' => null, 'failure_code' => $code,
                'failure_message' => $this->publicFailureMessage($code), 'completed_at' => now('UTC'),
            ])->save();
            if (! $preserveActive) {
                MediaAsset::query()->whereKey($this->assetId)->whereNull('deleted_at')->update(['status' => 'failed', 'failure_code' => $code, 'updated_at' => now('UTC')]);
            }
            $this->audit('media.transcode.failed', 'failure', ['failure_code' => $code]);
            $this->operationalEvent('transcode_failed', 'error', "Media transcode job {$this->jobId} failed: {$code}");
            Log::error('Laravel media transcoding failed.', ['media_asset_id' => $this->assetId, 'job_id' => $this->jobId, 'failure_code' => $code, 'detail' => $message]);
        }, 3);
    }

    private function audit(string $action, string $outcome, array $values): void
    {
        if (! Schema::hasTable('admin_audit_logs')) return;
        DB::table('admin_audit_logs')->insert([
            'actor_id' => null, 'action' => $action, 'resource_type' => MediaAsset::class,
            'resource_id' => (string) $this->assetId, 'request_id' => 'laravel-job-'.$this->jobId,
            'after_values' => json_encode($values, JSON_THROW_ON_ERROR), 'outcome' => $outcome, 'created_at' => now('UTC'),
        ]);
    }

    private function operationalEvent(string $code, string $severity, string $summary): void
    {
        if (! Schema::hasTable('operations_events')) return;
        DB::table('operations_events')->insert([
            'event_code' => $code, 'service' => 'laravel-media-queue', 'severity' => $severity,
            'summary' => $summary, 'window_started_at' => now('UTC'), 'occurrence_count' => 1, 'created_at' => now('UTC'),
        ]);
    }

    private function publicFailureMessage(string $code): string
    {
        return match ($code) {
            'unsupported_storage' => 'The configured storage provider is not supported by the Laravel media queue.',
            'source_unavailable' => 'The private source file is unavailable.',
            'probe_failed' => 'Media metadata could not be read.',
            'invalid_media_metadata' => 'The source does not contain valid playable streams.',
            'hls_key_invalid' => 'HLS encryption configuration is invalid.',
            'hls_packaging_failed' => 'HLS renditions could not be generated.',
            'dash_packaging_failed' => 'DASH renditions could not be generated.',
            'poster_generation_failed' => 'The video poster could not be generated.',
            'drm_packager_unavailable' => 'Commercial DRM packaging is unavailable or misconfigured.',
            'upload_failed' => 'Generated renditions could not be stored.',
            default => 'Media processing failed. Check the failure code and retry after correcting the source or configuration.',
        };
    }

    private function hlsAttribute(string $value): string
    {
        return str_replace(["\r", "\n", '"'], [' ', ' ', "'"], $value);
    }

    private function removeDirectory(string $path): void
    {
        foreach (new \FilesystemIterator($path) as $item) {
            if ($item->isDir() && ! $item->isLink()) $this->removeDirectory($item->getPathname());
            else @unlink($item->getPathname());
        }
        @rmdir($path);
    }
}

final class MediaTranscodeFailure extends \RuntimeException
{
    public function __construct(public readonly string $failureCode, string $message)
    {
        parent::__construct($message);
    }
}
