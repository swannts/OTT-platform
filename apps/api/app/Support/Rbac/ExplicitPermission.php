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
        if (! self::allows($user, $name, $resourceDepartment)) {
            return false;
        }

        if (self::hasPermanentPermission($user, 'admin.departments.manage')
            || self::hasPermanentPermission($user, 'admin.roles.manage')) {
            return true;
        }

        if (! Schema::hasTable('admin_department_staff') || ! Schema::hasTable('admin_departments')) {
            return true;
        }

        $hasDepartmentMemberships = DB::table('admin_department_staff')
            ->where('user_id', $user->getKey())
            ->exists();

        if (! $hasDepartmentMemberships) {
            return true;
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
