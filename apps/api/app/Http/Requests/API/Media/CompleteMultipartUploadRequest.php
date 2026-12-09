<?php

namespace App\Http\Requests\API\Media;

use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Foundation\Http\FormRequest;

class CompleteMultipartUploadRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), Permissions::MEDIA_UPLOAD);
    }

    public function rules(): array
    {
        return [
            'provider' => ['sometimes', 'string', 'in:s3,r2'],
            'upload_session_id' => ['sometimes', 'string', 'max:64'],
            'upload_id' => ['required', 'string', 'max:512'],
            'parts' => ['required', 'array', 'min:1', 'max:1000'],
            'parts.*.part_number' => ['required', 'integer', 'min:1', 'max:10000'],
            'parts.*.etag' => ['required', 'string', 'max:255'],
            'expected_etag' => ['sometimes', 'nullable', 'string', 'max:255'],
        ];
    }
}
