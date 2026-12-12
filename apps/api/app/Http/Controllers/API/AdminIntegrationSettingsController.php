<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Http\Requests\API\UpdateAdminIntegrationSettingsRequest;
use App\Services\Integrations\IntegrationSettingsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class AdminIntegrationSettingsController extends Controller
{
    public function __construct(private readonly IntegrationSettingsService $settings) {}

    public function show(Request $request): JsonResponse
    {
        abort_unless(\App\Support\Rbac\ExplicitPermission::allows($request->user(), \App\Support\Rbac\Permissions::SETTINGS_INTEGRATIONS_MANAGE), 403);

        return response()->json(['data' => $this->settings->overview()]);
    }

    public function update(UpdateAdminIntegrationSettingsRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->settings->save($request->user(), $request->validated())]);
    }
}
