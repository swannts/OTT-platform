<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Support\Rbac\AdminAuditLogger;
use App\Support\Rbac\ExplicitPermission;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Modules\LiveTV\Models\LiveTvCategory;
use Modules\LiveTV\Models\LiveTvChannel;
use Modules\LiveTV\Models\TvChannelStreamContentMapping;

final class AdminLiveTvOperationsController extends Controller
{
    public function channels(Request $request): JsonResponse
    {
        $this->authorizePermission($request, 'operations.livetv.view');
        $channels = LiveTvChannel::query()->with('TvChannelStreamContentMappings')->orderBy('name')->get();
        $scheduleCounts = DB::table('live_tv_program_schedules')->whereIn('channel_id', $channels->map(fn ($channel) => (string) $channel->getKey()))
            ->where('ends_at', '>=', now())->selectRaw('channel_id, COUNT(*) as total')->groupBy('channel_id')->pluck('total', 'channel_id');
        $channels = $channels->map(fn (LiveTvChannel $channel): array => [
                'id' => (string) $channel->getKey(),
                'name' => $channel->getRawOriginal('name'),
                'name_bn' => $channel->getRawOriginal('name_bn'),
                'status' => (bool) $channel->status,
                'category_id' => $channel->category_id,
                'poster_url' => $channel->poster_url,
                'stream_configured' => (bool) ($channel->TvChannelStreamContentMappings?->server_url || $channel->TvChannelStreamContentMappings?->embedded),
                'schedule_count' => (int) ($scheduleCounts->get((string) $channel->getKey()) ?? 0),
            ]);

        return response()->json(['data' => $channels]);
    }

