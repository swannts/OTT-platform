<?php

namespace App\Http\Requests\API\Content;

use App\Services\Content\ContentSuitabilityService;
use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class SaveSuitabilityAssessmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), Permissions::CONTENT_SUITABILITY_REVIEW);
    }

    public function rules(): array
    {
        return [
            'criteria_hash' => ['required', 'string', 'size:64'],
            'answers' => ['required', 'array', 'min:1'],
            'answers.*.criterion_id' => ['required', 'uuid'],
            'answers.*.level' => ['required', Rule::in(ContentSuitabilityService::LEVELS)],
            'answers.*.notes' => ['nullable', 'string', 'max:1000'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ];
    }
}
