<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Payments\PaymentFulfillmentService;
use Carbon\Carbon;
use Database\Seeders\RbacFoundationSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class SubscriptionAdjustmentsGovernanceTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RbacFoundationSeeder::class);
    }

    public function test_adjustment_requests_and_approvals_use_separate_permissions_and_create_a_scheduled_governed_entitlement(): void
    {
        $maker = User::factory()->create();
        $maker->assignRole('subscription_manager');
        $reviewer = User::factory()->create();
        $reviewer->assignRole('finance_manager');
        $customer = User::factory()->create();
        $planId = DB::table('plan')->insertGetId([
            'name' => 'Governed adjustment plan',
            'identifier' => 'adjustment-'.Str::uuid7(),
            'level' => 2,
            'status' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $qualityLimitationId = DB::table('planlimitation')->where('slug', 'max-video-quality')->value('id');
        $this->assertNotNull($qualityLimitationId);
        DB::table('planlimitation_mapping')->insert([
            'plan_id' => $planId,
            'planlimitation_id' => $qualityLimitationId,
            'limitation_slug' => 'max-video-quality',
            'limitation_value' => 1,
            'limit' => json_encode(['value' => '720']),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('subscriptions')->insert([
            'user_id' => $customer->id,
            'plan_id' => $planId,
            'name' => 'Current paid period',
            'identifier' => 'current-'.Str::uuid7(),
            'status' => 'active',
            'start_date' => now()->subDays(10),
            'end_date' => now()->addDays(5),
            'amount' => 100,
            'total_amount' => 100,
            'level' => 2,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $payload = [
            'user_id' => $customer->id,
            'plan_id' => $planId,
            'adjustment_type' => 'extension',
            'days' => 10,
            'reason' => 'Service recovery extension after an outage.',
            'idempotency_key' => (string) Str::uuid(),
        ];
        $this->actingAs($reviewer, 'sanctum')->postJson('/api/admin/subscriptions/adjustments', $payload)->assertForbidden();
        $adjustment = $this->actingAs($maker, 'sanctum')->postJson('/api/admin/subscriptions/adjustments', $payload)
            ->assertCreated()->assertJsonPath('data.status', 'pending_approval')->json('data');
        $this->actingAs($maker, 'sanctum')->postJson('/api/admin/subscriptions/adjustments/'.$adjustment['id'].'/review', [
            'decision' => 'approve', 'note' => 'Maker cannot approve own grant.',
        ])->assertForbidden();
        $this->actingAs($reviewer, 'sanctum')->getJson('/api/admin/approvals/inbox?domain=subscription_adjustments')
            ->assertOk()->assertJsonPath('meta.counts_by_domain.subscription_adjustments', 1)
            ->assertJsonPath('data.0.subject_id', $adjustment['id']);
        $this->putJson('/api/admin/approvals/subscription_adjustments/'.$adjustment['id'].'/assignment', [
            'assigned_to' => $reviewer->id,
        ])->assertOk()->assertJsonPath('data.assigned_to', $reviewer->id);
        $this->actingAs($reviewer, 'sanctum')->postJson('/api/admin/subscriptions/adjustments/'.$adjustment['id'].'/review', [
            'decision' => 'approve', 'note' => 'Approved service recovery after eligibility review.',
        ])->assertOk()->assertJsonPath('data.status', 'applied');

        $governed = DB::table('subscriptions')->where('identifier', 'governed:extension:'.$adjustment['id'])->first();
        $this->assertNotNull($governed);
        $this->assertSame('scheduled', $governed->status);
        $this->assertGreaterThan(now()->timestamp, strtotime((string) $governed->start_date));
        $this->assertDatabaseHas('governed_entitlement_periods', [
            'adjustment_id' => $adjustment['id'],
            'subscription_id' => $governed->id,
            'duration_seconds' => 10 * 86400,
        ]);
        $this->assertStringContainsString('max-video-quality', (string) $governed->plan_type);
        $this->assertStringContainsString('720', (string) $governed->plan_type);
        $this->assertDatabaseMissing('subscriptions_transactions', ['subscriptions_id' => $governed->id]);

        DB::table('subscriptions')->where('id', $governed->id)->update(['start_date' => now()->subMinute()]);
        $this->artisan('subscriptions:check')->assertExitCode(0);
        $this->assertSame('active', DB::table('subscriptions')->where('id', $governed->id)->value('status'));
        $this->assertSame(1, (int) DB::table('users')->where('id', $customer->id)->value('is_subscribe'));
    }

    public function test_paid_same_plan_renewal_shifts_future_governed_entitlements_without_overlap(): void
    {
        Carbon::setTestNow('2026-12-08 12:00:00 UTC');
        try {
            $customer = User::factory()->create();
            $planId = DB::table('plan')->insertGetId([
                'name' => 'Monthly renewal plan', 'identifier' => 'renewal-'.Str::uuid7(),
                'level' => 2, 'duration' => 'month', 'duration_value' => 1, 'price' => 100,
                'status' => 1, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $oldEnd = now()->addDays(5)->format('Y-m-d H:i:s');
            $subscriptionId = DB::table('subscriptions')->insertGetId([
                'user_id' => $customer->id, 'plan_id' => $planId, 'name' => 'Current paid period',
                'identifier' => 'renew-current-'.Str::uuid7(), 'status' => 'active',
                'start_date' => now()->subDays(25), 'end_date' => $oldEnd,
                'amount' => 100, 'total_amount' => 100, 'level' => 2,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('subscriptions_transactions')->insert([
                'subscriptions_id' => $subscriptionId, 'user_id' => $customer->id,
                'amount' => 100, 'currency_code' => 'BDT', 'payment_type' => 'sslcommerz',
                'payment_status' => 'paid', 'transaction_id' => 'prior-renewal-'.Str::uuid7(),
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $grantId = (string) Str::uuid7();
            $grantStart = Carbon::parse($oldEnd, 'UTC');
            $grantEnd = $grantStart->copy()->addDays(7);
            $grantSubscriptionId = DB::table('subscriptions')->insertGetId([
                'user_id' => $customer->id, 'plan_id' => $planId, 'name' => 'Governed extension',
                'identifier' => 'governed-extension-'.Str::uuid7(), 'status' => 'scheduled',
                'start_date' => $grantStart, 'end_date' => $grantEnd,
                'amount' => 0, 'total_amount' => 0, 'level' => 2,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('governed_entitlement_periods')->insert([
                'id' => $grantId, 'adjustment_id' => (string) Str::uuid7(),
                'user_id' => $customer->id, 'subscription_id' => $grantSubscriptionId,
                'grant_type' => 'extension', 'duration_seconds' => 7 * 86400,
                'period_start_at' => $grantStart, 'period_end_at' => $grantEnd,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $paymentId = DB::table('verified_payments')->insertGetId([
                'gateway' => 'test', 'provider_reference' => 'renewal-'.Str::uuid7(),
                'user_id' => $customer->id, 'purchase_type' => 'subscription', 'purchase_id' => $planId,
                'amount_minor' => 10000, 'currency' => 'BDT', 'created_at' => now(), 'updated_at' => now(),
            ]);

            $plan = \Modules\Subscriptions\Models\Plan::query()->findOrFail($planId);
            DB::transaction(function () use ($customer, $plan, $paymentId): void {
                app(PaymentFulfillmentService::class)->activateUserSubscription(
                    $customer->id, $plan, 100, 'sslcommerz', 'renewal-transaction-'.Str::uuid7(), null, 'BDT', $paymentId
                );
            });

            $renewedEnd = DB::table('subscriptions')->where('id', $subscriptionId)->value('end_date');
            $shiftedStart = DB::table('governed_entitlement_periods')->where('id', $grantId)->value('period_start_at');
            $shiftedEnd = DB::table('governed_entitlement_periods')->where('id', $grantId)->value('period_end_at');
            $this->assertSame($renewedEnd, $shiftedStart);
            $this->assertSame(Carbon::parse($shiftedStart, 'UTC')->addDays(7)->format('Y-m-d H:i:s'), $shiftedEnd);
            $this->assertSame($shiftedStart, DB::table('subscriptions')->where('id', $grantSubscriptionId)->value('start_date'));
            $this->assertSame($shiftedEnd, DB::table('subscriptions')->where('id', $grantSubscriptionId)->value('end_date'));
        } finally {
            Carbon::setTestNow();
        }
    }
}
