<?php

namespace App\Http\Requests\API\Finance;

use App\Support\Rbac\ExplicitPermission;
use Illuminate\Foundation\Http\FormRequest;

final class MarkExpensePaidRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), 'finance.expenses.approve');
    }

    public function rules(): array
    {
        return [
            'payment_reference' => ['required', 'string', 'min:2', 'max:120'],
        ];
    }
}
