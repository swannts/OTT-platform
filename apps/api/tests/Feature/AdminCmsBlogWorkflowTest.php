<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\RbacFoundationSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AdminCmsBlogWorkflowTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RbacFoundationSeeder::class);
    }

    public function test_bilingual_blog_publication_requires_independent_review_and_rejects_stale_edits(): void
    {
        $editor = User::factory()->create();
        $editor->assignRole('marketing_manager');
        $reviewer = User::factory()->create();
        $reviewer->assignRole('platform_admin');
        $slug = 'cms-test-'.Str::lower(Str::random(10));
        $payload = [
            'title' => 'Stories of mercy', 'title_bn' => 'দয়ার গল্প', 'slug' => $slug,
            'summary' => 'An editorial summary.', 'summary_bn' => 'একটি সম্পাদকীয় সারাংশ।',
            'content' => '<p>Mercy matters.</p><script>alert(1)</script>',
            'content_bn' => '<p>দয়া গুরুত্বপূর্ণ।</p>', 'category' => 'Reflection', 'category_bn' => 'প্রতিফলন',
            'tags' => ['mercy', 'family'], 'tags_bn' => ['দয়া', 'পরিবার'],
            'author_name' => 'NOOR Editorial', 'reading_time' => 4, 'is_featured' => true,
            'publish_status' => true, 'reason' => 'Create a bilingual editorial article.',
        ];

        $revisionId = $this->actingAs($editor, 'sanctum')->postJson('/api/admin/cms/blogs/revisions', [
            ...$payload, 'operation' => 'create',
        ])->assertCreated()->assertJsonPath('data.status', 'draft')->json('data.id');
        $this->getJson('/api/v3/blogs/'.$slug)->assertNotFound();
        $this->postJson('/api/admin/cms/blogs/revisions/'.$revisionId.'/submit')->assertOk()
            ->assertJsonPath('data.status', 'pending_approval');
        $this->actingAs($reviewer, 'sanctum')->getJson('/api/admin/approvals/inbox?domain=blogs')->assertOk()
            ->assertJsonPath('data.0.id', 'blogs:'.$revisionId)
            ->assertJsonPath('data.0.title', 'Stories of mercy')
            ->assertJsonPath('data.0.href', '/dashboard/cms/blogs');
        $this->actingAs($editor, 'sanctum')->postJson('/api/admin/cms/blogs/revisions/'.$revisionId.'/approve')->assertForbidden();
        $this->actingAs($reviewer, 'sanctum')->postJson('/api/admin/cms/blogs/revisions/'.$revisionId.'/approve', [
            'review_note' => 'Reviewed English and Bangla article copy.',
        ])->assertOk()->assertJsonPath('data.status', 'published');
        $this->assertDatabaseHas('blogs', ['slug' => $slug, 'status' => 1, 'title_bn' => 'দয়ার গল্প']);
        $this->assertStringNotContainsString('script', (string) DB::table('blogs')->where('slug', $slug)->value('content'));
        $this->getJson('/api/v3/blogs/'.$slug, ['app-locale' => 'bn'])->assertOk()
            ->assertJsonPath('data.post.title', 'দয়ার গল্প')
            ->assertJsonPath('data.post.content', '<p>দয়া গুরুত্বপূর্ণ।</p>');

        $firstEdit = $this->actingAs($editor, 'sanctum')->postJson('/api/admin/cms/blogs/revisions', [
            ...$payload, 'operation' => 'update', 'blog_slug' => $slug,
            'title' => 'Stories of compassion', 'reason' => 'Clarify the article title.',
        ])->assertCreated()->json('data.id');
        $staleEdit = $this->postJson('/api/admin/cms/blogs/revisions', [
            ...$payload, 'operation' => 'update', 'blog_slug' => $slug,
            'title' => 'The meaning of mercy', 'reason' => 'Revise the article title.',
        ])->assertCreated()->json('data.id');
        $this->postJson('/api/admin/cms/blogs/revisions/'.$firstEdit.'/submit')->assertOk();
        $this->postJson('/api/admin/cms/blogs/revisions/'.$staleEdit.'/submit')->assertOk();
        $this->actingAs($reviewer, 'sanctum')->postJson('/api/admin/cms/blogs/revisions/'.$firstEdit.'/approve')->assertOk();
        $this->postJson('/api/admin/cms/blogs/revisions/'.$staleEdit.'/approve')->assertStatus(409);
        $this->assertDatabaseHas('blogs', ['slug' => $slug, 'title' => 'Stories of compassion']);
    }
}
