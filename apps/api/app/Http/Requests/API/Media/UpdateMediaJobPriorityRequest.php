<?php

namespace App\Http\Requests\API\Media;

use App\Support\Rbac\ExplicitPermission;
use Illuminate\Foundation\Http\FormRequest;

class UpdateMediaJobPriorityRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), 'media.processing.manage');
    }

    public function rules(): array
    {
        return [
            'priority' => ['required', 'integer', 'min:1', 'max:255'],
        ];
    }
}
