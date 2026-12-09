<?php

namespace App\Contracts\Repositories;

use App\Models\Role;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

interface AdminRoleRepositoryInterface
{
    public function paginateRoles(array $filters, int $perPage): LengthAwarePaginator;

    public function roleExistsByName(string $name, ?int $ignoreId = null): bool;

    public function createRole(array $attributes): Role;

    public function getPermissionsByName(array $names): Collection;

    public function getRoleStaff(Role $role, int $limit = 100): Collection;

    public function getRoleAuditHistory(Role $role, int $limit = 25): Collection;
}
