<?php

namespace App\Contracts\Services;

use App\Models\Role;
use App\Models\User;

interface AdminRoleManagementServiceInterface
{
    public function index(array $filters): array;

    public function store(User $actor, array $data): array;

    public function show(Role $role): array;

    public function update(User $actor, Role $role, array $data): array;

    public function destroy(User $actor, Role $role): void;
}
