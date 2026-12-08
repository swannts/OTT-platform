<?php

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const PERMISSION = 'ppv.operations.view';

    private const ROLES = ['super-admin', 'platform_admin', 'subscription_manager', 'finance_manager'];

    public function up(): void
    {
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        $permission = Permission::query()->firstOrCreate(['name' => self::PERMISSION, 'guard_name' => 'web'], ['is_fixed' => true]);
        $permission->forceFill(['is_fixed' => true])->save();
        foreach (self::ROLES as $roleName) {
            $role = Role::query()->where('name', $roleName)->where('guard_name', 'web')->first();
            if ($role && ! $role->hasPermissionTo($permission)) $role->givePermissionTo($permission);
        }
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        $permission = Permission::query()->where('name', self::PERMISSION)->where('guard_name', 'web')->first();
        if ($permission) {
            foreach (self::ROLES as $roleName) {
                $role = Role::query()->where('name', $roleName)->where('guard_name', 'web')->first();
                if ($role && $role->hasPermissionTo($permission)) $role->revokePermissionTo($permission);
            }
            $roles = DB::table(config('permission.table_names.role_has_permissions'))->where('permission_id', $permission->getKey())->exists();
            $users = DB::table(config('permission.table_names.model_has_permissions'))->where('permission_id', $permission->getKey())->exists();
            if (! $roles && ! $users) $permission->delete();
        }
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
