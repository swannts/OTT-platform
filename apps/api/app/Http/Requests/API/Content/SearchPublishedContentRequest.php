<?php

namespace App\Http\Requests\API\Content;

use App\Support\Rbac\ExplicitPermission;
use Illuminate\Foundation\Http\FormRequest;

final class SearchPublishedContentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), 'content.submit')
            && ExplicitPermission::allows($this->user(), 'content.update');
    }

    public function rules(): array
    {
        return [
            'content_type' => ['required', 'in:entertainment,video,episode'],
            'search' => ['required', 'string', 'min:2', 'max:120'],
        ];
    }
}
