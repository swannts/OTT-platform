<?php

namespace App\Http\Requests\API\Payments;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class ProcessSubscriptionPaymentRequest extends FormRequest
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
            'plan_id' => ['required', $isUuid ? 'uuid' : 'integer', Rule::exists('plan', $isUuid ? 'public_id' : 'id')],
            'payment_method' => 'nullable|required_unless:enroll_trial_only,1,true|string|in:sslcommerz,stripe,razorpay,paystack,free,trial',
            'coupon_code' => 'nullable|string',
            'coupon_id' => 'nullable|integer',
            'use_trial' => 'nullable|boolean',
            'enroll_trial_only' => 'nullable|boolean',
            'setup_intent_id' => 'nullable|string',
        ];
    }
}
