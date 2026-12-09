<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\RbacFoundationSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class ContentAcquisitionWorkflowTest extends TestCase
{
    use DatabaseTransactions;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RbacFoundationSeeder::class);
        $this->manager = User::factory()->create(['status' => 1, 'is_banned' => 0]);
        $this->manager->assignRole('content_manager');
        $this->actingAs($this->manager, 'sanctum');
    }

    public function test_acquisition_is_audited_and_only_approved_for_negotiation_by_an_independent_reviewer(): void
    {
        $licensorId = $this->postJson('/api/admin/content-acquisitions/licensors', [
            'legal_name' => 'Noor Distribution House',
            'display_name' => 'Noor Distribution',
            'primary_contact_email' => 'rights@example.test',
        ])->assertCreated()->json('data.id');
        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $licensorId);

        $opportunityId = $this->postJson('/api/admin/content-acquisitions/opportunities', [
            'licensor_id' => $licensorId,
            'content_type' => 'documentary',
            'content_title' => 'Stories of the Delta',
            'content_title_bn' => 'বদ্বীপের গল্প',
            'proposal_rationale' => 'This documentary fills a verified gap in the current regional catalog.',
            'territory_codes' => [],
        ])->assertCreated()->assertJsonPath('data.stage', 'draft')->json('data.id');

        $this->postJson("/api/admin/content-acquisitions/opportunities/{$opportunityId}/submit")
            ->assertOk()->assertJsonPath('data.stage', 'in_review');
        $this->manager->givePermissionTo('licensing.acquisition.approve');
        $this->postJson("/api/admin/content-acquisitions/opportunities/{$opportunityId}/decision", [
            'decision' => 'approved_to_negotiate',
            'reason' => 'Proceed to commercial negotiation with the rights holder.',
        ])->assertForbidden();

        $reviewer = User::factory()->create(['status' => 1, 'is_banned' => 0]);
        $reviewer->assignRole('content_reviewer');
        $this->actingAs($reviewer, 'sanctum')->postJson("/api/admin/content-acquisitions/opportunities/{$opportunityId}/decision", [
            'decision' => 'approved_to_negotiate',
            'reason' => 'Proceed to commercial negotiation with the rights holder.',
        ])->assertOk()->assertJsonPath('data.stage', 'approved_to_negotiate');

        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'content_acquisition.opportunity.approved_to_negotiate', 'resource_id' => $opportunityId]);
    }

    public function test_inactive_licensors_cannot_be_used_for_new_opportunities(): void
    {
        $licensorId = $this->postJson('/api/admin/content-acquisitions/licensors', ['legal_name' => 'Inactive Supplier'])
            ->assertCreated()->json('data.id');
        $this->putJson("/api/admin/content-acquisitions/licensors/{$licensorId}", [
            'legal_name' => 'Inactive Supplier', 'status' => 'inactive',
        ])->assertUnprocessable()->assertJsonValidationErrors('status_reason');
        $this->putJson("/api/admin/content-acquisitions/licensors/{$licensorId}", [
            'legal_name' => 'Inactive Supplier', 'status' => 'inactive', 'status_reason' => 'The supplier contact is no longer active.',
        ])->assertOk();

        $this->postJson('/api/admin/content-acquisitions/opportunities', [
            'licensor_id' => $licensorId, 'content_type' => 'movie', 'content_title' => 'Unavailable offer',
            'proposal_rationale' => 'The offer requires an unavailable supplier account.',
        ])->assertUnprocessable();
    }

    public function test_negotiation_history_is_append_only_audited_and_only_available_after_independent_approval(): void
    {
        $licensorId = $this->postJson('/api/admin/content-acquisitions/licensors', ['legal_name' => 'Negotiation House'])
            ->assertCreated()->json('data.id');
        $opportunityId = $this->postJson('/api/admin/content-acquisitions/opportunities', [
            'licensor_id' => $licensorId,
            'content_type' => 'movie',
            'content_title' => 'A Quiet River',
            'proposal_rationale' => 'Review this title for a missing local audience segment.',
        ])->assertCreated()->json('data.id');

        $this->postJson("/api/admin/content-acquisitions/opportunities/{$opportunityId}/negotiations", [
            'idempotency_key' => '018f6f50-2df8-7c92-8a51-3b39c8dd42b2',
            'contact_method' => 'email', 'summary' => 'Initial rights contact was made with the licensor.',
        ])->assertStatus(409);

        $this->postJson("/api/admin/content-acquisitions/opportunities/{$opportunityId}/submit")->assertOk();
        $reviewer = User::factory()->create(['status' => 1, 'is_banned' => 0]);
        $reviewer->assignRole('content_reviewer');
        $this->actingAs($reviewer, 'sanctum')->postJson("/api/admin/content-acquisitions/opportunities/{$opportunityId}/decision", [
            'decision' => 'approved_to_negotiate', 'reason' => 'Proceed to discuss a possible license with the supplier.',
        ])->assertOk();

        $this->actingAs($this->manager, 'sanctum')->postJson("/api/admin/content-acquisitions/opportunities/{$opportunityId}/negotiations", [
            'idempotency_key' => '018f6f50-2df8-7c92-8a51-3b39c8dd42b1',
            'contact_method' => 'meeting',
            'summary' => 'Discussed delivery materials and requested a rights summary.',
            'follow_up' => 'Ask the licensor to send the requested materials.',
            'create_follow_up_task' => true,
        ])->assertCreated()->assertJsonPath('data.contact_method', 'meeting');

        $history = $this->getJson("/api/admin/content-acquisitions/opportunities/{$opportunityId}/negotiations")
            ->assertOk()->assertJsonPath('data.0.summary', 'Discussed delivery materials and requested a rights summary.');
        $taskId = $history->json('data.0.follow_up_task_id');
        $this->assertIsString($taskId);
        $this->assertDatabaseHas('admin_tasks', ['id' => $taskId]);
        $this->actingAs($reviewer, 'sanctum')->getJson("/api/admin/content-acquisitions/opportunities/{$opportunityId}/negotiations")
            ->assertOk()->assertJsonPath('data.0.follow_up_task_id', null);
        $this->actingAs($this->manager, 'sanctum');
        $this->postJson("/api/admin/content-acquisitions/opportunities/{$opportunityId}/negotiations", [
            'idempotency_key' => '018f6f50-2df8-7c92-8a51-3b39c8dd42b1',
            'contact_method' => 'meeting',
            'summary' => 'Discussed delivery materials and requested a rights summary.',
            'follow_up' => 'Ask the licensor to send the requested materials.',
            'create_follow_up_task' => true,
        ])->assertOk()->assertJsonPath('data.id', $history->json('data.0.id'));
        $this->postJson("/api/admin/content-acquisitions/opportunities/{$opportunityId}/negotiations", [
            'idempotency_key' => '018f6f50-2df8-7c92-8a51-3b39c8dd42b1',
            'contact_method' => 'meeting',
            'summary' => 'A different summary submitted with the same key.',
            'follow_up' => 'Ask the licensor to send the requested materials.',
            'create_follow_up_task' => true,
        ])->assertStatus(409);
        $this->assertDatabaseCount('content_acquisition_negotiation_logs', 1);
        $this->assertDatabaseCount('admin_tasks', 1);
        $this->assertDatabaseHas('admin_audit_logs', [
            'action' => 'content_acquisition.negotiation.recorded', 'resource_id' => $opportunityId,
        ]);
    }
}
