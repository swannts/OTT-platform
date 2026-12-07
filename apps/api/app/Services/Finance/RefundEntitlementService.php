<?php

namespace App\Services\Finance;

use App\Models\RefundRequest;
use App\Models\VerifiedPayment;
use App\Support\Rbac\AdminAuditLogger;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Modules\Frontend\Models\PayPerView;
use Modules\Subscriptions\Models\Subscription;

class RefundEntitlementService
{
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
            $period = DB::table('subscription_entitlement_periods')
                ->where('verified_payment_id', $payment->id)->lockForUpdate()->first();
            if ($period) {
                if ($period->refunded_at !== null) {
                    return;
                }

                $subscription = Subscription::query()->lockForUpdate()->find($period->subscription_id);
                if (! $subscription) {
                    return;
                }

                DB::table('users')->where('id', $period->user_id)->lockForUpdate()->first();
                $currentEnd = Carbon::parse((string) $subscription->end_date, 'UTC')->utc();
                $periodStart = Carbon::parse((string) $period->period_start_at, 'UTC')->utc();
                $periodEnd = Carbon::parse((string) $period->period_end_at, 'UTC')->utc();
                $remainingPeriodSeconds = max(0, $periodEnd->getTimestamp() - max(now('UTC')->getTimestamp(), $periodStart->getTimestamp()));
                $adjustedEnd = $currentEnd->subSeconds($remainingPeriodSeconds);
                DB::table('subscription_entitlement_periods')->where('id', $period->id)->update([
                    'refund_request_id' => $refund->id,
                    'refunded_at' => now('UTC'),
                    'updated_at' => now('UTC'),
                ]);
                $subscription->forceFill([
                    'end_date' => $adjustedEnd->toDateTimeString(),
                    'status' => $adjustedEnd->isFuture() ? 'active' : 'inactive',
                ])->save();

                $hasActiveSubscription = Subscription::query()->where('user_id', $period->user_id)
                    ->where('status', 'active')->where(function ($query): void {
                        $query->whereNull('end_date')->orWhere('end_date', '>', now('UTC'));
                    })->exists();
                User::query()->whereKey($period->user_id)->update(['is_subscribe' => $hasActiveSubscription ? 1 : 0]);

                return;
            }

            // Historical fulfillments have no per-payment duration provenance; retain legacy full revoke behavior.
            Subscription::query()->whereKey($payment->fulfillment_id)->where('status', 'active')
                ->update(['status' => 'cancelled', 'end_date' => now()]);
            $hasOtherActive = Subscription::query()->where('user_id', $payment->user_id)
                ->where('status', 'active')->where('end_date', '>', now())->exists();
            if (! $hasOtherActive) {
                User::query()->whereKey($payment->user_id)->update(['is_subscribe' => 0]);
            }
        } elseif ($payment->fulfillment_type === 'pay_per_view') {
            PayPerView::query()->whereKey($payment->fulfillment_id)->update(['view_expiry_date' => now()]);
        }
    }
}
