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

    public function test_bulk_archive_is_atomic_and_writes_a_separate_history_record_for_each_title(): void
    {
        $manager = User::factory()->create();
        $manager->assignRole('content_manager');
        $firstId = (string) Str::uuid7();
        $secondId = (string) Str::uuid7();
        $rollbackId = (string) Str::uuid7();
        $blockedId = (string) Str::uuid7();
        foreach ([[$firstId, 1], [$secondId, 1], [$rollbackId, 1], [$blockedId, 0]] as [$id, $status]) {
            DB::table('entertainments')->insert([
                'id' => $id, 'name' => 'Bulk archive '.$id, 'type' => 'movie', 'status' => $status,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $this->actingAs($manager, 'sanctum')->postJson('/api/admin/content/archives/entertainment/bulk', [
            'content_ids' => [$firstId, $secondId],
            'reason' => 'Withdraw these titles pending rights review.',
        ])->assertCreated()->assertJsonCount(2, 'data');

        $this->assertDatabaseHas('entertainments', ['id' => $firstId, 'status' => 0]);
        $this->assertDatabaseHas('entertainments', ['id' => $secondId, 'status' => 0]);
        $this->assertSame(2, DB::table('admin_content_archive_events')->whereIn('content_id', [$firstId, $secondId])->count());

        $this->postJson('/api/admin/content/archives/entertainment/bulk', [
            'content_ids' => [$rollbackId, $blockedId],
            'reason' => 'Withdraw this invalid selection safely.',
        ])->assertStatus(409);
        $this->assertDatabaseHas('entertainments', ['id' => $rollbackId, 'status' => 1]);
        $this->assertDatabaseMissing('admin_content_archive_events', ['content_id' => $rollbackId]);
    }
}
