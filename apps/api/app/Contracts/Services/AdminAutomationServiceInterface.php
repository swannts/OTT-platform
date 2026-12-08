<?php

namespace App\Contracts\Services;

use App\Models\User;
use App\Support\Rbac\AdminAuditLogger;

interface AdminAutomationServiceInterface
{
    /** @param array<string, mixed> $filters @return array<string, mixed> */
    public function index(array $filters): array;

    /** @param array<string, mixed> $filters @return array<string, mixed> */
    public function executions(array $filters): array;

    /** @return list<object> */
    public function versions(string $ruleId): array;

    public function retryExecution(User $actor, string $executionId, string $reason): object;

    /** @param array<string, mixed> $data */
    public function create(User $actor, array $data, AdminAuditLogger $audit): object;

    public function setStatus(User $actor, string $id, string $status, string $reason, AdminAuditLogger $audit): object;
}
