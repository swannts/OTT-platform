<?php

namespace App\Http\Requests\API\Content;

use App\Support\Rbac\ExplicitPermission;
use Illuminate\Foundation\Http\FormRequest;

final class SubmitAcquisitionOpportunityRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), 'licensing.acquisition.manage');
    }

    public function rules(): array
    {
        return [];
    }
}
