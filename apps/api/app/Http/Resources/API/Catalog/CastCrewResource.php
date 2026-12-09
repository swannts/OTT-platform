<?php

namespace App\Http\Resources\API\Catalog;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\CastCrew\Models\CastCrew;

/** @mixin CastCrew */
class CastCrewResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        /** @var CastCrew $member */
        $member = $this->resource;

        return [
            'id' => (string) $member->getKey(),
            'name' => $member->name,
            'type' => $member->type,
            'file_url' => $member->file_url,
            'tmdb_id' => $member->tmdb_id,
            'bio' => $member->bio,
            'place_of_birth' => $member->place_of_birth,
            'dob' => $member->dob,
            'designation' => $member->designation,
            'status' => (bool) $member->status,
            'updated_at' => $member->updated_at?->toIso8601String(),
        ];
    }
}
