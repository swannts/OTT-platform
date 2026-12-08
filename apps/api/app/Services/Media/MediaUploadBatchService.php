<?php

namespace App\Services\Media;

use App\Models\MediaUploadBatch;
use App\Models\MediaUploadBatchItem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class MediaUploadBatchService
{
    public function assertItemMatches(string $itemId, int $userId, string $name, int $size, string $category, string $displayName, ?int $replacesAssetId): void
    {
        $item = MediaUploadBatchItem::query()->whereKey($itemId)->where('user_id', $userId)->firstOrFail();
        abort_unless($item->original_name === $name && (int) $item->size_bytes === $size
            && $item->category === $category && $item->display_name === $displayName
            && ($item->replaces_asset_id === null ? null : (int) $item->replaces_asset_id) === $replacesAssetId, 409, 'Upload details do not match the registered batch manifest.');
    }

    public function bindSession(string $itemId, int $userId, string $sessionId): void
    {
        DB::transaction(function () use ($itemId, $userId, $sessionId): void {
            $item = MediaUploadBatchItem::query()->whereKey($itemId)->where('user_id', $userId)->lockForUpdate()->firstOrFail();
            abort_unless(in_array($item->status, ['queued', 'uploading', 'failed'], true), 409, 'This manifest item is no longer uploadable.');
            abort_if($item->upload_session_id && $item->upload_session_id !== $sessionId, 409, 'This manifest item is already bound to another upload session.');
            $item->update(['upload_session_id' => $sessionId, 'status' => 'uploading', 'failure_code' => null]);
            $this->refresh($item->batch_id);
        });
    }

    public function markSession(string $sessionId, string $status, ?int $assetId = null, ?string $failureCode = null): void
    {
        $item = MediaUploadBatchItem::query()->where('upload_session_id', $sessionId)->first();
        if (! $item) return;

        DB::transaction(function () use ($item, $status, $assetId, $failureCode): void {
            $locked = MediaUploadBatchItem::query()->whereKey($item->id)->lockForUpdate()->first();
            if (! $locked) return;
            $locked->update([
                'status' => $status,
                'media_asset_id' => $assetId ?? $locked->media_asset_id,
                'failure_code' => $failureCode,
            ]);
            $this->refresh($locked->batch_id);
        });
    }

    public function refresh(string $batchId): void
    {
        $batch = MediaUploadBatch::query()->whereKey($batchId)->lockForUpdate()->first();
        if (! $batch) return;
        $statuses = $batch->items()->pluck('status');
        $final = ['completed', 'duplicate', 'failed', 'cancelled'];
        $status = match (true) {
            $statuses->every(fn (string $value): bool => $value === 'completed') => 'completed',
            $statuses->every(fn (string $value): bool => in_array($value, ['completed', 'duplicate'], true)) => 'completed',
            $statuses->every(fn (string $value): bool => $value === 'cancelled') => 'cancelled',
            $statuses->every(fn (string $value): bool => in_array($value, $final, true)) && $statuses->contains('failed') && ! $statuses->contains(fn (string $value): bool => in_array($value, ['completed', 'duplicate'], true)) => 'failed',
            $statuses->every(fn (string $value): bool => in_array($value, $final, true)) => 'partial',
            $statuses->contains('uploading') => 'uploading',
            default => 'queued',
        };
        $batch->update(['status' => $status]);
    }
}
