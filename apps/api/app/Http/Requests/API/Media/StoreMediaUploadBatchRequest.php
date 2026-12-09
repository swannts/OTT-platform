<?php

namespace App\Http\Requests\API\Media;

use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Foundation\Http\FormRequest;

class StoreMediaUploadBatchRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), Permissions::MEDIA_UPLOAD);
    }

    public function rules(): array
    {
        return [
            'items' => ['required', 'array', 'min:1', 'max:20'],
            'items.*.file_name' => ['required', 'string', 'max:255'],
            'items.*.display_name' => ['required', 'string', 'max:255'],
            'items.*.category' => ['required', 'string', 'in:movie,episode,trailer,teaser,standalone_video,promotional_video,video'],
            'items.*.size_bytes' => ['required', 'integer', 'min:1', 'max:10737418240'],
            'items.*.replaces_asset_id' => ['nullable', 'integer', 'min:1'],
        ];
    }
}
