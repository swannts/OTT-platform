<?php

namespace App\Repositories\Rbac;

use App\Contracts\Repositories\AdminPermissionRepositoryInterface;
use App\Models\Permission;
use App\Models\Role;
use Illuminate\Support\Collection;

class AdminPermissionRepository implements AdminPermissionRepositoryInterface
{
    public function listRegisteredPermissions(array $registeredNames, ?string $search, ?string $module): Collection
    {
        $query = Permission::query()
            ->where('guard_name', 'web')
            ->whereIn('name', $registeredNames);

        if ($search !== null && $search !== '') {
            $term = strtolower($search);
            $query->where('name', 'like', '%'.addcslashes($term, '%_\\').'%');
        }

        if ($module !== null && $module !== '') {
            $query->where('name', 'like', $module.'.%');
        }

        return $query->orderBy('name')->get();
    }

    public function getAdminRolesForPermission(Permission $permission): Collection
    {
        return Role::query()
            ->where('guard_name', 'web')
            ->where('is_admin_role', true)
            ->whereHas('permissions', fn ($query) => $query->whereKey($permission->getKey()))
            ->orderBy('title')
            ->get(['id', 'name', 'title']);
    }
}
