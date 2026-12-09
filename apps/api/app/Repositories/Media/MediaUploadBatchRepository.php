<?php

namespace App\Repositories\Media;

use App\Contracts\Repositories\MediaUploadBatchRepositoryInterface;
use App\Models\MediaUploadBatch;
use App\Models\MediaUploadBatchItem;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

class MediaUploadBatchRepository implements MediaUploadBatchRepositoryInterface
{
    public function paginateForUser(int $userId, int $perPage): LengthAwarePaginator
    {
        return MediaUploadBatch::query()
            ->where('user_id', $userId)
            ->with('items:id,batch_id,original_name,display_name,category,size_bytes,status,failure_code,media_asset_id,upload_session_id,replaces_asset_id')
            ->latest()
            ->paginate($perPage);
    }

    public function createBatch(array $attributes): MediaUploadBatch
    {
        return MediaUploadBatch::query()->create($attributes);
    }

    public function createItem(array $attributes): MediaUploadBatchItem
    {
        return MediaUploadBatchItem::query()->create($attributes);
    }

    public function findBatchForUserOrFail(string $batchId, int $userId): MediaUploadBatch
    {
        return MediaUploadBatch::query()
            ->whereKey($batchId)
            ->where('user_id', $userId)
            ->with('items')
            ->firstOrFail();
    }

    public function findItemForUserOrFail(string $itemId, string $batchId, int $userId): MediaUploadBatchItem
    {
        return MediaUploadBatchItem::query()
            ->whereKey($itemId)
            ->where('batch_id', $batchId)
            ->where('user_id', $userId)
            ->lockForUpdate()
            ->firstOrFail();
    }
}
