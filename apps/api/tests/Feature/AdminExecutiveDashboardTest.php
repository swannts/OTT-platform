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

    private function subscription(User $user, bool $isTrial, $endDate): void
    {
        DB::table('subscriptions')->insert([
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
