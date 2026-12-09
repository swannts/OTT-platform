<?php

namespace App\Http\Requests\API\Advertising;

use Illuminate\Validation\Rule;

final class CreateVastRevisionRequest extends SaveVastRevisionRequest
{
    public function rules(): array
    {
        return $this->snapshotRules() + [
            'campaign_public_id' => ['sometimes', 'nullable', 'uuid', Rule::exists('vast_ads_setting', 'public_id')->whereNull('deleted_at')],
        ];
    }
}
