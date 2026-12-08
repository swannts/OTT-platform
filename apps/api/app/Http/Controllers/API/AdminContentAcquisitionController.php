<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Services\Admin\AdminTaskService;
use App\Support\Rbac\AdminAuditLogger;
use App\Support\Rbac\ExplicitPermission;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class AdminContentAcquisitionController extends Controller
{
    public function licensors(Request $request): JsonResponse
    {
        $this->authorizePermission($request, 'licensing.acquisition.view');
        $filters = $request->validate([
            'search' => ['sometimes', 'string', 'max:120'],
            'status' => ['sometimes', Rule::in(['active', 'inactive'])],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        $query = DB::table('content_acquisition_licensors')->orderBy('legal_name')->orderBy('id');
        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (! empty($filters['search'])) {
            $search = trim($filters['search']);
            $query->where(fn ($builder) => $builder->where('legal_name', 'like', '%'.$search.'%')->orWhere('display_name', 'like', '%'.$search.'%')->orWhere('primary_contact_email', 'like', '%'.$search.'%'));
        }

        return response()->json($query->paginate($filters['per_page'] ?? 50));
    }

    public function storeLicensor(Request $request, AdminAuditLogger $audit): JsonResponse
    {
        $this->authorizePermission($request, 'licensing.acquisition.manage');
        $data = $this->validateLicensor($request);
        $id = (string) Str::uuid7();

        DB::transaction(function () use ($id, $data, $request, $audit): void {
            DB::table('content_acquisition_licensors')->insert($data + [
                'id' => $id, 'status' => 'active', 'created_by' => $request->user()->getKey(),
                'updated_by' => $request->user()->getKey(), 'created_at' => now(), 'updated_at' => now(),
            ]);
            $audit->record($request->user(), 'content_acquisition.licensor.created', 'content_acquisition_licensor', $id, null, $data + ['status' => 'active']);
        }, 3);

        return response()->json(['data' => DB::table('content_acquisition_licensors')->where('id', $id)->first()], 201);
    }

    public function updateLicensor(Request $request, string $licensor, AdminAuditLogger $audit): JsonResponse
    {
        $this->authorizePermission($request, 'licensing.acquisition.manage');
        $data = $this->validateLicensor($request, true);

        $after = DB::transaction(function () use ($request, $licensor, $data, $audit): object {
            $before = DB::table('content_acquisition_licensors')->where('id', $licensor)->lockForUpdate()->first();
            abort_if(! $before, 404);
            $statusReason = trim((string) ($data['status_reason'] ?? ''));
            unset($data['status_reason']);
            if ($before->status !== $data['status'] && mb_strlen($statusReason) < 8) {
                throw ValidationException::withMessages(['status_reason' => ['Provide a reason of at least 8 characters when changing licensor status.']]);
            }
            DB::table('content_acquisition_licensors')->where('id', $licensor)->update($data + [
                'updated_by' => $request->user()->getKey(), 'updated_at' => now(),
            ]);
            $after = DB::table('content_acquisition_licensors')->where('id', $licensor)->first();
            $afterValues = (array) $after;
            if ($before->status !== $after->status) $afterValues['status_reason'] = $statusReason;
            $audit->record($request->user(), 'content_acquisition.licensor.updated', 'content_acquisition_licensor', $licensor, (array) $before, $afterValues);
            return $after;
        }, 3);

        return response()->json(['data' => $after]);
    }

    public function opportunities(Request $request): JsonResponse
    {
        $this->authorizePermission($request, 'licensing.acquisition.view');
        $filters = $request->validate([
            'search' => ['sometimes', 'string', 'max:120'],
            'stage' => ['sometimes', Rule::in(['draft', 'in_review', 'approved_to_negotiate', 'rejected'])],
            'content_type' => ['sometimes', Rule::in(['movie', 'tvshow', 'documentary', 'video', 'short_form', 'other'])],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        $query = DB::table('content_acquisition_opportunities as opportunities')
            ->join('content_acquisition_licensors as licensors', 'licensors.id', '=', 'opportunities.licensor_id')
            ->select('opportunities.*', 'licensors.legal_name as licensor_name', 'licensors.display_name as licensor_display_name')
            ->orderByDesc('opportunities.updated_at')->orderBy('opportunities.id');
        if (! empty($filters['stage'])) $query->where('opportunities.stage', $filters['stage']);
        if (! empty($filters['content_type'])) $query->where('opportunities.content_type', $filters['content_type']);
        if (! empty($filters['search'])) {
            $search = trim($filters['search']);
            $query->where(fn ($builder) => $builder->where('opportunities.content_title', 'like', '%'.$search.'%')
                ->orWhere('opportunities.content_title_bn', 'like', '%'.$search.'%')
                ->orWhere('licensors.legal_name', 'like', '%'.$search.'%')
                ->orWhere('licensors.display_name', 'like', '%'.$search.'%'));
        }
        $page = $query->paginate($filters['per_page'] ?? 50);
        $page->getCollection()->transform(fn ($opportunity): array => $this->opportunityPayload($opportunity));

        return response()->json($page);
    }

    public function storeOpportunity(Request $request, AdminAuditLogger $audit): JsonResponse
    {
        $this->authorizePermission($request, 'licensing.acquisition.manage');
        $data = $this->validateOpportunity($request);
        $id = (string) Str::uuid7();

        DB::transaction(function () use ($id, $data, $request, $audit): void {
            $licensor = DB::table('content_acquisition_licensors')->where('id', $data['licensor_id'])->lockForUpdate()->first();
            abort_if(! $licensor || $licensor->status !== 'active', 422, 'Choose an active licensor.');
            DB::table('content_acquisition_opportunities')->insert($this->opportunityInsert($data) + [
                'id' => $id, 'stage' => 'draft', 'created_by' => $request->user()->getKey(),
                'updated_by' => $request->user()->getKey(), 'created_at' => now(), 'updated_at' => now(),
            ]);
            $audit->record($request->user(), 'content_acquisition.opportunity.created', 'content_acquisition_opportunity', $id, null, $data + ['stage' => 'draft']);
        }, 3);

        return response()->json(['data' => $this->findOpportunity($id)], 201);
    }

    public function updateOpportunity(Request $request, string $opportunity, AdminAuditLogger $audit): JsonResponse
    {
        $this->authorizePermission($request, 'licensing.acquisition.manage');
        $data = $this->validateOpportunity($request);

        $id = DB::transaction(function () use ($request, $opportunity, $data, $audit): string {
            $before = DB::table('content_acquisition_opportunities')->where('id', $opportunity)->lockForUpdate()->first();
            abort_if(! $before, 404);
            abort_unless(in_array($before->stage, ['draft', 'rejected'], true), 409, 'Only draft or rejected opportunities can be edited.');
            $licensor = DB::table('content_acquisition_licensors')->where('id', $data['licensor_id'])->lockForUpdate()->first();
            abort_if(! $licensor || $licensor->status !== 'active', 422, 'Choose an active licensor.');
            DB::table('content_acquisition_opportunities')->where('id', $opportunity)->update($this->opportunityInsert($data) + [
                'stage' => 'draft', 'decision_reason' => null, 'reviewed_by' => null, 'reviewed_at' => null,
                'submitted_by' => null, 'submitted_at' => null, 'updated_by' => $request->user()->getKey(), 'updated_at' => now(),
            ]);
            $audit->record($request->user(), 'content_acquisition.opportunity.updated', 'content_acquisition_opportunity', $opportunity, (array) $before, $data + ['stage' => 'draft']);
            return $opportunity;
        }, 3);

        return response()->json(['data' => $this->findOpportunity($id)]);
    }

    public function submitOpportunity(Request $request, string $opportunity, AdminAuditLogger $audit): JsonResponse
    {
        $this->authorizePermission($request, 'licensing.acquisition.manage');
        $after = DB::transaction(function () use ($request, $opportunity, $audit): object {
            $row = DB::table('content_acquisition_opportunities')->where('id', $opportunity)->lockForUpdate()->first();
            abort_if(! $row, 404);
            abort_unless($row->stage === 'draft', 409, 'Only a draft acquisition opportunity can be submitted.');
            DB::table('content_acquisition_opportunities')->where('id', $opportunity)->update([
                'stage' => 'in_review', 'submitted_by' => $request->user()->getKey(), 'submitted_at' => now(),
                'decision_reason' => null, 'updated_by' => $request->user()->getKey(), 'updated_at' => now(),
            ]);
            $after = DB::table('content_acquisition_opportunities')->where('id', $opportunity)->first();
            $audit->record($request->user(), 'content_acquisition.opportunity.submitted', 'content_acquisition_opportunity', $opportunity, ['stage' => $row->stage], ['stage' => $after->stage]);
            return $after;
        }, 3);

        return response()->json(['data' => $this->opportunityPayload($after)]);
    }

    public function decideOpportunity(Request $request, string $opportunity, AdminAuditLogger $audit): JsonResponse
    {
        $this->authorizePermission($request, 'licensing.acquisition.approve');
        $data = $request->validate([
            'decision' => ['required', Rule::in(['approved_to_negotiate', 'rejected'])],
            'reason' => ['required', 'string', 'min:8', 'max:1000'],
        ]);

        $after = DB::transaction(function () use ($request, $opportunity, $data, $audit): object {
            $before = DB::table('content_acquisition_opportunities')->where('id', $opportunity)->lockForUpdate()->first();
            abort_if(! $before, 404);
            abort_unless($before->stage === 'in_review', 409, 'Only submitted opportunities can be decided.');
            abort_if((string) $before->submitted_by === (string) $request->user()->getKey(), 403, 'A staff member cannot approve their own acquisition submission.');
            if ($data['decision'] === 'approved_to_negotiate') {
                $licensor = DB::table('content_acquisition_licensors')->where('id', $before->licensor_id)->lockForUpdate()->first();
                abort_unless($licensor && $licensor->status === 'active', 409, 'An inactive licensor cannot be approved for negotiation.');
            }
            DB::table('content_acquisition_opportunities')->where('id', $opportunity)->update([
                'stage' => $data['decision'], 'decision_reason' => trim($data['reason']),
                'reviewed_by' => $request->user()->getKey(), 'reviewed_at' => now(),
                'updated_by' => $request->user()->getKey(), 'updated_at' => now(),
            ]);
            $after = DB::table('content_acquisition_opportunities')->where('id', $opportunity)->first();
            $audit->record($request->user(), 'content_acquisition.opportunity.'.$data['decision'], 'content_acquisition_opportunity', $opportunity, ['stage' => $before->stage], ['stage' => $after->stage, 'reason' => $after->decision_reason]);
            return $after;
        }, 3);

        return response()->json(['data' => $this->opportunityPayload($after)]);
    }

    public function negotiationHistory(Request $request, string $opportunity): JsonResponse
    {
        $this->authorizePermission($request, 'licensing.acquisition.view');
        $this->assertNegotiationAllowed($opportunity);

        $actorId = $request->user()->getKey();
        $canViewAllTasks = ExplicitPermission::allows($request->user(), 'admin.tasks.assign');
        $entries = DB::table('content_acquisition_negotiation_logs as logs')
            ->leftJoin('users', 'users.id', '=', 'logs.recorded_by')
            ->leftJoin('admin_tasks as tasks', 'tasks.id', '=', 'logs.follow_up_task_id')
            ->where('logs.opportunity_id', $opportunity)
            ->orderByDesc('logs.created_at')->orderByDesc('logs.id')
            ->limit(100)
            ->get(['logs.id', 'logs.contact_method', 'logs.summary', 'logs.follow_up', 'logs.follow_up_task_id', 'logs.created_at', 'tasks.created_by as task_creator_id', 'tasks.assigned_to as task_assignee_id', DB::raw("NULLIF(TRIM(CONCAT(COALESCE(users.first_name, ''), ' ', COALESCE(users.last_name, ''))), '') as recorder_name")])
            ->map(function (object $entry) use ($actorId, $canViewAllTasks): array {
                $canViewTask = $canViewAllTasks || (int) $entry->task_creator_id === (int) $actorId || (int) $entry->task_assignee_id === (int) $actorId;
                $payload = (array) $entry;
                unset($payload['task_creator_id'], $payload['task_assignee_id']);
                if (! $canViewTask) $payload['follow_up_task_id'] = null;

                return $payload;
            })->values();

        return response()->json(['data' => $entries, 'idempotency_key' => (string) Str::uuid7()]);
    }

    public function recordNegotiation(Request $request, string $opportunity, AdminTaskService $tasks, AdminAuditLogger $audit): JsonResponse
    {
        $this->authorizePermission($request, 'licensing.acquisition.manage');
        $data = $request->validate([
            'idempotency_key' => ['required', 'uuid'],
            'contact_method' => ['required', Rule::in(['email', 'phone', 'meeting', 'other'])],
            'summary' => ['required', 'string', 'min:8', 'max:5000'],
            'follow_up' => ['nullable', 'string', 'max:5000'],
            'create_follow_up_task' => ['sometimes', 'boolean'],
        ]);
        if (($data['create_follow_up_task'] ?? false) && empty($data['follow_up'])) {
            throw ValidationException::withMessages(['follow_up' => ['Add follow-up details before creating a task.']]);
        }
        $id = (string) Str::uuid7();
        $idempotencyKey = strtolower($data['idempotency_key']);
        $requestHash = hash('sha256', json_encode([
            'contact_method' => $data['contact_method'],
            'summary' => trim($data['summary']),
            'follow_up' => trim((string) ($data['follow_up'] ?? '')),
            'create_follow_up_task' => (bool) ($data['create_follow_up_task'] ?? false),
        ], JSON_THROW_ON_ERROR));

        [$entry, $created] = DB::transaction(function () use ($request, $opportunity, $data, $id, $idempotencyKey, $requestHash, $tasks, $audit): array {
            $opportunityRow = $this->assertNegotiationAllowed($opportunity, true);
            $existing = DB::table('content_acquisition_negotiation_logs')
                ->where('opportunity_id', $opportunity)->where('idempotency_key', $idempotencyKey)
                ->first(['id', 'opportunity_id', 'idempotency_key', 'request_hash', 'contact_method', 'summary', 'follow_up', 'follow_up_task_id', 'created_at', 'updated_at']);
            if ($existing) {
                abort_unless(is_string($existing->request_hash) && hash_equals($existing->request_hash, $requestHash), 409, 'This idempotency key was already used for a different negotiation update.');
                unset($existing->idempotency_key, $existing->request_hash);
                return [$existing, false];
            }

            $taskId = null;
            if ($data['create_follow_up_task'] ?? false) {
                $task = $tasks->create($request->user(), [
                    'title' => 'Acquisition follow-up: '.mb_substr($opportunityRow->content_title, 0, 130),
                    'description' => "Acquisition opportunity {$opportunity}\n\n".trim($data['follow_up']),
                    'priority' => 'normal',
                    'assigned_to' => $request->user()->getKey(),
                ], $audit);
                $taskId = $task['id'];
            }
            $timestamp = now('UTC');
            DB::table('content_acquisition_negotiation_logs')->insert([
                'id' => $id,
                'opportunity_id' => $opportunity,
                'idempotency_key' => $idempotencyKey,
                'request_hash' => $requestHash,
                'contact_method' => $data['contact_method'],
                'summary' => trim($data['summary']),
                'follow_up' => isset($data['follow_up']) ? trim($data['follow_up']) : null,
                'follow_up_task_id' => $taskId,
                'recorded_by' => $request->user()->getKey(),
                'created_at' => $timestamp,
                'updated_at' => $timestamp,
            ]);
            $audit->record($request->user(), 'content_acquisition.negotiation.recorded', 'content_acquisition_opportunity', $opportunity, null, [
                'negotiation_log_id' => $id,
                'contact_method' => $data['contact_method'],
            ]);

            return [DB::table('content_acquisition_negotiation_logs')->where('id', $id)->first([
                'id', 'opportunity_id', 'contact_method', 'summary', 'follow_up', 'follow_up_task_id', 'created_at', 'updated_at',
            ]), true];
        }, 3);

        return response()->json(['data' => $entry], $created ? 201 : 200);
    }

    private function assertNegotiationAllowed(string $opportunity, bool $lock = false): object
    {
        $query = DB::table('content_acquisition_opportunities')->where('id', $opportunity);
        if ($lock) $query->lockForUpdate();
        $row = $query->first();
        abort_if(! $row, 404);
        abort_unless($row->stage === 'approved_to_negotiate', 409, 'Negotiation history is available only after independent approval to negotiate.');

        return $row;
    }

    private function validateLicensor(Request $request, bool $updating = false): array
    {
        return $request->validate([
            'legal_name' => ['required', 'string', 'min:2', 'max:180'],
            'display_name' => ['nullable', 'string', 'max:180'],
            'country_code' => ['nullable', 'string', 'size:2', 'regex:/^[A-Z]{2}$/', Rule::exists('countries', 'code')->where(fn ($query) => $query->where('status', 1)->whereNull('deleted_at'))],
            'primary_contact_name' => ['nullable', 'string', 'max:160'],
            'primary_contact_email' => ['nullable', 'email', 'max:254'],
            'primary_contact_phone' => ['nullable', 'string', 'max:40'],
            'website_url' => ['nullable', 'url', 'max:2048'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'status' => [$updating ? 'required' : 'prohibited', Rule::in(['active', 'inactive'])],
            'status_reason' => [$updating ? 'sometimes' : 'prohibited', 'nullable', 'string', 'max:1000'],
        ]);
    }

    private function validateOpportunity(Request $request): array
    {
        $data = $request->validate([
            'licensor_id' => ['required', 'uuid', 'exists:content_acquisition_licensors,id'],
            'content_type' => ['required', Rule::in(['movie', 'tvshow', 'documentary', 'video', 'short_form', 'other'])],
            'content_title' => ['required', 'string', 'min:1', 'max:255'],
            'content_title_bn' => ['nullable', 'string', 'max:255'],
            'synopsis' => ['nullable', 'string', 'max:15000'],
            'proposal_rationale' => ['required', 'string', 'min:8', 'max:5000'],
            'original_language' => ['nullable', 'string', 'max:12'],
            'territory_codes' => ['nullable', 'array', 'max:249'],
            'territory_codes.*' => ['required', 'string', 'size:2', 'regex:/^[A-Z]{2}$/', 'distinct:strict', Rule::exists('countries', 'code')->where(fn ($query) => $query->where('status', 1)->whereNull('deleted_at'))],
            'proposed_rights_start_date' => ['nullable', 'date'],
            'proposed_rights_end_date' => ['nullable', 'date'],
        ]);
        if (! empty($data['proposed_rights_start_date']) && ! empty($data['proposed_rights_end_date']) && $data['proposed_rights_end_date'] < $data['proposed_rights_start_date']) {
            throw ValidationException::withMessages(['proposed_rights_end_date' => ['The proposed end date must be on or after the proposed start date.']]);
        }

        return $data;
    }

    private function opportunityInsert(array $data): array
    {
        $data['territory_codes'] = isset($data['territory_codes']) ? json_encode(array_values($data['territory_codes']), JSON_THROW_ON_ERROR) : null;
        $data['content_title_bn'] ??= null;
        $data['synopsis'] ??= null;
        $data['original_language'] ??= null;
        $data['proposed_rights_start_date'] ??= null;
        $data['proposed_rights_end_date'] ??= null;

        return $data;
    }

    private function findOpportunity(string $id): array
    {
        $row = DB::table('content_acquisition_opportunities as opportunities')
            ->join('content_acquisition_licensors as licensors', 'licensors.id', '=', 'opportunities.licensor_id')
            ->select('opportunities.*', 'licensors.legal_name as licensor_name', 'licensors.display_name as licensor_display_name')
            ->where('opportunities.id', $id)->first();
        abort_if(! $row, 404);

        return $this->opportunityPayload($row);
    }

    private function opportunityPayload(object $row): array
    {
        $payload = (array) $row;
        $payload['territory_codes'] = is_string($row->territory_codes ?? null) ? json_decode($row->territory_codes, true) : [];
        return $payload;
    }

    private function authorizePermission(Request $request, string $permission): void
    {
        abort_unless(ExplicitPermission::allows($request->user(), $permission), 403);
    }
}
