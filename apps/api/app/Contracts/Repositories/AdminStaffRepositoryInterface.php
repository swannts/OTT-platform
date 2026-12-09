<?php

namespace App\Contracts\Repositories;

use App\Models\Role;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

interface AdminStaffRepositoryInterface
{
    public function paginateStaff(array $filters, int $perPage): LengthAwarePaginator;

    public function getActiveAdminRolesByName(array $names): Collection;

    public function findActiveSuperAdminRole(): ?Role;

    public function findUserForUpdateOrFail(int $userId): User;

    public function activeSuperAdminCount(): int;

    public function getPermissionsByIds(Collection $permissionIds): Collection;
}
