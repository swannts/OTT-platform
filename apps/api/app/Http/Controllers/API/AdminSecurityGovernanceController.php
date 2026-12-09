<?php

namespace App\Http\Controllers\API;

use App\Contracts\Services\AdminSecurityGovernanceServiceInterface;
use App\Http\Controllers\Controller;
use App\Http\Requests\API\SecurityGovernance\AddSecurityCaseNoteRequest;
use App\Http\Requests\API\SecurityGovernance\ApproveAccessReviewWaiverRequest;
use App\Http\Requests\API\SecurityGovernance\ApproveSecurityGovernanceRequest;
use App\Http\Requests\API\SecurityGovernance\ConfirmMfaRequest;
use App\Http\Requests\API\SecurityGovernance\CreateAccessReviewCampaignRequest;
use App\Http\Requests\API\SecurityGovernance\EnrollMfaRequest;
use App\Http\Requests\API\SecurityGovernance\ListAccessReviewSubjectsRequest;
use App\Http\Requests\API\SecurityGovernance\ListSecurityCasesRequest;
use App\Http\Requests\API\SecurityGovernance\ManageSecurityGovernanceRequest;
use App\Http\Requests\API\SecurityGovernance\ReassignAccessReviewItemRequest;
use App\Http\Requests\API\SecurityGovernance\RecordAccessReviewRequest;
use App\Http\Requests\API\SecurityGovernance\RequestTemporaryPermissionRequest;
use App\Http\Requests\API\SecurityGovernance\ResetStaffMfaRequest;
use App\Http\Requests\API\SecurityGovernance\ResolveSecurityCaseRequest;
use App\Http\Requests\API\SecurityGovernance\StoreDelegationRequest;
use App\Http\Requests\API\SecurityGovernance\StoreSecurityCaseRequest;
use App\Http\Requests\API\SecurityGovernance\UpdateMfaPolicyRequest;
use App\Http\Requests\API\SecurityGovernance\VerifyAccessReviewRemediationRequest;
use App\Http\Requests\API\SecurityGovernance\VerifyMfaSessionRequest;
use App\Http\Requests\API\SecurityGovernance\ViewAccessReviewGovernanceRequest;
use App\Http\Requests\API\SecurityGovernance\ViewSecurityGovernanceRequest;
use App\Http\Requests\API\SecurityGovernance\WaiveAccessReviewItemRequest;
use Illuminate\Http\JsonResponse;

class AdminSecurityGovernanceController extends Controller
{
    public function __construct(
        private readonly AdminSecurityGovernanceServiceInterface $service,
    ) {
    }

    public function overview(ViewSecurityGovernanceRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->service->overview()]);
    }

    public function updateMfaPolicy(UpdateMfaPolicyRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->service->updateMfaPolicy($request->user(), (bool) $request->validated('mfa_enforced'))]);
    }

    public function revokeStaffSession(ManageSecurityGovernanceRequest $request, int $tokenId): JsonResponse
    {
        $this->service->revokeStaffSession($request->user(), $tokenId);

        return response()->json(['message' => 'Privileged session revoked.']);
    }

    public function enrollMfa(EnrollMfaRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->service->enrollMfa($request, $request->user(), $request->validated('current_code'))]);
    }

    public function confirmMfa(ConfirmMfaRequest $request): JsonResponse
    {
        $this->service->confirmMfa($request, $request->user(), (string) $request->validated('code'));

        return response()->json(['message' => 'Staff MFA enrolled and session verified.']);
    }

    public function verifyMfaSession(VerifyMfaSessionRequest $request): JsonResponse
    {
        $method = $this->service->verifyMfaSession($request, $request->user(), (string) $request->validated('code'));

        return response()->json(['message' => 'Staff MFA session verified.', 'method' => $method]);
    }

    public function resetStaffMfa(ResetStaffMfaRequest $request, int $staffId): JsonResponse
    {
        $this->service->resetStaffMfa($request->user(), $staffId, (string) $request->validated('reason'));

        return response()->json(['message' => 'Staff MFA enrollment and active MFA sessions reset.']);
    }

    public function revokeTemporaryPermission(ApproveSecurityGovernanceRequest $request, string $grant): JsonResponse
    {
        $this->service->revokeTemporaryPermission($request->user(), $grant);

        return response()->json(['message' => 'Temporary permission revoked.']);
    }

    public function revokeDelegation(ManageSecurityGovernanceRequest $request, string $delegation): JsonResponse
    {
        $this->service->revokeDelegation($request->user(), $delegation);

        return response()->json(['message' => 'Approval delegation revoked.']);
    }

    public function requestTemporaryPermission(RequestTemporaryPermissionRequest $request): JsonResponse
    {
        return response()->json([
            'data' => $this->service->requestTemporaryPermission($request->user(), $request->validated()),
        ], 201);
    }

    public function approveTemporaryPermission(ApproveSecurityGovernanceRequest $request, string $grant): JsonResponse
    {
        return response()->json([
            'data' => $this->service->approveTemporaryPermission($request->user(), $grant),
        ]);
    }

    public function storeDelegation(StoreDelegationRequest $request): JsonResponse
    {
        return response()->json([
            'data' => $this->service->storeDelegation($request->user(), $request->validated()),
        ], 201);
    }

    public function recordAccessReview(RecordAccessReviewRequest $request): JsonResponse
    {
        return response()->json([
            'data' => $this->service->recordAccessReview($request->user(), $request->validated()),
        ], 201);
    }

    public function verifyAccessReviewRemediation(VerifyAccessReviewRemediationRequest $request, string $review): JsonResponse
    {
        return response()->json([
            'data' => $this->service->verifyAccessReviewRemediation($request->user(), $review, (string) $request->validated('notes')),
        ]);
    }

    public function accessReviewCampaigns(ViewAccessReviewGovernanceRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->service->accessReviewCampaigns()]);
    }

    public function assignedAccessReviewItems(ApproveSecurityGovernanceRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->service->assignedAccessReviewItems($request->user())]);
    }

    public function createAccessReviewCampaign(CreateAccessReviewCampaignRequest $request): JsonResponse
    {
        return response()->json([
            'data' => $this->service->createAccessReviewCampaign($request->user(), $request->validated()),
        ], 201);
    }

    public function accessReviewCampaignItems(ManageSecurityGovernanceRequest $request, string $campaignId): JsonResponse
    {
        return response()->json($this->service->accessReviewCampaignItems($campaignId));
    }

    public function reassignAccessReviewCampaignItem(ReassignAccessReviewItemRequest $request, string $campaignId, string $itemId): JsonResponse
    {
        $data = $request->validated();
        $this->service->reassignAccessReviewCampaignItem($request->user(), $campaignId, $itemId, (int) $data['reviewer_staff_id'], $data['reason']);

        return response()->json(['message' => 'Campaign assignment reassigned.']);
    }

    public function waiveAccessReviewCampaignItem(WaiveAccessReviewItemRequest $request, string $campaignId, string $itemId): JsonResponse
    {
        $this->service->waiveAccessReviewCampaignItem($request->user(), $campaignId, $itemId, (string) $request->validated('reason'));

        return response()->json(['message' => 'Campaign waiver requested and awaiting independent approval.']);
    }

    public function approveAccessReviewCampaignItemWaiver(ApproveAccessReviewWaiverRequest $request, string $campaignId, string $itemId): JsonResponse
    {
        $data = $request->validated();
        $this->service->approveAccessReviewCampaignItemWaiver(
            $request->user(),
            $campaignId,
            $itemId,
            (string) $data['decision'],
            $data['reason'] ?? null
        );

        return response()->json([
            'message' => $data['decision'] === 'approve'
                ? 'Campaign waiver approved.'
                : 'Campaign waiver rejected and returned to pending review.',
        ]);
    }

    public function accessReviewSubjects(ListAccessReviewSubjectsRequest $request): JsonResponse
    {
        return response()->json($this->service->accessReviewSubjects($request->user(), $request->validated()));
    }

    public function storeSecurityCase(StoreSecurityCaseRequest $request): JsonResponse
    {
        return response()->json([
            'data' => $this->service->storeSecurityCase($request->user(), $request->validated()),
        ], 201);
    }

    public function securityCaseEvents(ViewSecurityGovernanceRequest $request, string $caseId): JsonResponse
    {
        return response()->json(['data' => $this->service->securityCaseEvents($caseId)]);
    }

    public function securityCases(ListSecurityCasesRequest $request): JsonResponse
    {
        return response()->json($this->service->securityCases($request->validated()));
    }

    public function addSecurityCaseNote(AddSecurityCaseNoteRequest $request, string $caseId): JsonResponse
    {
        return response()->json([
            'data' => $this->service->addSecurityCaseNote($request->user(), $caseId, (string) $request->validated('note')),
        ], 201);
    }

    public function resolveSecurityCase(ResolveSecurityCaseRequest $request, string $caseId): JsonResponse
    {
        return response()->json([
            'data' => $this->service->resolveSecurityCase($request->user(), $caseId, $request->validated()),
        ]);
    }
}
