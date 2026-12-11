<?php

declare(strict_types=1);

namespace App\Services\Analytics;

use App\Models\User;
use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class EnterpriseDomainAndEntityAnalyticsService
{
    /** @return array<string, list<string>> */
    private const DOMAIN_PERMISSIONS = [
        'catalog' => [Permissions::ANALYTICS_CONTENT_VIEW, Permissions::CONTENT_VIEW],
        'media' => [Permissions::ANALYTICS_PLAYBACK_VIEW, Permissions::OPERATIONS_HEALTH_VIEW, Permissions::MEDIA_VIEW],
        'livetv' => [Permissions::ANALYTICS_PLAYBACK_VIEW, Permissions::OPERATIONS_LIVETV_VIEW],
        'customers' => [Permissions::ANALYTICS_AUDIENCE_VIEW, Permissions::ADMIN_USERS_VIEW],
        'subscriptions' => [Permissions::ANALYTICS_SUBSCRIPTIONS_VIEW, Permissions::SUBSCRIPTIONS_VIEW],
        'ppv' => [Permissions::ANALYTICS_REVENUE_VIEW, Permissions::PPV_OPERATIONS_VIEW, Permissions::FINANCE_PAYMENTS_VIEW],
        'finance' => [Permissions::ANALYTICS_REVENUE_VIEW, Permissions::FINANCE_PAYMENTS_VIEW],
        'accounting' => [Permissions::ANALYTICS_REVENUE_VIEW, Permissions::FINANCE_ACCOUNTING_VIEW],
        'expenses' => [Permissions::ANALYTICS_REVENUE_VIEW, Permissions::FINANCE_EXPENSES_VIEW, Permissions::FINANCE_BUDGETS_VIEW],
        'royalties' => [Permissions::ANALYTICS_REVENUE_VIEW, Permissions::FINANCE_ROYALTIES_VIEW],
        'advertising' => [Permissions::ADVERTISING_CAMPAIGNS_VIEW, Permissions::FINANCE_ROYALTIES_VIEW],
        'acquisition' => [Permissions::LICENSING_ACQUISITION_VIEW, Permissions::CONTENT_VIEW],
        'marketing' => [Permissions::MARKETING_CAMPAIGNS_MANAGE, Permissions::ANALYTICS_AUDIENCE_VIEW],
        'support' => [Permissions::SUPPORT_TICKETS_MANAGE, Permissions::SUPPORT_ACCOUNTS_VIEW],
        'security' => [Permissions::SECURITY_GOVERNANCE_VIEW],
        'approvals' => [Permissions::CONTENT_APPROVE, Permissions::FINANCE_EXPENSES_APPROVE, Permissions::FINANCE_REFUNDS_APPROVE, Permissions::ADVERTISING_CAMPAIGNS_APPROVE],
        'tasks' => [Permissions::ADMIN_TASKS_VIEW, Permissions::ADMIN_TASKS_CREATE, Permissions::ADMIN_TASKS_ASSIGN],
        'partners' => [Permissions::PARTNERS_DIRECTORY_VIEW, Permissions::FINANCE_ROYALTIES_VIEW],
        'operations' => [Permissions::OPERATIONS_HEALTH_VIEW, Permissions::ANALYTICS_PLAYBACK_VIEW],
    ];

    /** @return array<string, list<string>> */
    private const ENTITY_PERMISSIONS = [
        'movie' => [Permissions::ANALYTICS_CONTENT_VIEW, Permissions::CONTENT_VIEW],
        'tvshow' => [Permissions::ANALYTICS_CONTENT_VIEW, Permissions::CONTENT_VIEW],
        'tv_show' => [Permissions::ANALYTICS_CONTENT_VIEW, Permissions::CONTENT_VIEW],
        'season' => [Permissions::ANALYTICS_CONTENT_VIEW, Permissions::CONTENT_VIEW],
        'episode' => [Permissions::ANALYTICS_CONTENT_VIEW, Permissions::CONTENT_VIEW],
        'video' => [Permissions::ANALYTICS_CONTENT_VIEW, Permissions::CONTENT_VIEW],
        'livetv' => [Permissions::ANALYTICS_PLAYBACK_VIEW, Permissions::OPERATIONS_LIVETV_VIEW],
        'customer' => [Permissions::ADMIN_USERS_VIEW, Permissions::SUPPORT_ACCOUNTS_VIEW],
        'plan' => [Permissions::ANALYTICS_SUBSCRIPTIONS_VIEW, Permissions::SUBSCRIPTIONS_VIEW],
        'campaign' => [Permissions::ADVERTISING_CAMPAIGNS_VIEW, Permissions::MARKETING_CAMPAIGNS_MANAGE],
        'advertiser' => [Permissions::ADVERTISING_CAMPAIGNS_VIEW],
        'licensor' => [Permissions::LICENSING_ACQUISITION_VIEW, Permissions::FINANCE_ROYALTIES_VIEW],
        'partner' => [Permissions::PARTNERS_DIRECTORY_VIEW, Permissions::FINANCE_ROYALTIES_VIEW],
    ];

    public function domainSummary(
        User $actor,
        string $domain,
        string $from,
        string $to,
        EnterpriseAnalyticsHubService $hub,
    ): array {
        $this->assertAuthorized($actor, self::DOMAIN_PERMISSIONS[$domain] ?? []);
        $startUtc = Carbon::parse($from, 'Asia/Dhaka')->startOfDay()->utc()->toDateTimeString();
        $endUtc = Carbon::parse($to, 'Asia/Dhaka')->endOfDay()->utc()->toDateTimeString();

        return match ($domain) {
            'catalog' => $this->catalogDomain($from, $to, $hub),
            'media', 'livetv', 'operations' => $this->streamingDomain($domain, $from, $to, $hub),
            'customers' => $this->customersDomain($from, $to, $hub),
            'subscriptions' => $this->subscriptionsDomain($from, $to, $hub),
            'ppv' => $this->ppvDomain($from, $to, $startUtc, $endUtc),
            'finance' => $this->financeDomain($from, $to, $hub),
            'accounting' => $this->accountingDomain($from, $to),
            'expenses' => $this->expensesDomain($from, $to),
            'royalties' => $this->royaltiesDomain($from, $to, $hub),
            'advertising' => $this->advertisingDomain($from, $to, $startUtc, $endUtc),
            'acquisition' => $this->acquisitionDomain($from, $to, $startUtc, $endUtc),
            'marketing' => $this->marketingDomain($from, $to, $startUtc, $endUtc),
            'support' => $this->supportDomain($startUtc, $endUtc),
            'security' => $this->securityDomain($startUtc, $endUtc),
            'approvals' => $this->approvalsDomain(),
            'tasks' => $this->tasksDomain(),
            'partners' => $this->partnersDomain(),
            default => abort(404, "Unsupported analytics domain '{$domain}'."),
        };
    }

    public function entityAnalytics(
        User $actor,
        string $entityType,
        string $entityId,
        string $from,
        string $to,
        EnterpriseAnalyticsHubService $hub,
    ): array {
        $this->assertAuthorized($actor, self::ENTITY_PERMISSIONS[$entityType] ?? []);
        $startUtc = Carbon::parse($from, 'Asia/Dhaka')->startOfDay()->utc()->toDateTimeString();
        $endUtc = Carbon::parse($to, 'Asia/Dhaka')->endOfDay()->utc()->toDateTimeString();

        return match ($entityType) {
            'movie', 'tvshow', 'tv_show', 'season', 'episode', 'video', 'livetv' => $this->contentEntity($entityType, $entityId, $from, $to, $startUtc, $endUtc, $hub),
            'customer' => $this->customerEntity($actor, $entityId, $from, $to, $startUtc, $endUtc),
            'plan' => $this->planEntity($entityId, $from, $to, $startUtc, $endUtc),
            'campaign' => $this->campaignEntity($entityId, $from, $to, $startUtc, $endUtc),
            'advertiser' => $this->advertiserEntity($entityId, $from, $to, $startUtc, $endUtc),
            'licensor' => $this->licensorEntity($entityId, $from, $to),
            'partner' => $this->partnerEntity($entityId, $from, $to),
            default => abort(404, "Unsupported entity_type '{$entityType}'."),
        };
    }

    /** @param list<string> $allowed */
    private function assertAuthorized(User $actor, array $allowed): void
    {
        if (method_exists($actor, 'hasAnyRole') && $actor->hasAnyRole(['super-admin', 'admin'])) {
            return;
        }
        foreach ($allowed as $perm) {
            if (ExplicitPermission::allows($actor, $perm)) {
                return;
            }
        }
        abort(403, 'You do not have permission to view this analytics summary.');
    }

    private function catalogDomain(string $from, string $to, EnterpriseAnalyticsHubService $hub): array
    {
        $intel = $hub->contentIntelligence($from, $to);
        $daily = $intel['daily_trend'] ?? [];
        $top = array_slice($intel['leaderboard'] ?? [], 0, 6);

        return [
            'domain' => 'catalog',
            'window' => ['from' => $from, 'to' => $to, 'timezone' => 'Asia/Dhaka'],
            'kpis' => [
                ['label' => 'Published Movies', 'value' => $intel['catalog_counts']['published_movies'] ?? 0],
                ['label' => 'Published Series', 'value' => $intel['catalog_counts']['published_series'] ?? 0],
                ['label' => 'Published Episodes', 'value' => $intel['catalog_counts']['published_episodes'] ?? 0],
                ['label' => 'Window Unique Viewers', 'value' => $intel['window_unique_viewers'] ?? 0],
            ],
            'charts' => [
                [
                    'title' => 'Daily Qualified Views',
                    'type' => 'area',
                    'categories' => array_map(fn ($r) => $r['metric_date'], $daily),
                    'series' => [['name' => 'Qualified Views', 'data' => array_map(fn ($r) => (int) ($r['qualified_views'] ?? 0), $daily)]],
                ],
                [
                    'title' => 'Top Titles by Views',
                    'type' => 'bar',
                    'horizontal' => true,
                    'categories' => array_map(fn ($t) => $t['title'], $top),
                    'series' => [['name' => 'Views', 'data' => array_map(fn ($t) => (int) ($t['qualified_views'] ?? 0), $top)]],
                ],
            ],
        ];
    }

    private function streamingDomain(string $domain, string $from, string $to, EnterpriseAnalyticsHubService $hub): array
    {
        $stream = $hub->streamingAndInfraIntelligence(24, $from, $to);
        $jobs = $stream['media_jobs'] ?? collect();
        $qoe = $stream['qoe_events'] ?? collect();
        $liveTv = $stream['live_tv_summary'] ?? collect();

        return [
            'domain' => $domain,
            'window' => $stream['window'],
            'kpis' => [
                ['label' => 'Concurrent Viewers (Live)', 'value' => $stream['summary']['total_concurrent_viewers'] ?? 0],
                ['label' => 'Peak Hourly Sessions', 'value' => $stream['summary']['historical_peak_concurrency'] ?? 0],
                ['label' => 'Open Incidents', 'value' => $stream['infrastructure']['open_incidents'] ?? 0],
                ['label' => 'Open Alerts', 'value' => $stream['infrastructure']['open_alerts'] ?? 0],
            ],
            'charts' => [
                [
                    'title' => $domain === 'livetv' ? 'Live TV Channel Status' : 'Media Processing Jobs',
                    'type' => 'donut',
                    'categories' => $domain === 'livetv'
                        ? $liveTv->map(fn ($c) => ((int) $c->status === 1 || $c->status === 'active') ? 'Active' : 'Inactive')->all()
                        : $jobs->pluck('status')->all(),
                    'series' => ($domain === 'livetv' ? $liveTv : $jobs)->pluck('total')->map(fn ($v) => (int) $v)->all(),
                ],
                [
                    'title' => 'Playback Diagnostic QoE Events',
                    'type' => 'bar',
                    'horizontal' => true,
                    'categories' => $qoe->pluck('event_code')->all(),
                    'series' => [['name' => 'Events', 'data' => $qoe->pluck('total')->map(fn ($v) => (int) $v)->all()]],
                ],
            ],
        ];
    }

    private function customersDomain(string $from, string $to, EnterpriseAnalyticsHubService $hub): array
    {
        $aud = $hub->audienceIntelligence($from, $to);
        $dau = $aud['daily_active'] ?? collect();
        $devices = $aud['devices'] ?? collect();

        return [
            'domain' => 'customers',
            'window' => $aud['window'],
            'kpis' => [
                ['label' => 'Unique Viewers', 'value' => $aud['summary']['unique_viewers'] ?? 0],
                ['label' => 'WAU', 'value' => $aud['summary']['wau'] ?? 0],
                ['label' => 'MAU', 'value' => $aud['summary']['mau'] ?? 0],
                ['label' => 'Searches', 'value' => $aud['summary']['total_searches'] ?? 0],
            ],
            'charts' => [
                [
                    'title' => 'Daily Active Viewers (DAU)',
                    'type' => 'line',
                    'categories' => $dau->pluck('metric_date')->all(),
                    'series' => [['name' => 'Total Viewers', 'data' => $dau->pluck('dau')->map(fn ($v) => (int) $v)->all()]],
                ],
                [
                    'title' => 'Device Distribution',
                    'type' => 'donut',
                    'categories' => $devices->pluck('device_class')->all(),
                    'series' => $devices->pluck('viewers')->map(fn ($v) => (int) $v)->all(),
                ],
            ],
        ];
    }

    private function subscriptionsDomain(string $from, string $to, EnterpriseAnalyticsHubService $hub): array
    {
        $sub = $hub->subscriptionIntelligence($from, $to);
        $growth = $sub['daily_growth'] ?? collect();
        $plans = $sub['plan_distribution'] ?? collect();

        return [
            'domain' => 'subscriptions',
            'window' => $sub['window'],
            'kpis' => [
                ['label' => 'Active Paid Users', 'value' => $sub['summary']['active_paid_unique_users'] ?? 0],
                ['label' => 'Complimentary Users', 'value' => $sub['summary']['active_complimentary_users'] ?? 0],
                ['label' => 'Trial Users', 'value' => $sub['summary']['active_trial_users'] ?? 0],
                ['label' => 'Renewal Rate', 'value' => $sub['summary']['renewal_rate_pct'] !== null ? $sub['summary']['renewal_rate_pct'].'%' : 'Unavailable'],
            ],
            'charts' => [
                [
                    'title' => 'Daily Subscription Starts',
                    'type' => 'bar',
                    'stacked' => true,
                    'categories' => $growth->pluck('metric_date')->all(),
                    'series' => [
                        ['name' => 'Paid', 'data' => $growth->pluck('paid_starts')->map(fn ($v) => (int) $v)->all()],
                        ['name' => 'Governed', 'data' => $growth->pluck('governed_starts')->map(fn ($v) => (int) $v)->all()],
                        ['name' => 'Trial', 'data' => $growth->pluck('trial_starts')->map(fn ($v) => (int) $v)->all()],
                    ],
                ],
                [
                    'title' => 'Active Plan Distribution',
                    'type' => 'donut',
                    'categories' => $plans->pluck('plan_name')->all(),
                    'series' => $plans->pluck('active_count')->map(fn ($v) => (int) $v)->all(),
                ],
            ],
        ];
    }

    private function ppvDomain(string $from, string $to, string $startUtc, string $endUtc): array
    {
        $daily = DB::table('verified_payments')
            ->whereNotNull('fulfilled_at')
            ->whereBetween('fulfilled_at', [$startUtc, $endUtc])
            ->where('currency', 'BDT')
            ->whereIn('purchase_type', ['ppv', 'pay_per_view', 'movie', 'episode', 'video'])
            ->selectRaw("DATE(CONVERT_TZ(fulfilled_at, '+00:00', '+06:00')) as d, COUNT(*) as purchases, COALESCE(SUM(amount_minor), 0) as gross_minor")
            ->groupBy('d')
            ->orderBy('d')
            ->get();

        $now = now('UTC');
        $activeRentals = Schema::hasTable('pay_per_views')
            ? DB::table('pay_per_views')->whereNull('view_expiry_date')->orWhere('view_expiry_date', '>', $now)->count()
            : 0;
        $expiredRentals = Schema::hasTable('pay_per_views')
            ? DB::table('pay_per_views')->whereNotNull('view_expiry_date')->where('view_expiry_date', '<=', $now)->count()
            : 0;
        $startedRentals = Schema::hasTable('pay_per_views')
            ? DB::table('pay_per_views')->whereNotNull('first_play_date')->count()
            : 0;

        return [
            'domain' => 'ppv',
            'window' => ['from' => $from, 'to' => $to, 'timezone' => 'Asia/Dhaka'],
            'kpis' => [
                ['label' => 'PPV Gross (BDT)', 'value_minor' => (int) $daily->sum('gross_minor'), 'currency' => 'BDT'],
                ['label' => 'PPV Purchases', 'value' => (int) $daily->sum('purchases')],
                ['label' => 'Active Rentals', 'value' => $activeRentals],
                ['label' => 'Expired Rentals', 'value' => $expiredRentals],
            ],
            'charts' => [
                [
                    'title' => 'Daily PPV Revenue (BDT)',
                    'type' => 'area',
                    'currency' => 'BDT',
                    'categories' => $daily->pluck('d')->all(),
                    'series' => [['name' => 'PPV Revenue (BDT)', 'data' => $daily->map(fn ($r) => round(((int) $r->gross_minor) / 100, 2))->all()]],
                ],
                [
                    'title' => 'Rental Lifecycle Distribution',
                    'type' => 'donut',
                    'categories' => ['Active / Unexpired', 'Started First Play', 'Expired'],
                    'series' => [$activeRentals, $startedRentals, $expiredRentals],
                ],
            ],
        ];
    }

    private function financeDomain(string $from, string $to, EnterpriseAnalyticsHubService $hub): array
    {
        $rev = $hub->revenueIntelligence($from, $to, 'daily');
        $bdt = collect($rev['series'] ?? [])->where('currency', 'BDT');
        $buckets = $bdt->pluck('bucket')->unique()->sort()->values();
        $refundMap = collect($rev['refund_series'] ?? [])->pluck('refund_minor', 'bucket');
        $settleMap = collect($rev['settlement_series'] ?? [])->pluck('net_minor', 'bucket');

        return [
            'domain' => 'finance',
            'window' => $rev['window'],
            'kpis' => [
                ['label' => 'Gross Collected (BDT)', 'value_minor' => (int) $bdt->sum('gross_minor'), 'currency' => 'BDT'],
                ['label' => 'Executed Refunds (BDT)', 'value_minor' => (int) ($rev['refund_total_minor'] ?? 0), 'currency' => 'BDT'],
                ['label' => 'Settled Net (BDT)', 'value_minor' => (int) ($rev['settled_net_minor'] ?? 0), 'currency' => 'BDT'],
                ['label' => 'Gateway Fees (BDT)', 'value_minor' => (int) ($rev['gateway_fees_minor'] ?? 0), 'currency' => 'BDT'],
            ],
            'charts' => [
                [
                    'title' => 'Collections vs Refunds (BDT)',
                    'type' => 'bar',
                    'currency' => 'BDT',
                    'categories' => $buckets->all(),
                    'series' => [
                        ['name' => 'Gross Collected', 'data' => $buckets->map(fn ($b) => round(((int) $bdt->where('bucket', $b)->sum('gross_minor')) / 100, 2))->all()],
                        ['name' => 'Executed Refunds', 'data' => $buckets->map(fn ($b) => round(((int) ($refundMap[$b] ?? 0)) / 100, 2))->all()],
                    ],
                ],
                [
                    'title' => 'Settled Proceeds Trend (BDT)',
                    'type' => 'line',
                    'currency' => 'BDT',
                    'categories' => $buckets->all(),
                    'series' => [['name' => 'Settled Net', 'data' => $buckets->map(fn ($b) => round(((int) ($settleMap[$b] ?? 0)) / 100, 2))->all()]],
                ],
            ],
        ];
    }

    private function accountingDomain(string $from, string $to): array
    {
        $gl = DB::table('finance_gl_entries')
            ->whereBetween('entry_date', [$from, $to])
            ->where('currency', 'BDT')
            ->selectRaw('entry_date, COALESCE(SUM(debit_minor), 0) as debits_minor, COALESCE(SUM(credit_minor), 0) as credits_minor')
            ->groupBy('entry_date')
            ->orderBy('entry_date')
            ->get();

        $bySource = DB::table('finance_gl_entries')
            ->whereBetween('entry_date', [$from, $to])
            ->where('currency', 'BDT')
            ->selectRaw('source_type, COUNT(*) as lines_count, COALESCE(SUM(debit_minor), 0) as debits_minor')
            ->groupBy('source_type')
            ->orderByDesc('debits_minor')
            ->get();

        $openPeriods = Schema::hasTable('finance_periods') ? DB::table('finance_periods')->where('status', 'open')->count() : 0;
        $lockedPeriods = Schema::hasTable('finance_periods') ? DB::table('finance_periods')->where('status', 'locked')->count() : 0;

        return [
            'domain' => 'accounting',
            'window' => ['from' => $from, 'to' => $to, 'timezone' => 'Asia/Dhaka'],
            'kpis' => [
                ['label' => 'Posted Debits (BDT)', 'value_minor' => (int) $gl->sum('debits_minor'), 'currency' => 'BDT'],
                ['label' => 'Posted Credits (BDT)', 'value_minor' => (int) $gl->sum('credits_minor'), 'currency' => 'BDT'],
                ['label' => 'Open Periods', 'value' => $openPeriods],
                ['label' => 'Locked Periods', 'value' => $lockedPeriods],
            ],
            'charts' => [
                [
                    'title' => 'Posted GL Activity by Date (BDT)',
                    'type' => 'bar',
                    'currency' => 'BDT',
                    'categories' => $gl->pluck('entry_date')->all(),
                    'series' => [
                        ['name' => 'Debits', 'data' => $gl->map(fn ($r) => round(((int) $r->debits_minor) / 100, 2))->all()],
                        ['name' => 'Credits', 'data' => $gl->map(fn ($r) => round(((int) $r->credits_minor) / 100, 2))->all()],
                    ],
                ],
                [
                    'title' => 'GL Volume by Source Type',
                    'type' => 'donut',
                    'categories' => $bySource->pluck('source_type')->all(),
                    'series' => $bySource->pluck('lines_count')->map(fn ($v) => (int) $v)->all(),
                ],
            ],
        ];
    }

    private function expensesDomain(string $from, string $to): array
    {
        $byCat = DB::table('finance_expense_claims')
            ->whereBetween('incurred_on', [$from, $to])
            ->where('currency', 'BDT')
            ->selectRaw("category, SUM(CASE WHEN status='approved' AND paid_at IS NOT NULL THEN amount_minor ELSE 0 END) as paid_minor, SUM(CASE WHEN status='approved' AND paid_at IS NULL THEN amount_minor ELSE 0 END) as unpaid_minor")
            ->groupBy('category')
            ->orderByDesc('paid_minor')
            ->get();

        $byStatus = DB::table('finance_expense_claims')
            ->whereBetween('incurred_on', [$from, $to])
            ->selectRaw("CASE WHEN status='approved' AND paid_at IS NOT NULL THEN 'paid' ELSE status END as state, COUNT(*) as total")
            ->groupBy('state')
            ->get();

        return [
            'domain' => 'expenses',
            'window' => ['from' => $from, 'to' => $to, 'timezone' => 'Asia/Dhaka'],
            'kpis' => [
                ['label' => 'Paid Expenses (BDT)', 'value_minor' => (int) $byCat->sum('paid_minor'), 'currency' => 'BDT'],
                ['label' => 'Approved Unpaid (BDT)', 'value_minor' => (int) $byCat->sum('unpaid_minor'), 'currency' => 'BDT'],
                ['label' => 'Total Claims', 'value' => (int) $byStatus->sum('total')],
            ],
            'charts' => [
                [
                    'title' => 'Paid vs Approved-Unpaid Expenses by Category (BDT)',
                    'type' => 'bar',
                    'stacked' => true,
                    'currency' => 'BDT',
                    'categories' => $byCat->pluck('category')->all(),
                    'series' => [
                        ['name' => 'Paid', 'data' => $byCat->map(fn ($r) => round(((int) $r->paid_minor) / 100, 2))->all()],
                        ['name' => 'Approved Unpaid', 'data' => $byCat->map(fn ($r) => round(((int) $r->unpaid_minor) / 100, 2))->all()],
                    ],
                ],
                [
                    'title' => 'Expense Claim Status Mix',
                    'type' => 'donut',
                    'categories' => $byStatus->pluck('state')->all(),
                    'series' => $byStatus->pluck('total')->map(fn ($v) => (int) $v)->all(),
                ],
            ],
        ];
    }

    private function royaltiesDomain(string $from, string $to, EnterpriseAnalyticsHubService $hub): array
    {
        $comm = $hub->commercialAndAdvertisingIntelligence($from, $to);
        $trend = collect($comm['royalty_trend'] ?? []);
        $periods = $trend->pluck('period')->unique()->sort()->values();
        $summary = collect($comm['royalty_summary'] ?? [])->where('currency', 'BDT');

        return [
            'domain' => 'royalties',
            'window' => $comm['window'],
            'kpis' => [
                ['label' => 'Net Payable Royalties (BDT)', 'value_minor' => (int) $summary->sum('total_minor'), 'currency' => 'BDT'],
                ['label' => 'Statements in Window', 'value' => (int) $summary->sum('statements')],
                ['label' => 'Expiring Contracts (60d)', 'value' => count($comm['expiring_contracts'] ?? [])],
            ],
            'charts' => [
                [
                    'title' => 'Royalties by Period (BDT)',
                    'type' => 'bar',
                    'currency' => 'BDT',
                    'categories' => $periods->all(),
                    'series' => [
                        ['name' => 'Eligible Revenue', 'data' => $periods->map(fn ($p) => round(((int) $trend->where('period', $p)->sum('eligible_minor')) / 100, 2))->all()],
                        ['name' => 'Net Payable', 'data' => $periods->map(fn ($p) => round(((int) $trend->where('period', $p)->sum('net_payable_minor')) / 100, 2))->all()],
                    ],
                ],
                [
                    'title' => 'Royalty Statements by Status (BDT)',
                    'type' => 'donut',
                    'categories' => $summary->pluck('status')->all(),
                    'series' => $summary->pluck('statements')->map(fn ($v) => (int) $v)->all(),
                ],
            ],
        ];
    }

    private function advertisingDomain(string $from, string $to, string $startUtc, string $endUtc): array
    {
        $daily = DB::table('ad_delivery_events')
            ->whereBetween('occurred_at', [$startUtc, $endUtc])
            ->selectRaw("DATE(CONVERT_TZ(occurred_at, '+00:00', '+06:00')) as d, SUM(CASE WHEN consent_verified = 1 AND event_type='impression' THEN 1 ELSE 0 END) as verified_imps, SUM(CASE WHEN consent_verified = 1 AND event_type='click' THEN 1 ELSE 0 END) as verified_clicks")
            ->groupBy('d')
            ->orderBy('d')
            ->get();

        $campaigns = DB::table('ad_display_campaigns')
            ->where('currency', 'BDT')
            ->orderByDesc('budget_minor')
            ->limit(8)
            ->get(['name', 'budget_minor']);

        return [
            'domain' => 'advertising',
            'window' => ['from' => $from, 'to' => $to, 'timezone' => 'Asia/Dhaka'],
            'kpis' => [
                ['label' => 'Verified Impressions', 'value' => (int) $daily->sum('verified_imps')],
                ['label' => 'Verified Clicks', 'value' => (int) $daily->sum('verified_clicks')],
                ['label' => 'Active Campaigns', 'value' => DB::table('ad_display_campaigns')->where('status', 'active')->count()],
            ],
            'charts' => [
                [
                    'title' => 'Daily Verified Ad Delivery',
                    'type' => 'area',
                    'categories' => $daily->pluck('d')->all(),
                    'series' => [
                        ['name' => 'Verified Impressions', 'data' => $daily->pluck('verified_imps')->map(fn ($v) => (int) $v)->all()],
                        ['name' => 'Verified Clicks', 'data' => $daily->pluck('verified_clicks')->map(fn ($v) => (int) $v)->all()],
                    ],
                ],
                [
                    'title' => 'Top Campaign Budgets (BDT)',
                    'type' => 'bar',
                    'horizontal' => true,
                    'currency' => 'BDT',
                    'categories' => $campaigns->pluck('name')->all(),
                    'series' => [['name' => 'Budget (BDT)', 'data' => $campaigns->map(fn ($c) => round(((int) $c->budget_minor) / 100, 2))->all()]],
                ],
            ],
        ];
    }

    private function acquisitionDomain(string $from, string $to, string $startUtc, string $endUtc): array
    {
        $pipeline = Schema::hasTable('content_acquisition_opportunities')
            ? DB::table('content_acquisition_opportunities')
                ->whereBetween('created_at', [$startUtc, $endUtc])
                ->selectRaw('stage, COUNT(*) as total')
                ->groupBy('stage')
                ->get()
            : collect();

        $contracts = DB::table('content_rights_contracts')
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->get();

        return [
            'domain' => 'acquisition',
            'window' => ['from' => $from, 'to' => $to, 'timezone' => 'Asia/Dhaka'],
            'kpis' => [
                ['label' => 'Pipeline Opportunities', 'value' => (int) $pipeline->sum('total')],
                ['label' => 'Rights Contracts', 'value' => (int) $contracts->sum('total')],
            ],
            'charts' => [
                [
                    'title' => 'Acquisition Pipeline Stages',
                    'type' => 'bar',
                    'horizontal' => true,
                    'categories' => $pipeline->pluck('stage')->all(),
                    'series' => [['name' => 'Opportunities', 'data' => $pipeline->pluck('total')->map(fn ($v) => (int) $v)->all()]],
                ],
                [
                    'title' => 'Rights Contracts by Status',
                    'type' => 'donut',
                    'categories' => $contracts->pluck('status')->all(),
                    'series' => $contracts->pluck('total')->map(fn ($v) => (int) $v)->all(),
                ],
            ],
        ];
    }

    private function marketingDomain(string $from, string $to, string $startUtc, string $endUtc): array
    {
        $consents = DB::table('marketing_consents')
            ->selectRaw("channel, SUM(CASE WHEN consented = 1 THEN 1 ELSE 0 END) as opted_in, SUM(CASE WHEN consented = 0 THEN 1 ELSE 0 END) as opted_out")
            ->groupBy('channel')
            ->get();

        $redemptions = Schema::hasTable('subscription_coupon_reservations')
            ? DB::table('subscription_coupon_reservations')
                ->whereBetween('created_at', [$startUtc, $endUtc])
                ->selectRaw('status, COUNT(*) as total')
                ->groupBy('status')
                ->get()
            : collect();

        return [
            'domain' => 'marketing',
            'window' => ['from' => $from, 'to' => $to, 'timezone' => 'Asia/Dhaka'],
            'kpis' => [
                ['label' => 'Opted-in Consents', 'value' => (int) $consents->sum('opted_in')],
                ['label' => 'Opted-out Consents', 'value' => (int) $consents->sum('opted_out')],
                ['label' => 'Coupon Reservations', 'value' => (int) $redemptions->sum('total')],
            ],
            'charts' => [
                [
                    'title' => 'Consent Opt-in vs Opt-out by Channel',
                    'type' => 'bar',
                    'stacked' => true,
                    'categories' => $consents->pluck('channel')->all(),
                    'series' => [
                        ['name' => 'Opted In', 'data' => $consents->pluck('opted_in')->map(fn ($v) => (int) $v)->all()],
                        ['name' => 'Opted Out', 'data' => $consents->pluck('opted_out')->map(fn ($v) => (int) $v)->all()],
                    ],
                ],
                [
                    'title' => 'Coupon Reservations by Status',
                    'type' => 'donut',
                    'categories' => $redemptions->pluck('status')->all(),
                    'series' => $redemptions->pluck('total')->map(fn ($v) => (int) $v)->all(),
                ],
            ],
        ];
    }

    private function supportDomain(string $startUtc, string $endUtc): array
    {
        $daily = DB::table('support_tickets')
            ->whereBetween('created_at', [$startUtc, $endUtc])
            ->selectRaw("DATE(CONVERT_TZ(created_at, '+00:00', '+06:00')) as d, COUNT(*) as opened, SUM(CASE WHEN resolved_at IS NOT NULL THEN 1 ELSE 0 END) as resolved")
            ->groupBy('d')
            ->orderBy('d')
            ->get();

        $byStatus = DB::table('support_tickets')
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->get();

        $avgCsat = Schema::hasTable('support_ticket_surveys')
            ? DB::table('support_ticket_surveys')->whereNotNull('rating')->avg('rating')
            : null;

        return [
            'domain' => 'support',
            'kpis' => [
                ['label' => 'Tickets Opened', 'value' => (int) $daily->sum('opened')],
                ['label' => 'Tickets Resolved', 'value' => (int) $daily->sum('resolved')],
                ['label' => 'Avg CSAT Rating', 'value' => $avgCsat !== null ? round((float) $avgCsat, 2).' / 5' : 'Unavailable'],
            ],
            'charts' => [
                [
                    'title' => 'Daily Support Ticket Volume',
                    'type' => 'bar',
                    'categories' => $daily->pluck('d')->all(),
                    'series' => [
                        ['name' => 'Opened', 'data' => $daily->pluck('opened')->map(fn ($v) => (int) $v)->all()],
                        ['name' => 'Resolved', 'data' => $daily->pluck('resolved')->map(fn ($v) => (int) $v)->all()],
                    ],
                ],
                [
                    'title' => 'Ticket Status Distribution',
                    'type' => 'donut',
                    'categories' => $byStatus->pluck('status')->all(),
                    'series' => $byStatus->pluck('total')->map(fn ($v) => (int) $v)->all(),
                ],
            ],
        ];
    }

    private function securityDomain(string $startUtc, string $endUtc): array
    {
        $cases = DB::table('admin_security_cases')
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->get();

        $failures = DB::table('admin_audit_logs')
            ->whereBetween('created_at', [$startUtc, $endUtc])
            ->where('outcome', '!=', 'success')
            ->selectRaw("DATE(CONVERT_TZ(created_at, '+00:00', '+06:00')) as d, COUNT(*) as total")
            ->groupBy('d')
            ->orderBy('d')
            ->get();

        return [
            'domain' => 'security',
            'kpis' => [
                ['label' => 'Total Security Cases', 'value' => (int) $cases->sum('total')],
                ['label' => 'Audit Failures in Window', 'value' => (int) $failures->sum('total')],
            ],
            'charts' => [
                [
                    'title' => 'Security Failures & Denied Actions',
                    'type' => 'line',
                    'categories' => $failures->pluck('d')->all(),
                    'series' => [['name' => 'Failed Events', 'data' => $failures->pluck('total')->map(fn ($v) => (int) $v)->all()]],
                ],
                [
                    'title' => 'Security Cases by Status',
                    'type' => 'donut',
                    'categories' => $cases->pluck('status')->all(),
                    'series' => $cases->pluck('total')->map(fn ($v) => (int) $v)->all(),
                ],
            ],
        ];
    }

    private function approvalsDomain(): array
    {
        $contentReviews = Schema::hasTable('admin_content_review_submissions')
            ? DB::table('admin_content_review_submissions')->selectRaw('status, COUNT(*) as total')->groupBy('status')->get()
            : collect();

        $pendingRefunds = DB::table('refund_requests')->where('status', 'pending')->count();
        $pendingExpenses = DB::table('finance_expense_claims')->where('status', 'pending_approval')->count();
        $pendingReviews = (int) $contentReviews->where('status', 'in_review')->sum('total');

        return [
            'domain' => 'approvals',
            'kpis' => [
                ['label' => 'Pending Content Reviews', 'value' => $pendingReviews],
                ['label' => 'Pending Refunds', 'value' => $pendingRefunds],
                ['label' => 'Pending Expense Claims', 'value' => $pendingExpenses],
            ],
            'charts' => [
                [
                    'title' => 'Pending Approval Queues',
                    'type' => 'bar',
                    'horizontal' => true,
                    'categories' => ['Content Review', 'Refund Requests', 'Expense Claims'],
                    'series' => [['name' => 'Pending', 'data' => [$pendingReviews, $pendingRefunds, $pendingExpenses]]],
                ],
                [
                    'title' => 'Content Submission Decisions',
                    'type' => 'donut',
                    'categories' => $contentReviews->pluck('status')->all(),
                    'series' => $contentReviews->pluck('total')->map(fn ($v) => (int) $v)->all(),
                ],
            ],
        ];
    }

    private function tasksDomain(): array
    {
        $byStatus = DB::table('admin_tasks')->selectRaw('status, COUNT(*) as total')->groupBy('status')->get();
        $byPriority = DB::table('admin_tasks')->selectRaw('priority, COUNT(*) as total')->groupBy('priority')->get();
        $overdue = DB::table('admin_tasks')
            ->whereIn('status', ['open', 'in_progress'])
            ->whereNotNull('due_at')
            ->where('due_at', '<', now('UTC'))
            ->count();

        return [
            'domain' => 'tasks',
            'kpis' => [
                ['label' => 'Total Tasks', 'value' => (int) $byStatus->sum('total')],
                ['label' => 'Overdue Active Tasks', 'value' => $overdue],
            ],
            'charts' => [
                [
                    'title' => 'Tasks by Priority',
                    'type' => 'bar',
                    'categories' => $byPriority->pluck('priority')->all(),
                    'series' => [['name' => 'Tasks', 'data' => $byPriority->pluck('total')->map(fn ($v) => (int) $v)->all()]],
                ],
                [
                    'title' => 'Tasks by Status',
                    'type' => 'donut',
                    'categories' => $byStatus->pluck('status')->all(),
                    'series' => $byStatus->pluck('total')->map(fn ($v) => (int) $v)->all(),
                ],
            ],
        ];
    }

    private function partnersDomain(): array
    {
        $byStatus = DB::table('commercial_partners')->selectRaw('status, COUNT(*) as total')->groupBy('status')->get();
        $byType = DB::table('commercial_partners')->selectRaw('partner_type, COUNT(*) as total')->groupBy('partner_type')->get();

        return [
            'domain' => 'partners',
            'kpis' => [
                ['label' => 'Total Commercial Partners', 'value' => (int) $byStatus->sum('total')],
                ['label' => 'Active Partners', 'value' => (int) $byStatus->where('status', 'active')->sum('total')],
            ],
            'charts' => [
                [
                    'title' => 'Partners by Type',
                    'type' => 'bar',
                    'horizontal' => true,
                    'categories' => $byType->pluck('partner_type')->all(),
                    'series' => [['name' => 'Partners', 'data' => $byType->pluck('total')->map(fn ($v) => (int) $v)->all()]],
                ],
                [
                    'title' => 'Partner Onboarding Status',
                    'type' => 'donut',
                    'categories' => $byStatus->pluck('status')->all(),
                    'series' => $byStatus->pluck('total')->map(fn ($v) => (int) $v)->all(),
                ],
            ],
        ];
    }

    private function contentEntity(
        string $entityType,
        string $entityId,
        string $from,
        string $to,
        string $startUtc,
        string $endUtc,
        EnterpriseAnalyticsHubService $hub,
    ): array {
        $normalized = $entityType === 'tv_show' ? 'tvshow' : $entityType;
        $title = ucfirst($normalized)." #{$entityId}";
        if (in_array($normalized, ['movie', 'tvshow'], true)) {
            $title = (string) (DB::table('entertainments')->where('id', $entityId)->value('name') ?: $title);
        } elseif ($normalized === 'episode') {
            $title = (string) (DB::table('episodes')->where('id', $entityId)->value('name') ?: $title);
        } elseif ($normalized === 'season') {
            $title = (string) (DB::table('seasons')->where('id', $entityId)->value('name') ?: $title);
        } elseif ($normalized === 'video') {
            $title = (string) (DB::table('videos')->where('id', $entityId)->value('name') ?: $title);
        } elseif ($normalized === 'livetv') {
            $title = (string) (DB::table('live_tv_channel')->where('id', $entityId)->value('name') ?: $title);
        }

        $daily = DB::table('analytics_content_daily')
            ->whereBetween('metric_date', [$from, $to])
            ->where('content_id', $entityId)
            ->when($normalized === 'tvshow', fn ($q) => $q->whereIn('content_type', ['tvshow', 'tv_show']), fn ($q) => $q->where('content_type', $normalized))
            ->selectRaw('metric_date, SUM(qualified_views) as qualified_views, SUM(total_watch_seconds) as watch_seconds, SUM(playback_starts) as starts, SUM(completions) as completions, SUM(playback_errors) as errors')
            ->groupBy('metric_date')
            ->orderBy('metric_date')
            ->get();

        $uniqueViewers = (int) DB::table('analytics_daily_viewer_uniques')
            ->whereBetween('metric_date', [$from, $to])
            ->where('content_id', $entityId)
            ->when($normalized === 'tvshow', fn ($q) => $q->whereIn('content_type', ['tvshow', 'tv_show']), fn ($q) => $q->where('content_type', $normalized))
            ->distinct()
            ->count('viewer_key');

        $charts = [
            [
                'title' => 'Daily Qualified Views & Watch Hours',
                'type' => 'area',
                'categories' => $daily->pluck('metric_date')->all(),
                'series' => [
                    ['name' => 'Qualified Views', 'data' => $daily->pluck('qualified_views')->map(fn ($v) => (int) $v)->all()],
                    ['name' => 'Watch Hours', 'data' => $daily->map(fn ($r) => round(((int) $r->watch_seconds) / 3600, 2))->all()],
                ],
            ],
        ];

        $supportsPreview = in_array($normalized, ['movie', 'episode', 'video'], true);
        if ($supportsPreview) {
            $ret = $hub->contentRetention($normalized, $entityId, 'v1', $from, $to);
            $buckets = $ret['buckets'] ?? [];
            $charts[] = [
                'title' => 'Audience Retention Curve (%)',
                'type' => 'line',
                'categories' => array_map(fn ($b) => "{$b['bucket_start_sec']}s", $buckets),
                'series' => [['name' => 'Retention %', 'data' => array_map(fn ($b) => $b['retention_pct'] ?? 0, $buckets)]],
            ];
        } elseif ($normalized === 'tvshow') {
            $prog = $hub->seriesProgression($entityId, $from, $to);
            $eps = $prog['episodes'] ?? [];
            $charts[] = [
                'title' => 'Episode Completion Progression (%)',
                'type' => 'bar',
                'categories' => array_map(fn ($e) => "E{$e['episode_number']} {$e['title']}", $eps),
                'series' => [['name' => 'Cohort Retention %', 'data' => array_map(fn ($e) => $e['cohort_retention_pct'] ?? 0, $eps)]],
            ];
        }

        $starts = (int) $daily->sum('starts');
        $completions = (int) $daily->sum('completions');

        return [
            'entity_type' => $normalized,
            'entity_id' => $entityId,
            'title' => $title,
            'supports_preview' => $supportsPreview,
            'window' => ['from' => $from, 'to' => $to, 'timezone' => 'Asia/Dhaka'],
            'kpis' => [
                ['label' => 'Qualified Views', 'value' => (int) $daily->sum('qualified_views')],
                ['label' => 'Unique Viewers', 'value' => $uniqueViewers],
                ['label' => 'Watch Hours', 'value' => round(((int) $daily->sum('watch_seconds')) / 3600, 2)],
                ['label' => 'Completion Rate', 'value' => $starts > 0 ? round(($completions / $starts) * 100, 2).'%' : 'Unavailable'],
            ],
            'charts' => $charts,
        ];
    }

    private function customerEntity(User $actor, string $customerId, string $from, string $to, string $startUtc, string $endUtc): array
    {
        $user = DB::table('users')->where('id', $customerId)->first(['id', 'first_name', 'last_name', 'email']);
        abort_if($user === null, 404, 'Customer not found.');
        $name = trim("{$user->first_name} {$user->last_name}") ?: "Customer #{$customerId}";

        $canPlayback = ExplicitPermission::allows($actor, Permissions::SUPPORT_PLAYBACK_VIEW)
            || (method_exists($actor, 'hasAnyRole') && $actor->hasAnyRole(['super-admin', 'admin']));
        $daily = $canPlayback
            ? DB::table('analytics_events')
                ->where('user_id', $customerId)
                ->whereBetween('occurred_at', [$startUtc, $endUtc])
                ->selectRaw("DATE(CONVERT_TZ(occurred_at, '+00:00', '+06:00')) as d, COUNT(*) as events_count, COALESCE(SUM(watched_seconds), 0) as watch_seconds")
                ->groupBy('d')
                ->orderBy('d')
                ->get()
            : collect();

        $totalSpentMinor = (int) DB::table('verified_payments')
            ->where('user_id', $customerId)
            ->where('currency', 'BDT')
            ->whereNotNull('fulfilled_at')
            ->sum('amount_minor');

        return [
            'entity_type' => 'customer',
            'entity_id' => $customerId,
            'title' => $name,
            'window' => ['from' => $from, 'to' => $to, 'timezone' => 'Asia/Dhaka'],
            'kpis' => [
                ['label' => 'Lifetime Paid (BDT)', 'value_minor' => $totalSpentMinor, 'currency' => 'BDT'],
                ['label' => 'Active Subscriptions', 'value' => DB::table('subscriptions')->where('user_id', $customerId)->where('status', 'active')->whereNull('deleted_at')->count()],
                ['label' => 'PPV Purchases', 'value' => Schema::hasTable('pay_per_views') ? DB::table('pay_per_views')->where('user_id', $customerId)->count() : 0],
                ['label' => 'Support Tickets', 'value' => DB::table('support_tickets')->where('customer_id', $customerId)->count()],
            ],
            'charts' => [
                [
                    'title' => 'Customer Playback Watch Minutes',
                    'type' => 'bar',
                    'categories' => $daily->pluck('d')->all(),
                    'series' => [['name' => 'Watch Minutes', 'data' => $daily->map(fn ($r) => round(((int) $r->watch_seconds) / 60, 1))->all()]],
                ],
            ],
        ];
    }

    private function planEntity(string $planId, string $from, string $to, string $startUtc, string $endUtc): array
    {
        $plan = DB::table('plan')->where('id', $planId)->orWhere('public_id', $planId)->first();
        abort_if($plan === null, 404, 'Plan not found.');

        $daily = DB::table('verified_payments')
            ->where('purchase_type', 'subscription')
            ->where('purchase_id', $plan->id)
            ->where('currency', 'BDT')
            ->whereNotNull('fulfilled_at')
            ->whereBetween('fulfilled_at', [$startUtc, $endUtc])
            ->selectRaw("DATE(CONVERT_TZ(fulfilled_at, '+00:00', '+06:00')) as d, COUNT(*) as purchases, COALESCE(SUM(amount_minor), 0) as revenue_minor")
            ->groupBy('d')
            ->orderBy('d')
            ->get();

        return [
            'entity_type' => 'plan',
            'entity_id' => (string) $plan->id,
            'title' => (string) $plan->name,
            'window' => ['from' => $from, 'to' => $to, 'timezone' => 'Asia/Dhaka'],
            'kpis' => [
                ['label' => 'Plan Revenue (BDT)', 'value_minor' => (int) $daily->sum('revenue_minor'), 'currency' => 'BDT'],
                ['label' => 'Purchases in Window', 'value' => (int) $daily->sum('purchases')],
                ['label' => 'Current Active Subscriptions', 'value' => DB::table('subscriptions')->where('plan_id', $plan->id)->where('status', 'active')->whereNull('deleted_at')->count()],
            ],
            'charts' => [
                [
                    'title' => 'Daily Plan Revenue (BDT)',
                    'type' => 'area',
                    'currency' => 'BDT',
                    'categories' => $daily->pluck('d')->all(),
                    'series' => [['name' => 'Revenue (BDT)', 'data' => $daily->map(fn ($r) => round(((int) $r->revenue_minor) / 100, 2))->all()]],
                ],
            ],
        ];
    }

    private function campaignEntity(string $campaignId, string $from, string $to, string $startUtc, string $endUtc): array
    {
        $camp = DB::table('ad_display_campaigns')->where('id', $campaignId)->first();
        if ($camp) {
            $daily = DB::table('ad_delivery_events')
                ->where('campaign_id', $campaignId)
                ->whereBetween('occurred_at', [$startUtc, $endUtc])
                ->selectRaw("DATE(CONVERT_TZ(occurred_at, '+00:00', '+06:00')) as d, SUM(CASE WHEN consent_verified=1 AND event_type='impression' THEN 1 ELSE 0 END) as imps, SUM(CASE WHEN consent_verified=1 AND event_type='click' THEN 1 ELSE 0 END) as clicks")
                ->groupBy('d')
                ->orderBy('d')
                ->get();

            return [
                'entity_type' => 'campaign',
                'entity_id' => $campaignId,
                'title' => (string) $camp->name,
                'window' => ['from' => $from, 'to' => $to, 'timezone' => 'Asia/Dhaka'],
                'kpis' => [
                    ['label' => 'Budget (BDT)', 'value_minor' => (int) $camp->budget_minor, 'currency' => (string) $camp->currency],
                    ['label' => 'Verified Impressions', 'value' => (int) $daily->sum('imps')],
                    ['label' => 'Verified Clicks', 'value' => (int) $daily->sum('clicks')],
                ],
                'charts' => [
                    [
                        'title' => 'Daily Verified Campaign Delivery',
                        'type' => 'bar',
                        'categories' => $daily->pluck('d')->all(),
                        'series' => [
                            ['name' => 'Impressions', 'data' => $daily->pluck('imps')->map(fn ($v) => (int) $v)->all()],
                            ['name' => 'Clicks', 'data' => $daily->pluck('clicks')->map(fn ($v) => (int) $v)->all()],
                        ],
                    ],
                ],
            ];
        }

        $mkt = Schema::hasTable('marketing_campaigns') ? DB::table('marketing_campaigns')->where('id', $campaignId)->first() : null;
        abort_if($mkt === null, 404, 'Campaign not found.');

        return [
            'entity_type' => 'campaign',
            'entity_id' => $campaignId,
            'title' => (string) ($mkt->name ?? $mkt->title ?? "Campaign #{$campaignId}"),
            'window' => ['from' => $from, 'to' => $to, 'timezone' => 'Asia/Dhaka'],
            'kpis' => [
                ['label' => 'Status', 'value' => (string) ($mkt->status ?? 'unknown')],
                ['label' => 'Budget (BDT)', 'value_minor' => (int) ($mkt->budget_minor ?? 0), 'currency' => 'BDT'],
            ],
            'charts' => [],
        ];
    }

    private function advertiserEntity(string $advertiserId, string $from, string $to, string $startUtc, string $endUtc): array
    {
        $adv = DB::table('ad_advertisers')->where('id', $advertiserId)->first();
        abort_if($adv === null, 404, 'Advertiser not found.');
        $campaigns = DB::table('ad_display_campaigns')->where('advertiser_id', $advertiserId)->get(['id', 'name', 'budget_minor']);
        $invoicedMinor = Schema::hasTable('ad_invoices')
            ? (int) DB::table('ad_invoices')->where('advertiser_id', $advertiserId)->where('currency', 'BDT')->sum('amount_minor')
            : 0;

        return [
            'entity_type' => 'advertiser',
            'entity_id' => $advertiserId,
            'title' => (string) $adv->name,
            'window' => ['from' => $from, 'to' => $to, 'timezone' => 'Asia/Dhaka'],
            'kpis' => [
                ['label' => 'Campaigns', 'value' => $campaigns->count()],
                ['label' => 'Total Invoiced (BDT)', 'value_minor' => $invoicedMinor, 'currency' => (string) ($adv->currency ?: 'BDT')],
            ],
            'charts' => [
                [
                    'title' => 'Advertiser Campaign Budgets (BDT)',
                    'type' => 'bar',
                    'horizontal' => true,
                    'currency' => 'BDT',
                    'categories' => $campaigns->pluck('name')->all(),
                    'series' => [['name' => 'Budget', 'data' => $campaigns->map(fn ($c) => round(((int) $c->budget_minor) / 100, 2))->all()]],
                ],
            ],
        ];
    }

    private function licensorEntity(string $licensorId, string $from, string $to): array
    {
        $lic = DB::table('content_acquisition_licensors')->where('id', $licensorId)->first();
        abort_if($lic === null, 404, 'Licensor not found.');
        $name = (string) ($lic->display_name ?: $lic->legal_name);
        $opps = DB::table('content_acquisition_opportunities')->where('licensor_id', $licensorId)->selectRaw('stage, COUNT(*) as total')->groupBy('stage')->get();

        return [
            'entity_type' => 'licensor',
            'entity_id' => $licensorId,
            'title' => $name,
            'window' => ['from' => $from, 'to' => $to, 'timezone' => 'Asia/Dhaka'],
            'kpis' => [
                ['label' => 'Opportunities', 'value' => (int) $opps->sum('total')],
                ['label' => 'Status', 'value' => (string) $lic->status],
            ],
            'charts' => [
                [
                    'title' => 'Opportunities by Stage',
                    'type' => 'donut',
                    'categories' => $opps->pluck('stage')->all(),
                    'series' => $opps->pluck('total')->map(fn ($v) => (int) $v)->all(),
                ],
            ],
        ];
    }

    private function partnerEntity(string $partnerId, string $from, string $to): array
    {
        $partner = DB::table('commercial_partners')->where('id', $partnerId)->first();
        abort_if($partner === null, 404, 'Commercial partner not found.');
        $name = (string) ($partner->display_name ?: $partner->legal_name);

        $statements = DB::table('royalty_statements')
            ->where('partner_id', $partnerId)
            ->where('currency', 'BDT')
            ->selectRaw('period, COALESCE(SUM(eligible_revenue_minor), 0) as eligible_minor, COALESCE(SUM(net_payable_minor), 0) as net_payable_minor')
            ->groupBy('period')
            ->orderBy('period')
            ->get();

        return [
            'entity_type' => 'partner',
            'entity_id' => $partnerId,
            'title' => $name,
            'window' => ['from' => $from, 'to' => $to, 'timezone' => 'Asia/Dhaka'],
            'kpis' => [
                ['label' => 'Total Net Payable (BDT)', 'value_minor' => (int) $statements->sum('net_payable_minor'), 'currency' => 'BDT'],
                ['label' => 'Statements Count', 'value' => DB::table('royalty_statements')->where('partner_id', $partnerId)->count()],
                ['label' => 'Status', 'value' => (string) $partner->status],
            ],
            'charts' => [
                [
                    'title' => 'Partner Royalty Statements by Period (BDT)',
                    'type' => 'bar',
                    'currency' => 'BDT',
                    'categories' => $statements->pluck('period')->all(),
                    'series' => [
                        ['name' => 'Eligible Revenue', 'data' => $statements->map(fn ($s) => round(((int) $s->eligible_minor) / 100, 2))->all()],
                        ['name' => 'Net Payable', 'data' => $statements->map(fn ($s) => round(((int) $s->net_payable_minor) / 100, 2))->all()],
                    ],
                ],
            ],
        ];
    }
}
