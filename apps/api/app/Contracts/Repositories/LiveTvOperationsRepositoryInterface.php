<?php

namespace App\Contracts\Repositories;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Modules\LiveTV\Models\LiveTvChannel;

interface LiveTvOperationsRepositoryInterface
{
    public function listChannels(): EloquentCollection;

    public function getFutureScheduleCounts(Collection $channelIds): Collection;

    public function findChannelOrFail(string $channelId, bool $withTrashed = false, bool $withMapping = false, bool $lock = false): LiveTvChannel;

    public function paginateProbeHistory(string $channelId, int $perPage): LengthAwarePaginator;

    public function listCategories(): EloquentCollection;

    public function upsertStreamMapping(string $channelId, array $fields): void;

    public function paginateSchedules(array $filters): LengthAwarePaginator;

    public function hasOverlappingSchedule(string $channelId, string $startsAt, string $endsAt, ?int $exceptId = null): bool;

    public function insertSchedule(array $attributes): int;

    public function findScheduleById(int $scheduleId, bool $lock = false): ?object;

    public function updateSchedule(int $scheduleId, array $attributes): void;
}
