<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\RbacFoundationSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Modules\Page\Models\Page;
use Tests\TestCase;

class AdminCmsPagesTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RbacFoundationSeeder::class);
    }

    public function test_page_draft_requires_independent_approval_before_publication_and_is_localized(): void
    {
        $editor = User::factory()->create();
        $editor->assignRole('super-admin');
        $reviewer = User::factory()->create();
        $reviewer->assignRole('platform_admin');

        $created = $this->actingAs($editor, 'sanctum')->postJson('/api/admin/cms/pages/revisions', [
            'operation' => 'create',
            'slug' => 'privacy-policy-checkpoint',
            'name' => 'Privacy policy',
            'name_bn' => 'গোপনীয়তা নীতি',
            'description' => '<p>English privacy content.</p>',
            'description_bn' => '<p>বাংলা গোপনীয়তা বিষয়বস্তু।</p>',
            'reason' => 'Create the localized privacy policy page.',
        ])->assertCreated()->assertJsonPath('data.status', 'draft');
        $revisionId = $created->json('data.id');
        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $revisionId);

        $this->getJson('/api/v3/pages/privacy-policy-checkpoint')->assertNotFound();
        $this->actingAs($editor, 'sanctum')->postJson("/api/admin/cms/pages/revisions/{$revisionId}/submit")
            ->assertOk()->assertJsonPath('data.status', 'pending_approval');
        $this->actingAs($reviewer, 'sanctum')->getJson('/api/admin/approvals/inbox?domain=pages')
            ->assertOk()->assertJsonPath('data.0.domain', 'pages')
            ->assertJsonPath('data.0.title', 'Privacy policy')
            ->assertJsonPath('meta.counts_by_domain.pages', 1);
        $this->getJson('/api/admin/approvals/reviewers?domain=pages')->assertOk()
            ->assertJsonFragment(['id' => $reviewer->id]);
        $this->actingAs($editor, 'sanctum')->postJson("/api/admin/cms/pages/revisions/{$revisionId}/approve")->assertForbidden();

        $this->actingAs($reviewer, 'sanctum')->postJson("/api/admin/cms/pages/revisions/{$revisionId}/approve", [
            'review_note' => 'Reviewed the bilingual policy copy.',
        ])->assertOk()->assertJsonPath('data.status', 'approved');

        $this->getJson('/api/v3/pages/privacy-policy-checkpoint')
            ->assertOk()->assertJsonPath('data.name', 'Privacy policy')
            ->assertJsonPath('data.name_bn', 'গোপনীয়তা নীতি')
            ->assertJsonPath('data.description_bn', '<p>বাংলা গোপনীয়তা বিষয়বস্তু।</p>');
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'cms.page.revision.approved', 'resource_id' => (string) $revisionId]);
    }

    public function test_inactive_pages_are_not_returned_by_slug_lookup(): void
    {
        Page::query()->create(['slug' => 'inactive-policy-checkpoint', 'name' => 'Inactive policy', 'description' => '<p>Hidden</p>', 'status' => 0]);

        $this->getJson('/api/v3/pages/inactive-policy-checkpoint')->assertNotFound();
    }

    public function test_legacy_laravel_page_editor_is_disabled_to_prevent_approval_bypass(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole('super-admin');

        $this->actingAs($admin, 'web')->get('/app/pages/create')->assertStatus(410);
        $this->actingAs($admin, 'web')->post('/app/pages', [
            'name' => 'Bypass attempt',
            'description' => '<p>Direct legacy publish</p>',
        ])->assertStatus(410);
    }
}
