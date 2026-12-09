<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\RbacFoundationSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class AdminCmsFaqWorkflowTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RbacFoundationSeeder::class);
    }

    public function test_bilingual_faq_revision_requires_an_independent_review_before_publication(): void
    {
        $editor = User::factory()->create();
        $editor->assignRole('super-admin');
        $reviewer = User::factory()->create();
        $reviewer->assignRole('platform_admin');

        $revisionId = $this->actingAs($editor, 'sanctum')->postJson('/api/admin/cms/faqs/revisions', [
            'operation' => 'create',
            'question' => 'How do I update my profile?',
            'question_bn' => 'আমি কীভাবে আমার প্রোফাইল হালনাগাদ করব?',
            'answer' => '<p>Open your account settings.</p><script>alert(1)</script>',
            'answer_bn' => '<p>আপনার অ্যাকাউন্ট সেটিংস খুলুন।</p>',
            'publish_status' => true,
            'reason' => 'Add a bilingual profile support answer.',
        ])->assertCreated()->assertJsonPath('data.status', 'draft')->json('data.id');
        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $revisionId);

        $this->postJson('/api/admin/cms/faqs/revisions/'.$revisionId.'/submit')
            ->assertOk()->assertJsonPath('data.status', 'pending_approval');
        $this->actingAs($editor, 'sanctum')->postJson('/api/admin/cms/faqs/revisions/'.$revisionId.'/approve')
            ->assertForbidden();
        $this->assertDatabaseMissing('faqs', ['question' => 'How do I update my profile?']);

        $this->actingAs($reviewer, 'sanctum')->postJson('/api/admin/cms/faqs/revisions/'.$revisionId.'/approve', [
            'review_note' => 'Verified both language versions.',
        ])->assertOk()->assertJsonPath('data.status', 'published');

        $this->getJson('/api/v3/faqs', ['app-locale' => 'bn'])->assertOk()
            ->assertJsonPath('data.0.question', 'আমি কীভাবে আমার প্রোফাইল হালনাগাদ করব?')
            ->assertJsonFragment(['answer' => '<p>আপনার অ্যাকাউন্ট সেটিংস খুলুন।</p>']);
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'cms.faq.revision.approved', 'resource_id' => $revisionId]);
    }

    public function test_stale_faq_revision_cannot_overwrite_a_newer_approved_revision(): void
    {
        $editor = User::factory()->create();
        $editor->assignRole('marketing_manager');
        $reviewer = User::factory()->create();
        $reviewer->assignRole('platform_admin');

        $baseId = $this->actingAs($editor, 'sanctum')->postJson('/api/admin/cms/faqs/revisions', [
            'operation' => 'create', 'question' => 'How do I contact support?',
            'answer' => 'Contact support from your account.', 'publish_status' => true,
            'reason' => 'Create a support contact answer.',
        ])->assertCreated()->json('data.id');
        $this->postJson('/api/admin/cms/faqs/revisions/'.$baseId.'/submit')->assertOk();
        $publicId = $this->actingAs($reviewer, 'sanctum')->postJson('/api/admin/cms/faqs/revisions/'.$baseId.'/approve')->assertOk()->json('data.faq_public_id');

        $revisionA = $this->actingAs($editor, 'sanctum')->postJson('/api/admin/cms/faqs/revisions', [
            'operation' => 'update', 'faq_public_id' => $publicId, 'question' => 'How do I contact the support team?',
            'answer' => 'Use the support section in your account.', 'publish_status' => true,
            'reason' => 'Clarify the support contact instructions.',
        ])->assertCreated()->json('data.id');
        $revisionB = $this->postJson('/api/admin/cms/faqs/revisions', [
            'operation' => 'update', 'faq_public_id' => $publicId, 'question' => 'Where can I get account help?',
            'answer' => 'Open a support request from your account.', 'publish_status' => true,
            'reason' => 'Improve the account help instructions.',
        ])->assertCreated()->json('data.id');
        $this->postJson('/api/admin/cms/faqs/revisions/'.$revisionA.'/submit')->assertOk();
        $this->postJson('/api/admin/cms/faqs/revisions/'.$revisionB.'/submit')->assertOk();

        $this->actingAs($reviewer, 'sanctum')->postJson('/api/admin/cms/faqs/revisions/'.$revisionA.'/approve')->assertOk();
        $this->postJson('/api/admin/cms/faqs/revisions/'.$revisionB.'/approve')->assertStatus(409);
        $this->assertDatabaseHas('faqs', ['public_id' => $publicId, 'question' => 'How do I contact the support team?']);
    }

    public function test_published_faq_version_can_be_restored_only_as_an_independently_reviewed_draft(): void
    {
        $editor = User::factory()->create();
        $editor->assignRole('super-admin');
        $reviewer = User::factory()->create();
        $reviewer->assignRole('platform_admin');

        $originalId = $this->actingAs($editor, 'sanctum')->postJson('/api/admin/cms/faqs/revisions', [
            'operation' => 'create', 'question' => 'How do I contact support?',
            'answer' => 'Open the support section in your account.', 'publish_status' => true,
            'reason' => 'Publish the original support answer.',
        ])->assertCreated()->json('data.id');
        $this->postJson('/api/admin/cms/faqs/revisions/'.$originalId.'/submit')->assertOk();
        $publicId = $this->actingAs($reviewer, 'sanctum')->postJson('/api/admin/cms/faqs/revisions/'.$originalId.'/approve')
            ->assertOk()->json('data.faq_public_id');

        $newerId = $this->actingAs($editor, 'sanctum')->postJson('/api/admin/cms/faqs/revisions', [
            'operation' => 'update', 'faq_public_id' => $publicId,
            'question' => 'Where can I get account help?', 'answer' => 'Submit a help request from your account.',
            'publish_status' => true, 'reason' => 'Update the support instructions.',
        ])->assertCreated()->json('data.id');
        $this->postJson('/api/admin/cms/faqs/revisions/'.$newerId.'/submit')->assertOk();
        $this->actingAs($reviewer, 'sanctum')->postJson('/api/admin/cms/faqs/revisions/'.$newerId.'/approve')->assertOk();

        $restored = $this->actingAs($editor, 'sanctum')->postJson('/api/admin/cms/faqs/revisions/'.$originalId.'/restore', [
            'reason' => 'The updated instructions are no longer accurate.',
        ])->assertCreated()->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.operation', 'update')
            ->assertJsonPath('data.question', 'How do I contact support?')
            ->json('data');
        $this->assertStringContainsString($originalId, $restored['change_reason']);
        $this->assertDatabaseHas('faqs', ['public_id' => $publicId, 'question' => 'Where can I get account help?']);

        $this->postJson('/api/admin/cms/faqs/revisions/'.$restored['id'].'/submit')->assertOk();
        $this->postJson('/api/admin/cms/faqs/revisions/'.$restored['id'].'/approve')->assertForbidden();
        $this->actingAs($reviewer, 'sanctum')->postJson('/api/admin/cms/faqs/revisions/'.$restored['id'].'/approve')->assertOk();
        $this->assertDatabaseHas('faqs', ['public_id' => $publicId, 'question' => 'How do I contact support?']);
        $this->assertDatabaseHas('admin_audit_logs', [
            'action' => 'cms.faq.revision.restored_as_draft', 'resource_id' => $restored['id'],
        ]);
    }
}
