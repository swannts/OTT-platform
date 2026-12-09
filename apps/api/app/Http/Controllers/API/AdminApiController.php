<?php

namespace App\Http\Controllers\API;

use App\Contracts\Services\AdminAuthServiceInterface;
use App\Http\Controllers\Controller;
use App\Http\Requests\API\Admin\AdminLoginRequest;
use App\Http\Requests\API\Admin\AdminSessionRequest;
use Illuminate\Http\JsonResponse;

class AdminApiController extends Controller
{
    public function __construct(
        private readonly AdminAuthServiceInterface $service,
    ) {
    }

    public function login(AdminLoginRequest $request): JsonResponse
    {
        $authenticated = $this->service->login($request->validated());

        if (! $authenticated) {
            return response()->json(['message' => 'The provided credentials are invalid.'], 422);
        }

        return response()->json($authenticated);
    }

    public function me(AdminSessionRequest $request): JsonResponse
    {
        return response()->json(['user' => $this->service->me($request->user())]);
    }

    public function logout(AdminSessionRequest $request): JsonResponse
    {
        $this->service->logout($request->user());

        return response()->json(['message' => 'Signed out.']);
    }

    public function dashboard(): JsonResponse
    {
        return response()->json($this->service->dashboard());
    }
}
