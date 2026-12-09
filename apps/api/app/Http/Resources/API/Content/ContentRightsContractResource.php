<?php

namespace App\Http\Resources\API\Content;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

final class ContentRightsContractResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $territories = json_decode((string) $this->territory_codes, true);

        return [
            'id' => (int) $this->id,
            'content_type' => $this->content_type,
            'content_id' => $this->content_id,
            'licensor' => $this->licensor,
            'contract_reference' => $this->contract_reference,
            'rights_start_date' => $this->rights_start_date,
            'rights_end_date' => $this->rights_end_date,
            'territory_codes' => is_array($territories) ? $territories : [],
            'document_attached' => (bool) $this->document_path,
            'status' => $this->status,
            'notes' => $this->notes,
            'created_at' => $this->created_at,
        ];
    }
}
