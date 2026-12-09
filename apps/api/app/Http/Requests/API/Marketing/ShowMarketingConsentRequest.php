<?php

namespace App\Http\Requests\API\Marketing;

use Illuminate\Foundation\Http\FormRequest;

class ShowMarketingConsentRequest extends FormRequest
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
