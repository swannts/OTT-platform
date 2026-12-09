<?php

namespace App\Http\Requests\API\Public;

use Illuminate\Foundation\Http\FormRequest;

class StoreVisitorAnalyticsRequest extends FormRequest
{
    private const EVENTS = [
        'page_view', 'content_view', 'playback_started', 'playback_progress', 'playback_completed',
        'registration_completed', 'subscription_completed',
    ];

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'event_id' => ['required', 'uuid'],
            'visitor_id' => ['required', 'uuid'],
            'event_name' => ['required', 'string', 'in:'.implode(',', self::EVENTS)],
            'path' => ['nullable', 'string', 'max:255', 'starts_with:/'],
            'content_type' => ['nullable', 'required_if:event_name,playback_started,playback_progress,playback_completed', 'string', 'in:movie,tvshow,episode,video,livetv'],
            'content_id' => ['nullable', 'required_if:event_name,playback_started,playback_progress,playback_completed', 'string', 'max:64'],
            'playback_session_id' => ['nullable', 'required_if:event_name,playback_started,playback_progress,playback_completed', 'uuid'],
            'progress_percent' => ['nullable', 'required_if:event_name,playback_progress,playback_completed', 'integer', 'between:0,100'],
        ];
    }
}
