<?php

namespace App\Http\Resources\API\Catalog;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Genres\Models\Genres;

/** @mixin Genres */
class GenreResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        /** @var Genres $genre */
        $genre = $this->resource;

        return [
            'id' => (string) $genre->getKey(),
            'name' => $genre->getRawOriginal('name'),
            'name_bn' => $genre->getRawOriginal('name_bn'),
            'slug' => $genre->slug,
            'file_url' => $genre->file_url,
            'description' => $genre->getRawOriginal('description'),
            'description_bn' => $genre->getRawOriginal('description_bn'),
            'status' => (bool) $genre->status,
            'updated_at' => $genre->updated_at?->toIso8601String(),
        ];
    }
}
