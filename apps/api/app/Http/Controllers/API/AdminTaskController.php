<?php

namespace App\Http\Controllers\API;

use App\Contracts\Services\AdminTaskServiceInterface;
use App\Http\Controllers\Controller;
use App\Http\Requests\API\Tasks\BulkUpdateTasksRequest;
use App\Http\Requests\API\Tasks\CommentTaskRequest;
use App\Http\Requests\API\Tasks\ListTaskAssigneesRequest;
use App\Http\Requests\API\Tasks\ListTasksRequest;
use App\Http\Requests\API\Tasks\SetRecurringTaskActiveRequest;
use App\Http\Requests\API\Tasks\StoreRecurringTaskRequest;
use App\Http\Requests\API\Tasks\StoreTaskRequest;
use App\Http\Requests\API\Tasks\UpdateTaskRequest;
use App\Http\Requests\API\Tasks\ViewAdminTaskRequest;
use App\Http\Resources\API\Tasks\AdminTaskResource;
use App\Support\Rbac\AdminAuditLogger;
use Illuminate\Http\JsonResponse;

final class AdminTaskController extends Controller
{
    public function __construct(
        private readonly AdminTaskServiceInterface $tasks,
    ) {}

    public function index(ListTasksRequest $request): JsonResponse
    {
        return response()->json($this->tasks->index($request->user(), $request->validated()));
    }

    public function assignees(ListTaskAssigneesRequest $request): JsonResponse
    {
        $filters = $request->validated();

        return response()->json(['data' => $this->tasks->assignees($request->user(), $filters['search'] ?? null)]);
    }

    public function departments(ViewAdminTaskRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->tasks->departments($request->user())]);
    }

    public function recurringIndex(ViewAdminTaskRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->tasks->recurringIndex($request->user())]);
    }

    public function storeRecurring(StoreRecurringTaskRequest $request, AdminAuditLogger $audit): JsonResponse
    {
        return (new AdminTaskResource(
            $this->tasks->createRecurring($request->user(), $request->validated(), $audit)
        ))->response()->setStatusCode(201);
    }

    public function setRecurringActive(SetRecurringTaskActiveRequest $request, string $schedule, AdminAuditLogger $audit): AdminTaskResource
    {
        $data = $request->validated();

        return new AdminTaskResource(
            $this->tasks->setRecurringActive($request->user(), $schedule, (bool) $data['is_active'], $audit)
        );
    }

    public function show(ViewAdminTaskRequest $request, string $task): AdminTaskResource
    {
        return new AdminTaskResource($this->tasks->show($request->user(), $task));
    }

    public function store(StoreTaskRequest $request, AdminAuditLogger $audit): JsonResponse
    {
        return (new AdminTaskResource(
            $this->tasks->create($request->user(), $request->validated(), $audit)
        ))->response()->setStatusCode(201);
    }

    public function update(UpdateTaskRequest $request, string $task, AdminAuditLogger $audit): AdminTaskResource
    {
        return new AdminTaskResource(
            $this->tasks->update($request->user(), $task, $request->validated(), $audit)
        );
    }

    public function bulkUpdate(BulkUpdateTasksRequest $request, AdminAuditLogger $audit): AdminTaskResource
    {
        $data = $request->validated();
        abort_if(array_key_exists('status', $data) === array_key_exists('assigned_to', $data), 422, 'Choose exactly one bulk action.');

        return new AdminTaskResource(
            $this->tasks->bulkUpdate($request->user(), $data, $audit)
        );
    }

    public function comment(CommentTaskRequest $request, string $task, AdminAuditLogger $audit): JsonResponse
    {
        $data = $request->validated();

        return (new AdminTaskResource(
            $this->tasks->comment($request->user(), $task, $data['body'], $audit)
        ))->response()->setStatusCode(201);
    }
}
