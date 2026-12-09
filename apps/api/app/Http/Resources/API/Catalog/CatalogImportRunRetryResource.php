<?php

namespace App\Http\Resources\API\Catalog;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

final class CatalogImportRunRetryResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'status' => $this->status,
            'attempts' => (int) $this->attempts,
            'manual_retry_count' => (int) $this->manual_retry_count,
            'error_code' => $this->error_code,
        ];
    }
}
