<?php

namespace App\Http\Requests\API\Subscriptions;

use App\Support\Rbac\ExplicitPermission;
use Illuminate\Foundation\Http\FormRequest;

final class ListSubscriptionAdjustmentsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), 'subscriptions.adjustments.view');
    }

    public function rules(): array
    {
        return [];
    }
}
