<?php

namespace App\Http\Requests\API\Media;

use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Foundation\Http\FormRequest;

class UpdateDrmConfigurationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), Permissions::MEDIA_DRM_CONFIGURE);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'drm_provider' => ['required', 'string', 'in:none,widevine,fairplay,playready'],
            'drm_license_url' => ['nullable', 'url', 'max:2048'],
            'drm_certificate_url' => ['nullable', 'url', 'max:2048'],
        ];
    }
}
