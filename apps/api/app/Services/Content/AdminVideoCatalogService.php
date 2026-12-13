<?php

namespace App\Services\Content;

use App\Contracts\Repositories\VideoCatalogRepositoryInterface;
use App\Contracts\Services\AdminVideoCatalogServiceInterface;
use App\Models\User;
use App\Support\Rbac\AdminAuditLogger;
use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Modules\Video\Models\Video;

final class AdminVideoCatalogService implements AdminVideoCatalogServiceInterface
{
    public function __construct(
        private readonly VideoCatalogRepositoryInterface $videos,
        private readonly AdminAuditLogger $audit,
    ) {}

    public function uploadArtwork(UploadedFile $image): string
    {
        $path = $image->storePublicly('video-artwork', 'public');
        abort_if(! $path, 500, 'The artwork image could not be stored.');

        return Storage::disk('public')->url($path);
    }

    public function listVideos(array $filters): array
    {
        $videos = $this->videos->paginateVideos($filters);
        $videoIds = $videos->getCollection()->map(fn (Video $video): string => (string) $video->getKey())->all();

        return [
            'videos' => $videos,
            'review_statuses' => $this->videos->getLatestReviewStatuses($videoIds),
            'plans' => $this->videos->getActivePlans(),
        ];
    }

    public function createVideo(User $actor, array $data): Video
    {
        $this->authorizeMediaAssetAssignment($actor, $data);
        $this->validateAccessRequirements($data);
        $genreIds = $data['genre_ids'] ?? [];
        unset($data['genre_ids']);

        $video = DB::transaction(function () use ($actor, $data, $genreIds): Video {
            $this->assertReadyMediaAsset($data['media_asset_id'] ?? null);
            $video = new Video();
            $video->forceFill($data + [
                'type' => 'video',
                'status' => false,
                'created_by' => $actor->getKey(),
                'updated_by' => $actor->getKey(),
            ]);
            $video->save();
            $video->genres()->sync($genreIds);
            $this->audit->record($actor, 'video.draft.created', Video::class, $video->getKey(), null, $this->auditSummary($video));

            return $video;
        });

        return $video->load(['plan:id,name,level', 'genres:id,name,name_bn,status']);
    }

    public function getVideo(Video $video): Video
    {
        abort_unless($video->type === 'video', 404);

        return $video->load(['plan:id,name,level', 'genres:id,name,name_bn,status']);
    }

    public function updateVideo(User $actor, Video $video, array $data): Video
    {
        abort_unless($video->type === 'video', 404);
        abort_if((bool) $video->status, 409, 'Published videos must be changed through a reviewed content revision.');
        $this->authorizeMediaAssetAssignment($actor, $data);
        $this->validateAccessRequirements($data, $video);
        $hasGenreIds = array_key_exists('genre_ids', $data);
        $genreIds = $data['genre_ids'] ?? [];
        unset($data['genre_ids']);

        DB::transaction(function () use ($actor, $video, $data, $hasGenreIds, $genreIds): void {
            $locked = $this->videos->findForUpdate($video->getKey());
            if (array_key_exists('media_asset_id', $data)) {
                $this->assertReadyMediaAsset($data['media_asset_id']);
            }
            abort_if((bool) $locked->status, 409, 'This video was published while you were editing it.');
            $reviewStatus = $this->videos->getLatestReviewStatus((string) $locked->getKey());
            abort_if(in_array($reviewStatus, ['in_review', 'approved'], true), 409, 'This video is locked while it is awaiting review or publication.');

            $before = $this->auditSummary($locked);
            $locked->forceFill($data + ['updated_by' => $actor->getKey()])->save();
            if ($hasGenreIds) {
                $locked->genres()->sync($genreIds);
            }
            $this->audit->record($actor, 'video.draft.updated', Video::class, $locked->getKey(), $before, $this->auditSummary($locked));
        });

        return $video->fresh()->load(['plan:id,name,level', 'genres:id,name,name_bn,status']);
    }

    public function deleteVideo(User $actor, Video $video): mixed
    {
        abort_unless($video->type === 'video', 404);

        DB::transaction(function () use ($actor, $video): void {
            $locked = $this->videos->findForUpdate($video->getKey());
            abort_unless($locked->type === 'video', 404);
            abort_if((bool) $locked->status, 409, 'Published videos cannot be deleted from the draft catalog.');

            $reviewStatus = $this->videos->getLatestReviewStatus((string) $locked->getKey());
            abort_if(in_array($reviewStatus, ['in_review', 'approved'], true), 409, 'Videos awaiting review or publication cannot be deleted.');

            $before = $this->auditSummary($locked);
            $locked->delete();
            $this->audit->record($actor, 'video.draft.deleted', Video::class, $locked->getKey(), $before, ['deleted' => true]);
        });

        return $video->media_asset_id;
    }

    private function authorizeMediaAssetAssignment(User $actor, array $data): void
    {
        if (array_key_exists('media_asset_id', $data)) {
            abort_unless(
                ExplicitPermission::allows($actor, Permissions::MEDIA_UPDATE),
                403,
                'Media update permission is required to attach a source asset to a standalone video.'
            );
        }
    }

    private function assertReadyMediaAsset(mixed $assetId): void
    {
        if ($assetId === null) {
            return;
        }
        $asset = $this->videos->findReadyMediaAssetForUpdate($assetId);
        abort_unless($asset !== null, 422, 'Choose a ready standalone video source asset.');
    }

    private function validateAccessRequirements(array $data, ?Video $video = null): void
    {
        $access = $data['access'] ?? $video?->access ?? 'free';
        if ($access === 'paid') {
            abort_unless(! empty($data['plan_id'] ?? $video?->plan_id), 422, 'Choose an active subscription plan for paid access.');
        }
        if ($access === 'pay-per-view') {
            $purchaseType = $data['purchase_type'] ?? $video?->purchase_type;
            abort_unless(
                is_numeric($data['price'] ?? $video?->price)
                    && in_array($purchaseType, ['rental', 'onetime'], true)
                    && (int) ($data['available_for'] ?? $video?->available_for) > 0
                    && ($purchaseType !== 'rental' || (int) ($data['access_duration'] ?? $video?->access_duration) > 0),
                422,
                'Pay-per-view videos need a price, purchase type, availability window, and rental duration when applicable.'
            );
        }
    }

    /** @return array<string,mixed> */
    private function auditSummary(Video $video): array
    {
        return $video->only(['name', 'access', 'plan_id', 'release_date', 'status', 'media_asset_id']);
    }
}
