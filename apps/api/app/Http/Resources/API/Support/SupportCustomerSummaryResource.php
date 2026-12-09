<?php

namespace App\Http\Resources\API\Support;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

final class SupportCustomerSummaryResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => (int) $this->id,
            'name' => trim(($this->first_name ?? '').' '.($this->last_name ?? '')) ?: $this->username,
            'email' => $this->email,
            'status' => (int) $this->status,
            'banned' => (bool) $this->is_banned,
            'created_at' => $this->created_at,
        ];
    }
}
