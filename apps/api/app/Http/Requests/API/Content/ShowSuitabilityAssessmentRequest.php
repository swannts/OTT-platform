<?php

namespace App\Http\Requests\API\Content;

use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Foundation\Http\FormRequest;

final class ShowSuitabilityAssessmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), Permissions::CONTENT_SUITABILITY_REVIEW);
    }

    public function rules(): array
    {
        return [];
    }
}
