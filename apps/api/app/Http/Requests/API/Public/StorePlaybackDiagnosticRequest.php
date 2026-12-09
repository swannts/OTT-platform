<?php

namespace App\Http\Requests\API\Public;

use Illuminate\Foundation\Http\FormRequest;

class StorePlaybackDiagnosticRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'session_id' => ['required', 'uuid'],
            'error_code' => ['required_without:event_type', 'in:network_error,decoder_error,manifest_error,license_error,unknown_error'],
            'event_type' => ['sometimes', 'in:startup_failed,started,rebuffered,quality_changed'],
            'duration_ms' => ['sometimes', 'integer', 'min:0', 'max:120000'],
            'quality' => ['sometimes', 'string', 'in:auto,480p,720p,1080p,1440p,2160p'],
        ];
    }
}
