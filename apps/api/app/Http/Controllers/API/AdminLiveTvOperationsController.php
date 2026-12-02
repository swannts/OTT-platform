<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Support\Rbac\AdminAuditLogger;
use App\Support\Rbac\ExplicitPermission;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\LiveTV\Models\LiveTvChannel;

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
}
