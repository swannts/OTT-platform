<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Support\Rbac\AdminAuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

final class AdminVastCampaignController extends Controller
{
    private const TARGET_TABLES = [
        'movie' => 'entertainments',
        'video' => 'videos',
        'tvshow' => 'episodes',
    ];

    public function campaigns(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'search' => ['sometimes', 'string', 'max:120'],
            'status' => ['sometimes', Rule::in(['active', 'paused', 'deleted'])],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:50'],
        ]);
        $query = DB::table('vast_ads_setting')->select([
            'public_id', 'name', 'type', 'url', 'duration', 'target_type', 'target_selection',
            'enable_skip', 'skip_after', 'frequency', 'status', 'start_date', 'end_date', 'updated_at',
        ])->orderByDesc('updated_at');
        if (($filters['status'] ?? null) === 'deleted') $query->whereNotNull('deleted_at');
        else {
            $query->whereNull('deleted_at');
            if (isset($filters['status'])) $query->where('status', $filters['status'] === 'active');
        }
        if (! empty($filters['search'])) $query->where('name', 'like', '%'.trim($filters['search']).'%');

        $page = $query->paginate($filters['per_page'] ?? 25);
        $page->through(fn (object $row): array => $this->campaignPayload($row));

        return response()->json($page);
    }

    public function revisions(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'status' => ['sometimes', Rule::in(['draft', 'pending_approval', 'published', 'rejected'])],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:50'],
        ]);
        $query = DB::table('admin_vast_campaign_revisions as revisions')
            ->leftJoin('vast_ads_setting as campaigns', 'campaigns.id', '=', 'revisions.campaign_id')
            ->leftJoin('users as submitters', 'submitters.id', '=', 'revisions.submitted_by')
            ->leftJoin('users as reviewers', 'reviewers.id', '=', 'revisions.reviewed_by')
            ->select([
                'revisions.id', 'campaigns.public_id as campaign_public_id', 'revisions.operation',
                'revisions.snapshot', 'revisions.status', 'revisions.change_reason', 'revisions.review_note',
                'revisions.submitted_at', 'revisions.reviewed_at', 'revisions.created_at', 'revisions.updated_at',
                'submitters.first_name as submitter_first_name', 'submitters.last_name as submitter_last_name',
                'reviewers.first_name as reviewer_first_name', 'reviewers.last_name as reviewer_last_name',
            ])->orderByDesc('revisions.updated_at');
        if (isset($filters['status'])) $query->where('revisions.status', $filters['status']);
        $page = $query->paginate($filters['per_page'] ?? 25);
        $page->through(static function (object $row): array {
            $snapshot = is_array($row->snapshot) ? $row->snapshot : json_decode((string) $row->snapshot, true);
            return [
                'id' => $row->id, 'campaign_public_id' => $row->campaign_public_id,
                'operation' => $row->operation, 'snapshot' => is_array($snapshot) ? $snapshot : [],
                'status' => $row->status, 'change_reason' => $row->change_reason,
                'review_note' => $row->review_note, 'submitted_at' => $row->submitted_at,
                'reviewed_at' => $row->reviewed_at, 'created_at' => $row->created_at,
                'updated_at' => $row->updated_at,
                'submitter' => trim(($row->submitter_first_name ?? '').' '.($row->submitter_last_name ?? '')) ?: null,
                'reviewer' => trim(($row->reviewer_first_name ?? '').' '.($row->reviewer_last_name ?? '')) ?: null,
            ];
        });

        return response()->json($page);
    }

    public function targets(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'type' => ['required', Rule::in(array_keys(self::TARGET_TABLES))],
            'search' => ['nullable', 'string', 'max:120'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:50'],
        ]);
        $type = $filters['type'];
        $query = DB::table(self::TARGET_TABLES[$type])->whereNotNull('public_id')->where('status', true)->whereNull('deleted_at');
        if ($type === 'movie') $query->where('type', 'movie');
        $query->where('video_upload_type', '<>', 'Vimeo')->where('trailer_url_type', '<>', 'Vimeo');
        if (! empty($filters['search'])) $query->where('name', 'like', '%'.trim($filters['search']).'%');
        $page = $query->orderBy('name')->paginate($filters['per_page'] ?? 25, ['public_id', 'name']);
        $page->through(static fn (object $target): array => ['id' => $target->public_id, 'name' => $target->name]);

        return response()->json($page);
    }

    public function createRevision(Request $request, AdminAuditLogger $audit): JsonResponse
    {
        $snapshot = $this->validatedSnapshot($request);
        $campaign = null;
        if (! empty($request->input('campaign_public_id'))) {
            $request->validate(['campaign_public_id' => ['required', 'uuid', Rule::exists('vast_ads_setting', 'public_id')->whereNull('deleted_at')]]);
            $campaign = DB::table('vast_ads_setting')->where('public_id', $request->input('campaign_public_id'))->whereNull('deleted_at')->first();
            abort_unless($campaign, 404);
            $snapshot['frequency'] = $campaign->frequency;
        }
        $snapshot['frequency'] ??= null;
        $operation = $campaign ? 'update' : 'create';
        $id = (string) Str::uuid7();

        DB::transaction(function () use ($request, $snapshot, $campaign, $operation, $id, $audit): void {
            $now = now('UTC');
            DB::table('admin_vast_campaign_revisions')->insert([
                'id' => $id, 'campaign_id' => $campaign?->id, 'operation' => $operation,
                'snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                'source_hash' => $campaign ? $this->campaignHash($campaign) : null,
                'status' => 'draft', 'change_reason' => trim($request->string('reason')->toString()),
                'created_at' => $now, 'updated_at' => $now,
            ]);
            $audit->record($request->user(), 'advertising.campaign.revision.created', 'admin_vast_campaign_revision', $id,
                null, ['campaign_public_id' => $campaign?->public_id, 'operation' => $operation, 'status' => 'draft', 'reason' => trim($request->string('reason')->toString())]);
        }, 3);

        return response()->json(['data' => $this->revisionPayload($id)], 201);
    }

    public function updateRevision(Request $request, string $revision, AdminAuditLogger $audit): JsonResponse
    {
        $snapshot = $this->validatedSnapshot($request);
        DB::transaction(function () use ($request, $revision, $snapshot, $audit): void {
            $record = DB::table('admin_vast_campaign_revisions')->where('id', $revision)->lockForUpdate()->first();
            abort_unless($record, 404);
            abort_unless(in_array($record->status, ['draft', 'rejected'], true), 409, 'Only draft or rejected VAST revisions may be edited.');
            $previousSnapshot = is_array($record->snapshot) ? $record->snapshot : json_decode((string) $record->snapshot, true);
            $snapshot['frequency'] = $previousSnapshot['frequency'] ?? null;
            DB::table('admin_vast_campaign_revisions')->where('id', $revision)->update([
                'snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                'status' => 'draft', 'source_hash' => $this->currentHash($record->campaign_id),
                'submitted_by' => null, 'submitted_at' => null, 'reviewed_by' => null,
                'reviewed_at' => null, 'review_note' => null,
                'change_reason' => trim($request->string('reason')->toString()), 'updated_at' => now('UTC'),
            ]);
            $audit->record($request->user(), 'advertising.campaign.revision.updated', 'admin_vast_campaign_revision', $revision,
                ['status' => $record->status], ['status' => 'draft', 'reason' => trim($request->string('reason')->toString())]);
        }, 3);

        return response()->json(['data' => $this->revisionPayload($revision)]);
    }

    public function submit(Request $request, string $revision, AdminAuditLogger $audit): JsonResponse
    {
        DB::transaction(function () use ($request, $revision, $audit): void {
            $record = DB::table('admin_vast_campaign_revisions')->where('id', $revision)->lockForUpdate()->first();
            abort_unless($record, 404);
            abort_unless($record->status === 'draft', 409, 'Only a draft VAST revision can be submitted.');
            DB::table('admin_vast_campaign_revisions')->where('id', $revision)->update([
                'status' => 'pending_approval', 'submitted_by' => $request->user()->id,
                'submitted_at' => now('UTC'), 'updated_at' => now('UTC'),
            ]);
            $audit->record($request->user(), 'advertising.campaign.revision.submitted', 'admin_vast_campaign_revision', $revision,
                ['status' => 'draft'], ['status' => 'pending_approval', 'reason' => $record->change_reason]);
        }, 3);

        return response()->json(['data' => $this->revisionPayload($revision)]);
    }

    public function approve(Request $request, string $revision, AdminAuditLogger $audit): JsonResponse
    {
        $data = $request->validate(['review_note' => ['nullable', 'string', 'max:1000']]);
        DB::transaction(function () use ($request, $revision, $data, $audit): void {
            $record = DB::table('admin_vast_campaign_revisions')->where('id', $revision)->lockForUpdate()->first();
            abort_unless($record, 404);
            abort_unless($record->status === 'pending_approval', 409, 'Only a submitted VAST revision can be approved.');
            abort_if((string) $record->submitted_by === (string) $request->user()->id, 403, 'The submitting administrator cannot approve this campaign.');
            $campaign = $record->campaign_id ? DB::table('vast_ads_setting')->where('id', $record->campaign_id)->whereNull('deleted_at')->lockForUpdate()->first() : null;
            abort_if($record->campaign_id !== null && ! $campaign, 409, 'The VAST campaign is no longer available.');
            abort_if($campaign && (! $record->source_hash || ! hash_equals($record->source_hash, $this->campaignHash($campaign))), 409, 'The live campaign changed after the revision was opened. Rebase and resubmit it.');
            $snapshot = is_array($record->snapshot) ? $record->snapshot : json_decode((string) $record->snapshot, true);
            abort_unless(is_array($snapshot), 409, 'The campaign snapshot is invalid.');
            $this->assertActiveTargets($snapshot);
            $attributes = $this->liveAttributes($snapshot) + ['updated_at' => now('UTC')];
            if ($campaign) {
                DB::table('vast_ads_setting')->where('id', $campaign->id)->update($attributes);
                $publicId = $campaign->public_id;
                $campaignId = $campaign->id;
            } else {
                $publicId = (string) Str::uuid7();
                $campaignId = DB::table('vast_ads_setting')->insertGetId($attributes + [
                    'public_id' => $publicId, 'created_at' => now('UTC'), 'deleted_at' => null,
                ]);
            }
            DB::table('admin_vast_campaign_revisions')->where('id', $revision)->update([
                'campaign_id' => $campaignId,
                'status' => 'published', 'reviewed_by' => $request->user()->id,
                'reviewed_at' => now('UTC'), 'review_note' => $data['review_note'] ?? null,
                'updated_at' => now('UTC'),
            ]);
            $audit->record($request->user(), 'advertising.campaign.revision.approved', 'admin_vast_campaign_revision', $revision,
                $campaign ? ['status' => (bool) $campaign->status] : null,
                ['campaign_public_id' => $publicId, 'status' => $snapshot['status'] ? 'active' : 'paused', 'review_note' => $data['review_note'] ?? null]);
        }, 3);

        return response()->json(['data' => $this->revisionPayload($revision)]);
    }

    public function reject(Request $request, string $revision, AdminAuditLogger $audit): JsonResponse
    {
        $data = $request->validate(['review_note' => ['required', 'string', 'min:5', 'max:1000']]);
        $data['review_note'] = trim($data['review_note']);
        abort_if(mb_strlen($data['review_note']) < 5, 422, 'Reviewer feedback must contain at least five non-space characters.');
        DB::transaction(function () use ($request, $revision, $data, $audit): void {
            $record = DB::table('admin_vast_campaign_revisions')->where('id', $revision)->lockForUpdate()->first();
            abort_unless($record, 404);
            abort_unless($record->status === 'pending_approval', 409, 'Only a submitted VAST revision can be rejected.');
            abort_if((string) $record->submitted_by === (string) $request->user()->id, 403, 'The submitting administrator cannot reject this campaign.');
            DB::table('admin_vast_campaign_revisions')->where('id', $revision)->update([
                'status' => 'rejected', 'reviewed_by' => $request->user()->id,
                'reviewed_at' => now('UTC'), 'review_note' => $data['review_note'], 'updated_at' => now('UTC'),
            ]);
            $audit->record($request->user(), 'advertising.campaign.revision.rejected', 'admin_vast_campaign_revision', $revision,
                ['status' => 'pending_approval'], ['status' => 'rejected', 'review_note' => $data['review_note']]);
        }, 3);

        return response()->json(['data' => $this->revisionPayload($revision)]);
    }

    public function pause(Request $request, string $campaign, AdminAuditLogger $audit): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:1000']]);
        $data['reason'] = trim($data['reason']);
        abort_if(mb_strlen($data['reason']) < 5, 422, 'A meaningful pause reason is required.');
        DB::transaction(function () use ($request, $campaign, $data, $audit): void {
            $record = DB::table('vast_ads_setting')->where('public_id', $campaign)->whereNull('deleted_at')->lockForUpdate()->first();
            abort_unless($record, 404);
            DB::table('vast_ads_setting')->where('id', $record->id)->update(['status' => false, 'updated_at' => now('UTC')]);
            $audit->record($request->user(), 'advertising.campaign.paused', 'vast_ads_setting', $campaign,
                ['status' => (bool) $record->status], ['status' => 'paused', 'reason' => $data['reason']]);
        }, 3);

        return response()->json(['data' => ['campaign_public_id' => $campaign, 'status' => 'paused']]);
    }

    private function validatedSnapshot(Request $request): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:255'],
            'type' => ['required', Rule::in(['pre-roll', 'mid-roll', 'post-roll'])],
            'url' => ['required', 'url:http,https', 'max:2048'],
            'duration' => ['nullable', 'string', 'max:16', 'regex:/^\\d{1,3}:[0-5]\\d$/'],
            'target_type' => ['required', Rule::in(array_keys(self::TARGET_TABLES))],
            'target_selection' => ['required', 'array', 'min:1', 'max:100'],
            'target_selection.*' => ['required', 'uuid', 'regex:/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', 'distinct'],
            'enable_skip' => ['required', 'boolean'],
            'skip_after' => ['nullable', 'required_if:enable_skip,1', 'string', 'regex:/^\\d{1,3}:[0-5]\\d$/'],
            'status' => ['required', 'boolean'],
            'start_date' => ['nullable', 'date_format:Y-m-d'],
            'end_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:start_date'],
            'reason' => ['required', 'string', 'min:5', 'max:1000'],
        ]);
        $data['name'] = trim($data['name']);
        $data['reason'] = trim($data['reason']);
        abort_if(mb_strlen($data['name']) < 2 || mb_strlen($data['reason']) < 5, 422, 'Campaign name and change reason must contain meaningful text.');

        $targetIds = array_values(array_unique(array_map('strval', $data['target_selection'])));
        $this->assertActiveTargets(['target_type' => $data['target_type'], 'target_selection' => $targetIds]);

        return [
            'name' => $data['name'], 'type' => $data['type'], 'url' => $data['url'],
            'duration' => $data['duration'] ?? null, 'target_type' => $data['target_type'],
            'target_selection' => $targetIds, 'enable_skip' => (bool) $data['enable_skip'],
            'skip_after' => $data['enable_skip'] ? ($data['skip_after'] ?? null) : null,
            'frequency' => null,
            'status' => (bool) $data['status'], 'start_date' => $data['start_date'] ?? null,
            'end_date' => $data['end_date'] ?? null, 'reason' => $data['reason'],
        ];
    }

    private function liveAttributes(array $snapshot): array
    {
        return [
            'name' => $snapshot['name'], 'type' => $snapshot['type'], 'url' => $snapshot['url'],
            'duration' => $snapshot['duration'], 'target_type' => $snapshot['target_type'],
            'target_selection' => json_encode($this->internalTargetIds($snapshot), JSON_THROW_ON_ERROR),
            'enable_skip' => $snapshot['enable_skip'], 'skip_after' => $snapshot['skip_after'],
            'frequency' => $snapshot['frequency'], 'status' => $snapshot['status'],
            'start_date' => $snapshot['start_date'], 'end_date' => $snapshot['end_date'],
        ];
    }

    private function assertActiveTargets(array $snapshot): void
    {
        $type = $snapshot['target_type'] ?? null;
        $targetIds = $snapshot['target_selection'] ?? null;
        abort_unless(isset(self::TARGET_TABLES[$type]) && is_array($targetIds) && count($targetIds) > 0, 422, 'Choose a supported target type and at least one catalog record.');
        $targets = DB::table(self::TARGET_TABLES[$type])->whereIn('public_id', $targetIds)
            ->where('status', true)->whereNull('deleted_at')
            ->where('video_upload_type', '<>', 'Vimeo')->where('trailer_url_type', '<>', 'Vimeo');
        if ($type === 'movie') $targets->where('type', 'movie');
        abort_unless($targets->count() === count(array_unique($targetIds)), 422, 'Every selected target must still be active and supported by VAST delivery.');
    }

    private function internalTargetIds(array $snapshot): array
    {
        $table = self::TARGET_TABLES[$snapshot['target_type']];
        $rows = DB::table($table)->whereIn('public_id', $snapshot['target_selection'])->pluck('id', 'public_id');
        abort_unless($rows->count() === count($snapshot['target_selection']), 409, 'A selected catalog target is no longer available.');

        return array_map(static fn (string $publicId): int => (int) $rows[$publicId], $snapshot['target_selection']);
    }

    private function publicTargetIds(object $campaign): array
    {
        $table = self::TARGET_TABLES[$campaign->target_type] ?? null;
        if (! $table) return [];
        $internalIds = json_decode((string) $campaign->target_selection, true);
        if (! is_array($internalIds) || $internalIds === []) return [];
        $rows = DB::table($table)->whereIn('id', $internalIds)->pluck('public_id', 'id');

        return array_values(array_filter(array_map(static fn ($id): ?string => $rows[(int) $id] ?? null, $internalIds)));
    }

    private function campaignPayload(object $row): array
    {
        return [
            'public_id' => $row->public_id, 'name' => $row->name, 'type' => $row->type,
            'url' => $row->url, 'duration' => $row->duration, 'target_type' => $row->target_type,
            'target_selection' => $this->publicTargetIds($row),
            'enable_skip' => (bool) $row->enable_skip, 'skip_after' => $row->skip_after,
            'frequency' => $row->frequency, 'status' => (bool) $row->status,
            'start_date' => $row->start_date, 'end_date' => $row->end_date, 'updated_at' => $row->updated_at,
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
        if (! $campaignId) return null;
        $campaign = DB::table('vast_ads_setting')->where('id', $campaignId)->whereNull('deleted_at')->lockForUpdate()->first();
        abort_unless($campaign, 409, 'The VAST campaign is no longer available.');
        return $this->campaignHash($campaign);
    }

    private function revisionPayload(string $id): array
    {
        $row = DB::table('admin_vast_campaign_revisions as revisions')
            ->leftJoin('vast_ads_setting as campaigns', 'campaigns.id', '=', 'revisions.campaign_id')
            ->where('revisions.id', $id)
            ->first(['revisions.id', 'campaigns.public_id as campaign_public_id', 'revisions.operation', 'revisions.snapshot', 'revisions.status', 'revisions.change_reason', 'revisions.review_note', 'revisions.submitted_at', 'revisions.reviewed_at', 'revisions.created_at', 'revisions.updated_at']);
        abort_unless($row, 404);
        $snapshot = is_array($row->snapshot) ? $row->snapshot : json_decode((string) $row->snapshot, true);

        return [
            'id' => $row->id, 'campaign_public_id' => $row->campaign_public_id,
            'operation' => $row->operation, 'snapshot' => is_array($snapshot) ? $snapshot : [],
            'status' => $row->status, 'change_reason' => $row->change_reason,
            'review_note' => $row->review_note, 'submitted_at' => $row->submitted_at,
            'reviewed_at' => $row->reviewed_at, 'created_at' => $row->created_at, 'updated_at' => $row->updated_at,
        ];
    }
}
