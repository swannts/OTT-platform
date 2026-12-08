<?php

namespace App\Http\Resources\API\Catalog;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Entertainment\Models\Entertainment;

/** @mixin Entertainment */
class EntertainmentResource extends JsonResource
{
    public function __construct(
        mixed $resource,
        private readonly ?string $reviewStatus = null,
        private readonly bool $hasReviewStatus = false,
        private readonly ?array $relationsPayload = null,
    ) {
        parent::__construct($resource);
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        /** @var Entertainment $item */
        $item = $this->resource;

        $payload = [
            'id' => (string) $item->getKey(),
            'name' => $item->getRawOriginal('name'),
            'name_bn' => $item->getRawOriginal('name_bn'),
            'slug' => $item->getAttribute('slug'),
            'type' => $item->type,
            'description' => $item->getRawOriginal('description'),
            'description_bn' => $item->getRawOriginal('description_bn'),
            'short_description' => $item->short_description,
            'poster_url' => $item->poster_url,
            'poster_tv_url' => $item->poster_tv_url,
            'thumbnail_url' => $item->thumbnail_url,
            'trailer_url_type' => $item->trailer_url_type,
            'trailer_url' => $item->trailer_url,
            'duration' => $item->duration,
            'release_date' => $item->release_date?->toDateString(),
            'language' => $item->language,
            'movie_access' => $item->movie_access ?: 'free',
            'plan_id' => $item->plan_id,
            'plan' => $item->plan?->only(['id', 'name', 'level']),
            'IMDb_rating' => $item->IMDb_rating,
            'content_rating' => $item->content_rating,
            'is_restricted' => (bool) $item->is_restricted,
            'enable_subtitle' => (bool) $item->enable_subtitle,
            'enable_clips' => (bool) $item->enable_clips,
            'price' => $item->price,
            'purchase_type' => $item->purchase_type,
            'access_duration' => $item->access_duration,
            'discount' => $item->discount,
            'available_for' => $item->available_for,
            'status' => (bool) $item->status ? 'published' : 'draft',
            'media_asset_id' => $item->media_asset_id,
            'updated_at' => $item->updated_at?->toIso8601String(),
        ];

        if ($this->hasReviewStatus) {
            $payload['review_status'] = $this->reviewStatus;
        }

        if ($this->relationsPayload !== null) {
            $payload += $this->relationsPayload;
        }

        return $payload;
    }
}
