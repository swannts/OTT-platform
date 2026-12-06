<?php

namespace App\Console\Commands;

use App\Models\MediaUploadSession;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\DB;

class CleanExpiredMediaUploads extends Command
{
    protected $signature = 'media:uploads-clean-expired';

    protected $description = 'Remove temporary files for expired media upload sessions.';

    public function handle(): int
    {
        $count = 0;
        MediaUploadSession::query()
            ->whereIn('status', ['uploading', 'assembling', 'completing', 'failed', 'cleaning'])
            ->where('expires_at', '<', now())
            ->orderBy('expires_at')
            ->chunkById(100, function ($sessions) use (&$count): void {
                foreach ($sessions as $session) {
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
                    if ($session->provider === 'bunny' || in_array($session->provider, ['s3', 'r2'], true)) {
                        if (in_array($session->provider, ['s3', 'r2'], true) && $session->asset && $session->provider_video_id) {
                            try {
                                $provider = app(\App\Services\Media\MediaProviderManager::class)->driver($session->provider);
                                if ($provider instanceof \App\Services\Media\S3MediaProvider) {
                                    $provider->abortMultipartUpload($session->asset, (string) $session->provider_video_id);
                                    if ($previousStatus === 'failed' && $session->asset->upload_status === 'failed'
                                        && ! $session->asset->processingJobs()->exists()) {
                                        $provider->deleteVideo($session->asset);
                                    }
                                }
                            } catch (\Throwable) {
                                // Keep the session eligible for a later cleanup attempt.
                                $session->forceFill(['status' => $previousStatus])->save();
                                continue;
                            }
                        }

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
