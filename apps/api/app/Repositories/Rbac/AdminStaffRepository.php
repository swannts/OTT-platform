<?php

namespace App\Repositories\Rbac;

use App\Contracts\Repositories\AdminStaffRepositoryInterface;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

class AdminStaffRepository implements AdminStaffRepositoryInterface
{
    public function paginateStaff(array $filters, int $perPage): LengthAwarePaginator
    {
        $query = User::query()->whereHas('roles', fn ($roles) => $roles->where('roles.is_admin_role', true));

        if (! empty($filters['search'])) {
            $term = '%'.addcslashes((string) $filters['search'], '%_\\').'%';
            $query->where(fn ($users) => $users->where('email', 'like', $term)
                ->orWhere('first_name', 'like', $term)
                ->orWhere('last_name', 'like', $term));
        }

        if (array_key_exists('status', $filters)) {
            $query->where('status', (bool) $filters['status'] ? 1 : 0);
        }

        return $query->with(['roles' => fn ($roles) => $roles->where('roles.is_admin_role', true)->orderBy('title')])
            ->orderBy('first_name')
            ->paginate($perPage);
    }

    public function getActiveAdminRolesByName(array $names): Collection
    {
        return Role::query()
            ->where('guard_name', 'web')
            ->where('is_admin_role', true)
            ->where('is_active', true)
            ->whereIn('name', $names)
            ->get();
    }

    public function findActiveSuperAdminRole(): ?Role
    {
        return Role::query()
            ->where('guard_name', 'web')
            ->where('name', 'super-admin')
            ->where('is_admin_role', true)
            ->where('is_active', true)
            ->first();
    }

    public function findUserForUpdateOrFail(int $userId): User
    {
        return User::query()->whereKey($userId)->lockForUpdate()->firstOrFail();
    }

    public function activeSuperAdminCount(): int
    {
        return User::query()
            ->where('status', 1)
            ->where('is_banned', 0)
            ->whereHas('roles', fn ($roles) => $roles->where('roles.name', 'super-admin')->where('roles.is_active', true))
            ->lockForUpdate()
            ->get(['users.id'])
            ->count();
    }

    public function getPermissionsByIds(Collection $permissionIds): Collection
    {
        return Permission::query()
            ->whereIn('id', $permissionIds)
            ->where('guard_name', 'web')
            ->orderBy('name')
            ->get();
    }
}
