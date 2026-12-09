<?php

namespace App\Repositories\Governance;

use App\Contracts\Repositories\SecurityGovernanceRepositoryInterface;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class SecurityGovernanceRepository implements SecurityGovernanceRepositoryInterface
{
    public function listTemporaryPermissions(int $limit = 50): Collection
    {
        $now = now('UTC');

        return DB::table('admin_temporary_permissions as tp')
            ->leftJoin('users as u', 'u.id', '=', 'tp.grantee_id')
            ->select('tp.*', 'u.email as grantee_email')
            ->orderByDesc('tp.created_at')
            ->limit($limit)
            ->get()
            ->map(function (object $grant) use ($now): object {
                $expiresAt = $grant->expires_at ? \Carbon\Carbon::parse($grant->expires_at, 'UTC') : null;
                $isExpired = $expiresAt !== null && $expiresAt->lte($now);
                $grant->is_expired = $isExpired;
                $grant->is_effective = $grant->status === 'active' && $grant->revoked_at === null && ! $isExpired;
                $grant->scope_type = ! empty($grant->department_scope) ? 'department' : 'global';

                return $grant;
            });
    }

    public function listDelegations(int $limit = 50): Collection
    {
        return DB::table('admin_approval_delegations as d')
            ->leftJoin('users as delegator', 'delegator.id', '=', 'd.delegator_id')
            ->leftJoin('users as delegate', 'delegate.id', '=', 'd.delegate_id')
            ->select('d.*', 'delegator.email as delegator_email', 'delegate.email as delegate_email')
            ->orderByDesc('d.created_at')
            ->limit($limit)
            ->get();
    }

    public function listAccessReviews(int $limit = 50): Collection
    {
        return DB::table('admin_access_reviews as ar')
            ->leftJoin('users as u', 'u.id', '=', 'ar.subject_staff_id')
            ->select(
                'ar.id',
                'ar.subject_staff_id',
                'ar.decision',
                'ar.remediation_status',
                'ar.remediation_notes',
                'ar.remediated_by',
                'ar.remediated_at',
                'ar.notes',
                'ar.snapshot_hash',
                'ar.post_remediation_snapshot_hash',
                'ar.snapshot_role_count',
                'ar.snapshot_permission_count',
                'ar.reviewed_by',
                'ar.reviewed_at',
                'u.email as staff_email'
            )
            ->orderByDesc('ar.reviewed_at')
            ->limit($limit)
            ->get();
    }

    public function listSecurityCases(int $limit = 50): Collection
    {
        return DB::table('admin_security_cases')->orderByDesc('created_at')->limit($limit)->get();
    }

    public function listActiveStaffSessions(int $limit = 50): Collection
    {
        return DB::table('personal_access_tokens as t')
            ->join('users as u', 'u.id', '=', 't.tokenable_id')
            ->where('t.tokenable_type', User::class)
            ->whereExists(function ($q): void {
                $q->selectRaw('1')->from('model_has_roles')->whereColumn('model_has_roles.model_id', 'u.id');
            })
            ->orderByDesc('t.last_used_at')
            ->limit($limit)
            ->get(['t.id', 't.name', 't.last_used_at', 't.created_at', 'u.id as user_id', 'u.email']);
    }

    public function updateMfaPolicy(bool $enforced, int $actorId): void
    {
        Setting::updateOrCreate(
            ['name' => 'admin_mfa_enforced'],
            ['val' => $enforced ? '1' : '0', 'type' => 'string', 'datatype' => 'misc', 'updated_by' => $actorId]
        );
    }

    public function isActiveStaffToken(int $tokenId): bool
    {
        return DB::table('personal_access_tokens as t')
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
    }

    public function deletePersonalAccessToken(int $tokenId): int
    {
        return DB::table('personal_access_tokens')->where('id', $tokenId)->delete();
    }

    public function findMfaEnrollmentForUpdate(int $userId, bool $enrolledOnly = false): ?object
    {
        $query = DB::table('admin_mfa_enrollments')->where('user_id', $userId);
        if ($enrolledOnly) {
            $query->whereNotNull('enrolled_at');
        }

        return $query->lockForUpdate()->first();
    }

    public function updateMfaEnrollment(string $id, array $values): void
    {
        DB::table('admin_mfa_enrollments')->where('id', $id)->update($values);
    }

    public function insertMfaEnrollment(array $values): void
    {
        DB::table('admin_mfa_enrollments')->insert($values);
    }

    public function deleteMfaEnrollmentsForUser(int $userId): void
    {
        DB::table('admin_mfa_enrollments')->where('user_id', $userId)->delete();
    }

    public function deleteSessionMfaVerificationsForUser(int $userId): void
    {
        DB::table('admin_session_mfa_verifications')->where('user_id', $userId)->delete();
    }

    public function upsertSessionMfaVerification(array $match, array $values): void
    {
        DB::table('admin_session_mfa_verifications')->updateOrInsert($match, $values);
    }

    public function revokeTemporaryPermission(string $grantId): int
    {
        $now = now('UTC');

        return DB::table('admin_temporary_permissions')
            ->where('id', $grantId)
            ->whereNull('revoked_at')
            ->update([
                'status' => 'revoked',
                'revoked_at' => $now,
                'updated_at' => $now,
            ]);
    }

    public function findDelegation(string $delegationId): ?object
    {
        return DB::table('admin_approval_delegations')->where('id', $delegationId)->first();
    }

    public function revokeDelegation(string $delegationId): void
    {
        $now = now('UTC');
        DB::table('admin_approval_delegations')->where('id', $delegationId)->update([
            'status' => 'revoked',
            'revoked_at' => $now,
            'updated_at' => $now,
        ]);
    }

    public function isActiveStaff(int $userId): bool
    {
        return User::query()
            ->whereKey($userId)
            ->where('status', 1)
            ->where('is_banned', 0)
            ->whereHas('roles', fn ($q) => $q->where('roles.is_admin_role', true)->where('roles.is_active', true))
            ->exists();
    }

    public function staffBelongsToActiveDepartment(int $userId, string $scope): bool
    {
        return DB::table('admin_department_staff as ds')
            ->join('admin_departments as d', 'd.id', '=', 'ds.department_id')
            ->where('ds.user_id', $userId)
            ->where('d.is_active', true)
            ->where(function ($q) use ($scope): void {
                $q->where('d.slug', $scope)->orWhere('d.id', $scope);
            })
            ->exists();
    }

    public function insertTemporaryPermission(array $values): void
    {
        DB::table('admin_temporary_permissions')->insert($values);
    }

    public function findTemporaryPermission(string $id, bool $lockForUpdate = false): ?object
    {
        $query = DB::table('admin_temporary_permissions')->where('id', $id);
        if ($lockForUpdate) {
            $query->lockForUpdate();
        }

        return $query->first();
    }

    public function activateTemporaryPermission(string $id, int $approverId): void
    {
        $now = now('UTC');
        DB::table('admin_temporary_permissions')->where('id', $id)->update([
            'status' => 'active',
            'approved_by' => $approverId,
            'approved_at' => $now,
            'updated_at' => $now,
        ]);
    }

    public function insertDelegation(array $values): void
    {
        DB::table('admin_approval_delegations')->insert($values);
    }

    public function findUserForUpdateOrFail(int $userId): User
    {
        return User::query()->whereKey($userId)->lockForUpdate()->firstOrFail();
    }

    public function userHasActiveAdminRole(User $user): bool
    {
        return $user->roles()
            ->where('roles.is_admin_role', true)
            ->where('roles.is_active', true)
            ->exists();
    }

    public function insertAccessReview(array $values): void
    {
        DB::table('admin_access_reviews')->insert($values);
    }

    public function findAccessReview(string $id, bool $lockForUpdate = false): ?object
    {
        $query = DB::table('admin_access_reviews')->where('id', $id);
        if ($lockForUpdate) {
            $query->lockForUpdate();
        }

        return $query->first();
    }

    public function updateAccessReview(string $id, array $values): void
    {
        DB::table('admin_access_reviews')->where('id', $id)->update($values);
    }

    public function findUserByKey(int $userId): ?User
    {
        return User::query()->whereKey($userId)->first();
    }

    public function campaignExists(string $campaignId): bool
    {
        return DB::table('admin_access_review_campaigns')->where('id', $campaignId)->exists();
    }

    public function paginateAccessReviewSubjects(int $excludeUserId, array $filters, int $perPage): LengthAwarePaginator
    {
        $query = User::query()
            ->where('status', 1)
            ->where('is_banned', 0)
            ->where('id', '<>', $excludeUserId)
            ->whereHas('roles', fn ($roles) => $roles->where('roles.is_admin_role', true)->where('roles.is_active', true));

        if (! empty($filters['staff_id'])) {
            $query->whereKey((int) $filters['staff_id']);
        }
        if (! empty($filters['search'])) {
            $term = '%'.addcslashes(trim($filters['search']), '%_\\').'%';
            $query->where(fn ($users) => $users->where('email', 'like', $term)
                ->orWhere('first_name', 'like', $term)
                ->orWhere('last_name', 'like', $term));
        }

        return $query->with(['roles.permissions', 'permissions'])
            ->orderBy('first_name')
            ->orderBy('id')
            ->paginate($perPage);
    }

    public function getActiveTemporaryPermissionsForStaff(int $staffId): Collection
    {
        $now = now('UTC');

        return DB::table('admin_temporary_permissions')
            ->where('grantee_id', $staffId)
            ->where('status', 'active')
            ->whereNull('revoked_at')
            ->where('expires_at', '>', $now)
            ->orderBy('permission')
            ->get(['permission', 'department_scope', 'expires_at']);
    }

    public function getActiveDelegationsForStaff(int $staffId): Collection
    {
        $now = now('UTC');

        return DB::table('admin_approval_delegations')
            ->where(function ($query) use ($staffId): void {
                $query->where('delegator_id', $staffId)->orWhere('delegate_id', $staffId);
            })
            ->where('status', 'active')
            ->whereNull('revoked_at')
            ->where('starts_at', '<=', $now)
            ->where('expires_at', '>', $now)
            ->orderBy('domain')
            ->get(['delegator_id', 'delegate_id', 'domain', 'starts_at', 'expires_at']);
    }

    public function getMfaStatusForStaff(int $staffId): ?object
    {
        return DB::table('admin_mfa_enrollments')->where('user_id', $staffId)->first(['enrolled_at', 'last_verified_at']);
    }

    public function getActiveSessionsForStaff(int $staffId): Collection
    {
        $now = now('UTC');

        return DB::table('personal_access_tokens')
            ->where('tokenable_type', User::class)
            ->where('tokenable_id', $staffId)
            ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', $now))
            ->orderByDesc('last_used_at')
            ->get(['name', 'last_used_at', 'created_at']);
    }

    public function insertSecurityCase(array $values): void
    {
        DB::table('admin_security_cases')->insert($values);
    }

    public function findSecurityCase(string $caseId, bool $lockForUpdate = false): ?object
    {
        $query = DB::table('admin_security_cases')->where('id', $caseId);
        if ($lockForUpdate) {
            $query->lockForUpdate();
        }

        return $query->first();
    }

    public function securityCaseExists(string $caseId): bool
    {
        return DB::table('admin_security_cases')->where('id', $caseId)->exists();
    }

    public function getSecurityCaseEvents(string $caseId, int $limit = 200): Collection
    {
        return DB::table('admin_security_case_events as events')
            ->leftJoin('users as actor', 'actor.id', '=', 'events.actor_id')
            ->where('events.case_id', $caseId)
            ->orderBy('events.created_at')
            ->orderBy('events.id')
            ->limit($limit)
            ->get(['events.id', 'events.event_type', 'events.from_status', 'events.to_status', 'events.note', 'events.created_at', 'actor.email as actor_email']);
    }

    public function paginateSecurityCases(array $filters, int $perPage): LengthAwarePaginator
    {
        $query = DB::table('admin_security_cases');
        if (($filters['status'] ?? 'all') !== 'all') {
            $query->where('status', $filters['status']);
        }
        if (($filters['case_type'] ?? 'all') !== 'all') {
            $query->where('case_type', $filters['case_type']);
        }
        if (($filters['severity'] ?? 'all') !== 'all') {
            $query->where('severity', $filters['severity']);
        }
        if (! empty($filters['search'])) {
            $term = trim($filters['search']);
            $query->where(fn ($cases) => $cases->where('summary', 'like', '%'.addcslashes($term, '%_\\').'%')
                ->orWhere('id', $term));
        }

        return $query->orderByDesc('created_at')->orderByDesc('id')->paginate($perPage);
    }

    public function securityCaseStatusCounts(): array
    {
        return DB::table('admin_security_cases')
            ->select('status', DB::raw('COUNT(*) as total'))
            ->groupBy('status')
            ->pluck('total', 'status')
            ->map(fn ($count): int => (int) $count)
            ->all();
    }

    public function insertSecurityCaseEvent(array $values): void
    {
        DB::table('admin_security_case_events')->insert($values);
    }

    public function findSecurityCaseEvent(string $eventId): ?object
    {
        return DB::table('admin_security_case_events')->where('id', $eventId)->first();
    }

    public function updateSecurityCase(string $caseId, array $values): void
    {
        DB::table('admin_security_cases')->where('id', $caseId)->update($values);
    }
}
