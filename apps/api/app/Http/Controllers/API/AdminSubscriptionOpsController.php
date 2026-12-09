<?php

namespace App\Http\Controllers\API;

use App\Contracts\Services\AdminSubscriptionOpsServiceInterface;
use App\Http\Controllers\Controller;
use App\Http\Requests\API\Subscriptions\ExtendPpvRentalRequest;
use App\Http\Requests\API\Subscriptions\ListSubscriptionAdjustmentsRequest;
use App\Http\Requests\API\Subscriptions\PpvRevenueReportRequest;
use App\Http\Requests\API\Subscriptions\ReconcileSubscriptionEntitlementRequest;
use App\Http\Requests\API\Subscriptions\RequestSubscriptionAdjustmentRequest;
use App\Http\Requests\API\Subscriptions\ReviewSubscriptionAdjustmentRequest;
use App\Http\Requests\API\Subscriptions\RevokeSubscriptionAdjustmentRequest;
use App\Http\Requests\API\Subscriptions\SubmitSupportSurveyRequest;
use Illuminate\Http\JsonResponse;

final class AdminSubscriptionOpsController extends Controller
{
    public function __construct(
        private readonly AdminSubscriptionOpsServiceInterface $subscriptionOps,
    ) {}

    public function adjustments(ListSubscriptionAdjustmentsRequest $request): JsonResponse
    {
        return response()->json(
            $this->subscriptionOps->adjustments($request->filled('status') ? $request->string('status')->toString() : null)
        );
    }

    public function requestAdjustment(RequestSubscriptionAdjustmentRequest $request): JsonResponse
    {
        $result = $this->subscriptionOps->requestAdjustment($request->user(), $request->validated());

        return response()->json(['data' => $result['data']], $result['status_code']);
    }

    public function reviewAdjustment(ReviewSubscriptionAdjustmentRequest $request, string $adjustment): JsonResponse
    {
        return response()->json([
            'data' => $this->subscriptionOps->reviewAdjustment($request->user(), $adjustment, $request->validated()),
        ]);
    }

    public function revokeAdjustment(RevokeSubscriptionAdjustmentRequest $request, string $adjustment): JsonResponse
    {
        return response()->json([
            'data' => $this->subscriptionOps->revokeAdjustment($request->user(), $adjustment, (string) $request->validated('reason')),
        ]);
    }

    public function reconcileCustomer(ReconcileSubscriptionEntitlementRequest $request, int $customer): JsonResponse
    {
        return response()->json([
            'data' => $this->subscriptionOps->reconcileCustomer($request->user(), $customer),
        ]);
    }

    public function extendPpvRental(ExtendPpvRentalRequest $request, int $ppvId): JsonResponse
    {
        return response()->json([
            'data' => $this->subscriptionOps->extendPpvRental($request->user(), $ppvId, $request->validated()),
        ]);
    }

    public function ppvRevenueReport(PpvRevenueReportRequest $request): JsonResponse
    {
        return response()->json($this->subscriptionOps->ppvRevenueReport());
    }

    public function submitSupportSurvey(SubmitSupportSurveyRequest $request, int $ticket): JsonResponse
    {
        $this->subscriptionOps->submitSupportSurvey($request->user(), $ticket, $request->validated());

        return response()->json(['message' => 'Survey recorded.']);
    }
}
