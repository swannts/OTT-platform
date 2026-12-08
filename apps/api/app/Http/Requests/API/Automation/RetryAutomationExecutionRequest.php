<?php

namespace App\Http\Requests\API\Automation;

use Illuminate\Foundation\Http\FormRequest;

class RetryAutomationExecutionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ];
    }
}
