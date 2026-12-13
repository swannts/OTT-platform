<?php

namespace App\Http\Requests\API\Operations;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class CreateOperationsIncidentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:180'],
            'summary' => ['required', 'string', 'max:3000'],
            'severity' => ['required', Rule::in(['low', 'medium', 'high', 'critical'])],
            'affected_services' => ['sometimes', 'array', 'max:10'],
            'affected_services.*' => ['string', Rule::in(['api', 'database', 'redis', 'laravel_queue', 'rabbitmq', 'go_worker', 'playback', 'media_processing', 'cdn', 'drm'])],
        ];
    }
}
