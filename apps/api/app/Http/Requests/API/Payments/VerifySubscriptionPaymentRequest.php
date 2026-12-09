<?php

namespace App\Http\Requests\API\Payments;

use Illuminate\Foundation\Http\FormRequest;

class VerifySubscriptionPaymentRequest extends FormRequest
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
        return [
            'gateway' => 'required|string|in:sslcommerz',
            'tran_id' => 'required_if:gateway,sslcommerz|nullable|string|max:191',
            'val_id' => 'nullable|string|max:191',
        ];
    }
}
