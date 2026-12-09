<?php

namespace App\Http\Requests\API\Subscriptions;

use App\Support\Rbac\ExplicitPermission;
use Illuminate\Foundation\Http\FormRequest;

class ReconcileSubscriptionEntitlementRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), 'subscriptions.adjustments.manage');
    }

    public function rules(): array
    {
        return [];
    }
}
