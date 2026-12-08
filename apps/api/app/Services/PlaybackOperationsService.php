<?php

namespace App\Services;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class PlaybackOperationsService
{
    public function inspect(int $hours, ?string $eventCode, int $perPage): array
    {
        $from = now()->subHours($hours);
        $base = DB::table('playback_diagnostic_events')->where('occurred_at', '>=', $from);
        $counts = (clone $base)->select('event_code', DB::raw('count(*) as event_count'))
            ->groupBy('event_code')->orderByDesc('event_count')->limit(30)->get();

        $query = clone $base;
        if ($eventCode !== null) {
            $query->where('event_code', $eventCode);
        }
        $columns = ['id', 'event_code', 'content_type', 'content_id', 'occurred_at'];
        if (Schema::hasColumn('playback_diagnostic_events', 'duration_ms')) $columns[] = 'duration_ms';
        if (Schema::hasColumn('playback_diagnostic_events', 'quality')) $columns[] = 'quality';
        /** @var LengthAwarePaginator $records */
        $records = $query->select($columns)->orderByDesc('occurred_at')->orderByDesc('id')->paginate($perPage);

        return [
            'window_hours' => $hours,
            'events' => $counts,
            'records' => $records->getCollection()->map(static fn (object $event): array => [
                'event_code' => $event->event_code,
                'content_type' => $event->content_type,
                'content_id' => $event->content_id,
                'occurred_at' => $event->occurred_at,
                'duration_ms' => $event->duration_ms ?? null,
                'quality' => $event->quality ?? null,
            ])->values(),
            'meta' => [
                'current_page' => $records->currentPage(),
                'last_page' => $records->lastPage(),
                'per_page' => $records->perPage(),
                'total' => $records->total(),
            ],
        ];
    }
}
