<?php

namespace App\Http\Requests\API\Media;

use App\Support\Rbac\ExplicitPermission;
use Illuminate\Foundation\Http\FormRequest;

class CleanMediaOrphansRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), 'media.delete');
    }

    public function rules(): array
    {
        return [
            'dry_run' => ['sometimes', 'boolean'],
        ];
    }
}
