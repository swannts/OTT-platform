<?php

namespace App\Http\Controllers\API;

use App\Contracts\Services\AdminRoyaltyServiceInterface;
use App\Http\Controllers\Controller;
use App\Http\Requests\API\Finance\AddRoyaltyAdjustmentRequest;
use App\Http\Requests\API\Finance\ApproveAcquisitionCommercialsRequest;
use App\Http\Requests\API\Finance\ApprovePartnerCommissionRequest;
use App\Http\Requests\API\Finance\ApproveRoyaltyRuleRequest;
use App\Http\Requests\API\Finance\FulfillAcquisitionObligationRequest;
use App\Http\Requests\API\Finance\GenerateRoyaltyStatementRequest;
use App\Http\Requests\API\Finance\ResolveRoyaltyDisputeRequest;
use App\Http\Requests\API\Finance\SaveAcquisitionCommercialsRequest;
use App\Http\Requests\API\Finance\SettleRoyaltyStatementRequest;
use App\Http\Requests\API\Finance\StorePartnerCommissionRequest;
use App\Http\Requests\API\Finance\StoreRoyaltyDisputeRequest;
use App\Http\Requests\API\Finance\StoreRoyaltyRuleRequest;
use App\Http\Requests\API\Finance\ViewRoyaltiesRequest;
use Illuminate\Http\JsonResponse;

final class AdminRoyaltyController extends Controller
{
    public function __construct(
        private readonly AdminRoyaltyServiceInterface $royalties,
    ) {}

    public function rules(ViewRoyaltiesRequest $request): JsonResponse
    {
        return response()->json($this->royalties->rules());
    }

    public function storeRule(StoreRoyaltyRuleRequest $request): JsonResponse
    {
        return response()->json([
            'data' => $this->royalties->storeRule($request->user(), $request->validated()),
        ], 201);
    }

    public function approveRule(ApproveRoyaltyRuleRequest $request, string $rule): JsonResponse
    {
        return response()->json([
            'data' => $this->royalties->approveRule($request->user(), $rule),
        ]);
    }

    public function statements(ViewRoyaltiesRequest $request): JsonResponse
    {
        return response()->json($this->royalties->statements());
    }

    public function generateStatement(GenerateRoyaltyStatementRequest $request): JsonResponse
    {
        return response()->json([
            'data' => $this->royalties->generateStatement($request->user(), $request->validated()),
        ], 201);
    }

    public function approveAndSettleStatement(SettleRoyaltyStatementRequest $request, string $statement): JsonResponse
    {
        return response()->json([
            'data' => $this->royalties->approveAndSettleStatement($request->user(), $statement, $request->validated()),
        ]);
    }

    public function addAdjustment(AddRoyaltyAdjustmentRequest $request, string $statement): JsonResponse
    {
        return response()->json([
            'data' => $this->royalties->addAdjustment($request->user(), $statement, $request->validated()),
        ]);
    }

    public function disputes(ViewRoyaltiesRequest $request): JsonResponse
    {
        return response()->json($this->royalties->disputes());
    }

    public function storeDispute(StoreRoyaltyDisputeRequest $request): JsonResponse
    {
        return response()->json([
            'data' => $this->royalties->storeDispute($request->user(), $request->validated()),
        ], 201);
    }

    public function resolveDispute(ResolveRoyaltyDisputeRequest $request, string $dispute): JsonResponse
    {
        return response()->json([
            'data' => $this->royalties->resolveDispute($request->user(), $dispute, $request->validated()),
        ]);
    }

    public function getAcquisitionCommercials(ViewRoyaltiesRequest $request, string $opportunity): JsonResponse
    {
        return response()->json([
            'data' => $this->royalties->getAcquisitionCommercials($opportunity),
        ]);
    }

    public function saveAcquisitionCommercials(SaveAcquisitionCommercialsRequest $request, string $opportunity): JsonResponse
    {
        return response()->json([
            'data' => $this->royalties->saveAcquisitionCommercials($request->user(), $opportunity, $request->validated()),
        ]);
    }

    public function approveAcquisitionCommercials(ApproveAcquisitionCommercialsRequest $request, string $opportunity): JsonResponse
    {
        return response()->json([
            'data' => $this->royalties->approveAcquisitionCommercials($request->user(), $opportunity),
        ]);
    }

    public function fulfillAcquisitionObligation(FulfillAcquisitionObligationRequest $request, string $opportunity, string $obligation): JsonResponse
    {
        return response()->json([
            'data' => $this->royalties->fulfillAcquisitionObligation($request->user(), $opportunity, $obligation, $request->validated()),
        ]);
    }

    public function listPartnerCommissions(ViewRoyaltiesRequest $request, string $partner): JsonResponse
    {
        return response()->json($this->royalties->listPartnerCommissions($partner));
    }

    public function storePartnerCommission(StorePartnerCommissionRequest $request, string $partner): JsonResponse
    {
        return response()->json([
            'data' => $this->royalties->storePartnerCommission($request->user(), $partner, $request->validated()),
        ], 201);
    }

    public function approvePartnerCommission(ApprovePartnerCommissionRequest $request, string $commission): JsonResponse
    {
        return response()->json([
            'data' => $this->royalties->approvePartnerCommission($request->user(), $commission),
        ]);
    }

    public function partnerFinancialSummary(ViewRoyaltiesRequest $request, string $partner): JsonResponse
    {
        return response()->json([
            'data' => $this->royalties->partnerFinancialSummary($partner),
        ]);
    }
}
