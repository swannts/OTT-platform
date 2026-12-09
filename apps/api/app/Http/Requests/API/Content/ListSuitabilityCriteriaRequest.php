<?php

namespace App\Http\Requests\API\Content;

use App\Support\Rbac\ExplicitPermission;
use Illuminate\Foundation\Http\FormRequest;

final class ListSuitabilityCriteriaRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), 'content.suitability.manage')
            || ExplicitPermission::allows($this->user(), 'content.suitability.review');
    }

    public function rules(): array
    {
        return [
            'include_disabled' => ['sometimes', 'boolean'],
        ];
    }
}
