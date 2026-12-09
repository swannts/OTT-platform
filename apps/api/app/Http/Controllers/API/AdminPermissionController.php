<?php

namespace App\Http\Controllers\API;

use App\Contracts\Services\AdminPermissionServiceInterface;
use App\Http\Controllers\Controller;
use App\Http\Requests\API\Rbac\ListAdminPermissionsRequest;
use Illuminate\Http\JsonResponse;

class AdminPermissionController extends Controller
{
    public function __construct(
        private readonly AdminPermissionServiceInterface $service,
    ) {
    }

    public function index(ListAdminPermissionsRequest $request): JsonResponse
    {
        $validated = $request->validated();

        return response()->json($this->service->index($validated['search'] ?? null, $validated['module'] ?? null));
    }
}
