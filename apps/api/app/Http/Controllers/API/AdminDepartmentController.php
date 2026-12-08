<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Services\Admin\AdminDepartmentService;
use App\Support\Rbac\AdminAuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class AdminDepartmentController extends Controller
{
    public function index(Request $request, AdminDepartmentService $departments): JsonResponse
    {
        $filters = $request->validate([
            'search' => ['sometimes', 'string', 'min:2', 'max:100'],
            'active' => ['sometimes', 'boolean'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        return response()->json($departments->index($request->user(), $filters));
    }

    public function show(Request $request, string $department, AdminDepartmentService $departments): JsonResponse
    {
        return response()->json(['data' => $departments->show($request->user(), $department)]);
    }

    public function staffOptions(Request $request, AdminDepartmentService $departments): JsonResponse
    {
        $filters = $request->validate(['search' => ['sometimes', 'nullable', 'string', 'max:100']]);
        return response()->json($departments->staffOptions($request->user(), $filters['search'] ?? null));
    }

    public function store(Request $request, AdminDepartmentService $departments, AdminAuditLogger $audit): JsonResponse
    {
        return response()->json(['data' => $departments->create($request->user(), $this->validated($request), $audit)], 201);
    }

    public function update(Request $request, string $department, AdminDepartmentService $departments, AdminAuditLogger $audit): JsonResponse
    {
        return response()->json(['data' => $departments->update($request->user(), $department, $this->validated($request, true), $audit)]);
    }

    private function validated(Request $request, bool $partial = false): array
    {
        $data = $request->validate([
            'name' => [$partial ? 'sometimes' : 'required', 'string', 'min:2', 'max:120'],
            'slug' => ['sometimes', 'nullable', 'string', 'max:140', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/'],
            'description' => ['sometimes', 'nullable', 'string', 'max:4000'],
            'parent_id' => ['sometimes', 'nullable', 'uuid', 'exists:admin_departments,id'],
            'is_active' => ['sometimes', 'boolean'],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
            'staff_ids' => ['sometimes', 'array', 'max:500'],
            'staff_ids.*' => ['integer', 'distinct', 'exists:users,id'],
        ]);

        $data['reason'] = trim($data['reason']);
        abort_if(mb_strlen($data['reason']) < 5, 422, 'Explain the department change in at least five non-space characters.');

        return $data;
    }
}
