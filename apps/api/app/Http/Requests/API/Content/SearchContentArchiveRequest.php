<?php

namespace App\Http\Requests\API\Content;

use App\Support\Rbac\ExplicitPermission;
use Illuminate\Foundation\Http\FormRequest;

final class SearchContentArchiveRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), 'content.view');
    }

    public function rules(): array
    {
        return [
            'content_type' => ['required', 'in:entertainment,episode,video'],
            'search' => ['required', 'string', 'min:2', 'max:120'],
        ];
    }
}
