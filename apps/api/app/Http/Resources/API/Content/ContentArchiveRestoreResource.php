<?php

namespace App\Http\Resources\API\Content;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

final class ContentArchiveRestoreResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'content_type' => $this->content_type,
            'content_id' => $this->content_id,
            'restored_at' => $this->restored_at,
            'publication_status' => 'draft',
        ];
    }
}
