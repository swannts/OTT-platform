<?php

namespace App\Repositories\Media;

use App\Contracts\Repositories\MediaSavedSearchRepositoryInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class MediaSavedSearchRepository implements MediaSavedSearchRepositoryInterface
{
    public function listVisibleForUser(string $userId): Collection
    {
        return DB::table('admin_media_saved_searches as saved')
            ->leftJoin('users', 'users.id', '=', 'saved.user_id')
            ->where(fn ($query) => $query->where('saved.user_id', $userId)->orWhere('saved.is_shared', true))
            ->orderBy('saved.name')
            ->get([
                'saved.id',
                'saved.user_id',
                'saved.name',
                'saved.filters',
                'saved.is_shared',
                'saved.created_at',
                'saved.updated_at',
                'users.first_name',
                'users.last_name',
            ]);
    }

    public function insert(array $attributes): void
    {
        DB::table('admin_media_saved_searches')->insert($attributes);
    }

    public function findOwnedForUpdate(string $savedSearchId, string $userId): ?object
    {
        return DB::table('admin_media_saved_searches')
            ->where('id', $savedSearchId)
            ->where('user_id', $userId)
            ->lockForUpdate()
            ->first();
    }

    public function updateSharing(string $savedSearchId, bool $isShared): void
    {
        DB::table('admin_media_saved_searches')->where('id', $savedSearchId)->update([
            'is_shared' => $isShared,
            'updated_at' => now('UTC'),
        ]);
    }

    public function deleteById(string $savedSearchId): void
    {
        DB::table('admin_media_saved_searches')->where('id', $savedSearchId)->delete();
    }
}
