<?php

namespace App\Http\Requests\API\Payments;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class ValidateCouponRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $isUuid = Str::isUuid((string) $this->input('plan_id'));

        return [
            'coupon_code' => 'required|string',
            'plan_id' => ['nullable', $isUuid ? 'uuid' : 'integer', Rule::exists('plan', $isUuid ? 'public_id' : 'id')],
            'content_id' => 'nullable|integer',
            'content_type' => 'nullable|string',
        ];
    }
}
