<?php

namespace App\Http\Requests\API\Media;

use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Foundation\Http\FormRequest;

class UpdateMediaSavedSearchSharingRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), Permissions::MEDIA_SAVED_SEARCHES_SHARE);
    }

    public function rules(): array
    {
        return [
            'is_shared' => ['required', 'boolean'],
        ];
    }
}
