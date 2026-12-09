<?php

namespace App\Http\Controllers\API;

use App\Contracts\Services\AdminRoleManagementServiceInterface;
use App\Http\Controllers\Controller;
use App\Http\Requests\API\Rbac\ListAdminRolesRequest;
use App\Http\Requests\API\Rbac\ManageAdminRoleRequest;
use App\Http\Requests\API\Rbac\StoreAdminRoleRequest;
use App\Http\Requests\API\Rbac\UpdateAdminRoleRequest;
use App\Models\Role;
use Illuminate\Http\JsonResponse;

class AdminRoleManagementController extends Controller
{
    public function __construct(
        private readonly AdminRoleManagementServiceInterface $service,
    ) {
    }

    public function index(ListAdminRolesRequest $request): JsonResponse
    {
        return response()->json($this->service->index($request->validated()));
    }

    public function store(StoreAdminRoleRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->service->store($request->user(), $request->validated())], 201);
    }

    public function show(ManageAdminRoleRequest $request, Role $role): JsonResponse
    {
        return response()->json($this->service->show($role));
    }

    public function update(UpdateAdminRoleRequest $request, Role $role): JsonResponse
    {
        return response()->json(['data' => $this->service->update($request->user(), $role, $request->validated())], 200);
    }

    public function destroy(ManageAdminRoleRequest $request, Role $role): JsonResponse
    {
        $this->service->destroy($request->user(), $role);

        return response()->json(['message' => 'Role deleted.']);
    }
}
