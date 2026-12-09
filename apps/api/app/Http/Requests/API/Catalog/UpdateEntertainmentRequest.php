<?php

namespace App\Http\Requests\API\Catalog;

use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateEntertainmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), Permissions::CONTENT_UPDATE);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'string', 'max:255'],
            'name_bn' => ['sometimes', 'nullable', 'string', 'max:255'],
            'slug' => ['sometimes', 'nullable', 'string', 'max:255'],
            'type' => ['sometimes', 'string', Rule::in(['movie', 'tvshow'])],
            'description' => ['sometimes', 'nullable', 'string', 'max:30000'],
            'description_bn' => ['sometimes', 'nullable', 'string', 'max:30000'],
            'short_description' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'poster_url' => ['sometimes', 'nullable', 'string', 'max:2048'],
            'poster_tv_url' => ['sometimes', 'nullable', 'string', 'max:2048'],
            'thumbnail_url' => ['sometimes', 'nullable', 'string', 'max:2048'],
            'media_asset_id' => ['sometimes', 'nullable', 'integer', Rule::exists('media_assets', 'id')->where('status', 'ready')->whereIn('category', ['movie', 'episode', 'video', 'standalone_video'])->whereNull('deleted_at')],
            'genre_ids' => ['sometimes', 'array', 'max:50'],
            'genre_ids.*' => ['required', 'string', 'distinct', Rule::exists('genres', 'id')->whereNull('deleted_at')],
            'talent_ids' => ['sometimes', 'array', 'max:100'],
            'talent_ids.*' => ['required', 'string', 'distinct', Rule::exists('cast_crew', 'id')->whereNull('deleted_at')],
            'trailer_url_type' => ['sometimes', 'nullable', 'string', 'max:64'],
            'trailer_url' => ['sometimes', 'nullable', 'string', 'max:2048'],
            'duration' => ['sometimes', 'nullable', 'string', 'max:32'],
            'release_date' => ['sometimes', 'nullable', 'date'],
            'language' => ['sometimes', 'nullable', 'string', 'max:64'],
            'movie_access' => ['sometimes', 'string', Rule::in(['free', 'paid', 'pay-per-view'])],
            'plan_id' => ['sometimes', 'nullable', 'integer', Rule::exists('plan', 'id')->where('status', 1)],
            'IMDb_rating' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:10'],
            'content_rating' => ['sometimes', 'nullable', 'string', 'max:100'],
            'is_restricted' => ['sometimes', 'boolean'],
            'enable_subtitle' => ['sometimes', 'boolean'],
            'enable_clips' => ['sometimes', 'boolean'],
            'price' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'purchase_type' => ['sometimes', 'nullable', 'string', Rule::in(['rental', 'onetime'])],
            'access_duration' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:3650'],
            'discount' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:99'],
            'available_for' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:3650'],
        ];
    }
}
