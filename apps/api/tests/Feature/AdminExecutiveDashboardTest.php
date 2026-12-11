<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\RbacFoundationSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class AdminExecutiveDashboardTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RbacFoundationSeeder::class);
    }

    public function test_dashboard_counts_current_non_trial_and_trial_subscribers_from_subscription_records(): void
    {
        $operator = User::factory()->create();
        $operator->givePermissionTo('admin.access');
        $operator->givePermissionTo('admin.dashboard.view');
        $operator->givePermissionTo('subscriptions.view');
        $paidAccount = User::factory()->create(['user_type' => 'user', 'is_subscribe' => 0]);
        $trialAccount = User::factory()->create(['user_type' => 'user']);
        $staleFlagAccount = User::factory()->create(['user_type' => 'user', 'is_subscribe' => 1]);
        $inactiveAccount = User::factory()->create(['user_type' => 'user', 'status' => 0]);

        $this->subscription($paidAccount, false, now()->addMonth());
        $this->subscription($paidAccount, false, now()->addMonths(2));
        $this->subscription($trialAccount, true, now()->addDays(3));
        $this->subscription($staleFlagAccount, false, now()->subDay());
        $this->subscription($inactiveAccount, false, now()->addMonth());

        DB::table('entertainments')->insert([
            ['id' => (string) Str::uuid7(), 'name' => 'Legacy series type', 'type' => 'tvshow', 'status' => 1, 'created_at' => now(), 'updated_at' => now()],
            ['id' => (string) Str::uuid7(), 'name' => 'Imported series type', 'type' => 'tv_show', 'status' => 1, 'created_at' => now(), 'updated_at' => now()],
        ]);

        $this->actingAs($operator, 'sanctum')->getJson('/api/admin/dashboard')
            ->assertOk()
            ->assertJsonPath('subscribers', 1)
            ->assertJsonPath('trialSubscribers', 1)
            ->assertJsonPath('series', 2);

        $this->getJson('/api/admin/subscriptions/overview')
            ->assertOk()
            ->assertJsonPath('data.active_subscriptions', 3)
            ->assertJsonPath('data.subscribed_accounts', 1)
            ->assertJsonPath('data.trial_subscribers', 1);
    }

    public function test_executive_new_paid_subscriber_metric_excludes_free_grants_and_paid_renewals(): void
    {
        $operator = User::factory()->create();
        $operator->givePermissionTo('admin.access');
        $operator->givePermissionTo('analytics.revenue.view');
        $freeGrantCustomer = User::factory()->create(['user_type' => 'user']);
        $renewingCustomer = User::factory()->create(['user_type' => 'user']);
        $newPayingCustomer = User::factory()->create(['user_type' => 'user']);
        $periodStart = now('UTC')->startOfMonth();

        // A non-trial zero-payment entitlement is not a new paid subscriber.
        $this->subscription($freeGrantCustomer, false, now()->addDays(5));
        $renewalSubscriptionId = $this->subscription($renewingCustomer, false, now()->addDays(5));
        $newSubscriptionId = $this->subscription($newPayingCustomer, false, now()->addDays(5));
        DB::table('subscriptions_transactions')->insert([
            ['subscriptions_id' => $renewalSubscriptionId, 'user_id' => $renewingCustomer->id, 'amount' => 100, 'currency_code' => 'BDT', 'payment_type' => 'sslcommerz', 'payment_status' => 'paid', 'transaction_id' => 'prior-paid-'.Str::uuid7(), 'created_at' => $periodStart->copy()->subMonth(), 'updated_at' => now()],
            ['subscriptions_id' => $renewalSubscriptionId, 'user_id' => $renewingCustomer->id, 'amount' => 100, 'currency_code' => 'BDT', 'payment_type' => 'sslcommerz', 'payment_status' => 'paid', 'transaction_id' => 'renewal-paid-'.Str::uuid7(), 'created_at' => $periodStart->copy()->addDay(), 'updated_at' => now()],
            ['subscriptions_id' => $newSubscriptionId, 'user_id' => $newPayingCustomer->id, 'amount' => 100, 'currency_code' => 'BDT', 'payment_type' => 'sslcommerz', 'payment_status' => 'paid', 'transaction_id' => 'new-paid-'.Str::uuid7(), 'created_at' => $periodStart->copy()->addDay(), 'updated_at' => now()],
        ]);

        $this->actingAs($operator, 'sanctum')->getJson('/api/admin/executive/overview?period='.$periodStart->format('Y-m'))
            ->assertOk()
            ->assertJsonPath('data.unit_economics.new_paid_subscribers', 1);
    }

    public function test_executive_dashboard_rejects_invalid_month_period(): void
    {
        $operator = User::factory()->create();
        $operator->givePermissionTo('admin.access');
        $operator->givePermissionTo('analytics.revenue.view');

        $this->actingAs($operator, 'sanctum')->getJson('/api/admin/executive/overview?period=2026-13')
            ->assertUnprocessable();
    }

    public function test_executive_overview_exposes_authoritative_customer_lifecycle_counts(): void
    {
        $operator = User::factory()->create(['user_type' => 'admin']);
        $operator->givePermissionTo('admin.access');
        $operator->givePermissionTo('analytics.revenue.view');
        $paidCustomer = User::factory()->create(['user_type' => 'user']);
        $trialCustomer = User::factory()->create(['user_type' => 'user']);
        $expiredCustomer = User::factory()->create(['user_type' => 'user']);
        $this->subscription($paidCustomer, false, now()->addDays(5));
        $this->subscription($trialCustomer, true, now()->addDays(5));
        $this->subscription($expiredCustomer, false, now()->subDay());

        $this->actingAs($operator, 'sanctum')->getJson('/api/admin/executive/overview')
            ->assertOk()
            ->assertJsonPath('data.customer_metrics.registered_customers', 3)
            ->assertJsonPath('data.customer_metrics.new_customers_in_period', 3)
            ->assertJsonPath('data.customer_metrics.active_paid_subscribers', 1)
            ->assertJsonPath('data.customer_metrics.trial_subscribers', 1)
            ->assertJsonPath('data.customer_metrics.expired_paid_subscribers', 1);
    }

    private function subscription(User $user, bool $isTrial, $endDate): int
    {
        return DB::table('subscriptions')->insertGetId([
            'user_id' => $user->id,
            'status' => 'active',
            'is_trial' => $isTrial,
            'start_date' => now()->subDay(),
            'end_date' => $endDate,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
