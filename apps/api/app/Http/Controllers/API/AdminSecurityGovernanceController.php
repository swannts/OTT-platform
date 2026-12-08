<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Rbac\AdminAuditLogger;
use App\Support\Rbac\ExplicitPermission;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AdminSecurityGovernanceController extends Controller
{
    public function overview(Request $request): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'security.governance.view'), 403);

        return response()->json([
            'data' => [
                'mfa_enforced' => (bool) \App\Models\Setting::get('admin_mfa_enforced', '0'),
                'temporary_permissions' => DB::table('admin_temporary_permissions as tp')
                    ->leftJoin('users as u', 'u.id', '=', 'tp.grantee_id')
                    ->select('tp.*', 'u.email as grantee_email')
                    ->orderByDesc('tp.created_at')->limit(50)->get(),
                'delegations' => DB::table('admin_approval_delegations as d')
                    ->leftJoin('users as delegator', 'delegator.id', '=', 'd.delegator_id')
                    ->leftJoin('users as delegate', 'delegate.id', '=', 'd.delegate_id')
                    ->select('d.*', 'delegator.email as delegator_email', 'delegate.email as delegate_email')
                    ->orderByDesc('d.created_at')->limit(50)->get(),
                'access_reviews' => DB::table('admin_access_reviews as ar')
                    ->leftJoin('users as u', 'u.id', '=', 'ar.subject_staff_id')
                    ->select('ar.*', 'u.email as staff_email')
                    ->orderByDesc('ar.reviewed_at')->limit(50)->get(),
                'security_cases' => DB::table('admin_security_cases')->orderByDesc('created_at')->limit(50)->get(),
                'active_staff_sessions' => DB::table('personal_access_tokens as t')
                    ->join('users as u', 'u.id', '=', 't.tokenable_id')
                    ->where('t.tokenable_type', User::class)
                    ->whereExists(function ($q): void {
                        $q->selectRaw('1')->from('model_has_roles')->whereColumn('model_has_roles.model_id', 'u.id');
                    })
                    ->orderByDesc('t.last_used_at')->limit(50)
                    ->get(['t.id', 't.name', 't.last_used_at', 't.created_at', 'u.id as user_id', 'u.email']),
            ],
        ]);
    }

    public function updateMfaPolicy(Request $request, AdminAuditLogger $audit): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'security.governance.manage'), 403);
        $data = $request->validate(['mfa_enforced' => ['required', 'boolean']]);

        \App\Models\Setting::updateOrCreate(
            ['name' => 'admin_mfa_enforced'],
            ['val' => $data['mfa_enforced'] ? '1' : '0', 'type' => 'string', 'datatype' => 'misc', 'updated_by' => $request->user()->getKey()]
        );
        $audit->record($request->user(), 'security.mfa_policy.updated', 'setting', 'admin_mfa_enforced', null, $data);

        return response()->json(['data' => ['mfa_enforced' => (bool) $data['mfa_enforced']]]);
    }

    public function revokeStaffSession(Request $request, int $tokenId, AdminAuditLogger $audit): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'security.governance.manage'), 403);
        $deleted = DB::table('personal_access_tokens')->where('id', $tokenId)->delete();
        abort_unless($deleted > 0, 404);
        $audit->record($request->user(), 'security.staff_session.revoked', 'personal_access_token', $tokenId, null, []);

        return response()->json(['message' => 'Privileged session revoked.']);
    }

    public function requestTemporaryPermission(Request $request, AdminAuditLogger $audit): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'security.governance.manage'), 403);
        $data = $request->validate([
            'grantee_id' => ['required', 'integer', 'exists:users,id'],
            'permission' => ['required', 'string', 'max:120'],
            'department_scope' => ['sometimes', 'nullable', 'string', 'max:64'],
            'expires_at' => ['required', 'date', 'after:now'],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ]);

        $id = (string) Str::uuid7();
        $now = now('UTC');
        DB::table('admin_temporary_permissions')->insert([
            'id' => $id,
            'grantee_id' => (int) $data['grantee_id'],
            'permission' => trim($data['permission']),
            'department_scope' => $data['department_scope'] ?? null,
            'expires_at' => date('Y-m-d H:i:s', strtotime((string) $data['expires_at'])),
            'reason' => trim($data['reason']),
            'status' => 'pending_approval',
            'requested_by' => $request->user()->getKey(),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $audit->record($request->user(), 'security.temp_permission.requested', 'admin_temporary_permission', $id, null, $data);

        return response()->json(['data' => DB::table('admin_temporary_permissions')->where('id', $id)->first()], 201);
    }

    public function approveTemporaryPermission(Request $request, string $grant, AdminAuditLogger $audit): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'security.governance.approve'), 403);
        $updated = DB::transaction(function () use ($grant, $request, $audit): object {
            $row = DB::table('admin_temporary_permissions')->where('id', $grant)->lockForUpdate()->first();
            abort_unless((bool) $row, 404);
            abort_if((int) $row->requested_by === (int) $request->user()->getKey(), 403, 'Independent approver required.');
            DB::table('admin_temporary_permissions')->where('id', $grant)->update([
                'status' => 'active',
                'approved_by' => $request->user()->getKey(),
                'approved_at' => now('UTC'),
                'updated_at' => now('UTC'),
            ]);
            $audit->record($request->user(), 'security.temp_permission.approved', 'admin_temporary_permission', $grant, ['status' => $row->status], ['status' => 'active']);

            return DB::table('admin_temporary_permissions')->where('id', $grant)->first();
        }, 3);

        return response()->json(['data' => $updated]);
    }

    public function storeDelegation(Request $request, AdminAuditLogger $audit): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'security.governance.manage'), 403);
        $data = $request->validate([
            'delegator_id' => ['required', 'integer', 'exists:users,id'],
            'delegate_id' => ['required', 'integer', 'exists:users,id', 'different:delegator_id'],
            'domain' => ['required', 'string', 'max:64'],
            'starts_at' => ['required', 'date'],
            'expires_at' => ['required', 'date', 'after:starts_at'],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ]);

        $id = (string) Str::uuid7();
        $now = now('UTC');
        DB::table('admin_approval_delegations')->insert([
            'id' => $id,
            'delegator_id' => (int) $data['delegator_id'],
            'delegate_id' => (int) $data['delegate_id'],
            'domain' => trim($data['domain']),
            'starts_at' => date('Y-m-d H:i:s', strtotime((string) $data['starts_at'])),
            'expires_at' => date('Y-m-d H:i:s', strtotime((string) $data['expires_at'])),
            'reason' => trim($data['reason']),
            'status' => 'active',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $audit->record($request->user(), 'security.delegation.created', 'admin_approval_delegation', $id, null, $data);

        return response()->json(['data' => DB::table('admin_approval_delegations')->where('id', $id)->first()], 201);
    }

    public function recordAccessReview(Request $request, AdminAuditLogger $audit): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'security.governance.approve'), 403);
        $data = $request->validate([
            'subject_staff_id' => ['required', 'integer', 'exists:users,id'],
            'decision' => ['required', 'in:certified,revoke_required'],
            'notes' => ['required', 'string', 'min:5', 'max:500'],
        ]);

        $id = (string) Str::uuid7();
        $now = now('UTC');
        DB::table('admin_access_reviews')->insert([
            'id' => $id,
            'subject_staff_id' => (int) $data['subject_staff_id'],
            'decision' => $data['decision'],
            'notes' => trim($data['notes']),
            'reviewed_by' => $request->user()->getKey(),
            'reviewed_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $audit->record($request->user(), 'security.access_review.recorded', 'admin_access_review', $id, null, $data);

        return response()->json(['data' => DB::table('admin_access_reviews')->where('id', $id)->first()], 201);
    }

    public function storeSecurityCase(Request $request, AdminAuditLogger $audit): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'security.governance.manage'), 403);
        $data = $request->validate([
            'case_type' => ['required', 'in:fraud,account_takeover,abuse,payment_risk'],
            'severity' => ['required', 'in:low,medium,high,critical'],
            'subject_user_id' => ['sometimes', 'nullable', 'integer', 'exists:users,id'],
            'assigned_to' => ['sometimes', 'nullable', 'integer', 'exists:users,id'],
            'summary' => ['required', 'string', 'min:5', 'max:500'],
        ]);

        $id = (string) Str::uuid7();
        $now = now('UTC');
        DB::table('admin_security_cases')->insert([
            'id' => $id,
            'case_type' => $data['case_type'],
            'severity' => $data['severity'],
            'status' => 'open',
            'subject_user_id' => $data['subject_user_id'] ?? null,
            'assigned_to' => $data['assigned_to'] ?? null,
            'summary' => trim($data['summary']),
            'opened_by' => $request->user()->getKey(),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $audit->record($request->user(), 'security.case.opened', 'admin_security_case', $id, null, $data);

        return response()->json(['data' => DB::table('admin_security_cases')->where('id', $id)->first()], 201);
    }

    public function resolveSecurityCase(Request $request, string $caseId, AdminAuditLogger $audit): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'security.governance.approve'), 403);
        $data = $request->validate([
            'status' => ['required', 'in:investigating,resolved,dismissed'],
            'resolution_note' => ['required', 'string', 'min:5', 'max:1000'],
        ]);

        $now = now('UTC');
        DB::table('admin_security_cases')->where('id', $caseId)->update([
            'status' => $data['status'],
            'resolution_note' => trim($data['resolution_note']),
            'resolved_by' => in_array($data['status'], ['resolved', 'dismissed'], true) ? $request->user()->getKey() : null,
            'resolved_at' => in_array($data['status'], ['resolved', 'dismissed'], true) ? $now : null,
            'updated_at' => $now,
        ]);
        $audit->record($request->user(), 'security.case.updated', 'admin_security_case', $caseId, null, $data);

        return response()->json(['data' => DB::table('admin_security_cases')->where('id', $caseId)->first()]);
    }
}
