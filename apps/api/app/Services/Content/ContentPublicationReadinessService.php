<?php

namespace App\Services\Content;

use App\Models\AdminContentReviewSubmission;
use App\Models\MediaAsset;
use App\Services\Media\MediaReadinessService;
use App\Support\Content\AdminContentSnapshot;
use App\Support\Content\PublishedContentRevisionData;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;
use Throwable;

final class ContentPublicationReadinessService
{
    /** @return array{ready:bool,checks:list<array{key:string,label:string,passed:bool,message:string}>} */
    public function inspect(AdminContentReviewSubmission $submission, Model $item): array
    {
        $checks = [];
        $checks[] = $this->check('approved', 'Review approval', $submission->status === 'approved', 'Only approved submissions can be published.');
        $snapshot = match ($submission->content_type) {
            'video' => AdminContentSnapshot::forVideo($item),
            'episode' => AdminContentSnapshot::forEpisode($item),
            default => AdminContentSnapshot::forEntertainment($item),
        };
        $snapshotJson = json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $snapshotCurrent = is_string($submission->snapshot_hash) && hash_equals($submission->snapshot_hash, hash('sha256', $snapshotJson));
        $checks[] = $this->check('approved_snapshot', 'Approved content snapshot', $snapshotCurrent, 'Content changed after approval; submit a new revision for review.');

        $effectiveItem = clone $item;
        $revisionValid = true;
        if (($submission->revision_kind ?? 'initial') === 'published_update') {
            try {
                $changes = PublishedContentRevisionData::normalize((array) $submission->proposed_changes);
                $revisionValid = is_string($submission->proposed_changes_hash)
                    && hash_equals($submission->proposed_changes_hash, PublishedContentRevisionData::hash($changes));
                if ($revisionValid) {
                    $effectiveItem->forceFill($changes);
                }
            } catch (Throwable) {
                $revisionValid = false;
            }
        }
        $checks[] = $this->check('revision_integrity', 'Proposed revision integrity', $revisionValid, 'The proposed content revision failed its integrity check.');

        $hasTitle = (bool) $effectiveItem->getAttribute('name');
        $hasType = $submission->content_type === 'episode'
            ? true
            : ($submission->content_type === 'video' ? $effectiveItem->getAttribute('type') === 'video' : (bool) $effectiveItem->getAttribute('type'));
        $hasArtwork = (bool) ($effectiveItem->getAttribute('poster_url') ?: $effectiveItem->getAttribute('thumbnail_url') ?: $effectiveItem->getAttribute('poster_tv_url'));
        $checks[] = $this->check('metadata', 'Title, type, and artwork', $hasTitle && $hasType && $hasArtwork, 'Content requires a title, type, and artwork before publication.');

        $requiresMedia = in_array($submission->content_type, ['video', 'episode'], true);
        $hasPlaybackSource = ! $requiresMedia || (bool) ($effectiveItem->getAttribute('media_asset_id') || $effectiveItem->getAttribute('video_url_input') || $effectiveItem->getAttribute('bunny_video_url'));
        $sourceMessage = 'Attach a processed media asset or configure a playback source before publishing this '.$submission->content_type.'.';
        $checks[] = $this->check('playback_source', 'Playback source', $hasPlaybackSource, $sourceMessage);

        $assetId = $effectiveItem->getAttribute('media_asset_id');
        $asset = $assetId ? MediaAsset::query()->find($assetId) : null;
        $assetReady = ! $assetId || ($asset && app(MediaReadinessService::class)->inspect($asset)['ready']);
        $checks[] = $this->check('media_processing', 'Media processing', $assetReady, 'The attached media asset is not fully processed and ready for publication.');
        $qualityApproved = ! $assetId || ($asset && $asset->quality_status === 'approved');
        $checks[] = $this->check('media_quality', 'Media quality review', $qualityApproved, 'The attached media asset must be QC-approved before publication.');

        return ['ready' => collect($checks)->every(fn (array $check): bool => $check['passed']), 'checks' => $checks];
    }

    public function assertReady(array $report): void
    {
        foreach ($report['checks'] as $check) {
            if ($check['passed']) {
                continue;
            }

            if (in_array($check['key'], ['approved', 'approved_snapshot'], true)) {
                abort(409, $check['message']);
            }
            if ($check['key'] === 'media_processing') {
                abort(409, $check['message']);
            }
            if ($check['key'] === 'media_quality') {
                throw ValidationException::withMessages(['media_asset_id' => [$check['message']]]);
            }
            abort(422, $check['message']);
        }
    }

    private function check(string $key, string $label, bool $passed, string $message): array
    {
        return ['key' => $key, 'label' => $label, 'passed' => $passed, 'message' => $passed ? 'Ready' : $message];
    }
}
