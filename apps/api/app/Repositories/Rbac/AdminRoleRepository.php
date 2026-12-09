<?php

namespace App\Repositories\Rbac;

use App\Contracts\Repositories\AdminRoleRepositoryInterface;
use App\Models\AdminAuditLog;
use App\Models\Permission;
use App\Models\Role;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

class AdminRoleRepository implements AdminRoleRepositoryInterface
{
    public function paginateRoles(array $filters, int $perPage): LengthAwarePaginator
    {
        $query = Role::query()
            ->where('guard_name', 'web')
            ->where('is_admin_role', true)
            ->withCount('users');

        if (! empty($filters['search'])) {
            $search = '%'.addcslashes((string) $filters['search'], '%_\\').'%';
            $query->where(fn ($roles) => $roles->where('title', 'like', $search)->orWhere('name', 'like', $search));
        }
        if (isset($filters['scope']) && in_array($filters['scope'], ['system', 'custom'], true)) {
            $query->where('is_fixed', $filters['scope'] === 'system');
        }
        if (array_key_exists('active', $filters)) {
            $query->where('is_active', (bool) $filters['active']);
        }

        return $query->orderBy('title')->paginate($perPage);
    }

    public function roleExistsByName(string $name, ?int $ignoreId = null): bool
    {
        $query = Role::query()->where('name', $name)->where('guard_name', 'web');
        if ($ignoreId !== null) {
            $query->where('id', '!=', $ignoreId);
        }

        return $query->exists();
    }

    public function createRole(array $attributes): Role
    {
        return Role::query()->create($attributes);
    }

    public function getPermissionsByName(array $names): Collection
    {
        return Permission::query()->where('guard_name', 'web')->whereIn('name', $names)->get();
    }

    public function getRoleStaff(Role $role, int $limit = 100): Collection
    {
        return $role->users()
            ->where('users.deleted_at', null)
            ->select('users.id', 'users.first_name', 'users.last_name', 'users.email', 'users.status')
            ->limit($limit)
            ->get();
    }

    public function getRoleAuditHistory(Role $role, int $limit = 25): Collection
    {
        return AdminAuditLog::query()
            ->where('resource_type', Role::class)
            ->where('resource_id', (string) $role->getKey())
            ->latest('created_at')
            ->limit($limit)
            ->get();
    }
}
