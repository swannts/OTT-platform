<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Support\Rbac\AdminAuditLogger;
use App\Support\Rbac\ExplicitPermission;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Modules\Entertainment\Models\Entertainment;
use Modules\Episode\Models\Episode;
use Modules\Video\Models\Video;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class AdminContentRightsController extends Controller
{
    private const MODELS = ['entertainment' => Entertainment::class, 'episode' => Episode::class, 'video' => Video::class];

    public function index(Request $request): JsonResponse
    {
        $this->authorizePermission($request, 'content.view');
        $filters = $request->validate([
            'content_type' => ['sometimes', Rule::in(array_keys(self::MODELS))],
            'content_id' => ['sometimes', 'string', 'max:64'], 'expiring_days' => ['sometimes', 'integer', 'min:1', 'max:365'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        $query = DB::table('content_rights_contracts')->orderBy('rights_end_date')->orderByDesc('id');
        if (!empty($filters['content_type'])) $query->where('content_type', $filters['content_type']);
        if (!empty($filters['content_id'])) $query->where('content_id', $filters['content_id']);
        if (!empty($filters['expiring_days'])) $query->where('status', 'active')->whereNotNull('rights_end_date')->whereBetween('rights_end_date', [today(), today()->addDays($filters['expiring_days'])]);
        $page = $query->paginate($filters['per_page'] ?? 50);
        $page->getCollection()->transform(fn ($contract): array => $this->contractPayload($contract));
        return response()->json($page);
    }

    public function store(Request $request, AdminAuditLogger $audit): JsonResponse
    {
        $this->authorizePermission($request, 'content.schedule');
        $data = $this->validateContract($request);
        $id = DB::transaction(function () use ($data, $request): int {
            $this->findContent($data['content_type'], $data['content_id'], true);
            $this->assertNoTerritoryConflict($data);
            return DB::table('content_rights_contracts')->insertGetId($data + [
                'status' => 'active', 'created_by' => $request->user()->getKey(), 'updated_by' => $request->user()->getKey(), 'created_at' => now(), 'updated_at' => now(),
            ]);
        }, 3);
        $contract = DB::table('content_rights_contracts')->find($id);
        $audit->record($request->user(), 'content.rights_contract.created', 'content_rights_contract', $id, null, $this->contractPayload($contract));
        return response()->json(['data' => $this->contractPayload($contract)], 201);
    }

    public function update(Request $request, int $contract, AdminAuditLogger $audit): JsonResponse
    {
        $this->authorizePermission($request, 'content.schedule');
        $before = DB::table('content_rights_contracts')->where('id', $contract)->first();
        abort_if(!$before, 404);
        $data = $this->validateContract($request);
        DB::transaction(function () use ($before, $contract, $data, $request): void {
            $this->findContent($data['content_type'], $data['content_id'], true);
            $this->assertNoTerritoryConflict(array_merge((array) $before, $data), $contract);
            DB::table('content_rights_contracts')->where('id', $contract)->update($data + ['updated_by' => $request->user()->getKey(), 'updated_at' => now()]);
        }, 3);
        $after = DB::table('content_rights_contracts')->find($contract);
        $audit->record($request->user(), 'content.rights_contract.updated', 'content_rights_contract', $contract, $this->contractPayload($before), $this->contractPayload($after));
        return response()->json(['data' => $this->contractPayload($after)]);
    }

    public function deactivate(Request $request, int $contract, AdminAuditLogger $audit): JsonResponse
    {
        $this->authorizePermission($request, 'content.schedule');
        $data = $request->validate([
            'status' => ['sometimes', Rule::in(['inactive', 'terminated'])],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);
        $targetStatus = $data['status'] ?? 'inactive';

        [$before, $after] = DB::transaction(function () use ($contract, $targetStatus, $request): array {
            $before = DB::table('content_rights_contracts')->where('id', $contract)->lockForUpdate()->first();
            abort_if(!$before, 404);
            abort_unless($before->status === 'active', 409, 'Only active contracts can be deactivated.');
            DB::table('content_rights_contracts')->where('id', $contract)->update([
                'status' => $targetStatus,
                'updated_by' => $request->user()->getKey(),
                'updated_at' => now(),
            ]);
            return [$before, DB::table('content_rights_contracts')->find($contract)];
        }, 3);

        $audit->record(
            $request->user(),
            'content.rights_contract.deactivated',
            'content_rights_contract',
            $contract,
            $this->contractPayload($before),
            $this->contractPayload($after) + ['reason' => $data['reason'] ?? null]
        );

        return response()->json(['data' => $this->contractPayload($after)]);
    }

    public function replace(Request $request, int $contract, AdminAuditLogger $audit): JsonResponse
    {
        $this->authorizePermission($request, 'content.schedule');
        $data = $this->validateContract($request);

        [$before, $newId] = DB::transaction(function () use ($contract, $data, $request): array {
            $before = DB::table('content_rights_contracts')->where('id', $contract)->lockForUpdate()->first();
            abort_if(!$before, 404);
            $this->findContent($data['content_type'], $data['content_id'], true);
            $this->assertNoTerritoryConflict($data, $contract);

            if ($before->status === 'active') {
                DB::table('content_rights_contracts')->where('id', $contract)->update([
                    'status' => 'inactive',
                    'updated_by' => $request->user()->getKey(),
                    'updated_at' => now(),
                ]);
            }

            $newId = DB::table('content_rights_contracts')->insertGetId($data + [
                'status' => 'active',
                'created_by' => $request->user()->getKey(),
                'updated_by' => $request->user()->getKey(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return [$before, $newId];
        }, 3);

        $after = DB::table('content_rights_contracts')->find($newId);
        $audit->record(
            $request->user(),
            'content.rights_contract.replaced',
            'content_rights_contract',
            $newId,
            $this->contractPayload($before),
            $this->contractPayload($after) + ['replaced_contract_id' => $contract]
        );

        return response()->json([
            'data' => $this->contractPayload($after),
            'replaced_contract_id' => $contract,
        ], 201);
    }

    public function uploadDocument(Request $request, int $contract, AdminAuditLogger $audit): JsonResponse
    {
        $this->authorizePermission($request, 'content.schedule');
        $request->validate(['document' => ['required', 'file', 'mimes:pdf,doc,docx', 'max:25600']]);
        $record = DB::table('content_rights_contracts')->where('id', $contract)->first();
        abort_if(!$record, 404);
        $path = $request->file('document')->store('content-rights-contracts', 'private');
        $oldPath = $record->document_path;
        DB::table('content_rights_contracts')->where('id', $contract)->update(['document_path' => $path, 'updated_by' => $request->user()->getKey(), 'updated_at' => now()]);
        if ($oldPath) Storage::disk('private')->delete($oldPath);
        $audit->record($request->user(), 'content.rights_contract.document_uploaded', 'content_rights_contract', $contract, ['document_attached' => (bool) $oldPath], ['document_attached' => true]);
        return response()->json(['data' => ['id' => $contract, 'document_attached' => true]]);
    }

    public function downloadDocument(Request $request, int $contract, AdminAuditLogger $audit): StreamedResponse
    {
        $this->authorizePermission($request, 'content.view');
        $record = DB::table('content_rights_contracts')->where('id', $contract)->first();
        abort_if(!$record || !$record->document_path || !Storage::disk('private')->exists($record->document_path), 404);
        $audit->record($request->user(), 'content.rights_contract.document_viewed', 'content_rights_contract', $contract, null, ['document_downloaded' => true]);
        return Storage::disk('private')->download($record->document_path, 'rights-contract-'.$contract.'.'.pathinfo($record->document_path, PATHINFO_EXTENSION));
    }

    private function validateContract(Request $request): array
    {
        $data = $request->validate([
            'content_type' => ['required', Rule::in(array_keys(self::MODELS))],
            'content_id' => ['required', 'string', 'max:64'],
            'licensor' => ['required', 'string', 'max:180'],
            'contract_reference' => ['required', 'string', 'max:120'],
            'rights_start_date' => ['nullable', 'date'], 'rights_end_date' => ['nullable', 'date'],
            'territory_codes' => ['required', 'array', 'min:1', 'max:249'],
            'territory_codes.*' => ['required', 'string', 'size:2', 'regex:/^[A-Z]{2}$/', 'distinct:strict', Rule::exists('countries', 'code')->where(fn ($query) => $query->where('status', 1)->whereNull('deleted_at'))],
            'notes' => ['nullable', 'string', 'max:5000'],
        ]);
        if (!empty($data['rights_start_date']) && !empty($data['rights_end_date']) && $data['rights_end_date'] < $data['rights_start_date']) {
            throw ValidationException::withMessages(['rights_end_date' => ['The rights end date must be on or after the start date.']]);
        }
        $data['territory_codes'] = json_encode(array_values($data['territory_codes']), JSON_THROW_ON_ERROR);
        $data['rights_start_date'] ??= null;
        $data['rights_end_date'] ??= null;
        $data['notes'] ??= null;
        return $data;
    }

    private function assertNoTerritoryConflict(array $data, ?int $except = null): void
    {
        $candidateTerritories = json_decode($data['territory_codes'], true) ?: [];
        $candidates = DB::table('content_rights_contracts')->where('content_type', $data['content_type'])->where('content_id', $data['content_id'])
            ->where('status', 'active')->when($except, fn ($query) => $query->where('id', '!=', $except))
            ->where(fn ($query) => $query->whereNull('rights_end_date')->orWhere('rights_end_date', '>=', $data['rights_start_date'] ?? '1000-01-01'))
            ->where(fn ($query) => $query->whereNull('rights_start_date')->orWhere('rights_start_date', '<=', $data['rights_end_date'] ?? '9999-12-31'))
            ->get(['id', 'territory_codes', 'contract_reference']);
        foreach ($candidates as $candidate) {
            $existing = json_decode((string) $candidate->territory_codes, true) ?: [];
            $overlap = array_values(array_intersect($candidateTerritories, $existing));
            if ($overlap !== []) {
                throw ValidationException::withMessages(['territory_codes' => ['Rights overlap with active contract '.$candidate->contract_reference.' in '.implode(', ', $overlap).'. Resolve the conflicting dates or territories first.']]);
            }
        }
    }

    private function findContent(string $type, string $id, bool $lock = false): void
    {
        $model = self::MODELS[$type] ?? null;
        abort_unless($model, 404);
        $query = $model::query();
        if ($lock) $query->lockForUpdate();
        $query->findOrFail($id);
    }

    private function contractPayload(object $contract): array
    {
        $territories = json_decode((string) $contract->territory_codes, true);
        return [
            'id' => (int) $contract->id, 'content_type' => $contract->content_type, 'content_id' => $contract->content_id,
            'licensor' => $contract->licensor, 'contract_reference' => $contract->contract_reference,
            'rights_start_date' => $contract->rights_start_date, 'rights_end_date' => $contract->rights_end_date,
            'territory_codes' => is_array($territories) ? $territories : [], 'document_attached' => (bool) $contract->document_path,
            'status' => $contract->status, 'notes' => $contract->notes, 'created_at' => $contract->created_at,
        ];
    }

    private function authorizePermission(Request $request, string $permission): void
    {
        abort_unless(ExplicitPermission::allows($request->user(), $permission), 403);
    }
}
