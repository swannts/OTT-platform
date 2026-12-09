<?php

namespace App\Http\Resources\API\Content;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

final class ContentLicenseWindowResource extends JsonResource
{
    /**
     * @param list<string> $countryCodes
     */
    public function __construct(
        mixed $resource,
        private readonly array $countryCodes,
    ) {
        parent::__construct($resource);
    }

    public function toArray(Request $request): array
    {
        return [
            'starts_at' => $this->resource?->starts_at?->utc()->toIso8601String(),
            'ends_at' => $this->resource?->ends_at?->utc()->toIso8601String(),
            'allowed_country_codes' => $this->countryCodes,
        ];
    }
}
