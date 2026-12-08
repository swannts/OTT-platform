<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Services\Governance\PrivacyRequestService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class PrivacyRequestController extends Controller
{
    public function index(Request $request, PrivacyRequestService $service): JsonResponse
    {
        return response()->json(['data' => $service->forCustomer($request->user())]);
    }

    public function store(Request $request, PrivacyRequestService $service): JsonResponse
    {
        $data = $request->validate(['request_type' => ['required', 'in:access_export,account_deletion'], 'customer_note' => ['nullable', 'string', 'max:2000']]);
        return response()->json(['data' => $service->create($request->user(), $data['request_type'], $data['customer_note'] ?? null)], 201);
    }

    public function adminIndex(Request $request, PrivacyRequestService $service): JsonResponse
    {
        $data = $request->validate([
            'status' => ['sometimes', 'in:received,in_review,approved,rejected,resolved'],
            'request_type' => ['sometimes', 'in:access_export,account_deletion'],
            'search' => ['sometimes', 'string', 'max:255'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        $page = $service->queue($data);
        return response()->json(['data' => $page->items(), 'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()]]);
    }

    public function show(string $requestId, PrivacyRequestService $service): JsonResponse
    {
        return response()->json(['data' => $service->show($requestId)]);
    }

    public function startReview(Request $request, string $requestId, PrivacyRequestService $service): JsonResponse
    {
        return response()->json(['data' => $service->startReview($request->user(), $requestId, app(\App\Support\Rbac\AdminAuditLogger::class))]);
    }

    public function decide(Request $request, string $requestId, PrivacyRequestService $service): JsonResponse
    {
        $data = $request->validate(['decision' => ['required', 'in:approve,reject'], 'note' => ['required', 'string', 'min:5', 'max:2000']]);
        return response()->json(['data' => $service->decide($request->user(), $requestId, $data['decision'], $data['note'], app(\App\Support\Rbac\AdminAuditLogger::class))]);
    }

    public function resolve(Request $request, string $requestId, PrivacyRequestService $service): JsonResponse
    {
        $data = $request->validate(['summary' => ['required', 'string', 'min:5', 'max:2000'], 'evidence_reference' => ['required', 'string', 'max:255']]);
        return response()->json(['data' => $service->resolve($request->user(), $requestId, $data['summary'], $data['evidence_reference'], app(\App\Support\Rbac\AdminAuditLogger::class))]);
    }
}
