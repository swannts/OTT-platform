<?php

namespace App\Support\Rbac;

use App\Models\Permission;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Checks Spatie grants and active temporary permissions directly, without consulting Laravel Gate overrides. */
final class ExplicitPermission
{
    public static function isAccountEligible(User $user): bool
    {
        return $user->newQuery()
            ->whereKey($user->getKey())
            ->where('status', 1)
            ->where('is_banned', 0)
            ->whereNull('deleted_at')
            ->exists();
    }

    public static function hasGlobalOverride(User $user): bool
    {
        if (! self::isAccountEligible($user)) {
            return false;
        }

        return $user->roles()
            ->whereIn('roles.name', ['super-admin', 'admin'])
            ->where('roles.is_active', true)
            ->exists();
    }

    public static function isSuperAdmin(User $user): bool
    {
        if (! self::isAccountEligible($user)) {
            return false;
        }

        return $user->roles()
            ->where('roles.name', 'super-admin')
            ->where('roles.is_active', true)
            ->exists();
    }

    public static function allows(User $user, string $name, ?string $resourceDepartment = null): bool
    {
        if (! self::isAccountEligible($user)) {
            return false;
        }

        if ($resourceDepartment !== null && trim($resourceDepartment) === '') {
            return false;
        }

        if (self::hasGlobalOverride($user)) {
            return true;
        }

        $permission = Permission::query()
            ->where('name', $name)
            ->where('guard_name', 'web')
            ->first();

        if ($permission === null) {
            return false;
        }

        $hasPermanent = self::hasPermanentPermissionRecord($user, $permission);
        [$hasUnscopedTemp, $scopedTempDeptIds] = self::resolveActiveTemporaryScopes($user, $name);

        if (! $hasPermanent && ! $hasUnscopedTemp && $scopedTempDeptIds === []) {
            return false;
        }

        if ($resourceDepartment === null) {
            return $hasPermanent || $hasUnscopedTemp;
        }

        if (! Schema::hasTable('admin_department_staff') || ! Schema::hasTable('admin_departments')) {
            return false;
        }

        $targetDeptId = DB::table('admin_departments')
            ->where('is_active', true)
            ->where(function ($q) use ($resourceDepartment): void {
                $q->where('id', $resourceDepartment)->orWhere('slug', $resourceDepartment);
            })
            ->value('id');

        if ($targetDeptId === null) {
            return false;
        }

        $targetDeptId = (string) $targetDeptId;
        $hasAnyAssignment = self::hasAnyDepartmentAssignment($user);
        $memberDeptIds = self::activeMemberDepartmentIds($user);

        if ($hasPermanent || $hasUnscopedTemp) {
            // Staff without any department assignment act globally for permanent/unscoped grants;
            // staff assigned to inactive departments fail closed rather than escalating to global access.
            if (! $hasAnyAssignment) {
                return true;
            }

            return in_array($targetDeptId, $memberDeptIds, true);
        }

        return in_array($targetDeptId, $memberDeptIds, true)
            && in_array($targetDeptId, $scopedTempDeptIds, true);
    }

    public static function allowsForDepartment(User $user, string $name, string $resourceDepartment): bool
    {
        if (trim($resourceDepartment) === '') {
            return false;
        }

        return self::allows($user, $name, $resourceDepartment);
    }

    /**
     * Authoritative department scoping helper reconciled with allows() / allowsForDepartment().
     *
     * Returns null ONLY for active global override roles or non-departmental staff with
     * permanent/unscoped grants for $permission.
     * Department membership or department-management permissions alone NEVER grant $permission.
     * Fails closed (returns []) when ineligible, lacking $permission, or department schema is absent.
     *
     * @return list<string>|null
     */
    public static function authorizedDepartmentIds(User $user, string $permission): ?array
    {
        if (! self::isAccountEligible($user)) {
            return [];
        }

        if (self::hasGlobalOverride($user)) {
            return null;
        }

        $permissionRecord = Permission::query()
            ->where('name', $permission)
            ->where('guard_name', 'web')
            ->first();

        if ($permissionRecord === null) {
            return [];
        }

        $hasPermanent = self::hasPermanentPermissionRecord($user, $permissionRecord);
        [$hasUnscopedTemp, $scopedTempDeptIds] = self::resolveActiveTemporaryScopes($user, $permission);

        if (! $hasPermanent && ! $hasUnscopedTemp && $scopedTempDeptIds === []) {
            return [];
        }

        if (! Schema::hasTable('admin_department_staff') || ! Schema::hasTable('admin_departments')) {
            return [];
        }

        $hasAnyAssignment = self::hasAnyDepartmentAssignment($user);
        $memberDeptIds = self::activeMemberDepartmentIds($user);

        if ($hasPermanent || $hasUnscopedTemp) {
            if (! $hasAnyAssignment) {
                return null;
            }

            return $memberDeptIds;
        }

        return array_values(array_intersect($memberDeptIds, $scopedTempDeptIds));
    }

    /**
     * @return array{0: bool, 1: list<string>}
     */
    private static function resolveActiveTemporaryScopes(User $user, string $permission): array
    {
        if (! Schema::hasTable('admin_temporary_permissions')) {
            return [false, []];
        }

        $scopes = DB::table('admin_temporary_permissions')
            ->where('grantee_id', $user->getKey())
            ->where('permission', $permission)
            ->where('status', 'active')
            ->whereNull('revoked_at')
            ->where('expires_at', '>', now('UTC'))
            ->pluck('department_scope')
            ->all();

        $hasUnscoped = false;
        $scopedIds = [];
        $hasDeptTable = Schema::hasTable('admin_departments');

        foreach ($scopes as $scope) {
            $trim = trim((string) ($scope ?? ''));
            if ($trim === '') {
                $hasUnscoped = true;
            } elseif ($hasDeptTable) {
                $deptId = DB::table('admin_departments')
                    ->where('is_active', true)
                    ->where(function ($q) use ($trim): void {
                        $q->where('slug', $trim)->orWhere('id', $trim);
                    })
                    ->value('id');
                if ($deptId !== null) {
                    $scopedIds[] = (string) $deptId;
                }
            }
        }

        return [$hasUnscoped, array_values(array_unique($scopedIds))];
    }

    private static function hasAnyDepartmentAssignment(User $user): bool
    {
        if (! Schema::hasTable('admin_department_staff')) {
            return false;
        }

        return DB::table('admin_department_staff')
            ->where('user_id', $user->getKey())
            ->exists();
    }

    /** @return list<string> */
    private static function activeMemberDepartmentIds(User $user): array
    {
        if (! Schema::hasTable('admin_department_staff') || ! Schema::hasTable('admin_departments')) {
            return [];
        }

        return DB::table('admin_department_staff as ds')
            ->join('admin_departments as d', 'd.id', '=', 'ds.department_id')
            ->where('ds.user_id', $user->getKey())
            ->where('d.is_active', true)
            ->pluck('d.id')
            ->map(fn ($id): string => (string) $id)
            ->values()
            ->all();
    }

    private static function hasPermanentPermissionRecord(User $user, Permission $permission): bool
    {
        return $user->permissions()->whereKey($permission->getKey())->exists()
            || $user->roles()->where('roles.is_active', true)->whereHas('permissions', static function ($query) use ($permission): void {
                $query->whereKey($permission->getKey());
            })->exists();
    }
}
