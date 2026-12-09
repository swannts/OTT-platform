<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Finance\RoyaltyService;
use Database\Seeders\RbacFoundationSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class RoyaltyRuleVersioningTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RbacFoundationSeeder::class);
    }

    public function test_new_rule_versions_are_sequential_and_superseded_versions_remain_available_for_their_historical_window(): void
    {
        $maker = User::factory()->create();
        $maker->assignRole('finance_manager');
        $reviewer = User::factory()->create();
        $reviewer->assignRole('finance_manager');
        $partnerId = (string) Str::uuid();
        DB::table('commercial_partners')->insert([
            'id' => $partnerId, 'legal_name' => 'Royalty Test Partner', 'display_name' => 'Royalty Test Partner',
            'partner_type' => 'licensor', 'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $rulePayload = [
            'partner_id' => $partnerId, 'licensing_model' => 'fixed_fee', 'fixed_fee_minor' => 15000,
            'effective_from' => '2025-01-01', 'effective_to' => null, 'currency' => 'BDT',
        ];
        $first = $this->actingAs($maker, 'sanctum')->postJson('/api/admin/finance/royalties/rules', $rulePayload)
            ->assertCreated()->assertJsonPath('data.rule_version', 1)->json('data');
        $secondPayload = [...$rulePayload, 'effective_from' => '2026-01-01'];
        $second = $this->actingAs($maker, 'sanctum')->postJson('/api/admin/finance/royalties/rules', $secondPayload)
            ->assertCreated()->assertJsonPath('data.rule_version', 2)->json('data');

        $this->actingAs($reviewer, 'sanctum')->postJson('/api/admin/finance/royalties/rules/'.$first['id'].'/approve')
            ->assertOk();
        $this->actingAs($reviewer, 'sanctum')->postJson('/api/admin/finance/royalties/rules/'.$second['id'].'/approve')
            ->assertOk();

        $this->assertDatabaseHas('royalty_rules', [
            'id' => $first['id'], 'status' => 'superseded', 'effective_to' => '2025-12-31',
        ]);

        $statement = app(RoyaltyService::class)->generateStatement($maker, $first['id'], '2025-12');
        $this->assertSame('15000', (string) $statement->calculated_royalty_minor);
        $this->expectException(\RuntimeException::class);
        app(RoyaltyService::class)->generateStatement($maker, $first['id'], '2026-01');
    }
}
