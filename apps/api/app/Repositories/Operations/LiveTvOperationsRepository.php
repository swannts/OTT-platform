<?php

namespace App\Repositories\Operations;

use App\Contracts\Repositories\LiveTvOperationsRepositoryInterface;
use App\Models\AdminAuditLog;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Modules\LiveTV\Models\LiveTvCategory;
use Modules\LiveTV\Models\LiveTvChannel;
use Modules\LiveTV\Models\TvChannelStreamContentMapping;

final class LiveTvOperationsRepository implements LiveTvOperationsRepositoryInterface
{
    public function listChannels(): EloquentCollection
    {
        return LiveTvChannel::query()->with('TvChannelStreamContentMappings')->orderBy('name')->get();
    }

    public function getFutureScheduleCounts(Collection $channelIds): Collection
    {
        return DB::table('live_tv_program_schedules')
            ->whereIn('channel_id', $channelIds)
            ->where('ends_at', '>=', now())
            ->selectRaw('channel_id, COUNT(*) as total')
            ->groupBy('channel_id')
            ->pluck('total', 'channel_id');
    }

    public function findChannelOrFail(string $channelId, bool $withTrashed = false, bool $withMapping = false, bool $lock = false): LiveTvChannel
    {
        $query = LiveTvChannel::query();
        if ($withTrashed) {
            $query->withTrashed();
        }
        if ($withMapping) {
            $query->with('TvChannelStreamContentMappings');
        }
        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->whereKey($channelId)->firstOrFail();
    }

    public function paginateProbeHistory(string $channelId, int $perPage): LengthAwarePaginator
    {
        return AdminAuditLog::query()
            ->with('actor:id,first_name,last_name')
            ->where('resource_type', LiveTvChannel::class)
            ->where('resource_id', $channelId)
            ->whereIn('action', ['livetv.channel.probed', 'livetv.channel.probe_rejected'])
            ->orderByDesc('id')
            ->paginate($perPage, ['id', 'actor_id', 'action', 'after_values', 'outcome', 'created_at']);
    }

    public function listCategories(): EloquentCollection
    {
        return LiveTvCategory::query()->orderBy('name')->get(['id', 'name', 'slug', 'status']);
    }

    public function upsertStreamMapping(string $channelId, array $fields): void
    {
        TvChannelStreamContentMapping::query()->updateOrCreate(
            ['tv_channel_id' => $channelId],
            $fields
        );
    }

    public function paginateSchedules(array $filters): LengthAwarePaginator
    {
        $query = DB::table('live_tv_program_schedules as schedules')
            ->join('live_tv_channel as channels', 'channels.id', '=', 'schedules.channel_id')
            ->whereNull('channels.deleted_at')
            ->select(['schedules.*', 'channels.name as channel_name']);

        if (! empty($filters['channel_id'])) {
            $query->where('schedules.channel_id', $filters['channel_id']);
        }
        if (! empty($filters['from'])) {
            $query->where('schedules.ends_at', '>=', $filters['from']);
        }
        if (! empty($filters['to'])) {
            $query->where('schedules.starts_at', '<=', $filters['to']);
        }
        if (! empty($filters['status'])) {
            $query->where('schedules.status', $filters['status']);
        }

        return $query->orderBy('schedules.starts_at')->paginate((int) ($filters['per_page'] ?? 50));
    }

    public function hasOverlappingSchedule(string $channelId, string $startsAt, string $endsAt, ?int $exceptId = null): bool
    {
        return DB::table('live_tv_program_schedules')
            ->where('channel_id', $channelId)
            ->whereNotIn('status', ['cancelled'])
            ->where('starts_at', '<', $endsAt)
            ->where('ends_at', '>', $startsAt)
            ->when($exceptId, fn ($query) => $query->where('id', '!=', $exceptId))
            ->exists();
    }

    public function insertSchedule(array $attributes): int
    {
        return DB::table('live_tv_program_schedules')->insertGetId($attributes);
    }

    public function findScheduleById(int $scheduleId, bool $lock = false): ?object
    {
        $query = DB::table('live_tv_program_schedules')->where('id', $scheduleId);
        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->first();
    }

    public function updateSchedule(int $scheduleId, array $attributes): void
    {
        DB::table('live_tv_program_schedules')->where('id', $scheduleId)->update($attributes);
    }
}
