<?php

namespace App\Http\Resources\API\Catalog;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

final class VideoCatalogResource extends JsonResource
{
    public function __construct(
        mixed $resource,
        private readonly ?string $reviewStatus = null,
        private readonly bool $includeReviewStatus = false,
    ) {
        parent::__construct($resource);
    }

    public function toArray(Request $request): array
    {
        $payload = [
            'id' => (string) $this->getKey(),
            'name' => $this->getRawOriginal('name'),
            'name_bn' => $this->getRawOriginal('name_bn'),
            'slug' => $this->getAttribute('slug'),
            'description' => $this->getRawOriginal('description'),
            'description_bn' => $this->getRawOriginal('description_bn'),
            'short_desc' => $this->short_desc,
            'poster_url' => $this->poster_url,
            'poster_tv_url' => $this->poster_tv_url,
            'thumbnail_url' => $this->thumbnail_url,
            'duration' => $this->duration,
            'release_date' => $this->release_date?->toDateString(),
            'access' => $this->access ?: 'free',
            'plan_id' => $this->plan_id,
            'plan' => $this->plan?->only(['id', 'name', 'level']),
            'IMDb_rating' => $this->IMDb_rating,
            'content_rating' => $this->content_rating,
            'is_restricted' => (bool) $this->is_restricted,
            'price' => $this->price,
            'purchase_type' => $this->purchase_type,
            'access_duration' => $this->access_duration,
            'discount' => $this->discount,
            'available_for' => $this->available_for,
            'status' => (bool) $this->status ? 'published' : 'draft',
            'media_asset_id' => $this->media_asset_id,
            'genres' => $this->whenLoaded('genres', fn () => $this->genres->map(fn ($genre): array => [
                'id' => (string) $genre->getKey(),
                'name' => $genre->getRawOriginal('name'),
                'name_bn' => $genre->getRawOriginal('name_bn'),
            ])->values()),
            'genre_ids' => $this->whenLoaded('genres', fn () => $this->genres->map(fn ($genre): string => (string) $genre->getKey())->values()),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];

        if ($this->includeReviewStatus) {
            $payload['review_status'] = $this->reviewStatus;
        }

        return $payload;
    }
}
