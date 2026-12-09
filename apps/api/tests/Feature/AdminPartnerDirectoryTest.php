<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\RbacFoundationSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class AdminPartnerDirectoryTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RbacFoundationSeeder::class);
    }

    public function test_partner_onboarding_requires_a_primary_contact_and_independent_approval(): void
    {
        $submitter = User::factory()->create();
        $submitter->assignRole('platform_admin');
        $reviewer = User::factory()->create();
        $reviewer->assignRole('platform_admin');

        $partnerId = $this->actingAs($submitter, 'sanctum')->postJson('/api/admin/partners', [
            'legal_name' => 'Dhaka Distribution Group Ltd',
            'partner_type' => 'distributor',
            'contacts' => [[
                'name' => 'Operations Lead', 'role_title' => 'Head of Operations',
                'email' => 'operations@example.test', 'phone' => null, 'is_primary' => true,
            ]],
            'reason' => 'Register a distribution partner for review.',
        ])->assertCreated()->assertJsonPath('data.status', 'draft')->json('data.id');
        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $partnerId);

        $this->postJson('/api/admin/partners/'.$partnerId.'/submit', ['reason' => 'Proposed for independent onboarding review.'])
            ->assertOk()->assertJsonPath('data.status', 'in_review');
        $this->actingAs($reviewer, 'sanctum')->getJson('/api/admin/approvals/inbox?domain=partners')
            ->assertOk()->assertJsonPath('data.0.domain', 'partners')->assertJsonPath('data.0.href', '/dashboard/partners');
        $this->actingAs($submitter, 'sanctum');
        $this->postJson('/api/admin/partners/'.$partnerId.'/decision', [
            'decision' => 'active', 'reason' => 'The submitting administrator cannot review this record.',
        ])->assertForbidden();

        $this->actingAs($reviewer, 'sanctum')->postJson('/api/admin/partners/'.$partnerId.'/decision', [
            'decision' => 'active', 'reason' => 'Partner identity and primary contact were reviewed.',
        ])->assertOk()->assertJsonPath('data.status', 'active')->assertJsonPath('data.contacts.0.is_primary', true);

        $this->assertDatabaseHas('commercial_partners', ['id' => $partnerId, 'status' => 'active', 'reviewed_by' => $reviewer->id]);
        $this->assertDatabaseHas('commercial_partner_contacts', ['partner_id' => $partnerId, 'email' => 'operations@example.test', 'is_primary' => 1]);
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'partner.onboarding.active', 'resource_id' => $partnerId]);

        $editor = User::factory()->create();
        $editor->assignRole('content_editor');
        $this->actingAs($editor, 'sanctum')->getJson('/api/admin/partners')->assertForbidden();
    }
}
