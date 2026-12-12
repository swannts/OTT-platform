<?php

namespace App\Services\Finance;

use App\Contracts\Repositories\FinanceRepositoryInterface;
use App\Contracts\Services\AdminFinanceServiceInterface;
use App\Models\User;
use App\Models\VerifiedPayment;
use App\Support\Rbac\AdminAuditLogger;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class AdminFinanceService implements AdminFinanceServiceInterface
{
    public function __construct(
        private readonly FinanceRepositoryInterface $repository,
        private readonly PaymentReconciliationService $reconciler,
        private readonly AdminAuditLogger $audit,
    ) {}

    public function overview(): array
    {
        return $this->repository->getOverviewMetrics();
    }

    public function payments(array $filters): LengthAwarePaginator
    {
        $page = $this->repository->paginatePayments($filters);
        $page->getCollection()->transform(fn (object $row): array => $this->presentPayment($row));

        return $page;
    }

    public function paymentDetail(VerifiedPayment $payment): array
    {
        $payment->load('user');

        return [
            'payment' => $this->presentVerifiedPayment($payment),
            'refunds' => $this->repository->getPaymentRefunds($payment->id),
            'disputes' => $this->repository->getPaymentDisputes($payment->id),
        ];
    }

    public function invoice(VerifiedPayment $payment): Response
    {
        abort_unless($payment->fulfilled_at && $payment->fulfillment_type, 404);

        if ($payment->fulfillment_type === 'subscription') {
            $data = $this->repository->findSubscriptionInvoiceData((int) $payment->fulfillment_id);

            return Pdf::loadView('frontend::components.partials.invoice', compact('data'))
                ->setOptions(['defaultFont' => 'Noto Sans', 'isHtml5ParserEnabled' => true, 'isRemoteEnabled' => false])
                ->download('invoice-'.$payment->id.'.pdf');
        }

        abort_unless($payment->fulfillment_type === 'pay_per_view', 404);
        $ppv = $this->repository->findPpvReceiptData((int) $payment->fulfillment_id);

        return Pdf::loadView('frontend::components.partials.pay-per-view', compact('ppv'))
            ->setOptions(['defaultFont' => 'Noto Sans', 'isHtml5ParserEnabled' => true, 'isRemoteEnabled' => false])
            ->download('receipt-'.$payment->id.'.pdf');
    }

    public function reconcilePayment(User $actor, VerifiedPayment $payment): array
    {
        abort_unless($payment->fulfilled_at, 422, 'Only fulfilled payments can be reconciled.');

        $outcome = $this->reconciler->reconcile($payment, (int) $actor->id);
        if (in_array($outcome['result'], ['unavailable', 'unknown'], true)) {
            $this->audit->record($actor, 'finance.payment.reconciled', VerifiedPayment::class, $payment->id, null, [
                'run_id' => $outcome['run_id'],
                'result' => $outcome['result'],
                'refunds_match' => $outcome['refunds_match'] ?? null,
                'discrepancy' => $outcome['discrepancy'] ?? null,
            ], $outcome['result']);

            return [
                'status_code' => 202,
                'data' => [
                    'run_id' => $outcome['run_id'],
                    'result' => $outcome['result'],
                    'discrepancy' => $outcome['discrepancy'] ?? null,
                    'unknown_count' => $outcome['result'] === 'unknown' ? 1 : 0,
                    'message' => $outcome['message'] ?? 'Provider reconciliation returned an unknown state.',
                ],
            ];
        }

        $this->audit->record($actor, 'finance.payment.reconciled', VerifiedPayment::class, $payment->id, null, [
            'run_id' => $outcome['run_id'],
            'result' => $outcome['result'],
            'refunds_match' => $outcome['refunds_match'],
            'discrepancy' => $outcome['discrepancy'] ?? null,
        ], $outcome['result'] === 'matched' ? 'success' : 'failure');

        return ['status_code' => 200, 'data' => $outcome];
    }

    public function batchReconcile(User $actor, int $limit): array
    {
        $payments = $this->repository->getBatchReconcileCandidates($limit);
        $runs = [];
        $summary = ['total' => $payments->count(), 'matched' => 0, 'mismatch' => 0, 'unknown' => 0, 'unavailable' => 0];

        foreach ($payments as $payment) {
            $outcome = $this->reconciler->reconcile($payment, (int) $actor->id);
            $runs[] = $outcome;
            $key = $outcome['result'];
            if (isset($summary[$key])) {
                $summary[$key]++;
            }
        }

        $this->audit->record($actor, 'finance.payment.batch_reconciled', VerifiedPayment::class, 0, null, $summary);

        return ['summary' => $summary, 'runs' => $runs];
    }

    public function disputes(int $perPage): LengthAwarePaginator
    {
        return $this->repository->paginateDisputes($perPage);
    }

    public function failedProviderEvents(): EloquentCollection
    {
        return $this->repository->listFailedProviderEvents();
    }

    public function reconciliation(): array
    {
        return $this->repository->getReconciliationSummary();
    }

    public function reconciliationHistory(): Collection
    {
        return $this->repository->listReconciliationHistory();
    }

    public function report(?string $from, ?string $to): array
    {
        return $this->repository->getReportData($from, $to);
    }

    public function export(array $filters): StreamedResponse
    {
        $query = $this->repository->paymentFeedQuery($filters);

        return response()->streamDownload(function () use ($query): void {
            $stream = fopen('php://output', 'w');
            fputcsv($stream, ['source', 'reference', 'gateway', 'user_id', 'customer', 'email', 'purchase_type', 'status', 'amount', 'currency', 'created_at']);
            foreach ($query->orderBy('created_at')->cursor() as $row) {
                $payment = $this->presentPayment($row);
                fputcsv($stream, [
                    $payment['source'], $payment['provider_reference'], $payment['gateway'],
                    $payment['user_id'], $payment['user_name'], $payment['user_email'],
                    $payment['purchase_type'], $payment['status'], $payment['amount'],
                    $payment['currency'], $payment['created_at'],
                ]);
            }
            fclose($stream);
        }, 'finance-payments-'.now('UTC')->format('Ymd-His').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function presentPayment(object $row): array
    {
        $meta = is_array($row->gateway_metadata ?? null) ? $row->gateway_metadata : (json_decode((string) ($row->gateway_metadata ?? ''), true) ?: []);
        $metaStatus = strtolower((string) ($meta['status'] ?? ''));
        $status = in_array($metaStatus, ['risk_held', 'risk_rejected', 'refunded'], true)
            ? $metaStatus
            : strtolower((string) $row->status);

        return [
            'source' => $row->source,
            'source_id' => $row->source_id,
            'verified_payment_id' => $row->verified_payment_id ? (int) $row->verified_payment_id : null,
            'gateway' => $row->gateway,
            'payment_method' => $row->payment_method ?? null,
            'provider_reference' => $row->provider_reference,
            'user_id' => $row->user_id ? (int) $row->user_id : null,
            'user_name' => $row->user_name,
            'user_email' => $row->user_email,
            'purchase_type' => $row->purchase_type,
            'purchase_id' => $row->purchase_id ? (int) $row->purchase_id : null,
            'status' => $status,
            'amount' => $row->amount_minor !== null ? round((int) $row->amount_minor / $this->currencyMultiplier((string) $row->currency), 2) : ($row->amount_major === null ? null : (float) $row->amount_major),
            'currency' => $row->currency ?: 'UNRECORDED',
            'refundable' => $row->verified_payment_id !== null && $row->status === 'paid' && in_array($row->gateway, ['sslcommerz', 'stripe', 'razorpay', 'paystack'], true),
            'risk_refund_action' => $row->verified_payment_id !== null && $row->gateway === 'sslcommerz'
                && $status === 'risk_rejected' && empty($meta['risk_refund_request_id'])
                && in_array(strtoupper((string) ($meta['validated_status'] ?? '')), ['VALID', 'VALIDATED'], true),
            'created_at' => $row->created_at,
            'fulfillment_type' => $row->fulfillment_type,
            'fulfillment_id' => $row->fulfillment_id,
        ];
    }

    private function presentVerifiedPayment(VerifiedPayment $payment): array
    {
        return [
            'id' => $payment->id,
            'gateway' => $payment->gateway,
            'payment_method' => $payment->card_type,
            'provider_transaction_id' => $payment->bank_tran_id,
            'provider_reference' => $payment->provider_reference,
            'user' => $payment->user?->only(['id', 'first_name', 'last_name', 'full_name', 'email']),
            'purchase_type' => $payment->purchase_type,
            'purchase_id' => $payment->purchase_id,
            'amount_minor' => (int) $payment->amount_minor,
            'amount' => round((int) $payment->amount_minor / $this->currencyMultiplier($payment->currency), 2),
            'currency' => $payment->currency,
            'status' => $payment->fulfilled_at ? 'paid' : 'initiated',
            'fulfilled_at' => $payment->fulfilled_at,
            'created_at' => $payment->created_at,
        ];
    }

    private function currencyMultiplier(string $currency): int
    {
        return in_array(strtoupper($currency), ['BIF', 'CLP', 'DJF', 'GNF', 'JPY', 'KMF', 'KRW', 'MGA', 'PYG', 'RWF', 'UGX', 'VND', 'VUV', 'XAF', 'XOF', 'XPF'], true) ? 1 : 100;
    }
}
