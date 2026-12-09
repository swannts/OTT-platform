<?php

namespace App\Http\Requests\API\Subscriptions;

final class StoreSubscriptionPlanRequest extends SaveSubscriptionPlanRequest
{
    public function authorize(): bool
    {
        return $this->authorizeTrialDays('subscriptions.plans.create');
    }

    public function rules(): array
    {
        return $this->planRules(false);
    }
}
