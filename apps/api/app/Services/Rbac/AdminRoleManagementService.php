<?php

namespace App\Services\Rbac;

use App\Contracts\Repositories\AdminRoleRepositoryInterface;
use App\Contracts\Services\AdminRoleManagementServiceInterface;
use App\Models\Role;
use App\Models\User;
use App\Support\Rbac\AdminAuditLogger;
use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use App\Support\Rbac\RbacRegistry;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AdminRoleManagementService implements AdminRoleManagementServiceInterface
{
    public function __construct(
        private readonly AdminRoleRepositoryInterface $repository,
        private readonly AdminAuditLogger $audit,
    ) {
    }

    public function index(array $filters): array
    {
        $perPage = min(max((int) ($filters['per_page'] ?? 25), 1), 100);
        $roles = $this->repository->paginateRoles($filters, $perPage);

        return [
            'data' => collect($roles->items())->map(fn (Role $role) => $this->serializeRole($role))->values(),
            'meta' => [
                'current_page' => $roles->currentPage(),
                'last_page' => $roles->lastPage(),
                'per_page' => $roles->perPage(),
                'total' => $roles->total(),
            ],
        ];
    }

    public function store(User $actor, array $data): array
    {
        $permissionNames = $data['permissions'] ?? [];
        $this->validatePermissionChanges($actor, $permissionNames);

        $name = Str::slug($data['title'], '_');
        abort_if($name === '' || strlen($name) > 125, 422, 'The role name is invalid.');
        abort_if($this->repository->roleExistsByName($name), 422, 'A role with this name already exists.');
        abort_if(in_array($name, array_keys(RbacRegistry::roles()), true), 422, 'System role names are reserved.');

        $role = DB::transaction(function () use ($data, $name, $permissionNames, $actor): Role {
            $role = $this->repository->createRole([
                'name' => $name,
                'title' => $data['title'],
                'description' => $data['description'] ?? null,
                'guard_name' => 'web',
                'is_fixed' => false,
                'is_admin_role' => true,
                'is_active' => $data['is_active'] ?? true,
            ]);
            if ($permissionNames !== []) {
                $role->syncPermissions($this->repository->getPermissionsByName($permissionNames));
            }
            $this->audit->record($actor, 'role.created', Role::class, $role->getKey(), null, $this->auditRole($role));

            return $role->load('permissions');
        });

        return $this->serializeRole($role);
    }

    public function show(Role $role): array
    {
        $role->load('permissions')->loadCount('users');

        return [
            'data' => $this->serializeRole($role),
            'staff' => $this->repository->getRoleStaff($role, 100),
            'history' => $this->repository->getRoleAuditHistory($role, 25),
        ];
    }

    public function update(User $actor, Role $role, array $data): array
    {
        $permissionNames = $data['permissions'] ?? null;
        if ($permissionNames !== null) {
            $this->validatePermissionChanges($actor, $permissionNames);
        }

        $before = $this->auditRole($role->load('permissions'));
        $updated = DB::transaction(function () use ($data, $permissionNames, $role, $actor, $before): Role {
            $role->fill(collect($data)->except('permissions')->all());
            if (isset($data['title'])) {
                $name = Str::slug($data['title'], '_');
                abort_if($name === '' || $this->repository->roleExistsByName($name, $role->getKey()), 422, 'A role with this name already exists or is invalid.');
                abort_if(in_array($name, array_keys(RbacRegistry::roles()), true), 422, 'System role names are reserved.');
                $role->name = $name;
            }
            $role->save();
            if ($permissionNames !== null) {
                $role->syncPermissions($this->repository->getPermissionsByName($permissionNames));
            }
            $role->load('permissions');
            $this->audit->record($actor, 'role.updated', Role::class, $role->getKey(), $before, $this->auditRole($role));

            return $role;
        });

        return $this->serializeRole($updated);
    }

    public function destroy(User $actor, Role $role): void
    {
        abort_if($role->users()->exists(), 409, 'Remove this role from assigned staff before deleting it.');

        DB::transaction(function () use ($role, $actor): void {
            $snapshot = $this->auditRole($role->load('permissions'));
            $this->audit->record($actor, 'role.deleted', Role::class, $role->getKey(), $snapshot, null);
            $role->delete();
        });
    }

    private function validatePermissionChanges(User $actor, array $names): void
    {
        abort_unless(ExplicitPermission::allows($actor, Permissions::ADMIN_PERMISSIONS_MANAGE), 403);
        $unknown = array_diff($names, array_keys(RbacRegistry::permissions()));
        abort_if($unknown !== [], 422, 'The permission list contains unrecognized permissions.');
    }

    private function auditRole(Role $role): array
    {
        return [
            'name' => $role->name,
            'title' => $role->title,
            'description' => $role->description,
            'is_fixed' => (bool) $role->is_fixed,
            'is_active' => (bool) $role->is_active,
            'permissions' => $role->permissions->pluck('name')->sort()->values()->all(),
        ];
    }

    private function serializeRole(Role $role): array
    {
        $permissionNames = $role->relationLoaded('permissions')
            ? $role->permissions->pluck('name')
            : $role->permissions()->pluck('permissions.name');
        $permissions = RbacRegistry::permissions();

        return [
            'id' => $role->getKey(),
            'name' => $role->name,
            'title' => $role->title,
            'description' => $role->description,
            'is_system' => (bool) $role->is_fixed,
            'is_active' => (bool) $role->is_active,
            'staff_count' => $role->users_count ?? $role->users()->count(),
            'permissions' => $permissionNames->values()->all(),
            'permission_descriptions' => $permissionNames->mapWithKeys(fn (string $name) => [$name => $permissions[$name] ?? 'Legacy permission'])->all(),
        ];
    }
}
