<?php

namespace App\Services\Governance;

use App\Models\User;
use App\Support\Rbac\AdminAuditLogger;
use App\Support\Rbac\ExplicitPermission;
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
                    || ! ExplicitPermission::allows($reviewer, 'security.governance.approve')) {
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
                $assignments[] = ['subject_staff_id' => $subjectId, 'reviewer_staff_id' => $assigned];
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
                    'id' => (string) Str::uuid7(), 'campaign_id' => $id,
                    'subject_staff_id' => $assignment['subject_staff_id'], 'reviewer_staff_id' => $assignment['reviewer_staff_id'],
                    'status' => 'pending', 'created_at' => $now, 'updated_at' => $now,
                ], $batch));
            }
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
        $remaining = DB::table('admin_access_review_campaign_items')->where('campaign_id', $campaignId)->where('status', 'pending')->exists();
        if (! $remaining) {
            DB::table('admin_access_review_campaigns')->where('id', $campaignId)->where('status', 'active')->update([
                'status' => 'completed', 'completed_at' => $now, 'updated_at' => $now,
            ]);
        }
    }
}
