<?php

namespace App\Http\Controllers\API;

use App\Contracts\Services\AdminContentSuitabilityServiceInterface;
use App\Http\Controllers\Controller;
use App\Http\Requests\API\Content\ListSuitabilityCriteriaRequest;
use App\Http\Requests\API\Content\SaveSuitabilityAssessmentRequest;
use App\Http\Requests\API\Content\ShowSuitabilityAssessmentRequest;
use App\Http\Requests\API\Content\StoreSuitabilityCriterionRequest;
use App\Http\Requests\API\Content\UpdateSuitabilityCriterionRequest;
use App\Http\Resources\API\Content\ContentSuitabilityCriterionResource;
use Illuminate\Http\JsonResponse;

final class AdminContentSuitabilityController extends Controller
{
    public function __construct(
        private readonly AdminContentSuitabilityServiceInterface $suitability,
    ) {}

    public function criteria(ListSuitabilityCriteriaRequest $request): JsonResponse
    {
        $criteria = $this->suitability->listCriteria($request->user(), $request->boolean('include_disabled'));

        return response()->json([
            'data' => ContentSuitabilityCriterionResource::collection($criteria)->resolve(),
        ]);
    }

    public function storeCriterion(StoreSuitabilityCriterionRequest $request): JsonResponse
    {
        $criterion = $this->suitability->createCriterion($request->user(), $request->validated());

        return response()->json([
            'data' => (new ContentSuitabilityCriterionResource($criterion))->resolve(),
        ], 201);
    }

    public function updateCriterion(UpdateSuitabilityCriterionRequest $request, string $criterion): JsonResponse
    {
        $data = $request->validated();
        abort_if(count(array_diff(array_keys($data), ['reason'])) === 0, 422, 'Provide at least one criterion change.');

        $criterionModel = $this->suitability->updateCriterion($request->user(), $criterion, $data);

        return response()->json([
            'data' => (new ContentSuitabilityCriterionResource($criterionModel))->resolve(),
        ]);
    }

    public function showAssessment(ShowSuitabilityAssessmentRequest $request, int $submission): JsonResponse
    {
        $result = $this->suitability->getAssessment($submission);

        return response()->json([
            'data' => [
                'criteria' => ContentSuitabilityCriterionResource::collection($result['criteria'])->resolve(),
                'criteria_hash' => $result['criteria_hash'],
                'assessment' => $result['assessment'],
            ],
        ]);
    }

    public function saveAssessment(SaveSuitabilityAssessmentRequest $request, int $submission): JsonResponse
    {
        $assessment = $this->suitability->saveAssessment($request->user(), $submission, $request->validated());

        return response()->json(['data' => $assessment]);
    }
}
