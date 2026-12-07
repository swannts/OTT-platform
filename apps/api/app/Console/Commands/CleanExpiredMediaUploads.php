<?php

namespace App\Console\Commands;

use App\Models\MediaUploadSession;
use App\Services\Media\MultipartUploadRecoveryService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\DB;

class CleanExpiredMediaUploads extends Command
{
    protected $signature = 'media:uploads-clean-expired';

    protected $description = 'Remove temporary files for expired media upload sessions.';

    public function handle(MultipartUploadRecoveryService $recovery): int
    {
        $count = 0;
        MediaUploadSession::query()
            ->whereIn('status', ['uploading', 'assembling', 'completing', 'failed', 'cleaning'])
            ->where('expires_at', '<', now())
            ->orderBy('expires_at')
            ->chunkById(100, function ($sessions) use (&$count, $recovery): void {
                foreach ($sessions as $session) {
                    if (in_array($session->provider, ['s3', 'r2'], true)) {
                        $outcome = $recovery->reconcileExpiredSession($session);
                        if (in_array($outcome, ['completed', 'failed', 'expired'], true)) {
                            $count++;
                        }
                        continue;
                    }

                    $claim = DB::transaction(function () use ($session) {
                        $locked = MediaUploadSession::query()->whereKey($session->id)->lockForUpdate()->first();
                        if (! $locked || ! in_array($locked->status, ['uploading', 'assembling', 'completing', 'failed', 'cleaning'], true)
                            || ($locked->completion_lease_expires_at && $locked->completion_lease_expires_at->isFuture())) return null;
                        $previousStatus = $locked->status;
                        $locked->forceFill(['status' => 'cleaning'])->save();
                        return [$locked, $previousStatus];
                    });
                    if (! $claim) {
                        continue;
                    }
                    [$session, $previousStatus] = $claim;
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
