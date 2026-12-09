<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Http\Requests\API\Public\StorePlaybackDiagnosticRequest;
use App\Support\Playback\PlaybackDiagnosticRecorder;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;

class PlaybackDiagnosticsController extends Controller
{
    public function store(StorePlaybackDiagnosticRequest $request, PlaybackDiagnosticRecorder $diagnostics): JsonResponse
    {
        $data = $request->validated();
        $token = $request->user()->currentAccessToken();
        abort_unless($token instanceof PersonalAccessToken, 401);
        $session = DB::table('playback_sessions')
            ->where('session_id', $data['session_id'])
            ->where('user_id', $request->user()->id)
            ->where('device_token_id', $token->getKey())
            ->whereNull('ended_at')
            ->where('expires_at', '>', now())
            ->first();
        abort_if(! $session, 404);
        $eventCode = isset($data['event_type']) ? 'playback.'.$data['event_type'] : 'playback.client_error.'.$data['error_code'];
        $diagnostics->record(
            $request->user(),
            $eventCode,
            $session->content_type,
            $session->content_id,
            $session->session_id,
            $data['duration_ms'] ?? null,
            $data['quality'] ?? null
        );

        return response()->json(['data' => ['recorded' => true]], 202);
    }
}
