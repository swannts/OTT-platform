<?php

namespace App\Http\Requests\API\Partners;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ListPartnersRequest extends FormRequest
{
    public const TYPES = ['content', 'production', 'distributor', 'advertising', 'affiliate', 'corporate', 'institutional', 'promotional', 'other'];

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'search' => ['sometimes', 'string', 'min:2', 'max:120'],
            'status' => ['sometimes', Rule::in(['draft', 'in_review', 'active', 'rejected'])],
            'partner_type' => ['sometimes', Rule::in(self::TYPES)],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ];
    }
}
