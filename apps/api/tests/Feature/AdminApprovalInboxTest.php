<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\RbacFoundationSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AdminApprovalInboxTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RbacFoundationSeeder::class);
    }

    public function test_inbox_aggregates_authorized_pending_content_and_hides_other_queues(): void
    {
        $reviewer = User::factory()->create();
        $reviewer->assignRole('content_reviewer');
        $editor = User::factory()->create();
        $editor->assignRole('content_editor');
        $mediaManager = User::factory()->create();
        $mediaManager->assignRole('media_manager');

        $submissionId = DB::table('admin_content_review_submissions')->insertGetId([
            'content_type' => 'entertainment',
            'content_id' => 'missing-linked-record',
            'revision' => 2,
            'status' => 'in_review',
            'submitted_by' => $editor->id,
            'snapshot' => json_encode(['name' => 'Pending title'], JSON_THROW_ON_ERROR),
            'snapshot_hash' => str_repeat('a', 64),
            'submitted_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $replacementId = DB::table('media_replacement_requests')->insertGetId([
            'content_type' => 'entertainment',
            'content_id' => 'media-target',
            'proposed_media_asset_id' => 1,
            'status' => 'pending',
            'requested_by' => $editor->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $qualityAssetId = DB::table('media_assets')->insertGetId([
            'uploaded_by' => $editor->id,
            'original_name' => 'episode-master.mp4',
            'display_name' => 'Episode master',
            'category' => 'video',
            'disk' => 'private',
            'source_path' => 'quality/episode-master.mp4',
            'mime_type' => 'video/mp4',
            'extension' => 'mp4',
            'size_bytes' => 1024,
            'sha256' => str_repeat('c', 64),
            'status' => 'ready',
            'quality_status' => 'awaiting_manual_review',
            'ready_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $reviewerOwnedQualityAssetId = DB::table('media_assets')->insertGetId([
            'uploaded_by' => $mediaManager->id,
            'original_name' => 'own-master.mp4',
            'display_name' => 'Own upload',
            'category' => 'video',
            'disk' => 'private',
            'source_path' => 'quality/own-master.mp4',
            'mime_type' => 'video/mp4',
            'extension' => 'mp4',
            'size_bytes' => 1024,
            'sha256' => str_repeat('d', 64),
            'status' => 'ready',
            'quality_status' => 'awaiting_manual_review',
            'ready_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('media_assets')->insert([
            'uploaded_by' => $editor->id,
            'original_name' => 'deleted-master.mp4',
            'disk' => 'private',
            'source_path' => 'quality/deleted-master.mp4',
            'mime_type' => 'video/mp4',
            'extension' => 'mp4',
            'size_bytes' => 1024,
            'sha256' => str_repeat('e', 64),
            'status' => 'ready',
            'quality_status' => 'awaiting_manual_review',
            'ready_at' => now(),
            'deleted_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('admin_content_review_submissions')->insert([
            'content_type' => 'entertainment',
            'content_id' => 'reviewer-own-record',
            'revision' => 1,
            'status' => 'in_review',
            'submitted_by' => $reviewer->id,
            'snapshot' => json_encode(['name' => 'Own submission'], JSON_THROW_ON_ERROR),
            'snapshot_hash' => str_repeat('b', 64),
            'submitted_at' => now()->subMinute(),
            'created_at' => now()->subMinute(),
            'updated_at' => now()->subMinute(),
        ]);

        $this->actingAs($reviewer, 'sanctum')->getJson('/api/admin/approvals/inbox')
            ->assertOk()
            ->assertJsonPath('data.0.id', 'content:'.$submissionId)
            ->assertJsonPath('data.0.title', 'Pending title')
            ->assertJsonPath('data.0.href', '/dashboard/content/review')
            ->assertJsonPath('meta.counts_by_domain.content', 1);

        $this->actingAs($mediaManager, 'sanctum')->getJson('/api/admin/approvals/inbox?domain=media')
            ->assertOk()
            ->assertJsonPath('data.0.id', 'media:'.$replacementId)
            ->assertJsonPath('data.0.href', '/dashboard/media?section=replacements');
        $this->getJson('/api/admin/media/replacement-requests')->assertOk();
        $this->getJson('/api/admin/approvals/inbox?domain=media_quality')
            ->assertOk()
            ->assertJsonPath('data.0.id', 'media_quality:'.$qualityAssetId)
            ->assertJsonPath('data.0.title', 'Episode master')
            ->assertJsonPath('data.0.href', '/dashboard/media?section=quality')
            ->assertJsonPath('meta.counts_by_domain.media_quality', 1)
            ->assertJsonMissing(['id' => 'media_quality:'.$reviewerOwnedQualityAssetId]);

        $this->actingAs($editor, 'sanctum')->getJson('/api/admin/approvals/inbox')
            ->assertOk()->assertJsonPath('data', [])->assertJsonPath('meta.total', 0);
        $this->actingAs($editor, 'sanctum')->getJson('/api/admin/approvals/inbox?domain=content')->assertForbidden();
        $this->getJson('/api/admin/approvals/inbox?domain=media_quality')->assertForbidden();
    }

    public function test_inbox_includes_privacy_decisions_without_exposing_customer_identity(): void
    {
        $customer = User::factory()->create(['email' => 'private-customer@example.test']);
        $reviewer = User::factory()->create();
        $approver = User::factory()->create();
        $approver->assignRole('platform_admin');
        $requestId = (string) \Illuminate\Support\Str::uuid7();
        DB::table('admin_privacy_requests')->insert([
            'id' => $requestId, 'user_id' => $customer->id, 'request_type' => 'account_deletion',
            'status' => 'in_review', 'identity_verified_at' => now(), 'review_owner_id' => $reviewer->id,
            'review_started_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->actingAs($approver, 'sanctum')->getJson('/api/admin/approvals/inbox?domain=privacy')
            ->assertOk()->assertJsonPath('meta.counts_by_domain.privacy', 1)
            ->assertJsonPath('data.0.id', 'privacy:'.$requestId)
            ->assertJsonPath('data.0.summary', 'Account deletion request')
            ->assertJsonPath('data.0.href', '/dashboard/governance/privacy-requests')
            ->assertJsonMissing(['email' => 'private-customer@example.test']);
    }
}
