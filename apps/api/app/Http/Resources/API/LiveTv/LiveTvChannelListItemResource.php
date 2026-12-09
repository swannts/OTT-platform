<?php

namespace App\Http\Resources\API\LiveTv;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Collection;

final class LiveTvChannelListItemResource extends JsonResource
{
    public function __construct(
        mixed $resource,
        private readonly Collection $scheduleCounts,
    ) {
        parent::__construct($resource);
    }

    public function toArray(Request $request): array
    {
        return [
            'id' => (string) $this->getKey(),
            'name' => $this->getRawOriginal('name'),
            'name_bn' => $this->getRawOriginal('name_bn'),
            'status' => (bool) $this->status,
            'category_id' => $this->category_id,
            'poster_url' => $this->poster_url,
            'stream_configured' => (bool) ($this->TvChannelStreamContentMappings?->server_url || $this->TvChannelStreamContentMappings?->embedded),
            'schedule_count' => (int) ($this->scheduleCounts->get((string) $this->getKey()) ?? 0),
        ];
    }
}
