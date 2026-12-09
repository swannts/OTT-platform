<?php

namespace App\Http\Resources\API\Content;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

final class AcquisitionOpportunityResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $payload = (array) $this->resource;
        $payload['territory_codes'] = is_string($this->territory_codes ?? null)
            ? json_decode($this->territory_codes, true)
            : [];

        return $payload;
    }
}
