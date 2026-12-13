<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\RbacFoundationSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class AdminContentWorkflowTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RbacFoundationSeeder::class);
    }

    public function test_review_queue_can_show_all_catalog_types_together(): void
    {
        $editor = User::factory()->create();
        $editor->assignRole('content_editor');
        $reviewer = User::factory()->create();
        $reviewer->assignRole('content_reviewer');
        $contentId = $this->createContent();

        $this->actingAs($editor, 'sanctum')->postJson("/api/admin/content/{$contentId}/submit")->assertCreated();

        $this->actingAs($reviewer, 'sanctum')->getJson('/api/admin/content/review-queue?content_type=all')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.content_id', $contentId)
            ->assertJsonPath('data.0.content.name', 'Reviewable film')
            ->assertJsonPath('data.0.content.type', 'movie');
    }

    public function test_submission_requires_review_and_separates_approval_from_publication(): void
    {
        $editor = User::factory()->create();
        $editor->assignRole('content_editor');
        $reviewer = User::factory()->create();
        $reviewer->assignRole('content_reviewer');
        $manager = User::factory()->create();
        $manager->assignRole('content_manager');
        $contentId = $this->createContent();

        $submitted = $this->actingAs($editor, 'sanctum')
            ->postJson("/api/admin/content/{$contentId}/submit")
            ->assertCreated()->assertJsonPath('data.status', 'in_review');
        $submissionId = $submitted->json('data.id');

        $this->actingAs($editor, 'sanctum')->getJson('/api/admin/content/review-queue')->assertForbidden();
        $this->actingAs($reviewer, 'sanctum')->getJson('/api/admin/content/review-queue')
            ->assertOk()->assertJsonPath('data.0.content_id', (string) $contentId);
        $this->approveWithAssessment($reviewer, $submissionId)
            ->assertOk()->assertJsonPath('data.status', 'approved');

        $this->assertDatabaseHas('entertainments', ['id' => $contentId, 'status' => 0]);
        $this->actingAs($reviewer, 'sanctum')->postJson("/api/admin/content/reviews/{$submissionId}/publish")
            ->assertForbidden();
        $this->actingAs($manager, 'sanctum')->postJson("/api/admin/content/reviews/{$submissionId}/publish")
            ->assertOk()->assertJsonPath('data.status', 'published');
        $this->assertDatabaseHas('entertainments', ['id' => $contentId, 'status' => 1]);
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'content.submitted']);
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'content.approved']);
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'content.published']);
    }

    public function test_publication_readiness_is_advisory_and_publish_rechecks_the_approved_snapshot(): void
    {
        $editor = User::factory()->create();
        $editor->assignRole('content_editor');
        $reviewer = User::factory()->create();
        $reviewer->assignRole('content_reviewer');
        $publisher = User::factory()->create();
        $publisher->assignRole('content_manager');
        $contentId = $this->createContent();
        $submissionId = $this->actingAs($editor, 'sanctum')->postJson("/api/admin/content/{$contentId}/submit")
            ->assertCreated()->json('data.id');

        $this->approveWithAssessment($reviewer, $submissionId)->assertOk();
        $this->actingAs($publisher, 'sanctum')->getJson("/api/admin/content/reviews/{$submissionId}/readiness")
            ->assertOk()->assertJsonPath('data.ready', true)->assertJsonPath('data.final_publish_revalidates', true);

        DB::table('entertainments')->where('id', $contentId)->update(['name' => 'Changed after preflight']);
        $this->getJson("/api/admin/content/reviews/{$submissionId}/readiness")
            ->assertOk()->assertJsonPath('data.ready', false)->assertJsonPath('data.checks.1.key', 'approved_snapshot')->assertJsonPath('data.checks.1.passed', false);
        $this->postJson("/api/admin/content/reviews/{$submissionId}/publish")->assertStatus(409);
        $this->assertDatabaseHas('entertainments', ['id' => $contentId, 'name' => 'Changed after preflight', 'status' => 0]);
    }

    public function test_reviewer_can_return_approved_submission_to_editor_and_editor_can_resubmit(): void
    {
        $editor = User::factory()->create();
        $editor->assignRole('content_editor');
        $reviewer = User::factory()->create();
        $reviewer->assignRole('content_reviewer');
        $contentId = $this->createContent();
        $submissionId = $this->actingAs($editor, 'sanctum')->postJson("/api/admin/content/{$contentId}/submit")
            ->assertCreated()->json('data.id');
        $this->approveWithAssessment($reviewer, $submissionId)->assertOk();

        $this->actingAs($reviewer, 'sanctum')->getJson('/api/admin/content/review-queue?status=approved')
            ->assertOk()->assertJsonPath('data.0.id', $submissionId);
        $this->postJson("/api/admin/content/reviews/{$submissionId}/reject", ['note' => 'Please correct the title before publishing.'])
            ->assertOk()->assertJsonPath('data.status', 'rejected');
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'content.returned_for_changes', 'resource_id' => (string) $submissionId]);

        DB::table('entertainments')->where('id', $contentId)->update(['name' => 'Corrected title']);
        $this->actingAs($editor, 'sanctum')->postJson("/api/admin/content/{$contentId}/submit")
            ->assertCreated()->assertJsonPath('data.revision', 2)->assertJsonPath('data.status', 'in_review');
    }

    public function test_approval_requires_complete_suitability_assessment(): void
    {
        $editor = User::factory()->create();
        $editor->assignRole('content_editor');
        $reviewer = User::factory()->create();
        $reviewer->assignRole('content_reviewer');
        $submissionId = $this->actingAs($editor, 'sanctum')->postJson('/api/admin/content/'.$this->createContent().'/submit')
            ->assertCreated()->json('data.id');

        $this->actingAs($reviewer, 'sanctum')->postJson("/api/admin/content/reviews/{$submissionId}/approve", [])->assertStatus(409);
        $this->approveWithAssessment($reviewer, $submissionId)->assertOk();
    }

    public function test_super_admin_can_assess_and_approve_own_submission(): void
    {
        $reviewerAuthor = User::factory()->create();
        $reviewerAuthor->assignRole('content_reviewer');
        $reviewerAuthor->assignRole('content_editor');
        $reviewerSubmissionId = $this->actingAs($reviewerAuthor, 'sanctum')
            ->postJson('/api/admin/content/'.$this->createContent().'/submit')
            ->assertCreated()
            ->json('data.id');
        $reviewerChecklist = $this->getJson("/api/admin/content/reviews/{$reviewerSubmissionId}/suitability")
            ->assertOk()
            ->json('data');
        $reviewerAnswers = collect($reviewerChecklist['criteria'])->map(fn (array $criterion): array => [
            'criterion_id' => $criterion['id'], 'level' => 'none', 'notes' => null,
        ])->all();
        $this->putJson("/api/admin/content/reviews/{$reviewerSubmissionId}/suitability", [
            'criteria_hash' => $reviewerChecklist['criteria_hash'], 'answers' => $reviewerAnswers,
        ])->assertForbidden();

        $superAdmin = User::factory()->create();
        $superAdmin->assignRole('super-admin');
        $contentId = $this->createContent();
        $submissionId = $this->actingAs($superAdmin, 'sanctum')
            ->postJson("/api/admin/content/{$contentId}/submit")
            ->assertCreated()
            ->json('data.id');

        $checklist = $this->getJson("/api/admin/content/reviews/{$submissionId}/suitability")
            ->assertOk()
            ->json('data');
        $answers = collect($checklist['criteria'])->map(fn (array $criterion): array => [
            'criterion_id' => $criterion['id'], 'level' => 'none', 'notes' => null,
        ])->all();

        $this->putJson("/api/admin/content/reviews/{$submissionId}/suitability", [
            'criteria_hash' => $checklist['criteria_hash'], 'answers' => $answers,
        ])->assertOk()->assertJsonPath('data.assessed_by', (string) $superAdmin->getKey());

        $this->postJson("/api/admin/content/reviews/{$submissionId}/approve", [])
            ->assertOk()->assertJsonPath('data.status', 'approved');

        $rejectionSubmissionId = $this->postJson('/api/admin/content/'.$this->createContent().'/submit')
            ->assertCreated()
            ->json('data.id');
        $this->postJson("/api/admin/content/reviews/{$rejectionSubmissionId}/reject", [
            'note' => 'Please revise this title before publication.',
        ])->assertOk()->assertJsonPath('data.status', 'rejected');
    }

    public function test_duplicate_title_search_is_permission_gated_and_can_exclude_the_current_record(): void
    {
        $editor = User::factory()->create();
        $editor->assignRole('content_editor');
        $contentId = $this->createContent();

        $this->actingAs($editor, 'sanctum')->getJson('/api/admin/content/duplicates?content_type=entertainment&title=Reviewable')
            ->assertOk()->assertJsonPath('data.0.id', $contentId)->assertJsonPath('data.0.name', 'Reviewable film');
        $this->actingAs($editor, 'sanctum')->getJson('/api/admin/content/duplicates?content_type=entertainment&title=Reviewable&exclude_id='.$contentId)
            ->assertOk()->assertJsonCount(0, 'data');

        $customer = User::factory()->create();
        $this->actingAs($customer, 'sanctum')->getJson('/api/admin/content/duplicates?content_type=entertainment&title=Reviewable')->assertForbidden();
    }

    public function test_suitability_configuration_change_invalidates_pending_assessment(): void
    {
        $editor = User::factory()->create();
        $editor->assignRole('content_editor');
        $reviewer = User::factory()->create();
        $reviewer->assignRole('content_reviewer');
        $manager = User::factory()->create();
        $manager->assignRole('content_manager');
        $submissionId = $this->actingAs($editor, 'sanctum')->postJson('/api/admin/content/'.$this->createContent().'/submit')
            ->assertCreated()->json('data.id');

        $checklist = $this->actingAs($reviewer, 'sanctum')->getJson("/api/admin/content/reviews/{$submissionId}/suitability")->assertOk()->json('data');
        $criterion = $checklist['criteria'][0];
        $answers = collect($checklist['criteria'])->map(fn (array $row): array => ['criterion_id' => $row['id'], 'level' => 'none'])->all();
        $this->putJson("/api/admin/content/reviews/{$submissionId}/suitability", [
            'criteria_hash' => $checklist['criteria_hash'], 'answers' => $answers,
        ])->assertOk();
        $this->actingAs($manager, 'sanctum')->putJson('/api/admin/content/suitability/criteria/'.$criterion['id'], [
            'guidance' => 'Updated guidance for current editorial review.', 'reason' => 'Clarify how reviewers record observed context.',
        ])->assertOk();

        $this->actingAs($reviewer, 'sanctum')->postJson("/api/admin/content/reviews/{$submissionId}/approve", [])->assertStatus(409);
        $this->approveWithAssessment($reviewer, $submissionId)->assertOk();
    }

    public function test_suitability_filter_accepts_boolean_query_strings_and_rejects_other_values(): void
    {
        $manager = User::factory()->create();
        $manager->assignRole('content_manager');

        $this->actingAs($manager, 'sanctum')
            ->getJson('/api/admin/content/suitability/criteria?include_disabled=true')
            ->assertOk();

        $this->getJson('/api/admin/content/suitability/criteria?include_disabled=false')
            ->assertOk();

        $this->getJson('/api/admin/content/suitability/criteria?include_disabled=maybe')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('include_disabled');
    }

    public function test_published_metadata_revision_keeps_live_content_unchanged_until_approved_publication(): void
    {
        $editor = User::factory()->create();
        $editor->assignRole('content_editor');
        $reviewer = User::factory()->create();
        $reviewer->assignRole('content_reviewer');
        $publisher = User::factory()->create();
        $publisher->assignRole('content_manager');
        $contentId = $this->createContent();

        $initialId = $this->actingAs($editor, 'sanctum')->postJson("/api/admin/content/{$contentId}/submit")
            ->assertCreated()->json('data.id');
        $this->approveWithAssessment($reviewer, $initialId)->assertOk();
        $this->actingAs($publisher, 'sanctum')->postJson("/api/admin/content/reviews/{$initialId}/publish")->assertOk();
        $this->assertDatabaseHas('entertainments', ['id' => $contentId, 'name' => 'Reviewable film', 'status' => 1]);
        $this->actingAs($editor, 'sanctum')->getJson('/api/admin/content/published-search?content_type=entertainment&search=Reviewable')
            ->assertOk()->assertJsonPath('data.0.id', $contentId)->assertJsonPath('data.0.name', 'Reviewable film');

        $this->actingAs($editor, 'sanctum')->postJson("/api/admin/content/{$contentId}/submit")
            ->assertStatus(409);
        $revision = $this->postJson("/api/admin/content/entertainment/{$contentId}/revisions", [
            'reason' => 'Correct the title and provide the Bangla description.',
            'changes' => ['name' => 'Reviewable film updated', 'description_bn' => 'বাংলা বিবরণ'],
        ])->assertCreated()->assertJsonPath('data.revision_kind', 'published_update')->json('data');

        $this->assertDatabaseHas('entertainments', ['id' => $contentId, 'name' => 'Reviewable film', 'status' => 1]);
        $this->assertSame('Reviewable film updated', $revision['proposed_changes']['name']);
        $this->actingAs($reviewer, 'sanctum')->getJson('/api/admin/content/review-queue?content_type=entertainment')
            ->assertOk()->assertJsonPath('data.0.revision_kind', 'published_update')
            ->assertJsonPath('data.0.content.name', 'Reviewable film')
            ->assertJsonPath('data.0.proposed_changes.name', 'Reviewable film updated');

        $this->actingAs($editor, 'sanctum')->postJson("/api/admin/content/reviews/{$revision['id']}/approve", [])->assertForbidden();
        $this->approveWithAssessment($reviewer, $revision['id'])->assertOk();
        $this->assertDatabaseHas('entertainments', ['id' => $contentId, 'name' => 'Reviewable film', 'status' => 1]);
        $this->actingAs($publisher, 'sanctum')->postJson("/api/admin/content/reviews/{$revision['id']}/publish")
            ->assertOk()->assertJsonPath('data.status', 'published');
        $this->assertDatabaseHas('entertainments', ['id' => $contentId, 'name' => 'Reviewable film updated', 'description_bn' => 'বাংলা বিবরণ', 'status' => 1]);
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'content.published_revision.submitted']);
    }

    public function test_published_revision_review_rejects_changed_source_content(): void
    {
        $editor = User::factory()->create();
        $editor->assignRole('content_editor');
        $reviewer = User::factory()->create();
        $reviewer->assignRole('content_reviewer');
        $publisher = User::factory()->create();
        $publisher->assignRole('content_manager');
        $contentId = $this->createContent();
        $initialId = $this->actingAs($editor, 'sanctum')->postJson("/api/admin/content/{$contentId}/submit")->assertCreated()->json('data.id');
        $this->approveWithAssessment($reviewer, $initialId)->assertOk();
        $this->actingAs($publisher, 'sanctum')->postJson("/api/admin/content/reviews/{$initialId}/publish")->assertOk();

        $revisionId = $this->actingAs($editor, 'sanctum')->postJson("/api/admin/content/entertainment/{$contentId}/revisions", [
            'reason' => 'Correct the published title after checking source records.',
            'changes' => ['name' => 'Proposed corrected title'],
        ])->assertCreated()->json('data.id');
        DB::table('entertainments')->where('id', $contentId)->update(['description' => 'Changed outside the revision workflow.']);
        $this->approveWithAssessment($reviewer, $revisionId)->assertStatus(409);
        $this->assertDatabaseHas('entertainments', ['id' => $contentId, 'name' => 'Reviewable film', 'status' => 1]);
    }

    public function test_reviewer_cannot_approve_own_submission_or_approve_changed_content(): void
    {
        $reviewer = User::factory()->create();
        $reviewer->assignRole('content_reviewer');
        $reviewer->assignRole('content_editor');
        $selfReviewContentId = $this->createContent();

        $submissionId = $this->actingAs($reviewer, 'sanctum')
            ->postJson("/api/admin/content/{$selfReviewContentId}/submit")
            ->assertCreated()->json('data.id');
        $this->postJson("/api/admin/content/reviews/{$submissionId}/approve", [])->assertForbidden();
        $this->postJson("/api/admin/content/reviews/{$submissionId}/reject", [
            'note' => 'A different reviewer must provide this decision.',
        ])->assertForbidden();

        $editor = User::factory()->create();
        $editor->assignRole('content_editor');
        $changedContentId = $this->createContent();
        $pendingId = $this->actingAs($editor, 'sanctum')->postJson("/api/admin/content/{$changedContentId}/submit")->assertCreated()->json('data.id');
        DB::table('entertainments')->where('id', $changedContentId)->update(['name' => 'Changed after submission']);
        $this->actingAs($reviewer, 'sanctum')->postJson("/api/admin/content/reviews/{$pendingId}/approve", [])->assertStatus(409);
    }

    public function test_historical_entertainment_review_remains_publishable_after_snapshot_expansion(): void
    {
        $editor = User::factory()->create();
        $editor->assignRole('content_editor');
        $reviewer = User::factory()->create();
        $reviewer->assignRole('content_reviewer');
        $publisher = User::factory()->create();
        $publisher->assignRole('content_manager');
        $contentId = $this->createContent();

        $submissionId = $this->actingAs($editor, 'sanctum')
            ->postJson("/api/admin/content/{$contentId}/submit")
            ->assertCreated()->json('data.id');

        $submission = DB::table('admin_content_review_submissions')->where('id', $submissionId)->first();
        $legacySnapshot = json_decode($submission->snapshot, true, 512, JSON_THROW_ON_ERROR);
        unset($legacySnapshot['genre_ids'], $legacySnapshot['talent_ids']);
        ksort($legacySnapshot);
        $legacyJson = json_encode($legacySnapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        DB::table('admin_content_review_submissions')->where('id', $submissionId)->update([
            'snapshot' => $legacyJson,
            'snapshot_hash' => hash('sha256', $legacyJson),
        ]);

        $this->approveWithAssessment($reviewer, $submissionId)->assertOk();
        $this->actingAs($publisher, 'sanctum')->postJson("/api/admin/content/reviews/{$submissionId}/publish")->assertOk();
        $this->assertDatabaseHas('entertainments', ['id' => $contentId, 'status' => 1]);
    }

    public function test_operational_api_requires_the_domain_permission(): void
    {
        $reviewer = User::factory()->create();
        $reviewer->assignRole('content_reviewer');
        $mediaManager = User::factory()->create();
        $mediaManager->assignRole('media_manager');

        $this->actingAs($reviewer, 'sanctum')->getJson('/api/admin/media/overview')->assertForbidden();
        $this->actingAs($mediaManager, 'sanctum')->getJson('/api/admin/media/overview')->assertOk()->assertJsonStructure(['data' => ['published_videos', 'published_catalog_items', 'pending_reviews']]);
    }

    public function test_each_operational_summary_requires_its_own_role_permission(): void
    {
        $domainRoutes = [
            'media_manager' => '/api/admin/media/overview',
            'subscription_manager' => '/api/admin/subscriptions/overview',
            'finance_manager' => '/api/admin/finance/overview',
            'marketing_manager' => '/api/admin/marketing/overview',
            'analytics_manager' => '/api/admin/analytics/overview',
            'technical_operations_admin' => '/api/admin/operations/overview',
        ];

        foreach ($domainRoutes as $role => $path) {
            $staff = User::factory()->create();
            $staff->assignRole($role);
            $this->actingAs($staff, 'sanctum')->getJson($path)->assertOk();
        }

        $reviewer = User::factory()->create();
        $reviewer->assignRole('content_reviewer');
        foreach ($domainRoutes as $path) {
            $this->actingAs($reviewer, 'sanctum')->getJson($path)->assertForbidden();
        }
    }

    public function test_attached_media_must_be_fully_packaged_before_content_publication(): void
    {
        Storage::fake('private');
        $editor = User::factory()->create();
        $editor->assignRole('content_editor');
        $reviewer = User::factory()->create();
        $reviewer->assignRole('content_reviewer');
        $publisher = User::factory()->create();
        $publisher->assignRole('content_manager');
        $contentId = $this->createContent();
        $asset = \App\Models\MediaAsset::query()->create([
            'uploaded_by' => $publisher->id, 'original_name' => 'film.mp4', 'disk' => 'private',
            'source_path' => 'media/originals/unready/source.mp4', 'mime_type' => 'video/mp4',
            'extension' => 'mp4', 'size_bytes' => 1024, 'sha256' => str_repeat('d', 64), 'status' => 'queued',
        ]);

        $this->actingAs($publisher, 'sanctum')->putJson("/api/admin/media/assets/{$asset->id}/content", ['content_id' => $contentId])->assertOk();
        $submissionId = $this->actingAs($editor, 'sanctum')->postJson("/api/admin/content/{$contentId}/submit")->assertCreated()->json('data.id');
        $this->approveWithAssessment($reviewer, $submissionId)->assertOk();
        $this->actingAs($publisher, 'sanctum')->postJson("/api/admin/content/reviews/{$submissionId}/publish")->assertStatus(409);

        $asset->update([
            'status' => 'ready', 'rendition_path' => 'media/renditions/'.$asset->id.'/1',
            'metadata' => ['Format' => ['duration' => '10'], 'Streams' => [['codec_type' => 'video', 'width' => 640, 'height' => 360]]],
        ]);
        Storage::disk('private')->put($asset->source_path, 'source');
        foreach (['master.m3u8', 'manifest.mpd', 'poster.jpg'] as $file) {
            Storage::disk('private')->put($asset->rendition_path.'/'.$file, 'ready');
        }
        $this->postJson("/api/admin/content/reviews/{$submissionId}/publish")->assertOk();
    }

    private function createContent(): string
    {
        $id = (string) Str::uuid();
        DB::table('entertainments')->insert([
            'id' => $id,
            'name' => 'Reviewable film', 'type' => 'movie', 'poster_url' => 'https://example.test/poster.jpg',
            'status' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
        return $id;
    }

    private function approveWithAssessment(User $reviewer, int $submissionId): \Illuminate\Testing\TestResponse
    {
        $this->actingAs($reviewer, 'sanctum');
        $checklist = $this->getJson("/api/admin/content/reviews/{$submissionId}/suitability")->assertOk()->json('data');
        $answers = collect($checklist['criteria'])->map(fn (array $criterion): array => [
            'criterion_id' => $criterion['id'], 'level' => 'none', 'notes' => null,
        ])->all();
        $this->putJson("/api/admin/content/reviews/{$submissionId}/suitability", [
            'criteria_hash' => $checklist['criteria_hash'], 'answers' => $answers,
        ])->assertOk();

        return $this->postJson("/api/admin/content/reviews/{$submissionId}/approve", []);
    }
}
