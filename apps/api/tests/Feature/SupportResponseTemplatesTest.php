<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\RbacFoundationSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SupportResponseTemplatesTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RbacFoundationSeeder::class);
    }

    public function test_support_agents_can_view_bilingual_templates_but_only_template_managers_can_change_them(): void
    {
        $manager = User::factory()->create();
        $manager->givePermissionTo(['support.templates.view', 'support.templates.manage']);
        $agent = User::factory()->create();
        $agent->assignRole('customer_support');

        $payload = [
            'title' => 'Playback troubleshooting', 'title_bn' => 'ভিডিও চালানোর সহায়তা', 'category' => 'playback',
            'body_en' => 'Please restart the app and try again.', 'body_bn' => 'অনুগ্রহ করে অ্যাপটি পুনরায় চালু করে আবার চেষ্টা করুন।',
            'is_active' => true, 'reason' => 'Add approved playback guidance.',
        ];

        $this->actingAs($manager, 'sanctum')->postJson('/api/admin/support/response-templates', $payload)
            ->assertCreated()->assertJsonPath('data.title', $payload['title'])->assertJsonPath('data.body_bn', $payload['body_bn']);
        $id = DB::table('support_response_templates')->value('id');

        $this->actingAs($agent, 'sanctum')->getJson('/api/admin/support/response-templates')
            ->assertOk()->assertJsonPath('data.0.id', $id)->assertJsonPath('data.0.title', $payload['title']);
        $this->putJson('/api/admin/support/response-templates/'.$id, $payload)
            ->assertForbidden();

        $payload['is_active'] = false;
        $payload['reason'] = 'Retire outdated playback guidance.';
        $this->actingAs($manager, 'sanctum')->putJson('/api/admin/support/response-templates/'.$id, $payload)
            ->assertOk()->assertJsonPath('data.is_active', false);
        $this->assertSame(2, DB::table('admin_audit_logs')->where('resource_type', 'support_response_template')->where('resource_id', $id)->count());
    }
}
