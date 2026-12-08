<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\RbacFoundationSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class AdminContentArchiveTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RbacFoundationSeeder::class);
    }

    public function test_archiving_is_reasoned_audited_and_restores_content_as_a_draft(): void
    {
        $manager = User::factory()->create();
        $manager->assignRole('content_manager');
        $contentId = (string) Str::uuid7();
        DB::table('entertainments')->insert([
            'id' => $contentId, 'name' => 'Archive workflow test', 'type' => 'movie', 'status' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->actingAs($manager, 'sanctum')->postJson("/api/admin/content/archives/entertainment/{$contentId}", [
            'reason' => 'Remove this title pending rights review.',
        ])->assertCreated()->assertJsonPath('data.content_id', $contentId);

        $this->assertDatabaseHas('entertainments', ['id' => $contentId, 'status' => 0]);
        $archive = DB::table('admin_content_archive_events')->where('content_id', $contentId)->first();
        $this->assertNotNull($archive);
        $this->getJson('/api/admin/content/archives?content_type=entertainment')->assertOk()
            ->assertJsonFragment(['id' => $archive->id, 'title' => 'Archive workflow test']);

        $this->postJson("/api/admin/content/archives/{$archive->id}/restore", [
            'reason' => 'Rights review completed; return to editorial review.',
        ])->assertOk()->assertJsonPath('data.publication_status', 'draft');

        $this->assertDatabaseHas('entertainments', ['id' => $contentId, 'status' => 0]);
        $this->assertDatabaseHas('admin_content_archive_events', ['id' => $archive->id, 'restored_by' => $manager->id]);
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'content.archived', 'resource_id' => $contentId]);
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'content.archive.restored_as_draft', 'resource_id' => $contentId]);
        $this->getJson('/api/admin/content/archives?content_type=entertainment')->assertOk()->assertJsonMissing(['id' => $archive->id]);
    }

    public function test_parent_series_cannot_be_archived_while_published_episodes_remain(): void
    {
        $manager = User::factory()->create();
        $manager->assignRole('content_manager');
        $seriesId = (string) Str::uuid7();
        $episodeId = (string) Str::uuid7();
        DB::table('entertainments')->insert([
            'id' => $seriesId, 'name' => 'Archive series test', 'type' => 'tvshow', 'status' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('episodes')->insert([
            'id' => $episodeId, 'entertainment_id' => $seriesId, 'name' => 'Published episode', 'status' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->actingAs($manager, 'sanctum')->postJson("/api/admin/content/archives/entertainment/{$seriesId}", [
            'reason' => 'Remove this series during a rights review.',
        ])->assertStatus(409);
        $this->assertDatabaseHas('entertainments', ['id' => $seriesId, 'status' => 1]);
    }
}
