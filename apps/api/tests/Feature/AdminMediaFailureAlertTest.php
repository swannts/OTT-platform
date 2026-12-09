<?php

namespace Tests\Feature;

use App\Models\User;
use App\Notifications\AdminMediaProcessingFailureNotification;
use Database\Seeders\RbacFoundationSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AdminMediaFailureAlertTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RbacFoundationSeeder::class);
    }

    public function test_failed_media_job_alert_is_permission_scoped_and_idempotent(): void
    {
        $mediaManager = User::factory()->create();
        $mediaManager->assignRole('media_manager');
        $technicalOperator = User::factory()->create();
        $technicalOperator->assignRole('technical_operations_admin');
        $editor = User::factory()->create();
        $editor->assignRole('content_editor');

        $assetId = DB::table('media_assets')->insertGetId([
            'uploaded_by' => $mediaManager->id,
            'original_name' => 'failed-review.mp4',
            'disk' => 'private',
            'source_path' => 'test/failed-review.mp4',
            'mime_type' => 'video/mp4',
            'extension' => 'mp4',
            'size_bytes' => 1024,
            'sha256' => str_repeat('a', 64),
            'status' => 'failed',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);
        $jobId = DB::table('media_processing_jobs')->insertGetId([
            'media_asset_id' => $assetId,
            'type' => 'transcode',
            'status' => 'failed',
            'attempts' => 3,
            'max_attempts' => 3,
            'idempotency_key' => hash('sha256', 'test-media-failure-'.$assetId),
            'failure_code' => 'transcode_failed',
            'completed_at' => now('UTC'),
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);

        Artisan::call('admin:media-failure-alerts');
        Artisan::call('admin:media-failure-alerts');

        $this->assertDatabaseHas('admin_media_job_alerts', ['media_processing_job_id' => $jobId, 'failure_code' => 'transcode_failed']);
        $this->assertSame(1, $mediaManager->notifications()->where('type', AdminMediaProcessingFailureNotification::class)->count());
        $this->assertSame(1, $technicalOperator->notifications()->where('type', AdminMediaProcessingFailureNotification::class)->count());
        $this->assertSame(0, $editor->notifications()->where('type', AdminMediaProcessingFailureNotification::class)->count());
        $this->actingAs($mediaManager, 'sanctum')->getJson('/api/admin/notifications')
            ->assertOk()->assertJsonFragment(['action_url' => '/dashboard/media']);
    }
}
