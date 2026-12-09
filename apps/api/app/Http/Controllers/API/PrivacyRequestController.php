<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Http\Requests\API\Privacy\AdminListPrivacyRequestsRequest;
use App\Http\Requests\API\Privacy\DecidePrivacyRequest;
use App\Http\Requests\API\Privacy\PrivacyRequestActionRequest;
use App\Http\Requests\API\Privacy\ResolvePrivacyRequest;
use App\Http\Requests\API\Privacy\StorePrivacyRequest;
use App\Services\Governance\PrivacyRequestService;
use App\Support\Rbac\AdminAuditLogger;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class PrivacyRequestController extends Controller
{
    public function __construct(
        private readonly PrivacyRequestService $service,
        private readonly AdminAuditLogger $audit,
    ) {
    }

    public function index(PrivacyRequestActionRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->service->forCustomer($request->user())]);
    }

    public function store(StorePrivacyRequest $request): JsonResponse
    {
        $data = $request->validated();

        return response()->json([
            'data' => $this->service->create($request->user(), $data['request_type'], $data['customer_note'] ?? null),
        ], 201);
    }

    public function adminIndex(AdminListPrivacyRequestsRequest $request): JsonResponse
    {
        $page = $this->service->queue($request->validated());

        return response()->json([
            'data' => $page->items(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
        ]);
    }

    public function show(string $requestId): JsonResponse
    {
        return response()->json(['data' => $this->service->show($requestId)]);
    }

    public function startReview(PrivacyRequestActionRequest $request, string $requestId): JsonResponse
    {
        return response()->json(['data' => $this->service->startReview($request->user(), $requestId, $this->audit)]);
    }

    public function decide(DecidePrivacyRequest $request, string $requestId): JsonResponse
    {
        $data = $request->validated();

        return response()->json([
            'data' => $this->service->decide($request->user(), $requestId, $data['decision'], $data['note'], $this->audit),
        ]);
    }

    public function resolve(ResolvePrivacyRequest $request, string $requestId): JsonResponse
    {
        $data = $request->validated();

        return response()->json([
            'data' => $this->service->resolve($request->user(), $requestId, $data['summary'], $data['evidence_reference'], $this->audit),
        ]);
    }

    public function retryExecution(PrivacyRequestActionRequest $request, string $requestId): JsonResponse
    {
        return response()->json([
            'data' => $this->service->retryExecution($request->user(), $requestId, $this->audit),
        ]);
    }

    public function adminExport(PrivacyRequestActionRequest $request, string $requestId): StreamedResponse
    {
        return $this->service->downloadExport($request->user(), $requestId, false);
    }

    public function customerExport(PrivacyRequestActionRequest $request, string $requestId): StreamedResponse
    {
        return $this->service->downloadExport($request->user(), $requestId, true);
    }
}
