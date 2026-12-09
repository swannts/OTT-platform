<?php

namespace App\Http\Resources\API\LiveTv;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

final class LiveTvCategoryResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => (string) $this->getKey(),
            'name' => $this->name,
            'slug' => $this->slug,
            'status' => (bool) $this->status,
        ];
    }
}
