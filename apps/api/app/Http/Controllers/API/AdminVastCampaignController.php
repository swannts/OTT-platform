<?php

namespace App\Http\Controllers\API;

use App\Contracts\Services\AdminVastCampaignServiceInterface;
use App\Http\Controllers\Controller;
use App\Http\Requests\API\Advertising\ApproveVastRevisionRequest;
use App\Http\Requests\API\Advertising\CreateVastRevisionRequest;
use App\Http\Requests\API\Advertising\ListVastCampaignsRequest;
use App\Http\Requests\API\Advertising\ListVastRevisionsRequest;
use App\Http\Requests\API\Advertising\ListVastTargetsRequest;
use App\Http\Requests\API\Advertising\PauseVastCampaignRequest;
use App\Http\Requests\API\Advertising\RejectVastRevisionRequest;
use App\Http\Requests\API\Advertising\SubmitVastRevisionRequest;
use App\Http\Requests\API\Advertising\UpdateVastRevisionRequest;
use Illuminate\Http\JsonResponse;

final class AdminVastCampaignController extends Controller
{
    public function __construct(
        private readonly AdminVastCampaignServiceInterface $vast,
    ) {}

    public function campaigns(ListVastCampaignsRequest $request): JsonResponse
    {
        return response()->json($this->vast->campaigns($request->validated()));
    }

    public function revisions(ListVastRevisionsRequest $request): JsonResponse
    {
        return response()->json($this->vast->revisions($request->validated()));
    }

    public function targets(ListVastTargetsRequest $request): JsonResponse
    {
        return response()->json($this->vast->targets($request->validated()));
    }

    public function createRevision(CreateVastRevisionRequest $request): JsonResponse
    {
        return response()->json([
            'data' => $this->vast->createRevision($request->user(), $request->validated()),
        ], 201);
    }

    public function updateRevision(UpdateVastRevisionRequest $request, string $revision): JsonResponse
    {
        return response()->json([
            'data' => $this->vast->updateRevision($request->user(), $revision, $request->validated()),
        ]);
    }

    public function submit(SubmitVastRevisionRequest $request, string $revision): JsonResponse
    {
        return response()->json([
            'data' => $this->vast->submit($request->user(), $revision),
        ]);
    }

    public function approve(ApproveVastRevisionRequest $request, string $revision): JsonResponse
    {
        $data = $request->validated();

        return response()->json([
            'data' => $this->vast->approve($request->user(), $revision, $data['review_note'] ?? null),
        ]);
    }

    public function reject(RejectVastRevisionRequest $request, string $revision): JsonResponse
    {
        $data = $request->validated();

        return response()->json([
            'data' => $this->vast->reject($request->user(), $revision, $data['review_note']),
        ]);
    }

    public function pause(PauseVastCampaignRequest $request, string $campaign): JsonResponse
    {
        $data = $request->validated();

        return response()->json([
            'data' => $this->vast->pause($request->user(), $campaign, $data['reason']),
        ]);
    }
}
