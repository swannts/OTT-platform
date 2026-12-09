<?php

namespace App\Contracts\Repositories;

use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

interface SecurityGovernanceRepositoryInterface
{
    public function listTemporaryPermissions(int $limit = 50): Collection;

    public function listDelegations(int $limit = 50): Collection;

    public function listAccessReviews(int $limit = 50): Collection;

    public function listSecurityCases(int $limit = 50): Collection;

    public function listActiveStaffSessions(int $limit = 50): Collection;

    public function updateMfaPolicy(bool $enforced, int $actorId): void;

    public function isActiveStaffToken(int $tokenId): bool;

    public function deletePersonalAccessToken(int $tokenId): int;

    public function findMfaEnrollmentForUpdate(int $userId, bool $enrolledOnly = false): ?object;

    public function updateMfaEnrollment(string $id, array $values): void;

    public function insertMfaEnrollment(array $values): void;

    public function deleteMfaEnrollmentsForUser(int $userId): void;

    public function deleteSessionMfaVerificationsForUser(int $userId): void;

    public function upsertSessionMfaVerification(array $match, array $values): void;

    public function revokeTemporaryPermission(string $grantId): int;

    public function findDelegation(string $delegationId): ?object;

    public function revokeDelegation(string $delegationId): void;

    public function isActiveStaff(int $userId): bool;

    public function staffBelongsToActiveDepartment(int $userId, string $scope): bool;

    public function insertTemporaryPermission(array $values): void;

    public function findTemporaryPermission(string $id, bool $lockForUpdate = false): ?object;

    public function activateTemporaryPermission(string $id, int $approverId): void;

    public function insertDelegation(array $values): void;

    public function findUserForUpdateOrFail(int $userId): User;

    public function userHasActiveAdminRole(User $user): bool;

    public function insertAccessReview(array $values): void;

    public function findAccessReview(string $id, bool $lockForUpdate = false): ?object;

    public function updateAccessReview(string $id, array $values): void;

    public function findUserByKey(int $userId): ?User;

    public function campaignExists(string $campaignId): bool;

    public function paginateAccessReviewSubjects(int $excludeUserId, array $filters, int $perPage): LengthAwarePaginator;

    public function getActiveTemporaryPermissionsForStaff(int $staffId): Collection;

    public function getActiveDelegationsForStaff(int $staffId): Collection;

    public function getMfaStatusForStaff(int $staffId): ?object;

    public function getActiveSessionsForStaff(int $staffId): Collection;

    public function insertSecurityCase(array $values): void;

    public function findSecurityCase(string $caseId, bool $lockForUpdate = false): ?object;

    public function securityCaseExists(string $caseId): bool;

    public function getSecurityCaseEvents(string $caseId, int $limit = 200): Collection;

    public function paginateSecurityCases(array $filters, int $perPage): LengthAwarePaginator;

    public function securityCaseStatusCounts(): array;

    public function insertSecurityCaseEvent(array $values): void;

    public function findSecurityCaseEvent(string $eventId): ?object;

    public function updateSecurityCase(string $caseId, array $values): void;
}
