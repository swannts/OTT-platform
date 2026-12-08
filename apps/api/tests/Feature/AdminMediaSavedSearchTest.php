<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\RbacFoundationSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AdminMediaSavedSearchTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RbacFoundationSeeder::class);
    }

    public function test_saved_searches_are_validated_private_and_deletable_by_their_owner(): void
    {
        $owner = User::factory()->create();
        $owner->assignRole('media_manager');
        $otherManager = User::factory()->create();
        $otherManager->assignRole('media_manager');

        $savedSearch = $this->actingAs($owner, 'sanctum')->postJson('/api/admin/media/saved-searches', [
            'name' => 'Failed HD videos',
            'filters' => ['status' => 'failed', 'resolution' => 'hd', 'attached' => '0', 'sort' => 'created_at', 'sort_dir' => 'desc'],
        ])->assertCreated()->assertJsonPath('data.name', 'Failed HD videos')->json('data');

        $this->assertDatabaseHas('admin_media_saved_searches', [
            'id' => $savedSearch['id'], 'user_id' => $owner->id, 'name' => 'Failed HD videos',
        ]);
        $this->assertSame('0', $savedSearch['filters']['attached']);
        $this->getJson('/api/admin/media/saved-searches')->assertOk()->assertJsonCount(1, 'data');

        $this->actingAs($otherManager, 'sanctum')->getJson('/api/admin/media/saved-searches')->assertOk()->assertJsonCount(0, 'data');
        $this->deleteJson('/api/admin/media/saved-searches/'.$savedSearch['id'])->assertNotFound();
        $this->assertDatabaseHas('admin_media_saved_searches', ['id' => $savedSearch['id'], 'user_id' => $owner->id]);

        $this->actingAs($owner, 'sanctum')->postJson('/api/admin/media/saved-searches', [
            'name' => 'Unsupported filter', 'filters' => ['internal_path' => '/private/object/key'],
        ])->assertUnprocessable();
        $this->postJson('/api/admin/media/saved-searches', [
            'name' => 'Failed HD videos', 'filters' => ['status' => 'failed'],
        ])->assertUnprocessable();

        $shared = $this->actingAs($owner, 'sanctum')->postJson('/api/admin/media/saved-searches', [
            'name' => 'Shared failed uploads', 'filters' => ['status' => 'failed'], 'is_shared' => true,
        ])->assertCreated()->assertJsonPath('data.is_shared', true)->json('data');
        $this->actingAs($otherManager, 'sanctum')->getJson('/api/admin/media/saved-searches')
            ->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $shared['id'])
            ->assertJsonPath('data.0.owned_by_me', false)
            ->assertJsonPath('data.0.owner_name', trim($owner->first_name.' '.$owner->last_name) ?: 'Staff member');
        $this->putJson('/api/admin/media/saved-searches/'.$shared['id'].'/sharing', ['is_shared' => false])->assertForbidden();
        $this->actingAs($owner, 'sanctum')->putJson('/api/admin/media/saved-searches/'.$shared['id'].'/sharing', ['is_shared' => false])
            ->assertOk()->assertJsonPath('data.is_shared', false);
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'media.saved_search.sharing_updated', 'resource_id' => $shared['id']]);
        $this->actingAs($otherManager, 'sanctum')->getJson('/api/admin/media/saved-searches')->assertOk()->assertJsonCount(0, 'data');

        $contentManager = User::factory()->create();
        $contentManager->assignRole('content_manager');
        $this->actingAs($contentManager, 'sanctum')->postJson('/api/admin/media/saved-searches', [
            'name' => 'Unauthorized shared search', 'filters' => ['status' => 'failed'], 'is_shared' => true,
        ])->assertForbidden();

        $this->actingAs($owner, 'sanctum')->deleteJson('/api/admin/media/saved-searches/'.$shared['id'])->assertOk();
        $this->deleteJson('/api/admin/media/saved-searches/'.$savedSearch['id'])->assertOk()->assertJsonPath('data.deleted', true);
        $this->assertDatabaseMissing('admin_media_saved_searches', ['id' => $savedSearch['id']]);

        $viewer = User::factory()->create();
        $viewer->assignRole('customer_support');
        $this->actingAs($viewer, 'sanctum')->getJson('/api/admin/media/saved-searches')->assertForbidden();
    }
}
