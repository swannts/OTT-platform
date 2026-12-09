<?php

namespace App\Contracts\Repositories;

use App\Models\Permission;
use Illuminate\Support\Collection;

interface AdminPermissionRepositoryInterface
{
    public function listRegisteredPermissions(array $registeredNames, ?string $search, ?string $module): Collection;

    public function getAdminRolesForPermission(Permission $permission): Collection;
}
