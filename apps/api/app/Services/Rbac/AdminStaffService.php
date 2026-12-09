<?php

namespace App\Services\Rbac;

use App\Contracts\Repositories\AdminStaffRepositoryInterface;
use App\Contracts\Services\AdminStaffServiceInterface;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Policies\AdminRolePolicy;
use App\Support\Rbac\AdminAuditLogger;
use App\Support\Rbac\RbacRegistry;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class AdminStaffService implements AdminStaffServiceInterface
{
    public function __construct(
        private readonly AdminStaffRepositoryInterface $repository,
        private readonly AdminRolePolicy $rolePolicy,
        private readonly AdminAuditLogger $audit,
    ) {
    }

    public function index(array $filters): array
    {
        $perPage = min(max((int) ($filters['per_page'] ?? 25), 1), 100);
        $staff = $this->repository->paginateStaff($filters, $perPage);

        return [
            'data' => collect($staff->items())->map(fn (User $user) => $this->serializeStaff($user))->values(),
            'meta' => [
                'current_page' => $staff->currentPage(),
                'last_page' => $staff->lastPage(),
                'per_page' => $staff->perPage(),
                'total' => $staff->total(),
            ],
        ];
    }

    public function updateRoles(User $actor, User $target, array $data): array
    {
        abort_unless($this->isStaff($target), 404);

        $desiredRoles = $this->repository->getActiveAdminRolesByName($data['role_names']);
        abort_if($desiredRoles->count() !== count($data['role_names']), 422, 'One or more selected roles are unavailable.');
        foreach ($desiredRoles as $role) {
            abort_unless($this->rolePolicy->assign($actor, $role), 403);
        }

        $currentNames = $this->activeAdminRoles($target)->pluck('name')->all();
        $desiredNames = $desiredRoles->pluck('name')->all();
        $superAdminChange = in_array('super-admin', array_unique([...$currentNames, ...$desiredNames]), true)
            && in_array('super-admin', $currentNames, true) !== in_array('super-admin', $desiredNames, true);
        if ($superAdminChange) {
            $superAdminRole = $this->repository->findActiveSuperAdminRole();
            abort_unless(
                $superAdminRole && $this->rolePolicy->assign($actor, $superAdminRole),
                403
            );
            abort_unless(isset($data['current_password']) && Hash::check($data['current_password'], $actor->password), 403, 'Re-enter your password to change Super Admin access.');
            abort_if($actor->is($target), 422, 'A Super Admin cannot change their own Super Admin access.');
        }

        $before = $currentNames;
        DB::transaction(function () use ($actor, $target, $desiredRoles, $before, $desiredNames): void {
            $lockedUser = $this->repository->findUserForUpdateOrFail($target->getKey());
            $removesSuperAdmin = in_array('super-admin', $before, true) && ! in_array('super-admin', $desiredNames, true);
            if ($removesSuperAdmin) {
                abort_if($this->repository->activeSuperAdminCount() <= 1, 409, 'The final active Super Admin cannot be removed.');
            }

            $nonAdminRoles = $lockedUser->roles()->where('roles.is_admin_role', false)->get();
            $lockedUser->syncRoles($nonAdminRoles->merge($desiredRoles)->pluck('name')->all());
            $this->audit->record($actor, 'staff.roles.updated', User::class, $lockedUser->getKey(), ['role_names' => $before], ['role_names' => $desiredNames]);
        });

        return $this->serializeStaff($target->fresh()->load('roles'));
    }

    public function updateStatus(User $actor, User $target, bool $active): array
    {
        DB::transaction(function () use ($actor, $target, $active): void {
            $lockedUser = $this->repository->findUserForUpdateOrFail($target->getKey());
            abort_unless($this->isStaff($lockedUser), 404);
            abort_if($actor->is($lockedUser), 422, 'You cannot deactivate your own staff account.');

            $before = ['active' => (bool) $lockedUser->status];
            $deactivatesSuperAdmin = $before['active'] && ! $active
                && $this->activeAdminRoles($lockedUser)->contains(static fn (Role $role): bool => $role->name === 'super-admin');

            if ($deactivatesSuperAdmin) {
                abort_if($this->repository->activeSuperAdminCount() <= 1, 409, 'The final active Super Admin cannot be deactivated.');
            }
            $lockedUser->forceFill(['status' => $active ? 1 : 0])->save();
            if (! $active) {
                $lockedUser->tokens()->delete();
            }
            $this->audit->record($actor, 'staff.status.updated', User::class, $lockedUser->getKey(), $before, ['active' => (bool) $lockedUser->status]);
        });

        return $this->serializeStaff($target->fresh()->load('roles'));
    }

    public function revokeSessions(User $actor, User $target): void
    {
        abort_unless($this->isStaff($target), 404);

        $tokenCount = $target->tokens()->count();
        DB::transaction(function () use ($actor, $target, $tokenCount): void {
            $target->tokens()->delete();
            $this->audit->record($actor, 'staff.sessions.revoked', User::class, $target->getKey(), ['active_token_count' => $tokenCount], ['active_token_count' => 0]);
        });
    }

    public function effectivePermissions(User $target): Collection
    {
        abort_unless($this->isStaff($target), 404);

        $permissionIds = $target->getDirectPermissions()->pluck('id')
            ->merge($this->activeAdminRoles($target)->load('permissions')->flatMap(fn (Role $role) => $role->permissions->pluck('id')))
            ->unique()
            ->values();
        $descriptions = RbacRegistry::permissions();

        return $this->repository->getPermissionsByIds($permissionIds)->map(fn (Permission $permission) => [
            'name' => $permission->name,
            'description' => $descriptions[$permission->name] ?? 'Legacy permission',
            'direct' => $target->getDirectPermissions()->contains(fn (Permission $direct) => $direct->is($permission)),
        ]);
    }

    private function activeAdminRoles(User $user): Collection
    {
        return $user->roles()->where('roles.is_admin_role', true)->where('roles.is_active', true)->get();
    }

    private function isStaff(User $user): bool
    {
        return $user->roles()->where('roles.is_admin_role', true)->exists();
    }

    private function serializeStaff(User $user): array
    {
        $roles = $user->relationLoaded('roles')
            ? $user->roles
            : $user->roles()->where('roles.is_admin_role', true)->get();

        return [
            'id' => $user->getKey(),
            'name' => trim(($user->first_name ?? '').' '.($user->last_name ?? '')) ?: $user->email,
            'email' => $user->email,
            'active' => (bool) $user->status,
            'roles' => $roles->where('is_admin_role', true)->map(fn (Role $role) => [
                'name' => $role->name,
                'title' => $role->title,
                'active' => (bool) $role->is_active,
            ])->values(),
        ];
    }
}
