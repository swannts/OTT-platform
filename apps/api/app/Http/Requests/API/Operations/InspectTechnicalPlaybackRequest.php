<?php

namespace App\Http\Requests\API\Operations;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class InspectTechnicalPlaybackRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'hours' => ['sometimes', 'integer', Rule::in([24, 72, 168])],
            'event_code' => [
                'sometimes',
                'string',
                'max:48',
                Rule::in([
                    'playback.startup_failed',
                    'playback.started',
                    'playback.rebuffered',
                    'playback.quality_changed',
                    'playback.client_error.network_error',
                    'playback.client_error.decoder_error',
                    'playback.client_error.manifest_error',
                    'playback.client_error.license_error',
                    'playback.client_error.unknown_error',
                ]),
            ],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ];
    }
}
