<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\AdminAuditLog;
use App\Models\MediaAsset;
use App\Models\MediaAssetTrack;
use App\Models\MediaProcessingJob;
use App\Models\MediaUploadSession;
use App\Models\MediaUploadBatchItem;
use App\Services\Media\AdminMediaSupport;
use App\Services\Media\MediaUploadBatchService;
use App\Services\EventPublisher;
use App\Services\Upload\FileUploadValidationService;
use App\Services\Media\MediaReadinessService;
use App\Services\Media\BunnyStreamProvider;
use App\Services\Media\BunnyMediaSynchronizationService;
use App\Services\Media\MediaProviderManager;
use App\Services\Media\OrphanMediaService;
use App\Support\Rbac\AdminAuditLogger;
use App\Support\Rbac\ExplicitPermission;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Entertainment\Models\Entertainment;
use Modules\Episode\Models\Episode;
use Modules\Video\Models\Video;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class AdminMediaQualityController extends Controller
{
    public function __construct(
        private readonly AdminMediaSupport $support,
    ) {}

    public function quality(Request $request, MediaAsset $asset, MediaReadinessService $readiness): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'media.view'), 403);
        return response()->json(['data' => [
            'asset_id' => $asset->id, 'status' => $asset->status,
            ...$readiness->inspect($asset),
        ]]);
    }


    public function versions(Request $request, MediaAsset $asset): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'media.view'), 403);
        return response()->json(['data' => $this->support->versionChain($asset)->map(fn (MediaAsset $version) => [
            'id' => $version->id, 'version' => $version->version, 'status' => $version->status,
            'quality_status' => $version->quality_status, 'is_active' => (bool) $version->is_active_version,
            'archived' => $version->trashed(),
            'original_name' => $version->original_name, 'size_bytes' => $version->size_bytes,
            'created_at' => $version->created_at?->toIso8601String(),
        ])->values()]);
    }

    public function activateVersion(Request $request, MediaAsset $asset, MediaReadinessService $readiness, AdminAuditLogger $audit): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'media.version.activate'), 403);
        return $this->support->setActiveVersion($request, $asset, $asset, $readiness, $audit, 'media.version.activated');
    }

    public function rollbackVersion(Request $request, MediaAsset $asset, MediaAsset $version, MediaReadinessService $readiness, AdminAuditLogger $audit): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'media.version.rollback'), 403);
        abort_unless($this->support->versionChain($asset)->contains('id', $version->id), 404);
        return $this->support->setActiveVersion($request, $asset, $version, $readiness, $audit, 'media.version.rolled_back');
    }

    public function reviewQuality(Request $request, MediaAsset $asset, MediaReadinessService $readiness, AdminAuditLogger $audit): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'media.quality.review'), 403);
        $data = $request->validate(['decision' => ['required', 'string', 'in:approve,reject,reprocess'], 'notes' => ['required', 'string', 'min:3', 'max:2000']]);
        $decision = match ($data['decision']) { 'approve' => 'approved', 'reject' => 'rejected', default => 'reprocessing_required' };
        DB::transaction(function () use ($request, $asset, $data, $decision, $readiness, $audit): void {
            $locked = MediaAsset::query()->whereKey($asset->id)->lockForUpdate()->firstOrFail();
            abort_unless($locked->status === 'ready', 409, 'Quality decisions require a ready asset.');
            abort_unless((int) $locked->uploaded_by !== (int) $request->user()->id, 409, 'A different administrator must perform the quality review.');
            $snapshot = $readiness->inspect($locked);
            if ($data['decision'] === 'approve') abort_unless($snapshot['ready'], 409, 'Technical validation must pass before manual approval.');
            $before = ['quality_status' => $locked->quality_status];
            $locked->forceFill(['quality_status' => $decision, 'quality_notes' => $data['notes'], 'quality_reviewed_by' => $request->user()->id, 'quality_reviewed_at' => now()])->save();
            if (Schema::hasTable('media_quality_reviews')) {
                DB::table('media_quality_reviews')->insert([
                    'media_asset_id' => $locked->id,
                    'reviewed_by' => $request->user()->id,
                    'decision' => $decision,
                    'notes' => $data['notes'],
                    'technical_snapshot' => json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    'created_at' => now('UTC'),
                ]);
            }
            $audit->record($request->user(), 'media.quality.reviewed', MediaAsset::class, $locked->id, $before, ['quality_status' => $decision]);
        });
        return response()->json(['data' => ['asset_id' => $asset->id, 'quality_status' => $decision]]);
    }


    public function proposeReplacement(Request $request, MediaAsset $asset, AdminAuditLogger $audit): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'media.version.activate'), 403);
        abort_unless(Schema::hasTable('media_replacement_requests'), 503, 'Replacement request storage is unavailable.');

        $data = $request->validate([
            'content_type' => ['required', 'string', 'in:entertainment,episode,video'],
            'content_id' => ['required', 'string', 'max:64'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ]);

        abort_unless($asset->status === 'ready' && $asset->quality_status === 'approved', 409, 'Only ready, QC-approved media assets can be proposed for published content replacement.');
        abort_unless(app(MediaReadinessService::class)->inspect($asset)['ready'], 409, 'The proposed media asset failed technical readiness checks.');

        $contentModel = match ($data['content_type']) {
            'episode' => Episode::class,
            'video' => Video::class,
            default => Entertainment::class,
        };
        $content = $contentModel::query()->findOrFail($data['content_id']);
        abort_unless((bool) $content->status, 409, 'Draft content does not require a replacement approval request.');

        $replacementId = DB::transaction(function () use ($request, $asset, $content, $data, $audit): int {
            $duplicate = DB::table('media_replacement_requests')
                ->where('content_type', $data['content_type'])
                ->where('content_id', (string) $content->getKey())
                ->where('proposed_media_asset_id', $asset->id)
                ->where('status', 'pending')
                ->lockForUpdate()
                ->exists();
            abort_if($duplicate, 409, 'A pending replacement request already exists for this content and asset.');

            $now = now('UTC');
            $id = DB::table('media_replacement_requests')->insertGetId([
                'content_type' => $data['content_type'],
                'content_id' => (string) $content->getKey(),
                'current_media_asset_id' => $content->media_asset_id,
                'proposed_media_asset_id' => $asset->id,
                'status' => 'pending',
                'requested_by' => $request->user()->id,
                'review_notes' => $data['notes'] ?? null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $audit->record($request->user(), 'media.replacement.proposed', MediaAsset::class, $asset->id, [
                'content_type' => $data['content_type'],
                'content_id' => (string) $content->getKey(),
                'current_media_asset_id' => $content->media_asset_id,
            ], [
                'replacement_request_id' => $id,
                'proposed_media_asset_id' => $asset->id,
            ]);

            return $id;
        }, 3);

        $row = DB::table('media_replacement_requests')->where('id', $replacementId)->first();

        return response()->json(['data' => $row], 201);
    }

    public function replacementRequests(Request $request): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'media.quality.review'), 403);
        abort_unless(Schema::hasTable('media_replacement_requests'), 503, 'Replacement request storage is unavailable.');

        $filters = $request->validate([
            'status' => ['sometimes', 'string', 'in:pending,approved,rejected'],
            'content_type' => ['sometimes', 'string', 'in:entertainment,episode,video'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);

        $query = DB::table('media_replacement_requests')->orderByDesc('created_at')->orderByDesc('id');
        if (isset($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (isset($filters['content_type'])) {
            $query->where('content_type', $filters['content_type']);
        }

        $items = $query->paginate($filters['per_page'] ?? 25)->withQueryString();

        return response()->json([
            'data' => $items->items(),
            'meta' => [
                'current_page' => $items->currentPage(),
                'last_page' => $items->lastPage(),
                'per_page' => $items->perPage(),
                'total' => $items->total(),
            ],
        ]);
    }

    public function approveReplacement(Request $request, int $replacement, AdminAuditLogger $audit): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'media.quality.review'), 403);
        abort_unless(Schema::hasTable('media_replacement_requests'), 503, 'Replacement request storage is unavailable.');

        $data = $request->validate(['notes' => ['sometimes', 'nullable', 'string', 'max:2000']]);

        $updated = DB::transaction(function () use ($request, $replacement, $data, $audit): object {
            $row = DB::table('media_replacement_requests')->where('id', $replacement)->lockForUpdate()->first();
            abort_unless($row !== null, 404, 'Replacement request not found.');
            abort_unless($row->status === 'pending', 409, 'Only pending replacement requests can be approved.');
            abort_if((int) $row->requested_by === (int) $request->user()->id, 409, 'A different administrator must approve this replacement request.');

            $proposed = MediaAsset::query()->whereKey($row->proposed_media_asset_id)->lockForUpdate()->firstOrFail();
            abort_unless($proposed->status === 'ready' && $proposed->quality_status === 'approved', 409, 'The proposed media asset must be ready and QC-approved.');
            abort_unless(app(MediaReadinessService::class)->inspect($proposed)['ready'], 409, 'The proposed media asset failed technical readiness checks.');

            $contentModel = match ($row->content_type) {
                'episode' => Episode::class,
                'video' => Video::class,
                default => Entertainment::class,
            };
            $content = $contentModel::query()->whereKey($row->content_id)->lockForUpdate()->firstOrFail();
            $previousMediaAssetId = $content->media_asset_id;
            $content->forceFill(['media_asset_id' => $proposed->id])->save();

            $chainIds = $this->support->versionChain($proposed)->pluck('id')->all();
            if ($chainIds !== []) {
                MediaAsset::query()->whereIn('id', $chainIds)->update(['is_active_version' => false]);
            }
            MediaAsset::query()->whereKey($proposed->id)->update(['is_active_version' => true]);

            $now = now('UTC');
            DB::table('media_replacement_requests')->where('id', $replacement)->update([
                'status' => 'approved',
                'reviewed_by' => $request->user()->id,
                'review_notes' => $data['notes'] ?? $row->review_notes,
                'reviewed_at' => $now,
                'applied_at' => $now,
                'updated_at' => $now,
            ]);

            $audit->record($request->user(), 'media.replacement.approved', MediaAsset::class, $proposed->id, [
                'replacement_request_id' => $replacement,
                'content_type' => $row->content_type,
                'content_id' => $row->content_id,
                'media_asset_id' => $previousMediaAssetId,
            ], [
                'replacement_request_id' => $replacement,
                'media_asset_id' => $proposed->id,
                'status' => 'approved',
            ]);

            return DB::table('media_replacement_requests')->where('id', $replacement)->first();
        }, 3);

        return response()->json(['data' => $updated]);
    }

    public function rejectReplacement(Request $request, int $replacement, AdminAuditLogger $audit): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'media.quality.review'), 403);
        abort_unless(Schema::hasTable('media_replacement_requests'), 503, 'Replacement request storage is unavailable.');

        $data = $request->validate(['notes' => ['required', 'string', 'min:3', 'max:2000']]);

        $updated = DB::transaction(function () use ($request, $replacement, $data, $audit): object {
            $row = DB::table('media_replacement_requests')->where('id', $replacement)->lockForUpdate()->first();
            abort_unless($row !== null, 404, 'Replacement request not found.');
            abort_unless($row->status === 'pending', 409, 'Only pending replacement requests can be rejected.');

            $now = now('UTC');
            DB::table('media_replacement_requests')->where('id', $replacement)->update([
                'status' => 'rejected',
                'reviewed_by' => $request->user()->id,
                'review_notes' => $data['notes'],
                'reviewed_at' => $now,
                'updated_at' => $now,
            ]);

            $audit->record($request->user(), 'media.replacement.rejected', MediaAsset::class, $row->proposed_media_asset_id, [
                'replacement_request_id' => $replacement,
                'status' => 'pending',
            ], [
                'replacement_request_id' => $replacement,
                'status' => 'rejected',
            ]);

            return DB::table('media_replacement_requests')->where('id', $replacement)->first();
        }, 3);

        return response()->json(['data' => $updated]);
    }

}
