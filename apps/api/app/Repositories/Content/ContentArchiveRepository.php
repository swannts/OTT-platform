<?php

namespace App\Repositories\Content;

use App\Contracts\Repositories\ContentArchiveRepositoryInterface;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class ContentArchiveRepository implements ContentArchiveRepositoryInterface
{
    public function paginateActiveArchives(?string $contentType, int $perPage): LengthAwarePaginator
    {
        return DB::table('admin_content_archive_events')
            ->whereNull('restored_at')
            ->when($contentType !== null, fn ($query) => $query->where('content_type', $contentType))
            ->orderByDesc('archived_at')
            ->paginate($perPage);
    }

    public function loadArchivedContentMap(Collection $archives, array $models): Collection
    {
        return collect($models)->mapWithKeys(function (string $model, string $type) use ($archives): array {
            $ids = $archives->where('content_type', $type)->pluck('content_id');

            return [
                $type => $ids->isEmpty()
                    ? collect()
                    : $model::query()->whereIn('id', $ids)->get()->keyBy(fn ($item) => (string) $item->getKey()),
            ];
        });
    }

    public function loadActorsMap(Collection $archives): Collection
    {
        $actorIds = $archives->pluck('archived_by')->filter()->unique();

        return $actorIds->isEmpty()
            ? collect()
            : User::query()->whereIn('id', $actorIds)->get(['id', 'first_name', 'last_name', 'email'])->keyBy('id');
    }
}
