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

    public function refunds(Request $request): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'finance.payments.view'), 403);
        $request->validate(['status' => ['sometimes', 'string', 'in:pending,approved,processing,succeeded,failed,rejected'], 'per_page' => ['sometimes', 'integer', 'min:1', 'max:100']]);
        $query = RefundRequest::query()->with(['payment.user:id,first_name,last_name,email', 'requester:id,first_name,last_name,email', 'reviewer:id,first_name,last_name,email'])->latest('id');
        if ($request->filled('status')) $query->where('status', $request->string('status'));
        return response()->json($query->paginate(min(max($request->integer('per_page', 25), 1), 100)));
    }

    public function requestRefund(Request $request, AdminAuditLogger $audit): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'finance.refunds.request'), 403);
        $data = $request->validate([
            'verified_payment_id' => ['required', 'integer', 'exists:verified_payments,id'],
            'amount_minor' => ['required', 'integer', 'min:1'],
            'reason' => ['required', 'string', 'min:5', 'max:2000'],
            'idempotency_key' => ['required', 'uuid'],
        ]);
        $refund = DB::transaction(function () use ($request, $data, $audit): RefundRequest {
            $existing = RefundRequest::query()->where('idempotency_key', $data['idempotency_key'])->first();
            if ($existing) {
                abort_unless((int) $existing->requested_by === (int) $request->user()->id, 409, 'This idempotency key belongs to another refund request.');
                abort_unless((int) $existing->verified_payment_id === (int) $data['verified_payment_id']
                    && (int) $existing->amount_minor === (int) $data['amount_minor'], 409, 'Idempotency key was reused with different refund details.');
                return $existing;
            }
            $payment = VerifiedPayment::query()->lockForUpdate()->findOrFail($data['verified_payment_id']);
            $meta = is_array($payment->gateway_metadata) ? $payment->gateway_metadata : [];
            $isFulfilled = (bool) ($payment->fulfilled_at && $payment->fulfillment_type);
            $isCollectedRiskRejected = $payment->gateway === 'sslcommerz'
                && ($meta['status'] ?? '') === 'risk_rejected'
                && ! empty($meta['risk_refund_eligible'])
                && in_array(strtoupper((string) ($meta['validated_status'] ?? '')), ['VALID', 'VALIDATED'], true)
                && trim((string) ($payment->val_id ?? '')) !== ''
                && trim((string) ($payment->bank_tran_id ?? '')) !== '';
            abort_unless($isFulfilled || $isCollectedRiskRejected, 422, 'Only a verified fulfilled payment or collected risk-rejected payment can be refunded.');
            abort_unless(in_array($payment->gateway, ['sslcommerz', 'stripe', 'razorpay', 'paystack'], true), 422, 'Refunds are not supported for this payment provider.');

            $reserved = RefundRequest::query()->where('verified_payment_id', $payment->id)
                ->whereIn('status', ['pending', 'approved', 'processing', 'succeeded'])->sum('amount_minor');
            abort_if($reserved + (int) $data['amount_minor'] > (int) $payment->amount_minor, 422, 'Refund amount exceeds the remaining refundable balance.');

            $refund = RefundRequest::query()->create([
                'verified_payment_id' => $payment->id, 'amount_minor' => $data['amount_minor'],
                'currency' => strtoupper($payment->currency), 'reason' => trim($data['reason']),
                'status' => 'pending', 'idempotency_key' => $data['idempotency_key'],
                'requested_by' => $request->user()->id,
            ]);
            $audit->record($request->user(), 'finance.refund.requested', RefundRequest::class, $refund->id, null, $refund->only(['verified_payment_id', 'amount_minor', 'currency', 'status']));
            return $refund;
        });

        return response()->json(['data' => $refund->load('payment'), 'message' => 'Refund request is awaiting an independent approval.'], 201);
    }

    public function reviewRefund(Request $request, RefundRequest $refund, AdminAuditLogger $audit): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'finance.refunds.approve'), 403);
        $data = $request->validate(['decision' => ['required', 'in:approve,reject'], 'review_note' => ['nullable', 'string', 'max:2000']]);
        $updated = DB::transaction(function () use ($request, $refund, $data, $audit): RefundRequest {
            $locked = RefundRequest::query()->lockForUpdate()->findOrFail($refund->id);
            abort_if((int) $locked->requested_by === (int) $request->user()->id, 403, 'Refund requests must be reviewed by another staff member.');
            abort_unless($locked->status === 'pending', 409, 'Only pending refund requests can be reviewed.');
            $before = $locked->only(['status', 'reviewed_by']);
            $locked->forceFill([
                'status' => $data['decision'] === 'approve' ? 'approved' : 'rejected',
                'reviewed_by' => $request->user()->id,
                'reviewed_at' => now(),
                'failure_message' => $data['decision'] === 'reject' ? ($data['review_note'] ?? 'Rejected by reviewer.') : null,
            ])->save();
            $action = $data['decision'] === 'approve' ? 'finance.refund.approved' : 'finance.refund.rejected';
            $audit->record($request->user(), $action, RefundRequest::class, $locked->id, $before, $locked->only(['status', 'reviewed_by', 'reviewed_at']));
            return $locked;
        });
        return response()->json(['data' => $updated]);
    }

    public function executeRefund(Request $request, RefundRequest $refund, AdminAuditLogger $audit): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'finance.refunds.approve'), 403);
        $forceRevokeOnPartial = $request->boolean('revoke_entitlement', false);
        $confirmResubmit = $request->boolean('confirm_resubmit', false);
        $manualResolution = $request->input('manual_resolution');
        $request->validate([
            'provider_refund_id' => ['sometimes', 'nullable', 'string', 'max:191'],
            'manual_resolution' => ['sometimes', 'nullable', 'in:confirm_succeeded,confirm_failed'],
            'manual_reconciliation_note' => [$manualResolution ? 'required' : 'nullable', 'string', 'min:20', 'max:2000'],
            'evidence_reference' => [$manualResolution ? 'required' : 'nullable', 'string', 'min:5', 'max:191'],
        ]);
        if ($confirmResubmit) {
            $request->validate(['reconciliation_note' => ['required', 'string', 'min:10', 'max:1000']]);
        }
        $lock = Cache::lock('finance:refund:exec:'.$refund->id, 60);
        abort_unless($lock->get(), 409, 'Refund execution is already in progress.');

        try {
            $wasProcessing = false;
            $refund = DB::transaction(function () use ($refund, &$wasProcessing, $forceRevokeOnPartial): RefundRequest {
                $locked = RefundRequest::query()->with('payment')->lockForUpdate()->findOrFail($refund->id);
                abort_unless(in_array($locked->status, ['approved', 'processing'], true), 409, 'Only approved or processing refunds can be executed.');
                abort_unless(in_array($locked->payment?->gateway, ['sslcommerz', 'stripe', 'razorpay', 'paystack'], true), 422, 'Refund execution is not supported for this payment provider.');

                $payment = VerifiedPayment::query()->lockForUpdate()->findOrFail($locked->verified_payment_id);
                $otherReserved = (int) RefundRequest::query()
                    ->where('verified_payment_id', $payment->id)
                    ->where('id', '!=', $locked->id)
                    ->whereIn('status', ['approved', 'processing', 'succeeded'])
                    ->sum('amount_minor');
                abort_if($otherReserved + (int) $locked->amount_minor > (int) $payment->amount_minor, 422, 'Cumulative refund amount exceeds the verified payment amount.');

                $wasProcessing = $locked->status === 'processing';
                $locked->forceFill([
                    'status' => 'processing',
                    'revoke_entitlement' => (bool) ($locked->revoke_entitlement || $forceRevokeOnPartial),
                    'failure_code' => null,
                    'failure_message' => null,
                ])->save();
                return $locked;
            });

            if ($wasProcessing && $refund->payment?->gateway === 'sslcommerz') {
                try {
                    $reconciled = $this->reconcileInFlightSslcommerzRefund(
                        $refund,
                        $confirmResubmit,
                        $request->input('provider_refund_id'),
                        $request->input('reconciliation_note'),
                        $audit,
                        $request->user(),
                        $manualResolution,
                        $request->input('manual_reconciliation_note'),
                        $request->input('evidence_reference')
                    );
                } catch (\Throwable $exception) {
                    Log::warning('SSLCOMMERZ refund reconciliation is unavailable.', [
                        'refund_id' => $refund->id,
                        'exception' => $exception::class,
                    ]);
                    $audit->record($request->user(), 'finance.refund.reconciliation_unavailable', RefundRequest::class, $refund->id,
                        ['status' => 'processing'], ['status' => 'processing'], 'failure');
                    return response()->json(['data' => $refund->fresh(), 'message' => 'Provider refund status is unavailable. No new refund was submitted. Retry reconciliation later.'], 202);
                }
                if ($reconciled !== null) {
                    return $reconciled;
                }
            }

            try {
                $result = $this->createProviderRefund($refund);
                $status = $this->normalizeRefundStatus($refund->payment->gateway, $result['status'] ?? 'pending');
                DB::transaction(function () use ($refund, $status, $result, $audit, $request): void {
                    $lockedRefund = RefundRequest::query()->with('payment')->lockForUpdate()->findOrFail($refund->id);
                    $lockedRefund->forceFill([
                        'status' => $status,
                        'provider_refund_id' => $result['id'] ?? $lockedRefund->provider_refund_id,
                        'provider_refund_gateway' => $result['provider_refund_gateway'] ?? $lockedRefund->payment?->gateway,
                        'provider_refund_environment' => $result['provider_refund_environment'] ?? 'default',
                        'provider_merchant_id' => $result['provider_merchant_id'] ?? 'default',
                        'provider_refund_source' => $result['provider_refund_source'] ?? 'platform_initiated',
                        'executed_at' => now(),
                        'failure_code' => null,
                        'failure_message' => null,
                    ])->save();
                    if ($lockedRefund->provider_refund_id) {
                        $lockedRefund->forceFill(['provider_refund_identity' => $this->providerRefundIdentity(
                            (string) $lockedRefund->provider_refund_gateway,
                            (string) $lockedRefund->provider_refund_environment,
                            (string) $lockedRefund->provider_merchant_id,
                            (string) $lockedRefund->provider_refund_id
                        )])->save();
                    }
                    if ($status === 'succeeded') {
                        $this->applyRefundEntitlementPolicy($lockedRefund, (bool) $lockedRefund->revoke_entitlement, $audit, $request->user());
                    }
                    $audit->record($request->user(), 'finance.refund.executed', RefundRequest::class, $lockedRefund->id, ['status' => 'approved'], ['status' => $status, 'provider_refund_id' => $lockedRefund->provider_refund_id]);
                }, 3);
                $refund->refresh();
                return response()->json(['data' => $refund, 'message' => $status === 'succeeded' ? 'Refund completed.' : 'Refund submitted to the provider.'], $status === 'succeeded' ? 200 : 202);
            } catch (\Throwable $exception) {
                Log::warning('Provider refund execution needs reconciliation.', ['refund_id' => $refund->id, 'gateway' => $refund->payment->gateway, 'exception' => $exception::class]);
                $audit->record($request->user(), 'finance.refund.execution_uncertain', RefundRequest::class, $refund->id, ['status' => 'approved'], ['status' => 'processing'], 'failure');
                return response()->json(['data' => $refund->fresh(), 'message' => 'The provider response is uncertain. Reconcile refund status before retrying.'], 202);
            }
        } finally {
            $lock->release();
        }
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

    private function createProviderRefund(RefundRequest $refund): array
    {
        $payment = $refund->payment;
        $key = 'refund-'.$refund->idempotency_key;
        if ($payment->gateway === 'sslcommerz') {
            abort_unless(strtoupper((string) $payment->currency) === 'BDT'
                && strtoupper((string) $refund->currency) === 'BDT', 422, 'SSLCOMMERZ refunds are only supported in BDT.');
            $bankTranId = trim((string) ($payment->bank_tran_id ?? ''));
            abort_if($bankTranId === '', 422, 'SSLCOMMERZ bank_tran_id is required to initiate a refund.');
            $validator = app(\App\Services\Payments\SslcommerzValidationService::class);
            $sandbox = $validator->resolvePaymentSandbox($payment);
            $storeId = $validator->resolvePaymentStoreId($payment);
            abort_if($sandbox === null || $storeId === null, 409, 'Original SSLCOMMERZ merchant environment is not recorded.');
            $amountMinor = (int) $refund->amount_minor;
            $amountMajor = intdiv($amountMinor, 100).'.'.str_pad((string) ($amountMinor % 100), 2, '0', STR_PAD_LEFT);
            $result = app(\App\Services\Payments\SslcommerzService::class)->initiateRefund(
                $bankTranId,
                (string) $payment->provider_reference,
                $amountMajor,
                (string) ($refund->reason ?? 'Admin refund'),
                'REF-'.$refund->id,
                $sandbox,
                $storeId
            );

            return [
                'id' => ! empty($result['refund_ref_id']) ? (string) $result['refund_ref_id'] : null,
                'status' => 'processing',
                'provider_refund_gateway' => 'sslcommerz',
                'provider_refund_environment' => $sandbox ? 'sandbox' : 'production',
                'provider_merchant_id' => $storeId,
                'provider_refund_source' => 'platform_initiated',
            ];
        }
        if ($payment->gateway === 'stripe') {
            $secret = (string) GetpaymentMethod('stripe_secretkey');
            abort_if($secret === '', 503, 'Stripe refunds are not configured.');
            $result = (new StripeClient($secret))->refunds->create([
                'payment_intent' => $payment->provider_reference,
                'amount' => (int) $refund->amount_minor,
                'metadata' => ['refund_request_id' => (string) $refund->id],
            ], ['idempotency_key' => $key]);
            return ['id' => $result->id, 'status' => $result->status, 'provider_refund_gateway' => 'stripe', 'provider_refund_environment' => 'default', 'provider_merchant_id' => 'default'];
        }

        if ($payment->gateway === 'razorpay') {
            $keyId = (string) GetpaymentMethod('razorpay_publickey');
            $secret = (string) GetpaymentMethod('razorpay_secretkey');
            abort_if($keyId === '' || $secret === '', 503, 'Razorpay refunds are not configured.');
            $response = Http::withBasicAuth($keyId, $secret)->withHeaders(['X-Refund-Idempotency' => $key])
                ->post('https://api.razorpay.com/v1/payments/'.rawurlencode($payment->provider_reference).'/refund', [
                    'amount' => (int) $refund->amount_minor,
                    'notes' => ['refund_request_id' => (string) $refund->id],
                ]);
            if (!$response->successful()) throw new \RuntimeException('Razorpay did not confirm the refund request.');
            $data = $response->json();
            return ['id' => $data['id'] ?? null, 'status' => $data['status'] ?? 'pending', 'provider_refund_gateway' => 'razorpay', 'provider_refund_environment' => 'default', 'provider_merchant_id' => 'default'];
        }

        if ($payment->gateway === 'paystack') {
            $secret = (string) GetpaymentMethod('paystack_secretkey');
            abort_if($secret === '', 503, 'Paystack refunds are not configured.');
            $response = Http::withToken($secret)->post('https://api.paystack.co/refund', [
                'transaction' => $payment->provider_reference,
                'amount' => (int) $refund->amount_minor,
                'currency' => strtoupper($payment->currency),
                'reference' => $key,
                'merchant_note' => 'Approved OTT refund request '.$refund->id,
            ]);
            if ($response->status() === 409) {
                $existing = Http::withToken($secret)->get('https://api.paystack.co/refund', ['reference' => $key]);
                if (!$existing->successful() || !($existing->json('status') ?? false)) throw new \RuntimeException('Existing Paystack refund status could not be confirmed.');
                $data = $existing->json('data.0', []);
            } else {
                if (!$response->successful() || !($response->json('status') ?? false)) throw new \RuntimeException('Paystack did not confirm the refund request.');
                $data = $response->json('data', []);
            }
            return ['id' => isset($data['id']) ? (string) $data['id'] : null, 'status' => $data['status'] ?? 'pending', 'provider_refund_gateway' => 'paystack', 'provider_refund_environment' => 'default', 'provider_merchant_id' => 'default'];
        }

        throw new \RuntimeException('This payment provider cannot execute refunds through the configured API.');
    }

    private function fetchProviderPayment(VerifiedPayment $payment): array
    {
        return app(PaymentReconciliationService::class)->fetchProviderPayment($payment);
    }

    private function providerPaymentSucceeded(string $gateway, string $status): bool
    {
        return app(PaymentReconciliationService::class)->providerPaymentSucceeded($gateway, $status);
    }

    private function normalizeRefundStatus(string $gateway, string $providerStatus): string
    {
        $status = strtolower($providerStatus);
        if (in_array($status, ['succeeded', 'processed', 'success', 'refunded'], true)) return 'succeeded';
        if (in_array($status, ['failed', 'cancelled', 'canceled', 'rejected'], true)) return 'failed';
        return 'processing';
    }

    public function sslcommerzSettings(Request $request, \App\Services\Payments\SslcommerzService $sslcommerz): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'finance.payments.view'), 403);
        $storeId = $sslcommerz->currentStoreId();
        $sandboxStoreId = trim((string) (\App\Models\Setting::get('sslcommerz_sandbox_store_id') ?: config('sslcommerz.sandbox_store_id', '')));
        $liveStoreId = trim((string) (\App\Models\Setting::get('sslcommerz_live_store_id') ?: config('sslcommerz.live_store_id', '')));

        return response()->json([
            'data' => [
                'enabled' => $sslcommerz->isEnabled(),
                'sandbox' => $sslcommerz->isSandbox(),
                'configured' => $sslcommerz->isConfigured(),
                'store_id' => $storeId,
                'sandbox_store_id' => $sandboxStoreId,
                'live_store_id' => $liveStoreId,
                'store_password_configured' => $sslcommerz->isConfigured(),
                'sandbox_store_password_configured' => trim((string) (\App\Models\Setting::get('sslcommerz_sandbox_store_password') ?: config('sslcommerz.sandbox_store_password', ''))) !== '',
                'live_store_password_configured' => trim((string) (\App\Models\Setting::get('sslcommerz_live_store_password') ?: config('sslcommerz.live_store_password', ''))) !== '',
                'currency' => (string) config('sslcommerz.currency', 'BDT'),
                'timezone' => (string) config('sslcommerz.timezone', 'Asia/Dhaka'),
            ],
        ]);
    }

    public function updateSslcommerzSettings(Request $request, AdminAuditLogger $audit, \App\Services\Payments\SslcommerzService $sslcommerz): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'settings.integrations.manage'), 403);
        $data = $request->validate([
            'enabled' => ['required', 'boolean'],
            'sandbox' => ['required', 'boolean'],
            'store_id' => ['sometimes', 'nullable', 'string', 'max:120'],
            'store_password' => ['sometimes', 'nullable', 'string', 'max:191'],
            'sandbox_store_id' => ['sometimes', 'nullable', 'string', 'max:120'],
            'sandbox_store_password' => ['sometimes', 'nullable', 'string', 'max:191'],
            'live_store_id' => ['sometimes', 'nullable', 'string', 'max:120'],
            'live_store_password' => ['sometimes', 'nullable', 'string', 'max:191'],
        ]);

        $userId = $request->user()->getKey();
        $saveSetting = static function (string $name, string $val) use ($userId): void {
            \App\Models\Setting::updateOrCreate(
                ['name' => $name],
                ['val' => $val, 'type' => 'string', 'datatype' => 'misc', 'updated_by' => $userId]
            );
        };

        $saveSetting('sslcommerz_payment_method', $data['enabled'] ? '1' : '0');
        $saveSetting('sslcommerz_sandbox', $data['sandbox'] ? '1' : '0');

        $rotateCredential = function (string $envPrefix, string $idKey, string $pwKey, string $prevIdKey, string $prevPwKey, ?string $newId, ?string $newPw) use ($saveSetting): void {
            $oldId = trim((string) (\App\Models\Setting::get($idKey) ?: ''));
            $oldEncryptedPw = trim((string) (\App\Models\Setting::get($pwKey) ?: ''));
            if ($newId !== null && $oldId !== '' && trim($newId) !== $oldId && $oldEncryptedPw !== '') {
                $saveSetting($prevIdKey, $oldId);
                $saveSetting($prevPwKey, $oldEncryptedPw);

                $historyKey = $envPrefix.'credential_history';
                $rawHistory = trim((string) (\App\Models\Setting::get($historyKey) ?: ''));
                $history = [];
                if ($rawHistory !== '') {
                    $decoded = json_decode(Crypt::decryptString($rawHistory), true);
                    if (is_array($decoded)) {
                        $history = $decoded;
                    }
                }
                $history[$oldId] = Crypt::decryptString($oldEncryptedPw);
                $saveSetting($historyKey, Crypt::encryptString((string) json_encode($history)));
            }
            if ($newId !== null) {
                $saveSetting($idKey, trim($newId));
            }
            if ($newPw !== null && trim($newPw) !== '') {
                $saveSetting($pwKey, Crypt::encryptString(trim($newPw)));
            }
        };

        if (array_key_exists('store_id', $data) || filled($data['store_password'] ?? null)) {
            $envPrefix = $data['sandbox'] ? 'sslcommerz_sandbox_' : 'sslcommerz_live_';
            $rotateCredential(
                $envPrefix,
                $envPrefix.'store_id',
                $envPrefix.'store_password',
                $envPrefix.'previous_store_id',
                $envPrefix.'previous_store_password',
                array_key_exists('store_id', $data) ? $data['store_id'] : null,
                $data['store_password'] ?? null
            );
            if (array_key_exists('store_id', $data) && $data['store_id'] !== null) {
                $saveSetting('sslcommerz_store_id', trim((string) $data['store_id']));
            }
            if (filled($data['store_password'] ?? null)) {
                $saveSetting('sslcommerz_store_password', Crypt::encryptString(trim((string) $data['store_password'])));
            }
        }
        if (array_key_exists('sandbox_store_id', $data) || filled($data['sandbox_store_password'] ?? null)) {
            $rotateCredential('sslcommerz_sandbox_', 'sslcommerz_sandbox_store_id', 'sslcommerz_sandbox_store_password', 'sslcommerz_sandbox_previous_store_id', 'sslcommerz_sandbox_previous_store_password', $data['sandbox_store_id'] ?? null, $data['sandbox_store_password'] ?? null);
        }
        if (array_key_exists('live_store_id', $data) || filled($data['live_store_password'] ?? null)) {
            $rotateCredential('sslcommerz_live_', 'sslcommerz_live_store_id', 'sslcommerz_live_store_password', 'sslcommerz_live_previous_store_id', 'sslcommerz_live_previous_store_password', $data['live_store_id'] ?? null, $data['live_store_password'] ?? null);
        }

        $audit->record($request->user(), 'finance.sslcommerz.settings_updated', 'setting', 'sslcommerz', null, [
            'enabled' => (bool) $data['enabled'],
            'sandbox' => (bool) $data['sandbox'],
            'store_id_updated' => array_key_exists('store_id', $data) || array_key_exists('sandbox_store_id', $data) || array_key_exists('live_store_id', $data),
            'store_password_updated' => filled($data['store_password'] ?? null) || filled($data['sandbox_store_password'] ?? null) || filled($data['live_store_password'] ?? null),
        ]);

        return $this->sslcommerzSettings($request, $sslcommerz);
    }

    public function refundStatus(Request $request, RefundRequest $refund, \App\Services\Payments\SslcommerzService $sslcommerz, \App\Services\Payments\SslcommerzValidationService $validator, AdminAuditLogger $audit): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'finance.payments.view'), 403);
        $refund->loadMissing('payment');
        abort_unless($refund->payment?->gateway === 'sslcommerz', 422, 'Refund status lookup is only available for SSLCOMMERZ.');
        abort_if(empty($refund->provider_refund_id), 422, 'This refund does not have a provider refund reference ID.');
        abort_unless(strtoupper((string) $refund->currency) === 'BDT'
            && strtoupper((string) $refund->payment->currency) === 'BDT'
            && (int) $refund->amount_minor > 0
            && (int) $refund->amount_minor <= (int) $refund->payment->amount_minor, 409,
            'Local refund amount or currency no longer matches the collected payment.');

        $sandbox = $validator->resolvePaymentSandbox($refund->payment);
        $storeId = $validator->resolvePaymentStoreId($refund->payment);
        abort_if($sandbox === null || $storeId === null, 409, 'Original merchant environment is not recorded; refund status cannot be safely reconciled.');
        $providerData = $sslcommerz->queryRefundStatus((string) $refund->provider_refund_id, $sandbox, $storeId);
        $providerStatus = (string) ($providerData['status'] ?? 'unknown');

        if (! $sslcommerz->refundIdentityMatches($providerData, (string) $refund->provider_refund_id,
            (string) $refund->payment->provider_reference, (string) $refund->payment->bank_tran_id)) {
            $audit->record($request->user(), 'finance.refund.provider_identity_unresolved', RefundRequest::class, $refund->id,
                ['provider_refund_id' => $refund->provider_refund_id], ['reason' => 'provider_payment_identity_mismatch'], 'warning');
            return response()->json(['data' => $refund->fresh(), 'message' => 'SSLCOMMERZ refund identity does not match the original payment. Local refund state was not changed.'], 409);
        }

        if ($refund->provider_refund_source !== 'platform_initiated'
            || $refund->provider_refund_gateway !== 'sslcommerz'
            || $refund->provider_refund_environment !== ($sandbox ? 'sandbox' : 'production')
            || $refund->provider_merchant_id !== $storeId) {
            $audit->record($request->user(), 'finance.refund.provider_amount_unresolved', RefundRequest::class, $refund->id,
                ['provider_refund_id' => $refund->provider_refund_id], ['reason' => 'provider_does_not_expose_refund_amount_or_currency'], 'warning');
            return response()->json(['data' => $refund->fresh(), 'message' => 'Provider identity matches, but SSLCOMMERZ does not expose refund amount or currency in this response. This reference requires documented manual reconciliation.'], 409);
        }

        if (strtolower($providerStatus) !== 'unknown') {
            abort_unless(in_array(strtolower($providerStatus), ['refunded', 'processing'], true), 409,
                'SSLCOMMERZ returned a status whose refund finality is not documented clearly. Local state was not changed.');
            $nextStatus = $this->normalizeRefundStatus('sslcommerz', $providerStatus);
            DB::transaction(function () use ($refund, $nextStatus, $audit, $request): void {
                $lockedRefund = RefundRequest::query()->with('payment')->lockForUpdate()->findOrFail($refund->id);
                abort_unless($lockedRefund->provider_refund_id === $refund->provider_refund_id
                    && $lockedRefund->provider_refund_source === 'platform_initiated', 409,
                    'Refund reference ownership changed while provider status was being queried.');
                if ($lockedRefund->status !== 'succeeded' && $nextStatus !== $lockedRefund->status) {
                    $lockedRefund->forceFill([
                        'status' => $nextStatus,
                        'executed_at' => $nextStatus === 'succeeded' ? ($lockedRefund->executed_at ?? now()) : $lockedRefund->executed_at,
                    ])->save();
                }

                if ($lockedRefund->status === 'succeeded') {
                    $this->applyRefundEntitlementPolicy($lockedRefund, (bool) $lockedRefund->revoke_entitlement, $audit, $request->user());
                }
            }, 3);
            $refund->refresh();
        }

        return response()->json([
            'data' => [
                'refund_id' => $refund->id,
                'provider_refund_id' => $refund->provider_refund_id,
                'local_status' => $refund->status,
                'provider_status' => $providerStatus,
                'refunded_on' => $providerData['refunded_on'] ?? null,
                'error_reason' => $providerData['errorReason'] ?? null,
            ],
        ]);
    }

    public function riskReview(
        Request $request,
        VerifiedPayment $payment,
        \App\Services\Payments\PaymentFulfillmentService $fulfillment,
        \App\Services\Payments\CouponReservationService $couponReservations,
        AdminAuditLogger $audit
    ): JsonResponse {
        abort_unless(ExplicitPermission::allows($request->user(), 'finance.refunds.approve'), 403);
        $data = $request->validate([
            'decision' => ['required', 'in:approve,reject,approve_collected,mark_for_refund,keep_rejected'],
            'note' => ['sometimes', 'nullable', 'string', 'max:500'],
        ]);

        $reservationToRelease = null;
        $updated = DB::transaction(function () use ($payment, $data, $request, $fulfillment, $audit, &$reservationToRelease): VerifiedPayment {
            $locked = VerifiedPayment::query()->lockForUpdate()->findOrFail($payment->id);
            $meta = is_array($locked->gateway_metadata) ? $locked->gateway_metadata : [];
            $currentStatus = (string) ($meta['status'] ?? '');

            if (in_array($data['decision'], ['approve', 'reject'], true)) {
                abort_unless($currentStatus === 'risk_held', 409, 'Only risk-held payments can be reviewed with approve/reject.');
            } else {
                abort_unless($currentStatus === 'risk_rejected', 409, 'Only risk-rejected payments can use post-rejection resolution.');
            }

            $auditMeta = [
                'risk_reviewed_by' => $request->user()->id,
                'risk_reviewed_at' => now()->toIso8601String(),
                'risk_decision' => $data['decision'],
                'risk_note' => $data['note'] ?? null,
            ];

            if (in_array($data['decision'], ['approve', 'approve_collected'], true)) {
                $fulfillment->fulfillAfterRiskReview($locked);

                $locked->forceFill([
                    'gateway_metadata' => array_merge($meta, $auditMeta, ['status' => 'fulfilled']),
                ])->save();

                $action = $data['decision'] === 'approve_collected' ? 'finance.payment.risk_rejected_resolved_collected' : 'finance.payment.risk_approved';
                $audit->record($request->user(), $action, VerifiedPayment::class, $locked->id, ['status' => $currentStatus], ['status' => 'fulfilled', 'note' => $data['note'] ?? null]);
            } elseif ($data['decision'] === 'reject') {
                $reservationToRelease = ! empty($meta['coupon_reservation']) ? (string) $meta['coupon_reservation'] : null;
                $locked->forceFill([
                    'gateway_metadata' => array_merge($meta, $auditMeta, ['status' => 'risk_rejected']),
                ])->save();

                $audit->record($request->user(), 'finance.payment.risk_rejected', VerifiedPayment::class, $locked->id, ['status' => $currentStatus], ['status' => 'risk_rejected', 'note' => $data['note'] ?? null]);
            } else {
                if ($data['decision'] === 'mark_for_refund') {
                    abort_unless($locked->gateway === 'sslcommerz'
                        && in_array(strtoupper((string) ($meta['validated_status'] ?? '')), ['VALID', 'VALIDATED'], true)
                        && trim((string) ($locked->val_id ?? '')) !== ''
                        && trim((string) ($locked->bank_tran_id ?? '')) !== '', 422,
                        'Only independently verified, collected SSLCOMMERZ payments can be marked for refund.');

                    $refund = RefundRequest::query()->where('verified_payment_id', $locked->id)
                        ->whereIn('status', ['pending', 'approved', 'processing'])->first();
                    if (! $refund) {
                        $reservedMinor = (int) RefundRequest::query()->where('verified_payment_id', $locked->id)
                            ->whereIn('status', ['pending', 'approved', 'processing', 'succeeded'])->sum('amount_minor');
                        $remainingMinor = (int) $locked->amount_minor - $reservedMinor;
                        abort_if($remainingMinor <= 0, 409, 'This payment has no remaining refundable balance.');
                        $refund = RefundRequest::query()->create([
                            'verified_payment_id' => $locked->id,
                            'amount_minor' => $remainingMinor,
                            'currency' => strtoupper((string) $locked->currency),
                            'reason' => 'Risk-rejected collected payment: '.trim((string) ($data['note'] ?? 'review requested refund')),
                            'status' => 'pending',
                            'idempotency_key' => (string) Str::uuid(),
                            'requested_by' => $request->user()->id,
                        ]);
                        $audit->record($request->user(), 'finance.refund.requested', RefundRequest::class, $refund->id, null, $refund->only(['verified_payment_id', 'amount_minor', 'currency', 'status']));
                    }
                    $meta['risk_refund_request_id'] = $refund->id;
                }
                $locked->forceFill([
                    'gateway_metadata' => array_merge($meta, $auditMeta, [
                        'status' => 'risk_rejected',
                        'risk_refund_required' => $data['decision'] === 'mark_for_refund',
                        'risk_refund_eligible' => $data['decision'] === 'mark_for_refund',
                    ]),
                ])->save();

                $action = $data['decision'] === 'mark_for_refund' ? 'finance.payment.risk_rejected_marked_refund' : 'finance.payment.risk_rejected_confirmed';
                $audit->record($request->user(), $action, VerifiedPayment::class, $locked->id, ['status' => $currentStatus], ['status' => 'risk_rejected', 'decision' => $data['decision'], 'note' => $data['note'] ?? null]);
            }

            return $locked->fresh();
        });

        if ($reservationToRelease !== null) {
            $couponReservations->release($reservationToRelease);
        }

        return response()->json(['data' => $updated]);
    }

    public function recoverPayment(
        Request $request,
        VerifiedPayment $payment,
        \App\Services\Payments\SslcommerzValidationService $validator,
        AdminAuditLogger $audit
    ): JsonResponse {
        abort_unless(ExplicitPermission::allows($request->user(), 'finance.reconciliation.view'), 403);
        abort_unless($payment->gateway === 'sslcommerz', 422, 'Manual SSLCOMMERZ recovery is only supported for SSLCOMMERZ payments.');

        $meta = is_array($payment->gateway_metadata) ? $payment->gateway_metadata : [];
        $currentStatus = (string) ($meta['status'] ?? 'pending');
        abort_if(in_array($currentStatus, ['fulfilled', 'refunded', 'risk_rejected'], true), 409, "Payment in state [{$currentStatus}] cannot be recovered automatically.");

        $result = $validator->validateAndFulfill((string) $payment->provider_reference);

        $audit->record($request->user(), 'finance.payment.manual_recovery', VerifiedPayment::class, $payment->id, ['status' => $currentStatus], ['status' => $result['status']]);

        return response()->json(['data' => $result]);
    }

    private function reconcileInFlightSslcommerzRefund(RefundRequest $refund, bool $confirmResubmit, ?string $candidateRefundId, ?string $reconciliationNote, AdminAuditLogger $audit, $actor = null, ?string $manualResolution = null, ?string $manualNote = null, ?string $evidenceReference = null): ?JsonResponse
    {
        $payment = $refund->payment;
        $validator = app(\App\Services\Payments\SslcommerzValidationService::class);
        $sslcommerz = app(\App\Services\Payments\SslcommerzService::class);
        $sandbox = $validator->resolvePaymentSandbox($payment);
        $storeId = $validator->resolvePaymentStoreId($payment);
        if ($sandbox === null || $storeId === null || trim((string) $payment->bank_tran_id) === '') {
            return response()->json(['data' => $refund->fresh(), 'message' => 'Original SSLCOMMERZ merchant and bank transaction identity are required for safe reconciliation.'], 409);
        }

        $candidateRefundId = trim((string) $candidateRefundId);
        $providerRefundId = trim((string) ($refund->provider_refund_id ?: $candidateRefundId));
        if ($manualResolution !== null && $providerRefundId === '') {
            return response()->json(['data' => $refund->fresh(), 'message' => 'A provider refund reference must be bound before manual reconciliation.'], 422);
        }
        if ($providerRefundId !== '') {
            $providerData = $sslcommerz->queryRefundStatus($providerRefundId, $sandbox, $storeId);
            $providerIdentityMatches = $sslcommerz->refundIdentityMatches($providerData, $providerRefundId,
                (string) $payment->provider_reference, (string) $payment->bank_tran_id);
            if (! $providerIdentityMatches) {
                if ($actor) {
                    $audit->record($actor, 'finance.refund.provider_identity_unresolved', RefundRequest::class, $refund->id,
                        ['provider_refund_id' => $refund->provider_refund_id], ['reason' => 'provider_payment_identity_mismatch'], 'warning');
                }
                return response()->json(['data' => $refund->fresh(), 'message' => 'Provider refund identity is incomplete or belongs to a different payment. No local refund state was changed.'], 409);
            }

            $isOurSubmission = $refund->provider_refund_id === $providerRefundId
                && $refund->provider_refund_source === 'platform_initiated'
                && $refund->provider_refund_gateway === 'sslcommerz'
                && $refund->provider_refund_environment === ($sandbox ? 'sandbox' : 'production')
                && $refund->provider_merchant_id === $storeId
                && strtoupper((string) $refund->currency) === 'BDT'
                && strtoupper((string) $payment->currency) === 'BDT';

            if (! $isOurSubmission && $manualResolution === null) {
                try {
                    $this->bindProviderRefundReference($refund, $providerRefundId, $sandbox, $storeId, 'manual_reconciliation');
                } catch (\Illuminate\Database\QueryException) {
                    return response()->json(['data' => $refund->fresh(), 'message' => 'This provider refund reference is already associated with another local refund.'], 409);
                }
                if ($actor) {
                    $audit->record($actor, 'finance.refund.provider_amount_unresolved', RefundRequest::class, $refund->id,
                        null, ['provider_refund_id' => $providerRefundId, 'provider_status' => $providerData['status'] ?? 'unknown',
                            'reason' => 'sslcommerz_status_api_omits_refund_amount_and_currency'], 'warning');
                }
                return response()->json(['data' => $refund->fresh(), 'message' => 'SSLCOMMERZ confirms this refund belongs to the original payment, but its status API omits refund amount and currency. The reference is retained as unresolved and cannot be marked successful automatically.'], 409);
            }

            $providerStatus = strtolower((string) ($providerData['status'] ?? 'unknown'));
            if ($manualResolution !== null) {
                if ($refund->provider_refund_id === null && $candidateRefundId === $providerRefundId) {
                    try {
                        $refund = $this->bindProviderRefundReference($refund, $providerRefundId, $sandbox, $storeId, 'manual_reconciliation');
                    } catch (\Illuminate\Database\QueryException) {
                        return response()->json(['data' => $refund->fresh(), 'message' => 'This provider refund reference is already associated with another local refund.'], 409);
                    }
                }
                abort_unless($refund->provider_refund_id === $providerRefundId
                    && in_array($refund->provider_refund_source, ['manual_reconciliation', 'legacy_unverified'], true), 409,
                    'Bind and review the provider reference before requesting manual resolution.');
                $evidenceMatchesDecision = ($manualResolution === 'confirm_succeeded' && $providerStatus === 'refunded')
                    || ($manualResolution === 'confirm_failed' && $providerStatus === 'cancelled');
                abort_unless($evidenceMatchesDecision, 409,
                    'Manual resolution must match the provider status and SSLCOMMERZ documented final states.');
                abort_unless($actor && (int) $refund->requested_by !== (int) $actor->id
                    && (int) $refund->reviewed_by !== (int) $actor->id, 403,
                    'Manual refund reconciliation must be performed by an administrator independent of both requester and approver.');

                DB::transaction(function () use ($refund, $providerRefundId, $manualResolution, $manualNote, $evidenceReference, $audit, $actor, $providerData): void {
                    $lockedRefund = RefundRequest::query()->with('payment')->lockForUpdate()->findOrFail($refund->id);
                    abort_unless($lockedRefund->status === 'processing'
                        && $lockedRefund->provider_refund_id === $providerRefundId
                        && in_array($lockedRefund->provider_refund_source, ['manual_reconciliation', 'legacy_unverified'], true)
                        && strtoupper((string) $lockedRefund->currency) === 'BDT'
                        && strtoupper((string) $lockedRefund->payment?->currency) === 'BDT'
                        && (int) $lockedRefund->amount_minor > 0
                        && (int) $lockedRefund->amount_minor <= (int) $lockedRefund->payment?->amount_minor
                        && $lockedRefund->reviewed_by !== null
                        && (int) $lockedRefund->requested_by !== (int) $actor->id
                        && (int) $lockedRefund->reviewed_by !== (int) $actor->id, 409,
                        'This refund is not eligible for independent manual reconciliation.');

                    $nextStatus = $manualResolution === 'confirm_succeeded' ? 'succeeded' : 'failed';
                    $lockedRefund->forceFill([
                        'status' => $nextStatus,
                        'provider_refund_source' => 'manual_reconciliation_confirmed',
                        'executed_at' => $nextStatus === 'succeeded' ? now() : $lockedRefund->executed_at,
                        'failure_code' => $nextStatus === 'failed' ? 'manual_reconciliation_confirmed_failed' : null,
                        'failure_message' => $nextStatus === 'failed' ? trim((string) $manualNote) : null,
                    ])->save();
                    if ($nextStatus === 'succeeded') {
                        $this->applyRefundEntitlementPolicy($lockedRefund, (bool) $lockedRefund->revoke_entitlement, $audit, $actor);
                    }
                    $audit->record($actor, 'finance.refund.manual_reconciliation_confirmed', RefundRequest::class, $lockedRefund->id,
                        ['status' => 'processing'], [
                            'status' => $nextStatus,
                            'provider_refund_id' => $providerRefundId,
                            'provider_status' => $providerData['status'] ?? null,
                            'evidence_reference' => $evidenceReference,
                            'note' => trim((string) $manualNote),
                        ], 'warning');
                }, 3);

                return response()->json([
                    'data' => $refund->fresh(),
                    'message' => $manualResolution === 'confirm_succeeded'
                        ? 'Refund was reconciled against provider identity and the documented administrative evidence.'
                        : 'Refund was marked failed using documented administrative evidence.',
                ], 200);
            }
            if (! in_array($providerStatus, ['refunded', 'processing'], true)) {
                return response()->json(['data' => $refund->fresh(), 'message' => 'SSLCOMMERZ has not returned a recognized authoritative refund status. No new refund was submitted.'], 409);
            }
            $nextStatus = $this->normalizeRefundStatus('sslcommerz', $providerStatus);
            if ($nextStatus !== 'processing') {
                DB::transaction(function () use ($refund, $providerRefundId, $nextStatus, $audit, $actor, $providerData): void {
                    $lockedRefund = RefundRequest::query()->with('payment')->lockForUpdate()->findOrFail($refund->id);
                    abort_unless($lockedRefund->provider_refund_id === $providerRefundId
                        && $lockedRefund->provider_refund_source === 'platform_initiated'
                        && $lockedRefund->payment?->provider_reference === $refund->payment?->provider_reference
                        && $lockedRefund->payment?->bank_tran_id === $refund->payment?->bank_tran_id, 409,
                        'Refund or payment identity changed while the provider request was in flight.');
                    $lockedRefund->forceFill([
                        'status' => $nextStatus,
                        'executed_at' => $nextStatus === 'succeeded' ? ($lockedRefund->executed_at ?? now()) : $lockedRefund->executed_at,
                    ])->save();
                    if ($nextStatus === 'succeeded') {
                        $this->applyRefundEntitlementPolicy($lockedRefund, (bool) $lockedRefund->revoke_entitlement, $audit, $actor);
                    }
                }, 3);

                if ($actor) {
                    $audit->record($actor, 'finance.refund.provider_status_reconciled', RefundRequest::class, $refund->id,
                        ['status' => 'processing'], ['status' => $nextStatus, 'provider_refund_id' => $providerRefundId]);
                }
                return response()->json(['data' => $refund->fresh(), 'message' => 'Reconciled existing SSLCOMMERZ refund status.'], $nextStatus === 'succeeded' ? 200 : 409);
            }

            if ($candidateRefundId !== '' && $refund->provider_refund_id === null) {
                try {
                    $this->bindProviderRefundReference($refund, $providerRefundId, $sandbox, $storeId, 'manual_reconciliation');
                } catch (\Illuminate\Database\QueryException) {
                    return response()->json(['data' => $refund->fresh(), 'message' => 'This provider refund reference is already associated with another local refund.'], 409);
                }
                if ($actor) {
                    $audit->record($actor, 'finance.refund.provider_amount_unresolved', RefundRequest::class, $refund->id,
                        null, ['provider_refund_id' => $providerRefundId, 'provider_status' => $providerStatus,
                            'reason' => 'sslcommerz_status_api_omits_refund_amount_and_currency'], 'warning');
                }
                return response()->json(['data' => $refund->fresh(), 'message' => 'Provider refund identity matches, but amount and currency are unavailable. The refund remains unresolved.'], 409);
            }
            return response()->json(['data' => $refund->fresh(), 'message' => 'SSLCOMMERZ confirms that this refund reference is processing.'], 202);
        }

        if (! $confirmResubmit || trim((string) $reconciliationNote) === '') {
            if ($actor) {
                $audit->record($actor, 'finance.refund.resubmission_blocked_uncertain', RefundRequest::class, $refund->id, ['status' => 'processing'], ['provider_refund_id' => null]);
            }

            return response()->json([
                'data' => $refund->fresh(),
                'message' => 'Previous refund submission outcome is uncertain. Obtain provider evidence, or perform an audited administrative reconciliation with a detailed note before any resubmission.',
            ], 409);
        }

        if ($actor) {
            $audit->record($actor, 'finance.refund.uncertain_submission_reconciled', RefundRequest::class, $refund->id,
                ['status' => 'processing'], ['decision' => 'resubmit_after_manual_reconciliation', 'note' => trim($reconciliationNote)], 'warning');
        }

        return null;
    }

    private function applyRefundEntitlementPolicy(RefundRequest $refund, bool $forceRevokeOnPartial, AdminAuditLogger $audit, $actor = null): void
    {
        if ($forceRevokeOnPartial && ! $refund->revoke_entitlement) {
            $refund->forceFill(['revoke_entitlement' => true])->save();
        }
        app(\App\Services\Finance\RefundEntitlementService::class)->sync($refund, $actor, $audit);
    }

    private function bindProviderRefundReference(RefundRequest $refund, string $providerRefundId, bool $sandbox, string $merchantId, string $source): RefundRequest
    {
        $gateway = 'sslcommerz';
        $environment = $sandbox ? 'sandbox' : 'production';
        $identity = $this->providerRefundIdentity($gateway, $environment, $merchantId, $providerRefundId);

        return DB::transaction(function () use ($refund, $providerRefundId, $gateway, $environment, $merchantId, $source, $identity): RefundRequest {
            $locked = RefundRequest::query()->lockForUpdate()->findOrFail($refund->id);
            abort_unless($locked->status === 'processing', 409, 'Only in-flight refunds can be reconciled.');
            abort_if($locked->provider_refund_id !== null && $locked->provider_refund_id !== $providerRefundId,
                409, 'A different provider refund reference is already bound to this local request.');
            abort_if(RefundRequest::query()->where('provider_refund_identity', $identity)->where('id', '!=', $locked->id)->exists(),
                409, 'This provider refund reference is already associated with another local request.');

            $locked->forceFill([
                'provider_refund_id' => $providerRefundId,
                'provider_refund_gateway' => $gateway,
                'provider_refund_environment' => $environment,
                'provider_merchant_id' => $merchantId,
                'provider_refund_identity' => $identity,
                'provider_refund_source' => $source,
                'failure_code' => 'provider_refund_evidence_incomplete',
                'failure_message' => 'SSLCOMMERZ refund status does not expose amount or currency; manual reconciliation is required.',
            ])->save();

            return $locked;
        }, 3);
    }

    private function providerRefundIdentity(string $gateway, string $environment, string $merchantId, string $providerRefundId): string
    {
        return hash('sha256', implode("\0", [strtolower($gateway), strtolower($environment), $merchantId, $providerRefundId]));
    }

    private function currencyMultiplier(string $currency): int
    {
        return in_array(strtoupper($currency), ['BIF', 'CLP', 'DJF', 'GNF', 'JPY', 'KMF', 'KRW', 'MGA', 'PYG', 'RWF', 'UGX', 'VND', 'VUV', 'XAF', 'XOF', 'XPF'], true) ? 1 : 100;
    }
}
