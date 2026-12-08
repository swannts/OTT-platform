<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\RbacFoundationSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AdminCustomerManagementTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RbacFoundationSeeder::class);
    }

    public function test_customer_directory_is_permission_protected_and_excludes_staff_credentials(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole('platform_admin');
        $customer = User::factory()->create(['pin' => '4321']);
        $staff = User::factory()->create(['email' => 'portal-staff@example.test']);
        $staff->assignRole('finance_manager');

        $this->actingAs($admin, 'sanctum')->getJson('/api/admin/customers?search='.$customer->email)
            ->assertOk()->assertJsonPath('data.0.id', $customer->id)->assertJsonMissing(['password'])->assertJsonMissing(['pin' => '4321']);
        $this->getJson('/api/admin/customers?search=portal-staff@example.test')->assertOk()->assertJsonCount(0, 'data');

        $support = User::factory()->create();
        $support->assignRole('customer_support');
        $this->actingAs($support, 'sanctum')->getJson('/api/admin/customers')->assertForbidden();
    }

    public function test_customer_directory_filters_registration_subscription_and_active_device_state(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole('platform_admin');
        $expiring = User::factory()->create(['created_at' => now('UTC')->startOfDay(), 'updated_at' => now('UTC')]);
        $trial = User::factory()->create();
        $expired = User::factory()->create();
        $withoutHistory = User::factory()->create();

        DB::table('subscriptions')->insert([
            ['user_id' => $expiring->id, 'status' => 'active', 'is_trial' => false, 'start_date' => now('UTC')->subDays(20), 'end_date' => now('UTC')->addDays(4), 'created_at' => now('UTC'), 'updated_at' => now('UTC')],
            ['user_id' => $trial->id, 'status' => 'active', 'is_trial' => true, 'start_date' => now('UTC')->subDay(), 'end_date' => now('UTC')->addDays(4), 'created_at' => now('UTC'), 'updated_at' => now('UTC')],
            ['user_id' => $expired->id, 'status' => 'expired', 'is_trial' => false, 'start_date' => now('UTC')->subDays(30), 'end_date' => now('UTC')->subDays(2), 'created_at' => now('UTC'), 'updated_at' => now('UTC')],
        ]);
        DB::table('devices')->insert([
            'user_id' => $expiring->id, 'device_id' => 'customer-tv', 'device_name' => 'Living room TV',
            'platform' => 'tv', 'created_at' => now('UTC'), 'updated_at' => now('UTC'),
        ]);

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/admin/customers?'.http_build_query([
                'search' => $expiring->email,
                'registered_from' => today('UTC')->toDateString(),
                'registered_to' => today('UTC')->toDateString(),
                'subscription_lifecycle' => 'expiring_7_days',
                'device_presence' => 'registered',
            ]))->assertOk()->assertJsonPath('data.0.id', $expiring->id);

        $this->getJson('/api/admin/customers?subscription_lifecycle=trial')->assertOk()
            ->assertJsonPath('data.0.id', $trial->id);
        $this->getJson('/api/admin/customers?subscription_lifecycle=expired')->assertOk()
            ->assertJsonPath('data.0.id', $expired->id);
        $this->getJson('/api/admin/customers?subscription_lifecycle=none&device_presence=none')->assertOk()
            ->assertJsonFragment(['id' => $withoutHistory->id]);
        $this->getJson('/api/admin/customers?registered_from=2026-12-20&registered_to=2026-12-01')
            ->assertUnprocessable()->assertJsonValidationErrors('registered_to');
    }

    public function test_customer_status_change_requires_reason_and_revokes_existing_access(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole('platform_admin');
        $customer = User::factory()->create();
        $token = $customer->createToken('living-room')->accessToken;
        DB::table('devices')->insert([
            'user_id' => $customer->id, 'device_id' => 'living-room', 'device_name' => 'Living room',
            'platform' => 'tv', 'session_id' => 'php-session-id', 'sanctum_token_id' => $token->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $sessionId = (string) \Illuminate\Support\Str::uuid();
        DB::table('playback_sessions')->insert([
            'session_id' => $sessionId, 'user_id' => $customer->id, 'device_token_id' => $token->id,
            'profile_id' => 1, 'content_id' => 'content-1', 'content_type' => 'movie',
            'last_heartbeat_at' => now(), 'expires_at' => now()->addMinutes(5), 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->actingAs($admin, 'sanctum')->patchJson('/api/admin/customers/'.$customer->id.'/status', [
            'status' => 'suspended', 'reason' => 'Customer requested account suspension.',
        ])->assertOk()->assertJsonPath('data.status', 'suspended');

        $this->assertDatabaseHas('users', ['id' => $customer->id, 'status' => 0, 'is_banned' => 0]);
        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $token->id]);
        $this->assertDatabaseHas('devices', ['user_id' => $customer->id, 'sanctum_token_id' => null, 'session_id' => null]);
        $this->assertDatabaseHas('playback_sessions', ['session_id' => $sessionId]);
        $this->assertNotNull(DB::table('playback_sessions')->where('session_id', $sessionId)->value('ended_at'));
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'admin.customer.status_changed', 'resource_id' => (string) $customer->id]);
    }

    public function test_customer_360_shows_current_marketing_consents_and_forward_only_history(): void
    {
        $customer = User::factory()->create();
        $this->actingAs($customer, 'sanctum')->putJson('/api/me/marketing-consents', [
            'channel' => 'email', 'consented' => true,
        ])->assertOk();
        $this->putJson('/api/me/marketing-consents', ['channel' => 'email', 'consented' => false])->assertOk();

        $admin = User::factory()->create();
        $admin->assignRole('platform_admin');
        $this->actingAs($admin, 'sanctum')->getJson('/api/admin/customers/'.$customer->id)
            ->assertOk()
            ->assertJsonPath('data.marketing_consents.0.consented', false)
            ->assertJsonCount(2, 'data.marketing_consent_events')
            ->assertJsonPath('data.marketing_consent_events.0.consented', false)
            ->assertJsonPath('data.marketing_consent_events.1.consented', true);
    }
}
