<?php

namespace App\Http\Controllers\API;

use App\Contracts\Services\AdminInvitationServiceInterface;
use App\Http\Controllers\Controller;
use App\Http\Requests\API\Rbac\AcceptAdminInvitationRequest;
use App\Http\Requests\API\Rbac\StoreAdminInvitationRequest;
use Illuminate\Http\JsonResponse;

class AdminInvitationController extends Controller
{
    public function __construct(
        private readonly AdminInvitationServiceInterface $service,
    ) {
    }

    public function store(StoreAdminInvitationRequest $request): JsonResponse
    {
        $result = $this->service->store($request->user(), $request->validated());
        if ($result['delivery_failed']) {
            return response()->json(['message' => 'The invitation could not be delivered.'], 503);
        }

        return response()->json(['message' => 'Invitation sent.', 'expires_at' => $result['expires_at']], 201);
    }

    public function accept(AcceptAdminInvitationRequest $request): JsonResponse
    {
        $result = $this->service->accept($request->validated());

        return response()->json(['message' => 'Invitation accepted. You can now sign in.', 'user_id' => $result['user_id']], 201);
    }
}
