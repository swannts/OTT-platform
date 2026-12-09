<?php

namespace App\Http\Resources\API\Content;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

final class PublishedContentSearchResource extends JsonResource
{
    public function __construct(
        mixed $resource,
        private readonly string $contentType,
    ) {
        parent::__construct($resource);
    }

    public function toArray(Request $request): array
    {
        return [
            'id' => (string) $this->getKey(),
            'name' => $this->getAttribute('name'),
            'name_bn' => $this->getAttribute('name_bn'),
            'type' => $this->contentType === 'video' ? 'video' : ($this->contentType === 'episode' ? 'episode' : $this->getAttribute('type')),
            'release_date' => $this->release_date?->toDateString(),
            'poster_url' => $this->getAttribute('poster_url'),
        ];
    }
}
