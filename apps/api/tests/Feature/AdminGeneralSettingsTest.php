<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\RbacFoundationSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AdminGeneralSettingsTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RbacFoundationSeeder::class);
    }

    public function test_platform_admin_updates_allowlisted_general_settings_with_audit_reason(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole('platform_admin');

        $this->actingAs($admin, 'sanctum')->putJson('/api/admin/settings/general', [
            'settings' => ['user_app_name' => 'NOOR Cinema', 'inquriy_email' => 'support@example.com'],
            'reason' => 'Update the customer-facing business contact details.',
        ])->assertOk()
            ->assertJsonPath('data.user_app_name.value', 'NOOR Cinema')
            ->assertJsonPath('data.inquriy_email.value', 'support@example.com');

        $this->assertDatabaseHas('settings', ['name' => 'user_app_name', 'datatype' => 'bussiness', 'val' => 'NOOR Cinema']);
        $audit = DB::table('admin_audit_logs')->where('action', 'settings.general.updated')->first();
        $this->assertNotNull($audit);
        $this->assertSame((string) $admin->getKey(), (string) $audit->actor_id);
        $this->assertStringContainsString('Update the customer-facing', $audit->after_values);
    }

    public function test_general_settings_endpoint_rejects_unapproved_keys_and_unauthorized_roles(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole('platform_admin');
        $this->actingAs($admin, 'sanctum')->putJson('/api/admin/settings/general', [
            'settings' => ['sslcommerz_store_password' => 'should-never-be-stored'],
            'reason' => 'Attempt to change a restricted credential.',
        ])->assertUnprocessable();

        $support = User::factory()->create();
        $support->assignRole('customer_support');
        $this->actingAs($support, 'sanctum')->getJson('/api/admin/settings/general')->assertForbidden();
    }
}
