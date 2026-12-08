<?php

namespace App\Http\Resources\API\Catalog;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Season\Models\Season;

/** @mixin Season */
class SeasonResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        /** @var Season $season */
        $season = $this->resource;

        return [
            'id' => (string) $season->getKey(),
            'name' => $season->name,
            'slug' => $season->slug,
            'entertainment_id' => $season->entertainment_id ? (string) $season->entertainment_id : null,
            'entertainment' => $season->entertainmentdata?->only(['id', 'name', 'type']),
            'season_number' => $season->season_number,
            'season_index' => $season->season_index,
            'poster_url' => $season->poster_url,
            'poster_tv_url' => $season->poster_tv_url,
            'short_desc' => $season->short_desc,
            'description' => $season->description,
            'trailer_url_type' => $season->trailer_url_type,
            'trailer_url' => $season->trailer_url,
            'access' => $season->access ?: 'free',
            'plan_id' => $season->plan_id,
            'status' => (bool) $season->status ? 'published' : 'draft',
            'updated_at' => $season->updated_at?->toIso8601String(),
        ];
    }
}