    public function probeHistory(Request $request, string $channel): JsonResponse
    {
        $this->authorizePermission($request, 'operations.livetv.view');
        LiveTvChannel::query()->withTrashed()->whereKey($channel)->firstOrFail();
        $filters = $request->validate([
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:50'],
        ]);

        $page = \App\Models\AdminAuditLog::query()
            ->with('actor:id,first_name,last_name')
            ->where('resource_type', LiveTvChannel::class)
            ->where('resource_id', $channel)
            ->whereIn('action', ['livetv.channel.probed', 'livetv.channel.probe_rejected'])
            ->orderByDesc('id')
            ->paginate($filters['per_page'] ?? 20, ['id', 'actor_id', 'action', 'after_values', 'outcome', 'created_at']);

        $page->through(static function (\App\Models\AdminAuditLog $event): array {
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
                    'hls_manifest_detected' => array_key_exists('hls_manifest_detected', $details)
                        ? (bool) $details['hls_manifest_detected'] : null,
                    'reason' => isset($details['reason']) ? (string) $details['reason'] : null,
                ],
                'checked_by' => $actorName !== '' ? $actorName : null,
                'checked_at' => $event->created_at?->toIso8601String(),
            ];
        });

        return response()->json($page);
    }

    public function categories(Request $request): JsonResponse
    {
        $this->authorizePermission($request, 'operations.livetv.view');
        $categories = LiveTvCategory::query()->orderBy('name')->get(['id', 'name', 'slug', 'status']);

        return response()->json([
            'data' => $categories->map(fn (LiveTvCategory $category): array => [
                'id' => (string) $category->getKey(),
                'name' => $category->name,
                'slug' => $category->slug,
                'status' => (bool) $category->status,
            ]),
        ]);
    }

    public function storeChannel(Request $request, AdminAuditLogger $audit): JsonResponse
    {
        $this->authorizeAnyPermission($request, ['operations.livetv.schedule.manage', 'content.create']);
        $data = $this->validateChannel($request, true);

        $channel = DB::transaction(function () use ($data, $request): LiveTvChannel {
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
                'created_by' => $request->user()->getKey(),
                'updated_by' => $request->user()->getKey(),
            ])->save();

            TvChannelStreamContentMapping::query()->create([
                'tv_channel_id' => (string) $channel->getKey(),
                'type' => $data['type'] ?? 't_url',
                'stream_type' => $data['stream_type'] ?? 'HLS',
                'embedded' => $data['embedded'] ?? null,
                'server_url' => $data['server_url'] ?? null,
                'server_url1' => $data['server_url1'] ?? null,
            ]);

            return $channel->fresh('TvChannelStreamContentMappings');
        }, 3);

        $audit->record($request->user(), 'livetv.channel.created', LiveTvChannel::class, (string) $channel->getKey(), null, $this->channelPayload($channel));

        return response()->json(['data' => $this->channelPayload($channel)], 201);
    }

    public function updateChannel(Request $request, string $channel, AdminAuditLogger $audit): JsonResponse
    {
        $this->authorizeAnyPermission($request, ['operations.livetv.schedule.manage', 'content.update']);
        $item = LiveTvChannel::query()->with('TvChannelStreamContentMappings')->whereKey($channel)->firstOrFail();
        $data = $this->validateChannel($request, false);
        $before = $this->channelPayload($item);

        $updated = DB::transaction(function () use ($item, $data, $request): LiveTvChannel {
            $channelFields = array_intersect_key($data, array_flip([
                'name', 'name_bn', 'category_id', 'description', 'description_bn',
                'access', 'plan_id', 'poster_url', 'poster_tv_url', 'thumb_url', 'status',
            ]));
            if ($channelFields !== []) {
                $item->fill($channelFields);
            }
            $item->forceFill(['updated_by' => $request->user()->getKey()])->save();

            $streamFields = array_intersect_key($data, array_flip([
                'type', 'stream_type', 'embedded', 'server_url', 'server_url1',
            ]));
            if ($streamFields !== []) {
                TvChannelStreamContentMapping::query()->updateOrCreate(
                    ['tv_channel_id' => (string) $item->getKey()],
                    $streamFields
                );
            }

            return $item->fresh('TvChannelStreamContentMappings');
        }, 3);

        $after = $this->channelPayload($updated);
        $audit->record($request->user(), 'livetv.channel.updated', LiveTvChannel::class, $channel, $before, $after);

        return response()->json(['data' => $after]);
    }

    public function destroyChannel(Request $request, string $channel, AdminAuditLogger $audit): JsonResponse
    {
        $this->authorizeAnyPermission($request, ['operations.livetv.schedule.manage', 'content.delete']);
        $item = LiveTvChannel::query()->with('TvChannelStreamContentMappings')->whereKey($channel)->firstOrFail();
        $before = $this->channelPayload($item);
        $item->forceFill(['updated_by' => $request->user()->getKey()])->save();
        $item->delete();

        $audit->record($request->user(), 'livetv.channel.deleted', LiveTvChannel::class, $channel, $before, ['deleted' => true]);

        return response()->json(['data' => ['id' => $channel, 'deleted' => true]]);
    }

    public function probeChannel(Request $request, string $channel, AdminAuditLogger $audit): JsonResponse
    {
        $this->authorizePermission($request, 'operations.livetv.view');
        $item = LiveTvChannel::query()->with('TvChannelStreamContentMappings')->whereKey($channel)->firstOrFail();
        $url = trim((string) ($item->TvChannelStreamContentMappings?->server_url ?? ''));
        abort_if($url === '', 422, 'Channel has no stream server_url configured.');

        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        abort_unless(in_array($scheme, ['http', 'https'], true) && $host !== '' && !isset($parts['user']) && !isset($parts['pass']), 422, 'Stream URL must be a valid http or https URL.');
        $port = (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
        abort_unless($port >= 1 && $port <= 65535, 422, 'Stream URL port is invalid.');

        $resolvedIps = $this->resolvePublicHostIps($host);
        if ($resolvedIps === null) {
            $audit->record($request->user(), 'livetv.channel.probe_rejected', LiveTvChannel::class, (string) $item->getKey(), null, ['reason' => 'disallowed_address'], 'failure');
            abort(422, 'Stream URL resolves to a disallowed private, loopback, or reserved IP address.');
        }

        $checkedAt = now('UTC')->toIso8601String();
        if ($resolvedIps === []) {
            $audit->record($request->user(), 'livetv.channel.probed', LiveTvChannel::class, (string) $item->getKey(), null, ['reachable' => false, 'reason' => 'dns_resolution_empty']);
            return response()->json([
                'data' => [
                    'channel_id' => (string) $item->getKey(),
                    'reachable' => false,
                    'http_status' => null,
                    'latency_ms' => null,
                    'hls_manifest_detected' => false,
                    'checked_at' => $checkedAt,
                    'error' => 'DNS resolution returned no addresses.',
                ],
            ]);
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
            $audit->record($request->user(), 'livetv.channel.probed', LiveTvChannel::class, (string) $item->getKey(), null, [
                'reachable' => false, 'reason' => 'probe_failed_or_timed_out', 'latency_ms' => $latencyMs,
            ]);

            return response()->json([
                'data' => [
                    'channel_id' => (string) $item->getKey(),
                    'reachable' => false,
                    'http_status' => null,
                    'latency_ms' => $latencyMs,
                    'hls_manifest_detected' => false,
                    'checked_at' => $checkedAt,
                    'error' => 'Stream endpoint probe failed or timed out.',
                ],
            ]);
        }

        $latencyMs = (int) round((hrtime(true) - $start) / 1_000_000);
        $status = $response->status();
        $body = substr($response->body(), 0, 8192);
        $contentType = strtolower((string) $response->header('Content-Type'));
        $hlsDetected = str_contains($body, '#EXTM3U') || str_contains($contentType, 'mpegurl');
        $audit->record($request->user(), 'livetv.channel.probed', LiveTvChannel::class, (string) $item->getKey(), null, [
            'reachable' => $status >= 200 && $status < 400, 'http_status' => $status,
            'latency_ms' => $latencyMs, 'hls_manifest_detected' => $hlsDetected,
        ]);

        return response()->json([
            'data' => [
                'channel_id' => (string) $item->getKey(),
                'reachable' => $status >= 200 && $status < 400,
                'http_status' => $status,
                'latency_ms' => $latencyMs,
                'hls_manifest_detected' => $hlsDetected,
                'checked_at' => $checkedAt,
            ],
        ]);
    }

    public function schedules(Request $request): JsonResponse
    {
        $this->authorizePermission($request, 'operations.livetv.view');
        $filters = $request->validate([
            'channel_id' => ['sometimes', 'string', 'max:64'],
            'from' => ['sometimes', 'date'], 'to' => ['sometimes', 'date', 'after:from'],
            'status' => ['sometimes', 'in:scheduled,live,completed,cancelled'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        $query = DB::table('live_tv_program_schedules as schedules')
            ->join('live_tv_channel as channels', 'channels.id', '=', 'schedules.channel_id')
            ->whereNull('channels.deleted_at')
            ->select(['schedules.*', 'channels.name as channel_name']);
        if (!empty($filters['channel_id'])) $query->where('schedules.channel_id', $filters['channel_id']);
        if (!empty($filters['from'])) $query->where('schedules.ends_at', '>=', $filters['from']);
        if (!empty($filters['to'])) $query->where('schedules.starts_at', '<=', $filters['to']);
        if (!empty($filters['status'])) $query->where('schedules.status', $filters['status']);

        return response()->json($query->orderBy('schedules.starts_at')->paginate($filters['per_page'] ?? 50));
    }

    public function createSchedule(Request $request, AdminAuditLogger $audit): JsonResponse
    {
        $this->authorizePermission($request, 'operations.livetv.schedule.manage');
        $data = $this->validateSchedule($request);
        $id = DB::transaction(function () use ($data, $request): int {
            LiveTvChannel::query()->whereKey($data['channel_id'])->lockForUpdate()->firstOrFail();
            $this->assertNoOverlap($data['channel_id'], $data['starts_at'], $data['ends_at']);
            return DB::table('live_tv_program_schedules')->insertGetId($data + [
                'status' => 'scheduled', 'created_by' => $request->user()->getKey(), 'updated_by' => $request->user()->getKey(),
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }, 3);
        $audit->record($request->user(), 'livetv.schedule.created', 'live_tv_program_schedule', $id, null, $data);

        return response()->json(['data' => DB::table('live_tv_program_schedules')->find($id)], 201);
    }

    public function updateSchedule(Request $request, int $schedule, AdminAuditLogger $audit): JsonResponse
    {
        $this->authorizePermission($request, 'operations.livetv.schedule.manage');
        $data = $this->validateSchedule($request);
        [$before, $after] = DB::transaction(function () use ($data, $request, $schedule): array {
            $before = DB::table('live_tv_program_schedules')->where('id', $schedule)->lockForUpdate()->first();
            abort_if(!$before, 404);
            LiveTvChannel::query()->whereKey($data['channel_id'])->lockForUpdate()->firstOrFail();
            $this->assertNoOverlap($data['channel_id'], $data['starts_at'], $data['ends_at'], $schedule);
            abort_unless(in_array($before->status, ['scheduled', 'live'], true), 409, 'Completed or cancelled EPG entries are immutable.');
            DB::table('live_tv_program_schedules')->where('id', $schedule)->update($data + ['updated_by' => $request->user()->getKey(), 'updated_at' => now()]);
            return [$before, DB::table('live_tv_program_schedules')->find($schedule)];
        }, 3);
        $audit->record($request->user(), 'livetv.schedule.updated', 'live_tv_program_schedule', $schedule, (array) $before, (array) $after);

        return response()->json(['data' => $after]);
    }

    public function updateChannelStatus(Request $request, string $channel, AdminAuditLogger $audit): JsonResponse
    {
        $this->authorizePermission($request, 'operations.livetv.takedown');
        $data = $request->validate(['status' => ['required', 'boolean'], 'reason' => ['required', 'string', 'min:8', 'max:500']]);
        $item = LiveTvChannel::query()->whereKey($channel)->firstOrFail();
        $before = (bool) $item->status;
        $item->forceFill(['status' => $data['status'], 'updated_by' => $request->user()->getKey()])->save();
        $audit->record($request->user(), $data['status'] ? 'livetv.channel.restored' : 'livetv.channel.emergency_takedown', LiveTvChannel::class, $channel,
            ['status' => $before], ['status' => (bool) $item->status, 'reason' => $data['reason']]);

        return response()->json(['data' => ['id' => $channel, 'status' => (bool) $item->status]]);
    }

    public function transitionSchedule(Request $request, int $schedule, AdminAuditLogger $audit): JsonResponse
    {
        $this->authorizePermission($request, 'operations.livetv.schedule.manage');
        $data = $request->validate(['status' => ['required', 'in:live,completed,cancelled'], 'reason' => ['nullable', 'string', 'max:500']]);
        $item = DB::table('live_tv_program_schedules')->where('id', $schedule)->first();
        abort_if(!$item, 404);
        $allowed = match ($item->status) {
            'scheduled' => ['live', 'cancelled'],
            'live' => ['completed', 'cancelled'],
            default => [],
        };
        abort_unless(in_array($data['status'], $allowed, true), 409, 'That program status transition is not allowed.');
        if ($data['status'] === 'cancelled') abort_unless(mb_strlen(trim($data['reason'] ?? '')) >= 5, 422, 'Provide a cancellation reason.');
        DB::table('live_tv_program_schedules')->where('id', $schedule)->update([
            'status' => $data['status'], 'updated_by' => $request->user()->getKey(), 'updated_at' => now(),
        ]);
        $after = DB::table('live_tv_program_schedules')->find($schedule);
        $audit->record($request->user(), 'livetv.schedule.status_changed', 'live_tv_program_schedule', $schedule,
            ['status' => $item->status], ['status' => $after->status, 'reason' => $data['reason'] ?? null]);
        return response()->json(['data' => $after]);
    }

    private function validateSchedule(Request $request): array
    {
        $data = $request->validate([
            'channel_id' => ['required', 'string', 'max:64', 'exists:live_tv_channel,id'],
            'title' => ['required', 'string', 'max:180'], 'title_bn' => ['nullable', 'string', 'max:180'],
            'description' => ['nullable', 'string', 'max:5000'], 'description_bn' => ['nullable', 'string', 'max:5000'],
            'program_type' => ['required', 'in:program,prayer,news,event,break'],
            'starts_at' => ['required', 'date'], 'ends_at' => ['required', 'date', 'after:starts_at'],
        ]);
        if (strtotime($data['ends_at']) - strtotime($data['starts_at']) > 86400) {
            throw ValidationException::withMessages(['ends_at' => ['An EPG entry cannot exceed 24 hours.']]);
        }

        return $data;
    }

    private function assertNoOverlap(string $channel, string $startsAt, string $endsAt, ?int $except = null): void
    {
        $overlap = DB::table('live_tv_program_schedules')->where('channel_id', $channel)
            ->whereNotIn('status', ['cancelled'])->where('starts_at', '<', $endsAt)->where('ends_at', '>', $startsAt)
            ->when($except, fn ($query) => $query->where('id', '!=', $except))->exists();
        if ($overlap) throw ValidationException::withMessages(['starts_at' => ['This channel already has a scheduled program during that time.']]);
    }

    private function authorizePermission(Request $request, string $permission): void
    {
        abort_unless(ExplicitPermission::allows($request->user(), $permission), 403);
    }

    /** @param list<string> $permissions */
    private function authorizeAnyPermission(Request $request, array $permissions): void
    {
        foreach ($permissions as $permission) {
            if (ExplicitPermission::allows($request->user(), $permission)) {
                return;
            }
        }
        abort(403);
    }

    private function validateChannel(Request $request, bool $creating): array
    {
        $req = $creating ? 'required' : 'sometimes';

        return $request->validate([
            'name' => [$req, 'string', 'max:180'],
            'name_bn' => ['nullable', 'string', 'max:180'],
            'category_id' => [$req, 'string', 'max:64', 'exists:live_tv_category,id'],
            'description' => ['nullable', 'string', 'max:5000'],
            'description_bn' => ['nullable', 'string', 'max:5000'],
            'access' => ['sometimes', Rule::in(['free', 'paid'])],
            'plan_id' => ['nullable', 'integer', 'exists:plan,id'],
            'poster_url' => ['nullable', 'string', 'max:1000'],
            'poster_tv_url' => ['nullable', 'string', 'max:1000'],
            'thumb_url' => ['nullable', 'string', 'max:1000'],
            'status' => ['sometimes', 'boolean'],
            'type' => ['sometimes', 'string', 'max:32'],
            'stream_type' => ['sometimes', 'string', Rule::in(['HLS', 'URL', 'Embedded', 'YouTubeLive'])],
            'embedded' => ['nullable', 'string', 'max:5000'],
            'server_url' => ['nullable', 'url:http,https', 'max:1000'],
            'server_url1' => ['nullable', 'url:http,https', 'max:1000'],
        ]);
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
     * Resolve host to IPs and reject if any resolved IP is private, loopback, or reserved.
     * Returns null when a disallowed IP is encountered, or list of validated public IPs.
     *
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
