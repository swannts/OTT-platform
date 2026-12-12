<?php

namespace App\Http\Requests\API;

use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Foundation\Http\FormRequest;

final class UpdateAdminIntegrationSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), Permissions::SETTINGS_INTEGRATIONS_MANAGE);
    }

    public function rules(): array
    {
        return [
            'google_enabled' => ['sometimes', 'boolean'],
            'google_client_id' => ['sometimes', 'nullable', 'string', 'max:255'],
            'google_client_secret' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'google_redirect_uri' => ['sometimes', 'nullable', 'url', 'max:2048'],
            'facebook_enabled' => ['sometimes', 'boolean'],
            'facebook_client_id' => ['sometimes', 'nullable', 'string', 'max:255'],
            'facebook_client_secret' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'facebook_redirect_uri' => ['sometimes', 'nullable', 'url', 'max:2048'],
            'bunny_enabled' => ['sometimes', 'boolean'],
            'bunny_default_provider' => ['sometimes', 'in:local,bunny'],
            'bunny_library_id' => ['sometimes', 'nullable', 'string', 'max:64'],
            'bunny_api_key' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'bunny_read_only_api_key' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'bunny_cdn_hostname' => ['sometimes', 'nullable', 'string', 'max:255'],
            'bunny_token_auth_key' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'bunny_webhook_secret' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'bunny_upload_expiry_seconds' => ['sometimes', 'integer', 'min:300', 'max:86400'],
            'bunny_playback_token_ttl' => ['sometimes', 'integer', 'min:30', 'max:3600'],
            'bunny_preview_token_ttl' => ['sometimes', 'integer', 'min:30', 'max:3600'],
            'bunny_resolutions' => ['sometimes', 'string', 'max:100'],
            'bunny_keep_original' => ['sometimes', 'boolean'],
        ];
    }
}
