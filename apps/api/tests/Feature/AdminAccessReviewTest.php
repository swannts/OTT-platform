<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\RbacFoundationSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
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

    public function test_access_review_campaign_assigns_independent_reviewers_and_tracks_completion(): void
    {
        $manager = User::factory()->create();
        $manager->assignRole('super-admin');
        $reviewer = User::factory()->create();
        $reviewer->assignRole('platform_admin');
        $subject = User::factory()->create();
        $subject->assignRole('technical_operations_admin');

        $campaign = $this->actingAs($manager, 'sanctum')->postJson('/api/admin/security/governance/access-review-campaigns', [
            'name' => 'Q4 privileged access review',
            'due_at' => now()->addDays(14)->toIso8601String(),
            'subject_staff_ids' => [$subject->id],
            'reviewer_staff_ids' => [$reviewer->id],
        ])->assertCreated()->json('data');

        $this->assertTrue(Str::isUuid($campaign['id']));
        $unauthorizedReviewer = User::factory()->create();
        $unauthorizedReviewer->assignRole('platform_admin');
        $this->actingAs($unauthorizedReviewer, 'sanctum')->postJson('/api/admin/security/governance/access-reviews', [
            'subject_staff_id' => $subject->id, 'campaign_id' => $campaign['id'],
            'decision' => 'certified', 'notes' => 'This reviewer was not assigned to the campaign item.',
        ])->assertForbidden();

        $this->actingAs($reviewer, 'sanctum')->getJson('/api/admin/security/governance/access-review-assignments')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.campaign_id', $campaign['id'])
            ->assertJsonPath('data.0.subject_staff_id', $subject->id);

        $review = $this->postJson('/api/admin/security/governance/access-reviews', [
            'subject_staff_id' => $subject->id, 'campaign_id' => $campaign['id'],
            'decision' => 'certified', 'notes' => 'Operations access is appropriate for assigned responsibilities.',
        ])->assertCreated()->json('data');

        $this->assertSame($campaign['id'], $review['campaign_id']);
        $this->assertDatabaseHas('admin_access_review_campaign_items', [
            'campaign_id' => $campaign['id'], 'subject_staff_id' => $subject->id,
            'reviewer_staff_id' => $reviewer->id, 'status' => 'completed', 'review_id' => $review['id'],
        ]);
        $this->assertDatabaseHas('admin_access_review_campaigns', ['id' => $campaign['id'], 'status' => 'completed']);
        $this->assertDatabaseHas('admin_access_review_campaign_events', [
            'campaign_id' => $campaign['id'], 'item_id' => DB::table('admin_access_review_campaign_items')->where('campaign_id', $campaign['id'])->value('id'),
            'event_type' => 'completed', 'actor_id' => $reviewer->id, 'reason' => 'Review decision: certified',
        ]);

        $this->actingAs($manager, 'sanctum')->postJson('/api/admin/security/governance/access-review-campaigns', [
            'name' => 'Invalid self-review cycle',
            'due_at' => now()->addDays(14)->toIso8601String(),
            'subject_staff_ids' => [$reviewer->id],
            'reviewer_staff_ids' => [$reviewer->id],
        ])->assertUnprocessable();
    }

    public function test_campaign_manager_can_reassign_or_waive_pending_items_with_history(): void
    {
        $manager = User::factory()->create();
        $manager->assignRole('super-admin');
        $firstReviewer = User::factory()->create();
        $firstReviewer->assignRole('platform_admin');
        $nextReviewer = User::factory()->create();
        $nextReviewer->assignRole('technical_operations_admin');
        $subject = User::factory()->create();
        $subject->assignRole('content_manager');

        $campaign = $this->actingAs($manager, 'sanctum')->postJson('/api/admin/security/governance/access-review-campaigns', [
            'name' => 'Access review reassignment test',
            'due_at' => now()->addDays(7)->toIso8601String(),
            'subject_staff_ids' => [$subject->id],
            'reviewer_staff_ids' => [$firstReviewer->id],
        ])->assertCreated()->json('data');
        $details = $this->getJson("/api/admin/security/governance/access-review-campaigns/{$campaign['id']}/items")
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonCount(1, 'events')->json();
        $itemId = $details['data'][0]['id'];

        $this->postJson("/api/admin/security/governance/access-review-campaigns/{$campaign['id']}/items/{$itemId}/reassign", [
            'reviewer_staff_id' => $nextReviewer->id,
            'reason' => 'Original reviewer transferred to another department.',
        ])->assertOk();

        $this->postJson("/api/admin/security/governance/access-review-campaigns/{$campaign['id']}/items/{$itemId}/waive", [
            'reason' => 'Subject account is being deprovisioned under HR case HR-42.',
        ])->assertOk();

        $this->assertDatabaseHas('admin_access_review_campaign_items', [
            'id' => $itemId, 'reviewer_staff_id' => $nextReviewer->id, 'status' => 'waived',
        ]);
        $this->assertDatabaseHas('admin_access_review_campaigns', ['id' => $campaign['id'], 'status' => 'completed']);
        $this->assertDatabaseHas('admin_access_review_campaign_events', [
            'item_id' => $itemId, 'event_type' => 'reassigned', 'from_reviewer_id' => $firstReviewer->id,
            'to_reviewer_id' => $nextReviewer->id, 'reason' => 'Original reviewer transferred to another department.',
        ]);
        $this->assertDatabaseHas('admin_access_review_campaign_events', [
            'item_id' => $itemId, 'event_type' => 'waived', 'reason' => 'Subject account is being deprovisioned under HR case HR-42.',
        ]);
    }
}
