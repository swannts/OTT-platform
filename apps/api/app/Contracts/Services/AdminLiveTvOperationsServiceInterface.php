<?php

namespace App\Contracts\Services;

use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Modules\LiveTV\Models\LiveTvChannel;

interface AdminLiveTvOperationsServiceInterface
{
    /**
     * @return array{channels: EloquentCollection, schedule_counts: Collection}
     */
    public function listChannels(): array;

    public function probeHistory(string $channelId, int $perPage): LengthAwarePaginator;

    public function listCategories(): EloquentCollection;

    public function createChannel(User $actor, array $data): LiveTvChannel;

    public function updateChannel(User $actor, string $channelId, array $data): LiveTvChannel;

    public function deleteChannel(User $actor, string $channelId): void;

    public function probeChannel(User $actor, string $channelId): array;

    public function listSchedules(array $filters): LengthAwarePaginator;

    public function createSchedule(User $actor, array $data): object;

    public function updateSchedule(User $actor, int $scheduleId, array $data): object;

    public function updateChannelStatus(User $actor, string $channelId, array $data): LiveTvChannel;

    public function transitionSchedule(User $actor, int $scheduleId, array $data): object;
}
