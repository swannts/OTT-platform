<?php

namespace App\Http\Requests\API\Approvals;

use Illuminate\Foundation\Http\FormRequest;

class ListApprovalInboxRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'domain' => ['sometimes', 'string', 'in:content,acquisition,media,media_quality,campaigns,refunds,expenses,budgets,partners,pages,faqs,blogs,advertising,privacy,subscription_adjustments'],
            'page' => ['sometimes', 'integer', 'min:1', 'max:20'],
            'per_page' => ['sometimes', 'integer', 'min:10', 'max:50'],
            'assignment' => ['sometimes', 'in:all,mine,unassigned'],
        ];
    }
}
