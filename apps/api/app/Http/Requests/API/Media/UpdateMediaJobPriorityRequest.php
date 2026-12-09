<?php

namespace App\Http\Requests\API\Media;

use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Foundation\Http\FormRequest;

class UpdateMediaJobPriorityRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), Permissions::MEDIA_PROCESSING_MANAGE);
    }

    public function rules(): array
    {
        return [
            'priority' => ['required', 'integer', 'min:1', 'max:255'],
        ];
    }
}
