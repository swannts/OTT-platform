<?php

namespace App\Http\Requests\API\Catalog;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

abstract class SaveVideoCatalogRequest extends FormRequest
{
    protected function baseRules(bool $partial): array
    {
        $required = $partial ? 'sometimes' : 'required';

        return [
            'name' => [$required, 'string', 'max:255'],
            'name_bn' => ['sometimes', 'nullable', 'string', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string', 'max:30000'],
            'description_bn' => ['sometimes', 'nullable', 'string', 'max:30000'],
            'short_desc' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'poster_url' => ['sometimes', 'nullable', 'string', 'max:2048'],
            'poster_tv_url' => ['sometimes', 'nullable', 'string', 'max:2048'],
            'thumbnail_url' => ['sometimes', 'nullable', 'string', 'max:2048'],
            'media_asset_id' => ['sometimes', 'nullable', 'integer', Rule::exists('media_assets', 'id')->where('status', 'ready')->whereIn('category', ['standalone_video', 'video'])->whereNull('deleted_at')],
            'duration' => ['sometimes', 'nullable', 'string', 'max:32'],
            'release_date' => ['sometimes', 'nullable', 'date'],
            'access' => [$required, 'string', Rule::in(['free', 'paid', 'pay-per-view'])],
            'plan_id' => ['sometimes', 'nullable', 'integer', Rule::exists('plan', 'id')->where('status', 1)],
            'IMDb_rating' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:10'],
            'content_rating' => ['sometimes', 'nullable', 'string', 'max:100'],
            'is_restricted' => ['sometimes', 'boolean'],
            'price' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'purchase_type' => ['sometimes', 'nullable', 'string', Rule::in(['rental', 'onetime'])],
            'access_duration' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:3650'],
            'discount' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:99'],
            'available_for' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:3650'],
            'genre_ids' => ['sometimes', 'array', 'max:20'],
            'genre_ids.*' => ['required', 'string', 'distinct', Rule::exists('genres', 'id')->where('status', 1)->whereNull('deleted_at')],
        ];
    }
}
