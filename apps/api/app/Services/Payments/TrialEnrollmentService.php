<?php

namespace App\Services\Payments;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Subscriptions\Models\Plan;
use Stripe\StripeClient;

final class TrialEnrollmentService
{
    public function create(User $user, Plan $plan): array
    {
        $secret = trim((string) (config('services.stripe.secret') ?: GetpaymentMethod('stripe_secretkey')));
        abort_if($secret === '', 503, 'Stripe trial enrollment is unavailable.');
        $stripe = new StripeClient($secret);

        $mapping = DB::table('trial_stripe_customers')->where('user_id', $user->id)->first();
        if (! $mapping) {
            $customer = $stripe->customers->create([
                'email' => $user->email,
                'metadata' => ['user_id' => (string) $user->id],
            ], ['idempotency_key' => 'trial-customer-user-'.$user->id]);
            DB::table('trial_stripe_customers')->insertOrIgnore([
                'user_id' => $user->id, 'stripe_customer_id' => $customer->id,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $mapping = DB::table('trial_stripe_customers')->where('user_id', $user->id)->first();
        }
        abort_unless($mapping, 503, 'Stripe customer mapping is unavailable.');
        $customerId = $mapping->stripe_customer_id;
        $customer = $stripe->customers->retrieve($customerId);
        abort_if(($customer->deleted ?? false) || (string) ($customer->metadata['user_id'] ?? '') !== (string) $user->id,
            409, 'Stripe customer ownership could not be verified.');

        $enrollmentId = (string) Str::uuid();
        $intent = $stripe->setupIntents->create([
            'customer' => $customerId,
            'usage' => 'off_session',
            'automatic_payment_methods' => ['enabled' => true],
            'metadata' => [
                'user_id' => (string) $user->id,
                'plan_id' => (string) $plan->id,
                'enrollment_id' => $enrollmentId,
            ],
        ], ['idempotency_key' => 'trial-enrollment-'.$enrollmentId]);
        DB::table('trial_enrollments')->insert([
            'id' => $enrollmentId, 'user_id' => $user->id, 'plan_id' => $plan->id,
            'stripe_customer_id' => $customerId, 'setup_intent_id' => $intent->id,
            'expires_at' => now()->addDay(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        return ['enrollment_id' => $enrollmentId, 'setup_intent_id' => $intent->id,
            'client_secret' => $intent->client_secret, 'publishable_key' => GetpaymentMethod('stripe_publickey')];
    }

    public function verify(?string $setupIntentId, User $user, Plan $plan): ?string
    {
        $id = trim((string) $setupIntentId);
        if (! str_starts_with($id, 'seti_')) {
            return null;
        }
        $enrollment = DB::table('trial_enrollments')->where('setup_intent_id', $id)
            ->where('user_id', $user->id)->where('plan_id', $plan->id)
            ->whereNull('subscription_id')->where('expires_at', '>', now())->first();
        if (! $enrollment) {
            return null;
        }
        $mapping = DB::table('trial_stripe_customers')->where('user_id', $user->id)
            ->where('stripe_customer_id', $enrollment->stripe_customer_id)->first();
        if (! $mapping) {
            return null;
        }
        $secret = trim((string) (config('services.stripe.secret') ?: GetpaymentMethod('stripe_secretkey')));
        if ($secret === '') {
            return null;
        }
        try {
            $stripe = new StripeClient($secret);
            $customer = $stripe->customers->retrieve($enrollment->stripe_customer_id);
            $intent = $stripe->setupIntents->retrieve($id);
            $method = ! empty($intent->payment_method) ? $stripe->paymentMethods->retrieve($intent->payment_method) : null;
            if (($customer->deleted ?? false) || (string) ($customer->metadata['user_id'] ?? '') !== (string) $user->id
                || (string) ($intent->customer ?? '') !== $enrollment->stripe_customer_id
                || (string) ($method->customer ?? '') !== $enrollment->stripe_customer_id
                || (string) ($intent->metadata['user_id'] ?? '') !== (string) $user->id
                || (string) ($intent->metadata['plan_id'] ?? '') !== (string) $plan->id
                || (string) ($intent->metadata['enrollment_id'] ?? '') !== $enrollment->id
                || ($intent->status ?? '') !== 'succeeded') {
                return null;
            }
            return $enrollment->id;
        } catch (\Throwable) {
            return null;
        }
    }
}
