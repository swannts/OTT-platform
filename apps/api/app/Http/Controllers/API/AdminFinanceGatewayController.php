<?php

namespace App\Http\Controllers\API;

use App\Contracts\Services\AdminFinanceGatewayServiceInterface;
use App\Http\Controllers\Controller;
use App\Http\Requests\API\Finance\RiskReviewPaymentRequest;
use App\Http\Requests\API\Finance\UpdateSslcommerzSettingsRequest;
use App\Http\Requests\API\Finance\ViewFinancePaymentsRequest;
use App\Http\Requests\API\Finance\ViewFinanceReconciliationRequest;
use App\Models\VerifiedPayment;
use Illuminate\Http\JsonResponse;

final class AdminFinanceGatewayController extends Controller
{
    public function __construct(
        private readonly AdminFinanceGatewayServiceInterface $gateway,
    ) {}

    public function sslcommerzSettings(ViewFinancePaymentsRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->gateway->sslcommerzSettings()]);
    }

    public function updateSslcommerzSettings(UpdateSslcommerzSettingsRequest $request): JsonResponse
    {
        return response()->json([
            'data' => $this->gateway->updateSslcommerzSettings($request->user(), $request->validated()),
        ]);
    }

    public function riskReview(RiskReviewPaymentRequest $request, VerifiedPayment $payment): JsonResponse
    {
        return response()->json([
            'data' => $this->gateway->riskReview($request->user(), $payment, $request->validated()),
        ]);
    }

    public function recoverPayment(ViewFinanceReconciliationRequest $request, VerifiedPayment $payment): JsonResponse
    {
        return response()->json([
            'data' => $this->gateway->recoverPayment($request->user(), $payment),
        ]);
    }
}
