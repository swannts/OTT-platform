<?php

declare(strict_types=1);

namespace App\Services\Analytics;

use App\Contracts\Repositories\EnterpriseAnalyticsRepositoryInterface;
use App\Contracts\Services\AnalyticsIngestionServiceInterface;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class AnalyticsIngestionService implements AnalyticsIngestionServiceInterface
{
    /** @var array<string, list<string>> */
    private const CLIENT_ALLOWED_EVENT_TYPES = [
        'content' => [
            'content_impression',
            'content_clicked',
            'content_detail_viewed',
            'content_watchlisted',
            'content_favorited',
            'recommendation_impression',
            'recommendation_clicked',
        ],
        'playback' => [
            'playback_requested',
            'playback_started',
            'playback_heartbeat',
            'playback_paused',
            'playback_resumed',
            'playback_seeked',
            'playback_buffering_started',
            'playback_buffering_ended',
            'playback_quality_changed',
            'playback_completed',
            'playback_ended',
            'playback_error',
        ],
        'search' => [
            'search_performed',
        ],
        'advertising' => [
            'advertisement_requested',
            'advertisement_delivery_authorized',
            'advertisement_impression',
            'advertisement_clicked',
            'advertisement_completed',
            'advertisement_skipped',
        ],
    ];

    /** @var list<string> */
    private const SESSION_REQUIRED_PLAYBACK_EVENTS = [
        'playback_started',
        'playback_heartbeat',
        'playback_paused',
        'playback_resumed',
        'playback_seeked',
        'playback_buffering_started',
        'playback_buffering_ended',
        'playback_quality_changed',
        'playback_completed',
        'playback_ended',
    ];

    public function __construct(
        private readonly EnterpriseAnalyticsRepositoryInterface $repository,
    ) {}

    public function issueAnonymousIdentity(?string $currentViewerKey = null): array
    {
        $now = now('UTC');
        $ttlDays = max(1, (int) config('analytics.anonymous_token_ttl_days', 90));
        $graceSeconds = max(0, (int) config('analytics.anonymous_token_grace_days', 7)) * 86400;
        $renewed = false;
        $id = null;

        if ($currentViewerKey !== null && trim($currentViewerKey) !== '') {
            $trimmed = trim($currentViewerKey);
            if (preg_match('/^anon_v2\.([0-9a-f-]{36})\.([0-9]+)\.([0-9a-f]{24})$/i', $trimmed, $m) === 1) {
                $expTs = (int) $m[2];
                $expected = substr(hash_hmac('sha256', "anon_v2|{$m[1]}|{$expTs}", $this->anonymousSalt()), 0, 24);
                if (hash_equals($expected, strtolower($m[3])) && ($expTs + $graceSeconds) >= $now->getTimestamp()) {
                    $id = $m[1];
                    $renewed = true;
                }
            } elseif (preg_match('/^anon_v1\.([0-9a-f-]{36})\.([0-9a-f]{24})$/i', $trimmed, $m) === 1) {
                $expected = substr(hash_hmac('sha256', 'anon_v1|'.$m[1], $this->anonymousSalt()), 0, 24);
                if (hash_equals($expected, strtolower($m[2]))) {
                    $id = $m[1];
                    $renewed = true;
                }
            }
        }

        $id ??= (string) Str::uuid7();
        $expiresAt = $now->copy()->addDays($ttlDays);
        $expTs = $expiresAt->getTimestamp();
        $sig = substr(hash_hmac('sha256', "anon_v2|{$id}|{$expTs}", $this->anonymousSalt()), 0, 24);

        return [
            'viewer_key' => "anon_v2.{$id}.{$expTs}.{$sig}",
            'issued_at' => $now->toIso8601String(),
            'expires_at' => $expiresAt->toIso8601String(),
            'renewed' => $renewed,
        ];
    }

    private function anonymousSalt(): string
    {
        return (string) (config('app.analytics_hmac_secret') ?: config('app.key'));
    }

    private function resolveAnonymousViewerKey(string $raw): ?string
    {
        $raw = trim($raw);
        if ($raw === '') {
            return null;
        }

        if (preg_match('/^anon_v2\.([0-9a-f-]{36})\.([0-9]+)\.([0-9a-f]{24})$/i', $raw, $m) === 1) {
            $expTs = (int) $m[2];
            if ($expTs < now('UTC')->getTimestamp()) {
                return null;
            }
            $expected = substr(hash_hmac('sha256', "anon_v2|{$m[1]}|{$expTs}", $this->anonymousSalt()), 0, 24);
            if (hash_equals($expected, strtolower($m[3]))) {
                return 'anon:'.hash_hmac('sha256', $m[1], $this->anonymousSalt());
            }

            return null;
        }

        if ((bool) config('analytics.allow_legacy_v1_anon_tokens', false)
            && preg_match('/^anon_v1\.([0-9a-f-]{36})\.([0-9a-f]{24})$/i', $raw, $m) === 1) {
            $expected = substr(hash_hmac('sha256', 'anon_v1|'.$m[1], $this->anonymousSalt()), 0, 24);
            if (hash_equals($expected, strtolower($m[2]))) {
                return 'anon:'.hash_hmac('sha256', $m[1], $this->anonymousSalt());
            }
        }

        return null;
    }

    public function ingestBatch(?User $actor, array $events, bool $analyticsConsentDenied = false): array
    {
        if ($analyticsConsentDenied || ($actor !== null && $this->hasRevokedAnalyticsConsent((int) $actor->getKey()))) {
            return [
                'accepted' => 0,
                'deduplicated' => 0,
                'rejected' => count($events),
                'consent_blocked' => true,
            ];
        }

        $sessionIds = collect($events)
            ->pluck('playback_session_id')
            ->filter()
            ->unique()
            ->values()
            ->all();

        $sessions = $this->repository->findPlaybackSessionMap($sessionIds);
        $actorProfileIds = $actor !== null
            ? DB::table('user_multi_profiles')->where('user_id', $actor->getKey())->whereNull('deleted_at')->pluck('id')->map(fn ($v) => (int) $v)->all()
            : [];
        $contentDurations = $this->resolveContentDurations($events);

        $now = now('UTC');
        $minAllowedAt = $now->copy()->subDays(30);
        $maxAllowedAt = $now->copy()->addMinutes(5);
        $rows = [];
        $rejected = 0;

        foreach ($events as $event) {
            $category = (string) ($event['event_category'] ?? '');
            $eventType = (string) ($event['event_type'] ?? '');

            if (! isset(self::CLIENT_ALLOWED_EVENT_TYPES[$category]) || ! in_array($eventType, self::CLIENT_ALLOWED_EVENT_TYPES[$category], true)) {
                $rejected++;
                continue;
            }

            if ($category === 'playback' && in_array($eventType, self::SESSION_REQUIRED_PLAYBACK_EVENTS, true) && empty($event['playback_session_id'])) {
                $rejected++;
                continue;
            }

            $occurredAt = Carbon::parse((string) $event['occurred_at'], 'UTC')->utc();
            if ($occurredAt->lt($minAllowedAt) || $occurredAt->gt($maxAllowedAt)) {
                $rejected++;
                continue;
            }

            $contentType = isset($event['content_type']) ? (string) $event['content_type'] : null;
            $contentId = isset($event['content_id']) && $event['content_id'] !== '' ? (string) $event['content_id'] : null;

            if ($contentType !== null && $contentId !== null) {
                $contentKey = $contentType.':'.$contentId;
                if (! array_key_exists($contentKey, $contentDurations)) {
                    $rejected++;
                    continue;
                }
                $maxDuration = $contentDurations[$contentKey];
                if ($maxDuration !== null && isset($event['position_seconds']) && (int) $event['position_seconds'] > ($maxDuration + 30)) {
                    $rejected++;
                    continue;
                }
            }

            $profileId = isset($event['profile_id']) ? (int) $event['profile_id'] : null;
            if ($profileId !== null) {
                if ($actor === null || ! in_array($profileId, $actorProfileIds, true)) {
                    $rejected++;
                    continue;
                }
            }

            $authoritativeMediaVersion = $event['media_version'] ?? 'v1';

            if (! empty($event['playback_session_id'])) {
                $session = $sessions->get($event['playback_session_id']);
                if (! $session) {
                    $rejected++;
                    continue;
                }

                if ($session->user_id !== null && ($actor === null || (int) $session->user_id !== (int) $actor->getKey())) {
                    $rejected++;
                    continue;
                }

                if ($session->user_id === null) {
                    if ($actor !== null) {
                        $rejected++;
                        continue;
                    }
                    $resolvedAnonForSession = $this->resolveAnonymousViewerKey((string) ($event['viewer_key'] ?? ''));
                    if ($resolvedAnonForSession === null) {
                        $rejected++;
                        continue;
                    }
                    $sessionViewerKey = (string) ($session->viewer_key ?? '');
                    // If session creation bound a viewer_key, enforce exact ownership;
                    // allow legacy/unpopulated anonymous sessions with a valid signed server token.
                    if ($sessionViewerKey !== '' && ! hash_equals($sessionViewerKey, $resolvedAnonForSession)) {
                        $rejected++;
                        continue;
                    }
                }

                if ($session->profile_id !== null && $profileId !== null && (int) $session->profile_id !== $profileId) {
                    $rejected++;
                    continue;
                }

                if ((string) $session->content_id !== (string) ($contentId ?? '')
                    || (string) $session->content_type !== (string) ($contentType ?? '')) {
                    $rejected++;
                    continue;
                }

                if (isset($session->media_version) && $session->media_version !== null && $session->media_version !== '') {
                    if (isset($event['media_version']) && $event['media_version'] !== '' && (string) $event['media_version'] !== (string) $session->media_version) {
                        $rejected++;
                        continue;
                    }
                    $authoritativeMediaVersion = (string) $session->media_version;
                }

                $appTz = (string) config('app.timezone', 'UTC');
                if ($session->created_at !== null) {
                    $createdUtc = Carbon::parse((string) $session->created_at, 'UTC');
                    $createdApp = Carbon::parse((string) $session->created_at, $appTz)->utc();
                    $earliestValid = $createdApp->lt($createdUtc) ? $createdApp : $createdUtc;
                    if ($occurredAt->lt($earliestValid->copy()->subSeconds(60))) {
                        $rejected++;
                        continue;
                    }
                }

                if ($session->ended_at !== null) {
                    $endedUtc = Carbon::parse((string) $session->ended_at, 'UTC');
                    $endedApp = Carbon::parse((string) $session->ended_at, $appTz)->utc();
                    $latestValid = $endedApp->gt($endedUtc) ? $endedApp : $endedUtc;
                    if ($occurredAt->gt($latestValid->copy()->addSeconds(120))) {
                        $rejected++;
                        continue;
                    }
                }
            }

            $watchedSeconds = isset($event['watched_seconds']) ? min(300, max(0, (int) $event['watched_seconds'])) : null;
            $positionSeconds = isset($event['position_seconds']) ? max(0, (int) $event['position_seconds']) : null;
            $bufferMs = isset($event['buffer_ms']) ? min(300000, max(0, (int) $event['buffer_ms'])) : null;

            $metadata = $event['metadata'] ?? null;
            if (is_array($metadata)) {
                $encodedMeta = json_encode($metadata);
                if ($encodedMeta === false || strlen($encodedMeta) > 4096) {
                    $rejected++;
                    continue;
                }
            } else {
                $encodedMeta = null;
            }

            if ($actor !== null) {
                $viewerKey = 'user:'.$actor->getKey();
            } else {
                $resolvedAnon = $this->resolveAnonymousViewerKey((string) ($event['viewer_key'] ?? ''));
                if ($resolvedAnon === null) {
                    $rejected++;
                    continue;
                }
                $viewerKey = $resolvedAnon;
            }

            $sanitizedSearchQuery = null;
            if (isset($event['search_query'])) {
                $q = preg_replace('/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i', '[redacted]', trim((string) $event['search_query'])) ?? '';
                $q = preg_replace('/(?:\+?\d[\d\s\-().]{6,}\d)/', '[redacted]', $q) ?? $q;
                $sanitizedSearchQuery = mb_substr(trim($q), 0, 160);
            }

            $rows[] = [
                'id' => (string) Str::uuid7(),
                'event_id' => $event['event_id'],
                'schema_version' => $event['schema_version'] ?? '1.0',
                'event_category' => $category,
                'event_type' => $eventType,
                'occurred_at' => $occurredAt,
                'received_at' => $now,
                'app_id' => $event['app_id'] ?? 'web',
                'app_version' => $event['app_version'] ?? null,
                'viewer_key' => $viewerKey,
                'user_id' => $actor?->getKey(),
                'profile_id' => $profileId,
                'playback_session_id' => $event['playback_session_id'] ?? null,
                'content_type' => $contentType,
                'content_id' => $contentId,
                'media_version' => $authoritativeMediaVersion,
                'device_class' => $event['device_class'] ?? null,
                'os_name' => $event['os_name'] ?? null,
                'browser_name' => $event['browser_name'] ?? null,
                'country_code' => isset($event['country_code']) ? strtoupper((string) $event['country_code']) : null,
                'division_name' => $event['division_name'] ?? null,
                'search_query' => $sanitizedSearchQuery,
                'search_results_count' => $event['search_results_count'] ?? null,
                'position_seconds' => $positionSeconds,
                'sequence_number' => isset($event['sequence_number']) ? max(0, (int) $event['sequence_number']) : null,
                'watched_seconds' => $watchedSeconds,
                'buffer_ms' => $bufferMs,
                'bitrate_kbps' => $event['bitrate_kbps'] ?? null,
                'resolution' => $event['resolution'] ?? null,
                'metadata' => $encodedMeta,
                'processed_at' => null,
                'is_server_verified' => false,
                'telemetry_source' => 'client',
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

    /**
     * Authoritative server-side event emission (payments, subscriptions, Live TV probes, media jobs).
     *
     * @param array<string, mixed> $event
     */
    public function recordServerEvent(array $event): bool
    {
        $now = now('UTC');
        $row = [
            'id' => (string) Str::uuid7(),
            'event_id' => (string) ($event['event_id'] ?? Str::uuid7()),
            'schema_version' => (string) ($event['schema_version'] ?? '1.0'),
            'event_category' => (string) $event['event_category'],
            'event_type' => (string) $event['event_type'],
            'occurred_at' => isset($event['occurred_at']) ? Carbon::parse((string) $event['occurred_at'], 'UTC') : $now,
            'received_at' => $now,
            'app_id' => (string) ($event['app_id'] ?? 'api'),
            'app_version' => $event['app_version'] ?? null,
            'viewer_key' => (string) ($event['viewer_key'] ?? (isset($event['user_id']) ? 'user:'.$event['user_id'] : 'system')),
            'user_id' => $event['user_id'] ?? null,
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
            'search_query' => null,
            'search_results_count' => null,
            'position_seconds' => $event['position_seconds'] ?? null,
            'watched_seconds' => $event['watched_seconds'] ?? null,
            'buffer_ms' => $event['buffer_ms'] ?? null,
            'bitrate_kbps' => $event['bitrate_kbps'] ?? null,
            'resolution' => $event['resolution'] ?? null,
            'metadata' => isset($event['metadata']) ? json_encode($event['metadata']) : null,
            'processed_at' => null,
            'is_server_verified' => true,
            'telemetry_source' => (string) ($event['telemetry_source'] ?? 'server'),
            'created_at' => $now,
        ];

        return $this->repository->insertAnalyticsEventsIgnore([$row]) > 0;
    }

    private function hasRevokedAnalyticsConsent(int $userId): bool
    {
        $row = DB::table('marketing_consents')
            ->where('user_id', $userId)
            ->where('channel', 'analytics')
            ->first(['consented']);

        return $row !== null && ! (bool) $row->consented;
    }

    /**
     * @param list<array<string, mixed>> $events
     * @return array<string, ?int>
     */
    private function resolveContentDurations(array $events): array
    {
        $byType = [];
        foreach ($events as $event) {
            if (! empty($event['content_type']) && ! empty($event['content_id'])) {
                $byType[(string) $event['content_type']][] = (string) $event['content_id'];
            }
        }

        $durations = [];

        $entIds = array_values(array_unique(array_merge($byType['movie'] ?? [], $byType['tvshow'] ?? [], $byType['trailer'] ?? [], $byType['clip'] ?? [])));
        if ($entIds !== []) {
            $rows = DB::table('entertainments')->whereIn('id', $entIds)->whereNull('deleted_at')->get(['id', 'type', 'duration']);
            foreach ($rows as $row) {
                $sec = $this->parseDurationToSeconds($row->duration);
                foreach (['movie', 'tvshow', 'trailer', 'clip'] as $t) {
                    $durations[$t.':'.$row->id] = $sec;
                }
            }
        }

        if (! empty($byType['episode'])) {
            $rows = DB::table('episodes')->whereIn('id', array_unique($byType['episode']))->whereNull('deleted_at')->get(['id', 'duration']);
            foreach ($rows as $row) {
                $durations['episode:'.$row->id] = $this->parseDurationToSeconds($row->duration);
            }
        }

        if (! empty($byType['video'])) {
            $rows = DB::table('videos')->whereIn('id', array_unique($byType['video']))->whereNull('deleted_at')->get(['id', 'duration']);
            foreach ($rows as $row) {
                $durations['video:'.$row->id] = $this->parseDurationToSeconds($row->duration);
            }
        }

        if (! empty($byType['livetv'])) {
            $ids = DB::table('live_tv_channel')->whereIn('id', array_unique($byType['livetv']))->whereNull('deleted_at')->pluck('id');
            foreach ($ids as $id) {
                $durations['livetv:'.$id] = null;
            }
        }

        if (! empty($byType['season'])) {
            $ids = DB::table('seasons')->whereIn('id', array_unique($byType['season']))->whereNull('deleted_at')->pluck('id');
            foreach ($ids as $id) {
                $durations['season:'.$id] = null;
            }
        }

        return $durations;
    }

    private function parseDurationToSeconds(mixed $raw): ?int
    {
        if ($raw === null || $raw === '') {
            return null;
        }
        if (is_numeric($raw)) {
            $val = (int) $raw;

            return $val > 0 ? ($val > 600 ? $val : $val * 60) : null;
        }
        $parts = array_map('intval', explode(':', trim((string) $raw)));
        if (count($parts) === 3) {
            return ($parts[0] * 3600) + ($parts[1] * 60) + $parts[2];
        }
        if (count($parts) === 2) {
            return ($parts[0] * 60) + $parts[1];
        }

        return null;
    }
}
