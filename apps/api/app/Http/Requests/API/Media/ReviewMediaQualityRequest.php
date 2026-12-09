<?php

namespace App\Http\Requests\API\Media;

use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Foundation\Http\FormRequest;

class ReviewMediaQualityRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), Permissions::MEDIA_QUALITY_REVIEW);
    }

    public function rules(): array
    {
        return [
            'decision' => ['required', 'string', 'in:approve,reject,reprocess'],
            'notes' => ['required', 'string', 'min:3', 'max:2000'],
        ];
    }
}
