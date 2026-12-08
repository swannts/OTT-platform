<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Governance\AccessReviewCampaignService;
use App\Support\Rbac\AdminAuditLogger;
use App\Support\Rbac\ExplicitPermission;
use App\Support\Security\TotpService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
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
                    ->select('ar.id', 'ar.subject_staff_id', 'ar.decision', 'ar.notes', 'ar.snapshot_hash', 'ar.snapshot_role_count',
                        'ar.snapshot_permission_count', 'ar.reviewed_by', 'ar.reviewed_at', 'u.email as staff_email')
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
        $isStaffToken = DB::table('personal_access_tokens as t')
            ->join('users as u', 'u.id', '=', 't.tokenable_id')
            ->where('t.id', $tokenId)
            ->where('t.tokenable_type', User::class)
            ->whereExists(function ($q): void {
                $q->selectRaw('1')
                    ->from('model_has_roles')
                    ->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
                    ->whereColumn('model_has_roles.model_id', 'u.id')
                    ->where('model_has_roles.model_type', User::class)
                    ->where('roles.is_admin_role', true);
            })
            ->exists();
        abort_unless($isStaffToken, 404, 'Staff session token not found.');

        $deleted = DB::table('personal_access_tokens')->where('id', $tokenId)->delete();
        abort_unless($deleted > 0, 404);
        $audit->record($request->user(), 'security.staff_session.revoked', 'personal_access_token', $tokenId, null, []);

        return response()->json(['message' => 'Privileged session revoked.']);
    }

    public function enrollMfa(Request $request, AdminAuditLogger $audit): JsonResponse
    {
        $user = $request->user();
        $data = $request->validate([
            'current_code' => ['sometimes', 'nullable', 'string', 'min:6', 'max:32'],
        ]);

        $payload = DB::transaction(function () use ($user, $data, $audit): array {
            $existing = DB::table('admin_mfa_enrollments')->where('user_id', $user->getKey())->lockForUpdate()->first();
            $isRotation = (bool) ($existing && $existing->enrolled_at !== null);
            if ($isRotation) {
                $currentCode = trim((string) ($data['current_code'] ?? ''));
                abort_if($currentCode === '', 409, 'MFA is already enrolled. Provide current_code to stage secret rotation.');

                $existingSecret = Crypt::decryptString((string) $existing->totp_secret_encrypted);
                $step = TotpService::verifyCodeAndGetStep($existingSecret, $currentCode);
                $validExisting = $step !== null && ($existing->last_used_totp_step === null || $step > (int) $existing->last_used_totp_step);
                if (! $validExisting && ! empty($existing->recovery_codes_json)) {
                    $hashes = json_decode((string) $existing->recovery_codes_json, true);
                    $candidateHash = hash('sha256', strtoupper($currentCode));
                    $validExisting = is_array($hashes) && in_array($candidateHash, $hashes, true);
                }
                abort_unless($validExisting, 422, 'Current MFA verification code is invalid.');
            }

            $secret = TotpService::generateSecret();
            $recoveryCodes = [];
            $hashedCodes = [];
            for ($i = 0; $i < 6; $i++) {
                $code = strtoupper(Str::random(4).'-'.Str::random(4));
                $recoveryCodes[] = $code;
                $hashedCodes[] = hash('sha256', $code);
            }

            $now = now('UTC');
            if ($existing) {
                // Stage pending secret without overwriting the confirmed secret until confirmMfa succeeds.
                DB::table('admin_mfa_enrollments')->where('id', $existing->id)->update([
                    'pending_totp_secret_encrypted' => Crypt::encryptString($secret),
                    'pending_recovery_codes_json' => json_encode($hashedCodes),
                    'updated_at' => $now,
                ]);
            } else {
                DB::table('admin_mfa_enrollments')->insert([
                    'id' => (string) Str::uuid7(),
                    'user_id' => $user->getKey(),
                    'totp_secret_encrypted' => Crypt::encryptString($secret),
                    'pending_totp_secret_encrypted' => Crypt::encryptString($secret),
                    'last_used_totp_step' => null,
                    'recovery_codes_json' => json_encode($hashedCodes),
                    'pending_recovery_codes_json' => json_encode($hashedCodes),
                    'enrolled_at' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
            $audit->record($user, 'security.mfa.enrollment_staged', User::class, $user->getKey(), null, ['rotation' => $isRotation]);

            return [
                'secret' => $secret,
                'otpauth_uri' => 'otpauth://totp/OTTAdmin:'.rawurlencode((string) $user->email).'?secret='.$secret.'&issuer=OTTAdmin',
                'recovery_codes' => $recoveryCodes,
                'staged_rotation' => $isRotation,
            ];
        }, 3);

        return response()->json(['data' => $payload]);
    }

    public function confirmMfa(Request $request, AdminAuditLogger $audit): JsonResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'min:6', 'max:16']]);
        $user = $request->user();

        DB::transaction(function () use ($user, $data, $request, $audit): void {
            $enrollment = DB::table('admin_mfa_enrollments')->where('user_id', $user->getKey())->lockForUpdate()->first();
            abort_unless((bool) $enrollment, 404, 'MFA enrollment has not been initiated.');

            $encryptedCandidate = ! empty($enrollment->pending_totp_secret_encrypted)
                ? (string) $enrollment->pending_totp_secret_encrypted
                : (string) $enrollment->totp_secret_encrypted;
            $secret = Crypt::decryptString($encryptedCandidate);
            $step = TotpService::verifyCodeAndGetStep($secret, $data['code']);
            abort_if($step === null, 422, 'Invalid TOTP verification code.');

            $isPromotingPending = ! empty($enrollment->pending_totp_secret_encrypted);
            if (! $isPromotingPending && $enrollment->last_used_totp_step !== null && $step <= (int) $enrollment->last_used_totp_step) {
                abort(422, 'This TOTP code has already been used.');
            }

            $now = now('UTC');
            $updates = [
                'enrolled_at' => $now,
                'last_used_totp_step' => $step,
                'last_verified_at' => $now,
                'updated_at' => $now,
            ];
            if ($isPromotingPending) {
                $updates['totp_secret_encrypted'] = $enrollment->pending_totp_secret_encrypted;
                $updates['recovery_codes_json'] = $enrollment->pending_recovery_codes_json ?? $enrollment->recovery_codes_json;
                $updates['pending_totp_secret_encrypted'] = null;
                $updates['pending_recovery_codes_json'] = null;
                DB::table('admin_session_mfa_verifications')->where('user_id', $user->getKey())->delete();
            }

            DB::table('admin_mfa_enrollments')->where('id', $enrollment->id)->update($updates);
            $this->recordSessionMfaVerification($request, $user, 'totp');
            $audit->record($user, 'security.mfa.enrolled', User::class, $user->getKey(), null, ['promoted_staged' => $isPromotingPending]);
        }, 3);

        return response()->json(['message' => 'Staff MFA enrolled and session verified.']);
    }

    public function verifyMfaSession(Request $request, AdminAuditLogger $audit): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'min:6', 'max:32'],
        ]);

        $user = $request->user();
        $method = DB::transaction(function () use ($user, $data, $request, $audit): string {
            $enrollment = DB::table('admin_mfa_enrollments')->where('user_id', $user->getKey())->whereNotNull('enrolled_at')->lockForUpdate()->first();
            abort_unless((bool) $enrollment, 403, 'MFA is not enrolled for this staff account.');

            $secret = Crypt::decryptString((string) $enrollment->totp_secret_encrypted);
            $step = TotpService::verifyCodeAndGetStep($secret, $data['code']);
            $method = 'totp';
            $verified = $step !== null && ($enrollment->last_used_totp_step === null || $step > (int) $enrollment->last_used_totp_step);

            $updates = [];
            if ($verified) {
                $updates['last_used_totp_step'] = $step;
            } elseif (! empty($enrollment->recovery_codes_json)) {
                $hashes = json_decode((string) $enrollment->recovery_codes_json, true);
                $candidateHash = hash('sha256', strtoupper(trim($data['code'])));
                if (is_array($hashes)) {
                    $idx = array_search($candidateHash, $hashes, true);
                    if ($idx !== false) {
                        unset($hashes[$idx]);
                        $updates['recovery_codes_json'] = json_encode(array_values($hashes));
                        $verified = true;
                        $method = 'recovery_code';
                    }
                }
            }

            abort_unless($verified, 422, 'Invalid or already-used MFA verification code.');

            $updates['last_verified_at'] = now('UTC');
            $updates['updated_at'] = now('UTC');
            DB::table('admin_mfa_enrollments')->where('id', $enrollment->id)->update($updates);
            $this->recordSessionMfaVerification($request, $user, $method);
            $audit->record($user, 'security.mfa_session.verified', User::class, $user->getKey(), null, ['method' => $method]);

            return $method;
        }, 3);

        return response()->json(['message' => 'Staff MFA session verified.', 'method' => $method]);
    }

    public function resetStaffMfa(Request $request, int $staffId, AdminAuditLogger $audit): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'security.governance.approve'), 403);
        abort_if($staffId === (int) $request->user()->getKey(), 403, 'An independent administrator is required to reset your MFA.');
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:500']]);

        DB::transaction(function () use ($staffId, $data, $request, $audit): void {
            DB::table('admin_mfa_enrollments')->where('user_id', $staffId)->delete();
            DB::table('admin_session_mfa_verifications')->where('user_id', $staffId)->delete();
            $audit->record($request->user(), 'security.mfa.reset', User::class, $staffId, null, ['reason' => trim($data['reason'])]);
        }, 3);

        return response()->json(['message' => 'Staff MFA enrollment and active MFA sessions reset.']);
    }

    private function recordSessionMfaVerification(Request $request, User $user, string $method): void
    {
        $token = $user->currentAccessToken();
        $tokenId = $token && isset($token->id) ? (int) $token->id : null;
        $sessionId = $request->hasSession() ? $request->session()->getId() : null;
        $now = now('UTC');
        $expiresAt = $now->copy()->addHours(8);

        if ($tokenId !== null) {
            DB::table('admin_session_mfa_verifications')->updateOrInsert(
                ['token_id' => $tokenId],
                ['id' => (string) Str::uuid7(), 'user_id' => $user->getKey(), 'session_id' => null, 'method' => $method, 'verified_at' => $now, 'expires_at' => $expiresAt, 'updated_at' => $now, 'created_at' => $now]
            );
        } elseif ($sessionId !== null) {
            DB::table('admin_session_mfa_verifications')->updateOrInsert(
                ['session_id' => $sessionId],
                ['id' => (string) Str::uuid7(), 'user_id' => $user->getKey(), 'token_id' => null, 'method' => $method, 'verified_at' => $now, 'expires_at' => $expiresAt, 'updated_at' => $now, 'created_at' => $now]
            );
        }
    }

    public function revokeTemporaryPermission(Request $request, string $grant, AdminAuditLogger $audit): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'security.governance.approve'), 403);
        $now = now('UTC');
        $updated = DB::table('admin_temporary_permissions')->where('id', $grant)->whereNull('revoked_at')->update([
            'status' => 'revoked',
            'revoked_at' => $now,
            'updated_at' => $now,
        ]);
        abort_unless($updated > 0, 404);
        $audit->record($request->user(), 'security.temp_permission.revoked', 'admin_temporary_permission', $grant, null, []);

        return response()->json(['message' => 'Temporary permission revoked.']);
    }

    public function revokeDelegation(Request $request, string $delegation, AdminAuditLogger $audit): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'security.governance.manage'), 403);
        $row = DB::table('admin_approval_delegations')->where('id', $delegation)->first();
        abort_unless((bool) $row, 404);
        if ((int) $row->delegator_id !== (int) $request->user()->getKey()) {
            abort_unless(ExplicitPermission::allows($request->user(), 'admin.roles.manage'), 403);
        }
        $now = now('UTC');
        DB::table('admin_approval_delegations')->where('id', $delegation)->update([
            'status' => 'revoked',
            'revoked_at' => $now,
            'updated_at' => $now,
        ]);
        $audit->record($request->user(), 'security.delegation.revoked', 'admin_approval_delegation', $delegation, null, []);

        return response()->json(['message' => 'Approval delegation revoked.']);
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

        $permission = trim($data['permission']);
        $restrictedTemp = ['finance.refunds.approve', 'security.governance.approve', 'admin.permissions.assign', 'admin.roles.manage'];
        abort_if(in_array($permission, $restrictedTemp, true), 422, 'High-privilege approval and RBAC permissions cannot be granted via temporary permissions.');

        $registry = \App\Support\Rbac\RbacRegistry::permissions();
        abort_unless(isset($registry[$permission]), 422, 'Unknown permission identifier.');

        $eligibleStaff = User::query()
            ->whereKey((int) $data['grantee_id'])
            ->where('status', 1)
            ->where('is_banned', 0)
            ->whereHas('roles', fn ($q) => $q->where('roles.is_admin_role', true)->where('roles.is_active', true))
            ->exists();
        abort_unless($eligibleStaff, 422, 'Temporary permissions can only be granted to active staff accounts.');

        if (! empty($data['department_scope'])) {
            $scope = trim((string) $data['department_scope']);
            $inDepartment = DB::table('admin_department_staff as ds')
                ->join('admin_departments as d', 'd.id', '=', 'ds.department_id')
                ->where('ds.user_id', (int) $data['grantee_id'])
                ->where('d.is_active', true)
                ->where(function ($q) use ($scope): void {
                    $q->where('d.slug', $scope)->orWhere('d.id', $scope);
                })
                ->exists();
            abort_unless($inDepartment, 422, 'Grantee must belong to the specified active department scope.');
        }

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
            abort_unless(ExplicitPermission::allows($request->user(), (string) $row->permission), 403, 'Approver cannot grant a permission they do not hold.');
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
            'domain' => ['required', 'in:content,acquisition,media,media_quality,campaigns,refunds,expenses,budgets,partners,pages,faqs,blogs,advertising,privacy'],
            'starts_at' => ['required', 'date'],
            'expires_at' => ['required', 'date', 'after:starts_at'],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ]);

        if ((int) $data['delegator_id'] !== (int) $request->user()->getKey()) {
            abort_unless(ExplicitPermission::allows($request->user(), 'admin.roles.manage'), 403, 'You may only delegate your own approvals unless authorized to manage roles.');
        }

        foreach ([(int) $data['delegator_id'], (int) $data['delegate_id']] as $staffId) {
            $eligible = User::query()
                ->whereKey($staffId)
                ->where('status', 1)
                ->where('is_banned', 0)
                ->whereHas('roles', fn ($q) => $q->where('roles.is_admin_role', true)->where('roles.is_active', true))
                ->exists();
            abort_unless($eligible, 422, 'Both delegator and delegate must be active staff accounts.');
        }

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

    public function recordAccessReview(Request $request, AdminAuditLogger $audit, AccessReviewCampaignService $campaigns): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'security.governance.approve'), 403);
        $data = $request->validate([
            'subject_staff_id' => ['required', 'integer', 'exists:users,id'],
            'decision' => ['required', 'in:certified,revoke_required'],
            'notes' => ['required', 'string', 'min:5', 'max:500'],
            'campaign_id' => ['sometimes', 'nullable', 'uuid', 'exists:admin_access_review_campaigns,id'],
        ]);

        $review = DB::transaction(function () use ($request, $data, $audit, $campaigns): object {
            $subject = User::query()->whereKey((int) $data['subject_staff_id'])->lockForUpdate()->firstOrFail();
            abort_if((int) $subject->getKey() === (int) $request->user()->getKey(), 403, 'Staff may not certify their own access.');
            abort_unless((int) $subject->status === 1 && ! $subject->is_banned
                && $subject->roles()->where('roles.is_admin_role', true)->where('roles.is_active', true)->exists(),
                422, 'Choose an active administrative staff account.');

            $snapshot = $this->accessReviewSnapshot($subject->fresh());
            $snapshotJson = json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            $snapshotHash = hash('sha256', json_encode($this->canonicalizeAccessSnapshot($snapshot), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
            $id = (string) Str::uuid7();
            $now = now('UTC');
            DB::table('admin_access_reviews')->insert([
                'id' => $id,
                'subject_staff_id' => (int) $subject->getKey(),
                'decision' => $data['decision'],
                'notes' => trim($data['notes']),
                'campaign_id' => $data['campaign_id'] ?? null,
                'access_snapshot' => $snapshotJson,
                'snapshot_hash' => $snapshotHash,
                'snapshot_role_count' => count($snapshot['roles']),
                'snapshot_permission_count' => count($snapshot['effective_permissions']),
                'reviewed_by' => $request->user()->getKey(),
                'reviewed_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $audit->record($request->user(), 'security.access_review.recorded', 'admin_access_review', $id, null, [
                'subject_staff_id' => (int) $subject->getKey(), 'decision' => $data['decision'],
                'campaign_id' => $data['campaign_id'] ?? null,
                'snapshot_hash' => $snapshotHash, 'role_count' => count($snapshot['roles']),
                'permission_count' => count($snapshot['effective_permissions']), 'notes' => trim($data['notes']),
            ]);

            if (! empty($data['campaign_id'])) {
                $campaigns->completeItem($request->user(), $data['campaign_id'], (int) $subject->getKey(), $id);
            }

            return DB::table('admin_access_reviews')->where('id', $id)->first();
        }, 3);

        return response()->json(['data' => $review], 201);
    }

    public function accessReviewCampaigns(Request $request, AccessReviewCampaignService $campaigns): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'security.governance.view')
            || ExplicitPermission::allows($request->user(), 'security.governance.manage')
            || ExplicitPermission::allows($request->user(), 'security.governance.approve'), 403);
        return response()->json(['data' => $campaigns->campaigns()]);
    }

    public function assignedAccessReviewItems(Request $request, AccessReviewCampaignService $campaigns): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'security.governance.approve'), 403);
        return response()->json(['data' => $campaigns->assignedItems($request->user())]);
    }

    public function createAccessReviewCampaign(Request $request, AccessReviewCampaignService $campaigns, AdminAuditLogger $audit): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'security.governance.manage'), 403);
        $data = $request->validate([
            'name' => ['required', 'string', 'min:3', 'max:160'],
            'due_at' => ['required', 'date', 'after:now'],
            'subject_staff_ids' => ['required', 'array', 'min:1', 'max:500'],
            'subject_staff_ids.*' => ['required', 'integer', 'distinct', 'exists:users,id'],
            'reviewer_staff_ids' => ['required', 'array', 'min:1', 'max:50'],
            'reviewer_staff_ids.*' => ['required', 'integer', 'distinct', 'exists:users,id'],
        ]);

        return response()->json(['data' => $campaigns->create($request->user(), $data, $audit)], 201);
    }

    public function accessReviewCampaignItems(Request $request, string $campaignId, AccessReviewCampaignService $campaigns): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'security.governance.manage'), 403);
        abort_unless(DB::table('admin_access_review_campaigns')->where('id', $campaignId)->exists(), 404);

        return response()->json(['data' => $campaigns->campaignItems($campaignId), 'events' => $campaigns->campaignEvents($campaignId)]);
    }

    public function reassignAccessReviewCampaignItem(Request $request, string $campaignId, string $itemId, AccessReviewCampaignService $campaigns, AdminAuditLogger $audit): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'security.governance.manage'), 403);
        $data = $request->validate([
            'reviewer_staff_id' => ['required', 'integer', 'exists:users,id'],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ]);
        $campaigns->reassignItem($request->user(), $campaignId, $itemId, (int) $data['reviewer_staff_id'], $data['reason'], $audit);

        return response()->json(['message' => 'Campaign assignment reassigned.']);
    }

    public function waiveAccessReviewCampaignItem(Request $request, string $campaignId, string $itemId, AccessReviewCampaignService $campaigns, AdminAuditLogger $audit): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'security.governance.manage'), 403);
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:500']]);
        $campaigns->waiveItem($request->user(), $campaignId, $itemId, $data['reason'], $audit);

        return response()->json(['message' => 'Campaign assignment waived with an audited reason.']);
    }

    public function accessReviewSubjects(Request $request): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'security.governance.view')
            || ExplicitPermission::allows($request->user(), 'security.governance.manage')
            || ExplicitPermission::allows($request->user(), 'security.governance.approve'), 403);
        $filters = $request->validate([
            'search' => ['sometimes', 'string', 'max:120'],
            'staff_id' => ['sometimes', 'integer', 'exists:users,id'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        $query = User::query()->where('status', 1)->where('is_banned', 0)
            ->where('id', '<>', $request->user()->getKey())
            ->whereHas('roles', fn ($roles) => $roles->where('roles.is_admin_role', true)->where('roles.is_active', true));
        if (! empty($filters['staff_id'])) $query->whereKey((int) $filters['staff_id']);
        if (! empty($filters['search'])) {
            $term = '%'.addcslashes(trim($filters['search']), '%_\\').'%';
            $query->where(fn ($users) => $users->where('email', 'like', $term)
                ->orWhere('first_name', 'like', $term)->orWhere('last_name', 'like', $term));
        }
        $page = $query->with(['roles.permissions', 'permissions'])->orderBy('first_name')->orderBy('id')
            ->paginate((int) ($filters['per_page'] ?? 50));

        return response()->json([
            'data' => collect($page->items())->map(fn (User $subject): array => $this->accessReviewSnapshot($subject))->values(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ]);
    }

    /** @return array<string, mixed> */
    private function accessReviewSnapshot(User $subject): array
    {
        $roles = $subject->roles->filter(fn ($role): bool => (bool) $role->is_admin_role && (bool) $role->is_active)
            ->sortBy('name')->values()->map(fn ($role): array => [
                'name' => (string) $role->name,
                'permissions' => $role->permissions->pluck('name')->map(fn ($name): string => (string) $name)->sort()->values()->all(),
            ])->all();
        $directPermissions = $subject->permissions->pluck('name')->map(fn ($name): string => (string) $name)->sort()->values()->all();
        $effectivePermissions = collect($roles)->flatMap(fn (array $role): array => $role['permissions'])
            ->merge($directPermissions)->unique()->sort()->values()->all();
        $now = now('UTC');
        $temporaryPermissions = DB::table('admin_temporary_permissions')->where('grantee_id', $subject->getKey())
            ->where('status', 'active')->whereNull('revoked_at')->where('expires_at', '>', $now)
            ->orderBy('permission')->get(['permission', 'department_scope', 'expires_at'])->map(fn (object $grant): array => (array) $grant)->all();
        $delegations = DB::table('admin_approval_delegations')->where(function ($query) use ($subject): void {
            $query->where('delegator_id', $subject->getKey())->orWhere('delegate_id', $subject->getKey());
        })->where('status', 'active')->whereNull('revoked_at')->where('starts_at', '<=', $now)->where('expires_at', '>', $now)
            ->orderBy('domain')->get(['delegator_id', 'delegate_id', 'domain', 'starts_at', 'expires_at'])->map(fn (object $delegation): array => (array) $delegation)->all();
        $mfa = DB::table('admin_mfa_enrollments')->where('user_id', $subject->getKey())->first(['enrolled_at', 'last_verified_at']);
        $sessions = DB::table('personal_access_tokens')->where('tokenable_type', User::class)
            ->where('tokenable_id', $subject->getKey())
            ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', $now))
            ->orderByDesc('last_used_at')
            ->get(['name', 'last_used_at', 'created_at'])->map(fn (object $session): array => (array) $session)->all();

        return [
            'staff_id' => (int) $subject->getKey(),
            'name' => trim((string) $subject->first_name.' '.(string) $subject->last_name) ?: (string) $subject->email,
            'email' => (string) $subject->email,
            'roles' => $roles,
            'direct_permissions' => $directPermissions,
            'effective_permissions' => $effectivePermissions,
            'temporary_permissions' => $temporaryPermissions,
            'approval_delegations' => $delegations,
            'mfa' => ['enrolled' => $mfa?->enrolled_at !== null, 'last_verified_at' => $mfa?->last_verified_at],
            'privileged_sessions' => $sessions,
        ];
    }

    /** @param array<string, mixed> $snapshot
     *  @return array<string, mixed>
     */
    private function canonicalizeAccessSnapshot(array $snapshot): array
    {
        $normalize = function (array $value) use (&$normalize): array {
            foreach ($value as $key => $item) {
                if (is_array($item)) $value[$key] = $normalize($item);
            }
            if (! array_is_list($value)) ksort($value);
            return $value;
        };

        return $normalize($snapshot);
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
        DB::transaction(function () use ($request, $audit, $data, $id): void {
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
            $this->recordSecurityCaseEvent($id, 'opened', null, 'open', trim($data['summary']), $request->user()->getKey(), $now);
            $audit->record($request->user(), 'security.case.opened', 'admin_security_case', $id, null, $data);
        }, 3);

        return response()->json(['data' => DB::table('admin_security_cases')->where('id', $id)->first()], 201);
    }

    public function securityCaseEvents(Request $request, string $caseId): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'security.governance.view'), 403);
        abort_unless(DB::table('admin_security_cases')->where('id', $caseId)->exists(), 404);

        return response()->json(['data' => DB::table('admin_security_case_events as events')
            ->leftJoin('users as actor', 'actor.id', '=', 'events.actor_id')
            ->where('events.case_id', $caseId)
            ->orderBy('events.created_at')->orderBy('events.id')
            ->limit(200)
            ->get(['events.id', 'events.event_type', 'events.from_status', 'events.to_status', 'events.note', 'events.created_at', 'actor.email as actor_email'])]);
    }

    public function securityCases(Request $request): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'security.governance.view'), 403);
        $filters = $request->validate([
            'status' => ['sometimes', 'string', 'in:all,open,investigating,resolved,dismissed'],
            'case_type' => ['sometimes', 'string', 'in:all,fraud,account_takeover,abuse,payment_risk'],
            'severity' => ['sometimes', 'string', 'in:all,low,medium,high,critical'],
            'search' => ['sometimes', 'string', 'max:120'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $query = DB::table('admin_security_cases');
        if (($filters['status'] ?? 'all') !== 'all') $query->where('status', $filters['status']);
        if (($filters['case_type'] ?? 'all') !== 'all') $query->where('case_type', $filters['case_type']);
        if (($filters['severity'] ?? 'all') !== 'all') $query->where('severity', $filters['severity']);
        if (! empty($filters['search'])) {
            $term = trim($filters['search']);
            $query->where(fn ($cases) => $cases->where('summary', 'like', '%'.addcslashes($term, '%_\\').'%')
                ->orWhere('id', $term));
        }

        $page = $query->orderByDesc('created_at')->orderByDesc('id')->paginate((int) ($filters['per_page'] ?? 25));
        $counts = DB::table('admin_security_cases')->select('status', DB::raw('COUNT(*) as total'))->groupBy('status')
            ->pluck('total', 'status')->map(fn ($count): int => (int) $count)->all();

        return response()->json([
            'data' => $page->items(),
            'meta' => [
                'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(), 'total' => $page->total(),
                'status_counts' => array_replace(['open' => 0, 'investigating' => 0, 'resolved' => 0, 'dismissed' => 0], $counts),
            ],
        ]);
    }

    public function addSecurityCaseNote(Request $request, string $caseId, AdminAuditLogger $audit): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'security.governance.manage'), 403);
        $data = $request->validate(['note' => ['required', 'string', 'min:5', 'max:2000']]);

        $event = DB::transaction(function () use ($request, $caseId, $data, $audit): object {
            $case = DB::table('admin_security_cases')->where('id', $caseId)->lockForUpdate()->first();
            abort_unless($case, 404);
            abort_unless(in_array($case->status, ['open', 'investigating'], true), 409, 'Closed cases cannot receive investigation notes.');

            $now = now('UTC');
            $eventId = $this->recordSecurityCaseEvent($caseId, 'investigation_note', $case->status, $case->status,
                trim($data['note']), $request->user()->getKey(), $now);
            $audit->record($request->user(), 'security.case.note_added', 'admin_security_case', $caseId, null, ['event_id' => $eventId]);

            return DB::table('admin_security_case_events')->where('id', $eventId)->first();
        }, 3);

        return response()->json(['data' => $event], 201);
    }

    public function resolveSecurityCase(Request $request, string $caseId, AdminAuditLogger $audit): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'security.governance.approve'), 403);
        $data = $request->validate([
            'status' => ['required', 'in:investigating,resolved,dismissed'],
            'resolution_note' => ['required', 'string', 'min:5', 'max:1000'],
        ]);

        DB::transaction(function () use ($request, $caseId, $data, $audit): void {
            $case = DB::table('admin_security_cases')->where('id', $caseId)->lockForUpdate()->first();
            abort_unless($case, 404);
            $allowedTransitions = [
                'open' => ['investigating', 'resolved', 'dismissed'],
                'investigating' => ['resolved', 'dismissed'],
            ];
            abort_unless(in_array($data['status'], $allowedTransitions[$case->status] ?? [], true), 409, 'This security case transition is not allowed.');

            $now = now('UTC');
            $closed = in_array($data['status'], ['resolved', 'dismissed'], true);
            DB::table('admin_security_cases')->where('id', $caseId)->update([
                'status' => $data['status'],
                'resolution_note' => $closed ? trim($data['resolution_note']) : $case->resolution_note,
                'resolved_by' => $closed ? $request->user()->getKey() : null,
                'resolved_at' => $closed ? $now : null,
                'updated_at' => $now,
            ]);
            $this->recordSecurityCaseEvent($caseId, 'status_changed', $case->status, $data['status'],
                trim($data['resolution_note']), $request->user()->getKey(), $now);
            $audit->record($request->user(), 'security.case.updated', 'admin_security_case', $caseId, ['status' => $case->status], $data);
        }, 3);

        return response()->json(['data' => DB::table('admin_security_cases')->where('id', $caseId)->first()]);
    }

    private function recordSecurityCaseEvent(string $caseId, string $type, ?string $from, string $to, string $note, int|string $actorId, mixed $createdAt): string
    {
        $id = (string) Str::uuid7();
        DB::table('admin_security_case_events')->insert([
            'id' => $id,
            'case_id' => $caseId,
            'event_type' => $type,
            'from_status' => $from,
            'to_status' => $to,
            'note' => $note,
            'actor_id' => $actorId,
            'created_at' => $createdAt,
        ]);

        return $id;
    }
}
