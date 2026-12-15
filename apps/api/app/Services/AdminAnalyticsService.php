<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class AdminAnalyticsService
{
    private const REALTIME_WINDOW_MINUTES = 5;
    private const STARTUP_FAILURE_ALERT_THRESHOLD = 5;
    private const REBUFFER_ALERT_THRESHOLD = 30;
    private const STARTUP_TIME_ALERT_MS = 8000;
    private const STARTUP_SAMPLE_MINIMUM = 3;

    public const GROUP_PERMISSIONS = [
        'audience' => 'analytics.audience.view',
        'subscriptions' => 'analytics.subscriptions.view',
        'content' => 'analytics.content.view',
        'revenue' => 'analytics.revenue.view',
        'playback' => 'analytics.playback.view',
    ];

    public function dashboard(CarbonImmutable $from, CarbonImmutable $to, array $permissions, array $filters = []): array
    {
        $groups = array_values(array_filter(array_keys(self::GROUP_PERMISSIONS), fn (string $group): bool => in_array(self::GROUP_PERMISSIONS[$group], $permissions, true)));
        $filters = array_filter($filters, fn ($value): bool => $value !== null && $value !== '');
        $key = 'admin.analytics.'.hash('sha256', json_encode([$from->toDateString(), $to->toDateString(), $groups, $filters]));
        return Cache::remember($key, now()->addMinute(), function () use ($from, $to, $groups, $filters): array {
            $data = ['range' => ['from' => $from->toDateString(), 'to' => $to->toDateString()], 'metric_definitions' => $this->definitions()];
            foreach ($groups as $group) $data[$group] = $this->group($group, $from, $to, $filters);
            return $data;
        });
    }

    public function realtime(): array
    {
        $now = now();
        $activeStreams = DB::table('playback_sessions')->whereIn('user_id', $this->customerIdsQuery())->whereNull('ended_at')
            ->where('expires_at', '>', $now)->where('last_heartbeat_at', '>=', $now->copy()->subMinutes(2));
        $activeViewers = (clone $activeStreams)->distinct()->count('user_id');
        $activeVisitors = Schema::hasTable('visitor_analytics_events')
            ? DB::table('visitor_analytics_events')->where('event_name', 'page_view')
                ->where('occurred_at', '>=', $now->copy()->subMinutes(5))->distinct('visitor_id')->count('visitor_id')
            : 0;
        $alerts = [];
        if (Schema::hasTable('playback_diagnostic_events')) {
            $recent = DB::table('playback_diagnostic_events')->whereIn('user_id', $this->customerIdsQuery())
                ->where('occurred_at', '>=', $now->copy()->subMinutes(self::REALTIME_WINDOW_MINUTES));
            $startupFailures = (clone $recent)->whereIn('event_code', ['playback.startup_failed', 'playback.client_error.manifest_error', 'playback.client_error.license_error'])->count();
            $rebufferEvents = (clone $recent)->where('event_code', 'playback.rebuffered')->count();
            if ($startupFailures >= self::STARTUP_FAILURE_ALERT_THRESHOLD) {
                $alerts[] = ['code' => 'startup_failures', 'severity' => 'error', 'observed' => $startupFailures, 'threshold' => self::STARTUP_FAILURE_ALERT_THRESHOLD, 'message' => "{$startupFailures} playback startup failures in the last five minutes."];
            }
            if ($rebufferEvents >= self::REBUFFER_ALERT_THRESHOLD) {
                $alerts[] = ['code' => 'rebuffer_events', 'severity' => 'warning', 'observed' => $rebufferEvents, 'threshold' => self::REBUFFER_ALERT_THRESHOLD, 'message' => "{$rebufferEvents} rebuffer events in the last five minutes."];
            }
            if (Schema::hasColumn('playback_diagnostic_events', 'duration_ms')) {
                $startupSamples = (clone $recent)->where('event_code', 'playback.started');
                $sampleCount = (clone $startupSamples)->whereNotNull('duration_ms')->count();
                $averageStartupMs = (clone $startupSamples)->avg('duration_ms');
                if ($sampleCount >= self::STARTUP_SAMPLE_MINIMUM && $averageStartupMs >= self::STARTUP_TIME_ALERT_MS) {
                    $alerts[] = ['code' => 'slow_startup', 'severity' => 'warning', 'observed' => (int) round($averageStartupMs), 'threshold' => self::STARTUP_TIME_ALERT_MS, 'message' => 'Average startup time exceeded eight seconds in the last five minutes.'];
                }
            }
        }

        return [
            'active_viewers' => $activeViewers,
            'active_streams' => $activeStreams->count(),
            'active_visitor_sessions' => $activeVisitors,
            'measured_at' => $now->toIso8601String(),
            'viewer_window_seconds' => 120,
            'visitor_window_seconds' => 300,
            'alerts' => $alerts,
        ];
    }

    public function group(string $group, CarbonImmutable $from, CarbonImmutable $to, array $filters = []): array
    {
        return match ($group) {
            'audience' => $this->audience($from, $to, $filters),
            'subscriptions' => $this->subscriptions($from, $to),
            'content' => $this->content($from, $to, $filters),
            'revenue' => $this->revenue($from, $to),
            'playback' => $this->playback($from, $to, $filters),
            default => abort(422, 'Unknown analytics report group.'),
        };
    }

    private function audience(CarbonImmutable $from, CarbonImmutable $to, array $filters = []): array
    {
        $activeViews = DB::table('entertainment_views')->select('user_id')->whereBetween('created_at', [$from, $to->endOfDay()])->whereNotNull('user_id');
        $activeIds = $activeViews->union(DB::table('playback_sessions')->select('user_id')->whereBetween('last_heartbeat_at', [$from, $to->endOfDay()])->whereNotNull('user_id'));
        $customerIds = $this->customerIdsQuery();
        $eligibleActive = DB::query()->fromSub($activeIds, 'activities')->joinSub($customerIds, 'customer_accounts', 'customer_accounts.id', '=', 'activities.user_id')->select('customer_accounts.id');
        $countryCounts = collect();
        if (Schema::hasColumn('users', 'country_code')) {
            $countryCounts = DB::table('users')->whereIn('users.id', $eligibleActive)
                ->selectRaw("COALESCE(NULLIF(UPPER(country_code), ''), 'UNKNOWN') as country, COUNT(DISTINCT users.id) as accounts")
                ->groupBy('country')->havingRaw('COUNT(*) >= 5')->orderByDesc('accounts')->limit(20)->get();
        }
        $searchTerms = Schema::hasTable('user_search_histories')
            ? DB::table('user_search_histories')->whereBetween('created_at', [$from, $to->endOfDay()])->whereNotNull('search_query')->where('search_query', 'not like', '%@%')->whereRaw("search_query NOT REGEXP '[0-9]'")->whereRaw('CHAR_LENGTH(TRIM(search_query)) BETWEEN 2 AND 60')
                ->selectRaw('LOWER(TRIM(search_query)) as term, COUNT(*) as searches')->groupBy('term')->havingRaw('COUNT(*) >= 5')->orderByDesc('searches')->limit(20)->get()
                ->map(fn ($row): array => ['term' => $row->term, 'searches' => (int) $row->searches])->all()
            : [];
        return [
            'new_accounts' => DB::table('users')->whereIn('id', $customerIds)->whereBetween('created_at', [$from, $to->endOfDay()])->count(),
            'active_accounts' => DB::query()->fromSub($eligibleActive, 'active_customer_accounts')->count(),
            'new_subscribers' => DB::table('subscriptions')->whereIn('user_id', $customerIds)->whereBetween('start_date', [$from, $to->endOfDay()])->whereNull('deleted_at')->where('is_trial', false)->distinct('user_id')->count('user_id'),
            'geography' => $countryCounts->map(fn ($row): array => ['country' => $row->country, 'accounts' => (int) $row->accounts])->values()->all(),
            'popular_search_terms' => $searchTerms,
            'visitor_series' => $this->visitorSeries($from, $to, $filters),
            'visitor_funnel' => $this->visitorFunnel($from, $to, $filters),
        ];
    }

    private function constrainVisitorEvents($query, array $filters)
    {
        return $query->when($filters['content_type'] ?? null, fn ($builder, $value) => $builder->where('content_type', $value))
            ->when($filters['content_id'] ?? null, fn ($builder, $value) => $builder->where('content_id', $value));
    }

    private function visitorSeries(CarbonImmutable $from, CarbonImmutable $to, array $filters = []): array
    {
        if (!Schema::hasTable('visitor_analytics_events')) return [];

        return $this->constrainVisitorEvents(DB::table('visitor_analytics_events')->whereBetween('occurred_at', [$from, $to->endOfDay()]), $filters)
            ->selectRaw("DATE(occurred_at) as day, COUNT(DISTINCT CASE WHEN event_name = 'page_view' THEN visitor_id END) as visitors, SUM(event_name = 'page_view') as page_views, SUM(event_name = 'playback_started') as playback_starts, SUM(event_name = 'registration_completed') as registrations, SUM(event_name = 'subscription_completed') as subscriptions")
            ->groupByRaw('DATE(occurred_at)')->orderBy('day')->get()
            ->map(fn ($row): array => [
                'day' => $row->day,
                'visitors' => (int) $row->visitors,
                'page_views' => (int) $row->page_views,
                'playback_starts' => (int) $row->playback_starts,
                'registrations' => (int) $row->registrations,
                'subscriptions' => (int) $row->subscriptions,
            ])->all();
    }

    private function visitorFunnel(CarbonImmutable $from, CarbonImmutable $to, array $filters = []): array
    {
        if (!Schema::hasTable('visitor_analytics_events')) {
            return ['visitors' => 0, 'content_views' => 0, 'playback_starts' => 0, 'registrations' => 0, 'subscriptions' => 0];
        }

        $rows = $this->constrainVisitorEvents(DB::table('visitor_analytics_events')->whereBetween('occurred_at', [$from, $to->endOfDay()]), $filters)
            ->selectRaw("event_name, COUNT(DISTINCT visitor_id) as visitors, COUNT(*) as events")
            ->groupBy('event_name')->get()->keyBy('event_name');

        return [
            'visitors' => (int) ($rows->get('page_view')->visitors ?? 0),
            'content_views' => (int) ($rows->get('content_view')->visitors ?? 0),
            'playback_starts' => (int) ($rows->get('playback_started')->visitors ?? 0),
            'registrations' => (int) ($rows->get('registration_completed')->visitors ?? 0),
            'subscriptions' => (int) ($rows->get('subscription_completed')->visitors ?? 0),
        ];
    }

    private function subscriptions(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $customerIds = $this->customerIdsQuery();
        $started = DB::table('subscriptions')->whereIn('user_id', $customerIds)->whereBetween('start_date', [$from, $to->endOfDay()])->whereNull('deleted_at');
        $churned = DB::table('subscriptions')->whereIn('user_id', $customerIds)->whereBetween('end_date', [$from, $to->endOfDay()])->whereNull('deleted_at')->where('is_trial', false)->whereIn('status', ['expired', 'cancelled', 'canceled']);
        $trials = DB::table('subscriptions as trial')->whereIn('trial.user_id', $customerIds)->whereBetween('trial.start_date', [$from, $to->endOfDay()])->whereNull('trial.deleted_at')->where('trial.is_trial', true);
        $converted = (clone $trials)->whereExists(function ($query): void {
            $query->selectRaw('1')->from('subscriptions as paid')->whereColumn('paid.user_id', 'trial.user_id')
                ->where('paid.is_trial', false)->whereColumn('paid.start_date', '>', 'trial.start_date')->whereNull('paid.deleted_at');
        })->count();
        $mrrByCurrency = [];
        if (Schema::hasTable('subscriptions_transactions') && Schema::hasColumn('subscriptions_transactions', 'currency_code')) {
            $latest = DB::table('subscriptions_transactions')->selectRaw('subscriptions_id, MAX(id) as transaction_id')->where('payment_status', 'paid')->whereNull('deleted_at')->groupBy('subscriptions_id');
            $rows = DB::table('subscriptions as s')->join('plan as p', 'p.id', '=', 's.plan_id')->leftJoinSub($latest, 'latest_payment', 'latest_payment.subscriptions_id', '=', 's.id')
                ->leftJoin('subscriptions_transactions as transaction', 'transaction.id', '=', 'latest_payment.transaction_id')
                ->whereIn('s.user_id', $customerIds)->where('s.status', 'active')->whereNull('s.deleted_at')->where(fn ($query) => $query->whereNull('s.end_date')->orWhere('s.end_date', '>=', now()))
                ->selectRaw("UPPER(COALESCE(NULLIF(transaction.currency_code, ''), 'UNKNOWN')) as currency, SUM(GREATEST(COALESCE(s.amount, 0), 0) * CASE LOWER(p.duration) WHEN 'day' THEN 30.4375 / GREATEST(p.duration_value, 1) WHEN 'days' THEN 30.4375 / GREATEST(p.duration_value, 1) WHEN 'week' THEN 4.348214 / GREATEST(p.duration_value, 1) WHEN 'weeks' THEN 4.348214 / GREATEST(p.duration_value, 1) WHEN 'year' THEN 1 / (12 * GREATEST(p.duration_value, 1)) WHEN 'years' THEN 1 / (12 * GREATEST(p.duration_value, 1)) ELSE 1 / GREATEST(p.duration_value, 1) END) as mrr")
                ->groupBy('currency')->get();
            foreach ($rows as $row) $mrrByCurrency[$row->currency] = (float) $row->mrr;
        }
        $conversion = $trials->count() > 0 ? round($converted / $trials->count() * 100, 2) : 0.0;
        return [
            'acquired_subscriptions' => (clone $started)->count(),
            'new_subscribers' => (clone $started)->where('is_trial', false)->distinct('user_id')->count('user_id'),
            'churned_subscriptions' => $churned->count(),
            'trial_starts' => (clone $trials)->count(),
            'trial_to_paid_conversions' => $converted,
            'trial_to_paid_percent' => $conversion,
            'active_subscriptions' => DB::table('subscriptions')->whereIn('user_id', $customerIds)->where('status', 'active')->whereNull('deleted_at')->where(fn ($query) => $query->whereNull('end_date')->orWhere('end_date', '>=', now()))->count(),
            'mrr_by_currency' => collect($mrrByCurrency)->map(fn ($value, $currency): array => ['currency' => $currency, 'mrr' => round($value, 2), 'arr' => round($value * 12, 2)])->values()->all(),
            'conversion_funnel' => ['trial_started' => (clone $trials)->count(), 'converted_to_paid' => $converted],
        ];
    }

    private function content(CarbonImmutable $from, CarbonImmutable $to, array $filters = []): array
    {
        $duration = "CASE WHEN watched_time REGEXP '^[0-9]+(\\.[0-9]+)?$' THEN CAST(watched_time AS DECIMAL(12,2)) WHEN watched_time LIKE '%:%' THEN TIME_TO_SEC(watched_time) ELSE 0 END";
        $totalDuration = "CASE WHEN total_watched_time REGEXP '^[0-9]+(\\.[0-9]+)?$' THEN CAST(total_watched_time AS DECIMAL(12,2)) WHEN total_watched_time LIKE '%:%' THEN TIME_TO_SEC(total_watched_time) ELSE 0 END";
        $watch = DB::table('continue_watch')->whereBetween('updated_at', [$from, $to->endOfDay()])->whereNull('deleted_at')
            ->selectRaw("SUM($duration) as watched_seconds, COUNT(*) as records, SUM(CASE WHEN $totalDuration > 0 AND $duration / $totalDuration >= 0.8 THEN 1 ELSE 0 END) as completed_records")->first();
        $popular = DB::table('entertainment_views as views')->join('entertainments as content', 'content.id', '=', 'views.entertainment_id')
            ->whereBetween('views.created_at', [$from, $to->endOfDay()])->whereNull('views.deleted_at')->whereNull('content.deleted_at')
            ->when($filters['content_type'] ?? null, fn ($query, $value) => $query->where('content.type', $value))
            ->when($filters['content_id'] ?? null, fn ($query, $value) => $query->where('content.id', $value))
            ->selectRaw('content.id, content.name, content.type, COUNT(*) as view_count')->groupBy('content.id', 'content.name', 'content.type')
            ->orderByDesc('view_count')->limit(10)->get()->map(fn ($row): array => ['content_id' => (int) $row->id, 'title' => $row->name, 'type' => $row->type, 'views' => (int) $row->view_count])->all();
        // A session lease can outlive playback. Count only reported playing intervals.
        $heartbeats = DB::table('analytics_events')
            ->where('event_type', 'playback_heartbeat')
            ->whereBetween('occurred_at', [$from, $to->endOfDay()])
            ->whereNotNull('playback_session_id')->whereNotNull('watched_seconds')
            ->selectRaw('playback_session_id, user_id, SUM(watched_seconds) as played')
            ->groupBy('playback_session_id', 'user_id');
        $durationSeconds = "CAST(JSON_UNQUOTE(JSON_EXTRACT(assets.metadata, '$.Format.duration')) AS DECIMAL(12, 6))";
        $sessions = DB::table('playback_sessions as sessions')
            ->joinSub($heartbeats, 'activity', function ($join) {
                $join->on('activity.playback_session_id', '=', 'sessions.session_id')
                    ->on('activity.user_id', '=', 'sessions.user_id');
            })
            ->join('entertainments as content', function ($join) {
                $join->on('content.id', '=', 'sessions.content_id')->on('content.type', '=', 'sessions.content_type');
            })
            ->leftJoin('media_assets as assets', 'assets.id', '=', 'content.media_asset_id')
            ->whereIn('sessions.user_id', $this->customerIdsQuery())
            ->whereNull('content.deleted_at')
            ->when($filters['content_type'] ?? null, fn ($query, $value) => $query->where('content.type', $value))
            ->when($filters['content_id'] ?? null, fn ($query, $value) => $query->where('content.id', $value));
        $sessionStats = (clone $sessions)->selectRaw("COUNT(*) as session_count, SUM(activity.played) as watched_seconds,
            SUM(CASE WHEN $durationSeconds > 0 THEN 1 ELSE 0 END) as eligible,
            SUM(CASE WHEN $durationSeconds > 0 AND activity.played >= 0.8 * $durationSeconds THEN 1 ELSE 0 END) as completed_sessions")->first();
        $eligible = (int) ($sessionStats->eligible ?? 0);
        $sessionCount = (int) ($sessionStats->session_count ?? 0);
        $popularPlaybackContent = (clone $sessions)
            ->selectRaw('content.id, content.name, content.type, COUNT(*) as session_count')
            ->groupBy('content.id', 'content.name', 'content.type')->orderByDesc('session_count')->limit(10)->get()
            ->map(fn ($row): array => ['content_id' => (string) $row->id, 'title' => $row->name, 'type' => $row->type, 'sessions' => (int) $row->session_count])->all();
        $records = (int) ($watch->records ?? 0);
        return [
            'watch_hours' => round((float) ($watch->watched_seconds ?? 0) / 3600, 2),
            'playback_session_count' => $sessionCount,
            'session_watch_hours' => $sessionCount ? round((float) $sessionStats->watched_seconds / 3600, 2) : null,
            'session_completion_rate_percent' => $eligible > 0 ? round((int) $sessionStats->completed_sessions / $eligible * 100, 2) : null,
            'popular_playback_content' => $popularPlaybackContent,
            'continue_watch_records' => $records,
            'completion_rate_percent' => $records > 0 ? round((int) $watch->completed_records / $records * 100, 2) : 0.0,
            'audience_retention_percent' => $records > 0 ? round((int) $watch->completed_records / $records * 100, 2) : 0.0,
            'popular_content' => $popular,
            'engagement_series' => $this->contentEngagementSeries($from, $to, $filters),
            'retention_curve' => $this->contentRetentionCurve($from, $to, $filters),
        ];
    }

    private function contentEngagementSeries(CarbonImmutable $from, CarbonImmutable $to, array $filters = []): array
    {
        if (!Schema::hasTable('visitor_analytics_events')) return [];

        return $this->constrainVisitorEvents(DB::table('visitor_analytics_events')->whereBetween('occurred_at', [$from, $to->endOfDay()]), $filters)
            ->whereIn('event_name', ['playback_started', 'playback_progress', 'playback_completed'])
            ->selectRaw("DATE(occurred_at) as day, COUNT(DISTINCT CASE WHEN event_name = 'playback_started' THEN playback_session_id END) as starts, COUNT(DISTINCT CASE WHEN event_name = 'playback_started' THEN visitor_id END) as viewers, COUNT(DISTINCT CASE WHEN event_name = 'playback_completed' THEN playback_session_id END) as completions")
            ->groupByRaw('DATE(occurred_at)')->orderBy('day')->get()
            ->map(fn ($row): array => [
                'day' => $row->day,
                'starts' => (int) $row->starts,
                'viewers' => (int) $row->viewers,
                'completions' => (int) $row->completions,
            ])->all();
    }

    private function contentRetentionCurve(CarbonImmutable $from, CarbonImmutable $to, array $filters = []): array
    {
        if (!Schema::hasTable('visitor_analytics_events')) return [];

        $events = $this->constrainVisitorEvents(DB::table('visitor_analytics_events')
            ->whereBetween('occurred_at', [$from, $to->endOfDay()]), $filters);
        $started = (clone $events)->where('event_name', 'playback_started')->whereNotNull('playback_session_id')->distinct()->count('playback_session_id');
        if ($started === 0) return [];

        $reached = (clone $events)->whereIn('event_name', ['playback_progress', 'playback_completed'])->whereNotNull('playback_session_id')
            ->selectRaw('progress_percent as milestone, COUNT(DISTINCT playback_session_id) as sessions')
            ->groupBy('progress_percent')->get()->keyBy('milestone');

        return collect([25, 50, 75, 90])->map(fn (int $milestone): array => [
            'milestone' => $milestone,
            'sessions' => (int) ($reached->get($milestone)->sessions ?? 0),
            'retention_percent' => round((int) ($reached->get($milestone)->sessions ?? 0) / $started * 100, 1),
        ])->all();
    }

    private function revenue(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $transactions = collect();
        if (Schema::hasTable('subscriptions_transactions')) {
            $transactions = $transactions->merge(DB::table('subscriptions_transactions')->whereIn('user_id', $this->customerIdsQuery())->whereBetween('created_at', [$from, $to->endOfDay()])->where('payment_status', 'paid')->whereNull('deleted_at')
                ->selectRaw("DATE(created_at) as day, COALESCE(NULLIF(currency_code, ''), 'UNKNOWN') as currency, COUNT(*) as payments, SUM(amount) as gross_amount")->groupBy('day', 'currency')->get());
        }
        if (Schema::hasTable('payperviewstransactions')) {
            $transactions = $transactions->merge(DB::table('payperviewstransactions')->whereIn('user_id', $this->customerIdsQuery())->whereBetween('created_at', [$from, $to->endOfDay()])->where('payment_status', 'paid')
                ->selectRaw("DATE(created_at) as day, 'UNKNOWN' as currency, COUNT(*) as payments, SUM(amount) as gross_amount")->groupBy('day')->get());
        }
        $series = $transactions->groupBy(fn ($row) => $row->day.'|'.$row->currency)->map(fn ($rows, $key): array => [
            'id' => str_replace('|', ':', $key), 'day' => explode('|', $key)[0], 'currency' => explode('|', $key)[1], 'payments' => (int) $rows->sum('payments'), 'gross_amount' => round((float) $rows->sum('gross_amount'), 2),
        ])->sortBy('day')->values()->all();

        // Legacy transaction tables are useful operational records but do not
        // carry provider-verification evidence for every historical row. Keep
        // them separate from cash measures sourced from fulfilled receipts.
        $verifiedCashSeries = $this->verifiedCashSeries($from, $to);

        return [
            'payment_series' => $series,
            'paid_payment_count' => (int) $transactions->sum('payments'),
            'verified_payment_count' => array_sum(array_column($verifiedCashSeries, 'collected_payment_count')),
            'verified_cash_series' => $verifiedCashSeries,
        ];
    }

    /** @return array<int,array<string,int|string>> */
    private function verifiedCashSeries(CarbonImmutable $from, CarbonImmutable $to): array
    {
        if (! Schema::hasTable('verified_payments')) return [];

        $flows = collect();
        $payments = DB::table('verified_payments')->whereIn('user_id', $this->customerIdsQuery())
            ->whereNotNull('fulfilled_at')->whereBetween('fulfilled_at', [$from, $to->endOfDay()])
            ->selectRaw("DATE(fulfilled_at) as day, UPPER(currency) as currency, LOWER(gateway) as gateway, purchase_type, COUNT(*) as payment_count, SUM(amount_minor) as amount_minor")
            ->groupBy('day', 'currency', 'gateway', 'purchase_type')->get();
        foreach ($payments as $row) {
            $flows->push([
                'day' => (string) $row->day, 'currency' => (string) $row->currency, 'gateway' => (string) $row->gateway,
                'purchase_type' => (string) $row->purchase_type, 'flow' => 'collection',
                'count' => (int) $row->payment_count, 'amount_minor' => (int) $row->amount_minor,
            ]);
        }

        if (Schema::hasTable('refund_requests')) {
            $refunds = DB::table('refund_requests as refunds')
                ->join('verified_payments as payments', 'payments.id', '=', 'refunds.verified_payment_id')
                ->whereIn('payments.user_id', $this->customerIdsQuery())
                ->where('refunds.status', 'succeeded')->whereNotNull('refunds.executed_at')
                ->whereBetween('refunds.executed_at', [$from, $to->endOfDay()])
                ->selectRaw("DATE(refunds.executed_at) as day, UPPER(payments.currency) as currency, LOWER(payments.gateway) as gateway, payments.purchase_type, COUNT(*) as refund_count, SUM(refunds.amount_minor) as amount_minor")
                ->groupBy('day', 'currency', 'gateway', 'payments.purchase_type')->get();
            foreach ($refunds as $row) {
                $flows->push([
                    'day' => (string) $row->day, 'currency' => (string) $row->currency, 'gateway' => (string) $row->gateway,
                    'purchase_type' => (string) $row->purchase_type, 'flow' => 'refund',
                    'count' => (int) $row->refund_count, 'amount_minor' => (int) $row->amount_minor,
                ]);
            }
        }

        return $flows->groupBy(fn (array $row): string => implode('|', [$row['day'], $row['currency'], $row['gateway'], $row['purchase_type']]))
            ->map(function ($rows, string $key): array {
                [$day, $currency, $gateway, $purchaseType] = explode('|', $key, 4);
                $collections = $rows->where('flow', 'collection');
                $refunds = $rows->where('flow', 'refund');
                $collectedMinor = (int) $collections->sum('amount_minor');
                $refundedMinor = (int) $refunds->sum('amount_minor');

                return [
                    'id' => implode(':', [$day, $currency, $gateway, $purchaseType]),
                    'day' => $day, 'currency' => $currency, 'gateway' => $gateway, 'purchase_type' => $purchaseType,
                    'collected_payment_count' => (int) $collections->sum('count'),
                    'collected_minor' => $collectedMinor,
                    'confirmed_refund_count' => (int) $refunds->sum('count'),
                    'refunded_minor' => $refundedMinor,
                    'net_after_refunds_minor' => $collectedMinor - $refundedMinor,
                ];
            })->sortBy(fn (array $row): string => implode('|', [$row['day'], $row['currency'], $row['gateway'], $row['purchase_type']]))->values()->all();
    }

    private function playback(CarbonImmutable $from, CarbonImmutable $to, array $filters = []): array
    {
        $events = $this->constrainPlaybackEvents(DB::table('playback_diagnostic_events')->whereIn('user_id', $this->customerIdsQuery())->whereBetween('occurred_at', [$from, $to->endOfDay()]), $filters);
        $counts = (clone $events)->selectRaw('event_code, COUNT(*) as occurrences')->groupBy('event_code')->orderByDesc('occurrences')->limit(30)->get()
            ->map(fn ($row): array => ['event_code' => $row->event_code, 'occurrences' => (int) $row->occurrences])->all();
        $distribution = Schema::hasColumn('playback_diagnostic_events', 'quality')
            ? (clone $events)->whereNotNull('quality')->selectRaw('quality, COUNT(*) as occurrences')->groupBy('quality')->orderByDesc('occurrences')->limit(20)->get()->map(fn ($row): array => ['quality' => $row->quality, 'occurrences' => (int) $row->occurrences])->all()
            : [];
        $platforms = DB::table('devices')->whereIn('user_id', $this->customerIdsQuery())->whereBetween('last_activity', [$from, $to->endOfDay()])
            ->when($filters['platform'] ?? null, fn ($query, $value) => $query->whereRaw('LOWER(platform) = ?', [strtolower($value)]))
            ->selectRaw("COALESCE(NULLIF(LOWER(platform), ''), 'unknown') as platform, COUNT(*) as devices, COUNT(DISTINCT user_id) as accounts")
            ->groupBy('platform')->get()->map(fn ($row): array => ['platform' => $row->platform, 'devices' => (int) $row->devices, 'accounts' => (int) $row->accounts])->all();
        return [
            'startup_failures' => (clone $events)->whereIn('event_code', ['playback.startup_failed', 'playback.client_error.manifest_error', 'playback.client_error.license_error'])->count(),
            'rebuffer_events' => (clone $events)->where('event_code', 'playback.rebuffered')->count(),
            'average_startup_ms' => Schema::hasColumn('playback_diagnostic_events', 'duration_ms') ? (clone $events)->where('event_code', 'playback.started')->avg('duration_ms') : null,
            'event_counts' => $counts,
            'quality_distribution' => $distribution,
            'platform_distribution' => $platforms,
            'daily_series' => $this->playbackSeries($from, $to, $filters),
        ];
    }

    private function constrainPlaybackEvents($query, array $filters)
    {
        return $query->when($filters['content_type'] ?? null, fn ($builder, $value) => $builder->where('content_type', $value))
            ->when($filters['content_id'] ?? null, fn ($builder, $value) => $builder->where('content_id', $value))
            ->when($filters['platform'] ?? null, fn ($builder, $value) => $builder->whereIn('device_id', DB::table('devices')->whereRaw('LOWER(platform) = ?', [strtolower($value)])->select('id')));
    }

    private function playbackSeries(CarbonImmutable $from, CarbonImmutable $to, array $filters = []): array
    {
        if (!Schema::hasTable('playback_diagnostic_events')) return [];

        $startupTiming = Schema::hasColumn('playback_diagnostic_events', 'duration_ms')
            ? "AVG(CASE WHEN event_code = 'playback.started' THEN duration_ms END)"
            : 'NULL';

        return $this->constrainPlaybackEvents(DB::table('playback_diagnostic_events')->whereIn('user_id', $this->customerIdsQuery())
            ->whereBetween('occurred_at', [$from, $to->endOfDay()]), $filters)
            ->selectRaw("DATE(occurred_at) as day, SUM(event_code = 'playback.startup_failed') as startup_failures, SUM(event_code = 'playback.rebuffered') as rebuffer_events, SUM(event_code like 'playback.client_error.%') as playback_errors, {$startupTiming} as average_startup_ms")
            ->groupByRaw('DATE(occurred_at)')->orderBy('day')->get()
            ->map(fn ($row): array => [
                'day' => $row->day,
                'startup_failures' => (int) $row->startup_failures,
                'rebuffer_events' => (int) $row->rebuffer_events,
                'playback_errors' => (int) $row->playback_errors,
                'average_startup_ms' => $row->average_startup_ms === null ? null : (int) round((float) $row->average_startup_ms),
            ])->all();
    }

    private function definitions(): array
    {
        return [
            'active_accounts' => 'Distinct registered accounts with a playback session or catalog view during the selected period.',
            'watch_hours' => 'Sum of continue-watch watched_time, parsed as seconds or HH:MM:SS, divided by 3,600.',
            'playback_session_count' => 'Customer sessions with matching entertainment titles and reported play time during the selected period.',
            'session_watch_hours' => 'Reported playback heartbeat seconds divided by 3,600. Missing samples produce null.',
            'session_completion_rate_percent' => 'Share of measured sessions with reported play time reaching 80 percent of known duration in the selected period.',
            'popular_playback_content' => 'Titles ranked by sessions with playback heartbeat samples.',
            'completion_rate_percent' => 'Continue-watch records where watched_time / total_watched_time is at least 80 percent.',
            'audience_retention_percent' => 'Completion proxy using the same 80 percent continue-watch threshold; this is not second-by-second cohort retention.',
            'mrr_by_currency' => 'Active subscription amount normalized to one month using plan duration and the most recent paid transaction currency; unknown currencies stay separate.',
            'paid_payment_count' => 'Count of historical paid rows in legacy subscription and PPV transaction tables; this is not a provider settlement count.',
            'verified_payment_count' => 'Count of fulfilled verified payment receipts in the selected collection period; grouped cash metrics retain original currency and integer minor units.',
            'verified_cash_series' => 'Provider-verified fulfilled collections by fulfillment date, less confirmed refunds by refund execution date, grouped by currency, gateway, and purchase type. Net is a period cash-flow measure, not accounting revenue or settlement.',
            'arr' => 'Monthly recurring revenue multiplied by 12, grouped by currency.',
            'trial_to_paid_percent' => 'Trial subscriptions started in the date range with a later non-trial subscription for the same account.',
            'geography' => 'Active accounts grouped by stored country code; groups below five accounts are omitted.',
            'popular_search_terms' => 'Search terms are lowercased, aggregated, and omitted below five searches; no account identifiers are included.',
            'playback_quality' => 'Uses standardized client diagnostic events; detailed startup timing and quality distributions require clients to report those events.',
            'visitor_series' => 'Visitor counts are consented anonymous browser-tab sessions with at least one page view; a new tab is a new session.',
            'visitor_funnel' => 'Distinct consented anonymous tab sessions that reached each event; stages are not guaranteed to be a strictly ordered cohort funnel.',
            'engagement_series' => 'Playback starts and completions are counted by playback session; completion is recorded at 90 percent watched.',
            'retention_curve' => 'Distinct playback sessions reaching each watched milestone divided by sessions started in the selected period.',
            'daily_series' => 'Daily client-reported playback diagnostic events for registered customer playback sessions.',
            'realtime_alerts' => 'Default warnings use five-minute windows: 5 startup failures, 30 rebuffer events, or average startup above 8 seconds with at least 3 samples.',
        ];
    }

    private function customerIdsQuery(): \Illuminate\Database\Query\Builder
    {
        return DB::table('users')->whereNotExists(function ($query): void {
            $query->selectRaw('1')->from('model_has_roles')->whereColumn('model_has_roles.model_id', 'users.id')
                ->where('model_has_roles.model_type', \App\Models\User::class);
        })->select('users.id');
    }
}
