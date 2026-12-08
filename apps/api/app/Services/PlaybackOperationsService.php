<?php

namespace App\Services;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class PlaybackOperationsService
{
    public function inspect(int $hours, ?string $eventCode, int $perPage): array
    {
        $now = now('UTC');
        $from = $now->copy()->subHours($hours);
        $eventTableAvailable = Schema::hasTable('playback_diagnostic_events');
        $base = $eventTableAvailable ? DB::table('playback_diagnostic_events')->whereBetween('occurred_at', [$from, $now]) : null;
        $counts = $base
            ? (clone $base)->select('event_code', DB::raw('count(*) as event_count'))
                ->groupBy('event_code')->orderByDesc('event_count')->limit(30)->get()
            : collect();
        $summary = $this->summary($from, $now);
        $viewerTrend = $this->viewerTrend($now);

        if ($base) {
            $query = clone $base;
            if ($eventCode !== null) {
                $query->where('event_code', $eventCode);
            }
            $columns = ['id', 'event_code', 'content_type', 'content_id', 'occurred_at'];
            if (Schema::hasColumn('playback_diagnostic_events', 'duration_ms')) $columns[] = 'duration_ms';
            if (Schema::hasColumn('playback_diagnostic_events', 'quality')) $columns[] = 'quality';
            /** @var LengthAwarePaginator $records */
            $records = $query->select($columns)->orderByDesc('occurred_at')->orderByDesc('id')->paginate($perPage);
            $recordData = $records->getCollection()->map(static fn (object $event): array => [
                'event_code' => $event->event_code,
                'content_type' => $event->content_type,
                'content_id' => $event->content_id,
                'occurred_at' => $event->occurred_at,
                'duration_ms' => $event->duration_ms ?? null,
                'quality' => $event->quality ?? null,
            ])->values();
            $meta = [
                'current_page' => $records->currentPage(),
                'last_page' => $records->lastPage(),
                'per_page' => $records->perPage(),
                'total' => $records->total(),
            ];
        } else {
            $recordData = collect();
            $meta = ['current_page' => 1, 'last_page' => 1, 'per_page' => $perPage, 'total' => 0];
        }

        return [
            'window_hours' => $hours,
            'events' => $counts,
            'summary' => $summary,
            'viewer_trend' => $viewerTrend,
            'records' => $recordData,
            'meta' => $meta,
        ];
    }

    private function summary(\Illuminate\Support\Carbon $from, \Illuminate\Support\Carbon $now): array
    {
        $eventTableAvailable = Schema::hasTable('playback_diagnostic_events');
        $outcome = null;
        $latency = null;
        $rebufferEvents = null;
        $clientErrors = null;

        if ($eventTableAvailable) {
            $outcomes = DB::table('playback_diagnostic_events')
                ->whereBetween('occurred_at', [$from, $now])
                ->whereNotNull('session_id')
                ->whereIn('event_code', ['playback.started', 'playback.startup_failed'])
                ->select('session_id')
                ->selectRaw("MAX(CASE WHEN event_code = 'playback.started' THEN 1 ELSE 0 END) AS did_start")
                ->selectRaw("MAX(CASE WHEN event_code = 'playback.startup_failed' THEN 1 ELSE 0 END) AS did_fail")
                ->groupBy('session_id');

            $outcome = DB::query()->fromSub($outcomes, 'session_outcomes')->selectRaw(
                'SUM(CASE WHEN did_start = 1 AND did_fail = 0 THEN 1 ELSE 0 END) AS successful_sessions, '.
                'SUM(CASE WHEN did_start = 0 AND did_fail = 1 THEN 1 ELSE 0 END) AS failed_sessions, '.
                'SUM(CASE WHEN did_start = 1 AND did_fail = 1 THEN 1 ELSE 0 END) AS ambiguous_sessions'
            )->first();

            if (Schema::hasColumn('playback_diagnostic_events', 'duration_ms')) {
                $latency = DB::table('playback_diagnostic_events')->whereBetween('occurred_at', [$from, $now])
                    ->where('event_code', 'playback.started')->whereNotNull('duration_ms')
                    ->selectRaw('AVG(duration_ms) AS average_ms, COUNT(*) AS sample_count')->first();
            }
            $rebufferEvents = DB::table('playback_diagnostic_events')->whereBetween('occurred_at', [$from, $now])
                ->where('event_code', 'playback.rebuffered')->count();
            $clientErrors = DB::table('playback_diagnostic_events')->whereBetween('occurred_at', [$from, $now])
                ->where('event_code', 'like', 'playback.client_error.%')->count();
        }

        $successful = (int) ($outcome->successful_sessions ?? 0);
        $failed = (int) ($outcome->failed_sessions ?? 0);
        $knownOutcomes = $successful + $failed;
        $sessionTableAvailable = Schema::hasTable('playback_sessions');
        $active = $sessionTableAvailable
            ? DB::table('playback_sessions')->whereNull('ended_at')->where('expires_at', '>', $now)
                ->selectRaw('COUNT(*) AS active_sessions, COUNT(DISTINCT user_id) AS active_accounts')->first()
            : null;

        return [
            'as_of' => $now->toIso8601String(),
            'active_sessions' => $sessionTableAvailable ? (int) $active->active_sessions : null,
            'active_accounts' => $sessionTableAvailable ? (int) $active->active_accounts : null,
            'active_session_source' => $sessionTableAvailable ? 'server playback sessions with an unexpired heartbeat lease' : 'unavailable',
            'startup_success_rate_percent' => $knownOutcomes > 0 ? round(($successful / $knownOutcomes) * 100, 1) : null,
            'startup_failure_rate_percent' => $knownOutcomes > 0 ? round(($failed / $knownOutcomes) * 100, 1) : null,
            'startup_successful_sessions' => $successful,
            'startup_failed_sessions' => $failed,
            'startup_ambiguous_sessions_excluded' => (int) ($outcome->ambiguous_sessions ?? 0),
            'startup_outcome_sessions' => $knownOutcomes,
            'startup_outcome_source' => $eventTableAvailable ? 'client-reported session outcomes; sessions reporting both outcomes are excluded' : 'unavailable',
            'average_startup_ms' => isset($latency->average_ms) ? round((float) $latency->average_ms, 1) : null,
            'startup_latency_samples' => (int) ($latency->sample_count ?? 0),
            'rebuffer_events' => $rebufferEvents,
            'client_error_events' => $clientErrors,
        ];
    }

    /** @return list<array{date:string, sessions:int, accounts:int}> */
    private function viewerTrend(\Illuminate\Support\Carbon $now): array
    {
        if (! Schema::hasTable('playback_sessions')) {
            return [];
        }

        $firstDay = $now->copy()->startOfDay()->subDays(6);
        $daily = DB::table('playback_sessions')->where('created_at', '>=', $firstDay)
            ->where('created_at', '<=', $now)
            ->selectRaw('DATE(created_at) AS day, COUNT(*) AS sessions, COUNT(DISTINCT user_id) AS accounts')
            ->groupByRaw('DATE(created_at)')->get()->keyBy('day');

        $trend = [];
        for ($offset = 0; $offset < 7; $offset++) {
            $date = $firstDay->copy()->addDays($offset)->toDateString();
            $row = $daily->get($date);
            $trend[] = ['date' => $date, 'sessions' => (int) ($row->sessions ?? 0), 'accounts' => (int) ($row->accounts ?? 0)];
        }

        return $trend;
    }
}
