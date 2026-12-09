<?php

namespace App\Services\Media;

use App\Contracts\Repositories\MediaUploadBatchRepositoryInterface;
use App\Contracts\Services\AdminMediaUploadBatchServiceInterface;
use App\Models\MediaUploadBatch;
use App\Models\MediaUploadBatchItem;
use App\Models\User;
use App\Support\Rbac\AdminAuditLogger;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AdminMediaUploadBatchService implements AdminMediaUploadBatchServiceInterface
{
    public function __construct(
        private readonly MediaUploadBatchRepositoryInterface $repository,
        private readonly MediaUploadBatchService $batchService,
        private readonly AdminAuditLogger $audit,
    ) {
    }

    public function index(User $actor, int $perPage): LengthAwarePaginator
    {
        return $this->repository->paginateForUser($actor->id, $perPage);
    }

    public function store(User $actor, array $itemsInput): MediaUploadBatch
    {
        $items = collect($itemsInput)->values();
        foreach ($items as $item) {
            $normalizedName = basename(str_replace('\\', '/', trim($item['file_name'])));
            abort_if($normalizedName !== trim($item['file_name']) || trim($item['display_name']) === '', 422, 'Upload manifest contains an invalid filename or display name.');
        }
        $batchSize = (int) $items->sum('size_bytes');
        abort_if($batchSize > 100 * 1024 * 1024 * 1024, 422, 'The combined batch size exceeds the 100 GiB limit.');

        return DB::transaction(function () use ($actor, $items, $batchSize): MediaUploadBatch {
            $batch = $this->repository->createBatch([
                'id' => (string) Str::uuid7(),
                'user_id' => $actor->id,
                'status' => 'queued',
                'item_count' => $items->count(),
                'total_size_bytes' => $batchSize,
            ]);
            foreach ($items as $item) {
                $this->repository->createItem([
                    'id' => (string) Str::uuid7(),
                    'batch_id' => $batch->id,
                    'user_id' => $actor->id,
                    'original_name' => basename(str_replace('\\', '/', trim($item['file_name']))),
                    'display_name' => trim($item['display_name']),
                    'category' => $item['category'],
                    'size_bytes' => (int) $item['size_bytes'],
                    'replaces_asset_id' => $item['replaces_asset_id'] ?? null,
                    'status' => 'queued',
                ]);
            }

            return $batch->load('items');
        });
    }

    public function show(User $actor, string $batchId): MediaUploadBatch
    {
        return $this->repository->findBatchForUserOrFail($batchId, $actor->id);
    }

    public function cancelItem(User $actor, string $batchId, string $itemId): array
    {
        DB::transaction(function () use ($actor, $batchId, $itemId): void {
            $record = $this->repository->findItemForUserOrFail($itemId, $batchId, $actor->id);
            abort_unless($record->status === 'queued' && $record->upload_session_id === null, 409, 'A started upload must be cancelled through its upload session.');
            $record->update(['status' => 'cancelled']);
            $this->audit->record($actor, 'media.upload.batch_item.cancelled', MediaUploadBatchItem::class, $record->id, ['status' => 'queued'], ['status' => 'cancelled']);
            $this->batchService->refresh($record->batch_id);
        });

        return ['cancelled' => true];
    }

    public function failItem(User $actor, string $batchId, string $itemId): array
    {
        DB::transaction(function () use ($actor, $batchId, $itemId): void {
            $record = $this->repository->findItemForUserOrFail($itemId, $batchId, $actor->id);
            abort_unless(in_array($record->status, ['queued', 'uploading'], true), 409, 'This manifest item cannot be marked failed in its current state.');
            $before = ['status' => $record->status];
            $record->update(['status' => 'failed', 'failure_code' => 'client_upload_failed']);
            $this->audit->record($actor, 'media.upload.batch_item.failed', MediaUploadBatchItem::class, $record->id, $before, ['status' => 'failed', 'failure_code' => 'client_upload_failed'], 'failure');
            $this->batchService->refresh($record->batch_id);
        });

        return ['status' => 'failed'];
    }
}
