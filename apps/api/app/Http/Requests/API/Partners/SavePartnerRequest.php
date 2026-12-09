<?php

namespace App\Http\Requests\API\Partners;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SavePartnerRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'legal_name' => ['required', 'string', 'min:2', 'max:180'],
            'display_name' => ['nullable', 'string', 'max:180'],
            'partner_type' => ['required', Rule::in(ListPartnersRequest::TYPES)],
            'country_code' => [
                'nullable',
                'string',
                'size:2',
                'regex:/^[A-Z]{2}$/',
                Rule::exists('countries', 'code')->where(fn ($query) => $query->where('status', 1)->whereNull('deleted_at')),
            ],
            'website_url' => ['nullable', 'url', 'max:2048'],
            'overview' => ['nullable', 'string', 'max:5000'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'contacts' => ['required', 'array', 'min:1', 'max:20'],
            'contacts.*.name' => ['required', 'string', 'min:2', 'max:160'],
            'contacts.*.role_title' => ['nullable', 'string', 'max:120'],
            'contacts.*.email' => ['nullable', 'email', 'max:254'],
            'contacts.*.phone' => ['nullable', 'string', 'max:40'],
            'contacts.*.is_primary' => ['required', 'boolean'],
            'reason' => ['required', 'string', 'min:8', 'max:1000'],
        ];
    }

    public function validatedPayload(): array
    {
        $data = $this->validated();
        $data['reason'] = trim($data['reason']);
        abort_if(mb_strlen($data['reason']) < 8, 422, 'Provide a meaningful reason of at least eight characters.');

        return $data;
    }
}
