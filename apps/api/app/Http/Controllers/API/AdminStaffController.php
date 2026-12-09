<?php

namespace App\Http\Controllers\API;

use App\Contracts\Services\AdminStaffServiceInterface;
use App\Http\Controllers\Controller;
use App\Http\Requests\API\Rbac\ListAdminStaffRequest;
use App\Http\Requests\API\Rbac\RevokeAdminStaffSessionsRequest;
use App\Http\Requests\API\Rbac\UpdateAdminStaffRolesRequest;
use App\Http\Requests\API\Rbac\UpdateAdminStaffStatusRequest;
use App\Http\Requests\API\Rbac\ViewAdminStaffPermissionsRequest;
use App\Models\User;
use Illuminate\Http\JsonResponse;

class AdminStaffController extends Controller
{
    public function __construct(
        private readonly AdminStaffServiceInterface $service,
    ) {
    }

    public function index(ListAdminStaffRequest $request): JsonResponse
    {
        return response()->json($this->service->index($request->validated()));
    }

    public function updateRoles(UpdateAdminStaffRolesRequest $request, User $user): JsonResponse
    {
        return response()->json(['data' => $this->service->updateRoles($request->user(), $user, $request->validated())]);
    }

    public function updateStatus(UpdateAdminStaffStatusRequest $request, User $user): JsonResponse
    {
        return response()->json(['data' => $this->service->updateStatus($request->user(), $user, (bool) $request->validated('active'))]);
    }

    public function revokeSessions(RevokeAdminStaffSessionsRequest $request, User $user): JsonResponse
    {
        $this->service->revokeSessions($request->user(), $user);

        return response()->json(['message' => 'Staff sessions revoked.']);
    }

    public function effectivePermissions(ViewAdminStaffPermissionsRequest $request, User $user): JsonResponse
    {
        return response()->json(['data' => $this->service->effectivePermissions($user)]);
    }
}
