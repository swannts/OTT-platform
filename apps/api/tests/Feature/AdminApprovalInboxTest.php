<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\RbacFoundationSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AdminApprovalInboxTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RbacFoundationSeeder::class);
    }

    public function test_inbox_aggregates_authorized_pending_content_and_hides_other_queues(): void
    {
        $reviewer = User::factory()->create();
        $reviewer->assignRole('content_reviewer');
        $editor = User::factory()->create();
        $editor->assignRole('content_editor');
        $mediaManager = User::factory()->create();
        $mediaManager->assignRole('media_manager');

        $submissionId = DB::table('admin_content_review_submissions')->insertGetId([
            'content_type' => 'entertainment',
            'content_id' => 'missing-linked-record',
            'revision' => 2,
            'status' => 'in_review',
            'submitted_by' => $editor->id,
            'snapshot' => json_encode(['name' => 'Pending title'], JSON_THROW_ON_ERROR),
            'snapshot_hash' => str_repeat('a', 64),
            'submitted_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $replacementId = DB::table('media_replacement_requests')->insertGetId([
            'content_type' => 'entertainment',
            'content_id' => 'media-target',
            'proposed_media_asset_id' => 1,
            'status' => 'pending',
            'requested_by' => $editor->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $qualityAssetId = DB::table('media_assets')->insertGetId([
            'uploaded_by' => $editor->id,
            'original_name' => 'episode-master.mp4',
            'display_name' => 'Episode master',
            'category' => 'video',
            'disk' => 'private',
            'source_path' => 'quality/episode-master.mp4',
            'mime_type' => 'video/mp4',
            'extension' => 'mp4',
            'size_bytes' => 1024,
            'sha256' => str_repeat('c', 64),
            'status' => 'ready',
            'quality_status' => 'awaiting_manual_review',
            'ready_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $reviewerOwnedQualityAssetId = DB::table('media_assets')->insertGetId([
            'uploaded_by' => $mediaManager->id,
            'original_name' => 'own-master.mp4',
            'display_name' => 'Own upload',
            'category' => 'video',
            'disk' => 'private',
            'source_path' => 'quality/own-master.mp4',
            'mime_type' => 'video/mp4',
            'extension' => 'mp4',
            'size_bytes' => 1024,
            'sha256' => str_repeat('d', 64),
            'status' => 'ready',
            'quality_status' => 'awaiting_manual_review',
            'ready_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('media_assets')->insert([
            'uploaded_by' => $editor->id,
            'original_name' => 'deleted-master.mp4',
            'disk' => 'private',
            'source_path' => 'quality/deleted-master.mp4',
            'mime_type' => 'video/mp4',
            'extension' => 'mp4',
            'size_bytes' => 1024,
            'sha256' => str_repeat('e', 64),
            'status' => 'ready',
            'quality_status' => 'awaiting_manual_review',
            'ready_at' => now(),
            'deleted_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('admin_content_review_submissions')->insert([
            'content_type' => 'entertainment',
            'content_id' => 'reviewer-own-record',
            'revision' => 1,
            'status' => 'in_review',
            'submitted_by' => $reviewer->id,
            'snapshot' => json_encode(['name' => 'Own submission'], JSON_THROW_ON_ERROR),
            'snapshot_hash' => str_repeat('b', 64),
            'submitted_at' => now()->subMinute(),
            'created_at' => now()->subMinute(),
            'updated_at' => now()->subMinute(),
        ]);

        $this->actingAs($reviewer, 'sanctum')->getJson('/api/admin/approvals/inbox')
            ->assertOk()
            ->assertJsonPath('data.0.id', 'content:'.$submissionId)
            ->assertJsonPath('data.0.title', 'Pending title')
            ->assertJsonPath('data.0.href', '/dashboard/content/review')
            ->assertJsonPath('meta.counts_by_domain.content', 1);

        $this->actingAs($mediaManager, 'sanctum')->getJson('/api/admin/approvals/inbox?domain=media')
            ->assertOk()
            ->assertJsonPath('data.0.id', 'media:'.$replacementId)
            ->assertJsonPath('data.0.href', '/dashboard/media?section=replacements');
        $this->getJson('/api/admin/media/replacement-requests')->assertOk();
        $this->getJson('/api/admin/approvals/inbox?domain=media_quality')
            ->assertOk()
            ->assertJsonPath('data.0.id', 'media_quality:'.$qualityAssetId)
            ->assertJsonPath('data.0.title', 'Episode master')
            ->assertJsonPath('data.0.href', '/dashboard/media?section=quality')
            ->assertJsonPath('meta.counts_by_domain.media_quality', 1)
            ->assertJsonMissing(['id' => 'media_quality:'.$reviewerOwnedQualityAssetId]);

        $this->actingAs($editor, 'sanctum')->getJson('/api/admin/approvals/inbox')
            ->assertOk()->assertJsonPath('data', [])->assertJsonPath('meta.total', 0);
        $this->actingAs($editor, 'sanctum')->getJson('/api/admin/approvals/inbox?domain=content')->assertForbidden();
        $this->getJson('/api/admin/approvals/inbox?domain=media_quality')->assertForbidden();
    }

    public function test_inbox_includes_privacy_decisions_without_exposing_customer_identity(): void
    {
        $customer = User::factory()->create(['email' => 'private-customer@example.test']);
        $reviewer = User::factory()->create();
        $approver = User::factory()->create();
        $approver->assignRole('platform_admin');
        $requestId = (string) \Illuminate\Support\Str::uuid7();
        DB::table('admin_privacy_requests')->insert([
            'id' => $requestId, 'user_id' => $customer->id, 'request_type' => 'account_deletion',
            'status' => 'in_review', 'identity_verified_at' => now(), 'review_owner_id' => $reviewer->id,
            'review_started_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->actingAs($approver, 'sanctum')->getJson('/api/admin/approvals/inbox?domain=privacy')
            ->assertOk()->assertJsonPath('meta.counts_by_domain.privacy', 1)
            ->assertJsonPath('data.0.id', 'privacy:'.$requestId)
            ->assertJsonPath('data.0.summary', 'Account deletion request')
            ->assertJsonPath('data.0.href', '/dashboard/governance/privacy-requests')
            ->assertJsonMissing(['email' => 'private-customer@example.test']);
    }

    public function test_approval_assignment_is_permission_scoped_audited_and_does_not_decide_the_request(): void
    {
        $submitter = User::factory()->create();
        $submitter->assignRole('content_editor');
        $reviewer = User::factory()->create();
        $reviewer->assignRole('content_reviewer');
        $secondReviewer = User::factory()->create();
        $secondReviewer->assignRole('content_reviewer');
        $unqualifiedStaff = User::factory()->create();
        $unqualifiedStaff->assignRole('customer_support');

        $submissionId = DB::table('admin_content_review_submissions')->insertGetId([
            'content_type' => 'entertainment', 'content_id' => 'assignment-test-content', 'revision' => 1,
            'status' => 'in_review', 'submitted_by' => $submitter->id,
            'snapshot' => json_encode(['name' => 'Assignment review'], JSON_THROW_ON_ERROR),
            'snapshot_hash' => str_repeat('a', 64), 'submitted_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->actingAs($reviewer, 'sanctum')->getJson('/api/admin/approvals/reviewers?domain=content')
            ->assertOk()->assertJsonFragment(['id' => $secondReviewer->id]);
        $this->actingAs($unqualifiedStaff, 'sanctum')->getJson('/api/admin/approvals/reviewers?domain=content')->assertForbidden();
        $this->actingAs($submitter, 'sanctum')->putJson('/api/admin/approvals/content/'.$submissionId.'/assignment', [
            'assigned_to' => $secondReviewer->id,
        ])->assertForbidden();

        $this->actingAs($reviewer, 'sanctum')->putJson('/api/admin/approvals/content/'.$submissionId.'/assignment', [
            'assigned_to' => $secondReviewer->id,
        ])->assertOk();
        $this->assertDatabaseHas('admin_approval_assignments', [
            'domain' => 'content', 'subject_id' => (string) $submissionId,
            'assigned_to' => $secondReviewer->id, 'assigned_by' => $reviewer->id,
        ]);
        $this->assertDatabaseHas('admin_content_review_submissions', ['id' => $submissionId, 'status' => 'in_review']);
        $this->assertDatabaseHas('admin_audit_logs', [
            'action' => 'admin.approval.assignment_changed', 'resource_id' => 'content:'.$submissionId,
        ]);
        $assignmentNotice = $secondReviewer->notifications()->whereJsonContains('data->notification_type', 'admin_approval')->firstOrFail();
        $this->assertSame('/dashboard/content/review', $assignmentNotice->data['action_url']);
        $this->assertStringNotContainsString('assignment-test-content', $assignmentNotice->data['message']);

        $this->actingAs($reviewer, 'sanctum')->getJson('/api/admin/approvals/content/'.$submissionId.'/assignment-history')
            ->assertOk()->assertJsonPath('data.domain', 'content')
            ->assertJsonPath('data.events.0.action', 'assigned')
            ->assertJsonPath('data.events.0.to_reviewer', trim($secondReviewer->first_name.' '.$secondReviewer->last_name))
            ->assertJsonPath('data.events.0.actor', trim($reviewer->first_name.' '.$reviewer->last_name));
        $this->actingAs($submitter, 'sanctum')->getJson('/api/admin/approvals/content/'.$submissionId.'/assignment-history')->assertForbidden();

        $this->actingAs($secondReviewer, 'sanctum')->getJson('/api/admin/approvals/inbox?domain=content&assignment=mine')
            ->assertOk()->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.subject_id', (string) $submissionId)
            ->assertJsonPath('data.0.assignment.user_id', $secondReviewer->id);

        $this->actingAs($reviewer, 'sanctum')->putJson('/api/admin/approvals/content/'.$submissionId.'/assignment', [
            'assigned_to' => null,
        ])->assertOk();
        $this->assertDatabaseMissing('admin_approval_assignments', ['domain' => 'content', 'subject_id' => (string) $submissionId]);
        $this->getJson('/api/admin/approvals/content/'.$submissionId.'/assignment-history')
            ->assertOk()->assertJsonCount(2, 'data.events')->assertJsonPath('data.events.1.action', 'unassigned');
        $this->getJson('/api/admin/approvals/inbox?domain=content&assignment=unassigned')
            ->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.assignment', null);
    }

    public function test_overdue_approval_escalates_once_to_configured_authorized_role(): void
    {
        $submitter = User::factory()->create();
        $submitter->assignRole(['content_editor', 'platform_admin']);
        $escalationReviewer = User::factory()->create();
        $escalationReviewer->assignRole('platform_admin');
        DB::table('admin_approval_policies')->insert([
            'id' => (string) \Illuminate\Support\Str::uuid7(), 'domain' => 'content',
            'default_sla_hours' => 24, 'escalation_role' => 'platform_admin', 'is_active' => true,
            'updated_by' => $escalationReviewer->id, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $submissionId = DB::table('admin_content_review_submissions')->insertGetId([
            'content_type' => 'entertainment', 'content_id' => 'overdue-approval-test', 'revision' => 1,
            'status' => 'in_review', 'submitted_by' => $submitter->id,
            'snapshot' => json_encode(['name' => 'Overdue title'], JSON_THROW_ON_ERROR),
            'snapshot_hash' => str_repeat('f', 64), 'submitted_at' => now()->subHours(25),
            'created_at' => now()->subHours(25), 'updated_at' => now()->subHours(25),
        ]);

        $escalations = app(\App\Services\Admin\AdminApprovalInboxService::class);
        $this->assertSame(1, $escalations->processOverdueEscalations());
        $this->assertSame(0, $escalations->processOverdueEscalations());
        $this->assertDatabaseHas('admin_approval_escalations', [
            'domain' => 'content', 'subject_id' => (string) $submissionId,
            'escalation_role' => 'platform_admin', 'status' => 'notified', 'recipient_count' => 1,
        ]);
        $this->assertSame(1, $escalationReviewer->notifications()->whereJsonContains('data->notification_type', 'admin_approval_sla_escalation')->count());
        $this->assertSame(0, $submitter->notifications()->whereJsonContains('data->notification_type', 'admin_approval_sla_escalation')->count());
    }
}
