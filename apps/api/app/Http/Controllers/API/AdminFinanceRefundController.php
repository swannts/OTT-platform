<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\RefundRequest;
use App\Models\VerifiedPayment;
use App\Services\Payments\SslcommerzService;
use App\Services\Payments\SslcommerzValidationService;
use App\Support\Rbac\AdminAuditLogger;
use App\Support\Rbac\ExplicitPermission;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Stripe\StripeClient;

class AdminFinanceRefundController extends Controller
{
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


    private function normalizeRefundStatus(string $gateway, string $providerStatus): string
    {
        $status = strtolower($providerStatus);
        if (in_array($status, ['succeeded', 'processed', 'success', 'refunded'], true)) return 'succeeded';
        if (in_array($status, ['failed', 'cancelled', 'canceled', 'rejected'], true)) return 'failed';
        return 'processing';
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

}
