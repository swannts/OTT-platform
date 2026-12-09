<?php

namespace App\Http\Requests\API\Media;

use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Foundation\Http\FormRequest;

class BeginMultipartUploadRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), Permissions::MEDIA_UPLOAD);
    }

    public function rules(): array
    {
        return [
            'original_name' => ['required', 'string', 'max:255'],
            'mime_type' => ['sometimes', 'string', 'max:127'],
            'size_bytes' => ['required', 'integer', 'min:1'],
            'provider' => ['sometimes', 'string', 'in:s3,r2'],
            'part_count' => ['sometimes', 'integer', 'min:1', 'max:1000'],
            'category' => ['sometimes', 'string', 'in:video,trailer,teaser,bonus,movie,episode'],
            'display_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'sha256' => ['sometimes', 'nullable', 'string', 'size:64', 'regex:/^[a-f0-9]{64}$/i'],
            'replaces_asset_id' => ['sometimes', 'nullable', 'integer', 'exists:media_assets,id'],
        ];
    }
}
