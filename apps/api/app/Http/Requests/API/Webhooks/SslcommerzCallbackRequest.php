<?php

namespace App\Http\Requests\API\Webhooks;

use Illuminate\Foundation\Http\FormRequest;

class SslcommerzCallbackRequest extends FormRequest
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
