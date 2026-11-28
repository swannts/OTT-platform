<?php

namespace App\Console\Commands;

use App\Models\MediaUploadSession;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

class CleanExpiredMediaUploads extends Command
{
    protected $signature = 'media:uploads-clean-expired';

    protected $description = 'Remove temporary files for expired media upload sessions.';

    public function handle(): int
    {
        $count = 0;
        MediaUploadSession::query()
            ->whereIn('status', ['uploading', 'assembling'])
            ->where('expires_at', '<', now())
            ->orderBy('expires_at')
            ->chunkById(100, function ($sessions) use (&$count): void {
                foreach ($sessions as $session) {
                    if ($session->provider === 'bunny') {
                        $session->update(['status' => 'expired']);
                        if ($session->asset) {
                            $session->asset->forceFill([
                                'status' => 'failed', 'upload_status' => 'expired',
                                'failure_code' => 'upload_authorization_expired',
                            ])->save();
                            $session->asset->processingJobs()->whereIn('status', ['queued', 'processing'])->update([
                                'status' => 'failed', 'failure_code' => 'upload_authorization_expired',
                                'completed_at' => now(),
                            ]);
                        }
                        $count++;
                        continue;
                    }
                    Storage::disk('private')->deleteDirectory("media/uploads/{$session->id}");
                    $session->update(['status' => 'expired']);
                    $count++;
                }
            }, 'id');

        $this->info("Removed temporary files for {$count} expired media upload sessions.");
        return self::SUCCESS;
    }
}
