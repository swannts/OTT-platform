<?php

namespace App\Services\Finance;

use App\Models\VerifiedPayment;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Modules\Subscriptions\Models\Subscription;

/** Reconstruct legacy periods only when persisted payment and subscription snapshots form a complete chain. */
final class SubscriptionEntitlementPeriodResolver
{
    /** @return object|null */
    public function resolve(VerifiedPayment $payment): ?object
    {
        $existing = DB::table('subscription_entitlement_periods')
            ->where('verified_payment_id', $payment->id)
            ->lockForUpdate()
            ->first();
        if ($existing) {
            return $existing;
        }

        if ($payment->purchase_type !== 'subscription'
            || $payment->fulfillment_type !== 'subscription'
            || ! $payment->fulfilled_at
            || ! $payment->fulfillment_id) {
            throw new SubscriptionEntitlementReconciliationRequired('Payment is missing authoritative subscription fulfillment provenance.');
        }

        $subscription = Subscription::query()->whereKey($payment->fulfillment_id)
            ->where('user_id', $payment->user_id)->lockForUpdate()->first();
        if (! $subscription || (bool) $subscription->is_trial
            || ! $subscription->start_date || ! $subscription->end_date
            || (int) $subscription->duration < 1
            || (int) $payment->purchase_id !== (int) $subscription->plan_id
            || ! in_array(strtolower((string) $subscription->type), ['day', 'week', 'month', 'year'], true)) {
            throw new SubscriptionEntitlementReconciliationRequired('The historical subscription snapshot cannot establish a paid entitlement period.');
        }

        if (DB::table('subscription_entitlement_periods')->where('subscription_id', $subscription->id)->exists()) {
            throw new SubscriptionEntitlementReconciliationRequired('This subscription has a partial entitlement ledger; manual reconciliation is required before changing access.');
        }

        $transactions = DB::table('subscriptions_transactions')
            ->where('subscriptions_id', $subscription->id)
            ->where('user_id', $payment->user_id)
            ->where('payment_status', 'paid')
            ->whereNull('deleted_at')
            ->orderBy('created_at')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
        if ($transactions->isEmpty()) {
            throw new SubscriptionEntitlementReconciliationRequired('No paid transaction history is available to reconstruct this entitlement.');
        }

        $periods = [];
        $previousEnd = null;
        $subscriptionStart = Carbon::parse((string) $subscription->start_date, 'UTC')->utc();
        $subscriptionEnd = Carbon::parse((string) $subscription->end_date, 'UTC')->utc();
        $targetFound = false;

        foreach ($transactions as $index => $transaction) {
            if (! $transaction->payment_type || ! $transaction->transaction_id) {
                throw new SubscriptionEntitlementReconciliationRequired('A historical transaction is missing its provider identity.');
            }

            $candidate = VerifiedPayment::query()
                ->where('gateway', (string) $transaction->payment_type)
                ->where('provider_reference', (string) $transaction->transaction_id)
                ->where('user_id', $payment->user_id)
                ->where('purchase_type', 'subscription')
                ->where('fulfillment_type', 'subscription')
                ->where('fulfillment_id', $subscription->id)
                ->where('purchase_id', $subscription->plan_id)
                ->whereNotNull('fulfilled_at')
                ->lockForUpdate()
                ->first();
            if (! $candidate || strtoupper((string) $candidate->currency) !== 'BDT'
                || ($transaction->currency_code && strtoupper((string) $transaction->currency_code) !== 'BDT')
                || ! $transaction->created_at
                || (int) $candidate->amount_minor !== (int) round((float) $transaction->amount * 100)) {
                throw new SubscriptionEntitlementReconciliationRequired('A paid transaction cannot be authoritatively matched to its collected payment.');
            }

            if (DB::table('refund_requests')->where('verified_payment_id', $candidate->id)
                ->where('status', 'succeeded')->exists()) {
                throw new SubscriptionEntitlementReconciliationRequired('A historical payment was already refunded before entitlement provenance was recorded.');
            }

            $paidAt = Carbon::parse((string) $transaction->created_at, 'UTC')->utc();
            if ($paidAt->lessThan($subscriptionStart)) {
                throw new SubscriptionEntitlementReconciliationRequired('Subscription transaction predates the stored entitlement snapshot.');
            }

            $start = $index === 0
                ? $subscriptionStart->copy()
                : ($previousEnd && $paidAt->lessThanOrEqualTo($previousEnd) ? $previousEnd->copy() : $paidAt->copy());
            $end = $this->expiration($start, strtolower((string) $subscription->type), (int) $subscription->duration);
            if ($paidAt->greaterThan($end)) {
                throw new SubscriptionEntitlementReconciliationRequired('A historical renewal falls outside the stored subscription term.');
            }

            $periods[] = [
                'payment' => $candidate,
                'start' => $start,
                'end' => $end,
            ];
            $targetFound = $targetFound || (int) $candidate->id === (int) $payment->id;
            $previousEnd = $end;
        }

        if (! $targetFound || ! $previousEnd || ! $previousEnd->equalTo($subscriptionEnd)) {
            throw new SubscriptionEntitlementReconciliationRequired('The complete historical payment chain does not match the stored subscription boundaries.');
        }

        foreach ($periods as $period) {
            $start = $period['start'];
            $end = $period['end'];
            DB::table('subscription_entitlement_periods')->insert([
                'verified_payment_id' => $period['payment']->id,
                'subscription_id' => $subscription->id,
                'user_id' => $payment->user_id,
                'duration_seconds' => max(0, $end->getTimestamp() - $start->getTimestamp()),
                'period_start_at' => $start->toDateTimeString(),
                'period_end_at' => $end->toDateTimeString(),
                'created_at' => now('UTC'),
                'updated_at' => now('UTC'),
            ]);
        }

        return DB::table('subscription_entitlement_periods')
            ->where('verified_payment_id', $payment->id)
            ->lockForUpdate()
            ->first();
    }

    private function expiration(Carbon $start, string $unit, int $duration): Carbon
    {
        return match ($unit) {
            'week' => $start->copy()->addWeeks($duration),
            'month' => $start->copy()->addMonths($duration),
            'year' => $start->copy()->addYears($duration),
            default => $start->copy()->addDays($duration),
        };
    }
}
