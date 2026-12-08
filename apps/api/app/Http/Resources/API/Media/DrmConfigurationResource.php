<?php

namespace App\Http\Resources\API\Media;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin array<string, mixed> */
class DrmConfigurationResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'provider' => $this->resource['provider'],
            'license_server_configured' => (bool) $this->resource['license_server_configured'],
            'certificate_url_configured' => (bool) $this->resource['certificate_url_configured'],
            'key_material_configured' => (bool) $this->resource['key_material_configured'],
        ];
    }
}
