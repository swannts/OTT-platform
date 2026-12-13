<?php

namespace App\Services\Media;

use App\Contracts\Repositories\MediaQualityRepositoryInterface;
use App\Contracts\Services\AdminMediaQualityServiceInterface;
use App\Models\MediaAsset;
use App\Models\User;
use App\Support\Rbac\AdminAuditLogger;
use App\Support\Rbac\ExplicitPermission;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class AdminMediaQualityService implements AdminMediaQualityServiceInterface
{
    public function __construct(
        private readonly MediaQualityRepositoryInterface $repository,
        private readonly AdminMediaSupport $support,
        private readonly MediaReadinessService $readiness,
        private readonly AdminAuditLogger $audit,
    ) {
    }

    public function quality(MediaAsset $asset): array
    {
        return [
            'asset_id' => $asset->id,
            'status' => $asset->status,
            ...$this->readiness->inspect($asset),
        ];
    }

    public function versions(MediaAsset $asset): Collection
    {
        return $this->support->versionChain($asset)->map(fn (MediaAsset $version) => [
            'id' => $version->id,
            'version' => $version->version,
            'status' => $version->status,
            'quality_status' => $version->quality_status,
            'is_active' => (bool) $version->is_active_version,
            'archived' => $version->trashed(),
            'original_name' => $version->original_name,
            'size_bytes' => $version->size_bytes,
            'created_at' => $version->created_at?->toIso8601String(),
        ])->values();
    }

    public function activateVersion(Request $request, MediaAsset $asset): JsonResponse
    {
        return $this->support->setActiveVersion($request, $asset, $asset, $this->readiness, $this->audit, 'media.version.activated');
    }

    public function rollbackVersion(Request $request, MediaAsset $asset, MediaAsset $version): JsonResponse
    {
        abort_unless($this->support->versionChain($asset)->contains('id', $version->id), 404);

        return $this->support->setActiveVersion($request, $asset, $version, $this->readiness, $this->audit, 'media.version.rolled_back');
    }

    public function reviewQuality(User $actor, MediaAsset $asset, array $data): array
    {
        $decision = match ($data['decision']) {
            'approve' => 'approved',
            'reject' => 'rejected',
            default => 'reprocessing_required',
        };

        DB::transaction(function () use ($actor, $asset, $data, $decision): void {
            $locked = $this->repository->findAssetForUpdateOrFail($asset->id);
            abort_unless($locked->status === 'ready', 409, 'Quality decisions require a ready asset.');
            abort_unless(
                (int) $locked->uploaded_by !== (int) $actor->id || ExplicitPermission::isSuperAdmin($actor),
                409,
                'A different administrator must perform the quality review.'
            );
            $snapshot = $this->readiness->inspect($locked);
            if ($data['decision'] === 'approve') {
                abort_unless($snapshot['ready'], 409, 'Technical validation must pass before manual approval.');
            }
            $before = ['quality_status' => $locked->quality_status];
            $locked->forceFill([
                'quality_status' => $decision,
                'quality_notes' => $data['notes'],
                'quality_reviewed_by' => $actor->id,
                'quality_reviewed_at' => now(),
            ])->save();
            if (Schema::hasTable('media_quality_reviews')) {
                $this->repository->insertQualityReview([
                    'media_asset_id' => $locked->id,
                    'reviewed_by' => $actor->id,
                    'decision' => $decision,
                    'notes' => $data['notes'],
                    'technical_snapshot' => json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    'created_at' => now('UTC'),
                ]);
            }
            $this->audit->record($actor, 'media.quality.reviewed', MediaAsset::class, $locked->id, $before, ['quality_status' => $decision]);
        });

        return ['asset_id' => $asset->id, 'quality_status' => $decision];
    }

    public function proposeReplacement(User $actor, MediaAsset $asset, array $data): ?object
    {
        abort_unless(Schema::hasTable('media_replacement_requests'), 503, 'Replacement request storage is unavailable.');
        abort_unless($asset->status === 'ready' && $asset->quality_status === 'approved', 409, 'Only ready, QC-approved media assets can be proposed for published content replacement.');
        abort_unless($this->readiness->inspect($asset)['ready'], 409, 'The proposed media asset failed technical readiness checks.');

        $content = $this->repository->findContentOrFail($data['content_type'], $data['content_id']);
        abort_unless((bool) $content->status, 409, 'Draft content does not require a replacement approval request.');

        $replacementId = DB::transaction(function () use ($actor, $asset, $content, $data): int {
            $duplicate = $this->repository->hasPendingReplacement($data['content_type'], (string) $content->getKey(), $asset->id);
            abort_if($duplicate, 409, 'A pending replacement request already exists for this content and asset.');

            $now = now('UTC');
            $id = $this->repository->createReplacementRequest([
                'content_type' => $data['content_type'],
                'content_id' => (string) $content->getKey(),
                'current_media_asset_id' => $content->media_asset_id,
                'proposed_media_asset_id' => $asset->id,
                'status' => 'pending',
                'requested_by' => $actor->id,
                'review_notes' => $data['notes'] ?? null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $this->audit->record($actor, 'media.replacement.proposed', MediaAsset::class, $asset->id, [
                'content_type' => $data['content_type'],
                'content_id' => (string) $content->getKey(),
                'current_media_asset_id' => $content->media_asset_id,
            ], [
                'replacement_request_id' => $id,
                'proposed_media_asset_id' => $asset->id,
            ]);

            return $id;
        }, 3);

        return $this->repository->findReplacementRequest($replacementId);
    }

    public function replacementRequests(array $filters): array
    {
        abort_unless(Schema::hasTable('media_replacement_requests'), 503, 'Replacement request storage is unavailable.');

        $items = $this->repository->paginateReplacementRequests(
            $filters['status'] ?? null,
            $filters['content_type'] ?? null,
            (int) ($filters['per_page'] ?? 25)
        );

        return [
            'data' => $items->items(),
            'meta' => [
                'current_page' => $items->currentPage(),
                'last_page' => $items->lastPage(),
                'per_page' => $items->perPage(),
                'total' => $items->total(),
            ],
        ];
    }

    public function approveReplacement(User $actor, int $replacement, ?string $notes): ?object
    {
        abort_unless(Schema::hasTable('media_replacement_requests'), 503, 'Replacement request storage is unavailable.');

        return DB::transaction(function () use ($actor, $replacement, $notes): ?object {
            $row = $this->repository->findReplacementRequest($replacement, true);
            abort_unless($row !== null, 404, 'Replacement request not found.');
            abort_unless($row->status === 'pending', 409, 'Only pending replacement requests can be approved.');
            abort_if((int) $row->requested_by === (int) $actor->id, 409, 'A different administrator must approve this replacement request.');

            $proposed = $this->repository->findAssetForUpdateOrFail((int) $row->proposed_media_asset_id);
            abort_unless($proposed->status === 'ready' && $proposed->quality_status === 'approved', 409, 'The proposed media asset must be ready and QC-approved.');
            abort_unless($this->readiness->inspect($proposed)['ready'], 409, 'The proposed media asset failed technical readiness checks.');

            $content = $this->repository->findContentOrFail($row->content_type, (string) $row->content_id, true);
            $previousMediaAssetId = $content->media_asset_id;
            $content->forceFill(['media_asset_id' => $proposed->id])->save();

            $chainIds = $this->support->versionChain($proposed)->pluck('id')->all();
            $this->repository->deactivateVersionChain($chainIds);
            $this->repository->activateVersion($proposed->id);

            $now = now('UTC');
            $this->repository->updateReplacementRequest($replacement, [
                'status' => 'approved',
                'reviewed_by' => $actor->id,
                'review_notes' => $notes ?? $row->review_notes,
                'reviewed_at' => $now,
                'applied_at' => $now,
                'updated_at' => $now,
            ]);

            $this->audit->record($actor, 'media.replacement.approved', MediaAsset::class, $proposed->id, [
                'replacement_request_id' => $replacement,
                'content_type' => $row->content_type,
                'content_id' => $row->content_id,
                'media_asset_id' => $previousMediaAssetId,
            ], [
                'replacement_request_id' => $replacement,
                'media_asset_id' => $proposed->id,
                'status' => 'approved',
            ]);

            return $this->repository->findReplacementRequest($replacement);
        }, 3);
    }

    public function rejectReplacement(User $actor, int $replacement, string $notes): ?object
    {
        abort_unless(Schema::hasTable('media_replacement_requests'), 503, 'Replacement request storage is unavailable.');

        return DB::transaction(function () use ($actor, $replacement, $notes): ?object {
            $row = $this->repository->findReplacementRequest($replacement, true);
            abort_unless($row !== null, 404, 'Replacement request not found.');
            abort_unless($row->status === 'pending', 409, 'Only pending replacement requests can be rejected.');

            $now = now('UTC');
            $this->repository->updateReplacementRequest($replacement, [
                'status' => 'rejected',
                'reviewed_by' => $actor->id,
                'review_notes' => $notes,
                'reviewed_at' => $now,
                'updated_at' => $now,
            ]);

            $this->audit->record($actor, 'media.replacement.rejected', MediaAsset::class, $row->proposed_media_asset_id, [
                'replacement_request_id' => $replacement,
                'status' => 'pending',
            ], [
                'replacement_request_id' => $replacement,
                'status' => 'rejected',
            ]);

            return $this->repository->findReplacementRequest($replacement);
        }, 3);
    }
}
