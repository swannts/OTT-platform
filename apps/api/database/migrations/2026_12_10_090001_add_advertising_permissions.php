<?php

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const PERMISSIONS = [
        'advertising.campaigns.view' => ['super-admin', 'platform_admin', 'marketing_manager'],
        'advertising.campaigns.manage' => ['super-admin', 'marketing_manager'],
        'advertising.campaigns.approve' => ['super-admin', 'platform_admin'],
    ];

    public function up(): void
    {
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        foreach (self::PERMISSIONS as $name => $roles) {
            $permission = Permission::query()->firstOrCreate(['name' => $name, 'guard_name' => 'web'], ['is_fixed' => true]);
            $permission->forceFill(['is_fixed' => true])->save();
            foreach ($roles as $roleName) {
                $role = Role::query()->where('name', $roleName)->where('guard_name', 'web')->first();
                if ($role && ! $role->hasPermissionTo($permission)) $role->givePermissionTo($permission);
            }
        }
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        foreach (self::PERMISSIONS as $name => $roles) {
            $permission = Permission::query()->where('name', $name)->where('guard_name', 'web')->first();
            if (! $permission) continue;
            foreach ($roles as $roleName) {
                $role = Role::query()->where('name', $roleName)->where('guard_name', 'web')->first();
                if ($role && $role->hasPermissionTo($permission)) $role->revokePermissionTo($permission);
            }
            $roleAssignments = DB::table(config('permission.table_names.role_has_permissions'))->where('permission_id', $permission->getKey())->exists();
            $userAssignments = DB::table(config('permission.table_names.model_has_permissions'))->where('permission_id', $permission->getKey())->exists();
            if (! $roleAssignments && ! $userAssignments) $permission->delete();
        }
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
