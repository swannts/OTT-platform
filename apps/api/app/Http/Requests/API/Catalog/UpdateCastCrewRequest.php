<?php

namespace App\Http\Requests\API\Catalog;

use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateCastCrewRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), Permissions::CONTENT_UPDATE);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'string', 'max:255'],
            'type' => ['sometimes', 'string', Rule::in(['actor', 'director'])],
            'file_url' => ['sometimes', 'nullable', 'string', 'max:2048'],
            'tmdb_id' => ['sometimes', 'nullable', 'string', 'max:64'],
            'bio' => ['sometimes', 'nullable', 'string', 'max:20000'],
            'place_of_birth' => ['sometimes', 'nullable', 'string', 'max:255'],
            'dob' => ['sometimes', 'nullable', 'date'],
            'designation' => ['sometimes', 'nullable', 'string', 'max:255'],
            'status' => ['sometimes', 'boolean'],
        ];
    }
}
