<?php

namespace App\Http\Resources\API\Catalog;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

final class CatalogImportRunResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'entity_type' => $this->entity_type,
            'file_name' => $this->source_filename,
            'status' => $this->status,
            'attempts' => (int) $this->attempts,
            'manual_retry_count' => (int) $this->manual_retry_count,
            'total_rows' => $this->total_rows === null ? null : (int) $this->total_rows,
            'successful_rows' => $this->successful_rows === null ? null : (int) $this->successful_rows,
            'failed_rows' => $this->failed_rows === null ? null : (int) $this->failed_rows,
            'error_code' => $this->error_code,
            'queued_at' => $this->queued_at,
            'started_at' => $this->started_at,
            'finished_at' => $this->finished_at,
        ];
    }
}
