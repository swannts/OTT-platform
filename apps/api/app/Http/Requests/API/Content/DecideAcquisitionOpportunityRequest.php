<?php

namespace App\Http\Requests\API\Content;

use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class DecideAcquisitionOpportunityRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), Permissions::LICENSING_ACQUISITION_APPROVE);
    }

    public function rules(): array
    {
        return [
            'decision' => ['required', Rule::in(['approved_to_negotiate', 'rejected'])],
            'reason' => ['required', 'string', 'min:8', 'max:1000'],
        ];
    }
}
