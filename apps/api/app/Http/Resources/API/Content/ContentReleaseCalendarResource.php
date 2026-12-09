<?php

namespace App\Http\Resources\API\Content;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

final class ContentReleaseCalendarResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'content_id' => $this->content_id,
            'content_type' => $this->content_type,
            'title' => $this->title,
            'subtype' => $this->subtype,
            'series_title' => $this->series_title ?? null,
            'release_date' => $this->release_date,
            'publication_status' => (bool) $this->status ? 'published' : 'draft',
            'artwork_url' => $this->artwork_url,
        ];
    }
}
