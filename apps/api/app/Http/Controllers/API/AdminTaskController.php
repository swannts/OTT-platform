<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Services\Admin\AdminTaskService;
use App\Support\Rbac\AdminAuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class AdminTaskController extends Controller
{
    public function index(Request $request, AdminTaskService $tasks): JsonResponse
    {
        $filters = $request->validate([
            'scope' => ['sometimes', 'in:assigned,created,department,all'],
            'status' => ['sometimes', 'in:open,in_progress,completed,cancelled'],
            'priority' => ['sometimes', 'in:low,medium,normal,high,urgent'],
            'deadline' => ['sometimes', 'in:overdue,upcoming'],
            'search' => ['sometimes', 'nullable', 'string', 'min:2', 'max:100'],
            'page' => ['sometimes', 'integer', 'min:1', 'max:10000'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        return response()->json($tasks->index($request->user(), $filters));
    }

    public function assignees(Request $request, AdminTaskService $tasks): JsonResponse
    {
        $filters = $request->validate(['search' => ['sometimes', 'nullable', 'string', 'max:100']]);
        return response()->json(['data' => $tasks->assignees($request->user(), $filters['search'] ?? null)]);
    }

    public function departments(Request $request, AdminTaskService $tasks): JsonResponse
    {
        return response()->json(['data' => $tasks->departments($request->user())]);
    }

    public function recurringIndex(Request $request, AdminTaskService $tasks): JsonResponse
    {
        return response()->json(['data' => $tasks->recurringIndex($request->user())]);
    }

    public function storeRecurring(Request $request, AdminTaskService $tasks, AdminAuditLogger $audit): JsonResponse
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'min:3', 'max:191'],
            'cadence' => ['required', 'in:daily,weekly,monthly'],
            'priority' => ['required', 'in:low,medium,normal,high,urgent'],
            'assigned_to' => ['sometimes', 'nullable', 'integer', 'exists:users,id'],
            'next_run_at' => ['required', 'date'],
        ]);

        return response()->json(['data' => $tasks->createRecurring($request->user(), $data, $audit)], 201);
    }

    public function setRecurringActive(Request $request, string $schedule, AdminTaskService $tasks, AdminAuditLogger $audit): JsonResponse
    {
        $data = $request->validate(['is_active' => ['required', 'boolean']]);
        return response()->json(['data' => $tasks->setRecurringActive($request->user(), $schedule, (bool) $data['is_active'], $audit)]);
    }

    public function show(Request $request, string $task, AdminTaskService $tasks): JsonResponse
    {
        return response()->json(['data' => $tasks->show($request->user(), $task)]);
    }

    public function store(Request $request, AdminTaskService $tasks, AdminAuditLogger $audit): JsonResponse
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:160'],
            'description' => ['sometimes', 'nullable', 'string', 'max:10000'],
            'priority' => ['sometimes', 'in:low,medium,normal,high,urgent'],
            'due_at' => ['sometimes', 'nullable', 'date'],
            'reminder_at' => ['sometimes', 'nullable', 'date'],
            'assigned_to' => ['sometimes', 'nullable', 'integer', 'exists:users,id'],
            'department_id' => ['sometimes', 'nullable', 'uuid', 'exists:admin_departments,id'],
        ]);

        return response()->json(['data' => $tasks->create($request->user(), $data, $audit)], 201);
    }

    public function update(Request $request, string $task, AdminTaskService $tasks, AdminAuditLogger $audit): JsonResponse
    {
        $data = $request->validate([
            'title' => ['sometimes', 'required', 'string', 'max:160'],
            'description' => ['sometimes', 'nullable', 'string', 'max:10000'],
            'priority' => ['sometimes', 'in:low,medium,normal,high,urgent'],
            'due_at' => ['sometimes', 'nullable', 'date'],
            'reminder_at' => ['sometimes', 'nullable', 'date'],
            'assigned_to' => ['sometimes', 'nullable', 'integer', 'exists:users,id'],
            'department_id' => ['sometimes', 'nullable', 'uuid', 'exists:admin_departments,id'],
            'status' => ['sometimes', 'in:open,in_progress,completed,cancelled'],
        ]);

        return response()->json(['data' => $tasks->update($request->user(), $task, $data, $audit)]);
    }

    public function bulkUpdate(Request $request, AdminTaskService $tasks, AdminAuditLogger $audit): JsonResponse
    {
        $data = $request->validate([
            'task_ids' => ['required', 'array', 'min:1', 'max:50'],
            'task_ids.*' => ['required', 'uuid', 'distinct'],
            'status' => ['sometimes', 'in:open,in_progress,completed,cancelled'],
            'assigned_to' => ['sometimes', 'nullable', 'integer', 'exists:users,id'],
        ]);
        abort_if(array_key_exists('status', $data) === array_key_exists('assigned_to', $data), 422, 'Choose exactly one bulk action.');

        return response()->json(['data' => $tasks->bulkUpdate($request->user(), $data, $audit)]);
    }

    public function comment(Request $request, string $task, AdminTaskService $tasks, AdminAuditLogger $audit): JsonResponse
    {
        $data = $request->validate(['body' => ['required', 'string', 'min:1', 'max:4000']]);
        return response()->json(['data' => $tasks->comment($request->user(), $task, $data['body'], $audit)], 201);
    }
}
