<?php

namespace App\Http\Resources\API\LiveTv;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

final class LiveTvChannelResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $mapping = $this->TvChannelStreamContentMappings;

        return [
            'id' => (string) $this->getKey(),
            'name' => $this->getRawOriginal('name'),
            'name_bn' => $this->getRawOriginal('name_bn'),
            'slug' => $this->slug,
            'category_id' => $this->category_id,
            'access' => $this->access,
            'plan_id' => $this->plan_id,
            'poster_url' => $this->poster_url,
            'poster_tv_url' => $this->poster_tv_url,
            'status' => (bool) $this->status,
            'stream_type' => $mapping?->stream_type,
            'server_url' => $mapping?->server_url,
            'stream_configured' => (bool) ($mapping?->server_url || $mapping?->embedded),
        ];
    }
}
