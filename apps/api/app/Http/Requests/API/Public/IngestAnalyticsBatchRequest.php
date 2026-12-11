<?php

namespace App\Http\Requests\API\Public;

use App\Http\Requests\API\ApiFormRequest;

final class IngestAnalyticsBatchRequest extends ApiFormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'analytics_consent' => ['sometimes', 'boolean'],
            'events' => ['required', 'array', 'min:1', 'max:50'],
            'events.*.event_id' => ['required', 'uuid'],
            'events.*.schema_version' => ['sometimes', 'string', 'max:16'],
            'events.*.event_category' => ['required', 'string', 'in:content,playback,search,advertising'],
            'events.*.event_type' => ['required', 'string', 'max:48'],
            'events.*.occurred_at' => ['required', 'date'],
            'events.*.app_id' => ['sometimes', 'string', 'in:web,mobile,tv,admin'],
            'events.*.app_version' => ['sometimes', 'nullable', 'string', 'max:32'],
            'events.*.viewer_key' => ['required', 'string', 'max:128'],
            'events.*.profile_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'events.*.playback_session_id' => ['sometimes', 'nullable', 'uuid'],
            'events.*.content_type' => ['sometimes', 'nullable', 'string', 'in:movie,tvshow,season,episode,video,livetv,trailer,clip'],
            'events.*.content_id' => ['sometimes', 'nullable', 'string', 'max:64'],
            'events.*.media_version' => ['sometimes', 'nullable', 'string', 'max:64'],
            'events.*.device_class' => ['sometimes', 'nullable', 'string', 'max:32'],
            'events.*.os_name' => ['sometimes', 'nullable', 'string', 'max:32'],
            'events.*.browser_name' => ['sometimes', 'nullable', 'string', 'max:32'],
            'events.*.country_code' => ['sometimes', 'nullable', 'string', 'size:2'],
            'events.*.division_name' => ['sometimes', 'nullable', 'string', 'max:64'],
            'events.*.search_query' => ['sometimes', 'nullable', 'string', 'max:160'],
            'events.*.search_results_count' => ['sometimes', 'nullable', 'integer', 'min:0'],
            'events.*.position_seconds' => ['sometimes', 'nullable', 'integer', 'min:0'],
            'events.*.sequence_number' => ['sometimes', 'nullable', 'integer', 'min:0'],
            'events.*.watched_seconds' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:300'],
            'events.*.buffer_ms' => ['sometimes', 'nullable', 'integer', 'min:0'],
            'events.*.bitrate_kbps' => ['sometimes', 'nullable', 'integer', 'min:0'],
            'events.*.resolution' => ['sometimes', 'nullable', 'string', 'max:24'],
            'events.*.metadata' => ['sometimes', 'nullable', 'array'],
        ];
    }
}
