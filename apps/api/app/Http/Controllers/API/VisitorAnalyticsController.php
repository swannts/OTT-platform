<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class VisitorAnalyticsController extends Controller
{
    private const EVENTS = [
        'page_view', 'content_view', 'playback_started', 'playback_progress', 'playback_completed',
        'registration_completed', 'subscription_completed',
    ];

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'event_id' => ['required', 'uuid'],
            'visitor_id' => ['required', 'uuid'],
            'event_name' => ['required', 'string', 'in:'.implode(',', self::EVENTS)],
            'path' => ['nullable', 'string', 'max:255', 'starts_with:/'],
            'content_type' => ['nullable', 'required_if:event_name,playback_started,playback_progress,playback_completed', 'string', 'in:movie,tvshow,episode,video,livetv'],
            'content_id' => ['nullable', 'required_if:event_name,playback_started,playback_progress,playback_completed', 'string', 'max:64'],
            'playback_session_id' => ['nullable', 'required_if:event_name,playback_started,playback_progress,playback_completed', 'uuid'],
            'progress_percent' => ['nullable', 'required_if:event_name,playback_progress,playback_completed', 'integer', 'between:0,100'],
        ]);

        if ($data['event_name'] === 'playback_progress') {
            abort_unless(in_array((int) $data['progress_percent'], [25, 50, 75], true), 422, 'Playback progress must be a supported milestone.');
        }
        if ($data['event_name'] === 'playback_completed') {
            abort_unless((int) $data['progress_percent'] >= 90, 422, 'Playback completion requires at least 90 percent progress.');
        }

        if (isset($data['playback_session_id'])) {
            $session = DB::table('playback_sessions')->where('session_id', $data['playback_session_id'])->first(['content_id', 'content_type']);
            abort_unless(
                $session
                && (string) $session->content_id === (string) $data['content_id']
                && $session->content_type === $data['content_type'],
                422,
                'The playback event does not match an authorized playback session.'
            );
        }

        DB::table('visitor_analytics_events')->insertOrIgnore([
            'event_id' => $data['event_id'],
            'visitor_id' => $data['visitor_id'],
            'event_name' => $data['event_name'],
            'path' => $data['path'] ?? null,
            'content_type' => $data['content_type'] ?? null,
            'content_id' => $data['content_id'] ?? null,
            'playback_session_id' => $data['playback_session_id'] ?? null,
            'progress_percent' => $data['progress_percent'] ?? null,
            'occurred_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json(['data' => ['recorded' => true]], 202);
    }
}
