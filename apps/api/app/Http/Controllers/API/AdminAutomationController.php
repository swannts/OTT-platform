<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Services\Admin\AdminAutomationService;
use App\Support\Rbac\AdminAuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class AdminAutomationController extends Controller
{
    public function index(Request $request, AdminAutomationService $automation): JsonResponse
    {
        $filters = $request->validate([
            'search' => ['sometimes', 'string', 'max:120'],
            'status' => ['sometimes', Rule::in(['draft', 'active', 'paused'])],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:50'],
        ]);

        return response()->json($automation->index($filters));
    }

    public function executions(Request $request, AdminAutomationService $automation): JsonResponse
    {
        $filters = $request->validate([
            'status' => ['sometimes', Rule::in(['pending', 'running', 'completed', 'skipped', 'failed'])],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:50'],
        ]);

        return response()->json($automation->executions($filters));
    }

    public function retryExecution(Request $request, string $execution, AdminAutomationService $automation): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:500']]);
        return response()->json(['data' => $automation->retryExecution($request->user(), $execution, $data['reason'])], 202);
    }

    public function versions(string $rule, AdminAutomationService $automation): JsonResponse
    {
        return response()->json(['data' => $automation->versions($rule)]);
    }

    public function store(Request $request, AdminAutomationService $automation, AdminAuditLogger $audit): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'min:3', 'max:120'],
            'trigger_type' => ['sometimes', Rule::in(['support.sla_breached', 'operations.incident_created'])],
            'breach_kind' => ['required', Rule::in(['first_response', 'resolution', 'created'])],
            'action_type' => ['sometimes', Rule::in(['notify_ticket_assignee', 'create_assignee_task', 'notify_incident_assignee', 'create_incident_task'])],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ]);

        return response()->json(['data' => $automation->create($request->user(), $data, $audit)], 201);
    }

    public function setStatus(Request $request, string $rule, AdminAutomationService $automation, AdminAuditLogger $audit): JsonResponse
    {
        $data = $request->validate([
            'status' => ['required', Rule::in(['active', 'paused'])],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ]);

        return response()->json(['data' => $automation->setStatus($request->user(), $rule, $data['status'], $data['reason'], $audit)]);
    }
}
