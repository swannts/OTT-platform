<?php

namespace App\Services\Admin;

use App\Models\User;
use App\Notifications\AdminAnalyticsReportNotification;
use App\Services\AdminAnalyticsService;
use App\Support\Operations\OperationsEventLogger;
use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

final class ScheduledAnalyticsReportRunner
{
    private const BATCH_SIZE = 100;
    private const LEASE_MINUTES = 30;
    private const MAX_ATTEMPTS = 3;

    public function run(AdminAnalyticsService $analytics): void
    {
        $now = now();
        $expiredAt = $now->copy()->subMinutes(self::LEASE_MINUTES);
        $ids = DB::table('analytics_report_runs')->where(function ($query) use ($now, $expiredAt): void {
            $query->where(function ($queued) use ($now): void {
                $queued->where('status', 'queued')->where('scheduled_at', '<=', $now);
            })->orWhere(function ($processing) use ($expiredAt): void {
                $processing->where('status', 'processing')->where(function ($lease) use ($expiredAt): void {
                    $lease->whereNull('claimed_at')->orWhere('claimed_at', '<=', $expiredAt);
                });
            });
        })->orderBy('id')->limit(self::BATCH_SIZE)->pluck('id');

        foreach ($ids as $id) {
            $claimToken = $this->claim((int) $id);
            if ($claimToken !== null) $this->generate((int) $id, $claimToken, $analytics);
        }
    }

    private function claim(int $id): ?string
    {
        return DB::transaction(function () use ($id): ?string {
            $report = DB::table('analytics_report_runs')->where('id', $id)->lockForUpdate()->first();
            if ($report === null) return null;

            $now = now();
            $queued = $report->status === 'queued' && CarbonImmutable::parse($report->scheduled_at)->lessThanOrEqualTo($now);
            $expiredProcessing = $report->status === 'processing'
                && ($report->claimed_at === null || CarbonImmutable::parse($report->claimed_at)->lessThanOrEqualTo($now->copy()->subMinutes(self::LEASE_MINUTES)));
            if (! $queued && ! $expiredProcessing) return null;

            $attempts = (int) $report->attempts;
            if ($attempts >= self::MAX_ATTEMPTS) {
                DB::table('analytics_report_runs')->where('id', $id)->where('status', $report->status)->update([
                    'status' => 'failed', 'error_code' => 'recovery_attempts_exhausted',
                    'result' => null, 'generated_at' => null, 'claim_token' => null, 'claimed_at' => null, 'updated_at' => $now,
                ]);
                $this->notifyOwner((int) $report->requested_by, $id, $report->metric_group, 'failed');
                return null;
            }

            $token = (string) Str::uuid7();
            DB::table('analytics_report_runs')->where('id', $id)->update([
                'status' => 'processing', 'claim_token' => $token, 'claimed_at' => $now,
                'attempts' => $attempts + 1, 'error_code' => null, 'result' => null, 'generated_at' => null, 'updated_at' => $now,
            ]);

            return $token;
        }, 3);
    }

    private function generate(int $id, string $claimToken, AdminAnalyticsService $analytics): void
    {
        $report = DB::table('analytics_report_runs')->where('id', $id)->where('claim_token', $claimToken)->first();
        if ($report === null) return;

        $user = User::query()->find($report->requested_by);
        $permission = AdminAnalyticsService::GROUP_PERMISSIONS[$report->metric_group] ?? null;
        if (! $user || ! $permission || ! ExplicitPermission::allows($user, Permissions::ANALYTICS_EXPORT) || ! ExplicitPermission::allows($user, $permission)) {
            $this->finish($id, $claimToken, ['status' => 'failed', 'error_code' => 'permission_revoked']);
            return;
        }

        try {
            $result = $analytics->group($report->metric_group, CarbonImmutable::parse($report->date_from), CarbonImmutable::parse($report->date_to));
            $this->finish($id, $claimToken, [
                'status' => 'ready', 'result' => json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                'error_code' => null, 'generated_at' => now(),
            ]);
        } catch (Throwable $exception) {
            Log::error('Scheduled analytics report generation failed.', ['report_run_id' => $id, 'exception' => $exception::class]);
            $this->finish($id, $claimToken, ['status' => 'failed', 'error_code' => 'generation_failed']);
            try {
                app(OperationsEventLogger::class)->record('analytics.report.failed');
            } catch (Throwable) {
                Log::warning('Scheduled analytics report failure could not be added to operations events.', ['report_run_id' => $id]);
            }
        }
    }

    private function finish(int $id, string $claimToken, array $changes): void
    {
        DB::transaction(function () use ($id, $claimToken, $changes): void {
            $updated = DB::table('analytics_report_runs')->where('id', $id)->where('status', 'processing')->where('claim_token', $claimToken)->update($changes + [
                'claim_token' => null, 'claimed_at' => null, 'updated_at' => now(),
            ]);
            if ($updated !== 1 || ! in_array($changes['status'] ?? null, ['ready', 'failed'], true)) return;

            $report = DB::table('analytics_report_runs')->where('id', $id)->first(['requested_by', 'metric_group']);
            if ($report !== null) $this->notifyOwner((int) $report->requested_by, $id, $report->metric_group, $changes['status']);
        }, 3);
    }

    private function notifyOwner(int $userId, int $reportId, string $metricGroup, string $status): void
    {
        $user = User::query()->find($userId);
        $permission = AdminAnalyticsService::GROUP_PERMISSIONS[$metricGroup] ?? null;
        if (! $user || ! $permission || ! ExplicitPermission::allows($user, Permissions::ANALYTICS_EXPORT) || ! ExplicitPermission::allows($user, $permission)) return;

        $user->notify(new AdminAnalyticsReportNotification($reportId, $metricGroup, $status));
    }
}
