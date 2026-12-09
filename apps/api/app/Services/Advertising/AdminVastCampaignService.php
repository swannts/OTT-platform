<?php

namespace App\Services\Advertising;

use App\Contracts\Repositories\VastCampaignRepositoryInterface;
use App\Contracts\Services\AdminVastCampaignServiceInterface;
use App\Models\User;
use App\Support\Rbac\AdminAuditLogger;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class AdminVastCampaignService implements AdminVastCampaignServiceInterface
{
    public function __construct(
        private readonly VastCampaignRepositoryInterface $repository,
        private readonly AdminAuditLogger $audit,
    ) {}

    public function campaigns(array $filters): LengthAwarePaginator
    {
        $page = $this->repository->paginateCampaigns($filters);
        $page->through(fn (object $row): array => $this->campaignPayload($row));

        return $page;
    }

    public function revisions(array $filters): LengthAwarePaginator
    {
        $page = $this->repository->paginateRevisions($filters);
        $page->through(static function (object $row): array {
            $snapshot = is_array($row->snapshot) ? $row->snapshot : json_decode((string) $row->snapshot, true);

            return [
                'id' => $row->id,
                'campaign_public_id' => $row->campaign_public_id,
                'operation' => $row->operation,
                'snapshot' => is_array($snapshot) ? $snapshot : [],
                'status' => $row->status,
                'change_reason' => $row->change_reason,
                'review_note' => $row->review_note,
                'submitted_at' => $row->submitted_at,
                'reviewed_at' => $row->reviewed_at,
                'created_at' => $row->created_at,
                'updated_at' => $row->updated_at,
                'submitter' => trim(($row->submitter_first_name ?? '').' '.($row->submitter_last_name ?? '')) ?: null,
                'reviewer' => trim(($row->reviewer_first_name ?? '').' '.($row->reviewer_last_name ?? '')) ?: null,
            ];
        });

        return $page;
    }

    public function targets(array $filters): LengthAwarePaginator
    {
        $page = $this->repository->paginateTargets(
            $filters['type'],
            $filters['search'] ?? null,
            (int) ($filters['per_page'] ?? 25)
        );
        $page->through(static fn (object $target): array => ['id' => $target->public_id, 'name' => $target->name]);

        return $page;
    }

    public function createRevision(User $actor, array $data): array
    {
        $snapshot = $this->buildSnapshot($data);
        $campaign = null;
        if (! empty($data['campaign_public_id'])) {
            $campaign = $this->repository->findActiveCampaignByPublicId($data['campaign_public_id']);
            abort_unless($campaign, 404);
            $snapshot['frequency'] = $campaign->frequency;
        }
        $snapshot['frequency'] ??= null;
        $operation = $campaign ? 'update' : 'create';
        $id = (string) Str::uuid7();

        DB::transaction(function () use ($actor, $data, $snapshot, $campaign, $operation, $id): void {
            $now = now('UTC');
            $this->repository->insertRevision([
                'id' => $id,
                'campaign_id' => $campaign?->id,
                'operation' => $operation,
                'snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                'source_hash' => $campaign ? $this->campaignHash($campaign) : null,
                'status' => 'draft',
                'change_reason' => trim($data['reason']),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $this->audit->record($actor, 'advertising.campaign.revision.created', 'admin_vast_campaign_revision', $id, null, [
                'campaign_public_id' => $campaign?->public_id,
                'operation' => $operation,
                'status' => 'draft',
                'reason' => trim($data['reason']),
            ]);
        }, 3);

        return $this->revisionPayload($id);
    }

    public function updateRevision(User $actor, string $revisionId, array $data): array
    {
        $snapshot = $this->buildSnapshot($data);
        DB::transaction(function () use ($actor, $revisionId, $data, $snapshot): void {
            $record = $this->repository->findRevisionById($revisionId, true);
            abort_unless($record, 404);
            abort_unless(in_array($record->status, ['draft', 'rejected'], true), 409, 'Only draft or rejected VAST revisions may be edited.');
            $previousSnapshot = is_array($record->snapshot) ? $record->snapshot : json_decode((string) $record->snapshot, true);
            $snapshot['frequency'] = $previousSnapshot['frequency'] ?? null;

            $this->repository->updateRevision($revisionId, [
                'snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                'status' => 'draft',
                'source_hash' => $this->currentHash($record->campaign_id),
                'submitted_by' => null,
                'submitted_at' => null,
                'reviewed_by' => null,
                'reviewed_at' => null,
                'review_note' => null,
                'change_reason' => trim($data['reason']),
                'updated_at' => now('UTC'),
            ]);
            $this->audit->record($actor, 'advertising.campaign.revision.updated', 'admin_vast_campaign_revision', $revisionId,
                ['status' => $record->status], ['status' => 'draft', 'reason' => trim($data['reason'])]);
        }, 3);

        return $this->revisionPayload($revisionId);
    }

    public function submit(User $actor, string $revisionId): array
    {
        DB::transaction(function () use ($actor, $revisionId): void {
            $record = $this->repository->findRevisionById($revisionId, true);
            abort_unless($record, 404);
            abort_unless($record->status === 'draft', 409, 'Only a draft VAST revision can be submitted.');
            $this->repository->updateRevision($revisionId, [
                'status' => 'pending_approval',
                'submitted_by' => $actor->id,
                'submitted_at' => now('UTC'),
                'updated_at' => now('UTC'),
            ]);
            $this->audit->record($actor, 'advertising.campaign.revision.submitted', 'admin_vast_campaign_revision', $revisionId,
                ['status' => 'draft'], ['status' => 'pending_approval', 'reason' => $record->change_reason]);
        }, 3);

        return $this->revisionPayload($revisionId);
    }

    public function approve(User $actor, string $revisionId, ?string $reviewNote): array
    {
        DB::transaction(function () use ($actor, $revisionId, $reviewNote): void {
            $record = $this->repository->findRevisionById($revisionId, true);
            abort_unless($record, 404);
            abort_unless($record->status === 'pending_approval', 409, 'Only a submitted VAST revision can be approved.');
            abort_if((string) $record->submitted_by === (string) $actor->id, 403, 'The submitting administrator cannot approve this campaign.');

            $campaign = $record->campaign_id ? $this->repository->findActiveCampaignByIdForUpdate((int) $record->campaign_id) : null;
            abort_if($record->campaign_id !== null && ! $campaign, 409, 'The VAST campaign is no longer available.');
            abort_if($campaign && (! $record->source_hash || ! hash_equals($record->source_hash, $this->campaignHash($campaign))), 409, 'The live campaign changed after the revision was opened. Rebase and resubmit it.');

            $snapshot = is_array($record->snapshot) ? $record->snapshot : json_decode((string) $record->snapshot, true);
            abort_unless(is_array($snapshot), 409, 'The campaign snapshot is invalid.');
            $this->assertActiveTargets($snapshot);
            $attributes = $this->liveAttributes($snapshot) + ['updated_at' => now('UTC')];

            if ($campaign) {
                $this->repository->updateCampaign((int) $campaign->id, $attributes);
                $publicId = $campaign->public_id;
                $campaignId = $campaign->id;
            } else {
                $publicId = (string) Str::uuid7();
                $campaignId = $this->repository->insertCampaign($attributes + [
                    'public_id' => $publicId,
                    'created_at' => now('UTC'),
                    'deleted_at' => null,
                ]);
            }

            $this->repository->updateRevision($revisionId, [
                'campaign_id' => $campaignId,
                'status' => 'published',
                'reviewed_by' => $actor->id,
                'reviewed_at' => now('UTC'),
                'review_note' => $reviewNote,
                'updated_at' => now('UTC'),
            ]);
            $this->audit->record($actor, 'advertising.campaign.revision.approved', 'admin_vast_campaign_revision', $revisionId,
                $campaign ? ['status' => (bool) $campaign->status] : null,
                ['campaign_public_id' => $publicId, 'status' => $snapshot['status'] ? 'active' : 'paused', 'review_note' => $reviewNote]);
        }, 3);

        return $this->revisionPayload($revisionId);
    }

    public function reject(User $actor, string $revisionId, string $reviewNote): array
    {
        $note = trim($reviewNote);
        abort_if(mb_strlen($note) < 5, 422, 'Reviewer feedback must contain at least five non-space characters.');

        DB::transaction(function () use ($actor, $revisionId, $note): void {
            $record = $this->repository->findRevisionById($revisionId, true);
            abort_unless($record, 404);
            abort_unless($record->status === 'pending_approval', 409, 'Only a submitted VAST revision can be rejected.');
            abort_if((string) $record->submitted_by === (string) $actor->id, 403, 'The submitting administrator cannot reject this campaign.');
            $this->repository->updateRevision($revisionId, [
                'status' => 'rejected',
                'reviewed_by' => $actor->id,
                'reviewed_at' => now('UTC'),
                'review_note' => $note,
                'updated_at' => now('UTC'),
            ]);
            $this->audit->record($actor, 'advertising.campaign.revision.rejected', 'admin_vast_campaign_revision', $revisionId,
                ['status' => 'pending_approval'], ['status' => 'rejected', 'review_note' => $note]);
        }, 3);

        return $this->revisionPayload($revisionId);
    }

    public function pause(User $actor, string $campaignPublicId, string $reason): array
    {
        $trimmedReason = trim($reason);
        abort_if(mb_strlen($trimmedReason) < 5, 422, 'A meaningful pause reason is required.');

        DB::transaction(function () use ($actor, $campaignPublicId, $trimmedReason): void {
            $record = $this->repository->findActiveCampaignByPublicId($campaignPublicId, true);
            abort_unless($record, 404);
            $this->repository->updateCampaign((int) $record->id, ['status' => false, 'updated_at' => now('UTC')]);
            $this->audit->record($actor, 'advertising.campaign.paused', 'vast_ads_setting', $campaignPublicId,
                ['status' => (bool) $record->status], ['status' => 'paused', 'reason' => $trimmedReason]);
        }, 3);

        return ['campaign_public_id' => $campaignPublicId, 'status' => 'paused'];
    }

    private function buildSnapshot(array $data): array
    {
        $name = trim($data['name']);
        $reason = trim($data['reason']);
        abort_if(mb_strlen($name) < 2 || mb_strlen($reason) < 5, 422, 'Campaign name and change reason must contain meaningful text.');

        $targetIds = array_values(array_unique(array_map('strval', $data['target_selection'])));
        $this->assertActiveTargets(['target_type' => $data['target_type'], 'target_selection' => $targetIds]);

        return [
            'name' => $name,
            'type' => $data['type'],
            'url' => $data['url'],
            'duration' => $data['duration'] ?? null,
            'target_type' => $data['target_type'],
            'target_selection' => $targetIds,
            'enable_skip' => (bool) $data['enable_skip'],
            'skip_after' => $data['enable_skip'] ? ($data['skip_after'] ?? null) : null,
            'frequency' => null,
            'status' => (bool) $data['status'],
            'start_date' => $data['start_date'] ?? null,
            'end_date' => $data['end_date'] ?? null,
            'reason' => $reason,
        ];
    }

    private function liveAttributes(array $snapshot): array
    {
        return [
            'name' => $snapshot['name'],
            'type' => $snapshot['type'],
            'url' => $snapshot['url'],
            'duration' => $snapshot['duration'],
            'target_type' => $snapshot['target_type'],
            'target_selection' => json_encode($this->internalTargetIds($snapshot), JSON_THROW_ON_ERROR),
            'enable_skip' => $snapshot['enable_skip'],
            'skip_after' => $snapshot['skip_after'],
            'frequency' => $snapshot['frequency'],
            'status' => $snapshot['status'],
            'start_date' => $snapshot['start_date'],
            'end_date' => $snapshot['end_date'],
        ];
    }

    private function assertActiveTargets(array $snapshot): void
    {
        $type = $snapshot['target_type'] ?? null;
        $targetIds = $snapshot['target_selection'] ?? null;
        abort_unless(isset(VastCampaignRepositoryInterface::TARGET_TABLES[$type]) && is_array($targetIds) && count($targetIds) > 0, 422, 'Choose a supported target type and at least one catalog record.');
        $count = $this->repository->countActiveTargets($type, $targetIds);
        abort_unless($count === count(array_unique($targetIds)), 422, 'Every selected target must still be active and supported by VAST delivery.');
    }

    private function internalTargetIds(array $snapshot): array
    {
        $table = VastCampaignRepositoryInterface::TARGET_TABLES[$snapshot['target_type']];
        $rows = $this->repository->pluckTargetIdsByPublicIds($table, $snapshot['target_selection']);
        abort_unless($rows->count() === count($snapshot['target_selection']), 409, 'A selected catalog target is no longer available.');

        return array_map(static fn (string $publicId): int => (int) $rows[$publicId], $snapshot['target_selection']);
    }

    private function publicTargetIds(object $campaign): array
    {
        $table = VastCampaignRepositoryInterface::TARGET_TABLES[$campaign->target_type] ?? null;
        if (! $table) {
            return [];
        }
        $internalIds = json_decode((string) $campaign->target_selection, true);
        if (! is_array($internalIds) || $internalIds === []) {
            return [];
        }
        $rows = $this->repository->pluckPublicIdsByTargetIds($table, $internalIds);

        return array_values(array_filter(array_map(static fn ($id): ?string => $rows[(int) $id] ?? null, $internalIds)));
    }

    private function campaignPayload(object $row): array
    {
        return [
            'public_id' => $row->public_id,
            'name' => $row->name,
            'type' => $row->type,
            'url' => $row->url,
            'duration' => $row->duration,
            'target_type' => $row->target_type,
            'target_selection' => $this->publicTargetIds($row),
            'enable_skip' => (bool) $row->enable_skip,
            'skip_after' => $row->skip_after,
            'frequency' => $row->frequency,
            'status' => (bool) $row->status,
            'start_date' => $row->start_date,
            'end_date' => $row->end_date,
            'updated_at' => $row->updated_at,
        ];
    }

    private function campaignHash(object $campaign): string
    {
        return hash('sha256', json_encode([
            $campaign->name, $campaign->type, $campaign->url, $campaign->duration,
            $campaign->target_type, $campaign->target_selection, (bool) $campaign->enable_skip,
            $campaign->skip_after, $campaign->frequency, (bool) $campaign->status,
            $campaign->start_date, $campaign->end_date,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    private function currentHash(?int $campaignId): ?string
    {
        if (! $campaignId) {
            return null;
        }
        $campaign = $this->repository->findActiveCampaignByIdForUpdate($campaignId);
        abort_unless($campaign, 409, 'The VAST campaign is no longer available.');

        return $this->campaignHash($campaign);
    }

    private function revisionPayload(string $id): array
    {
        $row = $this->repository->findRevisionWithCampaign($id);
        abort_unless($row, 404);
        $snapshot = is_array($row->snapshot) ? $row->snapshot : json_decode((string) $row->snapshot, true);

        return [
            'id' => $row->id,
            'campaign_public_id' => $row->campaign_public_id,
            'operation' => $row->operation,
            'snapshot' => is_array($snapshot) ? $snapshot : [],
            'status' => $row->status,
            'change_reason' => $row->change_reason,
            'review_note' => $row->review_note,
            'submitted_at' => $row->submitted_at,
            'reviewed_at' => $row->reviewed_at,
            'created_at' => $row->created_at,
            'updated_at' => $row->updated_at,
        ];
    }
}
