<?php

namespace App\Http\Requests\API\Support;

use App\Http\Requests\API\ApiFormRequest;
use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;

final class SubmitSupportSurveyRequest extends ApiFormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null && ExplicitPermission::allows($this->user(), Permissions::SUPPORT_TICKETS_MANAGE);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'rating' => ['required', 'integer', 'min:1', 'max:5'],
            'feedback' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ];
    }
}
