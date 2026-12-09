<?php

namespace App\Http\Requests\API\Public;

use Illuminate\Foundation\Http\FormRequest;

class TrackAdEventRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'delivery_id' => ['required', 'uuid'],
            'campaign_id' => ['required', 'uuid', 'exists:ad_display_campaigns,id'],
            'event_type' => ['required', 'in:impression,completion,click'],
            'consent_verified' => ['required', 'boolean'],
        ];
    }
}
