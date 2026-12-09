<?php

namespace App\Http\Requests\API\Approvals;

use Illuminate\Foundation\Http\FormRequest;

class ListApprovalReviewersRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'domain' => ['required', 'string', 'in:content,acquisition,media,media_quality,campaigns,refunds,expenses,budgets,partners,pages,faqs,blogs,advertising,privacy,subscription_adjustments'],
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
        ];
    }
}
