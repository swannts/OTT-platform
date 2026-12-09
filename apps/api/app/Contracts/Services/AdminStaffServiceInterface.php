<?php

namespace App\Contracts\Services;

use App\Models\User;
use Illuminate\Support\Collection;

interface AdminStaffServiceInterface
{
    public function index(array $filters): array;

    public function updateRoles(User $actor, User $target, array $data): array;

    public function updateStatus(User $actor, User $target, bool $active): array;

    public function revokeSessions(User $actor, User $target): void;

    public function effectivePermissions(User $target): Collection;
}
