<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\VerifiedPayment;
use App\Services\Payments\CouponReservationService;
use App\Services\Payments\PaymentFulfillmentService;
use App\Services\Payments\ProviderWebhookService;
use App\Services\Payments\SslcommerzService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class SslcommerzCallbackController extends Controller
{
    public function __construct(
        private readonly SslcommerzService $sslcommerz,
        private readonly PaymentFulfillmentService $fulfillment,
        private readonly ProviderWebhookService $webhooks,
        private readonly CouponReservationService $couponReservations,
    ) {}

    public function success(Request $request): RedirectResponse
    {
        $tranId = trim((string) $request->input('tran_id', ''));
        $valId = trim((string) $request->input('val_id', ''));

        if ($tranId === '' || $valId === '') {
            return $this->frontendRedirect('failed', $tranId, 'Missing SSLCOMMERZ transaction validation parameters.');
        }

        try {
            $result = $this->validateAndFulfill($tranId, $valId);

            return $this->frontendRedirect($result['status'], $tranId, $result['message'] ?? null);
        } catch (\Throwable $exception) {
            Log::warning('SSLCOMMERZ success callback validation failed.', [
                'tran_id' => $tranId,
                'exception' => $exception::class,
            ]);

            return $this->frontendRedirect('pending', $tranId, 'Payment verification is pending.');
        }
    }

    public function fail(Request $request): RedirectResponse
    {
        $tranId = trim((string) $request->input('tran_id', ''));
        $this->markCancelledOrFailed($tranId, 'failed', (string) $request->input('error', 'Payment failed at gateway.'));

        return $this->frontendRedirect('failed', $tranId);
    }

    public function cancel(Request $request): RedirectResponse
    {
        $tranId = trim((string) $request->input('tran_id', ''));
        $this->markCancelledOrFailed($tranId, 'cancelled', 'Payment was cancelled by customer.');

        return $this->frontendRedirect('cancelled', $tranId);
    }

    public function ipn(Request $request): JsonResponse
    {
        $tranId = trim((string) $request->input('tran_id', ''));
        $valId = trim((string) $request->input('val_id', ''));
        $status = strtoupper(trim((string) $request->input('status', '')));

        if ($tranId === '') {
            return response()->json(['message' => 'Missing tran_id.'], 422);
        }

        $eventId = $valId !== '' ? "sslcommerz:{$tranId}:{$valId}" : "sslcommerz:{$tranId}:{$status}";
        $rawPayload = json_encode($request->all(), JSON_UNESCAPED_SLASHES) ?: '{}';

        if (! $this->webhooks->beginEvent('sslcommerz', $eventId, $status ?: 'IPN', $tranId, $rawPayload)) {
            return response()->json(['received' => true, 'duplicate' => true]);
        }

        try {
            if (in_array($status, ['FAILED', 'CANCELLED'], true)) {
                $this->markCancelledOrFailed($tranId, strtolower($status), (string) $request->input('error', $status));
                $this->webhooks->finishEvent('sslcommerz', $eventId, 'processed');

                return response()->json(['received' => true, 'status' => strtolower($status)]);
            }

            if ($valId === '') {
                $this->webhooks->finishEvent('sslcommerz', $eventId, 'failed', 'missing_val_id');

                return response()->json(['message' => 'Missing val_id for SSLCOMMERZ IPN.'], 422);
            }

            $result = $this->validateAndFulfill($tranId, $valId);
            $this->webhooks->finishEvent('sslcommerz', $eventId, 'processed');

            return response()->json(['received' => true] + $result);
        } catch (\Throwable $exception) {
            Log::error('SSLCOMMERZ IPN processing failed.', [
                'tran_id' => $tranId,
                'exception' => $exception::class,
            ]);
            $this->webhooks->finishEvent('sslcommerz', $eventId, 'failed', $exception::class);

            return response()->json(['message' => 'SSLCOMMERZ IPN processing failed.'], 500);
        }
    }

    public function transactionStatus(Request $request, string $tranId): JsonResponse
    {
        $payment = VerifiedPayment::query()
            ->where('gateway', 'sslcommerz')
            ->where('provider_reference', $tranId)
            ->where('user_id', $request->user()->getKey())
            ->firstOrFail();

        return response()->json([
            'data' => [
                'tran_id' => $payment->provider_reference,
                'purchase_type' => $payment->purchase_type,
                'purchase_id' => $payment->purchase_id,
                'amount_minor' => (int) $payment->amount_minor,
                'currency' => strtoupper((string) $payment->currency),
                'fulfilled' => $payment->fulfilled_at !== null,
                'fulfilled_at' => $payment->fulfilled_at?->toIso8601String(),
                'risk_level' => $payment->risk_level,
                'bank_tran_id' => $payment->bank_tran_id,
                'status' => $payment->fulfilled_at !== null
                    ? 'paid'
                    : ($payment->gateway_metadata['status'] ?? 'pending'),
            ],
        ]);
    }

    /**
     * @return array{status: string, message?: string}
     */
    private function validateAndFulfill(string $tranId, string $valId): array
    {
        $validation = $this->sslcommerz->validateTransaction($valId);
        $validStatus = strtoupper((string) ($validation['status'] ?? ''));
        $validatedTranId = trim((string) ($validation['tran_id'] ?? ''));
        $currency = strtoupper(trim((string) ($validation['currency_type'] ?? $validation['currency'] ?? 'BDT')));
        $amountFloat = (float) ($validation['currency_amount'] ?? $validation['amount'] ?? 0);
        $amountMinor = (int) round($amountFloat * 100);
        $riskLevel = isset($validation['risk_level']) ? (int) $validation['risk_level'] : 0;
        $bankTranId = trim((string) ($validation['bank_tran_id'] ?? ''));

        if (! in_array($validStatus, ['VALID', 'VALIDATED'], true) || $validatedTranId !== $tranId) {
            throw new RuntimeException('SSLCOMMERZ validation did not confirm a valid matching transaction.');
        }

        $payment = DB::transaction(function () use ($tranId, $valId, $bankTranId, $riskLevel, $validation, $amountMinor, $currency): VerifiedPayment {
            $locked = VerifiedPayment::query()
                ->where('gateway', 'sslcommerz')
                ->where('provider_reference', $tranId)
                ->lockForUpdate()
                ->firstOrFail();

            if ((int) $locked->amount_minor !== $amountMinor || strtoupper((string) $locked->currency) !== $currency) {
                throw new RuntimeException('SSLCOMMERZ validated amount or currency does not match server record.');
            }

            $locked->forceFill([
                'val_id' => $valId,
                'bank_tran_id' => $bankTranId !== '' ? $bankTranId : $locked->bank_tran_id,
                'risk_level' => $riskLevel,
                'card_type' => isset($validation['card_type']) ? substr((string) $validation['card_type'], 0, 64) : $locked->card_type,
                'gateway_metadata' => array_merge($locked->gateway_metadata ?? [], [
                    'validated_status' => $validation['status'] ?? null,
                    'risk_title' => $validation['risk_title'] ?? null,
                    'tran_date' => $validation['tran_date'] ?? null,
                ]),
            ])->save();

            return $locked;
        }, 3);

        if ($riskLevel >= 1) {
            return [
                'status' => 'pending',
                'message' => 'Payment is held for risk verification before activation.',
            ];
        }

        $meta = $payment->gateway_metadata ?? [];
        $this->fulfillment->fulfillVerifiedPayment(
            'sslcommerz',
            $tranId,
            (int) $payment->user_id,
            (string) $payment->purchase_type,
            (int) $payment->purchase_id,
            (int) $payment->amount_minor,
            strtoupper((string) $payment->currency),
            ! empty($meta['promotion_id']) ? (int) $meta['promotion_id'] : null,
            (string) ($meta['content_type'] ?? ''),
            ! empty($meta['coupon_reservation']) ? (string) $meta['coupon_reservation'] : null
        );

        return ['status' => 'success'];
    }

    private function markCancelledOrFailed(string $tranId, string $status, string $reason): void
    {
        if ($tranId === '') {
            return;
        }

        $reservationToken = null;
        DB::transaction(function () use ($tranId, $status, $reason, &$reservationToken): void {
            $locked = VerifiedPayment::query()
                ->where('gateway', 'sslcommerz')
                ->where('provider_reference', $tranId)
                ->lockForUpdate()
                ->first();

            if (! $locked || $locked->fulfilled_at !== null) {
                return;
            }

            $meta = $locked->gateway_metadata ?? [];
            $reservationToken = $meta['coupon_reservation'] ?? null;
            $locked->forceFill([
                'gateway_metadata' => array_merge($meta, [
                    'status' => $status,
                    'failure_reason' => substr($reason, 0, 500),
                ]),
            ])->save();
        }, 3);

        if (is_string($reservationToken) && $reservationToken !== '') {
            $this->couponReservations->release($reservationToken);
        }
    }

    private function frontendRedirect(string $status, string $tranId, ?string $message = null): RedirectResponse
    {
        $frontendUrl = rtrim((string) config('services.frontend_url', env('FRONTEND_URL', env('APP_URL'))), '/');
        $query = http_build_query(array_filter([
            'gateway' => 'sslcommerz',
            'status' => $status,
            'tran_id' => $tranId !== '' ? $tranId : null,
            'message' => $message,
        ]));

        return redirect()->away("{$frontendUrl}/payment-success?{$query}");
    }
}
