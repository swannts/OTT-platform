<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Http\Requests\API\Webhooks\SslcommerzCallbackRequest;
use App\Models\VerifiedPayment;
use App\Services\Payments\ProviderWebhookService;
use App\Services\Payments\SslcommerzValidationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Log;

class SslcommerzCallbackController extends Controller
{
    public function __construct(
        private readonly SslcommerzValidationService $validator,
        private readonly ProviderWebhookService $webhooks,
    ) {}

    public function success(SslcommerzCallbackRequest $request): RedirectResponse
    {
        $tranId = trim((string) $request->input('tran_id', ''));
        $valId = trim((string) $request->input('val_id', ''));

        if ($tranId === '' || $valId === '') {
            return $this->frontendRedirect('failed', $tranId, 'Missing SSLCOMMERZ transaction validation parameters.');
        }

        try {
            $result = $this->validator->validateAndFulfill($tranId, $valId);
            $redirectStatus = match ($result['status']) {
                'fulfilled' => 'success',
                'risk_held' => 'pending',
                default => $result['status'],
            };

            return $this->frontendRedirect($redirectStatus, $tranId, $result['message'] ?? null);
        } catch (\Throwable $exception) {
            Log::warning('SSLCOMMERZ success callback validation deferred to pending.', [
                'tran_id' => $tranId,
                'exception' => $exception::class,
            ]);

            return $this->frontendRedirect('pending', $tranId, 'Payment verification is pending.');
        }
    }

    public function fail(SslcommerzCallbackRequest $request): RedirectResponse
    {
        $tranId = trim((string) $request->input('tran_id', ''));
        $status = $tranId !== ''
            ? $this->validator->verifyAndMarkFailureOrCancel($tranId, 'failed', (string) $request->input('error', 'Payment failed at gateway.'))
            : 'failed';

        $redirectStatus = $status === 'fulfilled' ? 'success' : ($status === 'risk_held' ? 'pending' : $status);

        return $this->frontendRedirect($redirectStatus, $tranId);
    }

    public function cancel(SslcommerzCallbackRequest $request): RedirectResponse
    {
        $tranId = trim((string) $request->input('tran_id', ''));
        $status = $tranId !== ''
            ? $this->validator->verifyAndMarkFailureOrCancel($tranId, 'cancelled', 'Payment was cancelled by customer.')
            : 'cancelled';

        $redirectStatus = $status === 'fulfilled' ? 'success' : ($status === 'risk_held' ? 'pending' : $status);

        return $this->frontendRedirect($redirectStatus, $tranId);
    }

    public function ipn(SslcommerzCallbackRequest $request): JsonResponse
    {
        $tranId = trim((string) $request->input('tran_id', ''));
        $valId = trim((string) $request->input('val_id', ''));
        $reportedStatus = strtoupper(trim((string) $request->input('status', '')));

        if ($tranId === '') {
            return response()->json(['message' => 'Missing tran_id.'], 422);
        }

        $eventId = $valId !== '' ? "sslcommerz:{$tranId}:{$valId}" : "sslcommerz:{$tranId}:{$reportedStatus}";
        $rawPayload = json_encode($request->all(), JSON_UNESCAPED_SLASHES) ?: '{}';

        if (! $this->webhooks->beginEvent('sslcommerz', $eventId, $reportedStatus ?: 'IPN', $tranId, $rawPayload)) {
            return response()->json(['received' => true, 'duplicate' => true]);
        }

        try {
            if (in_array($reportedStatus, ['FAILED', 'CANCELLED'], true)) {
                $verifiedStatus = $this->validator->verifyAndMarkFailureOrCancel(
                    $tranId,
                    strtolower($reportedStatus),
                    (string) $request->input('error', $reportedStatus)
                );

                if (in_array($verifiedStatus, ['fulfilled', 'risk_held', 'failed', 'cancelled'], true)) {
                    $this->webhooks->finishEvent('sslcommerz', $eventId, 'processed');

                    return response()->json(['received' => true, 'status' => $verifiedStatus]);
                }

                $this->webhooks->finishEvent('sslcommerz', $eventId, 'failed', 'unverified_callback');

                return response()->json(['message' => 'Provider could not confirm reported callback state.'], 503);
            }

            if ($valId === '') {
                $this->webhooks->finishEvent('sslcommerz', $eventId, 'failed', 'missing_val_id');

                return response()->json(['message' => 'Missing val_id for SSLCOMMERZ IPN.'], 422);
            }

            $result = $this->validator->validateAndFulfill($tranId, $valId);
            $this->webhooks->finishEvent('sslcommerz', $eventId, 'processed');

            return response()->json(['received' => true, 'status' => $result['status']]);
        } catch (\Throwable $exception) {
            Log::error('SSLCOMMERZ IPN processing failed.', [
                'tran_id' => $tranId,
                'exception' => $exception::class,
            ]);
            $this->webhooks->finishEvent('sslcommerz', $eventId, 'failed', $exception::class);

            return response()->json(['message' => 'SSLCOMMERZ IPN processing failed.'], 500);
        }
    }

    public function transactionStatus(SslcommerzCallbackRequest $request, string $tranId): JsonResponse
    {
        $payment = VerifiedPayment::query()
            ->where('gateway', 'sslcommerz')
            ->where('provider_reference', $tranId)
            ->where('user_id', $request->user()->getKey())
            ->firstOrFail();

        $metaStatus = (string) ($payment->gateway_metadata['status'] ?? 'pending');
        if ($payment->fulfilled_at === null && in_array($metaStatus, ['initiated', 'pending', 'pending_verification'], true)) {
            try {
                $result = $this->validator->validateAndFulfill($tranId, $payment->val_id);
                $payment = $result['payment'];
                $metaStatus = $result['status'];
            } catch (\Throwable) {
            }
        }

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
                'status' => $payment->fulfilled_at !== null ? 'paid' : $metaStatus,
            ],
        ]);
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
