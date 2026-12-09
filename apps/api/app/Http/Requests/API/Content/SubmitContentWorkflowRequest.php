<?php

namespace App\Http\Requests\API\Content;

use App\Support\Rbac\ExplicitPermission;
use Illuminate\Foundation\Http\FormRequest;

final class SubmitContentWorkflowRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), 'content.submit');
    }

    public function rules(): array
    {
        return [
            'content_type' => ['sometimes', 'in:entertainment,video,episode'],
        ];
    }
}
