<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\RbacFoundationSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Tests\TestCase;

class AdminAccessReviewTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RbacFoundationSeeder::class);
    }

    public function test_reviewer_can_inspect_and_certify_another_active_staff_access_snapshot(): void
    {
        $reviewer = User::factory()->create();
        $reviewer->assignRole('platform_admin');
        $subject = User::factory()->create();
        $subject->assignRole('technical_operations_admin');

        $this->actingAs($reviewer, 'sanctum')->getJson('/api/admin/security/governance/access-review-subjects')
            ->assertOk()->assertJsonPath('data.0.staff_id', $subject->id)
            ->assertJsonFragment(['name' => 'technical_operations_admin'])
            ->assertJsonFragment(['name' => 'operations.incidents.manage']);
        $this->getJson('/api/admin/security/governance/access-review-subjects?search='.$reviewer->email)
            ->assertOk()->assertJsonCount(0, 'data');

        $this->postJson('/api/admin/security/governance/access-reviews', [
            'subject_staff_id' => $reviewer->id, 'decision' => 'certified',
            'notes' => 'Self-review must be rejected by the service.',
        ])->assertForbidden();

        $review = $this->postJson('/api/admin/security/governance/access-reviews', [
            'subject_staff_id' => $subject->id, 'decision' => 'revoke_required',
            'notes' => 'Confirm the assigned operations permissions remain necessary.',
        ])->assertCreated()->json('data');

        $snapshot = json_decode((string) $review['access_snapshot'], true, flags: JSON_THROW_ON_ERROR);
        $normalize = function (array $value) use (&$normalize): array {
            foreach ($value as $key => $item) if (is_array($item)) $value[$key] = $normalize($item);
            if (! array_is_list($value)) ksort($value);
            return $value;
        };
        $this->assertTrue(Str::isUuid($review['id']));
        $this->assertSame(hash('sha256', json_encode($normalize($snapshot), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)), $review['snapshot_hash']);
        $this->assertSame(['technical_operations_admin'], array_column($snapshot['roles'], 'name'));
        $this->assertContains('operations.incidents.manage', $snapshot['effective_permissions']);
        $this->assertArrayHasKey('temporary_permissions', $snapshot);
        $this->assertArrayHasKey('approval_delegations', $snapshot);
        $this->assertArrayHasKey('mfa', $snapshot);
        $this->assertArrayHasKey('privileged_sessions', $snapshot);
        $this->assertDatabaseHas('admin_audit_logs', [
            'action' => 'security.access_review.recorded', 'resource_id' => $review['id'],
        ]);
    }

    public function test_access_review_subjects_are_permission_gated(): void
    {
        $reviewer = User::factory()->create();
        $reviewer->assignRole('content_reviewer');

        $this->actingAs($reviewer, 'sanctum')->getJson('/api/admin/security/governance/access-review-subjects')->assertForbidden();
    }
}
