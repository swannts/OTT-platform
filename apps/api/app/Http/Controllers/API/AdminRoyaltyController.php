<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Services\Finance\RoyaltyService;
use App\Support\Rbac\AdminAuditLogger;
use App\Support\Rbac\ExplicitPermission;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AdminRoyaltyController extends Controller
{
    public function rules(Request $request): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'finance.royalties.view'), 403);
        $rows = DB::table('royalty_rules as r')
            ->leftJoin('commercial_partners as p', 'p.id', '=', 'r.partner_id')
            ->select('r.*', 'p.display_name as partner_name')
            ->orderByDesc('r.created_at')
            ->paginate(25);

        return response()->json($rows);
    }

    public function storeRule(Request $request, AdminAuditLogger $audit): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'finance.royalties.manage'), 403);
        $data = $request->validate([
            'partner_id' => ['required', 'uuid', 'exists:commercial_partners,id'],
            'content_type' => ['sometimes', 'nullable', 'in:movie,tvshow,episode,video'],
            'content_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'licensing_model' => ['required', 'in:fixed_fee,revenue_share,minimum_guarantee'],
            'percentage_bps' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:10000'],
            'fixed_fee_minor' => ['sometimes', 'integer', 'min:0'],
            'minimum_guarantee_minor' => ['sometimes', 'integer', 'min:0'],
            'currency' => ['sometimes', 'string', 'size:3'],
            'allocation_rule' => ['sometimes', 'string', 'max:64'],
            'effective_from' => ['required', 'date'],
            'effective_to' => ['sometimes', 'nullable', 'date', 'after_or_equal:effective_from'],
        ]);

        if (in_array($data['licensing_model'], ['revenue_share', 'minimum_guarantee'], true) && ! isset($data['percentage_bps'])) {
            abort(422, 'Explicit contractual percentage_bps is required for revenue share or minimum guarantee rules.');
        }
        if (empty($data['content_type']) !== empty($data['content_id'])) {
            abort(422, 'Both content_type and content_id must be provided together when scoping a rule to content.');
        }

        $id = (string) Str::uuid7();
        $rule = DB::transaction(function () use ($id, $data, $request, $audit): object {
            // Serialize version allocation on the partner row so concurrent rule
            // submissions cannot receive the same historical version number.
            $partner = DB::table('commercial_partners')->where('id', $data['partner_id'])->lockForUpdate()->first();
            abort_unless((bool) $partner, 422, 'The selected commercial partner no longer exists.');
            $latestVersion = (int) DB::table('royalty_rules')
                ->where('partner_id', $data['partner_id'])
                ->max('rule_version');

            $now = now('UTC');
            DB::table('royalty_rules')->insert([
                'id' => $id,
                'partner_id' => $data['partner_id'],
                'content_type' => $data['content_type'] ?? null,
                'content_id' => $data['content_id'] ?? null,
                'rule_version' => $latestVersion + 1,
                'licensing_model' => $data['licensing_model'],
                'percentage_bps' => $data['percentage_bps'] ?? null,
                'fixed_fee_minor' => (int) ($data['fixed_fee_minor'] ?? 0),
                'minimum_guarantee_minor' => (int) ($data['minimum_guarantee_minor'] ?? 0),
                'currency' => strtoupper($data['currency'] ?? 'BDT'),
                'allocation_rule' => $data['allocation_rule'] ?? 'contract_explicit',
                'effective_from' => $data['effective_from'],
                'effective_to' => $data['effective_to'] ?? null,
                'status' => 'draft',
                'created_by' => $request->user()->getKey(),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $audit->record($request->user(), 'finance.royalty.rule_created', 'royalty_rule', $id, null, $data);

            return DB::table('royalty_rules')->where('id', $id)->first();
        }, 3);

        return response()->json(['data' => $rule], 201);
    }

    public function approveRule(Request $request, string $rule, AdminAuditLogger $audit): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'finance.royalties.approve'), 403);
        $updated = DB::transaction(function () use ($rule, $request, $audit): object {
            $row = DB::table('royalty_rules')->where('id', $rule)->lockForUpdate()->first();
            abort_unless((bool) $row, 404);
            abort_if((int) $row->created_by === (int) $request->user()->getKey(), 403, 'Independent reviewer required.');
            abort_unless($row->status === 'draft', 409, 'Only draft rules can be approved.');
            DB::table('commercial_partners')->where('id', $row->partner_id)->lockForUpdate()->first();

            $previousRules = DB::table('royalty_rules')
                ->where('partner_id', $row->partner_id)
                ->where('id', '!=', $rule)
                ->where('status', 'approved')
                ->when($row->content_type, fn ($q) => $q->where('content_type', $row->content_type)->where('content_id', $row->content_id))
                ->when(! $row->content_type, fn ($q) => $q->whereNull('content_type')->whereNull('content_id'))
                ->orderBy('id')
                ->lockForUpdate()
                ->get();
            $newEffectiveFrom = \Illuminate\Support\Carbon::parse((string) $row->effective_from, 'UTC');
            foreach ($previousRules as $previous) {
                $endBeforeNextRule = $newEffectiveFrom->copy()->subDay()->toDateString();
                $previousEffectiveTo = $previous->effective_to
                    ? min((string) $previous->effective_to, $endBeforeNextRule)
                    : $endBeforeNextRule;
                DB::table('royalty_rules')->where('id', $previous->id)->update([
                    'status' => 'superseded',
                    'effective_to' => $previousEffectiveTo,
                    'updated_at' => now('UTC'),
                ]);
            }

            DB::table('royalty_rules')->where('id', $rule)->update([
                'status' => 'approved',
                'approved_by' => $request->user()->getKey(),
                'approved_at' => now('UTC'),
                'updated_at' => now('UTC'),
            ]);
            $audit->record($request->user(), 'finance.royalty.rule_approved', 'royalty_rule', $rule, ['status' => 'draft'], ['status' => 'approved']);

            return DB::table('royalty_rules')->where('id', $rule)->first();
        }, 3);

        return response()->json(['data' => $updated]);
    }

    public function statements(Request $request): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'finance.royalties.view'), 403);
        $rows = DB::table('royalty_statements as s')
            ->leftJoin('commercial_partners as p', 'p.id', '=', 's.partner_id')
            ->select('s.*', 'p.display_name as partner_name')
            ->orderByDesc('s.created_at')
            ->paginate(25);

        return response()->json($rows);
    }

    public function generateStatement(Request $request, RoyaltyService $royalties): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'finance.royalties.manage'), 403);
        $data = $request->validate([
            'rule_id' => ['required', 'uuid'],
            'period' => ['required', 'regex:/^\d{4}-\d{2}$/'],
            'deductions_minor' => ['sometimes', 'integer', 'min:0'],
        ]);

        return response()->json(['data' => $royalties->generateStatement($request->user(), $data['rule_id'], $data['period'], (int) ($data['deductions_minor'] ?? 0))], 201);
    }

    public function approveAndSettleStatement(Request $request, string $statement, AdminAuditLogger $audit): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'finance.royalties.approve'), 403);
        $data = $request->validate([
            'action' => ['required', 'in:approve,settle'],
            'settlement_reference' => ['required_if:action,settle', 'nullable', 'string', 'max:120'],
        ]);

        $updated = DB::transaction(function () use ($statement, $data, $request, $audit): object {
            $row = DB::table('royalty_statements')->where('id', $statement)->lockForUpdate()->first();
            abort_unless((bool) $row, 404);
            if ($data['action'] === 'approve') {
                abort_if((int) $row->generated_by === (int) $request->user()->getKey(), 403, 'Independent approver required.');
                abort_unless($row->status === 'pending_approval', 409, 'Statement is not pending approval.');
                DB::table('royalty_statements')->where('id', $statement)->update([
                    'status' => 'approved',
                    'approved_by' => $request->user()->getKey(),
                    'approved_at' => now('UTC'),
                    'updated_at' => now('UTC'),
                ]);
            } else {
                abort_unless($row->status === 'approved', 409, 'Statement must be approved before settlement.');
                DB::table('royalty_statements')->where('id', $statement)->update([
                    'status' => 'settled',
                    'settled_at' => now('UTC'),
                    'settlement_reference' => trim((string) $data['settlement_reference']),
                    'updated_at' => now('UTC'),
                ]);
            }
            $audit->record($request->user(), 'finance.royalty.statement_'.$data['action'], 'royalty_statement', $statement, ['status' => $row->status], ['status' => $data['action']]);

            return DB::table('royalty_statements')->where('id', $statement)->first();
        }, 3);

        return response()->json(['data' => $updated]);
    }

    public function addAdjustment(Request $request, string $statement, AdminAuditLogger $audit): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'finance.royalties.manage'), 403);
        $data = $request->validate([
            'amount_minor' => ['required', 'integer'],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ]);

        $updated = DB::transaction(function () use ($statement, $data, $request, $audit): object {
            $row = DB::table('royalty_statements')->where('id', $statement)->lockForUpdate()->first();
            abort_unless((bool) $row, 404);
            abort_if($row->status === 'settled', 409, 'Settled statements are immutable.');

            $adjId = (string) Str::uuid7();
            DB::table('royalty_adjustments')->insert([
                'id' => $adjId,
                'statement_id' => $statement,
                'amount_minor' => (int) $data['amount_minor'],
                'currency' => $row->currency,
                'reason' => trim($data['reason']),
                'created_by' => $request->user()->getKey(),
                'created_at' => now('UTC'),
                'updated_at' => now('UTC'),
            ]);
            $newAdj = (int) $row->adjustments_minor + (int) $data['amount_minor'];
            $newNet = max(0, (int) $row->calculated_royalty_minor + $newAdj);
            DB::table('royalty_statements')->where('id', $statement)->update([
                'adjustments_minor' => $newAdj,
                'net_payable_minor' => $newNet,
                'updated_at' => now('UTC'),
            ]);
            $audit->record($request->user(), 'finance.royalty.adjustment_added', 'royalty_statement', $statement, null, $data);

            return DB::table('royalty_statements')->where('id', $statement)->first();
        }, 3);

        return response()->json(['data' => $updated]);
    }

    public function disputes(Request $request): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'finance.royalties.view'), 403);

        return response()->json(DB::table('royalty_disputes')->orderByDesc('created_at')->paginate(25));
    }

    public function storeDispute(Request $request, AdminAuditLogger $audit): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'finance.royalties.manage'), 403);
        $data = $request->validate([
            'partner_id' => ['required', 'uuid', 'exists:commercial_partners,id'],
            'statement_id' => ['sometimes', 'nullable', 'uuid', 'exists:royalty_statements,id'],
            'summary' => ['required', 'string', 'min:5', 'max:500'],
        ]);

        $id = (string) Str::uuid7();
        $now = now('UTC');
        DB::table('royalty_disputes')->insert([
            'id' => $id,
            'partner_id' => $data['partner_id'],
            'statement_id' => $data['statement_id'] ?? null,
            'summary' => trim($data['summary']),
            'status' => 'open',
            'opened_by' => $request->user()->getKey(),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $audit->record($request->user(), 'finance.royalty.dispute_opened', 'royalty_dispute', $id, null, $data);

        return response()->json(['data' => DB::table('royalty_disputes')->where('id', $id)->first()], 201);
    }

    public function saveAcquisitionCommercials(Request $request, string $opportunity, AdminAuditLogger $audit): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'licensing.acquisition.manage'), 403);
        $data = $request->validate([
            'budget_minor' => ['required', 'integer', 'min:0'],
            'approved_cost_minor' => ['sometimes', 'integer', 'min:0'],
            'currency' => ['sometimes', 'string', 'size:3'],
            'signed_contract_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'licensor_document_ref' => ['sometimes', 'nullable', 'string', 'max:255'],
            'obligations' => ['sometimes', 'nullable', 'array'],
        ]);

        $now = now('UTC');
        $existing = DB::table('content_acquisition_commercials')->where('opportunity_id', $opportunity)->first();
        if ($existing) {
            DB::table('content_acquisition_commercials')->where('id', $existing->id)->update([
                'budget_minor' => (int) $data['budget_minor'],
                'approved_cost_minor' => (int) ($data['approved_cost_minor'] ?? $existing->approved_cost_minor),
                'currency' => strtoupper($data['currency'] ?? $existing->currency),
                'signed_contract_id' => $data['signed_contract_id'] ?? $existing->signed_contract_id,
                'licensor_document_ref' => $data['licensor_document_ref'] ?? $existing->licensor_document_ref,
                'contract_version' => (int) $existing->contract_version + 1,
                'obligations' => isset($data['obligations']) ? json_encode($data['obligations']) : $existing->obligations,
                'approval_status' => 'pending_approval',
                'submitted_by' => $request->user()->getKey(),
                'updated_at' => $now,
            ]);
            $id = $existing->id;
        } else {
            $id = (string) Str::uuid7();
            DB::table('content_acquisition_commercials')->insert([
                'id' => $id,
                'opportunity_id' => $opportunity,
                'budget_minor' => (int) $data['budget_minor'],
                'approved_cost_minor' => (int) ($data['approved_cost_minor'] ?? 0),
                'currency' => strtoupper($data['currency'] ?? 'BDT'),
                'signed_contract_id' => $data['signed_contract_id'] ?? null,
                'licensor_document_ref' => $data['licensor_document_ref'] ?? null,
                'contract_version' => 1,
                'obligations' => isset($data['obligations']) ? json_encode($data['obligations']) : null,
                'approval_status' => 'pending_approval',
                'submitted_by' => $request->user()->getKey(),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
        $audit->record($request->user(), 'licensing.acquisition.commercials_saved', 'content_acquisition_commercial', $id, null, $data);

        return response()->json(['data' => DB::table('content_acquisition_commercials')->where('id', $id)->first()]);
    }

    public function approveAcquisitionCommercials(Request $request, string $opportunity, AdminAuditLogger $audit): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'licensing.acquisition.approve'), 403);
        $updated = DB::transaction(function () use ($opportunity, $request, $audit): object {
            $row = DB::table('content_acquisition_commercials')->where('opportunity_id', $opportunity)->lockForUpdate()->first();
            abort_unless((bool) $row, 404);
            abort_if((int) $row->submitted_by === (int) $request->user()->getKey(), 403, 'Independent approver required.');
            DB::table('content_acquisition_commercials')->where('id', $row->id)->update([
                'approval_status' => 'approved',
                'approved_by' => $request->user()->getKey(),
                'approved_at' => now('UTC'),
                'updated_at' => now('UTC'),
            ]);
            $audit->record($request->user(), 'licensing.acquisition.commercials_approved', 'content_acquisition_commercial', $row->id, ['approval_status' => $row->approval_status], ['approval_status' => 'approved']);

            return DB::table('content_acquisition_commercials')->where('id', $row->id)->first();
        }, 3);

        return response()->json(['data' => $updated]);
    }
}
