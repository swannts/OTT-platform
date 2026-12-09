<?php

namespace App\Contracts\Services;

use App\Models\MediaUploadBatch;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

interface AdminMediaUploadBatchServiceInterface
{
    public function index(User $actor, int $perPage): LengthAwarePaginator;

    public function store(User $actor, array $itemsInput): MediaUploadBatch;

    public function show(User $actor, string $batchId): MediaUploadBatch;

    public function cancelItem(User $actor, string $batchId, string $itemId): array;

    public function failItem(User $actor, string $batchId, string $itemId): array;
}
