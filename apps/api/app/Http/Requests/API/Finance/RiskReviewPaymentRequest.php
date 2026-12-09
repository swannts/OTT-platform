<?php

namespace App\Http\Requests\API\Finance;

use App\Support\Rbac\ExplicitPermission;
use Illuminate\Foundation\Http\FormRequest;

final class RiskReviewPaymentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), 'finance.refunds.approve');
    }

    public function rules(): array
    {
        return [
            'decision' => ['required', 'in:approve,reject,approve_collected,mark_for_refund,keep_rejected'],
            'note' => ['sometimes', 'nullable', 'string', 'max:500'],
        ];
    }
}
