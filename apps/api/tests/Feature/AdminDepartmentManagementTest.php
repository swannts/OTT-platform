<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\RbacFoundationSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class AdminDepartmentManagementTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RbacFoundationSeeder::class);
    }

    public function test_departments_assign_only_active_staff_and_reject_hierarchy_cycles(): void
    {
        $manager = User::factory()->create();
        $manager->assignRole('platform_admin');
        $customer = User::factory()->create();

        $rootId = $this->actingAs($manager, 'sanctum')->postJson('/api/admin/departments', [
            'name' => 'Content Operations',
            'staff_ids' => [$manager->id],
            'reason' => 'Organize the editorial operations group.',
        ])->assertCreated()->assertJsonPath('data.slug', 'content-operations')->json('data.id');
        $childId = $this->postJson('/api/admin/departments', [
            'name' => 'Editorial',
            'parent_id' => $rootId,
            'reason' => 'Create a child team for editorial work.',
        ])->assertCreated()->assertJsonPath('data.parent_id', $rootId)->json('data.id');

        $this->putJson('/api/admin/departments/'.$rootId, [
            'name' => 'Content Operations',
            'parent_id' => $childId,
            'reason' => 'Attempt a circular hierarchy.',
        ])->assertUnprocessable();
        $this->putJson('/api/admin/departments/'.$childId, [
            'name' => 'Editorial',
            'staff_ids' => [$customer->id],
            'reason' => 'Attempt to add a non-staff user.',
        ])->assertUnprocessable();

        $this->getJson('/api/admin/departments?active=1')
            ->assertOk()->assertJsonPath('meta.total', 2)->assertJsonPath('data.0.staff_count', 1);
        $this->assertDatabaseHas('admin_department_staff', ['department_id' => $rootId, 'user_id' => $manager->id]);
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'admin.department.created', 'resource_id' => $rootId]);

        $editor = User::factory()->create();
        $editor->assignRole('content_editor');
        $this->actingAs($editor, 'sanctum')->getJson('/api/admin/departments')->assertForbidden();
    }
}
