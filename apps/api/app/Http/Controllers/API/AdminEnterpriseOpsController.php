<?php

namespace App\Http\Controllers\API;

use App\Contracts\Services\AdminEnterpriseOpsServiceInterface;
use App\Http\Controllers\Controller;
use App\Http\Requests\API\Operations\EnterpriseOpsOverviewRequest;
use App\Http\Requests\API\Operations\SaveAlertThresholdRequest;
use App\Http\Requests\API\Operations\SaveApprovalPolicyRequest;
use App\Http\Requests\API\Operations\SaveFeatureFlagRequest;
use App\Http\Requests\API\Operations\SavePlatformSettingsRequest;
use App\Http\Requests\API\Operations\SaveTranscodeProfileRequest;
use App\Http\Requests\API\Operations\SaveTranslationOverrideRequest;
use App\Http\Requests\API\Operations\StoreEnterpriseRecurringTaskRequest;
use Illuminate\Http\JsonResponse;

final class AdminEnterpriseOpsController extends Controller
{
    public function __construct(
        private readonly AdminEnterpriseOpsServiceInterface $enterpriseOps,
    ) {}

    public function overview(EnterpriseOpsOverviewRequest $request): JsonResponse
    {
        return response()->json([
            'data' => $this->enterpriseOps->overview($request->user()),
        ]);
    }

    public function saveTranscodeProfile(SaveTranscodeProfileRequest $request): JsonResponse
    {
        return response()->json([
            'data' => $this->enterpriseOps->saveTranscodeProfile($request->user(), $request->validated()),
        ]);
    }

    public function saveAlertThreshold(SaveAlertThresholdRequest $request): JsonResponse
    {
        return response()->json([
            'data' => $this->enterpriseOps->saveAlertThreshold($request->user(), $request->validated()),
        ]);
    }

    public function saveFeatureFlag(SaveFeatureFlagRequest $request): JsonResponse
    {
        return response()->json([
            'data' => $this->enterpriseOps->saveFeatureFlag($request->user(), $request->validated()),
        ]);
    }

    public function savePlatformSettings(SavePlatformSettingsRequest $request): JsonResponse
    {
        return response()->json([
            'data' => $this->enterpriseOps->savePlatformSettings($request->user(), $request->validated()),
        ]);
    }

    public function saveTranslation(SaveTranslationOverrideRequest $request): JsonResponse
    {
        $this->enterpriseOps->saveTranslation($request->user(), $request->validated());

        return response()->json(['message' => 'Translation override saved.']);
    }

    public function saveApprovalPolicy(SaveApprovalPolicyRequest $request): JsonResponse
    {
        return response()->json([
            'data' => $this->enterpriseOps->saveApprovalPolicy($request->user(), $request->validated()),
        ]);
    }

    public function storeRecurringTask(StoreEnterpriseRecurringTaskRequest $request): JsonResponse
    {
        return response()->json([
            'data' => $this->enterpriseOps->storeRecurringTask($request->user(), $request->validated()),
        ], 201);
    }
}
