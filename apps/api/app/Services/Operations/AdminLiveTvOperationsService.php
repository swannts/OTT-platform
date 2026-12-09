<?php

namespace App\Services\Operations;

use App\Contracts\Repositories\LiveTvOperationsRepositoryInterface;
use App\Contracts\Services\AdminLiveTvOperationsServiceInterface;
use App\Models\AdminAuditLog;
use App\Models\User;
use App\Support\Rbac\AdminAuditLogger;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Modules\LiveTV\Models\LiveTvChannel;

final class AdminLiveTvOperationsService implements AdminLiveTvOperationsServiceInterface
{
    public function __construct(
        private readonly LiveTvOperationsRepositoryInterface $repository,
        private readonly AdminAuditLogger $audit,
    ) {}

    public function listChannels(): array
    {
        $channels = $this->repository->listChannels();
        $scheduleCounts = $this->repository->getFutureScheduleCounts($channels->map(fn ($channel) => (string) $channel->getKey()));

        return [
            'channels' => $channels,
            'schedule_counts' => $scheduleCounts,
        ];
    }

    public function probeHistory(string $channelId, int $perPage): LengthAwarePaginator
    {
        $this->repository->findChannelOrFail($channelId, true);
        $page = $this->repository->paginateProbeHistory($channelId, $perPage);

        $page->through(static function (AdminAuditLog $event): array {
            $details = is_array($event->after_values) ? $event->after_values : [];
            $actorName = trim(implode(' ', array_filter([
                $event->actor?->first_name,
                $event->actor?->last_name,
            ])));

            return [
                'id' => (int) $event->id,
                'outcome' => $event->outcome,
                'result' => [
                    'reachable' => array_key_exists('reachable', $details) ? (bool) $details['reachable'] : null,
                    'http_status' => isset($details['http_status']) ? (int) $details['http_status'] : null,
                    'latency_ms' => isset($details['latency_ms']) ? (int) $details['latency_ms'] : null,
                    'hls_manifest_detected' => array_key_exists('hls_manifest_detected', $details) ? (bool) $details['hls_manifest_detected'] : null,
                    'reason' => isset($details['reason']) ? (string) $details['reason'] : null,
                ],
                'checked_by' => $actorName !== '' ? $actorName : null,
                'checked_at' => $event->created_at?->toIso8601String(),
            ];
        });

        return $page;
    }

    public function listCategories(): EloquentCollection
    {
        return $this->repository->listCategories();
    }

    public function createChannel(User $actor, array $data): LiveTvChannel
    {
        $channel = DB::transaction(function () use ($data, $actor): LiveTvChannel {
            $channel = new LiveTvChannel();
            $channel->fill([
                'name' => $data['name'],
                'name_bn' => $data['name_bn'] ?? null,
                'category_id' => $data['category_id'],
                'description' => $data['description'] ?? null,
                'description_bn' => $data['description_bn'] ?? null,
                'access' => $data['access'] ?? 'free',
                'plan_id' => $data['plan_id'] ?? null,
                'poster_url' => $data['poster_url'] ?? null,
                'poster_tv_url' => $data['poster_tv_url'] ?? null,
                'thumb_url' => $data['thumb_url'] ?? null,
                'status' => $data['status'] ?? true,
            ]);
            $channel->forceFill([
                'created_by' => $actor->getKey(),
                'updated_by' => $actor->getKey(),
            ])->save();

            $this->repository->upsertStreamMapping((string) $channel->getKey(), [
                'type' => $data['type'] ?? 't_url',
                'stream_type' => $data['stream_type'] ?? 'HLS',
                'embedded' => $data['embedded'] ?? null,
                'server_url' => $data['server_url'] ?? null,
                'server_url1' => $data['server_url1'] ?? null,
            ]);

            return $channel->fresh('TvChannelStreamContentMappings');
        }, 3);

        $this->audit->record($actor, 'livetv.channel.created', LiveTvChannel::class, (string) $channel->getKey(), null, $this->channelPayload($channel));

        return $channel;
    }

    public function updateChannel(User $actor, string $channelId, array $data): LiveTvChannel
    {
        $item = $this->repository->findChannelOrFail($channelId, false, true);
        $before = $this->channelPayload($item);

        $updated = DB::transaction(function () use ($item, $data, $actor): LiveTvChannel {
            $channelFields = array_intersect_key($data, array_flip([
                'name', 'name_bn', 'category_id', 'description', 'description_bn',
                'access', 'plan_id', 'poster_url', 'poster_tv_url', 'thumb_url', 'status',
            ]));
            if ($channelFields !== []) {
                $item->fill($channelFields);
            }
            $item->forceFill(['updated_by' => $actor->getKey()])->save();

            $streamFields = array_intersect_key($data, array_flip([
                'type', 'stream_type', 'embedded', 'server_url', 'server_url1',
            ]));
            if ($streamFields !== []) {
                $this->repository->upsertStreamMapping((string) $item->getKey(), $streamFields);
            }

            return $item->fresh('TvChannelStreamContentMappings');
        }, 3);

        $this->audit->record($actor, 'livetv.channel.updated', LiveTvChannel::class, $channelId, $before, $this->channelPayload($updated));

        return $updated;
    }

