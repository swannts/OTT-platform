<?php

namespace App\Http\Controllers\API;

use App\Contracts\Services\AdminFinanceAccountingServiceInterface;
use App\Http\Controllers\Controller;
use App\Http\Requests\API\Finance\ApproveFinanceAccountingRequest;
use App\Http\Requests\API\Finance\ImportSettlementBatchRequest;
use App\Http\Requests\API\Finance\MarkExpensePaidRequest;
use App\Http\Requests\API\Finance\PostGlJournalRequest;
use App\Http\Requests\API\Finance\ReviewAccountingAdjustmentRequest;
use App\Http\Requests\API\Finance\ReviewAccountingDocumentRequest;
use App\Http\Requests\API\Finance\SaveAccountingPolicyRequest;
use App\Http\Requests\API\Finance\SaveTaxRuleRequest;
use App\Http\Requests\API\Finance\SettleAccountingDocumentRequest;
use App\Http\Requests\API\Finance\StoreAccountingAdjustmentRequest;
use App\Http\Requests\API\Finance\StoreAccountingDocumentRequest;
use App\Http\Requests\API\Finance\TransitionFinancePeriodRequest;
use App\Http\Requests\API\Finance\ViewFinanceAccountingRequest;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class AdminFinanceAccountingController extends Controller
{
    public function __construct(
        private readonly AdminFinanceAccountingServiceInterface $accounting,
    ) {}

    public function overview(ViewFinanceAccountingRequest $request): JsonResponse
    {
        return response()->json([
            'data' => $this->accounting->overview($request->string('period')->toString() ?: null),
        ]);
    }

    public function transitionPeriod(TransitionFinancePeriodRequest $request): JsonResponse
    {
        return response()->json([
            'data' => $this->accounting->transitionPeriod($request->user(), $request->validated()),
        ]);
    }

    public function taxRules(ViewFinanceAccountingRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->accounting->taxRules()]);
    }

    public function saveTaxRule(SaveTaxRuleRequest $request): JsonResponse
    {
        return response()->json([
            'data' => $this->accounting->saveTaxRule($request->user(), $request->validated()),
        ]);
    }

    public function settlements(ViewFinanceAccountingRequest $request): JsonResponse
    {
        $perPage = min(max($request->integer('per_page', 20), 1), 100);

        return response()->json($this->accounting->settlements($perPage));
    }

    public function importSettlement(ImportSettlementBatchRequest $request): JsonResponse
    {
        return response()->json([
            'data' => $this->accounting->importSettlement($request->user(), $request->validated()),
        ], 201);
    }

    public function postSettlement(ApproveFinanceAccountingRequest $request, string $batch): JsonResponse
    {
        return response()->json([
            'data' => $this->accounting->postSettlement($request->user(), $batch),
        ]);
    }

    public function glEntries(ViewFinanceAccountingRequest $request): JsonResponse
    {
        return response()->json($this->accounting->glEntries(
            $request->filled('period') ? $request->string('period')->toString() : null,
            $request->filled('account_code') ? $request->string('account_code')->toString() : null
        ));
    }

    public function postGlJournal(PostGlJournalRequest $request): JsonResponse
    {
        $this->accounting->postGlJournal($request->user(), $request->validated());

        return response()->json(['message' => 'Journal entry posted.'], 201);
    }

    public function documents(ViewFinanceAccountingRequest $request): JsonResponse
    {
        return response()->json($this->accounting->documents(
            $request->filled('doc_type') ? $request->string('doc_type')->toString() : null,
            $request->filled('status') ? $request->string('status')->toString() : null
        ));
    }

    public function storeDocument(StoreAccountingDocumentRequest $request): JsonResponse
    {
        return response()->json([
            'data' => $this->accounting->storeDocument($request->user(), $request->validated()),
        ], 201);
    }

    public function reviewDocument(ReviewAccountingDocumentRequest $request, string $doc): JsonResponse
    {
        return response()->json([
            'data' => $this->accounting->reviewDocument($request->user(), $doc, $request->validated()),
        ]);
    }

    public function settleDocument(SettleAccountingDocumentRequest $request, string $doc): JsonResponse
    {
        $data = $request->validated();

        return response()->json([
            'data' => $this->accounting->settleDocument($request->user(), $doc, (int) $data['amount_minor']),
        ]);
    }

    public function markExpensePaid(MarkExpensePaidRequest $request, string $claim): JsonResponse
    {
        $data = $request->validated();

        return response()->json([
            'data' => $this->accounting->markExpensePaid($request->user(), $claim, $data['payment_reference']),
        ]);
    }

    public function adjustments(ViewFinanceAccountingRequest $request): JsonResponse
    {
        return response()->json($this->accounting->listAdjustments(
            $request->filled('status') ? $request->string('status')->toString() : null
        ));
    }

    public function storeAdjustment(StoreAccountingAdjustmentRequest $request): JsonResponse
    {
        return response()->json([
            'data' => $this->accounting->storeAdjustment($request->user(), $request->validated()),
        ], 201);
    }

    public function reviewAdjustment(ReviewAccountingAdjustmentRequest $request, string $adjustment): JsonResponse
    {
        return response()->json([
            'data' => $this->accounting->reviewAdjustment($request->user(), $adjustment, $request->validated()),
        ]);
    }

    public function policies(ViewFinanceAccountingRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->accounting->policies()]);
    }

    public function savePolicy(SaveAccountingPolicyRequest $request): JsonResponse
    {
        return response()->json([
            'data' => $this->accounting->savePolicy($request->user(), $request->validated()),
        ]);
    }

    public function reconciliationReport(ViewFinanceAccountingRequest $request): JsonResponse
    {
        return response()->json([
            'data' => $this->accounting->reconciliationReport($request->filled('period') ? $request->string('period')->toString() : null),
        ]);
    }

    public function exportGl(ViewFinanceAccountingRequest $request): StreamedResponse
    {
        return $this->accounting->exportGlCsv(
            $request->filled('period') ? $request->string('period')->toString() : null,
            $request->filled('account_code') ? $request->string('account_code')->toString() : null
        );
    }
}
