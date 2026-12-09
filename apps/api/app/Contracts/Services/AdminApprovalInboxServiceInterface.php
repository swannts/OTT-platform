<?php

namespace App\Contracts\Services;

use App\Models\User;
use App\Support\Rbac\AdminAuditLogger;

interface AdminApprovalInboxServiceInterface
{
    /** @return array<string, mixed> */
    public function pending(User $user, ?string $domain, int $page, int $perPage, string $assignment = 'all'): array;

    /** @return list<array<string, mixed>> */
    public function reviewers(User $actor, string $domain, ?string $search): array;

    /** @return array<string, mixed> */
    public function assign(User $actor, string $domain, string $subjectId, ?int $assigneeId, AdminAuditLogger $audit): array;

    /** @return list<array<string, mixed>> */
    public function assignmentHistory(User $actor, string $domain, string $subjectId): array;
}
