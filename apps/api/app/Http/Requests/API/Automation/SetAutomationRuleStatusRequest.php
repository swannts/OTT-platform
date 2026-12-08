<?php

namespace App\Http\Requests\API\Automation;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SetAutomationRuleStatusRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'status' => ['required', Rule::in(['active', 'paused'])],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ];
    }
}
