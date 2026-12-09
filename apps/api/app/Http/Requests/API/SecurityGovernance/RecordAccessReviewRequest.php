<?php

namespace App\Http\Requests\API\SecurityGovernance;

use App\Support\Rbac\ExplicitPermission;
use Illuminate\Foundation\Http\FormRequest;

class RecordAccessReviewRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), 'security.governance.approve');
    }

    public function rules(): array
    {
        return [
            'subject_staff_id' => ['required', 'integer', 'exists:users,id'],
            'decision' => ['required', 'in:certified,revoke_required'],
            'notes' => ['required', 'string', 'min:5', 'max:500'],
            'campaign_id' => ['sometimes', 'nullable', 'uuid', 'exists:admin_access_review_campaigns,id'],
        ];
    }
}
