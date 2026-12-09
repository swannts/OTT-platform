<?php

namespace App\Http\Requests\API\Operations;

use Illuminate\Foundation\Http\FormRequest;

final class RetryFailedJobRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [];
    }
}
