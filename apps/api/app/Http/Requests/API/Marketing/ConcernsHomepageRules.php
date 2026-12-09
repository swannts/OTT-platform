<?php

namespace App\Http\Requests\API\Marketing;

use App\Services\Marketing\AdminMarketingService;
use Illuminate\Validation\Rule;

trait ConcernsHomepageRules
{
    protected function homepageRules(): array
    {
        return [
            'sections' => ['required', 'array', 'size:6'],
            'sections.*.key' => ['required', 'string', Rule::in(AdminMarketingService::HOMEPAGE_SECTIONS), 'distinct'],
            'sections.*.enabled' => ['required', 'boolean'],
            'sections.*.title' => ['nullable', 'string', 'max:80'],
            'sections.*.title_bn' => ['nullable', 'string', 'max:80'],
            'sections.*.target_languages' => ['sometimes', 'array', 'max:2'],
            'sections.*.target_languages.*' => ['required', 'string', Rule::in(['en', 'bn']), 'distinct'],
            'sections.*.content_ids' => ['nullable', 'array', 'max:30'],
            'sections.*.content_ids.*' => ['string', 'uuid', 'distinct'],
            'premium_card.enabled' => ['required', 'boolean'],
            'premium_card.title' => ['required', 'string', 'max:80'],
            'premium_card.description' => ['required', 'string', 'max:240'],
            'premium_card.image_url' => ['nullable', 'url', 'max:2048'],
            'premium_card.cta' => ['required', 'string', 'max:60'],
            'premium_card.url' => ['required', 'string', 'regex:/^(\/(?!\/)|https?:\/\/)/i', 'max:2048'],
        ];
    }
}
