<?php

namespace App\Http\Requests\API\Content;

use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Foundation\Http\FormRequest;

final class SubmitPublishedRevisionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), Permissions::CONTENT_SUBMIT)
            && ExplicitPermission::allows($this->user(), Permissions::CONTENT_UPDATE);
    }

    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'min:8', 'max:1000'],
            'changes' => ['required', 'array:name,name_bn,description,description_bn,poster_url,release_date'],
            'changes.name' => ['sometimes', 'required', 'string', 'min:1', 'max:255'],
            'changes.name_bn' => ['sometimes', 'nullable', 'string', 'max:255'],
            'changes.description' => ['sometimes', 'nullable', 'string', 'max:30000'],
            'changes.description_bn' => ['sometimes', 'nullable', 'string', 'max:30000'],
            'changes.poster_url' => ['sometimes', 'nullable', 'string', 'max:2048'],
            'changes.release_date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
        ];
    }
}
