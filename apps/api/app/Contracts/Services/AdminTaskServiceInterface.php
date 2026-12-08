<?php

namespace App\Contracts\Services;

use App\Models\User;
use App\Support\Rbac\AdminAuditLogger;

interface AdminTaskServiceInterface
{
    /** @param array<string, mixed> $filters @return array<string, mixed> */
    public function index(User $actor, array $filters): array;

    /** @return list<array<string, mixed>> */
    public function assignees(User $actor, ?string $search = null): array;

    /** @return list<array<string, mixed>> */
    public function departments(User $actor): array;

    /** @return list<array<string, mixed>> */
    public function recurringIndex(User $actor): array;

    /** @param array<string, mixed> $data @return array<string, mixed> */
    public function createRecurring(User $actor, array $data, AdminAuditLogger $audit): array;

    /** @return array<string, mixed> */
    public function setRecurringActive(User $actor, string $scheduleId, bool $isActive, AdminAuditLogger $audit): array;

    /** @return array<string, mixed> */
    public function show(User $actor, string $taskId): array;

    /** @param array<string, mixed> $data @return array<string, mixed> */
    public function create(User $actor, array $data, AdminAuditLogger $audit): array;

    /** @param array<string, mixed> $data @return array<string, mixed> */
    public function update(User $actor, string $taskId, array $data, AdminAuditLogger $audit): array;

    /** @param array<string, mixed> $data @return array<string, mixed> */
    public function bulkUpdate(User $actor, array $data, AdminAuditLogger $audit): array;

    /** @return array<string, mixed> */
    public function comment(User $actor, string $taskId, string $body, AdminAuditLogger $audit): array;
}
