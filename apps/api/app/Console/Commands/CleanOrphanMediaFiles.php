<?php

namespace App\Console\Commands;

use App\Services\Media\OrphanMediaService;
use Illuminate\Console\Command;

class CleanOrphanMediaFiles extends Command
{
    protected $signature = 'media:clean-orphans {--dry-run : Report orphan media directories and stale upload sessions without deleting}';

    protected $description = 'Detect and clean unreferenced media directories and expired or cancelled upload sessions.';

    public function handle(OrphanMediaService $orphans): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $result = $orphans->clean($dryRun);
        $counts = $result['counts'];

        if ($dryRun) {
            $this->info(sprintf(
                '[Dry run] Found %d orphan rendition(s), %d original(s), %d track dir(s), %d stale upload session(s) (%d bytes).',
                $counts['renditions'],
                $counts['originals'],
                $counts['tracks'],
                $counts['stale_upload_sessions'],
                $result['total_orphan_bytes'],
            ));
        } else {
            $deleted = $result['deleted'];
            $this->info(sprintf(
                'Cleaned %d orphan rendition(s), %d original(s), %d track dir(s), %d stale upload session(s) (%d bytes freed).',
                $deleted['renditions'],
                $deleted['originals'],
                $deleted['tracks'],
                $deleted['stale_upload_sessions'],
                $deleted['bytes_freed'],
            ));
        }

        return self::SUCCESS;
    }
}
