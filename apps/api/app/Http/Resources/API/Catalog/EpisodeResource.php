<?php

namespace App\Http\Resources\API\Catalog;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Episode\Models\Episode;

/** @mixin Episode */
class EpisodeResource extends JsonResource
{
    public function __construct(
        mixed $resource,
        private readonly ?string $reviewStatus = null,
        private readonly bool $hasReviewStatus = false,
    ) {
        parent::__construct($resource);
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        /** @var Episode $episode */
        $episode = $this->resource;

        $payload = [
            'id' => (string) $episode->getKey(),
            'name' => $episode->getRawOriginal('name'),
            'name_bn' => $episode->getRawOriginal('name_bn'),
            'slug' => $episode->slug,
            'entertainment_id' => $episode->entertainment_id ? (string) $episode->entertainment_id : null,
            'season_id' => $episode->season_id ? (string) $episode->season_id : null,
            'season' => $episode->seasondata?->only(['id', 'name', 'season_number']),
            'episode_number' => $episode->episode_number,
            'description' => $episode->getRawOriginal('description'),
            'description_bn' => $episode->getRawOriginal('description_bn'),
            'short_desc' => $episode->short_desc,
            'poster_url' => $episode->poster_url,
            'poster_tv_url' => $episode->poster_tv_url,
            'trailer_url_type' => $episode->trailer_url_type,
            'trailer_url' => $episode->trailer_url,
            'duration' => $episode->duration,
            'release_date' => $episode->release_date?->toDateString(),
            'access' => $episode->access ?: 'free',
            'plan_id' => $episode->plan_id,
            'plan' => $episode->plan?->only(['id', 'name', 'level']),
            'IMDb_rating' => $episode->IMDb_rating,
            'content_rating' => $episode->content_rating,
            'is_restricted' => (bool) $episode->is_restricted,
            'enable_subtitle' => (bool) $episode->enable_subtitle,
            'price' => $episode->price,
            'purchase_type' => $episode->purchase_type,
            'access_duration' => $episode->access_duration,
            'discount' => $episode->discount,
            'available_for' => $episode->available_for,
            'status' => (bool) $episode->status ? 'published' : 'draft',
            'media_asset_id' => $episode->media_asset_id,
            'updated_at' => $episode->updated_at?->toIso8601String(),
        ];

        if ($this->hasReviewStatus) {
            $payload['review_status'] = $this->reviewStatus;
        }

        return $payload;
    }
}
