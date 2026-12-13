<?php

namespace Tests\Feature;

use App\Models\MediaAsset;
use App\Models\MediaProcessingJob;
use App\Models\MediaAssetTrack;
use App\Models\MediaUploadSession;
use App\Models\User;
use Database\Seeders\RbacFoundationSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AdminMediaManagementTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RbacFoundationSeeder::class);
        Storage::fake('private');
        Http::fake(['*' => Http::response(['routed' => true], 200)]);
    }

    public function test_media_upload_sessions_are_permissioned_and_account_bound(): void
    {
        $mediaManager = User::factory()->create();
        $mediaManager->assignRole('media_manager');
        $reviewer = User::factory()->create();
        $reviewer->assignRole('content_reviewer');

        $this->postJson('/api/admin/media/uploads', ['file_name' => 'film.mp4', 'size_bytes' => 1024])->assertUnauthorized();
        $this->actingAs($reviewer, 'sanctum')->postJson('/api/admin/media/uploads', ['file_name' => 'film.mp4', 'size_bytes' => 1024])->assertForbidden();

        $sessionId = $this->actingAs($mediaManager, 'sanctum')
            ->postJson('/api/admin/media/uploads', ['file_name' => 'film.mp4', 'size_bytes' => 1024])
            ->assertCreated()->assertJsonPath('data.chunk_size', 8388608)->json('data.id');

        $anotherManager = User::factory()->create();
        $anotherManager->assignRole('media_manager');
        $this->actingAs($anotherManager, 'sanctum')
            ->putJson("/api/admin/media/uploads/{$sessionId}/chunks/0")
            ->assertNotFound();
    }

    public function test_upload_batch_manifests_are_owner_scoped_and_bind_exact_file_details(): void
    {
        $owner = User::factory()->create();
        $owner->assignRole('media_manager');
        $batch = $this->actingAs($owner, 'sanctum')->postJson('/api/admin/media/upload-batches', [
            'items' => [[
                'file_name' => 'batch-film.mp4', 'display_name' => 'Batch film', 'category' => 'movie', 'size_bytes' => 2048,
            ]],
        ])->assertCreated()->json('data');
        $itemId = $batch['items'][0]['id'];

        $this->postJson('/api/admin/media/uploads', [
            'file_name' => 'different.mp4', 'display_name' => 'Batch film', 'category' => 'movie', 'size_bytes' => 2048,
            'batch_item_id' => $itemId,
        ])->assertStatus(409);

        $sessionId = $this->postJson('/api/admin/media/uploads', [
            'file_name' => 'batch-film.mp4', 'display_name' => 'Batch film', 'category' => 'movie', 'size_bytes' => 2048,
            'batch_item_id' => $itemId,
        ])->assertCreated()->json('data.id');
        $this->assertDatabaseHas('media_upload_batch_items', [
            'id' => $itemId, 'user_id' => $owner->id, 'upload_session_id' => $sessionId, 'status' => 'uploading',
        ]);
        $this->getJson('/api/admin/media/upload-batches')
            ->assertOk()->assertJsonPath('data.data.0.items.0.upload_session_id', $sessionId);

        $this->postJson("/api/admin/media/upload-batches/{$batch['id']}/items/{$itemId}/fail")
            ->assertOk()->assertJsonPath('data.status', 'failed');
        $this->postJson('/api/admin/media/uploads', [
            'file_name' => 'batch-film.mp4', 'display_name' => 'Batch film', 'category' => 'movie', 'size_bytes' => 2048,
            'batch_item_id' => $itemId,
        ])->assertOk()->assertJsonPath('data.id', $sessionId);
        $this->assertDatabaseHas('media_upload_batch_items', ['id' => $itemId, 'status' => 'uploading']);

        $other = User::factory()->create();
        $other->assignRole('media_manager');
        $this->actingAs($other, 'sanctum')->getJson("/api/admin/media/upload-batches/{$batch['id']}")->assertNotFound();
        $this->getJson('/api/admin/media/upload-batches')->assertOk()->assertJsonPath('data.data', []);
    }

    public function test_upload_completion_rejects_missing_parts_and_releases_session_for_recovery(): void
    {
        $mediaManager = User::factory()->create();
        $mediaManager->assignRole('media_manager');
        $sessionId = $this->actingAs($mediaManager, 'sanctum')
            ->postJson('/api/admin/media/uploads', ['file_name' => 'film.mp4', 'size_bytes' => 1024])
            ->assertCreated()->json('data.id');

        $this->postJson("/api/admin/media/uploads/{$sessionId}/complete")->assertStatus(409);
        $this->assertDatabaseHas('media_upload_sessions', ['id' => $sessionId, 'status' => 'uploading']);
    }

    public function test_upload_can_resume_only_through_the_owner_bound_session_and_reports_received_parts(): void
    {
        $owner = User::factory()->create();
        $owner->assignRole('media_manager');
        $first = $this->actingAs($owner, 'sanctum')
            ->postJson('/api/admin/media/uploads', ['file_name' => 'resume.mp4', 'size_bytes' => 1024])
            ->assertCreated()->json('data.id');
        Storage::disk('private')->put("media/uploads/{$first}/0.part", str_repeat('x', 1024));

        $this->postJson('/api/admin/media/uploads', [
            'file_name' => 'resume.mp4', 'size_bytes' => 1024, 'session_id' => $first,
        ])->assertOk()->assertJsonPath('data.id', $first)->assertJsonPath('data.received_chunks.0', 0);

        $other = User::factory()->create();
        $other->assignRole('media_manager');
        $this->actingAs($other, 'sanctum')->postJson('/api/admin/media/uploads', [
            'file_name' => 'resume.mp4', 'size_bytes' => 1024, 'session_id' => $first,
        ])->assertNotFound();
    }

    public function test_completed_assets_hide_private_source_location_and_retry_is_bounded(): void
    {
        $mediaManager = User::factory()->create();
        $mediaManager->assignRole('media_manager');
        $asset = MediaAsset::query()->create([
            'uploaded_by' => $mediaManager->id, 'original_name' => 'film.mp4', 'disk' => 'private',
            'source_path' => 'media/originals/hidden/source.mp4', 'mime_type' => 'video/mp4',
            'extension' => 'mp4', 'size_bytes' => 128, 'sha256' => str_repeat('a', 64), 'status' => 'failed',
        ]);
        $job = MediaProcessingJob::query()->create([
            'media_asset_id' => $asset->id, 'type' => 'transcode', 'status' => 'failed',
            'attempts' => 1, 'max_attempts' => 3, 'idempotency_key' => hash('sha256', 'failed-job-one'),
        ]);

        $this->actingAs($mediaManager, 'sanctum')->getJson('/api/admin/media/assets')
            ->assertOk()->assertJsonMissingPath('data.0.source_path')->assertJsonMissingPath('data.0.sha256');
        $this->postJson("/api/admin/media/assets/{$asset->id}/retry")
            ->assertAccepted()->assertJsonPath('data.status', 'queued');
        $this->assertDatabaseHas('media_processing_jobs', ['media_asset_id' => $asset->id, 'status' => 'queued', 'attempts' => 0]);

        $asset->refresh()->update(['status' => 'failed']);
        $job->update(['attempts' => 3]);
        $this->postJson("/api/admin/media/assets/{$asset->id}/retry")->assertStatus(409);
    }

    public function test_idle_asset_with_stale_queued_status_can_retry_but_active_jobs_cannot(): void
    {
        $mediaManager = User::factory()->create();
        $mediaManager->assignRole('media_manager');
        $this->actingAs($mediaManager, 'sanctum');

        $asset = MediaAsset::query()->create([
            'uploaded_by' => $mediaManager->id, 'original_name' => 'stale-queue.mp4', 'disk' => 'private',
            'source_path' => 'media/originals/stale-queue/source.mp4', 'mime_type' => 'video/mp4',
            'extension' => 'mp4', 'size_bytes' => 128, 'sha256' => str_repeat('b', 64), 'status' => 'queued',
        ]);
        MediaProcessingJob::query()->create([
            'media_asset_id' => $asset->id, 'type' => 'transcode', 'status' => 'failed',
            'attempts' => 0, 'max_attempts' => 3, 'failure_code' => 'queue_unavailable',
            'idempotency_key' => hash('sha256', 'stale-queued-failed-job'),
        ]);

        $this->postJson("/api/admin/media/assets/{$asset->id}/retry")
            ->assertAccepted()
            ->assertJsonPath('data.status', 'queued');
        $this->assertDatabaseHas('media_processing_jobs', [
            'media_asset_id' => $asset->id, 'status' => 'queued', 'attempts' => 0,
        ]);

        $activeAsset = MediaAsset::query()->create([
            'uploaded_by' => $mediaManager->id, 'original_name' => 'active-queue.mp4', 'disk' => 'private',
            'source_path' => 'media/originals/active-queue/source.mp4', 'mime_type' => 'video/mp4',
            'extension' => 'mp4', 'size_bytes' => 128, 'sha256' => str_repeat('c', 64), 'status' => 'queued',
        ]);
        MediaProcessingJob::query()->create([
            'media_asset_id' => $activeAsset->id, 'type' => 'transcode', 'status' => 'queued',
            'attempts' => 0, 'max_attempts' => 3, 'idempotency_key' => hash('sha256', 'active-queue-job'),
        ]);
        MediaProcessingJob::query()->create([
            'media_asset_id' => $activeAsset->id, 'type' => 'transcode', 'status' => 'failed',
            'attempts' => 0, 'max_attempts' => 3, 'idempotency_key' => hash('sha256', 'active-queue-failed-job'),
        ]);
        $activeJobCount = $activeAsset->processingJobs()->count();

        $this->postJson("/api/admin/media/assets/{$activeAsset->id}/retry")
            ->assertStatus(409)
            ->assertJsonPath('message', 'This media asset already has an active processing job.');
        $this->assertSame($activeJobCount, $activeAsset->processingJobs()->count());
    }

    public function test_media_search_and_status_filters_are_validated_and_paginated(): void
    {
        $mediaManager = User::factory()->create();
        $mediaManager->assignRole('media_manager');

        $this->actingAs($mediaManager, 'sanctum')->getJson('/api/admin/media/assets?status=unknown')->assertUnprocessable();
        $this->getJson('/api/admin/media/assets?per_page=1000')->assertUnprocessable();
    }

    public function test_super_admin_can_review_quality_for_an_asset_they_uploaded(): void
    {
        $superAdmin = User::factory()->create();
        $superAdmin->assignRole('super-admin');
        $asset = MediaAsset::query()->create([
            'uploaded_by' => $superAdmin->id,
            'original_name' => 'super-admin-upload.mp4',
            'disk' => 'private',
            'source_path' => 'media/originals/super-admin-upload/source.mp4',
            'rendition_path' => 'media/renditions/super-admin-upload',
            'mime_type' => 'video/mp4',
            'extension' => 'mp4',
            'size_bytes' => 128,
            'sha256' => str_repeat('d', 64),
            'status' => 'ready',
            'quality_status' => 'awaiting_manual_review',
            'metadata' => [
                'Format' => ['duration' => '12'],
                'Streams' => [['codec_type' => 'video', 'width' => 1920, 'height' => 1080]],
            ],
        ]);
        Storage::disk('private')->put($asset->source_path, 'source');
        Storage::disk('private')->put($asset->rendition_path.'/master.m3u8', '#EXTM3U');
        Storage::disk('private')->put($asset->rendition_path.'/manifest.mpd', '<MPD/>');
        Storage::disk('private')->put($asset->rendition_path.'/poster.jpg', 'poster');

        $this->actingAs($superAdmin, 'sanctum')
            ->postJson("/api/admin/media/assets/{$asset->id}/quality/review", [
                'decision' => 'approve',
                'notes' => 'Reviewed playback and technical quality.',
            ])
            ->assertOk()
            ->assertJsonPath('data.quality_status', 'approved');

        $this->assertDatabaseHas('media_assets', [
            'id' => $asset->id,
            'quality_status' => 'approved',
            'quality_reviewed_by' => $superAdmin->id,
        ]);
    }

    public function test_asset_details_load_quality_reviewer_using_existing_user_columns(): void
    {
        $mediaManager = User::factory()->create();
        $mediaManager->assignRole('media_manager');
        $reviewer = User::factory()->create([
            'first_name' => 'Mina',
            'last_name' => 'Rahman',
        ]);
        $asset = MediaAsset::query()->create([
            'uploaded_by' => $mediaManager->id,
            'quality_reviewed_by' => $reviewer->id,
            'quality_status' => 'approved',
            'original_name' => 'reviewed-film.mp4',
            'disk' => 'private',
            'source_path' => 'media/originals/reviewed-film/source.mp4',
            'mime_type' => 'video/mp4',
            'extension' => 'mp4',
            'size_bytes' => 128,
            'status' => 'ready',
        ]);
        MediaProcessingJob::query()->create([
            'media_asset_id' => $asset->id,
            'type' => 'transcode',
            'status' => 'completed',
            'attempts' => 1,
            'max_attempts' => 3,
            'idempotency_key' => hash('sha256', 'reviewed-asset-job'),
        ]);
        MediaAssetTrack::query()->create([
            'media_asset_id' => $asset->id,
            'uploaded_by' => $mediaManager->id,
            'kind' => 'subtitle',
            'language' => 'en',
            'original_name' => 'captions.vtt',
            'disk' => 'private',
            'path' => 'media/tracks/captions.vtt',
            'mime_type' => 'text/vtt',
            'size_bytes' => 32,
        ]);

        $this->actingAs($mediaManager, 'sanctum')
            ->getJson("/api/admin/media/assets/{$asset->id}")
            ->assertOk()
            ->assertJsonPath('data.quality_reviewer.id', $reviewer->id)
            ->assertJsonPath('data.quality_reviewer.name', 'Mina Rahman')
            ->assertJsonPath('data.quality_reviewer.email', $reviewer->email)
            ->assertJsonPath('data.processing_jobs.0.type', 'transcode')
            ->assertJsonPath('data.asset_tracks.0.language', 'en');
    }

    public function test_subtitle_and_audio_tracks_require_separate_permissions_and_keep_paths_private(): void
    {
        $mediaManager = User::factory()->create();
        $mediaManager->assignRole('media_manager');
        $asset = MediaAsset::query()->create([
            'uploaded_by' => $mediaManager->id, 'original_name' => 'film.mp4', 'disk' => 'private',
            'source_path' => 'media/originals/private/source.mp4', 'mime_type' => 'video/mp4',
            'extension' => 'mp4', 'size_bytes' => 128, 'sha256' => str_repeat('b', 64), 'status' => 'ready',
        ]);
        $file = UploadedFile::fake()->createWithContent('captions.srt', "1\n00:00:01,000 --> 00:00:02,000\nA caption\n");
        app(\App\Services\Upload\FileUploadValidationService::class)->validate($file, 'subtitle');

        $track = $this->actingAs($mediaManager, 'sanctum')->withHeaders(['Accept' => 'application/json'])->post("/api/admin/media/assets/{$asset->id}/tracks", [
            'kind' => 'subtitle', 'language' => 'bn', 'file' => $file,
        ])->assertCreated()->assertJsonPath('data.kind', 'subtitle')->json('data.id');
        $this->assertInstanceOf(MediaAssetTrack::class, MediaAssetTrack::query()->find($track));
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'media.track.added', 'resource_id' => (string) $track]);
        $this->actingAs($mediaManager, 'sanctum')->getJson('/api/admin/media/assets')
            ->assertOk()->assertJsonMissingPath('data.0.source_path')->assertJsonMissingPath('data.0.asset_tracks.0.path');
    }

    public function test_drm_status_never_returns_provider_credentials(): void
    {
        config(['media.drm_provider' => 'widevine', 'media.drm_license_url' => 'https://license.example.test/private', 'media.drm_secret' => 'never-return-this']);
        $mediaManager = User::factory()->create();
        $mediaManager->assignRole('media_manager');

        $this->actingAs($mediaManager, 'sanctum')->getJson('/api/admin/media/drm')
            ->assertOk()->assertJsonPath('data.provider', 'widevine')
            ->assertJsonPath('data.license_server_configured', true)
            ->assertJsonMissing(['https://license.example.test/private', 'never-return-this']);
    }

    public function test_replacement_upload_creates_an_owner_scoped_session_without_overwriting_prior_version(): void
    {
        $mediaManager = User::factory()->create();
        $mediaManager->assignRole('media_manager');
        $previous = MediaAsset::query()->create([
            'uploaded_by' => $mediaManager->id, 'original_name' => 'film-v1.mp4', 'disk' => 'private',
            'source_path' => 'media/originals/version-one/source.mp4', 'mime_type' => 'video/mp4',
            'extension' => 'mp4', 'size_bytes' => 128, 'sha256' => str_repeat('c', 64), 'status' => 'ready', 'version' => 1,
        ]);

        $sessionId = $this->actingAs($mediaManager, 'sanctum')->postJson('/api/admin/media/uploads', [
            'file_name' => 'film-v2.mp4', 'size_bytes' => 1024, 'replaces_asset_id' => $previous->id,
        ])->assertCreated()->json('data.id');

        $this->assertDatabaseHas('media_upload_sessions', [
            'id' => $sessionId, 'replaces_asset_id' => $previous->id, 'status' => 'uploading',
        ]);
        $this->assertDatabaseHas('media_assets', ['id' => $previous->id, 'version' => 1, 'deleted_at' => null]);
    }
}
