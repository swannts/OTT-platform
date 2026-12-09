<?php

namespace App\Http\Requests\API\Operations;

use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Foundation\Http\FormRequest;

final class SaveTranscodeProfileRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), Permissions::MEDIA_PROCESSING_MANAGE);
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:120'],
            'heights' => ['required', 'array', 'min:1', 'max:6'],
            'heights.*' => ['integer', 'in:240,360,480,720,1080,1440,2160'],
            'video_codec' => ['required', 'in:h264,h265,vp9'],
            'audio_bitrate_kbps' => ['required', 'integer', 'min:64', 'max:512'],
            'is_default' => ['required', 'boolean'],
            'is_active' => ['required', 'boolean'],
        ];
    }
}
