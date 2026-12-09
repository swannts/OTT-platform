<?php

namespace App\Services\Analytics;

use App\Contracts\Repositories\EnterpriseAnalyticsRepositoryInterface;
use App\Contracts\Services\AnalyticsIngestionServiceInterface;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

final class AnalyticsIngestionService implements AnalyticsIngestionServiceInterface
{
    public function __construct(
        private readonly EnterpriseAnalyticsRepositoryInterface $repository,
    ) {}

    public function ingestBatch(?User $actor, array $events): array
    {
        $sessionIds = collect($events)
            ->pluck('playback_session_id')
            ->filter()
            ->unique()
            ->values()
            ->all();

        $sessions = $this->repository->findPlaybackSessionMap($sessionIds);
        $now = now('UTC');
        $rows = [];
        $rejected = 0;

        foreach ($events as $event) {
            if (($event['event_category'] ?? '') === 'financial') {
                $rejected++;
                continue;
            }

            if (! empty($event['playback_session_id'])) {
                $session = $sessions->get($event['playback_session_id']);
                if (! $session
                    || (string) $session->content_id !== (string) ($event['content_id'] ?? '')
                    || (string) $session->content_type !== (string) ($event['content_type'] ?? '')) {
                    $rejected++;
                    continue;
                }
            }

            $occurredAt = Carbon::parse((string) $event['occurred_at'], 'UTC');
            if ($occurredAt->gt($now->copy()->addMinutes(5))) {
                $occurredAt = $now->copy();
            }

            $watchedSeconds = isset($event['watched_seconds']) ? min(300, max(0, (int) $event['watched_seconds'])) : null;

            $rows[] = [
                'id' => (string) Str::uuid7(),
                'event_id' => $event['event_id'],
                'schema_version' => $event['schema_version'] ?? '1.0',
                'event_category' => $event['event_category'],
                'event_type' => $event['event_type'],
                'occurred_at' => $occurredAt,
                'received_at' => $now,
                'app_id' => $event['app_id'] ?? 'web',
                'app_version' => $event['app_version'] ?? null,
                'viewer_key' => $event['viewer_key'],
                'user_id' => $actor?->getKey(),
                'profile_id' => $event['profile_id'] ?? null,
                'playback_session_id' => $event['playback_session_id'] ?? null,
                'content_type' => $event['content_type'] ?? null,
                'content_id' => $event['content_id'] ?? null,
                'media_version' => $event['media_version'] ?? null,
                'device_class' => $event['device_class'] ?? null,
                'os_name' => $event['os_name'] ?? null,
                'browser_name' => $event['browser_name'] ?? null,
                'country_code' => isset($event['country_code']) ? strtoupper((string) $event['country_code']) : null,
                'division_name' => $event['division_name'] ?? null,
                'search_query' => isset($event['search_query']) ? mb_substr(trim((string) $event['search_query']), 0, 160) : null,
                'search_results_count' => $event['search_results_count'] ?? null,
                'position_seconds' => $event['position_seconds'] ?? null,
                'watched_seconds' => $watchedSeconds,
                'buffer_ms' => $event['buffer_ms'] ?? null,
                'bitrate_kbps' => $event['bitrate_kbps'] ?? null,
                'resolution' => $event['resolution'] ?? null,
                'metadata' => isset($event['metadata']) ? json_encode($event['metadata']) : null,
                'processed_at' => null,
                'created_at' => $now,
            ];
        }

        $inserted = $this->repository->insertAnalyticsEventsIgnore($rows);

        return [
            'accepted' => $inserted,
            'deduplicated' => count($rows) - $inserted,
            'rejected' => $rejected,
        ];
    }
}
