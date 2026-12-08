<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\PaymentDispute;
use App\Models\PaymentProviderEvent;
use App\Models\RefundRequest;
use App\Models\VerifiedPayment;
use App\Services\Finance\PaymentReconciliationService;
use App\Support\Rbac\AdminAuditLogger;
use App\Support\Rbac\ExplicitPermission;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Modules\Frontend\Models\PayPerView;
use Modules\Subscriptions\Models\Subscription;
use Stripe\StripeClient;

class AdminFinanceController extends Controller
{
    public function overview(Request $request): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'finance.payments.view'), 403);

        return response()->json(['data' => [
            'verified_payments' => VerifiedPayment::query()->whereNotNull('fulfilled_at')->count(),
            'initiated_payments' => VerifiedPayment::query()->whereNull('fulfilled_at')->count(),
            'pending_refunds' => RefundRequest::query()->whereIn('status', ['pending', 'approved', 'processing'])->count(),
            'open_disputes' => PaymentDispute::query()->whereNotIn('status', ['won', 'lost', 'closed'])->count(),
            'recent_refunds' => RefundRequest::query()->where('status', 'succeeded')->where('executed_at', '>=', now()->subDays(30))->count(),
        ]]);
    }

    public function payments(Request $request): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'finance.payments.view'), 403);
        $request->validate([
            'search' => ['sometimes', 'string', 'max:191'],
            'gateway' => ['sometimes', 'string', 'max:32'],
            'status' => ['sometimes', 'string', 'in:paid,initiated,failed,pending,risk_held,risk_rejected,refunded'],
            'from' => ['sometimes', 'date'],
            'to' => ['sometimes', 'date', 'after_or_equal:from'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $query = $this->paymentFeedQuery();
        if ($request->filled('gateway')) $query->where('gateway', strtolower($request->string('gateway')));
        if ($request->filled('status')) $query->where('status', $request->string('status'));
        if ($request->filled('from')) $query->whereDate('created_at', '>=', $request->date('from')->toDateString());
        if ($request->filled('to')) $query->whereDate('created_at', '<=', $request->date('to')->toDateString());
        if ($request->filled('search')) {
            $needle = '%'.trim($request->string('search')->toString()).'%';
            $query->where(fn (Builder $builder) => $builder->where('provider_reference', 'like', $needle)
                ->orWhere('user_email', 'like', $needle)->orWhere('user_name', 'like', $needle)
                ->orWhere('user_id', 'like', $needle));
        }

        $page = $query->orderByDesc('created_at')->paginate(min(max($request->integer('per_page', 25), 1), 100));
        $page->getCollection()->transform(fn (object $row): array => $this->presentPayment($row));
        return response()->json($page);
    }

    public function paymentDetail(Request $request, VerifiedPayment $payment): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'finance.payments.view'), 403);
        $payment->load('user');
        return response()->json(['data' => [
            'payment' => $this->presentVerifiedPayment($payment),
            'refunds' => RefundRequest::query()->where('verified_payment_id', $payment->id)->with(['requester:id,first_name,last_name,email', 'reviewer:id,first_name,last_name,email'])->latest()->get(),
            'disputes' => PaymentDispute::query()->where('verified_payment_id', $payment->id)->latest()->get(),
        ]]);
    }

    public function invoice(Request $request, VerifiedPayment $payment)
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'finance.invoices.view'), 403);
        abort_unless($payment->fulfilled_at && $payment->fulfillment_type, 404);

        if ($payment->fulfillment_type === 'subscription') {
            $data = Subscription::query()->with(['plan', 'subscription_transaction', 'user'])->findOrFail($payment->fulfillment_id);
            return Pdf::loadView('frontend::components.partials.invoice', compact('data'))
                ->setOptions(['defaultFont' => 'Noto Sans', 'isHtml5ParserEnabled' => true, 'isRemoteEnabled' => false])
                ->download('invoice-'.$payment->id.'.pdf');
        }

        abort_unless($payment->fulfillment_type === 'pay_per_view', 404);
        $ppv = PayPerView::query()->with(['movie', 'episode', 'video', 'user', 'PayperviewTransaction'])->findOrFail($payment->fulfillment_id);
        return Pdf::loadView('frontend::components.partials.pay-per-view', compact('ppv'))
            ->setOptions(['defaultFont' => 'Noto Sans', 'isHtml5ParserEnabled' => true, 'isRemoteEnabled' => false])
            ->download('receipt-'.$payment->id.'.pdf');
    }

    public function reconcilePayment(Request $request, VerifiedPayment $payment, AdminAuditLogger $audit, PaymentReconciliationService $reconciler): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'finance.reconciliation.view'), 403);
        abort_unless($payment->fulfilled_at, 422, 'Only fulfilled payments can be reconciled.');

        $outcome = $reconciler->reconcile($payment, (int) $request->user()->id);
        if (in_array($outcome['result'], ['unavailable', 'unknown'], true)) {
            $audit->record($request->user(), 'finance.payment.reconciled', VerifiedPayment::class, $payment->id, null, [
                'run_id' => $outcome['run_id'],
                'result' => $outcome['result'],
                'refunds_match' => $outcome['refunds_match'] ?? null,
                'discrepancy' => $outcome['discrepancy'] ?? null,
            ], $outcome['result']);

            return response()->json([
                'data' => [
                    'run_id' => $outcome['run_id'],
                    'result' => $outcome['result'],
                    'discrepancy' => $outcome['discrepancy'] ?? null,
                    'unknown_count' => $outcome['result'] === 'unknown' ? 1 : 0,
                    'message' => $outcome['message'] ?? 'Provider reconciliation returned an unknown state.',
                ],
            ], 202);
        }

        $audit->record($request->user(), 'finance.payment.reconciled', VerifiedPayment::class, $payment->id, null, [
            'run_id' => $outcome['run_id'],
            'result' => $outcome['result'],
            'refunds_match' => $outcome['refunds_match'],
            'discrepancy' => $outcome['discrepancy'] ?? null,
        ], $outcome['result'] === 'matched' ? 'success' : 'failure');

        return response()->json(['data' => $outcome]);
    }

    public function batchReconcile(Request $request, AdminAuditLogger $audit, PaymentReconciliationService $reconciler): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'finance.reconciliation.view'), 403);
        $data = $request->validate([
            'limit' => ['sometimes', 'integer', 'min:1', 'max:25'],
        ]);
        $limit = (int) ($data['limit'] ?? 25);

        $payments = VerifiedPayment::query()
            ->where(function ($query): void {
                $query->whereNull('fulfilled_at')
                    ->orWhereNotExists(function ($runs): void {
                        $runs->selectRaw('1')
                            ->from('payment_reconciliation_runs as r')
                            ->whereColumn('r.verified_payment_id', 'verified_payments.id')
                            ->where('r.result', 'matched');
                    });
            })
            ->latest('id')
            ->limit($limit)
            ->get();

        $runs = [];
        $summary = ['total' => $payments->count(), 'matched' => 0, 'mismatch' => 0, 'unknown' => 0, 'unavailable' => 0];
        foreach ($payments as $payment) {
            $outcome = $reconciler->reconcile($payment, (int) $request->user()->id);
            $runs[] = $outcome;
            $key = $outcome['result'];
            if (isset($summary[$key])) {
                $summary[$key]++;
            }
        }

        $audit->record($request->user(), 'finance.payment.batch_reconciled', VerifiedPayment::class, 0, null, $summary);

        return response()->json([
            'data' => [
                'summary' => $summary,
                'runs' => $runs,
            ],
        ]);
    }


    public function disputes(Request $request): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'finance.payments.view'), 403);
        return response()->json(PaymentDispute::query()->with('payment.user:id,first_name,last_name,email')->latest('updated_at')
            ->paginate(min(max($request->integer('per_page', 25), 1), 100)));
    }

    public function failedProviderEvents(Request $request): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'finance.payments.view'), 403);
        return response()->json(['data' => PaymentProviderEvent::query()
            ->whereIn('status', ['failed', 'received'])
            ->latest('updated_at')->limit(50)->get([
                'id', 'gateway', 'event_id', 'event_type', 'provider_reference',
                'status', 'attempts', 'failure_code', 'updated_at',
            ])]);
    }

    public function reconciliation(Request $request): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'finance.reconciliation.view'), 403);
        $verifiedMissing = VerifiedPayment::query()->whereNotNull('fulfilled_at')->where(function ($query): void {
            $query->where(function ($subscription): void {
                $subscription->where('purchase_type', 'subscription')->whereNotExists(function ($ledger): void {
                    $ledger->selectRaw('1')->from('subscriptions_transactions as t')
                        ->whereColumn('t.user_id', 'verified_payments.user_id')->whereColumn('t.transaction_id', 'verified_payments.provider_reference')
                        ->whereColumn('t.payment_type', 'verified_payments.gateway');
                });
            })->orWhere(function ($ppv): void {
                $ppv->where('purchase_type', 'pay_per_view')->whereNotExists(function ($ledger): void {
                    $ledger->selectRaw('1')->from('payperviewstransactions as t')
                        ->whereColumn('t.user_id', 'verified_payments.user_id')->whereColumn('t.transaction_id', 'verified_payments.provider_reference')
                        ->whereColumn('t.payment_type', 'verified_payments.gateway');
                });
            });
        });
        $refundBalances = RefundRequest::query()->select('verified_payment_id', DB::raw('SUM(amount_minor) as refund_total'))
            ->whereIn('status', ['processing', 'succeeded'])->groupBy('verified_payment_id')->get();
        return response()->json(['data' => [
            'verified_fulfillments_missing_ledger' => $verifiedMissing->count(),
            'refund_amounts_by_currency' => RefundRequest::query()->select('currency', DB::raw('SUM(amount_minor) as amount_minor'), DB::raw('COUNT(*) as refunds'))
                ->whereIn('status', ['processing', 'succeeded'])->groupBy('currency')->get(),
            'open_disputes' => PaymentDispute::query()->whereNotIn('status', ['won', 'lost', 'closed'])->count(),
            'refund_balance_rows' => $refundBalances->count(),
        ]]);
    }

    public function reconciliationHistory(Request $request): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'finance.reconciliation.view'), 403);
        $runs = DB::table('payment_reconciliation_runs as r')
            ->join('verified_payments as p', 'p.id', '=', 'r.verified_payment_id')
            ->leftJoin('users as u', 'u.id', '=', 'r.performed_by')
            ->latest('r.id')->limit(50)
            ->get([
                'r.id', 'r.verified_payment_id', 'p.gateway', 'p.provider_reference',
                'r.provider_status', 'r.provider_amount_minor', 'r.provider_currency',
                'r.provider_refunded_minor', 'r.local_refunded_minor', 'r.refunds_match',
                'r.amount_matches', 'r.currency_matches', 'r.status_matches', 'r.result',
                'r.failure_code', 'r.created_at', 'u.first_name as performer_first_name',
                'u.last_name as performer_last_name', 'u.email as performer_email',
            ]);
        return response()->json(['data' => $runs]);
    }

    public function report(Request $request): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'finance.reconciliation.view'), 403);
        $request->validate(['from' => ['sometimes', 'date'], 'to' => ['sometimes', 'date', 'after_or_equal:from']]);
        $payments = VerifiedPayment::query()->whereNotNull('fulfilled_at')
            ->when($request->filled('from'), fn ($query) => $query->whereDate('fulfilled_at', '>=', $request->date('from')->toDateString()))
            ->when($request->filled('to'), fn ($query) => $query->whereDate('fulfilled_at', '<=', $request->date('to')->toDateString()))
            ->selectRaw('DATE(fulfilled_at) as settlement_day, gateway, currency, COUNT(*) as paid_count, SUM(amount_minor) as gross_minor')
            ->groupBy('settlement_day', 'gateway', 'currency')->orderByDesc('settlement_day')->get();
        $refunds = RefundRequest::query()->whereIn('status', ['processing', 'succeeded'])
            ->when($request->filled('from'), fn ($query) => $query->whereDate('executed_at', '>=', $request->date('from')->toDateString()))
            ->when($request->filled('to'), fn ($query) => $query->whereDate('executed_at', '<=', $request->date('to')->toDateString()))
            ->selectRaw('DATE(executed_at) as settlement_day, currency, COUNT(*) as refund_count, SUM(amount_minor) as refund_minor')
            ->groupBy('settlement_day', 'currency')->orderByDesc('settlement_day')->get();
        return response()->json(['data' => ['payments' => $payments, 'refunds' => $refunds]]);
    }

    public function export(Request $request)
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'finance.reports.export'), 403);
        $request->validate(['search' => ['sometimes', 'string', 'max:191'], 'gateway' => ['sometimes', 'string', 'max:32'], 'status' => ['sometimes', 'string', 'in:paid,initiated,failed,pending']]);
        $query = $this->paymentFeedQuery();
        if ($request->filled('gateway')) $query->where('gateway', strtolower($request->string('gateway')));
        if ($request->filled('status')) $query->where('status', $request->string('status'));
        if ($request->filled('search')) {
            $needle = '%'.trim($request->string('search')->toString()).'%';
            $query->where(fn (Builder $builder) => $builder->where('provider_reference', 'like', $needle)->orWhere('user_email', 'like', $needle)->orWhere('user_name', 'like', $needle));
        }
        return response()->streamDownload(function () use ($query): void {
            $stream = fopen('php://output', 'w');
            fputcsv($stream, ['source', 'reference', 'gateway', 'user_id', 'customer', 'email', 'purchase_type', 'status', 'amount', 'currency', 'created_at']);
            foreach ($query->orderBy('created_at')->cursor() as $row) {
                $payment = $this->presentPayment($row);
                fputcsv($stream, [$payment['source'], $payment['provider_reference'], $payment['gateway'], $payment['user_id'], $payment['user_name'], $payment['user_email'], $payment['purchase_type'], $payment['status'], $payment['amount'], $payment['currency'], $payment['created_at']]);
            }
            fclose($stream);
        }, 'finance-payments-'.now('UTC')->format('Ymd-His').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function paymentFeedQuery(): Builder
    {
        $verified = DB::table('verified_payments as p')->leftJoin('users as u', 'u.id', '=', 'p.user_id')
            ->selectRaw("'verified' as source, CAST(p.id AS CHAR) as source_id, p.id as verified_payment_id, p.gateway, p.provider_reference, p.user_id, p.purchase_type, p.purchase_id, p.amount_minor, NULL as amount_major, p.currency, CASE WHEN JSON_UNQUOTE(JSON_EXTRACT(p.gateway_metadata, '$.status')) IN ('risk_held', 'risk_rejected', 'refunded') THEN JSON_UNQUOTE(JSON_EXTRACT(p.gateway_metadata, '$.status')) WHEN p.fulfilled_at IS NULL THEN 'initiated' ELSE 'paid' END as status, p.fulfillment_type, p.fulfillment_id, p.gateway_metadata, TRIM(CONCAT(COALESCE(u.first_name, ''), ' ', COALESCE(u.last_name, ''))) as user_name, u.email as user_email, p.created_at");

        $legacySubscriptions = DB::table('subscriptions_transactions as t')->join('subscriptions as s', 's.id', '=', 't.subscriptions_id')
            ->leftJoin('users as u', 'u.id', '=', 't.user_id')->whereNull('t.deleted_at')
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('verified_payments as v')->whereColumn('v.gateway', 't.payment_type')->whereColumn('v.provider_reference', 't.transaction_id')->whereColumn('v.user_id', 't.user_id'))
            ->selectRaw("'legacy_subscription' as source, CAST(t.id AS CHAR) as source_id, NULL as verified_payment_id, t.payment_type as gateway, t.transaction_id as provider_reference, t.user_id, 'subscription' as purchase_type, s.plan_id as purchase_id, NULL as amount_minor, t.amount as amount_major, t.currency_code as currency, COALESCE(t.payment_status, 'unknown') as status, 'subscription' as fulfillment_type, s.id as fulfillment_id, NULL as gateway_metadata, TRIM(CONCAT(COALESCE(u.first_name, ''), ' ', COALESCE(u.last_name, ''))) as user_name, u.email as user_email, t.created_at");

        $legacyPpv = DB::table('payperviewstransactions as t')->join('pay_per_views as ppv', 'ppv.id', '=', 't.pay_per_view_id')
            ->leftJoin('users as u', 'u.id', '=', 't.user_id')
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('verified_payments as v')->whereColumn('v.gateway', 't.payment_type')->whereColumn('v.provider_reference', 't.transaction_id')->whereColumn('v.user_id', 't.user_id'))
            ->selectRaw("'legacy_pay_per_view' as source, CAST(t.id AS CHAR) as source_id, NULL as verified_payment_id, t.payment_type as gateway, t.transaction_id as provider_reference, t.user_id, 'pay_per_view' as purchase_type, ppv.id as purchase_id, NULL as amount_minor, t.amount as amount_major, NULL as currency, COALESCE(t.payment_status, 'unknown') as status, 'pay_per_view' as fulfillment_type, ppv.id as fulfillment_id, NULL as gateway_metadata, TRIM(CONCAT(COALESCE(u.first_name, ''), ' ', COALESCE(u.last_name, ''))) as user_name, u.email as user_email, t.created_at");

        return DB::query()->fromSub($verified->unionAll($legacySubscriptions)->unionAll($legacyPpv), 'payments')->select('*');
    }

    private function presentPayment(object $row): array
    {
        $meta = is_array($row->gateway_metadata ?? null) ? $row->gateway_metadata : (json_decode((string) ($row->gateway_metadata ?? ''), true) ?: []);
        $metaStatus = strtolower((string) ($meta['status'] ?? ''));
        $status = in_array($metaStatus, ['risk_held', 'risk_rejected', 'refunded'], true)
            ? $metaStatus
            : strtolower((string) $row->status);
        return [
            'source' => $row->source, 'source_id' => $row->source_id,
            'verified_payment_id' => $row->verified_payment_id ? (int) $row->verified_payment_id : null,
            'gateway' => $row->gateway, 'provider_reference' => $row->provider_reference,
            'user_id' => $row->user_id ? (int) $row->user_id : null,
            'user_name' => $row->user_name, 'user_email' => $row->user_email,
            'purchase_type' => $row->purchase_type, 'purchase_id' => $row->purchase_id ? (int) $row->purchase_id : null,
            'status' => $status,
            'amount' => $row->amount_minor !== null ? round((int) $row->amount_minor / $this->currencyMultiplier((string) $row->currency), 2) : ($row->amount_major === null ? null : (float) $row->amount_major),
            'currency' => $row->currency ?: 'UNRECORDED',
            'refundable' => $row->verified_payment_id !== null && $row->status === 'paid' && in_array($row->gateway, ['sslcommerz', 'stripe', 'razorpay', 'paystack'], true),
            'risk_refund_action' => $row->verified_payment_id !== null && $row->gateway === 'sslcommerz'
                && $status === 'risk_rejected' && empty($meta['risk_refund_request_id'])
                && in_array(strtoupper((string) ($meta['validated_status'] ?? '')), ['VALID', 'VALIDATED'], true),
            'created_at' => $row->created_at,
            'fulfillment_type' => $row->fulfillment_type, 'fulfillment_id' => $row->fulfillment_id,
        ];
    }

    private function presentVerifiedPayment(VerifiedPayment $payment): array
    {
        return [
            'id' => $payment->id, 'gateway' => $payment->gateway, 'provider_reference' => $payment->provider_reference,
            'user' => $payment->user?->only(['id', 'first_name', 'last_name', 'full_name', 'email']), 'purchase_type' => $payment->purchase_type,
            'purchase_id' => $payment->purchase_id, 'amount_minor' => (int) $payment->amount_minor,
            'amount' => round((int) $payment->amount_minor / $this->currencyMultiplier($payment->currency), 2),
            'currency' => $payment->currency, 'status' => $payment->fulfilled_at ? 'paid' : 'initiated',
            'fulfilled_at' => $payment->fulfilled_at, 'created_at' => $payment->created_at,
        ];
    }


    private function currencyMultiplier(string $currency): int
    {
        return in_array(strtoupper($currency), ['BIF', 'CLP', 'DJF', 'GNF', 'JPY', 'KMF', 'KRW', 'MGA', 'PYG', 'RWF', 'UGX', 'VND', 'VUV', 'XAF', 'XOF', 'XPF'], true) ? 1 : 100;
    }
}
