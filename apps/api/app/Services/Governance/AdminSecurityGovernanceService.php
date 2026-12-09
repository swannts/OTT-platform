<?php

namespace App\Services\Governance;

use App\Contracts\Repositories\SecurityGovernanceRepositoryInterface;
use App\Contracts\Services\AdminSecurityGovernanceServiceInterface;
use App\Models\Setting;
use App\Models\User;
use App\Services\Admin\AdminApprovalInboxService;
use App\Support\Rbac\AdminAuditLogger;
use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\RbacRegistry;
use App\Support\Security\TotpService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AdminSecurityGovernanceService implements AdminSecurityGovernanceServiceInterface
{
    public function __construct(
        private readonly SecurityGovernanceRepositoryInterface $repository,
        private readonly AccessReviewCampaignService $campaigns,
        private readonly AdminAuditLogger $audit,
    ) {
    }

    public function overview(): array
    {
        return [
            'mfa_enforced' => (bool) Setting::get('admin_mfa_enforced', '0'),
            'temporary_permissions' => $this->repository->listTemporaryPermissions(50),
            'delegations' => $this->repository->listDelegations(50),
            'access_reviews' => $this->repository->listAccessReviews(50),
            'security_cases' => $this->repository->listSecurityCases(50),
            'active_staff_sessions' => $this->repository->listActiveStaffSessions(50),
        ];
    }

    public function updateMfaPolicy(User $actor, bool $mfaEnforced): array
    {
        $this->repository->updateMfaPolicy($mfaEnforced, $actor->getKey());
        $this->audit->record($actor, 'security.mfa_policy.updated', 'setting', 'admin_mfa_enforced', null, ['mfa_enforced' => $mfaEnforced]);

        return ['mfa_enforced' => $mfaEnforced];
    }

    public function revokeStaffSession(User $actor, int $tokenId): void
    {
        abort_unless($this->repository->isActiveStaffToken($tokenId), 404, 'Staff session token not found.');
        $deleted = $this->repository->deletePersonalAccessToken($tokenId);
        abort_unless($deleted > 0, 404);
        $this->audit->record($actor, 'security.staff_session.revoked', 'personal_access_token', $tokenId, null, []);
    }

    public function enrollMfa(Request $request, User $actor, ?string $currentCode): array
    {
        return DB::transaction(function () use ($request, $actor, $currentCode): array {
            $existing = $this->repository->findMfaEnrollmentForUpdate($actor->getKey());
            $isRotation = (bool) ($existing && $existing->enrolled_at !== null);
            $now = now('UTC');
            $rotationUpdates = [];

            if ($isRotation) {
                $code = trim((string) ($currentCode ?? ''));
                abort_if($code === '', 409, 'MFA is already enrolled. Provide current_code to stage secret rotation.');

                $existingSecret = Crypt::decryptString((string) $existing->totp_secret_encrypted);
                $step = TotpService::verifyCodeAndGetStep($existingSecret, $code);
                $validExisting = $step !== null && ($existing->last_used_totp_step === null || $step > (int) $existing->last_used_totp_step);
                if ($validExisting) {
                    $rotationUpdates['last_used_totp_step'] = $step;
                    $rotationUpdates['last_verified_at'] = $now;
                } elseif (! empty($existing->recovery_codes_json)) {
                    $hashes = json_decode((string) $existing->recovery_codes_json, true);
                    $candidateHash = hash('sha256', strtoupper($code));
                    if (is_array($hashes)) {
                        $idx = array_search($candidateHash, $hashes, true);
                        if ($idx !== false) {
                            unset($hashes[$idx]);
                            $rotationUpdates['recovery_codes_json'] = json_encode(array_values($hashes));
                            $rotationUpdates['last_verified_at'] = $now;
                            $validExisting = true;
                        }
                    }
                }
                abort_unless($validExisting, 422, 'Current MFA verification code is invalid.');
            }

            $secret = TotpService::generateSecret();
            $recoveryCodes = [];
            $hashedCodes = [];
            for ($i = 0; $i < 6; $i++) {
                $generated = strtoupper(Str::random(4).'-'.Str::random(4));
                $recoveryCodes[] = $generated;
                $hashedCodes[] = hash('sha256', $generated);
            }

            $token = $actor->currentAccessToken();
            $tokenId = $token && isset($token->id) ? (int) $token->id : null;
            $sessionId = $tokenId === null && $request->hasSession() ? $request->session()->getId() : null;
            $expiresAt = $now->copy()->addMinutes(15);

            if ($existing) {
                $this->repository->updateMfaEnrollment($existing->id, array_merge($rotationUpdates, [
                    'pending_totp_secret_encrypted' => Crypt::encryptString($secret),
                    'pending_recovery_codes_json' => json_encode($hashedCodes),
                    'pending_rotation_token_id' => $tokenId,
                    'pending_rotation_session_id' => $sessionId,
                    'pending_rotation_expires_at' => $expiresAt,
                    'updated_at' => $now,
                ]));
            } else {
                $this->repository->insertMfaEnrollment([
                    'id' => (string) Str::uuid7(),
                    'user_id' => $actor->getKey(),
                    'totp_secret_encrypted' => Crypt::encryptString($secret),
                    'pending_totp_secret_encrypted' => Crypt::encryptString($secret),
                    'last_used_totp_step' => null,
                    'recovery_codes_json' => json_encode($hashedCodes),
                    'pending_recovery_codes_json' => json_encode($hashedCodes),
                    'pending_rotation_token_id' => $tokenId,
                    'pending_rotation_session_id' => $sessionId,
                    'pending_rotation_expires_at' => $expiresAt,
                    'enrolled_at' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
            $this->audit->record($actor, 'security.mfa.enrollment_staged', User::class, $actor->getKey(), null, ['rotation' => $isRotation]);

            return [
                'secret' => $secret,
                'otpauth_uri' => 'otpauth://totp/OTTAdmin:'.rawurlencode((string) $actor->email).'?secret='.$secret.'&issuer=OTTAdmin',
                'recovery_codes' => $recoveryCodes,
                'staged_rotation' => $isRotation,
                'expires_at' => $expiresAt->toIso8601String(),
            ];
        }, 3);
    }

    public function confirmMfa(Request $request, User $actor, string $code): void
    {
        DB::transaction(function () use ($actor, $code, $request): void {
            $enrollment = $this->repository->findMfaEnrollmentForUpdate($actor->getKey());
            abort_unless((bool) $enrollment, 404, 'MFA enrollment has not been initiated.');

            $isPromotingPending = ! empty($enrollment->pending_totp_secret_encrypted);
            $now = now('UTC');

            if ($isPromotingPending) {
                if (empty($enrollment->pending_rotation_expires_at) || $now->gt(Carbon::parse((string) $enrollment->pending_rotation_expires_at, 'UTC'))) {
                    $this->repository->updateMfaEnrollment($enrollment->id, [
                        'pending_totp_secret_encrypted' => null,
                        'pending_recovery_codes_json' => null,
                        'pending_rotation_token_id' => null,
                        'pending_rotation_session_id' => null,
                        'pending_rotation_expires_at' => null,
                        'updated_at' => $now,
                    ]);
                    abort(410, 'Pending MFA rotation has expired. Please initiate enrollment or rotation again.');
                }

                $token = $actor->currentAccessToken();
                $tokenId = $token && isset($token->id) ? (int) $token->id : null;
                $sessionId = $tokenId === null && $request->hasSession() ? $request->session()->getId() : null;

                if ($enrollment->pending_rotation_token_id !== null) {
                    abort_unless($tokenId !== null && (int) $enrollment->pending_rotation_token_id === $tokenId, 403, 'Pending MFA rotation must be confirmed in the same authenticated session.');
                } elseif (! empty($enrollment->pending_rotation_session_id)) {
                    abort_unless($sessionId !== null && (string) $enrollment->pending_rotation_session_id === $sessionId, 403, 'Pending MFA rotation must be confirmed in the same authenticated session.');
                }
            }

            $encryptedCandidate = $isPromotingPending
                ? (string) $enrollment->pending_totp_secret_encrypted
                : (string) $enrollment->totp_secret_encrypted;
            $secret = Crypt::decryptString($encryptedCandidate);
            $step = TotpService::verifyCodeAndGetStep($secret, $code);
            abort_if($step === null, 422, 'Invalid TOTP verification code.');

            if (! $isPromotingPending && $enrollment->last_used_totp_step !== null && $step <= (int) $enrollment->last_used_totp_step) {
                abort(422, 'This TOTP code has already been used.');
            }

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
                $updates['pending_rotation_token_id'] = null;
                $updates['pending_rotation_session_id'] = null;
                $updates['pending_rotation_expires_at'] = null;
                $this->repository->deleteSessionMfaVerificationsForUser($actor->getKey());
            }

            $this->repository->updateMfaEnrollment($enrollment->id, $updates);
            $this->recordSessionMfaVerification($request, $actor, 'totp');
            $this->audit->record($actor, 'security.mfa.enrolled', User::class, $actor->getKey(), null, ['promoted_staged' => $isPromotingPending]);
        }, 3);
    }

    public function verifyMfaSession(Request $request, User $actor, string $code): string
    {
        return DB::transaction(function () use ($actor, $code, $request): string {
            $enrollment = $this->repository->findMfaEnrollmentForUpdate($actor->getKey(), true);
            abort_unless((bool) $enrollment, 403, 'MFA is not enrolled for this staff account.');

            $secret = Crypt::decryptString((string) $enrollment->totp_secret_encrypted);
            $step = TotpService::verifyCodeAndGetStep($secret, $code);
            $method = 'totp';
            $verified = $step !== null && ($enrollment->last_used_totp_step === null || $step > (int) $enrollment->last_used_totp_step);

            $updates = [];
            if ($verified) {
                $updates['last_used_totp_step'] = $step;
            } elseif (! empty($enrollment->recovery_codes_json)) {
                $hashes = json_decode((string) $enrollment->recovery_codes_json, true);
                $candidateHash = hash('sha256', strtoupper(trim($code)));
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
            $this->repository->updateMfaEnrollment($enrollment->id, $updates);
            $this->recordSessionMfaVerification($request, $actor, $method);
            $this->audit->record($actor, 'security.mfa_session.verified', User::class, $actor->getKey(), null, ['method' => $method]);

            return $method;
        }, 3);
    }

    public function resetStaffMfa(User $actor, int $staffId, string $reason): void
    {
        abort_if($staffId === (int) $actor->getKey(), 403, 'An independent administrator is required to reset your MFA.');

        DB::transaction(function () use ($staffId, $reason, $actor): void {
            $this->repository->deleteMfaEnrollmentsForUser($staffId);
            $this->repository->deleteSessionMfaVerificationsForUser($staffId);
            $this->audit->record($actor, 'security.mfa.reset', User::class, $staffId, null, ['reason' => trim($reason)]);
        }, 3);
    }

    public function revokeTemporaryPermission(User $actor, string $grant): void
    {
        $updated = $this->repository->revokeTemporaryPermission($grant);
        abort_unless($updated > 0, 404);
        $this->audit->record($actor, 'security.temp_permission.revoked', 'admin_temporary_permission', $grant, null, []);
    }

    public function revokeDelegation(User $actor, string $delegation): void
    {
        $row = $this->repository->findDelegation($delegation);
        abort_unless((bool) $row, 404);
        if ((int) $row->delegator_id !== (int) $actor->getKey()) {
            abort_unless(ExplicitPermission::allows($actor, 'admin.roles.manage'), 403);
        }
        $this->repository->revokeDelegation($delegation);
        $this->audit->record($actor, 'security.delegation.revoked', 'admin_approval_delegation', $delegation, null, []);
    }

    public function requestTemporaryPermission(User $actor, array $data): ?object
    {
        $permission = trim($data['permission']);
        $restrictedTemp = ['finance.refunds.approve', 'security.governance.approve', 'admin.permissions.assign', 'admin.roles.manage'];
        abort_if(in_array($permission, $restrictedTemp, true), 422, 'High-privilege approval and RBAC permissions cannot be granted via temporary permissions.');

        $registry = RbacRegistry::permissions();
        abort_unless(isset($registry[$permission]), 422, 'Unknown permission identifier.');
        abort_unless($this->repository->isActiveStaff((int) $data['grantee_id']), 422, 'Temporary permissions can only be granted to active staff accounts.');

        if (! empty($data['department_scope'])) {
            $scope = trim((string) $data['department_scope']);
            abort_unless(
                $this->repository->staffBelongsToActiveDepartment((int) $data['grantee_id'], $scope),
                422,
                'Grantee must belong to the specified active department scope.'
            );
        }

        $id = (string) Str::uuid7();
        $now = now('UTC');
        $this->repository->insertTemporaryPermission([
            'id' => $id,
            'grantee_id' => (int) $data['grantee_id'],
            'permission' => $permission,
            'department_scope' => $data['department_scope'] ?? null,
            'expires_at' => date('Y-m-d H:i:s', strtotime((string) $data['expires_at'])),
            'reason' => trim($data['reason']),
            'status' => 'pending_approval',
            'requested_by' => $actor->getKey(),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $this->audit->record($actor, 'security.temp_permission.requested', 'admin_temporary_permission', $id, null, $data);

        return $this->repository->findTemporaryPermission($id);
    }

    public function approveTemporaryPermission(User $actor, string $grant): object
    {
        return DB::transaction(function () use ($grant, $actor): object {
            $row = $this->repository->findTemporaryPermission($grant, true);
            abort_unless((bool) $row, 404);
            abort_if((int) $row->requested_by === (int) $actor->getKey(), 403, 'Independent approver required.');
            abort_unless(ExplicitPermission::allows($actor, (string) $row->permission), 403, 'Approver cannot grant a permission they do not hold.');
            $this->repository->activateTemporaryPermission($grant, $actor->getKey());
            $this->audit->record($actor, 'security.temp_permission.approved', 'admin_temporary_permission', $grant, ['status' => $row->status], ['status' => 'active']);

            return $this->repository->findTemporaryPermission($grant);
        }, 3);
    }

    public function storeDelegation(User $actor, array $data): ?object
    {
        $delegatorId = (int) $data['delegator_id'];
        $delegateId = (int) $data['delegate_id'];
        $domain = trim((string) $data['domain']);

        abort_if($delegatorId === $delegateId, 422, 'Delegator and delegate must be different staff accounts.');

        $startsTs = strtotime((string) $data['starts_at']);
        $expiresTs = strtotime((string) $data['expires_at']);
        abort_if($startsTs === false || $expiresTs === false || $startsTs >= $expiresTs, 422, 'Delegation expires_at must be strictly after starts_at.');

        if ($delegatorId !== (int) $actor->getKey()) {
            abort_unless(ExplicitPermission::allows($actor, 'admin.roles.manage'), 403, 'You may only delegate your own approvals unless authorized to manage roles.');
        }

        foreach ([$delegatorId, $delegateId] as $staffId) {
            abort_unless($this->repository->isActiveStaff($staffId), 422, 'Both delegator and delegate must be active staff accounts.');
        }

        $domainPermission = AdminApprovalInboxService::permissionForDomain($domain);
        if ($domainPermission !== null) {
            $delegator = $this->repository->findUserByKey($delegatorId);
            abort_unless($delegator && ExplicitPermission::allows($delegator, $domainPermission), 422, 'Delegator does not hold the approval permission for this domain.');
        }

        $id = (string) Str::uuid7();
        $now = now('UTC');
        $this->repository->insertDelegation([
            'id' => $id,
            'delegator_id' => $delegatorId,
            'delegate_id' => $delegateId,
            'domain' => $domain,
            'starts_at' => date('Y-m-d H:i:s', $startsTs),
            'expires_at' => date('Y-m-d H:i:s', $expiresTs),
            'reason' => trim($data['reason']),
            'status' => 'active',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $this->audit->record($actor, 'security.delegation.created', 'admin_approval_delegation', $id, null, $data);

        return $this->repository->findDelegation($id);
    }

    public function recordAccessReview(User $actor, array $data): ?object
    {
        return DB::transaction(function () use ($actor, $data): ?object {
            $subject = $this->repository->findUserForUpdateOrFail((int) $data['subject_staff_id']);
            abort_if((int) $subject->getKey() === (int) $actor->getKey(), 403, 'Staff may not certify their own access.');
            abort_unless(
                (int) $subject->status === 1 && ! $subject->is_banned && $this->repository->userHasActiveAdminRole($subject),
                422,
                'Choose an active administrative staff account.'
            );

            $snapshot = $this->accessReviewSnapshot($subject->fresh());
            $snapshotJson = json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            $snapshotHash = hash('sha256', json_encode($this->canonicalizeAccessSnapshot($snapshot), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
            $id = (string) Str::uuid7();
            $now = now('UTC');
            $remediationStatus = $data['decision'] === 'certified' ? 'none' : 'pending_remediation';
            $this->repository->insertAccessReview([
                'id' => $id,
                'subject_staff_id' => (int) $subject->getKey(),
                'decision' => $data['decision'],
                'remediation_status' => $remediationStatus,
                'notes' => trim($data['notes']),
                'campaign_id' => $data['campaign_id'] ?? null,
                'access_snapshot' => $snapshotJson,
                'snapshot_hash' => $snapshotHash,
                'snapshot_role_count' => count($snapshot['roles']),
                'snapshot_permission_count' => count($snapshot['effective_permissions']),
                'reviewed_by' => $actor->getKey(),
                'reviewed_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $this->audit->record($actor, 'security.access_review.recorded', 'admin_access_review', $id, null, [
                'subject_staff_id' => (int) $subject->getKey(),
                'decision' => $data['decision'],
                'remediation_status' => $remediationStatus,
                'campaign_id' => $data['campaign_id'] ?? null,
                'snapshot_hash' => $snapshotHash,
                'role_count' => count($snapshot['roles']),
                'permission_count' => count($snapshot['effective_permissions']),
                'notes' => trim($data['notes']),
            ]);

            if (! empty($data['campaign_id'])) {
                $this->campaigns->completeItem($actor, $data['campaign_id'], (int) $subject->getKey(), $id);
            }

            return $this->repository->findAccessReview($id);
        }, 3);
    }

    public function verifyAccessReviewRemediation(User $actor, string $reviewId, string $notes): ?object
    {
        return DB::transaction(function () use ($actor, $reviewId, $notes): ?object {
            $review = $this->repository->findAccessReview($reviewId, true);
            abort_unless((bool) $review, 404, 'Access review not found.');
            abort_unless(($review->remediation_status ?? 'none') === 'pending_remediation', 409, 'Only access reviews pending remediation can be verified.');
            abort_if((int) $review->subject_staff_id === (int) $actor->getKey(), 403, 'Staff may not verify remediation for their own account.');

            $subject = $this->repository->findUserForUpdateOrFail((int) $review->subject_staff_id);
            $postSnapshot = $this->accessReviewSnapshot($subject->fresh());
            $postJson = json_encode($postSnapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            $postHash = hash('sha256', json_encode($this->canonicalizeAccessSnapshot($postSnapshot), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

            abort_if($postHash === (string) $review->snapshot_hash, 422, 'No effective access changes detected since the access review was recorded.');

            $now = now('UTC');
            $this->repository->updateAccessReview($reviewId, [
                'remediation_status' => 'verified',
                'remediation_notes' => trim($notes),
                'remediated_by' => $actor->getKey(),
                'remediated_at' => $now,
                'post_remediation_snapshot' => $postJson,
                'post_remediation_snapshot_hash' => $postHash,
                'updated_at' => $now,
            ]);

            $this->audit->record($actor, 'security.access_review.remediation_verified', 'admin_access_review', $reviewId, [
                'remediation_status' => $review->remediation_status,
                'snapshot_hash' => $review->snapshot_hash,
            ], [
                'remediation_status' => 'verified',
                'post_remediation_snapshot_hash' => $postHash,
                'notes' => trim($notes),
            ]);

            return $this->repository->findAccessReview($reviewId);
        }, 3);
    }

    public function accessReviewCampaigns(): Collection
    {
        return $this->campaigns->campaigns();
    }

    public function assignedAccessReviewItems(User $actor): Collection
    {
        return $this->campaigns->assignedItems($actor);
    }

    public function createAccessReviewCampaign(User $actor, array $data): array
    {
        return $this->campaigns->create($actor, $data, $this->audit);
    }

    public function accessReviewCampaignItems(string $campaignId): array
    {
        abort_unless($this->repository->campaignExists($campaignId), 404);

        return [
            'data' => $this->campaigns->campaignItems($campaignId),
            'events' => $this->campaigns->campaignEvents($campaignId),
        ];
    }

    public function reassignAccessReviewCampaignItem(User $actor, string $campaignId, string $itemId, int $reviewerStaffId, string $reason): void
    {
        $this->campaigns->reassignItem($actor, $campaignId, $itemId, $reviewerStaffId, $reason, $this->audit);
    }

    public function waiveAccessReviewCampaignItem(User $actor, string $campaignId, string $itemId, string $reason): void
    {
        $this->campaigns->waiveItem($actor, $campaignId, $itemId, $reason, $this->audit);
    }

    public function approveAccessReviewCampaignItemWaiver(User $actor, string $campaignId, string $itemId, string $decision, ?string $reason): void
    {
        $this->campaigns->approveItemWaiver($actor, $campaignId, $itemId, $decision, $reason, $this->audit);
    }

    public function accessReviewSubjects(User $actor, array $filters): array
    {
        $page = $this->repository->paginateAccessReviewSubjects($actor->getKey(), $filters, (int) ($filters['per_page'] ?? 50));

        return [
            'data' => collect($page->items())->map(fn (User $subject): array => $this->accessReviewSnapshot($subject))->values(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
        ];
    }

    public function storeSecurityCase(User $actor, array $data): ?object
    {
        $id = (string) Str::uuid7();
        DB::transaction(function () use ($actor, $data, $id): void {
            $now = now('UTC');
            $this->repository->insertSecurityCase([
                'id' => $id,
                'case_type' => $data['case_type'],
                'severity' => $data['severity'],
                'status' => 'open',
                'subject_user_id' => $data['subject_user_id'] ?? null,
                'assigned_to' => $data['assigned_to'] ?? null,
                'summary' => trim($data['summary']),
                'opened_by' => $actor->getKey(),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $this->recordSecurityCaseEvent($id, 'opened', null, 'open', trim($data['summary']), $actor->getKey(), $now);
            $this->audit->record($actor, 'security.case.opened', 'admin_security_case', $id, null, $data);
        }, 3);

        return $this->repository->findSecurityCase($id);
    }

    public function securityCaseEvents(string $caseId): Collection
    {
        abort_unless($this->repository->securityCaseExists($caseId), 404);

        return $this->repository->getSecurityCaseEvents($caseId, 200);
    }

    public function securityCases(array $filters): array
    {
        $page = $this->repository->paginateSecurityCases($filters, (int) ($filters['per_page'] ?? 25));
        $counts = $this->repository->securityCaseStatusCounts();

        return [
            'data' => $page->items(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
                'status_counts' => array_replace(['open' => 0, 'investigating' => 0, 'resolved' => 0, 'dismissed' => 0], $counts),
            ],
        ];
    }

    public function addSecurityCaseNote(User $actor, string $caseId, string $note): object
    {
        return DB::transaction(function () use ($actor, $caseId, $note): object {
            $case = $this->repository->findSecurityCase($caseId, true);
            abort_unless($case, 404);
            abort_unless(in_array($case->status, ['open', 'investigating'], true), 409, 'Closed cases cannot receive investigation notes.');

            $now = now('UTC');
            $eventId = $this->recordSecurityCaseEvent($caseId, 'investigation_note', $case->status, $case->status, trim($note), $actor->getKey(), $now);
            $this->audit->record($actor, 'security.case.note_added', 'admin_security_case', $caseId, null, ['event_id' => $eventId]);

            return $this->repository->findSecurityCaseEvent($eventId);
        }, 3);
    }

    public function resolveSecurityCase(User $actor, string $caseId, array $data): ?object
    {
        DB::transaction(function () use ($actor, $caseId, $data): void {
            $case = $this->repository->findSecurityCase($caseId, true);
            abort_unless($case, 404);
            $allowedTransitions = [
                'open' => ['investigating', 'resolved', 'dismissed'],
                'investigating' => ['resolved', 'dismissed'],
            ];
            abort_unless(in_array($data['status'], $allowedTransitions[$case->status] ?? [], true), 409, 'This security case transition is not allowed.');

            $now = now('UTC');
            $closed = in_array($data['status'], ['resolved', 'dismissed'], true);
            $this->repository->updateSecurityCase($caseId, [
                'status' => $data['status'],
                'resolution_note' => $closed ? trim($data['resolution_note']) : $case->resolution_note,
                'resolved_by' => $closed ? $actor->getKey() : null,
                'resolved_at' => $closed ? $now : null,
                'updated_at' => $now,
            ]);
            $this->recordSecurityCaseEvent($caseId, 'status_changed', $case->status, $data['status'], trim($data['resolution_note']), $actor->getKey(), $now);
            $this->audit->record($actor, 'security.case.updated', 'admin_security_case', $caseId, ['status' => $case->status], $data);
        }, 3);

        return $this->repository->findSecurityCase($caseId);
    }

    private function recordSessionMfaVerification(Request $request, User $user, string $method): void
    {
        $token = $user->currentAccessToken();
        $tokenId = $token && isset($token->id) ? (int) $token->id : null;
        $sessionId = $request->hasSession() ? $request->session()->getId() : null;
        $now = now('UTC');
        $expiresAt = $now->copy()->addHours(8);

        if ($tokenId !== null) {
            $this->repository->upsertSessionMfaVerification(
                ['token_id' => $tokenId],
                [
                    'id' => (string) Str::uuid7(),
                    'user_id' => $user->getKey(),
                    'session_id' => null,
                    'method' => $method,
                    'verified_at' => $now,
                    'expires_at' => $expiresAt,
                    'updated_at' => $now,
                    'created_at' => $now,
                ]
            );
        } elseif ($sessionId !== null) {
            $this->repository->upsertSessionMfaVerification(
                ['session_id' => $sessionId],
                [
                    'id' => (string) Str::uuid7(),
                    'user_id' => $user->getKey(),
                    'token_id' => null,
                    'method' => $method,
                    'verified_at' => $now,
                    'expires_at' => $expiresAt,
                    'updated_at' => $now,
                    'created_at' => $now,
                ]
            );
        }
    }

    /** @return array<string, mixed> */
    private function accessReviewSnapshot(User $subject): array
    {
        $roles = $subject->roles->filter(fn ($role): bool => (bool) $role->is_admin_role && (bool) $role->is_active)
            ->sortBy('name')
            ->values()
            ->map(fn ($role): array => [
                'name' => (string) $role->name,
                'permissions' => $role->permissions->pluck('name')->map(fn ($name): string => (string) $name)->sort()->values()->all(),
            ])
            ->all();
        $directPermissions = $subject->permissions->pluck('name')->map(fn ($name): string => (string) $name)->sort()->values()->all();
        $temporaryPermissions = $this->repository->getActiveTemporaryPermissionsForStaff($subject->getKey())
            ->map(fn (object $grant): array => [
                'permission' => (string) $grant->permission,
                'department_scope' => $grant->department_scope,
                'scope_type' => ! empty($grant->department_scope) ? 'department' : 'global',
                'expires_at' => $grant->expires_at,
                'is_effective' => true,
            ])
            ->all();
        $effectivePermissions = collect($roles)->flatMap(fn (array $role): array => $role['permissions'])
            ->merge($directPermissions)
            ->merge(collect($temporaryPermissions)->pluck('permission'))
            ->unique()
            ->sort()
            ->values()
            ->all();
        $delegations = $this->repository->getActiveDelegationsForStaff($subject->getKey())
            ->map(fn (object $delegation): array => (array) $delegation)
            ->all();
        $mfa = $this->repository->getMfaStatusForStaff($subject->getKey());
        $sessions = $this->repository->getActiveSessionsForStaff($subject->getKey())
            ->map(fn (object $session): array => (array) $session)
            ->all();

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

    /**
     * @param  array<string, mixed>  $snapshot
     * @return array<string, mixed>
     */
    private function canonicalizeAccessSnapshot(array $snapshot): array
    {
        $normalize = function (array $value) use (&$normalize): array {
            foreach ($value as $key => $item) {
                if (is_array($item)) {
                    $value[$key] = $normalize($item);
                }
            }
            if (! array_is_list($value)) {
                ksort($value);
            }

            return $value;
        };

        return $normalize($snapshot);
    }

    private function recordSecurityCaseEvent(string $caseId, string $type, ?string $from, string $to, string $note, int|string $actorId, mixed $createdAt): string
    {
        $id = (string) Str::uuid7();
        $this->repository->insertSecurityCaseEvent([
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
