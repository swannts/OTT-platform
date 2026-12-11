<?php

namespace App\Support\Rbac;

use App\Models\Permission;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Checks Spatie grants and active temporary permissions directly, without consulting Laravel Gate overrides. */
final class ExplicitPermission
{
    public static function allows(User $user, string $name, ?string $resourceDepartment = null): bool
    {
        $accountIsEligible = $user->newQuery()
            ->whereKey($user->getKey())
            ->where('status', 1)
            ->where('is_banned', 0)
            ->exists();

        if (! $accountIsEligible) {
            return false;
        }

        $permission = Permission::query()
            ->where('name', $name)
            ->where('guard_name', 'web')
            ->first();

        if ($permission === null) {
            return false;
        }

        if ($user->permissions()->whereKey($permission->getKey())->exists()
            || $user->roles()->where('roles.is_active', true)->whereHas('permissions', static function ($query) use ($permission): void {
                $query->whereKey($permission->getKey());
            })->exists()) {
            return true;
        }

        if (Schema::hasTable('admin_temporary_permissions')) {
            $grants = DB::table('admin_temporary_permissions')
                ->where('grantee_id', $user->getKey())
                ->where('permission', $name)
                ->where('status', 'active')
                ->whereNull('revoked_at')
                ->where('expires_at', '>', now('UTC'))
                ->get(['department_scope']);

            foreach ($grants as $grant) {
                $scope = trim((string) ($grant->department_scope ?? ''));
                if ($scope === '') {
                    return true;
                }
                if ($resourceDepartment === null || $resourceDepartment === '') {
                    continue;
                }
                if (Schema::hasTable('admin_department_staff') && Schema::hasTable('admin_departments')) {
                    $department = DB::table('admin_departments')
                        ->where('is_active', true)
                        ->where(function ($q) use ($scope): void {
                            $q->where('slug', $scope)->orWhere('id', $scope);
                        })
                        ->first(['id', 'slug']);
                    if (! $department) {
                        continue;
                    }
                    $matchesResource = $resourceDepartment === (string) $department->id || $resourceDepartment === (string) $department->slug;
                    if (! $matchesResource) {
                        continue;
                    }
                    $inDepartment = DB::table('admin_department_staff')
                        ->where('user_id', $user->getKey())
                        ->where('department_id', $department->id)
                        ->exists();
                    if ($inDepartment) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    public static function allowsForDepartment(User $user, string $name, string $resourceDepartment): bool
    {
        if (trim($resourceDepartment) === '') {
            return false;
        }

        if (! self::allows($user, $name, $resourceDepartment)) {
            return false;
        }

        if (self::hasPermanentPermission($user, 'admin.departments.manage')
            || self::hasPermanentPermission($user, 'admin.roles.manage')) {
            return true;
        }

        if (! Schema::hasTable('admin_department_staff') || ! Schema::hasTable('admin_departments')) {
            return false;
        }

        $hasDepartmentMemberships = DB::table('admin_department_staff')
            ->where('user_id', $user->getKey())
            ->exists();

        if (! $hasDepartmentMemberships) {
            return self::hasPermanentPermission($user, $name);
        }

        return DB::table('admin_department_staff as ds')
            ->join('admin_departments as d', 'd.id', '=', 'ds.department_id')
            ->where('ds.user_id', $user->getKey())
            ->where('d.is_active', true)
            ->where(function ($q) use ($resourceDepartment): void {
                $q->where('d.id', $resourceDepartment)->orWhere('d.slug', $resourceDepartment);
            })
            ->exists();
    }

    /**
     * Authoritative department scoping helper.
     *
     * Returns null only when $user holds unrestricted global/department-override access.
     * Otherwise returns the exact list of active department IDs the user may read for $permission.
     * Fails closed (returns []) when department tables are absent or ownership cannot be resolved.
     *
     * @return list<string>|null
     */
    public static function authorizedDepartmentIds(User $user, string $permission): ?array
    {
        if ((method_exists($user, 'hasAnyRole') && $user->hasAnyRole(['super-admin', 'admin']))
            || self::hasPermanentPermission($user, Permissions::ADMIN_DEPARTMENTS_MANAGE)
            || self::hasPermanentPermission($user, Permissions::ADMIN_ROLES_UPDATE)
            || self::hasPermanentPermission($user, 'admin.roles.manage')) {
            return null;
        }

        if (! Schema::hasTable('admin_department_staff') || ! Schema::hasTable('admin_departments')) {
            return [];
        }

        $memberDeptIds = DB::table('admin_department_staff as ds')
            ->join('admin_departments as d', 'd.id', '=', 'ds.department_id')
            ->where('ds.user_id', $user->getKey())
            ->where('d.is_active', true)
            ->pluck('d.id')
            ->map(fn ($id): string => (string) $id)
            ->all();

        $tempScopes = Schema::hasTable('admin_temporary_permissions')
            ? DB::table('admin_temporary_permissions')
                ->where('grantee_id', $user->getKey())
                ->where('permission', $permission)
                ->where('status', 'active')
                ->whereNull('revoked_at')
                ->where('expires_at', '>', now('UTC'))
                ->pluck('department_scope')
                ->all()
            : [];

        $hasUnscopedTemp = false;
        $scopedTempIds = [];
        foreach ($tempScopes as $scope) {
            $trim = trim((string) ($scope ?? ''));
            if ($trim === '') {
                $hasUnscopedTemp = true;
            } else {
                $deptId = DB::table('admin_departments')
                    ->where('is_active', true)
                    ->where(function ($q) use ($trim): void {
                        $q->where('slug', $trim)->orWhere('id', $trim);
                    })
                    ->value('id');
                if ($deptId !== null) {
                    $scopedTempIds[] = (string) $deptId;
                }
            }
        }

        if ($memberDeptIds !== []) {
            if ($scopedTempIds !== [] && ! $hasUnscopedTemp && ! self::hasPermanentPermission($user, $permission)) {
                return array_values(array_intersect($memberDeptIds, $scopedTempIds));
            }

            return $memberDeptIds;
        }

        if ($scopedTempIds !== [] && ! $hasUnscopedTemp) {
            return array_values(array_unique($scopedTempIds));
        }

        if ($hasUnscopedTemp || self::hasPermanentPermission($user, $permission)) {
            return null;
        }

        return [];
    }

    private static function hasPermanentPermission(User $user, string $name): bool
    {
        $permission = Permission::query()
            ->where('name', $name)
            ->where('guard_name', 'web')
            ->first();

        if ($permission === null) {
            return false;
        }

        return $user->permissions()->whereKey($permission->getKey())->exists()
            || $user->roles()->where('roles.is_active', true)->whereHas('permissions', static function ($query) use ($permission): void {
                $query->whereKey($permission->getKey());
            })->exists();
    }
}
