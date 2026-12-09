<?php

namespace App\Http\Controllers\API;

use App\Contracts\Services\AdminFinanceBudgetServiceInterface;
use App\Http\Controllers\Controller;
use App\Http\Requests\API\Finance\ListFinanceBudgetsRequest;
use App\Http\Requests\API\Finance\ReviewFinanceBudgetRequest;
use App\Http\Requests\API\Finance\StoreFinanceBudgetRequest;
use App\Http\Resources\API\Finance\FinanceBudgetVersionResource;
use Illuminate\Http\JsonResponse;

final class AdminFinanceBudgetController extends Controller
{
    public function __construct(
        private readonly AdminFinanceBudgetServiceInterface $budgets,
    ) {}

    public function index(ListFinanceBudgetsRequest $request): JsonResponse
    {
        $result = $this->budgets->listBudgets($request->validated());
        $page = $result['page'];
        $claimTotals = $result['claim_totals'];

        return response()->json([
            'data' => collect($page->items())->map(
                fn (object $version): array => (new FinanceBudgetVersionResource($version, $claimTotals))->resolve($request)
            ),
            'current_page' => $page->currentPage(),
            'last_page' => $page->lastPage(),
            'per_page' => $page->perPage(),
            'total' => $page->total(),
            'basis' => 'approved_and_pending_claims_are_claims_not_paid_expenses',
        ]);
    }

    public function store(StoreFinanceBudgetRequest $request): JsonResponse
    {
        $result = $this->budgets->createBudget($request->user(), $request->validated());

        return response()->json([
            'data' => $result['data'],
            'idempotent_replay' => $result['idempotent_replay'],
        ], $result['status_code']);
    }

    public function review(ReviewFinanceBudgetRequest $request, string $versionId): JsonResponse
    {
        return response()->json([
            'data' => $this->budgets->reviewBudget($request->user(), $versionId, $request->validated()),
        ]);
    }
}
