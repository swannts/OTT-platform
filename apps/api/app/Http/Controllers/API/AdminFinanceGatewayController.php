<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\VerifiedPayment;
use App\Services\Finance\PaymentReconciliationService;
use App\Services\Payments\SslcommerzService;
use App\Support\Rbac\AdminAuditLogger;
use App\Support\Rbac\ExplicitPermission;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class AdminFinanceGatewayController extends Controller
{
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


    private function fetchProviderPayment(VerifiedPayment $payment): array
    {
        return app(PaymentReconciliationService::class)->fetchProviderPayment($payment);
    }

    private function providerPaymentSucceeded(string $gateway, string $status): bool
    {
        return app(PaymentReconciliationService::class)->providerPaymentSucceeded($gateway, $status);
    }

}
