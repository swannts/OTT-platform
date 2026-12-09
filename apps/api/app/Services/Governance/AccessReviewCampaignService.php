<?php

namespace App\Services\Governance;

use App\Models\User;
use App\Support\Rbac\AdminAuditLogger;
use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class AccessReviewCampaignService
{
    /** @param array{name: string, due_at: string, subject_staff_ids: list<int>, reviewer_staff_ids: list<int>} $data */
    public function create(User $actor, array $data, AdminAuditLogger $audit): object
    {
        return DB::transaction(function () use ($actor, $data, $audit): object {
            $subjectIds = array_values(array_unique(array_map('intval', $data['subject_staff_ids'])));
            $reviewerIds = array_values(array_unique(array_map('intval', $data['reviewer_staff_ids'])));
            if (count($subjectIds) !== count($data['subject_staff_ids']) || count($reviewerIds) !== count($data['reviewer_staff_ids'])) {
                throw ValidationException::withMessages(['staff' => 'Each staff member may appear only once in a campaign.']);
            }

            $allIds = array_values(array_unique([...$subjectIds, ...$reviewerIds]));
            $staff = User::query()->whereIn('id', $allIds)->orderBy('id')->lockForUpdate()->with('roles')->get()->keyBy(fn (User $user): int => (int) $user->getKey());
            $eligibleSubjects = [];
            foreach ($subjectIds as $id) {
                $subject = $staff->get($id);
                if (! $subject || (int) $subject->status !== 1 || $subject->is_banned
                    || ! $subject->roles->contains(fn ($role): bool => (bool) $role->is_admin_role && (bool) $role->is_active)) {
                    throw ValidationException::withMessages(['subject_staff_ids' => "Subject {$id} is not an active administrative staff account."]);
                }
                $eligibleSubjects[] = $id;
            }

            $eligibleReviewers = [];
            foreach ($reviewerIds as $id) {
                $reviewer = $staff->get($id);
                if (! $reviewer || (int) $reviewer->status !== 1 || $reviewer->is_banned
                    || ! $reviewer->roles->contains(fn ($role): bool => (bool) $role->is_admin_role && (bool) $role->is_active)
                    || ! ExplicitPermission::allows($reviewer, Permissions::SECURITY_GOVERNANCE_APPROVE)) {
                    throw ValidationException::withMessages(['reviewer_staff_ids' => "Reviewer {$id} is not active staff authorized to certify access."]);
                }
                $eligibleReviewers[] = $id;
            }

            $assignments = [];
            $reviewerOffset = 0;
            foreach ($eligibleSubjects as $subjectId) {
                $assigned = null;
                for ($attempt = 0; $attempt < count($eligibleReviewers); $attempt++) {
                    $candidate = $eligibleReviewers[($reviewerOffset + $attempt) % count($eligibleReviewers)];
                    if ($candidate !== $subjectId) {
                        $assigned = $candidate;
                        $reviewerOffset = ($reviewerOffset + $attempt + 1) % count($eligibleReviewers);
                        break;
                    }
                }
                if ($assigned === null) {
                    throw ValidationException::withMessages(['reviewer_staff_ids' => "No independent reviewer is available for subject {$subjectId}."]);
                }
                $assignments[] = ['id' => (string) Str::uuid7(), 'subject_staff_id' => $subjectId, 'reviewer_staff_id' => $assigned];
            }

            $id = (string) Str::uuid7();
            $now = now('UTC');
            DB::table('admin_access_review_campaigns')->insert([
                'id' => $id, 'name' => trim($data['name']),
                'due_at' => Carbon::parse($data['due_at'])->utc(), 'status' => 'active',
                'created_by' => $actor->getKey(), 'created_at' => $now, 'updated_at' => $now,
            ]);
            foreach (array_chunk($assignments, 100) as $batch) {
                DB::table('admin_access_review_campaign_items')->insert(array_map(fn (array $assignment): array => [
                    'id' => $assignment['id'], 'campaign_id' => $id,
                    'subject_staff_id' => $assignment['subject_staff_id'], 'reviewer_staff_id' => $assignment['reviewer_staff_id'],
                    'status' => 'pending', 'created_at' => $now, 'updated_at' => $now,
                ], $batch));
            }
            DB::table('admin_access_review_campaign_events')->insert(array_map(fn (array $assignment): array => [
                'id' => (string) Str::uuid7(), 'campaign_id' => $id, 'item_id' => $assignment['id'],
                'event_type' => 'assigned', 'actor_id' => $actor->getKey(), 'from_reviewer_id' => null,
                'to_reviewer_id' => $assignment['reviewer_staff_id'], 'reason' => 'Initial campaign assignment', 'created_at' => $now,
            ], $assignments));
            $audit->record($actor, 'security.access_review_campaign.created', 'admin_access_review_campaign', $id, null, [
                'name' => trim($data['name']), 'due_at' => Carbon::parse($data['due_at'])->utc()->toIso8601String(),
                'subjects' => count($eligibleSubjects), 'reviewers' => count($eligibleReviewers),
            ]);

            return DB::table('admin_access_review_campaigns')->where('id', $id)->first();
        }, 3);
    }

    /** @return list<object> */
    public function campaigns(): array
    {
        return DB::table('admin_access_review_campaigns as campaigns')
            ->leftJoin('users as creator', 'creator.id', '=', 'campaigns.created_by')
            ->select(['campaigns.*', 'creator.email as creator_email'])
            ->selectSub(DB::table('admin_access_review_campaign_items')->selectRaw('COUNT(*)')
                ->whereColumn('campaign_id', 'campaigns.id'), 'total_items')
            ->selectSub(DB::table('admin_access_review_campaign_items')->selectRaw('COUNT(*)')
                ->whereColumn('campaign_id', 'campaigns.id')->where('status', 'completed'), 'completed_items')
            ->selectSub(DB::table('admin_access_review_campaign_items')->selectRaw('COUNT(*)')
                ->whereColumn('campaign_id', 'campaigns.id')->where('status', 'waived'), 'waived_items')
            ->orderByDesc('campaigns.created_at')->limit(50)->get()->all();
    }

    /** @return list<object> */
    public function assignedItems(User $reviewer): array
    {
        return DB::table('admin_access_review_campaign_items as items')
            ->join('admin_access_review_campaigns as campaigns', 'campaigns.id', '=', 'items.campaign_id')
            ->join('users as subjects', 'subjects.id', '=', 'items.subject_staff_id')
            ->where('items.reviewer_staff_id', $reviewer->getKey())
            ->where('items.status', 'pending')->where('campaigns.status', 'active')
            ->orderBy('campaigns.due_at')->orderBy('subjects.email')
            ->limit(500)
            ->get(['items.id', 'items.campaign_id', 'items.subject_staff_id', 'items.reviewer_staff_id',
                'campaigns.name as campaign_name', 'campaigns.due_at', 'subjects.first_name', 'subjects.last_name', 'subjects.email'])
            ->all();
    }

    /** @return list<object> */
    public function campaignItems(string $campaignId): array
    {
        return DB::table('admin_access_review_campaign_items as items')
            ->join('users as subjects', 'subjects.id', '=', 'items.subject_staff_id')
            ->join('users as reviewers', 'reviewers.id', '=', 'items.reviewer_staff_id')
            ->where('items.campaign_id', $campaignId)->orderBy('subjects.email')
            ->get(['items.id', 'items.campaign_id', 'items.subject_staff_id', 'items.reviewer_staff_id', 'items.status',
                'subjects.first_name as subject_first_name', 'subjects.last_name as subject_last_name', 'subjects.email as subject_email',
                'reviewers.first_name as reviewer_first_name', 'reviewers.last_name as reviewer_last_name', 'reviewers.email as reviewer_email'])
            ->all();
    }

    /** @return list<object> */
    public function campaignEvents(string $campaignId): array
    {
        return DB::table('admin_access_review_campaign_events as events')
            ->join('users as actors', 'actors.id', '=', 'events.actor_id')
            ->leftJoin('users as previous', 'previous.id', '=', 'events.from_reviewer_id')
            ->leftJoin('users as next', 'next.id', '=', 'events.to_reviewer_id')
            ->where('events.campaign_id', $campaignId)->orderByDesc('events.created_at')->limit(500)
            ->get(['events.id', 'events.item_id', 'events.event_type', 'events.reason', 'events.created_at',
                'actors.email as actor_email', 'previous.email as from_reviewer_email', 'next.email as to_reviewer_email'])
            ->all();
    }

    public function reassignItem(User $actor, string $campaignId, string $itemId, int $reviewerId, string $reason, AdminAuditLogger $audit): void
    {
        DB::transaction(function () use ($actor, $campaignId, $itemId, $reviewerId, $reason, $audit): void {
            $campaign = DB::table('admin_access_review_campaigns')->where('id', $campaignId)
                ->where('status', 'active')->lockForUpdate()->first();
            abort_unless($campaign, 409, 'This access review campaign is not active.');
            $item = DB::table('admin_access_review_campaign_items')->where('id', $itemId)
                ->where('campaign_id', $campaignId)->lockForUpdate()->first();
            abort_unless($item, 404, 'Campaign assignment not found.');
            abort_unless($item->status === 'pending', 409, 'Only pending campaign items can be reassigned.');
            abort_if((int) $item->subject_staff_id === $reviewerId, 422, 'A staff member cannot review their own access.');

            $reviewer = User::query()->whereKey($reviewerId)->with('roles')->lockForUpdate()->first();
            abort_unless($reviewer && (int) $reviewer->status === 1 && ! $reviewer->is_banned
                && $reviewer->roles->contains(fn ($role): bool => (bool) $role->is_admin_role && (bool) $role->is_active)
                && ExplicitPermission::allows($reviewer, Permissions::SECURITY_GOVERNANCE_APPROVE), 422,
                'The selected reviewer is not active staff authorized to certify access.');

            $previousReviewerId = (int) $item->reviewer_staff_id;
            $now = now('UTC');
            DB::table('admin_access_review_campaign_items')->where('id', $itemId)->update([
                'reviewer_staff_id' => $reviewerId, 'updated_at' => $now,
            ]);
            DB::table('admin_access_review_campaign_events')->insert([
                'id' => (string) Str::uuid7(), 'campaign_id' => $campaignId, 'item_id' => $itemId,
                'event_type' => 'reassigned', 'actor_id' => $actor->getKey(), 'from_reviewer_id' => $previousReviewerId,
                'to_reviewer_id' => $reviewerId, 'reason' => trim($reason), 'created_at' => $now,
            ]);
            $audit->record($actor, 'security.access_review_campaign.item_reassigned', 'admin_access_review_campaign_item', $itemId, null, [
                'campaign_id' => $campaignId, 'subject_staff_id' => (int) $item->subject_staff_id,
                'from_reviewer_id' => $previousReviewerId, 'to_reviewer_id' => $reviewerId, 'reason' => trim($reason),
            ]);
        }, 3);
    }

    public function waiveItem(User $actor, string $campaignId, string $itemId, string $reason, AdminAuditLogger $audit): void
    {
        DB::transaction(function () use ($actor, $campaignId, $itemId, $reason, $audit): void {
            $campaign = DB::table('admin_access_review_campaigns')->where('id', $campaignId)
                ->where('status', 'active')->lockForUpdate()->first();
            abort_unless($campaign, 409, 'This access review campaign is not active.');
            $item = DB::table('admin_access_review_campaign_items')->where('id', $itemId)
                ->where('campaign_id', $campaignId)->lockForUpdate()->first();
            abort_unless($item, 404, 'Campaign assignment not found.');
            abort_unless($item->status === 'pending', 409, 'Only pending campaign items can request a waiver.');
            abort_if((int) $item->subject_staff_id === (int) $actor->getKey(), 403, 'Staff may not request a waiver for their own access review.');

            $now = now('UTC');
            DB::table('admin_access_review_campaign_items')->where('id', $itemId)->update([
                'status' => 'pending_waiver',
                'waiver_requested_by' => $actor->getKey(),
                'waiver_requested_at' => $now,
                'waiver_reason' => trim($reason),
                'updated_at' => $now,
            ]);
            DB::table('admin_access_review_campaign_events')->insert([
                'id' => (string) Str::uuid7(), 'campaign_id' => $campaignId, 'item_id' => $itemId,
                'event_type' => 'waiver_requested', 'actor_id' => $actor->getKey(), 'from_reviewer_id' => (int) $item->reviewer_staff_id,
                'to_reviewer_id' => null, 'reason' => trim($reason), 'created_at' => $now,
            ]);
            $audit->record($actor, 'security.access_review_campaign.waiver_requested', 'admin_access_review_campaign_item', $itemId, null, [
                'campaign_id' => $campaignId, 'subject_staff_id' => (int) $item->subject_staff_id,
                'reviewer_staff_id' => (int) $item->reviewer_staff_id, 'reason' => trim($reason),
            ]);
        }, 3);
    }

    public function approveItemWaiver(User $actor, string $campaignId, string $itemId, string $decision, ?string $reason, AdminAuditLogger $audit): void
    {
        DB::transaction(function () use ($actor, $campaignId, $itemId, $decision, $reason, $audit): void {
            $campaign = DB::table('admin_access_review_campaigns')->where('id', $campaignId)
                ->where('status', 'active')->lockForUpdate()->first();
            abort_unless($campaign, 409, 'This access review campaign is not active.');
            $item = DB::table('admin_access_review_campaign_items')->where('id', $itemId)
                ->where('campaign_id', $campaignId)->lockForUpdate()->first();
            abort_unless($item, 404, 'Campaign assignment not found.');
            abort_unless($item->status === 'pending_waiver', 409, 'Only items pending waiver approval can be decided.');
            abort_if((int) $item->waiver_requested_by === (int) $actor->getKey(), 403, 'Independent approver is required to approve or reject an access review waiver.');
            abort_if((int) $item->subject_staff_id === (int) $actor->getKey(), 403, 'Staff may not approve a waiver for their own access review.');

            $now = now('UTC');
            $note = trim((string) ($reason ?? ''));

            if ($decision === 'approve') {
                DB::table('admin_access_review_campaign_items')->where('id', $itemId)->update([
                    'status' => 'waived',
                    'waiver_approved_by' => $actor->getKey(),
                    'waiver_approved_at' => $now,
                    'updated_at' => $now,
                ]);
                DB::table('admin_access_review_campaign_events')->insert([
                    'id' => (string) Str::uuid7(), 'campaign_id' => $campaignId, 'item_id' => $itemId,
                    'event_type' => 'waived', 'actor_id' => $actor->getKey(), 'from_reviewer_id' => (int) $item->reviewer_staff_id,
                    'to_reviewer_id' => null, 'reason' => $note !== '' ? $note : ($item->waiver_reason ?? 'Waiver approved'), 'created_at' => $now,
                ]);
                $audit->record($actor, 'security.access_review_campaign.item_waived', 'admin_access_review_campaign_item', $itemId, null, [
                    'campaign_id' => $campaignId, 'subject_staff_id' => (int) $item->subject_staff_id,
                    'waiver_requested_by' => $item->waiver_requested_by, 'reason' => $note !== '' ? $note : $item->waiver_reason,
                ]);
                $this->completeCampaignIfResolved($campaignId, $now);

                return;
            }

            DB::table('admin_access_review_campaign_items')->where('id', $itemId)->update([
                'status' => 'pending',
                'waiver_requested_by' => null,
                'waiver_requested_at' => null,
                'updated_at' => $now,
            ]);
            DB::table('admin_access_review_campaign_events')->insert([
                'id' => (string) Str::uuid7(), 'campaign_id' => $campaignId, 'item_id' => $itemId,
                'event_type' => 'waiver_rejected', 'actor_id' => $actor->getKey(), 'from_reviewer_id' => (int) $item->reviewer_staff_id,
                'to_reviewer_id' => null, 'reason' => $note !== '' ? $note : 'Waiver rejected', 'created_at' => $now,
            ]);
            $audit->record($actor, 'security.access_review_campaign.waiver_rejected', 'admin_access_review_campaign_item', $itemId, null, [
                'campaign_id' => $campaignId, 'subject_staff_id' => (int) $item->subject_staff_id,
                'reason' => $note !== '' ? $note : 'Waiver rejected',
            ]);
        }, 3);
    }

    public function completeItem(User $reviewer, string $campaignId, int $subjectId, string $reviewId): void
    {
        $campaign = DB::table('admin_access_review_campaigns')->where('id', $campaignId)
            ->where('status', 'active')->lockForUpdate()->first();
        abort_unless($campaign, 409, 'This access review campaign is not active.');
        $item = DB::table('admin_access_review_campaign_items')
            ->where('campaign_id', $campaignId)->where('subject_staff_id', $subjectId)
            ->lockForUpdate()->first();
        abort_unless($item && (int) $item->reviewer_staff_id === (int) $reviewer->getKey(), 403, 'This review is not assigned to you.');
        abort_unless($item->status === 'pending', 409, 'This campaign item is already complete.');

        $now = now('UTC');
        DB::table('admin_access_review_campaign_items')->where('id', $item->id)->update([
            'status' => 'completed', 'review_id' => $reviewId, 'completed_at' => $now, 'updated_at' => $now,
        ]);
        $review = DB::table('admin_access_reviews')->where('id', $reviewId)->first(['decision']);
        DB::table('admin_access_review_campaign_events')->insert([
            'id' => (string) Str::uuid7(), 'campaign_id' => $campaignId, 'item_id' => $item->id,
            'event_type' => 'completed', 'actor_id' => $reviewer->getKey(), 'from_reviewer_id' => (int) $item->reviewer_staff_id,
            'to_reviewer_id' => null, 'reason' => 'Review decision: '.($review->decision ?? 'recorded'), 'created_at' => $now,
        ]);
        $this->completeCampaignIfResolved($campaignId, $now);
    }

    private function completeCampaignIfResolved(string $campaignId, mixed $now): void
    {
        $remaining = DB::table('admin_access_review_campaign_items')->where('campaign_id', $campaignId)->where('status', 'pending')->exists();
        if (! $remaining) DB::table('admin_access_review_campaigns')->where('id', $campaignId)->where('status', 'active')->update([
            'status' => 'completed', 'completed_at' => $now, 'updated_at' => $now,
        ]);
    }
}
