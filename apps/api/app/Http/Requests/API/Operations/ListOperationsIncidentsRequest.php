<?php

namespace App\Http\Requests\API\Operations;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class ListOperationsIncidentsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'status' => ['sometimes', Rule::in(['open', 'acknowledged', 'resolved'])],
            'severity' => ['sometimes', Rule::in(['low', 'medium', 'high', 'critical'])],
            'service' => ['sometimes', Rule::in(['api', 'database', 'redis', 'laravel_queue', 'rabbitmq', 'go_worker', 'playback', 'media_processing', 'cdn', 'drm'])],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ];
    }
}
