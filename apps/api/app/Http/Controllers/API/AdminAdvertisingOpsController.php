<?php

namespace App\Http\Controllers\API;

use App\Contracts\Services\AdminAdvertisingOpsServiceInterface;
use App\Http\Controllers\Controller;
use App\Http\Requests\API\Advertising\AdvertisingOverviewRequest;
use App\Http\Requests\API\Advertising\ApproveAdDisplayCampaignRequest;
use App\Http\Requests\API\Advertising\ApproveHomepageExperimentRequest;
use App\Http\Requests\API\Advertising\MarkAdInvoicePaidRequest;
use App\Http\Requests\API\Advertising\StoreAdAdvertiserRequest;
use App\Http\Requests\API\Advertising\StoreAdAgencyRequest;
use App\Http\Requests\API\Advertising\StoreAdDisplayCampaignRequest;
use App\Http\Requests\API\Advertising\StoreAdInvoiceRequest;
use App\Http\Requests\API\Advertising\StoreHomepageExperimentRequest;
use Illuminate\Http\JsonResponse;

final class AdminAdvertisingOpsController extends Controller
{
    public function __construct(
        private readonly AdminAdvertisingOpsServiceInterface $advertising,
    ) {}

    public function overview(AdvertisingOverviewRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->advertising->overview()]);
    }

    public function storeAgency(StoreAdAgencyRequest $request): JsonResponse
    {
        return response()->json([
            'data' => $this->advertising->storeAgency($request->user(), $request->validated()),
        ], 201);
    }

    public function storeAdvertiser(StoreAdAdvertiserRequest $request): JsonResponse
    {
        return response()->json([
            'data' => $this->advertising->storeAdvertiser($request->user(), $request->validated()),
        ], 201);
    }

    public function storeDisplayCampaign(StoreAdDisplayCampaignRequest $request): JsonResponse
    {
        return response()->json([
            'data' => $this->advertising->storeDisplayCampaign($request->user(), $request->validated()),
        ], 201);
    }

    public function approveDisplayCampaign(ApproveAdDisplayCampaignRequest $request, string $campaign): JsonResponse
    {
        return response()->json([
            'data' => $this->advertising->approveDisplayCampaign($request->user(), $campaign),
        ]);
    }

    public function storeInvoice(StoreAdInvoiceRequest $request): JsonResponse
    {
        return response()->json([
            'data' => $this->advertising->storeInvoice($request->user(), $request->validated()),
        ], 201);
    }

    public function markInvoicePaid(MarkAdInvoicePaidRequest $request, string $invoice): JsonResponse
    {
        return response()->json([
            'data' => $this->advertising->markInvoicePaid($request->user(), $invoice, (string) $request->validated('payment_reference')),
        ]);
    }

    public function campaignMetrics(AdvertisingOverviewRequest $request, string $campaign): JsonResponse
    {
        return response()->json([
            'data' => $this->advertising->campaignMetrics($campaign),
        ]);
    }

    public function storeExperiment(StoreHomepageExperimentRequest $request): JsonResponse
    {
        return response()->json([
            'data' => $this->advertising->storeExperiment($request->user(), $request->validated()),
        ], 201);
    }

    public function approveExperiment(ApproveHomepageExperimentRequest $request, string $experiment): JsonResponse
    {
        return response()->json([
            'data' => $this->advertising->approveExperiment($request->user(), $experiment),
        ]);
    }
}
