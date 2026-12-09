<?php

namespace App\Http\Requests\API\Cms;

use Illuminate\Foundation\Http\FormRequest;

class RestoreCmsFaqRevisionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'min:5', 'max:1000'],
        ];
    }

    public function trimmedReason(): string
    {
        $reason = trim((string) $this->validated('reason'));
        abort_if(mb_strlen($reason) < 5, 422, 'A meaningful restoration reason is required.');

        return $reason;
    }
}
