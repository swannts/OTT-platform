<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\RbacFoundationSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class PrivacyRequestWorkflowTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RbacFoundationSeeder::class);
    }

    public function test_customer_request_requires_verified_email_and_only_one_active_request(): void
    {
        $customer = User::factory()->create(['email_verified_at' => null]);
        $this->actingAs($customer, 'sanctum')->postJson('/api/me/privacy-requests', ['request_type' => 'access_export'])
            ->assertUnprocessable();

        $customer->forceFill(['email_verified_at' => now()])->save();
        $id = $this->postJson('/api/me/privacy-requests', ['request_type' => 'access_export'])
            ->assertCreated()->assertJsonPath('data.status', 'received')->json('data.id');
        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $id);
        $this->postJson('/api/me/privacy-requests', ['request_type' => 'account_deletion'])->assertUnprocessable();
        $this->getJson('/api/me/privacy-requests')->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_privacy_request_requires_independent_approval_and_resolution(): void
    {
        $customer = User::factory()->create();
        $reviewer = User::factory()->create();
        $approver = User::factory()->create();
        $resolver = User::factory()->create();
        $reviewer->assignRole('super-admin');
        $approver->assignRole('platform_admin');
        $resolver->assignRole('super-admin');
        $requestId = $this->actingAs($customer, 'sanctum')->postJson('/api/me/privacy-requests', ['request_type' => 'account_deletion'])
            ->assertCreated()->json('data.id');

        $this->actingAs($reviewer, 'sanctum')->postJson("/api/admin/privacy/requests/{$requestId}/start-review")
            ->assertOk()->assertJsonPath('data.status', 'in_review');
        $this->postJson("/api/admin/privacy/requests/{$requestId}/decision", ['decision' => 'approve', 'note' => 'Identity and account scope reviewed.'])
            ->assertUnprocessable();
        $this->actingAs($approver, 'sanctum')->postJson("/api/admin/privacy/requests/{$requestId}/decision", ['decision' => 'approve', 'note' => 'Identity and account scope reviewed.'])
            ->assertOk()->assertJsonPath('data.status', 'approved');
        $this->postJson("/api/admin/privacy/requests/{$requestId}/resolve", ['summary' => 'Deletion completed through approved process.', 'evidence_reference' => 'CASE-2026-001'])
            ->assertUnprocessable();
        $this->actingAs($resolver, 'sanctum')->postJson("/api/admin/privacy/requests/{$requestId}/resolve", ['summary' => 'Deletion completed through approved process.', 'evidence_reference' => 'CASE-2026-001'])
            ->assertOk()->assertJsonPath('data.status', 'resolved');

        $this->assertDatabaseHas('admin_privacy_request_events', ['request_id' => $requestId, 'action' => 'resolved']);
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'privacy.request.resolved', 'resource_id' => $requestId]);
    }

    public function test_staff_privacy_queue_supports_type_status_exact_search_and_pagination(): void
    {
        $customer = User::factory()->create(['email' => 'privacy-search@example.test']);
        $requestId = $this->actingAs($customer, 'sanctum')->postJson('/api/me/privacy-requests', ['request_type' => 'account_deletion'])
            ->assertCreated()->json('data.id');
        $other = User::factory()->create(['email' => 'privacy-other@example.test']);
        $this->actingAs($other, 'sanctum')->postJson('/api/me/privacy-requests', ['request_type' => 'access_export'])->assertCreated();

        $staff = User::factory()->create();
        $staff->assignRole('platform_admin');
        $this->actingAs($staff, 'sanctum')->getJson('/api/admin/privacy/requests?request_type=account_deletion&status=received&search=privacy-search%40example.test&per_page=1&page=1')
            ->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('meta.per_page', 1)
            ->assertJsonPath('data.0.id', $requestId)->assertJsonPath('data.0.email', 'privacy-search@example.test');
        $this->getJson('/api/admin/privacy/requests?search='.$requestId)
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $requestId);
        $this->getJson('/api/admin/privacy/requests?search[]=bad')->assertUnprocessable();
    }
}
