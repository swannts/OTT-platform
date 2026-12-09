<?php

namespace App\Services\Finance;

use App\Models\RefundRequest;
use App\Models\VerifiedPayment;
use App\Support\Rbac\AdminAuditLogger;
use App\Models\User;
use App\Services\Subscriptions\SubscriptionEntitlementLifecycleService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Modules\Frontend\Models\PayPerView;
use Modules\Subscriptions\Models\Subscription;

class RefundEntitlementService
{
    public function __construct(private readonly SubscriptionEntitlementPeriodResolver $periodResolver) {}

    /** Call inside the transaction that records the provider-confirmed succeeded status. */
    public function sync(RefundRequest $refund, ?User $actor = null, ?AdminAuditLogger $audit = null): void
    {
        $payment = VerifiedPayment::query()->lockForUpdate()->find($refund->verified_payment_id);
        if (! $payment) {
            return;
        }

        $totalRefundedMinor = (int) RefundRequest::query()
            ->where('verified_payment_id', $payment->id)
            ->where('status', 'succeeded')
            ->sum('amount_minor');
        $fullRefund = $totalRefundedMinor >= (int) $payment->amount_minor;
        $entitlementRevoked = $payment->fulfilled_at && ($fullRefund || (bool) $refund->revoke_entitlement);
        $meta = is_array($payment->gateway_metadata) ? $payment->gateway_metadata : [];
        $alreadySyncedMinor = (int) ($meta['refunded_minor'] ?? $meta['partial_refunded_minor'] ?? 0);
        if (! empty($meta['refund_entitlement_synced_at']) && $alreadySyncedMinor >= $totalRefundedMinor) {
            return;
        }
        $syncedAt = now()->toIso8601String();

        if ($payment->fulfilled_at && ($fullRefund || (bool) $refund->revoke_entitlement)) {
            $this->revoke($payment, $refund);
            $action = 'finance.refund.entitlement_revoked';
        } else {
            $action = $payment->fulfilled_at
                ? 'finance.refund.partial_entitlement_preserved'
                : 'finance.refund.unfulfilled_payment_refunded';
        }

        $refundMeta = [
            'status' => $fullRefund ? 'refunded' : ($meta['status'] ?? ($payment->fulfilled_at ? 'fulfilled' : 'risk_rejected')),
            'refund_entitlement_synced_at' => $syncedAt,
        ];
        if ($entitlementRevoked) {
            $refundMeta['entitlement_revoked_at'] = $syncedAt;
        }
        if ($fullRefund) {
            $refundMeta['refunded_minor'] = $totalRefundedMinor;
        } else {
            $refundMeta['partial_refunded_minor'] = $totalRefundedMinor;
        }
        $payment->forceFill(['gateway_metadata' => array_merge($meta, $refundMeta)])->save();

        if ($actor && $audit) {
            $audit->record($actor, $action, VerifiedPayment::class, $payment->id, null, [
                'refund_id' => $refund->id,
                'total_refunded_minor' => $totalRefundedMinor,
                'payment_amount_minor' => (int) $payment->amount_minor,
                'full_refund' => $fullRefund,
            ]);
        }
    }

    private function revoke(VerifiedPayment $payment, RefundRequest $refund): void
    {
        if (! $payment->fulfillment_id) {
            return;
        }

        if ($payment->fulfillment_type === 'subscription') {
            // The customer lock serializes this reflow with purchases and other refunds.
            DB::table('users')->where('id', $payment->user_id)->lockForUpdate()->first();
            $period = $this->periodResolver->resolve($payment);
            if (! $period) {
                throw new SubscriptionEntitlementReconciliationRequired('The refund has no resolvable subscription entitlement period.');
            }
            if ($period->refunded_at !== null) {
                return;
            }

            $subscription = Subscription::query()->lockForUpdate()->find($period->subscription_id);
            if (! $subscription) {
                throw new SubscriptionEntitlementReconciliationRequired('The associated subscription record is unavailable.');
            }

            $periods = DB::table('subscription_entitlement_periods')
                ->where('subscription_id', $subscription->id)
                ->whereNull('refunded_at')
                ->orderBy('period_start_at')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();
            $now = now('UTC');
            $periodStart = Carbon::parse((string) $period->period_start_at, 'UTC')->utc();
            $periodEnd = Carbon::parse((string) $period->period_end_at, 'UTC')->utc();
            $remainingPeriodSeconds = max(0, $periodEnd->getTimestamp() - max($now->getTimestamp(), $periodStart->getTimestamp()));

            DB::table('subscription_entitlement_periods')->where('id', $period->id)->update([
                'refund_request_id' => $refund->id,
                'refunded_at' => $now,
                'updated_at' => $now,
            ]);

            // Keep subsequent paid periods contiguous after removing only the unused portion
            // of this purchase. Reflow makes later refunds use current, not stale, boundaries.
            if ($remainingPeriodSeconds > 0) {
                foreach ($periods as $laterPeriod) {
                    if ((int) $laterPeriod->id === (int) $period->id
                        || Carbon::parse((string) $laterPeriod->period_start_at, 'UTC')->lt($periodEnd)) {
                        continue;
                    }

                    $laterStart = Carbon::parse((string) $laterPeriod->period_start_at, 'UTC')->utc()->subSeconds($remainingPeriodSeconds);
                    $laterEnd = Carbon::parse((string) $laterPeriod->period_end_at, 'UTC')->utc()->subSeconds($remainingPeriodSeconds);
                    DB::table('subscription_entitlement_periods')->where('id', $laterPeriod->id)->update([
                        'period_start_at' => $laterStart->toDateTimeString(),
                        'period_end_at' => $laterEnd->toDateTimeString(),
                        'updated_at' => $now,
                    ]);
                }

                app(SubscriptionEntitlementLifecycleService::class)->rescheduleGovernedGrantsBackward(
                    (int) $payment->user_id,
                    $periodEnd,
                    $remainingPeriodSeconds,
                    $now
                );
            }

            if ($subscription->status === 'active' && $subscription->end_date) {
                $currentEnd = Carbon::parse((string) $subscription->end_date, 'UTC')->utc();
                if ($currentEnd->lessThan($periodEnd)) {
                    throw new SubscriptionEntitlementReconciliationRequired('The active subscription end does not cover the refunded entitlement period.');
                }
                if ($currentEnd->greaterThan($now)) {
                    $adjustedEnd = $currentEnd->copy()->subSeconds($remainingPeriodSeconds);
                    $subscription->forceFill([
                        'end_date' => $adjustedEnd->toDateTimeString(),
                        'status' => $adjustedEnd->greaterThan($now) ? 'active' : 'inactive',
                    ])->save();
                }
            }

            $hasActiveSubscription = Subscription::query()->where('user_id', $payment->user_id)
                ->where('status', 'active')->where(function ($query): void {
                    $query->whereNull('end_date')->orWhere('end_date', '>', now('UTC'));
                })->exists();
            User::query()->whereKey($payment->user_id)->update(['is_subscribe' => $hasActiveSubscription ? 1 : 0]);

            $userId = (int) $payment->user_id;
            DB::afterCommit(static fn () => \App\Services\Cache\SubscriptionEntitlementCache::invalidateFor($userId));

        } elseif ($payment->fulfillment_type === 'pay_per_view') {
            PayPerView::query()->whereKey($payment->fulfillment_id)->update(['view_expiry_date' => now()]);
        }
    }
}
