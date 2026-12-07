<?php

namespace App\Services\Payments;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Subscriptions\Models\Plan;
use Modules\Subscriptions\Models\Subscription;

class TrialEligibilityService
{
    /**
     * Evaluate whether a user is eligible for a trial on the given plan.
     *
     * @return array{
     *     eligible: bool,
     *     trial_days: int,
     *     requires_payment_method: bool,
     *     reason: ?string,
     *     policy_id: ?int
     * }
     */
    public function evaluate(User $user, Plan $plan, ?string $countryCode = null, bool $hasPaymentMethod = false): array
    {
        $policy = null;
        if (Schema::hasTable('trial_policies')) {
            $policy = DB::table('trial_policies')
                ->where('is_active', true)
                ->where(function ($query) use ($plan): void {
                    $query->where('plan_id', $plan->id)
                        ->orWhereNull('plan_id');
                })
                ->orderByRaw('CASE WHEN plan_id IS NOT NULL THEN 0 ELSE 1 END')
                ->orderByDesc('id')
                ->first();
        }

        $trialDays = $policy !== null
            ? (int) $policy->trial_days
            : (int) ($plan->trial_days ?? 0);
        $rule = $policy !== null
            ? (string) ($policy->eligibility_rule ?? 'new_subscribers')
            : 'new_subscribers';
        $requiresPaymentMethod = $policy !== null && (bool) ($policy->requires_payment_method ?? false);
        $policyId = $policy !== null ? (int) $policy->id : null;

        if ($trialDays <= 0) {
            return [
                'eligible' => false,
                'trial_days' => 0,
                'requires_payment_method' => $requiresPaymentMethod,
                'reason' => 'This plan does not include a free trial.',
                'policy_id' => $policyId,
            ];
        }

        if ($policy !== null && ! empty($policy->allowed_country_codes)) {
            $allowedCountries = json_decode((string) $policy->allowed_country_codes, true);
            $normalizedCountry = strtoupper(trim((string) $countryCode));
            if (! is_array($allowedCountries) || $allowedCountries === []) {
                return [
                    'eligible' => false, 'trial_days' => $trialDays,
                    'requires_payment_method' => $requiresPaymentMethod,
                    'reason' => 'This trial offer has no valid eligible territories.', 'policy_id' => $policyId,
                ];
            }
            if (is_array($allowedCountries) && $allowedCountries !== []) {
                $allowedUpper = array_map(static fn ($c): string => strtoupper(trim((string) $c)), $allowedCountries);
                if ($normalizedCountry === '' || ! in_array($normalizedCountry, $allowedUpper, true)) {
                    return [
                        'eligible' => false,
                        'trial_days' => $trialDays,
                        'requires_payment_method' => $requiresPaymentMethod,
                        'reason' => 'This trial offer is not available in your region.',
                        'policy_id' => $policyId,
                    ];
                }
            }
        }

        $perUserLimit = $policy !== null && isset($policy->per_user_limit) ? max(1, (int) $policy->per_user_limit) : 1;
        $userTrialCount = $policy !== null
            ? DB::table('trial_redemptions')->where('policy_id', $policy->id)->where('user_id', $user->id)->count()
                + $this->legacyTrialCount($policy, $user->id)
            : Subscription::withTrashed()->where('user_id', $user->id)->where('is_trial', true)->count();
        if ($userTrialCount >= $perUserLimit) {
            return [
                'eligible' => false,
                'trial_days' => $trialDays,
                'requires_payment_method' => $requiresPaymentMethod,
                'reason' => 'You have reached the maximum number of trial redemptions for this account.',
                'policy_id' => $policyId,
            ];
        }

        if ($policy !== null && isset($policy->max_redemptions) && (int) $policy->max_redemptions > 0) {
            if (DB::table('trial_redemptions')->where('policy_id', $policy->id)->count()
                + $this->legacyTrialCount($policy) >= (int) $policy->max_redemptions) {
                return [
                    'eligible' => false,
                    'trial_days' => $trialDays,
                    'requires_payment_method' => $requiresPaymentMethod,
                    'reason' => 'This trial offer has reached its maximum redemption limit.',
                    'policy_id' => $policyId,
                ];
            }
        }

        $ruleRejection = $this->checkEligibilityRule($user, $plan, $rule);
        if ($ruleRejection !== null) {
            return [
                'eligible' => false,
                'trial_days' => $trialDays,
                'requires_payment_method' => $requiresPaymentMethod,
                'reason' => $ruleRejection,
                'policy_id' => $policyId,
            ];
        }

        if ($requiresPaymentMethod && ! $hasPaymentMethod) {
            return [
                'eligible' => false,
                'trial_days' => $trialDays,
                'requires_payment_method' => true,
                'reason' => 'Payment-method-required trials are disabled for Bangladesh checkout. Please proceed with normal SSLCOMMERZ checkout or use a no-card trial offer.',
                'policy_id' => $policyId,
            ];
        }

        return [
            'eligible' => true,
            'trial_days' => $trialDays,
            'requires_payment_method' => $requiresPaymentMethod,
            'reason' => null,
            'policy_id' => $policyId,
        ];
    }

    public function legacyTrialCount(object $policy, ?int $userId = null): int
    {
        return DB::table('subscriptions as s')->leftJoin('trial_redemptions as r', 'r.subscription_id', '=', 's.id')
            ->where('s.is_trial', true)->whereNull('r.id')
            ->when($policy->plan_id !== null, fn ($query) => $query->where('s.plan_id', $policy->plan_id))
            ->when($userId !== null, fn ($query) => $query->where('s.user_id', $userId))
            ->count();
    }

    private function checkEligibilityRule(User $user, Plan $plan, string $rule): ?string
    {
        return match ($rule) {
            'new_subscribers' => Subscription::withTrashed()->where('user_id', $user->id)->exists()
                ? 'This free trial is available only to accounts with no prior subscription.'
                : null,
            'winback' => $this->checkWinbackRule($user),
            'all_users' => $this->checkAllUsersRule($user, $plan),
            default => 'Trial eligibility rule is not supported.',
        };
    }

    private function checkWinbackRule(User $user): ?string
    {
        $now = now();
        $hasActive = Subscription::query()
            ->where('user_id', $user->id)
            ->where('status', 'active')
            ->where(function ($query) use ($now): void {
                $query->whereNull('end_date')
                    ->orWhere('end_date', '>=', $now);
            })
            ->exists();

        $hasPriorEnded = Subscription::withTrashed()
            ->where('user_id', $user->id)
            ->where(function ($query) use ($now): void {
                $query->whereIn('status', ['inactive', 'cancelled', 'expired'])
                    ->orWhere(function ($expired) use ($now): void {
                        $expired->whereNotNull('end_date')
                            ->where('end_date', '<', $now);
                    });
            })
            ->exists();

        if ($hasActive || ! $hasPriorEnded) {
            return 'This winback trial requires a prior expired or cancelled subscription and no active subscription.';
        }

        return null;
    }

    private function checkAllUsersRule(User $user, Plan $plan): ?string
    {
        $now = now();
        $hasActiveSamePlanOrTrial = Subscription::query()
            ->where('user_id', $user->id)
            ->where('status', 'active')
            ->where(function ($query) use ($now): void {
                $query->whereNull('end_date')
                    ->orWhere('end_date', '>=', $now);
            })
            ->where(function ($query) use ($plan): void {
                $query->where('plan_id', $plan->id)
                    ->orWhere('is_trial', true);
            })
            ->exists();

        if ($hasActiveSamePlanOrTrial) {
            return 'You already have an active trial or subscription for this plan.';
        }

        return null;
    }
}
