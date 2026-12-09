<?php

namespace App\Http\Requests\API\LiveTv;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

abstract class SaveLiveTvChannelRequest extends FormRequest
{
    protected function baseRules(bool $creating): array
    {
        $req = $creating ? 'required' : 'sometimes';

        return [
            'name' => [$req, 'string', 'max:180'],
            'name_bn' => ['nullable', 'string', 'max:180'],
            'category_id' => [$req, 'string', 'max:64', 'exists:live_tv_category,id'],
            'description' => ['nullable', 'string', 'max:5000'],
            'description_bn' => ['nullable', 'string', 'max:5000'],
            'access' => ['sometimes', Rule::in(['free', 'paid'])],
            'plan_id' => ['nullable', 'integer', 'exists:plan,id'],
            'poster_url' => ['nullable', 'string', 'max:1000'],
            'poster_tv_url' => ['nullable', 'string', 'max:1000'],
            'thumb_url' => ['nullable', 'string', 'max:1000'],
            'status' => ['sometimes', 'boolean'],
            'type' => ['sometimes', 'string', 'max:32'],
            'stream_type' => ['sometimes', 'string', Rule::in(['HLS', 'URL', 'Embedded', 'YouTubeLive'])],
            'embedded' => ['nullable', 'string', 'max:5000'],
            'server_url' => ['nullable', 'url:http,https', 'max:1000'],
            'server_url1' => ['nullable', 'url:http,https', 'max:1000'],
        ];
    }
}
