<?php

declare(strict_types=1);

namespace App\Services\Analytics;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

final class AnalyticsAlertService
{
    /** @var list<string> */
    public const SUPPORTED_METRICS = [
        'revenue_decline_pct',
        'payment_failure_rate_pct',
        'settlement_delay_hours',
        'refund_rate_pct',
        'subscription_churn_rate_pct',
        'renewal_decline_pct',
        'playback_error_rate_pct',
        'startup_latency_p95_ms',
        'rebuffering_ratio_pct',
        'livetv_outage_count',
        'cdn_error_rate_pct',
        'storage_utilization_pct',
        'queue_backlog_depth',
        'licensing_expiring_days',
        'ad_overspend_pct',
        'missed_target_pct',
        'stale_analytics_minutes',
    ];

    public function evaluateAll(): array
    {
        $lock = Cache::lock('analytics:alerts:evaluate', 90);
        if (! $lock->get()) {
            return ['status' => 'skipped_locked', 'evaluated_rules' => 0, 'triggered_events' => 0];
        }

        try {
            $rules = DB::table('analytics_alert_rules')->where('is_active', true)->get();
            $now = now('UTC');
            $triggered = 0;

            foreach ($rules as $rule) {
                $windowMin = max(5, (int) ($rule->window_minutes ?? 60));
                $measurement = $this->measureMetric((string) $rule->metric_key, $windowMin, $now);

                DB::table('analytics_alert_rules')->where('id', $rule->id)->update([
                    'last_evaluated_at' => $now,
                    'updated_at' => $now,
                ]);

                if ($measurement === null) {
                    continue;
                }

                $minSample = (int) ($rule->min_sample_size ?? 1);
                if (($measurement['sample_size'] ?? 1) < $minSample) {
                    continue;
                }

                $observed = (float) $measurement['value'];
                $threshold = (float) ($rule->critical_threshold ?? $rule->warning_threshold ?? 0);
                $operator = (string) ($rule->operator ?? '>=');

                $breached = match ($operator) {
                    '>' => $observed > $threshold,
                    '<' => $observed < $threshold,
                    '<=' => $observed <= $threshold,
                    default => $observed >= $threshold,
                };

                if (! $breached) {
                    continue;
                }

                $severity = (string) ($rule->severity ?? 'warning');
                if ($rule->critical_threshold !== null && $this->matchesOperator($observed, (float) $rule->critical_threshold, $operator)) {
                    $severity = 'critical';
                }

                $dedupeKey = $rule->id.':'.$rule->metric_key;
                $cooldownMin = max(5, (int) ($rule->cooldown_minutes ?? 60));

                $created = DB::transaction(function () use ($rule, $dedupeKey, $cooldownMin, $now, $observed, $threshold, $severity, $measurement): bool {
                    $recent = DB::table('analytics_alert_events')
                        ->where('dedupe_key', $dedupeKey)
                        ->where('triggered_at', '>=', $now->copy()->subMinutes($cooldownMin))
                        ->lockForUpdate()
                        ->exists();

                    if ($recent) {
                        return false;
                    }

                    $incidentId = $this->createDepartmentalTaskIfSupported($rule, $observed, $threshold, $severity, $now);

                    DB::table('analytics_alert_events')->insert([
                        'id' => (string) Str::uuid7(),
                        'rule_id' => $rule->id,
                        'dedupe_key' => $dedupeKey,
                        'severity' => $severity,
                        'metric_key' => $rule->metric_key,
                        'observed_value' => $observed,
                        'threshold_value' => $threshold,
                        'status' => 'open',
                        'incident_id' => $incidentId,
                        'context' => json_encode($measurement),
                        'triggered_at' => $now,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);

                    return true;
                });

                if ($created) {
                    $triggered++;
                }
            }

            return [
                'status' => 'completed',
                'evaluated_rules' => $rules->count(),
                'triggered_events' => $triggered,
            ];
        } finally {
            $lock->release();
        }
    }

    private function matchesOperator(float $observed, float $threshold, string $operator): bool
    {
        return match ($operator) {
            '>' => $observed > $threshold,
            '<' => $observed < $threshold,
            '<=' => $observed <= $threshold,
            default => $observed >= $threshold,
        };
    }

    /**
     * @return ?array{value: float, sample_size: int, meta?: array<string, mixed>}
     */
    private function measureMetric(string $metricKey, int $windowMinutes, Carbon $now): ?array
    {
        $since = $now->copy()->subMinutes($windowMinutes);
        $priorStart = $since->copy()->subMinutes($windowMinutes);

        return match ($metricKey) {
            'revenue_decline_pct' => $this->measureRevenueDecline($since, $priorStart, $now),
            'payment_failure_rate_pct' => $this->measurePaymentFailureRate($since, $now),
            'settlement_delay_hours' => $this->measureSettlementDelay($now),
            'refund_rate_pct' => $this->measureRefundRate($since, $now),
            'subscription_churn_rate_pct', 'renewal_decline_pct' => $this->measureSubscriptionChurn($since, $priorStart, $now, $metricKey),
            'playback_error_rate_pct' => $this->measurePlaybackErrorRate($since, $now),
            'startup_latency_p95_ms' => $this->measureStartupLatencyP95($since, $now),
            'rebuffering_ratio_pct' => $this->measureRebufferingRatio($since, $now),
            'livetv_outage_count' => $this->measureLivetvOutages(),
            'cdn_error_rate_pct' => $this->measureCdnErrorRate($since, $now),
            'storage_utilization_pct' => $this->measureLatestOperationalMetric('storage_utilization_pct'),
            'queue_backlog_depth' => $this->measureQueueBacklog(),
            'licensing_expiring_days' => $this->measureLicensingExpiringDays($now),
            'ad_overspend_pct' => $this->measureAdOverspendPct(),
            'missed_target_pct' => $this->measureMissedTargetPct(),
            'stale_analytics_minutes' => $this->measureStaleAnalyticsMinutes($now),
            default => null,
        };
    }

    private function measureRevenueDecline(Carbon $since, Carbon $priorStart, Carbon $now): ?array
    {
        $current = (int) DB::table('verified_payments')->whereNotNull('fulfilled_at')->whereBetween('fulfilled_at', [$since, $now])->where('currency', 'BDT')->sum('amount_minor');
        $prior = (int) DB::table('verified_payments')->whereNotNull('fulfilled_at')->whereBetween('fulfilled_at', [$priorStart, $since])->where('currency', 'BDT')->sum('amount_minor');
        if ($prior <= 0) {
            return null;
        }

        return ['value' => round((($prior - $current) / $prior) * 100, 2), 'sample_size' => 1, 'meta' => ['current_minor' => $current, 'prior_minor' => $prior]];
    }

    private function measurePaymentFailureRate(Carbon $since, Carbon $now): ?array
    {
        $failed = (int) DB::table('analytics_events')->where('event_type', 'payment_failed')->whereBetween('occurred_at', [$since, $now])->count();
        $succeeded = (int) DB::table('verified_payments')->whereBetween('created_at', [$since, $now])->count();
        $total = $failed + $succeeded;
        if ($total === 0) {
            return null;
        }

        return ['value' => round(($failed / $total) * 100, 2), 'sample_size' => $total];
    }

    private function measureSettlementDelay(Carbon $now): ?array
    {
        if (! Schema::hasTable('merchant_settlement_batches')) {
            return null;
        }
        $oldest = DB::table('merchant_settlement_batches')->where('status', '!=', 'reconciled')->min('created_at');
        if (! $oldest) {
            return ['value' => 0.0, 'sample_size' => 1];
        }

        return ['value' => round(Carbon::parse((string) $oldest, 'UTC')->diffInMinutes($now) / 60, 2), 'sample_size' => 1];
    }

    private function measureRefundRate(Carbon $since, Carbon $now): ?array
    {
        $gross = (int) DB::table('verified_payments')->whereNotNull('fulfilled_at')->whereBetween('fulfilled_at', [$since, $now])->sum('amount_minor');
        $refunded = (int) DB::table('refund_requests')->where('status', 'executed')->whereBetween('executed_at', [$since, $now])->sum('amount_minor');
        if ($gross <= 0) {
            return null;
        }

        return ['value' => round(($refunded / $gross) * 100, 2), 'sample_size' => 1];
    }

    private function measureSubscriptionChurn(Carbon $since, Carbon $priorStart, Carbon $now, string $metricKey): ?array
    {
        $expiring = DB::table('subscriptions')->whereNull('deleted_at')->whereBetween('end_date', [$since, $now])->pluck('user_id')->unique();
        $total = $expiring->count();
        if ($total === 0) {
            return null;
        }
        $renewed = DB::table('subscriptions')->whereNull('deleted_at')->whereIn('user_id', $expiring)->where('created_at', '>=', $since)->distinct()->count('user_id');
        $churnPct = round((($total - $renewed) / $total) * 100, 2);

        return ['value' => $metricKey === 'renewal_decline_pct' ? max(0.0, 100.0 - round(($renewed / $total) * 100, 2)) : $churnPct, 'sample_size' => $total];
    }

    private function measurePlaybackErrorRate(Carbon $since, Carbon $now): ?array
    {
        $starts = (int) DB::table('analytics_events')->where('event_type', 'playback_started')->whereBetween('occurred_at', [$since, $now])->count();
        $errors = (int) DB::table('analytics_events')->where('event_type', 'playback_error')->whereBetween('occurred_at', [$since, $now])->count();
        $total = $starts + $errors;
        if ($total === 0) {
            return null;
        }

        return ['value' => round(($errors / $total) * 100, 2), 'sample_size' => $total];
    }

    private function measureStartupLatencyP95(Carbon $since, Carbon $now): ?array
    {
        $latencies = DB::table('analytics_events')
            ->where('event_type', 'playback_started')
            ->whereBetween('occurred_at', [$since, $now])
            ->whereNotNull('buffer_ms')
            ->orderBy('buffer_ms')
            ->pluck('buffer_ms')
            ->map(fn ($v) => (int) $v)
            ->all();

        $count = count($latencies);
        if ($count === 0) {
            return null;
        }
        $idx = (int) min($count - 1, floor($count * 0.95));

        return ['value' => (float) $latencies[$idx], 'sample_size' => $count];
    }

    private function measureRebufferingRatio(Carbon $since, Carbon $now): ?array
    {
        $row = DB::table('analytics_events')
            ->where('event_category', 'playback')
            ->whereBetween('occurred_at', [$since, $now])
            ->selectRaw('COALESCE(SUM(buffer_ms), 0) as buf_ms, COALESCE(SUM(watched_seconds), 0) as watch_sec, COUNT(*) as cnt')
            ->first();

        $watchMs = ((int) ($row->watch_sec ?? 0)) * 1000;
        if ($watchMs <= 0) {
            return null;
        }

        return ['value' => round(((int) $row->buf_ms / $watchMs) * 100, 2), 'sample_size' => (int) $row->cnt];
    }

    private function measureLivetvOutages(): ?array
    {
        if (! Schema::hasTable('live_tv_health_probes')) {
            return null;
        }
        $failed = (int) DB::table('live_tv_health_probes')
            ->where('checked_at', '>=', now('UTC')->subMinutes(30))
            ->where('status', '!=', 'healthy')
            ->distinct()
            ->count('channel_id');

        return ['value' => (float) $failed, 'sample_size' => 1];
    }

    private function measureCdnErrorRate(Carbon $since, Carbon $now): ?array
    {
        $total = (int) DB::table('analytics_events')->where('event_category', 'playback')->whereBetween('occurred_at', [$since, $now])->count();
        if ($total === 0) {
            return null;
        }
        $cdnErr = (int) DB::table('analytics_events')
            ->where('event_type', 'playback_error')
            ->whereBetween('occurred_at', [$since, $now])
            ->where('metadata', 'like', '%cdn%')
            ->count();

        return ['value' => round(($cdnErr / $total) * 100, 2), 'sample_size' => $total];
    }

    private function measureLatestOperationalMetric(string $metric): ?array
    {
        if (! Schema::hasTable('operational_health_checks')) {
            return null;
        }
        $val = DB::table('operational_health_checks')->where('check_key', $metric)->orderByDesc('checked_at')->value('numeric_value');

        return $val !== null ? ['value' => (float) $val, 'sample_size' => 1] : null;
    }

    private function measureQueueBacklog(): ?array
    {
        if (! Schema::hasTable('media_transcoding_jobs')) {
            return null;
        }
        $depth = (int) DB::table('media_transcoding_jobs')->whereIn('status', ['queued', 'pending', 'failed'])->count();

        return ['value' => (float) $depth, 'sample_size' => 1];
    }

    private function measureLicensingExpiringDays(Carbon $now): ?array
    {
        if (! Schema::hasTable('licensor_contracts')) {
            return null;
        }
        $nextExpiry = DB::table('licensor_contracts')->where('status', 'active')->where('end_date', '>=', $now->toDateString())->min('end_date');
        if (! $nextExpiry) {
            return null;
        }

        return ['value' => (float) max(0, $now->diffInDays(Carbon::parse((string) $nextExpiry, 'UTC'), false)), 'sample_size' => 1];
    }

    private function measureAdOverspendPct(): ?array
    {
        if (! Schema::hasTable('ad_campaigns')) {
            return null;
        }
        $campaigns = DB::table('ad_campaigns')->where('status', 'active')->where('budget_minor', '>', 0)->get(['budget_minor', 'spent_minor']);
        if ($campaigns->isEmpty()) {
            return null;
        }
        $maxPct = 0.0;
        foreach ($campaigns as $c) {
            $maxPct = max($maxPct, ((int) $c->spent_minor / (int) $c->budget_minor) * 100);
        }

        return ['value' => round($maxPct, 2), 'sample_size' => $campaigns->count()];
    }

    private function measureMissedTargetPct(): ?array
    {
        if (! Schema::hasTable('executive_targets')) {
            return null;
        }
        $missed = (int) DB::table('executive_targets')->where('status', 'behind')->count();
        $total = (int) DB::table('executive_targets')->count();
        if ($total === 0) {
            return null;
        }

        return ['value' => round(($missed / $total) * 100, 2), 'sample_size' => $total];
    }

    private function measureStaleAnalyticsMinutes(Carbon $now): ?array
    {
        $lastFinished = DB::table('analytics_aggregation_runs')->where('status', 'completed')->max('finished_at');
        if (! $lastFinished) {
            return ['value' => 9999.0, 'sample_size' => 1];
        }

        return ['value' => (float) Carbon::parse((string) $lastFinished, 'UTC')->diffInMinutes($now), 'sample_size' => 1];
    }

    private function createDepartmentalTaskIfSupported(object $rule, float $observed, float $threshold, string $severity, Carbon $now): ?string
    {
        if (! Schema::hasTable('admin_tasks')) {
            return null;
        }

        $taskId = (string) Str::uuid7();
        DB::table('admin_tasks')->insert([
            'id' => $taskId,
            'title' => "[{$severity}] Alert: {$rule->name} ({$rule->metric_key})",
            'description' => "Observed {$observed} vs threshold {$threshold}.",
            'status' => 'open',
            'priority' => $severity === 'critical' ? 'urgent' : 'high',
            'department_id' => $rule->department_id ?? null,
            'created_by' => $rule->created_by ?? null,
            'due_at' => $now->copy()->addHours($severity === 'critical' ? 2 : 12),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return $taskId;
    }
}
