<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Notifications\AdminMediaProcessingFailureNotification;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

final class NotifyFailedMediaJobs extends Command
{
    protected $signature = 'admin:media-failure-alerts {--limit=200}';

    protected $description = 'Notify authorized media operators about failed processing jobs';

    public function handle(): int
    {
        if (! Schema::hasTable('media_processing_jobs') || ! Schema::hasTable('admin_media_job_alerts')) {
            return self::SUCCESS;
        }

        $limit = max(1, min(1000, (int) $this->option('limit')));
        $candidates = DB::table('media_processing_jobs as jobs')
            ->join('media_assets as assets', 'assets.id', '=', 'jobs.media_asset_id')
            ->where('jobs.status', 'failed')->whereNull('assets.deleted_at')
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('admin_media_job_alerts as alerts')->whereColumn('alerts.media_processing_job_id', 'jobs.id'))
            ->orderBy('jobs.id')->limit($limit)
            ->get(['jobs.id', 'jobs.failure_code', 'assets.original_name']);
        $sent = 0;

        foreach ($candidates as $candidate) {
            $delivered = DB::transaction(function () use ($candidate): bool {
                $job = DB::table('media_processing_jobs')->where('id', $candidate->id)->lockForUpdate()->first();
                if (! $job || $job->status !== 'failed' || DB::table('admin_media_job_alerts')->where('media_processing_job_id', $job->id)->exists()) {
                    return false;
                }
                $asset = DB::table('media_assets')->where('id', $job->media_asset_id)->whereNull('deleted_at')->first(['original_name']);
                if (! $asset) return false;

                $recipients = User::query()->where('status', 1)->where('is_banned', 0)
                    ->whereHas('roles', fn ($roles) => $roles->where('roles.is_admin_role', true)->where('roles.is_active', true)
                        ->whereHas('permissions', fn ($permissions) => $permissions->where('permissions.name', 'media.processing.manage')))
                    ->get();
                if ($recipients->isEmpty()) return false;

                DB::table('admin_media_job_alerts')->insert([
                    'id' => (string) Str::uuid7(),
                    'media_processing_job_id' => $job->id,
                    'failure_code' => $job->failure_code ?: 'unknown_failure',
                    'created_at' => now('UTC'),
                ]);
                foreach ($recipients as $recipient) {
                    $recipient->notify(new AdminMediaProcessingFailureNotification(
                        (string) $asset->original_name,
                        (string) ($job->failure_code ?: 'unknown_failure'),
                    ));
                }

                return true;
            }, 3);

            if ($delivered) $sent++;
        }

        $this->info("Delivered {$sent} media processing failure alert(s).");
        return self::SUCCESS;
    }
}
