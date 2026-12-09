<?php

namespace App\Http\Resources\API\Content;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

final class ContentSuitabilityCriterionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => (string) $this->id,
            'code' => $this->code,
            'label' => $this->label,
            'label_bn' => $this->label_bn,
            'guidance' => $this->guidance,
            'enabled' => (bool) $this->enabled,
            'sort_order' => (int) $this->sort_order,
        ];
    }
}
