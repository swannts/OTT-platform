<?php

namespace App\Http\Controllers\API;

use App\Contracts\Services\AdminApprovalInboxServiceInterface;
use App\Http\Controllers\Controller;
use App\Http\Requests\API\Approvals\AssignApprovalSubjectRequest;
use App\Http\Requests\API\Approvals\ListApprovalInboxRequest;
use App\Http\Requests\API\Approvals\ListApprovalReviewersRequest;
use App\Http\Requests\API\Approvals\ViewApprovalAssignmentHistoryRequest;
use App\Http\Resources\API\Approvals\AdminApprovalInboxResource;
use App\Support\Rbac\AdminAuditLogger;
use Illuminate\Http\JsonResponse;

final class AdminApprovalInboxController extends Controller
{
    public function __construct(
        private readonly AdminApprovalInboxServiceInterface $inbox,
    ) {}

    public function index(ListApprovalInboxRequest $request): JsonResponse
    {
        $filters = $request->validated();

        return response()->json($this->inbox->pending(
            $request->user(),
            $filters['domain'] ?? null,
            (int) ($filters['page'] ?? 1),
            (int) ($filters['per_page'] ?? 25),
            $filters['assignment'] ?? 'all',
        ));
    }

    public function reviewers(ListApprovalReviewersRequest $request): JsonResponse
    {
        $filters = $request->validated();

        return response()->json([
            'data' => $this->inbox->reviewers($request->user(), $filters['domain'], $filters['search'] ?? null),
        ]);
    }

    public function assign(
        AssignApprovalSubjectRequest $request,
        string $domain,
        string $subject,
        AdminAuditLogger $audit,
    ): AdminApprovalInboxResource {
        $data = $request->validated();

        return new AdminApprovalInboxResource($this->inbox->assign(
            $request->user(),
            $domain,
            $subject,
            $data['assigned_to'] === null ? null : (int) $data['assigned_to'],
            $audit,
        ));
    }

    public function assignmentHistory(ViewApprovalAssignmentHistoryRequest $request, string $domain, string $subject): JsonResponse
    {
        return response()->json(['data' => $this->inbox->assignmentHistory($request->user(), $domain, $subject)]);
    }
}
