<?php

namespace App\Http\Resources\API\Operations;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

final class OperationsEventResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'event_code' => $this->event_code,
            'service' => $this->service,
            'severity' => $this->severity,
            'summary' => $this->summary,
            'occurrence_count' => $this->occurrence_count,
            'created_at' => $this->created_at,
        ];
    }
}
