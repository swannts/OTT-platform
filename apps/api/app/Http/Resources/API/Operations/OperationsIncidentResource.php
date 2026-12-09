<?php

namespace App\Http\Resources\API\Operations;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

final class OperationsIncidentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $data = (array) $this->resource;
        $services = $data['affected_services'] ?? null;
        if (is_string($services)) {
            $services = json_decode($services, true);
        }
        $data['affected_services'] = is_array($services) ? array_values($services) : [];

        return $data;
    }
}
