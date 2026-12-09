<?php

namespace App\Http\Resources\API\Ppv;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

final class PayPerViewOfferResource extends JsonResource
{
    /**
     * @param array<string, \Illuminate\Support\Collection> $counts
     */
    public function __construct(
        mixed $resource,
        private readonly array $counts,
    ) {
        parent::__construct($resource);
    }

    public function toArray(Request $request): array
    {
        $access = $this->counts[$this->entitlement_type][$this->id] ?? null;
        $data = (array) $this->resource;
        unset($data['entitlement_type']);

        return [
            ...$data,
            'total_access' => (int) ($access->total_access ?? 0),
            'active_access' => (int) ($access->active_access ?? 0),
        ];
    }
}
