<?php

namespace App\Http\Controllers\API;

use App\Contracts\Services\AdminAutomationServiceInterface;
use App\Http\Controllers\Controller;
use App\Http\Requests\API\Automation\ListAutomationExecutionsRequest;
use App\Http\Requests\API\Automation\ListAutomationRulesRequest;
use App\Http\Requests\API\Automation\RetryAutomationExecutionRequest;
use App\Http\Requests\API\Automation\SetAutomationRuleStatusRequest;
use App\Http\Requests\API\Automation\StoreAutomationRuleRequest;
use App\Http\Resources\API\Automation\AdminAutomationResource;
use App\Support\Rbac\AdminAuditLogger;
use Illuminate\Http\JsonResponse;

final class AdminAutomationController extends Controller
{
    public function __construct(
        private readonly AdminAutomationServiceInterface $automation,
    ) {}

    public function index(ListAutomationRulesRequest $request): JsonResponse
    {
        return response()->json($this->automation->index($request->validated()));
    }

    public function executions(ListAutomationExecutionsRequest $request): JsonResponse
    {
        return response()->json($this->automation->executions($request->validated()));
    }

    public function retryExecution(RetryAutomationExecutionRequest $request, string $execution): JsonResponse
    {
        $data = $request->validated();

        return (new AdminAutomationResource(
            $this->automation->retryExecution($request->user(), $execution, $data['reason'])
        ))->response()->setStatusCode(202);
    }

    public function versions(string $rule): JsonResponse
    {
        return response()->json(['data' => $this->automation->versions($rule)]);
    }

    public function store(StoreAutomationRuleRequest $request, AdminAuditLogger $audit): JsonResponse
    {
        return (new AdminAutomationResource(
            $this->automation->create($request->user(), $request->validated(), $audit)
        ))->response()->setStatusCode(201);
    }

    public function setStatus(SetAutomationRuleStatusRequest $request, string $rule, AdminAuditLogger $audit): AdminAutomationResource
    {
        $data = $request->validated();

        return new AdminAutomationResource(
            $this->automation->setStatus($request->user(), $rule, $data['status'], $data['reason'], $audit)
        );
    }
}
