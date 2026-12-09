<?php

namespace App\Http\Requests\API\Subscriptions;

use App\Support\Rbac\ExplicitPermission;
use Illuminate\Foundation\Http\FormRequest;

final class ExtendPpvRentalRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), 'ppv.operations.view')
            && ExplicitPermission::allows($this->user(), 'subscriptions.plans.update');
    }

    public function rules(): array
    {
        return [
            'days' => ['required', 'integer', 'min:1', 'max:90'],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ];
    }
}
