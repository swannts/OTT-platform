<?php

namespace App\Http\Controllers\API;

use App\Contracts\Services\AdminFinanceServiceInterface;
use App\Http\Controllers\Controller;
use App\Http\Requests\API\Finance\BatchReconcilePaymentsRequest;
use App\Http\Requests\API\Finance\DownloadFinanceInvoiceRequest;
use App\Http\Requests\API\Finance\ExportFinancePaymentsRequest;
use App\Http\Requests\API\Finance\FinanceReportRequest;
use App\Http\Requests\API\Finance\ListFinanceDisputesRequest;
use App\Http\Requests\API\Finance\ListFinancePaymentsRequest;
use App\Http\Requests\API\Finance\ViewFinancePaymentsRequest;
use App\Http\Requests\API\Finance\ViewFinanceReconciliationRequest;
use App\Models\VerifiedPayment;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class AdminFinanceController extends Controller
{
    public function __construct(
        private readonly AdminFinanceServiceInterface $finance,
    ) {}

    public function overview(ViewFinancePaymentsRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->finance->overview()]);
    }

    public function payments(ListFinancePaymentsRequest $request): JsonResponse
    {
        return response()->json($this->finance->payments($request->validated()));
    }

    public function paymentDetail(ViewFinancePaymentsRequest $request, VerifiedPayment $payment): JsonResponse
    {
        return response()->json(['data' => $this->finance->paymentDetail($payment)]);
    }

    public function invoice(DownloadFinanceInvoiceRequest $request, VerifiedPayment $payment): Response
    {
        return $this->finance->invoice($payment);
    }

    public function reconcilePayment(ViewFinanceReconciliationRequest $request, VerifiedPayment $payment): JsonResponse
    {
        $result = $this->finance->reconcilePayment($request->user(), $payment);

        return response()->json(['data' => $result['data']], $result['status_code']);
    }

    public function batchReconcile(BatchReconcilePaymentsRequest $request): JsonResponse
    {
        $data = $request->validated();

        return response()->json([
            'data' => $this->finance->batchReconcile($request->user(), (int) ($data['limit'] ?? 25)),
        ]);
    }

    public function disputes(ListFinanceDisputesRequest $request): JsonResponse
    {
        $data = $request->validated();
        $perPage = min(max((int) ($data['per_page'] ?? 25), 1), 100);

        return response()->json($this->finance->disputes($perPage));
    }

    public function failedProviderEvents(ViewFinancePaymentsRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->finance->failedProviderEvents()]);
    }

    public function reconciliation(ViewFinanceReconciliationRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->finance->reconciliation()]);
    }

    public function reconciliationHistory(ViewFinanceReconciliationRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->finance->reconciliationHistory()]);
    }

    public function report(FinanceReportRequest $request): JsonResponse
    {
        $data = $request->validated();

        return response()->json([
            'data' => $this->finance->report($data['from'] ?? null, $data['to'] ?? null),
        ]);
    }

    public function export(ExportFinancePaymentsRequest $request): StreamedResponse
    {
        return $this->finance->export($request->validated());
    }
}
