<?php

namespace App\Services\Content;

use App\Models\AdminAuditLog;
use App\Models\AdminContentReviewSubmission;
use App\Models\MediaAsset;
use App\Models\User;
use App\Services\Media\MediaReadinessService;
use App\Support\Content\AdminContentSnapshot;
use App\Support\Content\PublishedContentRevisionData;
use App\Services\Cache\ApiCacheInvalidationService;
use App\Support\Rbac\ExplicitPermission;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Entertainment\Models\Entertainment;
use Modules\Episode\Models\Episode;
use Modules\Video\Models\Video;

final class AdminContentPublicationService
{
    /** @return array{0:AdminContentReviewSubmission,1:Model} */
    public function publish(User $publisher, int $submissionId, ?string $requestId = null): array
    {
        abort_unless(ExplicitPermission::allows($publisher, 'content.publish'), 403);

        return $this->executePublish($submissionId, $publisher, $requestId);
    }

    /** @return array{0:AdminContentReviewSubmission,1:Model} */
    public function publishScheduled(int $submissionId, ?string $requestId = null): array
    {
        return $this->executePublish($submissionId, null, $requestId);
    }

    /** @return array{0:AdminContentReviewSubmission,1:Model} */
    private function executePublish(int $submissionId, ?User $publisher, ?string $requestId): array
    {
        return DB::transaction(function () use ($publisher, $submissionId, $requestId): array {
            $record = AdminContentReviewSubmission::query()->lockForUpdate()->findOrFail($submissionId);
            abort_if($record->status !== 'approved', 409, 'Only approved submissions can be published.');
            abort_unless(in_array($record->content_type, ['entertainment', 'video', 'episode'], true), 409, 'This content type cannot be published through this workflow.');

            $model = match ($record->content_type) {
                'video' => Video::class,
                'episode' => Episode::class,
                default => Entertainment::class,
            };

            $item = $model::query()->lockForUpdate()->findOrFail($record->content_id);
            $snapshotData = match ($record->content_type) {
                'video' => AdminContentSnapshot::forVideo($item),
                'episode' => AdminContentSnapshot::forEpisode($item),
                default => AdminContentSnapshot::forEntertainment($item),
            };

            $snapshot = json_encode($snapshotData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            abort_unless(hash_equals($record->snapshot_hash, hash('sha256', $snapshot)), 409, 'Content changed after approval; submit a new revision for review.');

            $revisionDiff = null;
            if (($record->revision_kind ?? 'initial') === 'published_update') {
                $revisionDiff = PublishedContentRevisionData::apply($record->content_type, $record, $item, $publisher?->getKey() ?? $record->reviewed_by);
            }

            $poster = $item->getAttribute('poster_url') ?: $item->getAttribute('thumbnail_url') ?: $item->getAttribute('poster_tv_url');
            $hasType = $record->content_type === 'episode'
                ? true
                : ($record->content_type === 'video' ? $item->getAttribute('type') === 'video' : (bool) $item->getAttribute('type'));
            abort_unless($item->getAttribute('name') && $hasType && $poster, 422, 'Content requires a title, type, and artwork before publication.');

            if (in_array($record->content_type, ['video', 'episode'], true)) {
                abort_unless(
                    $item->getAttribute('media_asset_id') || $item->getAttribute('video_url_input') || $item->getAttribute('bunny_video_url'),
                    422,
                    'Attach a processed media asset or configure a playback source before publishing this '.$record->content_type.'.',
                );
            }
            if ($mediaAssetId = $item->getAttribute('media_asset_id')) {
                $asset = MediaAsset::query()->find($mediaAssetId);
                abort_unless($asset && app(MediaReadinessService::class)->inspect($asset)['ready'], 409, 'The attached media asset is not fully processed and ready for publication.');
                if ($asset->quality_status !== 'approved') {
                    throw ValidationException::withMessages([
                        'media_asset_id' => ['The attached media asset must be QC-approved before publication.'],
                    ]);
                }
            }

            if (($record->revision_kind ?? 'initial') !== 'published_update') {
                $item->forceFill(['status' => true])->save();
            }
            $record->forceFill(['status' => 'published'])->save();
            AdminAuditLog::query()->create([
                'actor_id' => $publisher?->getKey(),
                'action' => $publisher ? 'content.published' : 'content.scheduled.published',
                'resource_type' => 'content_review_submission',
                'resource_id' => (string) $record->id,
                'request_id' => $requestId,
                'before_values' => ['status' => 'approved', 'proposed_changes' => $revisionDiff['before'] ?? null],
                'after_values' => ['status' => 'published', 'revision' => $record->revision, 'published_changes' => $revisionDiff['after'] ?? null],
                'outcome' => 'success',
                'created_at' => now('UTC'),
            ]);

            if ($revisionDiff !== null) {
                $contentType = $record->content_type;
                $contentId = (string) $item->getKey();
                $changedArtwork = array_key_exists('poster_url', $record->proposed_changes ?? []);
                $artworkUrl = $item->getAttribute('poster_url') ?: $item->getAttribute('thumbnail_url') ?: $item->getAttribute('poster_tv_url');
                $pageType = $contentType === 'entertainment' ? (string) ($item->getAttribute('type') ?: 'movie') : $contentType;
                DB::afterCommit(function () use ($contentType, $contentId, $changedArtwork, $artworkUrl, $pageType): void {
                    app(ApiCacheInvalidationService::class)->invalidateContentDetails($contentType, $contentId);
                    if ($changedArtwork && $artworkUrl && $this->isConfiguredPublicArtworkUrl($artworkUrl)) {
                        $table = match ($contentType) {
                            'episode' => 'episodes',
                            'video' => 'videos',
                            default => 'entertainments',
                        };
                        \App\Services\EventPublisher::dispatchThumbnailBlurHash($table, $contentId, $artworkUrl, $pageType);
                    }
                });
            }

            return [$record, $item];
        });
    }

    private function isConfiguredPublicArtworkUrl(string $url): bool
    {
        $candidate = parse_url($url);
        if (! is_array($candidate) || ! isset($candidate['scheme'], $candidate['host']) || ! in_array(strtolower($candidate['scheme']), ['http', 'https'], true)) {
            return false;
        }

        foreach ((array) config('filesystems.disks', []) as $disk) {
            $baseUrl = $disk['url'] ?? null;
            if (! is_string($baseUrl) || $baseUrl === '') {
                continue;
            }

            $base = parse_url($baseUrl);
            if (! is_array($base) || ! isset($base['scheme'], $base['host'])) {
                continue;
            }

            if (strtolower($candidate['scheme']) !== strtolower($base['scheme'])
                || strtolower($candidate['host']) !== strtolower($base['host'])
                || ($candidate['port'] ?? null) !== ($base['port'] ?? null)) {
                continue;
            }

            $basePath = rtrim($base['path'] ?? '', '/');
            $candidatePath = $candidate['path'] ?? '';
            if ($candidatePath !== $basePath && str_starts_with($candidatePath, $basePath.'/')) {
                return true;
            }
        }

        return false;
    }
}
