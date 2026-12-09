<?php

namespace App\Http\Requests\API\Media;

use App\Support\Rbac\ExplicitPermission;
use Illuminate\Foundation\Http\FormRequest;

class UpdateMediaSavedSearchSharingRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), 'media.saved_searches.share');
    }

    public function rules(): array
    {
        return [
            'is_shared' => ['required', 'boolean'],
        ];
    }
}
