<?php

namespace App\Http\Requests\API\Media;

use App\Services\Media\AdminMediaUploadService;
use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Foundation\Http\FormRequest;

class BeginMediaUploadRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), Permissions::MEDIA_UPLOAD);
    }

    public function rules(): array
    {
        return [
            'file_name' => ['required', 'string', 'max:255'],
            'size_bytes' => ['required', 'integer', 'min:1', 'max:'.AdminMediaUploadService::MAX_SIZE],
            'sha256' => ['sometimes', 'nullable', 'regex:/^[a-fA-F0-9]{64}$/'],
            'session_id' => ['sometimes', 'uuid'],
            'replaces_asset_id' => ['sometimes', 'integer', 'min:1'],
            'category' => ['sometimes', 'string', 'in:movie,episode,trailer,teaser,standalone_video,promotional_video,video'],
            'display_name' => ['sometimes', 'string', 'max:255'],
            'batch_item_id' => ['sometimes', 'uuid'],
        ];
    }
}
