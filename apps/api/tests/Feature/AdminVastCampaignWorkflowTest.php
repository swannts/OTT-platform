<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\RbacFoundationSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AdminVastCampaignWorkflowTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RbacFoundationSeeder::class);
    }

    public function test_vast_campaign_change_is_reviewed_before_player_delivery(): void
    {
        $editor = User::factory()->create();
        $editor->assignRole('marketing_manager');
        $reviewer = User::factory()->create();
        $reviewer->assignRole('platform_admin');
        $targetId = DB::table('videos')->insertGetId([
            'public_id' => (string) \Illuminate\Support\Str::uuid7(),
            'name' => 'Campaign target video', 'video_upload_type' => 'Bunny', 'trailer_url_type' => 'Bunny',
            'status' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $payload = [
            'name' => 'Launch pre-roll', 'type' => 'pre-roll', 'url' => 'https://ads.example.test/vast.xml',
            'duration' => '00:30', 'target_type' => 'video', 'target_selection' => [DB::table('videos')->where('id', $targetId)->value('public_id')],
            'enable_skip' => true, 'skip_after' => '00:05', 'frequency' => 3,
            'status' => true, 'start_date' => null, 'end_date' => null,
            'reason' => 'Schedule approved launch campaign.',
        ];
        $this->actingAs($editor, 'sanctum')->getJson('/api/admin/advertising/campaigns/targets?type=video')
            ->assertOk()->assertJsonPath('data.0.id', DB::table('videos')->where('id', $targetId)->value('public_id'));

        $revision = $this->actingAs($editor, 'sanctum')->postJson('/api/admin/advertising/campaigns/revisions', $payload)
            ->assertCreated()->assertJsonPath('data.status', 'draft')->json('data.id');
        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $revision);

        $this->postJson('/api/admin/advertising/campaigns/revisions/'.$revision.'/submit')->assertOk()->assertJsonPath('data.status', 'pending_approval');
        $this->actingAs($editor, 'sanctum')->postJson('/api/admin/advertising/campaigns/revisions/'.$revision.'/approve')->assertForbidden();
        $this->assertDatabaseMissing('vast_ads_setting', ['name' => 'Launch pre-roll']);

        $campaignPublicId = $this->actingAs($reviewer, 'sanctum')->postJson('/api/admin/advertising/campaigns/revisions/'.$revision.'/approve', [
            'review_note' => 'Reviewed placement, schedule and active catalog target.',
        ])->assertOk()->assertJsonPath('data.status', 'published')->json('data.campaign_public_id');
        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $campaignPublicId);
        $this->assertDatabaseHas('vast_ads_setting', ['public_id' => $campaignPublicId, 'name' => 'Launch pre-roll', 'status' => 1]);
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'advertising.campaign.revision.approved', 'resource_id' => $revision]);
    }

    public function test_pause_invalidates_a_pending_campaign_edit_and_blocks_reactivation_by_stale_review(): void
    {
        $manager = User::factory()->create();
        $manager->assignRole('marketing_manager');
        $reviewer = User::factory()->create();
        $reviewer->assignRole('platform_admin');
        $targetId = DB::table('videos')->insertGetId([
            'public_id' => (string) \Illuminate\Support\Str::uuid7(),
            'name' => 'Campaign pause target', 'video_upload_type' => 'Bunny', 'trailer_url_type' => 'Bunny',
            'status' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $campaignPublicId = (string) \Illuminate\Support\Str::uuid7();
        $campaignId = DB::table('vast_ads_setting')->insertGetId([
            'public_id' => $campaignPublicId, 'name' => 'Live campaign', 'type' => 'pre-roll',
            'url' => 'https://ads.example.test/live.xml', 'target_type' => 'video',
            'target_selection' => json_encode([$targetId]), 'status' => true, 'enable_skip' => false,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $revision = $this->actingAs($manager, 'sanctum')->postJson('/api/admin/advertising/campaigns/revisions', [
            'campaign_public_id' => $campaignPublicId, 'name' => 'Live campaign edited', 'type' => 'pre-roll',
            'url' => 'https://ads.example.test/edited.xml', 'target_type' => 'video', 'target_selection' => [DB::table('videos')->where('id', $targetId)->value('public_id')],
            'enable_skip' => false, 'status' => true, 'reason' => 'Update the approved VAST tag URL.',
        ])->assertCreated()->json('data.id');
        $this->postJson('/api/admin/advertising/campaigns/revisions/'.$revision.'/submit')->assertOk();
        $this->postJson('/api/admin/advertising/campaigns/'.$campaignPublicId.'/pause', ['reason' => 'Pause due to an advertiser delivery concern.'])
            ->assertOk()->assertJsonPath('data.status', 'paused');
        $this->actingAs($reviewer, 'sanctum')->postJson('/api/admin/advertising/campaigns/revisions/'.$revision.'/approve')->assertStatus(409);
        $this->assertDatabaseHas('vast_ads_setting', ['id' => $campaignId, 'status' => 0]);
    }
}
