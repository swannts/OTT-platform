<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\RbacFoundationSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Tests\TestCase;

class AdminSecurityCaseWorkflowTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RbacFoundationSeeder::class);
    }

    public function test_case_transitions_and_investigation_notes_are_audited_and_append_only(): void
    {
        $reviewer = User::factory()->create();
        $reviewer->assignRole('platform_admin');
        $this->actingAs($reviewer, 'sanctum');

        $case = $this->postJson('/api/admin/security/governance/cases', [
            'case_type' => 'account_takeover', 'severity' => 'high',
            'summary' => 'Customer reported an unrecognized account session.',
        ])->assertCreated()->json('data');

        $this->assertTrue(Str::isUuid($case['id']));
        $this->getJson("/api/admin/security/governance/cases/{$case['id']}/events")
            ->assertOk()->assertJsonPath('data.0.event_type', 'opened')
            ->assertJsonPath('data.0.to_status', 'open');

        $this->postJson("/api/admin/security/governance/cases/{$case['id']}/resolve", [
            'status' => 'investigating', 'resolution_note' => 'Reviewing session and device evidence.',
        ])->assertOk()->assertJsonPath('data.status', 'investigating');

        $this->postJson("/api/admin/security/governance/cases/{$case['id']}/events", [
            'note' => 'Customer confirmed the new device was not authorized.',
        ])->assertCreated();

        $this->postJson("/api/admin/security/governance/cases/{$case['id']}/resolve", [
            'status' => 'resolved', 'resolution_note' => 'Revoked the reported session and verified account recovery.',
        ])->assertOk()->assertJsonPath('data.status', 'resolved');

        $events = $this->getJson("/api/admin/security/governance/cases/{$case['id']}/events")
            ->assertOk()->assertJsonCount(4, 'data');
        $events->assertJsonFragment(['event_type' => 'investigation_note']);
        $this->postJson("/api/admin/security/governance/cases/{$case['id']}/events", [
            'note' => 'A late note should not be appended to a closed investigation.',
        ])->assertStatus(409);
        $this->postJson("/api/admin/security/governance/cases/{$case['id']}/resolve", [
            'status' => 'investigating', 'resolution_note' => 'Attempt to reopen without a dedicated workflow.',
        ])->assertStatus(409);
        $this->postJson('/api/admin/security/governance/cases/'.Str::uuid7().'/resolve', [
            'status' => 'resolved', 'resolution_note' => 'Case does not exist.',
        ])->assertNotFound();
    }

    public function test_case_queue_filters_search_and_paginates_on_the_server(): void
    {
        $reviewer = User::factory()->create();
        $reviewer->assignRole('platform_admin');
        $this->actingAs($reviewer, 'sanctum');

        foreach ([
            ['fraud', 'critical', 'Repeated failed payment attempts need review.'],
            ['account_takeover', 'high', 'Customer reported an unfamiliar device.'],
            ['abuse', 'low', 'Review account abuse report from support.'],
        ] as [$caseType, $severity, $summary]) {
            $this->postJson('/api/admin/security/governance/cases', [
                'case_type' => $caseType, 'severity' => $severity, 'summary' => $summary,
            ])->assertCreated();
        }

        $this->getJson('/api/admin/security/governance/cases?status=open&severity=critical&per_page=1&page=1')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('meta.total', 1)
            ->assertJsonPath('meta.status_counts.open', 3)
            ->assertJsonPath('data.0.case_type', 'fraud');

        $this->getJson('/api/admin/security/governance/cases?search=unfamiliar%20device')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.severity', 'high');

        $this->getJson('/api/admin/security/governance/cases?per_page=101')->assertUnprocessable();
    }
}
