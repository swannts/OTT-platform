<?php

namespace App\Http\Requests\API\Content;

use App\Support\Rbac\ExplicitPermission;
use Illuminate\Foundation\Http\FormRequest;

final class RestoreContentArchiveRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), 'content.archive.restore');
    }

    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'min:8', 'max:1000'],
        ];
    }
}
