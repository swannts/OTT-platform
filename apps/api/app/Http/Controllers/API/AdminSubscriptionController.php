<?php

namespace App\Http\Controllers\API;

use App\Contracts\Services\AdminSubscriptionServiceInterface;
use App\Http\Controllers\Controller;
use App\Http\Requests\API\Subscriptions\ArchiveCouponRequest;
use App\Http\Requests\API\Subscriptions\ArchiveSubscriptionPlanRequest;
use App\Http\Requests\API\Subscriptions\CancelAtPeriodEndRequest;
use App\Http\Requests\API\Subscriptions\ListCouponsRequest;
use App\Http\Requests\API\Subscriptions\ListSubscribersRequest;
use App\Http\Requests\API\Subscriptions\ShowSubscriberDetailRequest;
use App\Http\Requests\API\Subscriptions\SimulateSubscriptionRequest;
use App\Http\Requests\API\Subscriptions\StoreCouponRequest;
use App\Http\Requests\API\Subscriptions\StoreSubscriptionPlanRequest;
use App\Http\Requests\API\Subscriptions\StoreTrialPolicyRequest;
use App\Http\Requests\API\Subscriptions\UpdateCouponRequest;
use App\Http\Requests\API\Subscriptions\UpdateSubscriptionPlanRequest;
use App\Http\Requests\API\Subscriptions\UpdateTrialPolicyRequest;
use App\Http\Requests\API\Subscriptions\ViewSubscriptionsRequest;
use Illuminate\Http\JsonResponse;
use Modules\Coupon\Models\Coupon;
use Modules\Subscriptions\Models\Plan;

final class AdminSubscriptionController extends Controller
{
    public function __construct(
        private readonly AdminSubscriptionServiceInterface $subscriptions,
    ) {}

    public function index(ViewSubscriptionsRequest $request): JsonResponse
    {
        return response()->json($this->subscriptions->listPlans([
            'search' => $request->filled('search') ? $request->input('search') : null,
            'status' => $request->input('status'),
            'per_page' => $request->integer('per_page', 25),
        ]));
    }

    public function store(StoreSubscriptionPlanRequest $request): JsonResponse
    {
        return response()->json([
            'data' => $this->subscriptions->createPlan($request->user(), $request->validated()),
        ], 201);
    }

    public function update(UpdateSubscriptionPlanRequest $request, Plan $plan): JsonResponse
    {
        return response()->json([
            'data' => $this->subscriptions->updatePlan($request->user(), $plan, $request->validated()),
        ]);
    }

    public function pricingOptions(ViewSubscriptionsRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->subscriptions->pricingOptions()]);
    }

    public function archive(ArchiveSubscriptionPlanRequest $request, Plan $plan): JsonResponse
    {
        return response()->json([
            'data' => $this->subscriptions->archivePlan($request->user(), $plan),
            'message' => 'Plan archived. Existing subscription snapshots are preserved.',
        ]);
    }

    public function subscribers(ListSubscribersRequest $request): JsonResponse
    {
        return response()->json($this->subscriptions->subscribers($request->validated()));
    }

    public function subscriberDetail(ShowSubscriberDetailRequest $request, int $subscription): JsonResponse
    {
        return response()->json(['data' => $this->subscriptions->subscriberDetail($subscription)]);
    }

    public function trialPolicies(ViewSubscriptionsRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->subscriptions->trialPolicies()]);
    }

    public function storeTrialPolicy(StoreTrialPolicyRequest $request): JsonResponse
    {
        return response()->json([
            'data' => $this->subscriptions->storeTrialPolicy($request->user(), $request->validated()),
        ], 201);
    }

    public function updateTrialPolicy(UpdateTrialPolicyRequest $request, int $policy): JsonResponse
    {
        return response()->json([
            'data' => $this->subscriptions->updateTrialPolicy($request->user(), $policy, $request->validated()),
        ]);
    }

    public function cancelAtPeriodEnd(CancelAtPeriodEndRequest $request, int $subscription): JsonResponse
    {
        $data = $request->validated();

        return response()->json(
            $this->subscriptions->cancelAtPeriodEnd($request->user(), $subscription, $data['reason'] ?? null)
        );
    }

    public function performance(ViewSubscriptionsRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->subscriptions->performance($request->user())]);
    }

    public function simulate(SimulateSubscriptionRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->subscriptions->simulate($request->validated())]);
    }

    public function coupons(ListCouponsRequest $request): JsonResponse
    {
        return response()->json($this->subscriptions->coupons([
            'search' => $request->filled('search') ? $request->input('search') : null,
            'status' => $request->input('status'),
            'per_page' => $request->integer('per_page', 25),
        ]));
    }

    public function storeCoupon(StoreCouponRequest $request): JsonResponse
    {
        return response()->json([
            'data' => $this->subscriptions->storeCoupon($request->user(), $request->validated()),
        ], 201);
    }

    public function updateCoupon(UpdateCouponRequest $request, Coupon $coupon): JsonResponse
    {
        return response()->json([
            'data' => $this->subscriptions->updateCoupon($request->user(), $coupon, $request->validated()),
        ]);
    }

    public function archiveCoupon(ArchiveCouponRequest $request, Coupon $coupon): JsonResponse
    {
        return response()->json([
            'data' => $this->subscriptions->archiveCoupon($request->user(), $coupon),
            'message' => 'Coupon deactivated; redemption history is retained.',
        ]);
    }
}
