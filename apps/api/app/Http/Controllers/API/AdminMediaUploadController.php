<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\AdminAuditLog;
use App\Models\MediaAsset;
use App\Models\MediaAssetTrack;
use App\Models\MediaProcessingJob;
use App\Models\MediaUploadSession;
use App\Models\MediaUploadBatchItem;
use App\Services\Media\AdminMediaSupport;
use App\Services\Media\MediaUploadBatchService;
use App\Services\EventPublisher;
use App\Services\Upload\FileUploadValidationService;
use App\Services\Media\MediaReadinessService;
use App\Services\Media\BunnyStreamProvider;
use App\Services\Media\BunnyMediaSynchronizationService;
use App\Services\Media\MediaProviderManager;
use App\Services\Media\OrphanMediaService;
use App\Support\Rbac\AdminAuditLogger;
use App\Support\Rbac\ExplicitPermission;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Entertainment\Models\Entertainment;
use Modules\Episode\Models\Episode;
use Modules\Video\Models\Video;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class AdminMediaUploadController extends Controller
{
    private const MAX_SIZE = 10 * 1024 * 1024 * 1024;
    private const CHUNK_SIZE = 8 * 1024 * 1024;

    public function __construct(
        private readonly AdminMediaSupport $support,
    ) {}

    public function beginUpload(Request $request, FileUploadValidationService $uploads): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'media.upload'), 403);
        $data = $request->validate([
            'file_name' => ['required', 'string', 'max:255'],
            'size_bytes' => ['required', 'integer', 'min:1', 'max:'.self::MAX_SIZE],
            'sha256' => ['sometimes', 'nullable', 'regex:/^[a-fA-F0-9]{64}$/'],
            'session_id' => ['sometimes', 'uuid'],
            'replaces_asset_id' => ['sometimes', 'integer', 'min:1'],
            'category' => ['sometimes', 'string', 'in:movie,episode,trailer,teaser,standalone_video,promotional_video,video'],
            'display_name' => ['sometimes', 'string', 'max:255'],
            'batch_item_id' => ['sometimes', 'uuid'],
        ]);
        $replacesAssetId = isset($data['replaces_asset_id']) ? (int) $data['replaces_asset_id'] : null;
        $previous = null;
        if ($replacesAssetId !== null) {
            abort_unless(ExplicitPermission::allows($request->user(), 'media.update'), 403);
            $previous = MediaAsset::query()->findOrFail($replacesAssetId);
            abort_unless(in_array($previous->status, ['ready', 'failed'], true), 409, 'Only idle media assets can be replaced.');
        }
        $name = basename(str_replace('\\', '/', trim($data['file_name'])));
        abort_if($name !== $data['file_name'] || $uploads->hasDangerousExtension($name), 422, 'Invalid media filename.');
        $profile = config('upload_profiles.profiles.video');
        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        abort_unless(in_array($extension, $profile['extensions'] ?? [], true), 422, 'Unsupported video extension.');
        abort_if((int) $data['size_bytes'] > ((int) $profile['max_kb'] * 1024), 422, 'Media file exceeds the configured upload limit.');
        $category = $data['category'] ?? $previous?->category ?? 'video';
        $displayName = trim($data['display_name'] ?? pathinfo($name, PATHINFO_FILENAME));
        abort_if($displayName === '', 422, 'Enter a display name for the media asset.');
        $batchService = app(MediaUploadBatchService::class);
        if (! empty($data['batch_item_id'])) {
            $batchService->assertItemMatches($data['batch_item_id'], (int) $request->user()->id, $name, (int) $data['size_bytes'], $category, $displayName, $replacesAssetId);
            if (empty($data['session_id'])) {
                $boundSession = MediaUploadBatchItem::query()->whereKey($data['batch_item_id'])
                    ->where('user_id', $request->user()->id)->value('upload_session_id');
                if ($boundSession) $data['session_id'] = $boundSession;
            }
        }

        $selectedProvider = app(MediaProviderManager::class)->defaultKey();
        if (! empty($data['session_id'])) {
            $selectedProvider = MediaUploadSession::query()->whereKey($data['session_id'])
                ->where('user_id', $request->user()->id)->value('provider') ?: 'local';
            abort_unless(in_array($selectedProvider, ['local', 'bunny'], true), 409, 'The upload session provider is not supported.');
        }
        abort_unless(in_array($selectedProvider, ['local', 'bunny'], true), 503, 'The configured media provider is not supported.');
        if ($selectedProvider === 'bunny') {
            $response = $this->beginBunnyUpload($request, $name, (int) $data['size_bytes'], $category, $displayName, $replacesAssetId, $data['session_id'] ?? null, app(BunnyStreamProvider::class));
            if (! empty($data['batch_item_id']) && isset($response->getData(true)['data']['id'])) {
                $batchService->bindSession($data['batch_item_id'], (int) $request->user()->id, $response->getData(true)['data']['id']);
            }
            return $response;
        }

        $chunkCount = (int) ceil($data['size_bytes'] / self::CHUNK_SIZE);
        abort_if($chunkCount > 2048, 422, 'Media file has too many upload parts.');
        if (!empty($data['session_id'])) {
            $session = MediaUploadSession::query()->whereKey($data['session_id'])
                ->where('user_id', $request->user()->id)->firstOrFail();
            abort_unless($session->status === 'uploading' && !$session->expires_at->isPast()
                && $session->original_name === $name && (int) $session->total_size === (int) $data['size_bytes']
                && $session->replaces_asset_id === $replacesAssetId && $session->category === $category
                && $session->display_name === $displayName, 409, 'Upload session cannot be resumed for this file.');
            if (! empty($data['batch_item_id'])) $batchService->bindSession($data['batch_item_id'], (int) $request->user()->id, $session->id);
            return response()->json(['data' => $this->support->uploadPayload($session)], 200);
        }
        $session = DB::transaction(function () use ($request, $name, $data, $replacesAssetId, $chunkCount, $category, $displayName): MediaUploadSession {
            if ($replacesAssetId !== null) {
                $previous = MediaAsset::query()->whereKey($replacesAssetId)->lockForUpdate()->firstOrFail();
                abort_unless(in_array($previous->status, ['ready', 'failed'], true), 409, 'Only idle media assets can be replaced.');
                abort_if(MediaAsset::withTrashed()->where('replaces_asset_id', $replacesAssetId)->exists(), 409, 'Start a replacement from the latest source version to keep the version history linear.');
                $activeReplacement = MediaUploadSession::query()->where('replaces_asset_id', $replacesAssetId)
                    ->whereIn('status', ['uploading', 'assembling'])->where('expires_at', '>', now())->exists();
                abort_if($activeReplacement, 409, 'A replacement upload is already active for this asset.');
            }
            return MediaUploadSession::query()->create([
                'id' => (string) Str::uuid(), 'user_id' => $request->user()->id,
                'original_name' => $name, 'display_name' => $displayName, 'category' => $category,
                'total_size' => $data['size_bytes'], 'chunk_size' => self::CHUNK_SIZE, 'chunk_count' => $chunkCount,
                'expected_sha256' => isset($data['sha256']) ? strtolower($data['sha256']) : null,
                'replaces_asset_id' => $replacesAssetId, 'expires_at' => now()->addHours(24),
            ]);
        });
        if (! empty($data['batch_item_id'])) $batchService->bindSession($data['batch_item_id'], (int) $request->user()->id, $session->id);
        return response()->json(['data' => $this->support->uploadPayload($session)], 201);
    }

    public function uploadChunk(Request $request, string $sessionId, int $index): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'media.upload'), 403);
        $session = $this->ownedActiveSession($request, $sessionId);
        abort_if($index < 0 || $index >= $session->chunk_count, 422, 'Chunk index is out of range.');
        $request->validate(['chunk' => ['required', 'file', 'max:8192'], 'chunk_sha256' => ['sometimes', 'regex:/^[a-fA-F0-9]{64}$/']]);
        /** @var UploadedFile $chunk */
        $chunk = $request->file('chunk');
        $expectedBytes = $index === $session->chunk_count - 1
            ? $session->total_size - ($index * $session->chunk_size)
            : $session->chunk_size;
        abort_unless($chunk->getSize() === $expectedBytes, 422, 'Chunk size does not match the upload session.');

        $chunkHash = hash_file('sha256', $chunk->getRealPath());
        abort_unless(is_string($chunkHash), 500, 'Unable to verify uploaded chunk.');
        if ($request->filled('chunk_sha256')) {
            abort_unless(hash_equals(strtolower($request->string('chunk_sha256')->toString()), $chunkHash), 422, 'Chunk checksum verification failed.');
        }
        $created = DB::transaction(function () use ($request, $sessionId, $index, $chunk, $chunkHash): bool {
            $locked = MediaUploadSession::query()->whereKey($sessionId)->where('user_id', $request->user()->id)
                ->where('status', 'uploading')->where('expires_at', '>', now())->lockForUpdate()->firstOrFail();
            abort_if($index >= $locked->chunk_count, 422, 'Chunk index is out of range.');
            $disk = Storage::disk('private');
            $path = "media/uploads/{$locked->id}/{$index}.part";
            if ($disk->exists($path)) {
                $existingHash = hash_file('sha256', $disk->path($path));
                abort_unless(is_string($existingHash) && hash_equals($existingHash, $chunkHash), 409, 'Chunk index already contains different data.');
                $created = false;
            } else {
                abort_unless($disk->putFileAs("media/uploads/{$locked->id}", $chunk, "{$index}.part"), 500, 'Unable to store uploaded chunk.');
                $created = true;
            }
            $checksums = $locked->chunk_checksums ?? [];
            $existingChecksum = $checksums[(string) $index] ?? null;
            abort_if($existingChecksum && ! hash_equals($existingChecksum, $chunkHash), 409, 'Upload session chunk identity changed.');
            $checksums[(string) $index] = $chunkHash;
            $locked->update(['chunk_checksums' => $checksums]);
            return $created;
        });
        return response()->json(['data' => ['index' => $index, 'sha256' => $chunkHash, 'received' => true]], $created ? 201 : 200);
    }

    public function cancelUpload(Request $request, string $session, AdminAuditLogger $audit): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'media.upload'), 403);
        $providerSession = MediaUploadSession::query()->whereKey($session)->where('user_id', $request->user()->id)->with('asset')->firstOrFail();
        if (in_array($providerSession->provider, ['s3', 'r2'], true)) {
            abort_unless(in_array($providerSession->status, ['uploading', 'completing', 'expired'], true), 409, 'Completed uploads cannot be cancelled.');
            if ($providerSession->asset && $providerSession->provider_video_id) {
                $s3Provider = app(\App\Services\Media\MediaProviderManager::class)->for($providerSession->provider);
                if ($s3Provider instanceof \App\Services\Media\S3MediaProvider) {
                    $s3Provider->abortMultipartUpload($providerSession->asset, (string) $providerSession->provider_video_id);
                }
            }
            DB::transaction(function () use ($request, $providerSession, $audit): void {
                $locked = MediaUploadSession::query()->whereKey($providerSession->id)->lockForUpdate()->firstOrFail();
                abort_unless((int) $locked->user_id === (int) $request->user()->id, 404);
                if ($locked->status !== 'cancelled') {
                    $locked->update(['status' => 'cancelled']);
                }
                if ($locked->asset) {
                    $locked->asset->forceFill(['upload_status' => 'cancelled', 'status' => 'failed', 'failure_code' => 'upload_cancelled'])->save();
                }
                $audit->record($request->user(), 'media.upload.cancelled', MediaUploadSession::class, $locked->id, ['provider' => $locked->provider], ['status' => 'cancelled']);
                app(MediaUploadBatchService::class)->markSession($locked->id, 'cancelled');
            });

            return response()->json(['data' => ['id' => $session, 'cancelled' => true]]);
        }
        if ($providerSession->provider === 'bunny') {
            abort_unless(in_array($providerSession->status, ['uploading', 'assembling', 'expired'], true), 409, 'Completed uploads cannot be cancelled.');
            abort_if($providerSession->asset && (($providerSession->asset->is_active_version && $providerSession->asset->status === 'ready') || $providerSession->asset->replacements()->exists() || $this->support->hasPublishedUsage($providerSession->asset)), 409, 'This Bunny video is retained by the media version lifecycle and cannot be deleted by cancelling the upload.');
            if ($providerSession->asset && ! $providerSession->asset->provider_deleted_at) {
                app(BunnyStreamProvider::class)->deleteVideo($providerSession->asset);
            }
            DB::transaction(function () use ($request, $providerSession, $audit): void {
                $locked = MediaUploadSession::query()->whereKey($providerSession->id)->lockForUpdate()->firstOrFail();
                abort_unless((int) $locked->user_id === (int) $request->user()->id, 404);
                if ($locked->status !== 'cancelled') $locked->update(['status' => 'cancelled']);
                if ($locked->asset) {
                    $locked->asset->forceFill(['upload_status' => 'cancelled', 'status' => 'failed', 'failure_code' => 'upload_cancelled', 'provider_deleted_at' => now()])->save();
                }
                $audit->record($request->user(), 'media.upload.cancelled', MediaUploadSession::class, $locked->id, ['provider' => 'bunny'], ['status' => 'cancelled']);
                app(MediaUploadBatchService::class)->markSession($locked->id, 'cancelled');
            });
            return response()->json(['data' => ['id' => $session, 'cancelled' => true]]);
        }
        $cancelled = DB::transaction(function () use ($request, $session, $audit): bool {
            $locked = MediaUploadSession::query()->whereKey($session)->lockForUpdate()->firstOrFail();
            abort_unless((int) $locked->user_id === (int) $request->user()->id, 404);
            if (in_array($locked->status, ['cancelled', 'expired'], true)) return false;
            abort_unless(in_array($locked->status, ['uploading', 'assembling'], true), 409, 'Completed uploads cannot be cancelled.');
            $before = ['status' => $locked->status];
            $locked->update(['status' => 'cancelled']);
            $audit->record($request->user(), 'media.upload.cancelled', MediaUploadSession::class, $locked->id, $before, ['status' => 'cancelled']);
            app(MediaUploadBatchService::class)->markSession($locked->id, 'cancelled');
            return true;
        });
        if ($cancelled) Storage::disk('private')->deleteDirectory("media/uploads/{$session}");
        return response()->json(['data' => ['id' => $session, 'cancelled' => true]]);
    }

    public function completeUpload(Request $request, string $sessionId, FileUploadValidationService $uploads, AdminAuditLogger $audit): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'media.upload'), 403);
        $priorityData = $request->validate(['priority' => ['sometimes', 'integer', 'min:1', 'max:255']]);
        $priority = (int) ($priorityData['priority'] ?? 100);
        $knownSession = MediaUploadSession::query()->whereKey($sessionId)->where('user_id', $request->user()->id)->firstOrFail();
        if ($knownSession->provider === 'bunny') {
            return $this->completeBunnyUpload($knownSession, $request, $audit, app(BunnyMediaSynchronizationService::class));
        }
        $disk = Storage::disk('private');
        $session = DB::transaction(function () use ($request, $sessionId): MediaUploadSession {
            $session = MediaUploadSession::query()->whereKey($sessionId)->lockForUpdate()->firstOrFail();
            abort_unless((int) $session->user_id === (int) $request->user()->id, 404);
            abort_if($session->status !== 'uploading' || $session->expires_at->isPast(), 409, 'Upload session is no longer active.');
            $session->update(['status' => 'assembling']);
            return $session;
        });

        $assembled = tmpfile();
        abort_if($assembled === false, 500, 'Unable to assemble media upload.');
        $hash = hash_init('sha256');
        $total = 0;
        try {
            for ($index = 0; $index < $session->chunk_count; $index++) {
                $chunkPath = "media/uploads/{$session->id}/{$index}.part";
                abort_unless($disk->exists($chunkPath), 409, "Upload is missing chunk {$index}.");
                $stream = $disk->readStream($chunkPath);
                abort_if($stream === false, 500, 'Unable to read uploaded media chunk.');
                while (!feof($stream)) {
                    $buffer = fread($stream, 1024 * 1024);
                    if ($buffer === false) {
                        fclose($stream);
                        abort(500, 'Unable to assemble uploaded media.');
                    }
                    if ($buffer !== '') {
                        $total += strlen($buffer);
                        hash_update($hash, $buffer);
                        fwrite($assembled, $buffer);
                    }
                }
                fclose($stream);
            }
            $sha = hash_final($hash);
            abort_unless($total === (int) $session->total_size, 422, 'Assembled size does not match the upload declaration.');
            abort_if($session->expected_sha256 && !hash_equals($session->expected_sha256, $sha), 422, 'Media checksum verification failed.');
            $duplicate = MediaAsset::query()->where('sha256', $sha)->first();
            if ($duplicate) {
                MediaUploadSession::query()->whereKey($session->id)->where('status', 'assembling')->update(['status' => 'duplicate']);
                app(MediaUploadBatchService::class)->markSession($session->id, 'duplicate', (int) $duplicate->id);
                $disk->deleteDirectory("media/uploads/{$session->id}");
                return response()->json(['data' => [
                    'upload_complete' => false, 'duplicate' => true,
                    'existing_asset_id' => $duplicate->id, 'message' => 'This exact source file is already in the media library.',
                ]], 409);
            }
            $tempMeta = stream_get_meta_data($assembled);
            $path = $tempMeta['uri'];
            $uploaded = new UploadedFile($path, $session->original_name, mime_content_type($path) ?: null, null, true);
            $uploads->validate($uploaded, 'video');
            $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($path) ?: 'application/octet-stream';
            $assetDirectory = (string) Str::uuid();
            $sourcePath = "media/originals/{$assetDirectory}/source.".strtolower(pathinfo($session->original_name, PATHINFO_EXTENSION));
            $read = fopen($path, 'rb');
            $stored = $disk->put($sourcePath, $read);
            fclose($read);
            abort_unless($stored, 500, 'Unable to store uploaded media.');

            [$asset, $job] = DB::transaction(function () use ($request, $session, $sourcePath, $mime, $total, $sha, $audit, $priority): array {
                $locked = MediaUploadSession::query()->whereKey($session->id)->lockForUpdate()->firstOrFail();
                abort_unless($locked->status === 'assembling', 409, 'Upload is no longer available for completion.');
                $previous = $locked->replaces_asset_id
                    ? MediaAsset::query()->whereKey($locked->replaces_asset_id)->lockForUpdate()->firstOrFail()
                    : null;
                if ($previous) {
                    abort_unless(in_array($previous->status, ['ready', 'failed'], true), 409, 'Media asset became busy while replacement was uploading.');
                }
                $asset = MediaAsset::query()->create([
                    'replaces_asset_id' => $previous?->id, 'version' => $previous ? $previous->version + 1 : 1,
                    'is_active_version' => $previous === null,
                    'category' => $session->category, 'display_name' => $session->display_name,
                    'quality_status' => 'pending_inspection',
                    'uploaded_by' => $request->user()->id, 'original_name' => $session->original_name,
                    'disk' => 'private', 'source_path' => $sourcePath, 'mime_type' => $mime,
                    'extension' => strtolower(pathinfo($session->original_name, PATHINFO_EXTENSION)),
                    'size_bytes' => $total, 'sha256' => $sha, 'status' => 'queued',
                ]);
                $job = MediaProcessingJob::query()->create([
                    'media_asset_id' => $asset->id, 'type' => 'transcode', 'status' => 'queued',
                    'priority' => $priority,
                    'idempotency_key' => hash('sha256', 'transcode:'.$asset->id.':v'.$asset->version),
                ]);
                $locked->update(['status' => 'completed']);
                app(MediaUploadBatchService::class)->markSession($locked->id, 'completed', (int) $asset->id);
                $audit->record($request->user(), 'media.upload.completed', MediaAsset::class, $asset->id, null, ['version' => 1, 'size_bytes' => $total]);
                return [$asset, $job];
            });
            $transcodeProfile = \Illuminate\Support\Facades\Schema::hasTable('media_transcode_profiles')
                ? DB::table('media_transcode_profiles')->where('is_active', true)->orderByDesc('is_default')->first()
                : null;
            $eventPayload = ['media_asset_id' => $asset->id, 'job_id' => $job->id, 'priority' => $priority];
            if ($transcodeProfile) {
                $eventPayload['transcode_profile'] = [
                    'name' => $transcodeProfile->name,
                    'heights' => json_decode((string) $transcodeProfile->heights, true),
                    'video_codec' => $transcodeProfile->video_codec,
                    'audio_bitrate_kbps' => (int) $transcodeProfile->audio_bitrate_kbps,
                ];
            }
            $published = EventPublisher::publish('media.transcode.requested', $eventPayload, 'media-job-'.$job->id, $priority);
            if (!$published) {
                $job->update(['status' => 'failed', 'failure_code' => 'queue_unavailable', 'failure_message' => 'The processing queue did not accept the job.', 'completed_at' => now()]);
                $asset->update(['status' => 'failed', 'failure_code' => 'queue_unavailable']);
                $audit->record($request->user(), 'media.transcode.enqueue_failed', MediaAsset::class, $asset->id, ['status' => 'queued'], ['status' => 'failed'], 'failure');
            }
            $disk->deleteDirectory("media/uploads/{$session->id}");
            return response()->json(['data' => [
                ...$this->support->assetPayload($asset->fresh()->load(['processingJobs', 'assetTracks'])),
                'upload_complete' => true, 'processing_queue' => $published ? 'queued' : 'unavailable',
            ]], $published ? 201 : 202);
        } catch (\Throwable $exception) {
            MediaUploadSession::query()->whereKey($session->id)->where('status', 'assembling')->update(['status' => 'uploading']);
            if (isset($sourcePath)) {
                $disk->delete($sourcePath);
            }
            throw $exception;
        } finally {
            fclose($assembled);
        }
    }

    private function beginBunnyUpload(Request $request, string $name, int $size, string $category, string $displayName, ?int $replacesAssetId, ?string $sessionId, BunnyStreamProvider $provider): JsonResponse
    {
        if ($sessionId) {
            $session = MediaUploadSession::query()->whereKey($sessionId)->where('user_id', $request->user()->id)->where('provider', 'bunny')->with('asset')->firstOrFail();
            abort_unless($session->status === 'uploading' && ! $session->expires_at->isPast() && $session->asset, 409, 'Bunny upload session cannot be resumed.');
            abort_unless($session->original_name === $name && (int) $session->total_size === $size
                && $session->display_name === $displayName && $session->category === $category
                && $session->replaces_asset_id === $replacesAssetId, 409, 'Upload session cannot be resumed for this file.');
            return response()->json(['data' => $this->bunnyUploadPayload($session, $provider)]);
        }

        $existing = MediaUploadSession::query()->where('user_id', $request->user()->id)->where('provider', 'bunny')
            ->where('original_name', $name)->where('total_size', $size)->where('display_name', $displayName)
            ->where('replaces_asset_id', $replacesAssetId)->where('status', 'uploading')->where('expires_at', '>', now())
            ->with('asset')->latest('created_at')->first();
        if ($existing?->asset) return response()->json(['data' => $this->bunnyUploadPayload($existing, $provider)]);

        $asset = MediaAsset::query()->create([
            'replaces_asset_id' => $replacesAssetId, 'version' => 1 + (int) ($replacesAssetId ? MediaAsset::query()->findOrFail($replacesAssetId)->version : 0),
            'is_active_version' => $replacesAssetId === null, 'category' => $category, 'display_name' => $displayName,
            'quality_status' => 'pending_inspection', 'uploaded_by' => $request->user()->id,
            'original_name' => $name, 'disk' => 'bunny-stream', 'source_path' => 'pending-provider-upload',
            'mime_type' => $this->videoMimeType($name), 'extension' => strtolower(pathinfo($name, PATHINFO_EXTENSION)),
            'size_bytes' => $size, 'sha256' => null, 'status' => 'uploaded', 'upload_status' => 'pending',
            'processing_provider' => 'bunny', 'delivery_provider' => 'bunny',
            'provider_library_id' => (string) config('media_providers.bunny.library_id'),
        ]);
        $remote = null;
        try {
            $remote = $provider->createVideo($asset);
            $asset->forceFill(['provider_video_id' => $remote['guid'], 'source_path' => 'bunny/'.$remote['guid'].'/original', 'upload_status' => 'uploading'])->save();
            $session = MediaUploadSession::query()->create([
                'id' => (string) Str::uuid(), 'user_id' => $request->user()->id, 'media_asset_id' => $asset->id,
                'provider' => 'bunny', 'provider_video_id' => $remote['guid'], 'original_name' => $name,
                'display_name' => $displayName, 'category' => $category, 'total_size' => $size,
                'chunk_size' => 0, 'chunk_count' => 1, 'replaces_asset_id' => $replacesAssetId,
                'status' => 'uploading', 'expires_at' => now()->addSeconds((int) config('media_providers.bunny.upload_expiry_seconds', 86400)),
            ]);
            $job = $asset->processingJobs()->create([
                'type' => 'transcode', 'status' => 'queued', 'idempotency_key' => hash('sha256', 'bunny-transcode:'.$asset->id.':v'.$asset->version),
            ]);
            return response()->json(['data' => $this->bunnyUploadPayload($session->load('asset'), $provider)], 201);
        } catch (\Throwable $exception) {
            $remoteDeleted = false;
            if (filled($remote['guid'] ?? null)) {
                try {
                    $provider->deleteVideoGuid((string) $remote['guid']);
                    $remoteDeleted = true;
                } catch (\Throwable $cleanupException) {
                    \Illuminate\Support\Facades\Log::warning('Bunny Stream initialization cleanup failed.', [
                        'media_asset_id' => $asset->id, 'exception' => $cleanupException::class,
                    ]);
                }
                MediaUploadSession::query()->where('provider', 'bunny')->where('provider_video_id', (string) $remote['guid'])
                    ->where('status', 'uploading')->update(['status' => 'cancelled', 'updated_at' => now()]);
            }
            $asset->forceFill([
                'status' => 'failed', 'upload_status' => 'failed',
                'failure_code' => 'provider_upload_initialization_failed',
                'provider_deleted_at' => $remoteDeleted ? now() : null,
            ])->save();
            \Illuminate\Support\Facades\Log::warning('Bunny Stream upload initialization failed.', [
                'media_asset_id' => $asset->id, 'exception' => $exception::class,
            ]);
            return response()->json(['message' => 'The Bunny Stream upload could not be initialized.'], 502);
        }
    }

    private function completeBunnyUpload(MediaUploadSession $session, Request $request, AdminAuditLogger $audit, BunnyMediaSynchronizationService $synchronizer): JsonResponse
    {
        $asset = $session->asset;
        abort_unless($asset && (int) $asset->uploaded_by === (int) $request->user()->id, 404);
        abort_unless($asset->processing_provider === 'bunny' && $asset->provider_video_id === $session->provider_video_id, 409, 'Upload provider identity mismatch.');
        abort_if($session->status === 'completed', 409, 'This Bunny upload was already completed.');
        abort_unless($session->status === 'uploading' && ! $session->expires_at->isPast(), 409, 'Upload session is no longer active.');
        try {
            $remote = app(BunnyStreamProvider::class)->getVideo($asset);
            abort_unless((string) ($remote['guid'] ?? '') === (string) $asset->provider_video_id, 409, 'Bunny has not confirmed the uploaded video.');
            $job = $asset->processingJobs()->where('type', 'transcode')->latest('id')->firstOrFail();
            DB::transaction(function () use ($session, $job, $audit, $request): void {
                $locked = MediaUploadSession::query()->whereKey($session->id)->lockForUpdate()->firstOrFail();
                abort_unless($locked->status === 'uploading', 409, 'Upload session changed before completion.');
                $locked->update(['status' => 'completed']);
                app(MediaUploadBatchService::class)->markSession($locked->id, 'completed', (int) $session->media_asset_id);
                $job->update(['status' => 'processing', 'started_at' => now(), 'stage' => 'provider_encoding']);
                $audit->record($request->user(), 'media.upload.completed', MediaAsset::class, $session->media_asset_id, ['provider' => 'bunny'], ['provider_video_id' => $session->provider_video_id]);
            });
            $asset = $synchronizer->synchronize($asset);
            return response()->json(['data' => [...$this->support->assetPayload($asset->load(['processingJobs', 'assetTracks'])), 'upload_complete' => true, 'processing_queue' => 'provider']]);
        } catch (\Throwable $exception) {
            \Illuminate\Support\Facades\Log::notice('Bunny upload completion is awaiting provider confirmation.', ['media_asset_id' => $asset->id, 'exception' => $exception::class]);
            return response()->json(['message' => 'Bunny has not confirmed this upload yet. Retry completion after the upload finishes.'], 409);
        }
    }

    private function bunnyUploadPayload(MediaUploadSession $session, BunnyStreamProvider $provider): array
    {
        abort_unless($session->asset && $session->asset->provider_video_id === $session->provider_video_id, 409, 'Provider upload identity mismatch.');
        return [
            'id' => $session->id, 'provider' => 'bunny', 'asset_id' => $session->media_asset_id,
            'chunk_size' => 0, 'chunk_count' => 1, 'received_chunks' => [],
            'expires_at' => $session->expires_at->toIso8601String(),
            'tus' => $provider->authorizeUpload($session->asset),
        ];
    }

    private function videoMimeType(string $filename): string
    {
        return match (strtolower(pathinfo($filename, PATHINFO_EXTENSION))) {
            'mp4', 'm4v' => 'video/mp4', 'mov' => 'video/quicktime', 'webm' => 'video/webm',
            'mkv' => 'video/x-matroska', 'avi' => 'video/x-msvideo', 'mpeg', 'mpg' => 'video/mpeg',
            default => 'application/octet-stream',
        };
    }


    private function ownedActiveSession(Request $request, string $id): MediaUploadSession
    {
        return MediaUploadSession::query()->whereKey($id)->where('user_id', $request->user()->id)
            ->where('status', 'uploading')->where('expires_at', '>', now())->firstOrFail();
    }

}
