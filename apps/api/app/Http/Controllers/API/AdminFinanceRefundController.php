<?php

namespace App\Http\Controllers\API;

use App\Contracts\Services\AdminFinanceRefundServiceInterface;
use App\Http\Controllers\Controller;
use App\Http\Requests\API\Finance\ExecuteRefundRequest;
use App\Http\Requests\API\Finance\ListRefundRequestsRequest;
use App\Http\Requests\API\Finance\RefundStatusRequest;
use App\Http\Requests\API\Finance\RequestRefundRequest;
use App\Http\Requests\API\Finance\ReviewRefundRequest;
use App\Models\RefundRequest;
use Illuminate\Http\JsonResponse;

final class AdminFinanceRefundController extends Controller
{
    public function __construct(
        private readonly AdminFinanceRefundServiceInterface $refunds,
    ) {}

    public function refunds(ListRefundRequestsRequest $request): JsonResponse
    {
        $filters = $request->validated();
        $perPage = min(max((int) ($filters['per_page'] ?? 25), 1), 100);

        return response()->json($this->refunds->refunds($filters['status'] ?? null, $perPage));
    }

    public function requestRefund(RequestRefundRequest $request): JsonResponse
    {
        $refund = $this->refunds->requestRefund($request->user(), $request->validated());

        return response()->json([
            'data' => $refund,
            'message' => 'Refund request is awaiting an independent approval.',
        ], 201);
    }

    public function reviewRefund(ReviewRefundRequest $request, RefundRequest $refund): JsonResponse
    {
        return response()->json([
            'data' => $this->refunds->reviewRefund($request->user(), $refund, $request->validated()),
        ]);
    }

    public function executeRefund(ExecuteRefundRequest $request, RefundRequest $refund): JsonResponse
    {
        return $this->refunds->executeRefund($request->user(), $refund, $request->validated());
    }

    public function refundStatus(RefundStatusRequest $request, RefundRequest $refund): JsonResponse
    {
        $result = $this->refunds->refundStatus($request->user(), $refund);

        return response()->json($result['body'], $result['status_code']);
    }
}
