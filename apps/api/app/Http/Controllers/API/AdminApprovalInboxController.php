<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Services\Admin\AdminApprovalInboxService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class AdminApprovalInboxController extends Controller
{
    public function index(Request $request, AdminApprovalInboxService $inbox): JsonResponse
    {
        $filters = $request->validate([
            'domain' => ['sometimes', 'string', 'in:content,acquisition,media,media_quality,campaigns,refunds,expenses,budgets,partners,pages,faqs,blogs,advertising,privacy,subscription_adjustments'],
            'page' => ['sometimes', 'integer', 'min:1', 'max:20'],
            'per_page' => ['sometimes', 'integer', 'min:10', 'max:50'],
            'assignment' => ['sometimes', 'in:all,mine,unassigned'],
        ]);

        $result = $inbox->pending(
            $request->user(),
            $filters['domain'] ?? null,
            (int) ($filters['page'] ?? 1),
            (int) ($filters['per_page'] ?? 25),
            $filters['assignment'] ?? 'all',
        );

        return response()->json($result);
    }

    public function reviewers(Request $request, AdminApprovalInboxService $inbox): JsonResponse
    {
        $filters = $request->validate([
            'domain' => ['required', 'string', 'in:content,acquisition,media,media_quality,campaigns,refunds,expenses,budgets,partners,pages,faqs,blogs,advertising,privacy,subscription_adjustments'],
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
        ]);
        return response()->json(['data' => $inbox->reviewers($request->user(), $filters['domain'], $filters['search'] ?? null)]);
    }

    public function assign(Request $request, string $domain, string $subject, AdminApprovalInboxService $inbox, \App\Support\Rbac\AdminAuditLogger $audit): JsonResponse
    {
        $data = $request->validate(['assigned_to' => ['present', 'nullable', 'integer', 'exists:users,id']]);
        return response()->json(['data' => $inbox->assign($request->user(), $domain, $subject, $data['assigned_to'] === null ? null : (int) $data['assigned_to'], $audit)]);
    }

    public function assignmentHistory(Request $request, string $domain, string $subject, AdminApprovalInboxService $inbox): JsonResponse
    {
        return response()->json(['data' => $inbox->assignmentHistory($request->user(), $domain, $subject)]);
    }
}
