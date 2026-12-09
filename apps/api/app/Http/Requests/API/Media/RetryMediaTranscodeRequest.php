<?php

namespace App\Http\Requests\API\Media;

use App\Support\Rbac\ExplicitPermission;
use Illuminate\Foundation\Http\FormRequest;

class RetryMediaTranscodeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), 'media.transcode.retry');
    }

    public function rules(): array
    {
        return [
            'priority' => ['sometimes', 'integer', 'min:1', 'max:255'],
        ];
    }
}
