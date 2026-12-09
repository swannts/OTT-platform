<?php

namespace App\Http\Requests\API\Subscriptions;

use App\Support\Rbac\ExplicitPermission;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class ListSubscribersRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), 'subscriptions.subscribers.view');
    }

    public function rules(): array
    {
        return [
            'search' => ['sometimes', 'string', 'max:191'],
            'status' => ['sometimes', 'string', 'max:32'],
            'lifecycle' => ['sometimes', 'string', Rule::in(['active', 'expiring_7_days', 'expired', 'trial'])],
            'plan_id' => ['sometimes', 'integer'],
            'from' => ['sometimes', 'date'],
            'to' => ['sometimes', 'date', 'after_or_equal:from'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ];
    }
}
