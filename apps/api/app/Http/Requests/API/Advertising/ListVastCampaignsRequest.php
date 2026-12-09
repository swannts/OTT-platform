<?php

namespace App\Http\Requests\API\Advertising;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class ListVastCampaignsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'search' => ['sometimes', 'string', 'max:120'],
            'status' => ['sometimes', Rule::in(['active', 'paused', 'deleted'])],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:50'],
        ];
    }
}
