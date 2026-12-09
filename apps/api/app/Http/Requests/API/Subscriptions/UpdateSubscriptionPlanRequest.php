<?php

namespace App\Http\Requests\API\Subscriptions;

use Modules\Subscriptions\Models\Plan;

final class UpdateSubscriptionPlanRequest extends SaveSubscriptionPlanRequest
{
    public function authorize(): bool
    {
        return $this->authorizeTrialDays('subscriptions.plans.update');
    }

    public function rules(): array
    {
        $plan = $this->route('plan');
        $planId = $plan instanceof Plan ? (int) $plan->id : (is_numeric($plan) ? (int) $plan : null);

        return $this->planRules(true, $planId);
    }
}
