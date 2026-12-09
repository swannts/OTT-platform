<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Http\Requests\API\Departments\DepartmentStaffOptionsRequest;
use App\Http\Requests\API\Departments\ListDepartmentsRequest;
use App\Http\Requests\API\Departments\SaveDepartmentRequest;
use App\Http\Requests\API\Departments\ShowDepartmentRequest;
use App\Services\Admin\AdminDepartmentService;
use App\Support\Rbac\AdminAuditLogger;
use Illuminate\Http\JsonResponse;

final class AdminDepartmentController extends Controller
{
    public function __construct(
        private readonly AdminDepartmentService $departments,
        private readonly AdminAuditLogger $audit,
    ) {
    }

    public function index(ListDepartmentsRequest $request): JsonResponse
    {
        return response()->json($this->departments->index($request->user(), $request->validated()));
    }

    public function show(ShowDepartmentRequest $request, string $department): JsonResponse
    {
        return response()->json(['data' => $this->departments->show($request->user(), $department)]);
    }

    public function staffOptions(DepartmentStaffOptionsRequest $request): JsonResponse
    {
        return response()->json($this->departments->staffOptions($request->user(), $request->validated('search')));
    }

    public function store(SaveDepartmentRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->departments->create($request->user(), $request->validatedPayload(), $this->audit)], 201);
    }

    public function update(SaveDepartmentRequest $request, string $department): JsonResponse
    {
        return response()->json(['data' => $this->departments->update($request->user(), $department, $request->validatedPayload(), $this->audit)]);
    }
}
