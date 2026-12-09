<?php

namespace Modules\Page\Transformers;

use Illuminate\Http\Resources\Json\JsonResource;
use Mews\Purifier\Facades\Purifier;

class PageResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     */
    public function toArray($request): array
    {
        return [
            'id'   => $this->id,
            'slug' => $this->slug,
            'name' => $this->name,
            'name_bn' => $this->name_bn,
            'description' => Purifier::clean((string) $this->description),
            'description_bn' => $this->description_bn === null ? null : Purifier::clean((string) $this->description_bn),
            'url'  => rtrim((string) config('services.frontend_url'), '/') . '/pages/' . rawurlencode($this->slug),
        ];
    }
}
