<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\RbacFoundationSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class FinanceBudgetWorkflowTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RbacFoundationSeeder::class);
    }

    public function test_budget_revisions_require_independent_approval_and_keep_the_approved_version_history(): void
    {
        $maker = User::factory()->create();
        $maker->assignRole('finance_manager');
        $reviewer = User::factory()->create();
        $reviewer->assignRole('finance_manager');

        $payload = $this->budgetPayload((string) Str::uuid());
        $first = $this->actingAs($maker, 'sanctum')->postJson('/api/admin/finance/budgets', $payload)
            ->assertCreated()->assertJsonPath('data.revision', 1)->assertJsonPath('data.status', 'pending_approval')->json('data');
        $this->actingAs($maker, 'sanctum')->postJson('/api/admin/finance/budgets/'.$first['id'].'/review', [
            'decision' => 'approve', 'reason' => 'The proposer cannot approve this allocation.',
        ])->assertForbidden();
        $this->actingAs($reviewer, 'sanctum')->postJson('/api/admin/finance/budgets/'.$first['id'].'/review', [
            'decision' => 'approve', 'reason' => 'Monthly allocation reviewed against the submitted plan.',
        ])->assertOk()->assertJsonPath('data.status', 'approved');

        $nextPayload = $this->budgetPayload((string) Str::uuid());
        $nextPayload['amount_minor'] = 240000;
        $second = $this->actingAs($maker, 'sanctum')->postJson('/api/admin/finance/budgets', $nextPayload)
            ->assertCreated()->assertJsonPath('data.revision', 2)->json('data');
        $this->actingAs($reviewer, 'sanctum')->postJson('/api/admin/finance/budgets/'.$second['id'].'/review', [
            'decision' => 'approve', 'reason' => 'Revised allocation approved for this monthly period.',
        ])->assertOk()->assertJsonPath('data.status', 'approved');

        $this->assertDatabaseHas('finance_budget_versions', ['id' => $first['id'], 'status' => 'superseded', 'amount_minor' => 200000]);
        $this->assertDatabaseHas('finance_budget_versions', ['id' => $second['id'], 'status' => 'approved', 'amount_minor' => 240000]);
        $this->assertSame(1, DB::table('finance_budget_scopes')->where('period', '2026-12')->where('category', 'infrastructure')->where('currency', 'BDT')->count());
    }

    public function test_budget_submission_is_idempotent_and_revision_history_is_listed(): void
    {
        $maker = User::factory()->create();
        $maker->assignRole('finance_manager');
        $payload = $this->budgetPayload((string) Str::uuid());
        $first = $this->actingAs($maker, 'sanctum')->postJson('/api/admin/finance/budgets', $payload)
            ->assertCreated()->json('data');
        $this->postJson('/api/admin/finance/budgets', $payload)
            ->assertOk()->assertJsonPath('data.id', $first['id'])->assertJsonPath('idempotent_replay', true);
        $this->getJson('/api/admin/finance/budgets?period=2026-12')
            ->assertOk()->assertJsonPath('data.0.id', $first['id'])->assertJsonPath('data.0.amount_minor', '200000');
        $this->assertSame(1, DB::table('finance_budget_versions')->where('id', $first['id'])->count());
        $this->assertSame(1, DB::table('admin_audit_logs')->where('action', 'finance.budget_revision.submitted')->count());
    }

    private function budgetPayload(string $idempotencyKey): array
    {
        return [
            'period' => '2026-12', 'category' => 'infrastructure', 'currency' => 'bdt',
            'amount_minor' => 200000, 'submission_reason' => 'Monthly infrastructure budget proposal.',
            'idempotency_key' => $idempotencyKey,
        ];
    }
}
