<?php

namespace App\Contracts\Repositories;

use App\Models\MediaUploadBatch;
use App\Models\MediaUploadBatchItem;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

interface MediaUploadBatchRepositoryInterface
{
    public function paginateForUser(int $userId, int $perPage): LengthAwarePaginator;

    public function createBatch(array $attributes): MediaUploadBatch;

    public function createItem(array $attributes): MediaUploadBatchItem;

    public function findBatchForUserOrFail(string $batchId, int $userId): MediaUploadBatch;

    public function findItemForUserOrFail(string $itemId, string $batchId, int $userId): MediaUploadBatchItem;
}
