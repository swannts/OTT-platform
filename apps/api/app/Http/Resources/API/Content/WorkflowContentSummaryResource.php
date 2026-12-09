<?php

namespace App\Http\Resources\API\Content;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

final class WorkflowContentSummaryResource extends JsonResource
{
    public function __construct(
        mixed $resource,
        private readonly string $contentType,
    ) {
        parent::__construct($resource);
    }

    public function toArray(Request $request): array
    {
        $poster = $this->getAttribute('poster_url') ?: $this->getAttribute('thumbnail_url') ?: $this->getAttribute('poster_tv_url');

        return [
            'id' => (string) $this->getKey(),
            'name' => $this->getAttribute('name'),
            'name_bn' => $this->getAttribute('name_bn'),
            'description' => $this->getAttribute('description'),
            'description_bn' => $this->getAttribute('description_bn'),
            'type' => match ($this->contentType) {
                'video' => 'Standalone video',
                'episode' => 'Episode',
                default => $this->getAttribute('type'),
            },
            'content_rating' => $this->getAttribute('content_rating'),
            'poster_url' => $poster,
            'release_date' => $this->release_date?->toDateString(),
            'is_published' => (bool) $this->status,
        ];
    }
}
