<?php

namespace App\Http\Controllers\API;

use App\Contracts\Services\AdminFinanceExpenseServiceInterface;
use App\Http\Controllers\Controller;
use App\Http\Requests\API\Finance\FinanceExpenseSummaryRequest;
use App\Http\Requests\API\Finance\ListFinanceExpensesRequest;
use App\Http\Requests\API\Finance\ReviewFinanceExpenseRequest;
use App\Http\Requests\API\Finance\StoreFinanceExpenseRequest;
use App\Http\Resources\API\Finance\FinanceExpenseClaimResource;
use Illuminate\Http\JsonResponse;

final class AdminFinanceExpenseController extends Controller
{
    public function __construct(
        private readonly AdminFinanceExpenseServiceInterface $expenses,
    ) {}

    public function summary(FinanceExpenseSummaryRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->expenses->summary()]);
    }

    public function index(ListFinanceExpensesRequest $request): JsonResponse
    {
        return response()->json($this->expenses->listClaims($request->validated()));
    }

    public function store(StoreFinanceExpenseRequest $request): JsonResponse
    {
        $result = $this->expenses->createClaim($request->user(), $request->validated());

        return response()->json([
            'data' => (new FinanceExpenseClaimResource($result['claim']))->resolve($request),
            'idempotent_replay' => $result['idempotent_replay'],
        ], $result['status_code']);
    }

    public function review(ReviewFinanceExpenseRequest $request, string $claim): JsonResponse
    {
        $reviewed = $this->expenses->reviewClaim($request->user(), $claim, $request->validated());

        return response()->json([
            'data' => (new FinanceExpenseClaimResource($reviewed))->resolve($request),
        ]);
    }
}