    public function deleteChannel(User $actor, string $channelId): void
    {
        $item = $this->repository->findChannelOrFail($channelId, false, true);
        $before = $this->channelPayload($item);
        $item->forceFill(['updated_by' => $actor->getKey()])->save();
        $item->delete();

        $this->audit->record($actor, 'livetv.channel.deleted', LiveTvChannel::class, $channelId, $before, ['deleted' => true]);
    }

    public function probeChannel(User $actor, string $channelId): array
    {
        $item = $this->repository->findChannelOrFail($channelId, false, true);
        $url = trim((string) ($item->TvChannelStreamContentMappings?->server_url ?? ''));
        abort_if($url === '', 422, 'Channel has no stream server_url configured.');

        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        abort_unless(in_array($scheme, ['http', 'https'], true) && $host !== '' && ! isset($parts['user']) && ! isset($parts['pass']), 422, 'Stream URL must be a valid http or https URL.');
        $port = (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
        abort_unless($port >= 1 && $port <= 65535, 422, 'Stream URL port is invalid.');

        $resolvedIps = $this->resolvePublicHostIps($host);
        if ($resolvedIps === null) {
            $this->audit->record($actor, 'livetv.channel.probe_rejected', LiveTvChannel::class, (string) $item->getKey(), null, ['reason' => 'disallowed_address'], 'failure');
            abort(422, 'Stream URL resolves to a disallowed private, loopback, or reserved IP address.');
        }

        $checkedAt = now('UTC')->toIso8601String();
        if ($resolvedIps === []) {
            $this->audit->record($actor, 'livetv.channel.probed', LiveTvChannel::class, (string) $item->getKey(), null, ['reachable' => false, 'reason' => 'dns_resolution_empty']);

            return [
                'channel_id' => (string) $item->getKey(),
                'reachable' => false,
                'http_status' => null,
                'latency_ms' => null,
                'hls_manifest_detected' => false,
                'checked_at' => $checkedAt,
                'error' => 'DNS resolution returned no addresses.',
            ];
        }

        $curlOptions = [];
        if (! filter_var($host, FILTER_VALIDATE_IP)) {
            abort_unless(defined('CURLOPT_RESOLVE'), 503, 'Safe stream probe DNS pinning is unavailable.');
            $addresses = implode(',', array_map(static fn (string $ip): string => str_contains($ip, ':') ? '['.$ip.']' : $ip, $resolvedIps));
            $curlOptions[constant('CURLOPT_RESOLVE')] = ["{$host}:{$port}:{$addresses}"];
        }

        $start = hrtime(true);
        try {
            $response = Http::timeout(5)
                ->connectTimeout(5)
                ->withOptions(['allow_redirects' => false, 'proxy' => [], 'curl' => $curlOptions])
                ->withHeaders(['Range' => 'bytes=0-8191'])
                ->get($url);
        } catch (\Throwable) {
            $latencyMs = (int) round((hrtime(true) - $start) / 1_000_000);
            $this->audit->record($actor, 'livetv.channel.probed', LiveTvChannel::class, (string) $item->getKey(), null, [
                'reachable' => false, 'reason' => 'probe_failed_or_timed_out', 'latency_ms' => $latencyMs,
            ]);

            return [
                'channel_id' => (string) $item->getKey(),
                'reachable' => false,
                'http_status' => null,
                'latency_ms' => $latencyMs,
                'hls_manifest_detected' => false,
                'checked_at' => $checkedAt,
                'error' => 'Stream endpoint probe failed or timed out.',
            ];
        }

        $latencyMs = (int) round((hrtime(true) - $start) / 1_000_000);
        $status = $response->status();
        $body = substr($response->body(), 0, 8192);
        $contentType = strtolower((string) $response->header('Content-Type'));
        $hlsDetected = str_contains($body, '#EXTM3U') || str_contains($contentType, 'mpegurl');
        $this->audit->record($actor, 'livetv.channel.probed', LiveTvChannel::class, (string) $item->getKey(), null, [
            'reachable' => $status >= 200 && $status < 400,
            'http_status' => $status,
            'latency_ms' => $latencyMs,
            'hls_manifest_detected' => $hlsDetected,
        ]);

        return [
            'channel_id' => (string) $item->getKey(),
            'reachable' => $status >= 200 && $status < 400,
            'http_status' => $status,
            'latency_ms' => $latencyMs,
            'hls_manifest_detected' => $hlsDetected,
            'checked_at' => $checkedAt,
        ];
    }

    public function listSchedules(array $filters): LengthAwarePaginator
    {
        return $this->repository->paginateSchedules($filters);
    }

    public function createSchedule(User $actor, array $data): object
    {
        $id = DB::transaction(function () use ($data, $actor): int {
            $this->repository->findChannelOrFail($data['channel_id'], false, false, true);
            $this->assertNoOverlap($data['channel_id'], $data['starts_at'], $data['ends_at']);

            return $this->repository->insertSchedule($data + [
                'status' => 'scheduled',
                'created_by' => $actor->getKey(),
                'updated_by' => $actor->getKey(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }, 3);

        $this->audit->record($actor, 'livetv.schedule.created', 'live_tv_program_schedule', $id, null, $data);

        return $this->repository->findScheduleById($id);
    }

    public function updateSchedule(User $actor, int $scheduleId, array $data): object
    {
        [$before, $after] = DB::transaction(function () use ($data, $actor, $scheduleId): array {
            $before = $this->repository->findScheduleById($scheduleId, true);
            abort_if(! $before, 404);
            $this->repository->findChannelOrFail($data['channel_id'], false, false, true);
            $this->assertNoOverlap($data['channel_id'], $data['starts_at'], $data['ends_at'], $scheduleId);
            abort_unless(in_array($before->status, ['scheduled', 'live'], true), 409, 'Completed or cancelled EPG entries are immutable.');
            $this->repository->updateSchedule($scheduleId, $data + [
                'updated_by' => $actor->getKey(),
                'updated_at' => now(),
            ]);

            return [$before, $this->repository->findScheduleById($scheduleId)];
        }, 3);

        $this->audit->record($actor, 'livetv.schedule.updated', 'live_tv_program_schedule', $scheduleId, (array) $before, (array) $after);

        return $after;
    }

    public function updateChannelStatus(User $actor, string $channelId, array $data): LiveTvChannel
    {
        $item = $this->repository->findChannelOrFail($channelId);
        $before = (bool) $item->status;
        $item->forceFill(['status' => $data['status'], 'updated_by' => $actor->getKey()])->save();
        $this->audit->record(
            $actor,
            $data['status'] ? 'livetv.channel.restored' : 'livetv.channel.emergency_takedown',
            LiveTvChannel::class,
            $channelId,
            ['status' => $before],
            ['status' => (bool) $item->status, 'reason' => $data['reason']]
        );

        return $item;
    }

    public function transitionSchedule(User $actor, int $scheduleId, array $data): object
    {
        $item = $this->repository->findScheduleById($scheduleId);
        abort_if(! $item, 404);
        $allowed = match ($item->status) {
            'scheduled' => ['live', 'cancelled'],
            'live' => ['completed', 'cancelled'],
            default => [],
        };
        abort_unless(in_array($data['status'], $allowed, true), 409, 'That program status transition is not allowed.');
        if ($data['status'] === 'cancelled') {
            abort_unless(mb_strlen(trim($data['reason'] ?? '')) >= 5, 422, 'Provide a cancellation reason.');
        }

        $this->repository->updateSchedule($scheduleId, [
            'status' => $data['status'],
            'updated_by' => $actor->getKey(),
            'updated_at' => now(),
        ]);

        $after = $this->repository->findScheduleById($scheduleId);
        $this->audit->record(
            $actor,
            'livetv.schedule.status_changed',
            'live_tv_program_schedule',
            $scheduleId,
            ['status' => $item->status],
            ['status' => $after->status, 'reason' => $data['reason'] ?? null]
        );

        return $after;
    }

    private function assertNoOverlap(string $channel, string $startsAt, string $endsAt, ?int $except = null): void
    {
        if ($this->repository->hasOverlappingSchedule($channel, $startsAt, $endsAt, $except)) {
            throw ValidationException::withMessages(['starts_at' => ['This channel already has a scheduled program during that time.']]);
        }
    }

    private function channelPayload(LiveTvChannel $channel): array
    {
        $mapping = $channel->TvChannelStreamContentMappings;

        return [
            'id' => (string) $channel->getKey(),
            'name' => $channel->getRawOriginal('name'),
            'name_bn' => $channel->getRawOriginal('name_bn'),
            'slug' => $channel->slug,
            'category_id' => $channel->category_id,
            'access' => $channel->access,
            'plan_id' => $channel->plan_id,
            'poster_url' => $channel->poster_url,
            'poster_tv_url' => $channel->poster_tv_url,
            'status' => (bool) $channel->status,
            'stream_type' => $mapping?->stream_type,
            'server_url' => $mapping?->server_url,
            'stream_configured' => (bool) ($mapping?->server_url || $mapping?->embedded),
        ];
    }

    /**
     * @return list<string>|null
     */
    private function resolvePublicHostIps(string $host): ?array
    {
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return $this->isPublicIp($host) ? [$host] : null;
        }

        $ips = [];
        $records = @dns_get_record($host, DNS_A + DNS_AAAA);
        if (is_array($records)) {
            foreach ($records as $record) {
                $ip = $record['ip'] ?? $record['ipv6'] ?? null;
                if (is_string($ip) && $ip !== '') {
                    $ips[] = $ip;
                }
            }
        }

        if ($ips === []) {
            $fallback = @gethostbynamel($host);
            if (is_array($fallback)) {
                $ips = $fallback;
            }
        }

        $ips = array_values(array_unique($ips));
        foreach ($ips as $ip) {
            if (! $this->isPublicIp($ip)) {
                return null;
            }
        }

        return $ips;
    }

    private function isPublicIp(string $ip): bool
    {
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
    }
}
