<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\RbacFoundationSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class FinanceExpenseClaimsTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RbacFoundationSeeder::class);
    }

    public function test_expense_claim_is_idempotent_and_duplicate_supplier_invoice_is_rejected(): void
    {
        $maker = User::factory()->create();
        $maker->assignRole('finance_manager');
        $idempotencyKey = (string) Str::uuid();
        $payload = $this->claimPayload($idempotencyKey);

        $first = $this->actingAs($maker, 'sanctum')->postJson('/api/admin/finance/expenses', $payload)
            ->assertCreated()->assertJsonPath('data.status', 'pending_approval')->assertJsonPath('idempotent_replay', false)->json('data');
        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $first['id']);

        $this->postJson('/api/admin/finance/expenses', $payload)->assertOk()->assertJsonPath('data.id', $first['id'])->assertJsonPath('idempotent_replay', true);
        $duplicate = $payload;
        $duplicate['idempotency_key'] = (string) Str::uuid();
        $this->postJson('/api/admin/finance/expenses', $duplicate)->assertStatus(409);
        $this->assertDatabaseCount('finance_expense_claims', 1);
        $this->assertSame(1, DB::table('admin_audit_logs')->where('action', 'finance.expense_claim.submitted')->count());
    }

    public function test_expense_claim_requires_independent_reasoned_approval_and_does_not_mark_it_paid(): void
    {
        $maker = User::factory()->create();
        $maker->assignRole('finance_manager');
        $reviewer = User::factory()->create();
        $reviewer->assignRole('finance_manager');
        $claim = $this->actingAs($maker, 'sanctum')->postJson('/api/admin/finance/expenses', $this->claimPayload((string) Str::uuid()))
            ->assertCreated()->json('data');

        $this->postJson('/api/admin/finance/expenses/'.$claim['id'].'/review', ['decision' => 'approve', 'reason' => 'Reviewed supplier invoice and evidence reference.'])
            ->assertForbidden();
        $this->actingAs($reviewer, 'sanctum')->postJson('/api/admin/finance/expenses/'.$claim['id'].'/review', [
            'decision' => 'approve', 'reason' => 'Reviewed supplier invoice and evidence reference.',
        ])->assertOk()->assertJsonPath('data.status', 'approved');
        $this->postJson('/api/admin/finance/expenses/'.$claim['id'].'/review', [
            'decision' => 'reject', 'reason' => 'This second decision must not replace the first.',
        ])->assertStatus(409);

        $this->assertDatabaseHas('finance_expense_claims', [
            'id' => $claim['id'], 'status' => 'approved', 'reviewed_by' => $reviewer->id,
            'amount_minor' => 125000, 'currency' => 'BDT',
        ]);
        $this->assertFalse(Schema::hasColumn('finance_expense_claims', 'paid_at'));
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'finance.expense_claim.approved', 'resource_id' => $claim['id']]);
    }

    public function test_expense_claim_routes_require_their_specific_permission(): void
    {
        $editor = User::factory()->create();
        $editor->assignRole('content_editor');
        $this->actingAs($editor, 'sanctum')->getJson('/api/admin/finance/expenses')->assertForbidden();
        $this->postJson('/api/admin/finance/expenses', $this->claimPayload((string) Str::uuid()))->assertForbidden();
        $this->assertDatabaseCount('finance_expense_claims', 0);
    }

    private function claimPayload(string $idempotencyKey): array
    {
        return [
            'supplier_name' => 'Dhaka Media Services', 'supplier_invoice_number' => 'INV-2026-0042',
            'category' => 'infrastructure', 'description' => 'Cloud storage invoice for November.',
            'amount_minor' => 125000, 'currency' => 'bdt', 'incurred_on' => '2026-11-30',
            'evidence_reference' => 'finance-docs/INV-2026-0042',
            'submission_reason' => 'Monthly infrastructure invoice submitted for review.',
            'idempotency_key' => $idempotencyKey,
        ];
    }
}
