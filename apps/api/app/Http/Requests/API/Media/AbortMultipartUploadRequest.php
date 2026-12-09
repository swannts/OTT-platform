<?php

namespace App\Http\Requests\API\Media;

use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Foundation\Http\FormRequest;

class AbortMultipartUploadRequest extends FormRequest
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
        ];
    }
}
