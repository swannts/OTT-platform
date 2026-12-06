<?php

namespace App\Console\Commands;

use App\Models\AdminContentReviewSubmission;
use App\Services\Content\AdminContentPublicationService;
use App\Support\Operations\OperationsEventLogger;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Entertainment\Models\Entertainment;
use Modules\Episode\Models\Episode;
use Modules\Video\Models\Video;

class PublishScheduledContent extends Command
{
    protected $signature = 'content:publish-scheduled';

    protected $description = 'Publish approved content submissions whose release date or license window has started.';

    public function handle(
        AdminContentPublicationService $publication,
        OperationsEventLogger $operationsEvents,
    ): int {
        $today = now('UTC')->endOfDay();
        $now = now('UTC');
        $hasLicenseWindows = Schema::hasTable('content_license_windows');

        $submissions = AdminContentReviewSubmission::query()
            ->where('status', 'approved')
            ->whereIn('content_type', ['entertainment', 'video', 'episode'])
            ->orderBy('id')
            ->get();

        $publishedCount = 0;
        $failedCount = 0;

        foreach ($submissions as $submission) {
            $item = $this->resolveContent($submission->content_type, (string) $submission->content_id);
            if (! $item || (bool) $item->getAttribute('status')) {
                continue;
            }

            $hasPendingConflict = AdminContentReviewSubmission::query()
                ->where('content_type', $submission->content_type)
                ->where('content_id', $submission->content_id)
                ->where('status', 'in_review')
                ->exists();

            if ($hasPendingConflict) {
                continue;
            }

            $releaseReady = $item->getAttribute('release_date') !== null
                && $item->release_date->lte($today);

            $licenseReady = false;
            if (! $releaseReady && $hasLicenseWindows) {
                $contentTypes = array_values(array_unique(array_filter([
                    $submission->content_type,
                    $item->getAttribute('type'),
                ])));

                $licenseReady = DB::table('content_license_windows')
                    ->whereIn('content_type', $contentTypes)
                    ->where('content_id', (string) $submission->content_id)
                    ->whereNotNull('starts_at')
                    ->where('starts_at', '<=', $now)
                    ->where(function ($query) use ($now): void {
                        $query->whereNull('ends_at')->orWhere('ends_at', '>', $now);
                    })
                    ->exists();
            }

            if (! $releaseReady && ! $licenseReady) {
                continue;
            }

            try {
                $publication->publishScheduled((int) $submission->id);
                $publishedCount++;
                $operationsEvents->record('content.scheduled.published');
                $this->info("Published {$submission->content_type}:{$submission->content_id} (submission #{$submission->id}).");
            } catch (\Throwable $e) {
                $failedCount++;
                $operationsEvents->record('content.scheduled.publish_failed');
                $this->warn("Failed to publish {$submission->content_type}:{$submission->content_id} (submission #{$submission->id}): {$e->getMessage()}");
            }
        }

        $this->info("Scheduled publication complete: {$publishedCount} published, {$failedCount} failed.");

        return self::SUCCESS;
    }

    private function resolveContent(string $contentType, string $contentId): ?Model
    {
        return match ($contentType) {
            'entertainment' => Entertainment::query()->find($contentId),
            'video' => Video::query()->find($contentId),
            'episode' => Episode::query()->find($contentId),
            default => null,
        };
    }
}
