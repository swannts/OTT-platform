<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\RbacFoundationSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AdminNotificationTemplateTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RbacFoundationSeeder::class);
    }

    public function test_marketing_manager_can_update_audited_bilingual_template_content_and_channels(): void
    {
        $manager = User::factory()->create();
        $manager->assignRole('marketing_manager');
        $templateId = DB::table('notification_templates')->insertGetId([
            'name' => 'Renewal notice', 'label' => 'Subscription renewal', 'type' => 'subscription_renewal',
            'status' => 1, 'channels' => json_encode(['IS_MAIL' => true, 'PUSH_NOTIFICATION' => false]),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('notification_template_content_mapping')->insert([
            'template_id' => $templateId, 'language' => 'en', 'user_type' => 'user',
            'subject' => 'Renewal notice', 'template_detail' => 'Your plan renewed.',
            'notification_subject' => 'Plan renewed', 'notification_template_detail' => 'Your plan renewed.',
            'notification_message' => 'Your plan renewed.', 'status' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->actingAs($manager, 'sanctum')->putJson("/api/admin/notification-templates/{$templateId}", [
            'status' => true,
            'channels' => ['IS_MAIL' => true, 'PUSH_NOTIFICATION' => true],
            'language' => 'bn', 'user_type' => 'user',
            'mapping' => ['subject' => 'সাবস্ক্রিপশন নবায়ন', 'notification_subject' => 'নবায়ন হয়েছে', 'notification_message' => 'আপনার পরিকল্পনা নবায়ন হয়েছে।'],
            'reason' => 'Correct the Bengali renewal copy and enable push delivery.',
        ])->assertOk()->assertJsonPath('data.id', $templateId);

        $this->assertDatabaseHas('notification_template_content_mapping', [
            'template_id' => $templateId, 'language' => 'bn', 'user_type' => 'user', 'subject' => 'সাবস্ক্রিপশন নবায়ন',
        ]);
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'notification.template.updated', 'resource_id' => (string) $templateId]);

        $support = User::factory()->create();
        $support->assignRole('customer_support');
        $this->actingAs($support, 'sanctum')->getJson('/api/admin/notification-templates')->assertForbidden();
    }
}
