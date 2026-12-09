<?php

namespace App\Http\Requests\API\Marketing;

use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SaveMarketingBannerRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), Permissions::MARKETING_BANNERS_MANAGE);
    }

    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:120'],
            'banner_for' => ['required', Rule::in(['home', 'movie', 'tv_show', 'livetv', 'video', 'promotional'])],
            'type' => ['nullable', Rule::in(['movie', 'tvshow', 'livetv', 'video'])],
            'type_id' => ['nullable', 'string', 'max:191'],
            'type_name' => ['nullable', 'string', 'max:191'],
            'type_name_bn' => ['nullable', 'string', 'max:191'],
            'file_url' => ['nullable', 'string', 'max:2048'],
            'poster_url' => ['nullable', 'string', 'max:2048'],
            'description' => ['nullable', 'string', 'max:5000'],
            'description_bn' => ['nullable', 'string', 'max:5000'],
            'click_url' => ['nullable', 'string', 'max:2048', 'regex:/^(https?:\/\/[^\s]+|\/(?!\/)[^\s]*)$/i'],
            'status' => ['required', 'boolean'],
            'starts_at' => ['nullable', 'date'],
            'ends_at' => ['nullable', 'date', 'after:starts_at'],
        ];
    }
}
