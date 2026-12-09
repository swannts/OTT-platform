<?php

namespace App\Services\Rbac;

use App\Contracts\Repositories\AdminPermissionRepositoryInterface;
use App\Contracts\Services\AdminPermissionServiceInterface;
use App\Models\Permission;
use App\Support\Rbac\RbacRegistry;

class AdminPermissionService implements AdminPermissionServiceInterface
{
    public function __construct(
        private readonly AdminPermissionRepositoryInterface $repository,
    ) {
    }

    public function index(?string $search, ?string $module): array
    {
        $registered = RbacRegistry::permissions();
        $permissions = $this->repository
            ->listRegisteredPermissions(array_keys($registered), $search, $module)
            ->map(function (Permission $permission) use ($registered): array {
                return [
                    'name' => $permission->name,
                    'description' => $registered[$permission->name],
                    'module' => explode('.', $permission->name, 2)[0],
                    'roles' => $this->repository->getAdminRolesForPermission($permission),
                ];
            });

        return [
            'data' => $permissions->values(),
            'groups' => $permissions->groupBy('module')->map(fn ($items) => $items->values())->all(),
        ];
    }
}
