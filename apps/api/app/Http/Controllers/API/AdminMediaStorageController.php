<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\MediaAsset;
use App\Models\MediaProcessingJob;
use App\Models\MediaUploadSession;
use App\Services\EventPublisher;
use App\Services\Media\BunnyStreamProvider;
use App\Services\Media\MediaProviderManager;
use App\Services\Media\S3MediaProvider;
use App\Support\Rbac\AdminAuditLogger;
use App\Support\Rbac\ExplicitPermission;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AdminMediaStorageController extends Controller
{
    public function beginMultipartUpload(
        Request $request,
        MediaProviderManager $providers,
        AdminAuditLogger $audit
    ): JsonResponse {
        abort_unless(ExplicitPermission::allows($request->user(), 'media.upload'), 403);

        $data = $request->validate([
            'original_name' => ['required', 'string', 'max:255'],
            'mime_type' => ['sometimes', 'string', 'max:127'],
            'size_bytes' => ['required', 'integer', 'min:1'],
            'provider' => ['sometimes', 'string', 'in:s3,r2'],
            'part_count' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'category' => ['sometimes', 'string', 'in:video,trailer,teaser,bonus'],
            'display_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'replaces_asset_id' => ['sometimes', 'nullable', 'integer', 'exists:media_assets,id'],
        ]);

        $providerKey = $data['provider'] ?? 's3';
        $provider = $providers->for($providerKey);
        abort_unless($provider instanceof S3MediaProvider, 422, 'Multipart upload is only supported for S3/R2 storage providers.');

        $partCount = (int) ($data['part_count'] ?? 1);
        $name = basename((string) $data['original_name']);
        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $category = $data['category'] ?? 'video';
        $displayName = $data['display_name'] ?? $name;
        $replacesAssetId = $data['replaces_asset_id'] ?? null;

        [$asset, $session] = DB::transaction(function () use ($request, $providerKey, $name, $extension, $data, $partCount, $category, $displayName, $replacesAssetId): array {
            $previous = $replacesAssetId !== null
                ? MediaAsset::query()->whereKey($replacesAssetId)->lockForUpdate()->firstOrFail()
                : null;
            if ($previous) {
                abort_unless(in_array($previous->status, ['ready', 'failed'], true), 409, 'Only idle media assets can be replaced.');
            }

            $asset = MediaAsset::query()->create([
                'replaces_asset_id' => $previous?->id,
                'version' => $previous ? $previous->version + 1 : 1,
                'is_active_version' => $previous === null,
                'category' => $category,
                'display_name' => $displayName,
                'quality_status' => 'pending_inspection',
                'uploaded_by' => $request->user()->id,
                'original_name' => $name,
                'disk' => $providerKey,
                'processing_provider' => $providerKey,
                'delivery_provider' => $providerKey,
                'source_path' => '',
                'mime_type' => $data['mime_type'] ?? 'application/octet-stream',
                'extension' => $extension,
                'size_bytes' => (int) $data['size_bytes'],
                'sha256' => null,
                'status' => 'uploading',
                'upload_status' => 'uploading',
            ]);

            $session = MediaUploadSession::query()->create([
                'id' => (string) Str::uuid(),
                'user_id' => $request->user()->id,
                'provider' => $providerKey,
                'media_asset_id' => $asset->id,
                'original_name' => $name,
                'display_name' => $displayName,
                'category' => $category,
                'total_size' => (int) $data['size_bytes'],
                'chunk_size' => 5242880,
                'chunk_count' => $partCount,
                'replaces_asset_id' => $replacesAssetId,
                'status' => 'uploading',
                'expires_at' => now()->addHours(24),
            ]);

            return [$asset, $session];
        });

        $authorized = $provider->authorizeUpload($asset, $partCount);
        $asset->forceFill([
            'source_path' => $authorized['key'],
            'provider_video_id' => $authorized['upload_id'],
        ])->save();
        $session->forceFill([
            'provider_video_id' => $authorized['upload_id'],
        ])->save();

        $audit->record($request->user(), 'media.multipart.started', MediaAsset::class, $asset->id, null, [
            'provider' => $providerKey,
            'upload_session_id' => $session->id,
            'key' => $authorized['key'],
        ]);

        return response()->json([
            'data' => [
                ...$authorized,
                'asset_id' => $asset->id,
                'upload_session_id' => $session->id,
            ],
        ], 201);
    }

    public function completeMultipartUpload(
        Request $request,
        MediaAsset $asset,
        MediaProviderManager $providers,
        AdminAuditLogger $audit
    ): JsonResponse {
        abort_unless(ExplicitPermission::allows($request->user(), 'media.upload'), 403);

        $data = $request->validate([
            'upload_session_id' => ['sometimes', 'string', 'max:64'],
            'provider' => ['sometimes', 'string', 'in:s3,r2'],
            'upload_id' => ['required', 'string', 'max:512'],
            'parts' => ['required', 'array', 'min:1', 'max:1000'],
            'parts.*.part_number' => ['required', 'integer', 'min:1', 'max:10000'],
            'parts.*.etag' => ['required', 'string', 'max:256'],
            'priority' => ['sometimes', 'integer', 'min:1', 'max:255'],
        ]);

        $providerKey = $data['provider'] ?? (in_array($asset->processing_provider, ['s3', 'r2'], true) ? $asset->processing_provider : 's3');
        $provider = $providers->for($providerKey);
        abort_unless($provider instanceof S3MediaProvider, 422, 'Multipart completion is only supported for S3/R2 storage providers.');

        $priority = (int) ($data['priority'] ?? 100);

        [$result, $verified, $job] = DB::transaction(function () use ($request, $asset, $provider, $providerKey, $data, $priority, $audit): array {
            $sessionQuery = MediaUploadSession::query()
                ->where('media_asset_id', $asset->id)
                ->lockForUpdate();

            if (! empty($data['upload_session_id'])) {
                $sessionQuery->whereKey($data['upload_session_id']);
            } else {
                $sessionQuery
                    ->where('provider', $providerKey)
                    ->where('provider_video_id', $data['upload_id']);
            }

            $session = $sessionQuery->firstOrFail();

            $userId = (int) $request->user()->id;
            $ownsSession = (int) $session->user_id === $userId || (int) $asset->uploaded_by === $userId;
            abort_unless($ownsSession, 403, 'You do not own this upload session.');
            abort_unless($session->provider === $providerKey, 422, 'Upload session provider does not match.');
            if (filled($session->provider_video_id)) {
                abort_unless(hash_equals((string) $session->provider_video_id, (string) $data['upload_id']), 422, 'Upload ID does not match the active upload session.');
            }
            abort_unless($session->status === 'uploading', 409, 'Upload session is no longer active.');

            $result = $provider->completeMultipartUpload($asset, $data['upload_id'], $data['parts']);
            $verified = $provider->verifyCompletedObject($asset);
            abort_unless(($verified['content_length'] ?? 0) > 0, 422, 'Completed object verification failed: object is empty or missing.');

            $asset->forceFill([
                'disk' => $providerKey,
                'status' => 'uploaded',
                'upload_status' => 'uploaded',
                'processing_provider' => $providerKey,
                'delivery_provider' => $providerKey,
                'source_path' => $result['key'],
                'size_bytes' => $verified['content_length'],
            ])->save();

            $session->update(['status' => 'completed']);

            $job = MediaProcessingJob::query()->create([
                'media_asset_id' => $asset->id,
                'type' => 'transcode',
                'status' => 'queued',
                'priority' => $priority,
                'idempotency_key' => hash('sha256', 'transcode:'.$asset->id.':v'.$asset->version.':'.$data['upload_id']),
            ]);

            $audit->record($request->user(), 'media.multipart.completed', MediaAsset::class, $asset->id, null, [
                'provider' => $providerKey,
                'upload_session_id' => $session->id,
                'key' => $result['key'],
                'etag' => $verified['etag'] !== '' ? $verified['etag'] : $result['etag'],
                'content_length' => $verified['content_length'],
                'job_id' => $job->id,
            ]);

            return [$result, $verified, $job];
        });

        $published = EventPublisher::publish(
            'media.transcode.requested',
            ['media_asset_id' => $asset->id, 'job_id' => $job->id, 'priority' => $priority],
            'media-job-'.$job->id,
            $priority
        );

        if (! $published) {
            $job->update([
                'status' => 'failed',
                'failure_code' => 'queue_unavailable',
                'failure_message' => 'The processing queue did not accept the job.',
                'completed_at' => now(),
            ]);
            $asset->update(['status' => 'failed', 'failure_code' => 'queue_unavailable']);
            $audit->record($request->user(), 'media.transcode.enqueue_failed', MediaAsset::class, $asset->id, ['status' => 'uploaded'], ['status' => 'failed'], 'failure');
        }

        return response()->json([
            'data' => [
                ...$result,
                'verified' => $verified,
                'job_id' => $job->id,
                'processing_queue' => $published ? 'queued' : 'unavailable',
            ],
        ]);
    }

    public function abortMultipartUpload(
        Request $request,
        MediaAsset $asset,
        MediaProviderManager $providers,
        AdminAuditLogger $audit
    ): JsonResponse {
        abort_unless(ExplicitPermission::allows($request->user(), 'media.upload'), 403);

        $data = $request->validate([
            'provider' => ['sometimes', 'string', 'in:s3,r2'],
            'upload_id' => ['required', 'string', 'max:512'],
        ]);

        $providerKey = $data['provider'] ?? (in_array($asset->processing_provider, ['s3', 'r2'], true) ? $asset->processing_provider : 's3');
        $provider = $providers->for($providerKey);
        abort_unless($provider instanceof S3MediaProvider, 422, 'Multipart abort is only supported for S3/R2 storage providers.');

        $provider->abortMultipartUpload($asset, $data['upload_id']);

        $audit->record($request->user(), 'media.multipart.aborted', MediaAsset::class, $asset->id, null, [
            'provider' => $providerKey,
            'upload_id' => $data['upload_id'],
        ]);

        return response()->json(['data' => ['aborted' => true]]);
    }

    public function probeProvider(Request $request, BunnyStreamProvider $bunny): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'media.view'), 403);

        return response()->json([
            'data' => [
                'provider' => 'bunny',
                'probe' => $bunny->probeConnection(),
            ],
        ]);
    }
}
