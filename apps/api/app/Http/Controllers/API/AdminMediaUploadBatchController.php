<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\MediaUploadBatch;
use App\Models\MediaUploadBatchItem;
use App\Support\Rbac\AdminAuditLogger;
use App\Support\Rbac\ExplicitPermission;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AdminMediaUploadBatchController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'media.view'), 403);
        $filters = $request->validate(['per_page' => ['sometimes', 'integer', 'min:1', 'max:50'], 'page' => ['sometimes', 'integer', 'min:1']]);
        $batches = MediaUploadBatch::query()->where('user_id', $request->user()->id)
            ->with('items:id,batch_id,original_name,display_name,category,size_bytes,status,failure_code,media_asset_id,upload_session_id,replaces_asset_id')
            ->latest()->paginate((int) ($filters['per_page'] ?? 20));

        return response()->json(['data' => $batches]);
    }

    public function store(Request $request): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'media.upload'), 403);
        $data = $request->validate([
            'items' => ['required', 'array', 'min:1', 'max:20'],
            'items.*.file_name' => ['required', 'string', 'max:255'],
            'items.*.display_name' => ['required', 'string', 'max:255'],
            'items.*.category' => ['required', 'string', 'in:movie,episode,trailer,teaser,standalone_video,promotional_video,video'],
            'items.*.size_bytes' => ['required', 'integer', 'min:1', 'max:10737418240'],
            'items.*.replaces_asset_id' => ['nullable', 'integer', 'min:1'],
        ]);
        $items = collect($data['items'])->values();
        foreach ($items as $item) {
            $normalizedName = basename(str_replace('\\', '/', trim($item['file_name'])));
            abort_if($normalizedName !== trim($item['file_name']) || trim($item['display_name']) === '', 422, 'Upload manifest contains an invalid filename or display name.');
        }
        $batchSize = (int) $items->sum('size_bytes');
        abort_if($batchSize > 100 * 1024 * 1024 * 1024, 422, 'The combined batch size exceeds the 100 GiB limit.');

        $batch = DB::transaction(function () use ($request, $items, $batchSize): MediaUploadBatch {
            $batch = MediaUploadBatch::query()->create([
                'id' => (string) Str::uuid7(), 'user_id' => $request->user()->id,
                'status' => 'queued', 'item_count' => $items->count(), 'total_size_bytes' => $batchSize,
            ]);
            foreach ($items as $item) {
                MediaUploadBatchItem::query()->create([
                    'id' => (string) Str::uuid7(), 'batch_id' => $batch->id, 'user_id' => $request->user()->id,
                    'original_name' => basename(str_replace('\\', '/', trim($item['file_name']))),
                    'display_name' => trim($item['display_name']), 'category' => $item['category'],
                    'size_bytes' => (int) $item['size_bytes'], 'replaces_asset_id' => $item['replaces_asset_id'] ?? null,
                    'status' => 'queued',
                ]);
            }
            return $batch->load('items');
        });

        return response()->json(['data' => $batch], 201);
    }

    public function show(Request $request, string $batch): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'media.view'), 403);
        $record = MediaUploadBatch::query()->whereKey($batch)->where('user_id', $request->user()->id)->with('items')->firstOrFail();
        return response()->json(['data' => $record]);
    }

    public function cancelItem(Request $request, string $batch, string $item, AdminAuditLogger $audit): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'media.upload'), 403);
        DB::transaction(function () use ($request, $batch, $item, $audit): void {
            $record = MediaUploadBatchItem::query()->whereKey($item)->where('batch_id', $batch)
                ->where('user_id', $request->user()->id)->lockForUpdate()->firstOrFail();
            abort_unless($record->status === 'queued' && $record->upload_session_id === null, 409, 'A started upload must be cancelled through its upload session.');
            $record->update(['status' => 'cancelled']);
            $audit->record($request->user(), 'media.upload.batch_item.cancelled', MediaUploadBatchItem::class, $record->id, ['status' => 'queued'], ['status' => 'cancelled']);
            app(\App\Services\Media\MediaUploadBatchService::class)->refresh($record->batch_id);
        });
        return response()->json(['data' => ['cancelled' => true]]);
    }

    public function failItem(Request $request, string $batch, string $item, AdminAuditLogger $audit): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'media.upload'), 403);
        DB::transaction(function () use ($request, $batch, $item, $audit): void {
            $record = MediaUploadBatchItem::query()->whereKey($item)->where('batch_id', $batch)
                ->where('user_id', $request->user()->id)->lockForUpdate()->firstOrFail();
            abort_unless(in_array($record->status, ['queued', 'uploading'], true), 409, 'This manifest item cannot be marked failed in its current state.');
            $before = ['status' => $record->status];
            $record->update(['status' => 'failed', 'failure_code' => 'client_upload_failed']);
            $audit->record($request->user(), 'media.upload.batch_item.failed', MediaUploadBatchItem::class, $record->id, $before, ['status' => 'failed', 'failure_code' => 'client_upload_failed'], 'failure');
            app(\App\Services\Media\MediaUploadBatchService::class)->refresh($record->batch_id);
        });
        return response()->json(['data' => ['status' => 'failed']]);
    }
}
