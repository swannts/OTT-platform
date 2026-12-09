<?php

namespace App\Http\Controllers\API;

use App\Contracts\Services\AdminContentAcquisitionServiceInterface;
use App\Http\Controllers\Controller;
use App\Http\Requests\API\Content\DecideAcquisitionOpportunityRequest;
use App\Http\Requests\API\Content\ListAcquisitionOpportunitiesRequest;
use App\Http\Requests\API\Content\ListLicensorsRequest;
use App\Http\Requests\API\Content\ListNegotiationHistoryRequest;
use App\Http\Requests\API\Content\RecordNegotiationRequest;
use App\Http\Requests\API\Content\StoreAcquisitionOpportunityRequest;
use App\Http\Requests\API\Content\StoreLicensorRequest;
use App\Http\Requests\API\Content\SubmitAcquisitionOpportunityRequest;
use App\Http\Requests\API\Content\UpdateAcquisitionOpportunityRequest;
use App\Http\Requests\API\Content\UpdateLicensorRequest;
use App\Http\Resources\API\Content\AcquisitionOpportunityResource;
use Illuminate\Http\JsonResponse;

final class AdminContentAcquisitionController extends Controller
{
    public function __construct(
        private readonly AdminContentAcquisitionServiceInterface $acquisition,
    ) {}

    public function licensors(ListLicensorsRequest $request): JsonResponse
    {
        return response()->json($this->acquisition->listLicensors($request->validated()));
    }

    public function storeLicensor(StoreLicensorRequest $request): JsonResponse
    {
        return response()->json([
            'data' => $this->acquisition->createLicensor($request->user(), $request->validated()),
        ], 201);
    }

    public function updateLicensor(UpdateLicensorRequest $request, string $licensor): JsonResponse
    {
        return response()->json([
            'data' => $this->acquisition->updateLicensor($request->user(), $licensor, $request->validated()),
        ]);
    }

    public function opportunities(ListAcquisitionOpportunitiesRequest $request): JsonResponse
    {
        $page = $this->acquisition->listOpportunities($request->validated());
        $page->getCollection()->transform(
            fn ($opportunity): array => (new AcquisitionOpportunityResource($opportunity))->resolve($request)
        );

        return response()->json($page);
    }

    public function storeOpportunity(StoreAcquisitionOpportunityRequest $request): JsonResponse
    {
        $opportunity = $this->acquisition->createOpportunity($request->user(), $request->validated());

        return response()->json([
            'data' => (new AcquisitionOpportunityResource($opportunity))->resolve($request),
        ], 201);
    }

    public function updateOpportunity(UpdateAcquisitionOpportunityRequest $request, string $opportunity): JsonResponse
    {
        $updated = $this->acquisition->updateOpportunity($request->user(), $opportunity, $request->validated());

        return response()->json([
            'data' => (new AcquisitionOpportunityResource($updated))->resolve($request),
        ]);
    }

    public function submitOpportunity(SubmitAcquisitionOpportunityRequest $request, string $opportunity): JsonResponse
    {
        $submitted = $this->acquisition->submitOpportunity($request->user(), $opportunity);

        return response()->json([
            'data' => (new AcquisitionOpportunityResource($submitted))->resolve($request),
        ]);
    }

    public function decideOpportunity(DecideAcquisitionOpportunityRequest $request, string $opportunity): JsonResponse
    {
        $decided = $this->acquisition->decideOpportunity($request->user(), $opportunity, $request->validated());

        return response()->json([
            'data' => (new AcquisitionOpportunityResource($decided))->resolve($request),
        ]);
    }

    public function negotiationHistory(ListNegotiationHistoryRequest $request, string $opportunity): JsonResponse
    {
        $result = $this->acquisition->negotiationHistory($request->user(), $opportunity);

        return response()->json([
            'data' => $result['entries'],
            'idempotency_key' => $result['idempotency_key'],
        ]);
    }

    public function recordNegotiation(RecordNegotiationRequest $request, string $opportunity): JsonResponse
    {
        $result = $this->acquisition->recordNegotiation($request->user(), $opportunity, $request->validated());

        return response()->json([
            'data' => $result['entry'],
        ], $result['created'] ? 201 : 200);
    }
}
