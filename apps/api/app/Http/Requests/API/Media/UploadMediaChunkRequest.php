<?php

namespace App\Http\Requests\API\Media;

use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Foundation\Http\FormRequest;

class UploadMediaChunkRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), Permissions::MEDIA_UPLOAD);
    }

    public function rules(): array
    {
        return [
            'chunk' => ['required', 'file', 'max:8192'],
            'chunk_sha256' => ['sometimes', 'regex:/^[a-fA-F0-9]{64}$/'],
        ];
    }
}
