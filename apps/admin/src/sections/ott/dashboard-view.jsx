'use client';

import Link from 'next/link';
import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import Alert from '@mui/material/Alert';
import Box from '@mui/material/Box';
import Button from '@mui/material/Button';
import Card from '@mui/material/Card';
import CardContent from '@mui/material/CardContent';
import Chip from '@mui/material/Chip';
import Grid from '@mui/material/Unstable_Grid2';
import MenuItem from '@mui/material/MenuItem';
import Stack from '@mui/material/Stack';
import TextField from '@mui/material/TextField';
import Typography from '@mui/material/Typography';
import { DashboardContent } from 'src/layouts/dashboard';
import { useAuthContext } from 'src/auth/hooks';
import { PERMISSIONS, hasAnyPermission } from 'src/features/rbac/permissions';
import { analyticsHubApi } from 'src/features/analytics/analyticsHub.api';
import { executiveApi } from 'src/features/analytics/executive.api';
import {
  AnalyticsDateFilterBar,
  AnalyticsKpiCard,
  AnalyticsSeriesChart,
  formatBdtMinor,
  getDhakaDate,
  PresetWindowSelect,
} from 'src/features/analytics/components/AnalyticsWidgets';

export function OttDashboardView() {
  const { user } = useAuthContext();
  const canRevenue = hasAnyPermission(user, [PERMISSIONS.ANALYTICS_REVENUE_VIEW, PERMISSIONS.FINANCE_PAYMENTS_VIEW]);
  const canContent = hasAnyPermission(user, [PERMISSIONS.ANALYTICS_CONTENT_VIEW, PERMISSIONS.CONTENT_VIEW]);
  const canSubscribers = hasAnyPermission(user, [PERMISSIONS.ANALYTICS_SUBSCRIPTIONS_VIEW, PERMISSIONS.SUBSCRIPTIONS_VIEW]);
  const canAudience = hasAnyPermission(user, [PERMISSIONS.ANALYTICS_AUDIENCE_VIEW, PERMISSIONS.ADMIN_DASHBOARD_VIEW]);
  const canStreaming = hasAnyPermission(user, [PERMISSIONS.ANALYTICS_PLAYBACK_VIEW, PERMISSIONS.OPERATIONS_HEALTH_VIEW]);
  const canExecutive = hasAnyPermission(user, [PERMISSIONS.ANALYTICS_REVENUE_VIEW, PERMISSIONS.FINANCE_ACCOUNTING_VIEW]);

  const [from, setFrom] = useState(() => getDhakaDate(-29));
  const [to, setTo] = useState(() => getDhakaDate(0));
  const [granularity, setGranularity] = useState('daily');
  const [coreData, setCoreData] = useState(null);
  const [revenueData, setRevenueData] = useState(null);
  const [contentData, setContentData] = useState(null);
  const [subscriberData, setSubscriberData] = useState(null);
  const [audienceData, setAudienceData] = useState(null);
  const [streamingData, setStreamingData] = useState(null);
  const [execData, setExecData] = useState(null);
  const [error, setError] = useState('');
  const [loading, setLoading] = useState(true);
  const [refreshedAt, setRefreshedAt] = useState('');
  const requestIdRef = useRef(0);

  const period = to.slice(0, 7);

  const loadAll = useCallback(async () => {
    const reqId = ++requestIdRef.current;
    setLoading(true);
    setError('');
    try {
      const skipped = Promise.resolve({ __skipped: true });
      const [coreRes, revRes, contRes, subRes, audRes, streamRes, execRes] = await Promise.allSettled([
        fetch('/api/admin/dashboard', { cache: 'no-store' }).then(async (r) => {
          const b = await r.json();
          if (!r.ok) throw new Error(b.message || 'Could not load OTT metrics.');
          return b;
        }),
        canRevenue ? analyticsHubApi.revenue({ from, to, granularity }) : skipped,
        canContent ? analyticsHubApi.content({ from, to }) : skipped,
        canSubscribers ? analyticsHubApi.subscribers({ from, to }) : skipped,
        canAudience ? analyticsHubApi.audience({ from, to }) : skipped,
        canStreaming ? analyticsHubApi.streaming({ from, to, hours: 168 }) : skipped,
        canExecutive ? executiveApi.overview({ period }) : skipped,
      ]);

      if (reqId !== requestIdRef.current) return;

      if (coreRes.status === 'fulfilled') setCoreData(coreRes.value);
      else setError(coreRes.reason?.message || 'Unable to load core platform metrics.');

      const hubFailures = [
        ['Revenue', revRes],
        ['Content', contRes],
        ['Subscribers', subRes],
        ['Audience', audRes],
        ['Streaming', streamRes],
        ['Executive', execRes],
      ]
        .filter(([, r]) => r.status === 'rejected' && r.reason?.response?.status !== 403)
        .map(([label, r]) => `${label}: ${r.reason?.response?.data?.message || r.reason?.message || 'request failed'}`);
      if (hubFailures.length > 0 && coreRes.status === 'fulfilled') {
        setError(hubFailures.join(' | '));
      }

      const pickVal = (res) => (res.status === 'fulfilled' && !res.value?.__skipped ? res.value : null);
      setRevenueData(pickVal(revRes));
      setContentData(pickVal(contRes));
      setSubscriberData(pickVal(subRes));
      setAudienceData(pickVal(audRes));
      setStreamingData(pickVal(streamRes));
      setExecData(pickVal(execRes));
      setRefreshedAt(new Date().toLocaleTimeString('en-BD', { timeZone: 'Asia/Dhaka' }));
    } finally {
      if (reqId === requestIdRef.current) {
        setLoading(false);
      }
    }
  }, [from, to, granularity, period, canRevenue, canContent, canSubscribers, canAudience, canStreaming, canExecutive]);

  useEffect(() => {
    const id = setTimeout(() => { loadAll(); }, 0);
    return () => clearTimeout(id);
  }, [loadAll]);

  // Derived BDT revenue series
  const revBdtRows = useMemo(
    () => (revenueData?.series || []).filter((r) => r.currency === 'BDT'),
    [revenueData],
  );
  const revBuckets = useMemo(
    () => [...new Set(revBdtRows.map((r) => r.bucket))].sort(),
    [revBdtRows],
  );
  const sumRevBucket = (bucket, type) =>
    revBdtRows
      .filter((r) => r.bucket === bucket && (!type || (type === 'ppv' ? (r.purchase_type === 'ppv' || r.purchase_type === 'pay_per_view') : r.purchase_type === type)))
      .reduce((sum, r) => sum + Number(r.gross_minor || 0), 0) / 100;

  const grossBdtMinor = revBdtRows.reduce((sum, r) => sum + Number(r.gross_minor || 0), 0);
  const refundBdtMinor = Number(revenueData?.refund_total_minor || 0);
  const netCashBdtMinor = grossBdtMinor - refundBdtMinor;

  // Refunds & settlements aligned to buckets
  const refundMap = useMemo(() => {
    const m = new Map();
    (revenueData?.refund_series || []).forEach((r) => m.set(r.bucket, Number(r.refund_minor || 0) / 100));
    return m;
  }, [revenueData]);
  const settleMap = useMemo(() => {
    const m = new Map();
    (revenueData?.settlement_series || []).forEach((r) => m.set(r.bucket, Number(r.net_minor || 0) / 100));
    return m;
  }, [revenueData]);
  const cashflowBuckets = useMemo(
    () => [...new Set([...revBuckets, ...refundMap.keys(), ...settleMap.keys()])].sort(),
    [revBuckets, refundMap, settleMap],
  );

  // Content daily trends (accept both total_watch_seconds and normalized watch_seconds alias)
  const contentDaily = useMemo(() => contentData?.daily_trend || [], [contentData]);
  const totalViews = contentDaily.reduce((s, r) => s + Number(r.qualified_views || 0), 0);
  const totalWatchHours =
    Math.round(
      (contentDaily.reduce((s, r) => s + Number(r.total_watch_seconds ?? r.watch_seconds ?? 0), 0) / 3600) * 100,
    ) / 100;

  // Top content leaderboard
  const topTitles = useMemo(() => (contentData?.leaderboard || []).slice(0, 8), [contentData]);

  // Audience & devices
  const dauRows = useMemo(() => audienceData?.daily_active || [], [audienceData]);
  const devices = useMemo(() => audienceData?.devices || [], [audienceData]);

  // Subscriber daily growth
  const subGrowth = useMemo(() => subscriberData?.daily_growth || [], [subscriberData]);

  // Streaming & ops (prefer deduplicated server concurrency count)
  const activeSessions = streamingData?.active_sessions || [];
  const concurrentViewers =
    streamingData?.total_concurrent_viewers !== null && streamingData?.total_concurrent_viewers !== undefined
      ? Number(streamingData.total_concurrent_viewers)
      : activeSessions.reduce((s, r) => s + Number(r.viewers || 0), 0);
  const qoeEvents = streamingData?.qoe_events || [];
  const mediaJobs = streamingData?.media_jobs || [];

  // Operating expenses & Recognized Revenue from authoritative finance sources
  const paidExpensesMinor =
    revenueData?.paid_expenses_minor !== null && revenueData?.paid_expenses_minor !== undefined
      ? Number(revenueData.paid_expenses_minor)
      : (revenueData?.expense_by_category || []).reduce((s, r) => s + Number(r.amount_minor || 0), 0);
  const recognizedRevMinor = revenueData?.recognized_revenue_minor;
  const contributionProfitMinor =
    revenueData && recognizedRevMinor !== null && recognizedRevMinor !== undefined
      ? Number(recognizedRevMinor) - paidExpensesMinor
      : revenueData
        ? netCashBdtMinor - paidExpensesMinor
        : null;
  const adRevenueComposition = useMemo(() => {
    const ad = revenueData?.ad_revenue || execData?.advertising_revenue;
    if (!ad) return [];
    return [
      { label: 'Paid Ad Invoices', amount: Number(ad.paid_minor ?? revenueData?.ad_paid_revenue_minor ?? 0) / 100 },
      { label: 'Unpaid / Issued Invoices', amount: Math.max(0, Number(ad.billed_minor ?? 0) - Number(ad.paid_minor ?? 0)) / 100 },
    ].filter((r) => r.amount > 0);
  }, [revenueData, execData]);

  return (
    <DashboardContent maxWidth="xl">
      <Stack spacing={3}>
        <Stack direction={{ xs: 'column', md: 'row' }} justifyContent="space-between" alignItems={{ md: 'center' }} spacing={2}>
          <Box>
            <Stack direction="row" spacing={1} alignItems="center">
              <Typography variant="h4">Executive Command Center</Typography>
              <Chip size="small" color="primary" variant="soft" label="Asia/Dhaka · BDT" />
              {refreshedAt && <Chip size="small" variant="outlined" label={`Updated ${refreshedAt}`} />}
            </Stack>
            <Typography variant="body2" color="text.secondary">
              Unified financial, subscription, content, audience, and streaming operations intelligence.
            </Typography>
          </Box>
          <Stack direction="row" spacing={1} flexWrap="wrap">
            <Button component={Link} href="/dashboard/analytics/executive" size="small" variant="outlined">
              Executive BI
            </Button>
            <Button component={Link} href="/dashboard/analytics/content" size="small" variant="outlined">
              Content BI
            </Button>
            <Button component={Link} href="/dashboard/analytics/revenue" size="small" variant="outlined">
              Revenue BI
            </Button>
            <Button component={Link} href="/dashboard/analytics/custom-dashboards" size="small" variant="contained">
              Custom Dashboards
            </Button>
          </Stack>
        </Stack>

        <AnalyticsDateFilterBar from={from} to={to} onFromChange={setFrom} onToChange={setTo} onRefresh={loadAll}>
          <PresetWindowSelect onSelect={(f, t) => { setFrom(f); setTo(t); }} />
          <TextField
            select
            size="small"
            label="Granularity"
            value={granularity}
            onChange={(e) => setGranularity(e.target.value)}
            sx={{ minWidth: { xs: '100%', sm: 135 } }}
          >
            <MenuItem value="daily">Daily</MenuItem>
            <MenuItem value="weekly">Weekly</MenuItem>
            <MenuItem value="monthly">Monthly</MenuItem>
          </TextField>
        </AnalyticsDateFilterBar>

        {error && <Alert severity="error">{error}</Alert>}

        {/* Financial & Subscriber KPIs */}
        <Grid container spacing={2}>
          <Grid xs={12} sm={6} md={3} sx={{ display: 'flex' }}>
            <AnalyticsKpiCard
              title="Gross Collections (BDT)"
              value={revenueData ? formatBdtMinor(grossBdtMinor) : canRevenue ? 'Unavailable' : 'No Permission'}
              deltaPct={revenueData?.previous_period?.gross_growth_pct ?? revenueData?.previous_period?.growth_pct}
              sparkline={revBuckets.map((b) => sumRevBucket(b))}
              subtitle="Fulfilled SSLCOMMERZ payments"
              loading={loading}
              color="success"
            />
          </Grid>
          <Grid xs={12} sm={6} md={3} sx={{ display: 'flex' }}>
            <AnalyticsKpiCard
              title="Net Cash Collected (BDT)"
              value={revenueData ? formatBdtMinor(netCashBdtMinor) : 'Unavailable'}
              deltaPct={revenueData?.previous_period?.net_growth_pct}
              sparkline={cashflowBuckets.map((b) => Math.max(0, sumRevBucket(b) - (refundMap.get(b) || 0)))}
              subtitle={`Refunds: ${revenueData ? formatBdtMinor(refundBdtMinor) : '—'}`}
              loading={loading}
              color="primary"
            />
          </Grid>
          <Grid xs={12} sm={6} md={3} sx={{ display: 'flex' }}>
            <AnalyticsKpiCard
              title="Settled Net (SSLCOMMERZ)"
              value={revenueData ? formatBdtMinor(revenueData.settled_net_minor) : 'Unavailable'}
              sparkline={cashflowBuckets.map((b) => settleMap.get(b) || 0)}
              subtitle={`Gateway fees: ${revenueData ? formatBdtMinor(revenueData.gateway_fees_minor) : '—'}`}
              loading={loading}
              color="info"
            />
          </Grid>
          <Grid xs={12} sm={6} md={3} sx={{ display: 'flex' }}>
            <AnalyticsKpiCard
              title="Recognized Rev / Contribution"
              value={
                recognizedRevMinor !== null && recognizedRevMinor !== undefined
                  ? formatBdtMinor(recognizedRevMinor)
                  : contributionProfitMinor !== null
                    ? formatBdtMinor(contributionProfitMinor)
                    : 'Unavailable'
              }
              subtitle={`Paid expenses: ${revenueData ? formatBdtMinor(paidExpensesMinor) : '—'} · Ad rev: ${revenueData ? formatBdtMinor(revenueData.ad_paid_revenue_minor ?? execData?.advertising_revenue?.paid_minor ?? 0) : '—'}`}
              loading={loading}
              color="warning"
            />
          </Grid>

          <Grid xs={12} sm={6} md={3} sx={{ display: 'flex' }}>
            <AnalyticsKpiCard
              title="Active Paid Subscribers"
              value={subscriberData?.summary?.active_paid_unique_users ?? coreData?.subscribers ?? 0}
              sparkline={subGrowth.map((r) => Number(r.paid_starts || 0))}
              subtitle={`Complimentary: ${subscriberData?.summary?.active_complimentary_users ?? 0} · Trials: ${subscriberData?.summary?.active_trial_users ?? coreData?.trialSubscribers ?? 0}`}
              loading={loading}
            />
          </Grid>
          <Grid xs={12} sm={6} md={3} sx={{ display: 'flex' }}>
            <AnalyticsKpiCard
              title="Renewal / Churn Rate"
              value={
                subscriberData?.summary?.renewal_rate_pct !== null && subscriberData?.summary?.renewal_rate_pct !== undefined
                  ? `${subscriberData.summary.renewal_rate_pct}% / ${subscriberData.summary.churn_rate_pct ?? 0}%`
                  : 'Unavailable'
              }
              subtitle={`Eligible expiries: ${subscriberData?.summary?.eligible_expiries ?? 0}`}
              loading={loading}
              color="secondary"
            />
          </Grid>
          <Grid xs={12} sm={6} md={3} sx={{ display: 'flex' }}>
            <AnalyticsKpiCard
              title="Qualified Views / Watch Hours"
              value={contentData ? `${totalViews.toLocaleString()} / ${totalWatchHours.toLocaleString()}h` : 'Unavailable'}
              sparkline={contentDaily.map((r) => Number(r.qualified_views || 0))}
              subtitle={`Unique viewers: ${contentData?.window_unique_viewers ?? 0}`}
              loading={loading}
              color="info"
            />
          </Grid>
          <Grid xs={12} sm={6} md={3} sx={{ display: 'flex' }}>
            <AnalyticsKpiCard
              title="Concurrent Viewers & Ops"
              value={streamingData ? `${concurrentViewers} live` : 'Unavailable'}
              subtitle={`Open alerts: ${streamingData?.infrastructure?.open_alerts ?? 0} · Incidents: ${streamingData?.infrastructure?.open_incidents ?? 0}`}
              loading={loading}
              color="error"
            />
          </Grid>
        </Grid>

        {/* Catalog footprint strip */}
        {coreData && (
          <Card variant="outlined">
            <CardContent sx={{ py: 1.5, '&:last-child': { pb: 1.5 } }}>
              <Stack direction="row" spacing={3} flexWrap="wrap" alignItems="center">
                <Typography variant="subtitle2" color="text.secondary">Catalog & Registered Base:</Typography>
                <Typography variant="body2"><strong>{Number(coreData.viewers || 0).toLocaleString()}</strong> Registered Viewers</Typography>
                <Typography variant="body2"><strong>{Number(coreData.movies || 0).toLocaleString()}</strong> Published Movies</Typography>
                <Typography variant="body2"><strong>{Number(coreData.series || 0).toLocaleString()}</strong> TV Series</Typography>
                <Typography variant="body2"><strong>{Number(coreData.videos || 0).toLocaleString()}</strong> Videos</Typography>
                <Typography variant="body2"><strong>{Number(coreData.liveChannels || 0).toLocaleString()}</strong> Live TV Channels</Typography>
              </Stack>
            </CardContent>
          </Card>
        )}

        {/* Row 1: Revenue & Cashflow Charts */}
        <Grid container spacing={3}>
          <Grid xs={12} lg={7}>
            <AnalyticsSeriesChart
              title="Revenue by Purchase Type (BDT)"
              subheader="Subscription vs Pay-Per-View collections in Asia/Dhaka"
              type="bar"
              stacked
              allowTypeSwitch
              loading={loading}
              categories={revBuckets}
              valueFormatter={(v) => `BDT ${Number(v).toLocaleString('en-BD')}`}
              series={[
                { name: 'Subscription (BDT)', data: revBuckets.map((b) => sumRevBucket(b, 'subscription')) },
                { name: 'Pay-Per-View (BDT)', data: revBuckets.map((b) => sumRevBucket(b, 'ppv')) },
              ]}
            />
          </Grid>
          <Grid xs={12} lg={5}>
            <AnalyticsSeriesChart
              title="Collections vs Refunds vs Settled Net (BDT)"
              subheader="Cash-flow reconciliation over selected window"
              type="line"
              allowTypeSwitch
              loading={loading}
              categories={cashflowBuckets}
              valueFormatter={(v) => `BDT ${Number(v).toLocaleString('en-BD')}`}
              series={[
                { name: 'Gross Collected', data: cashflowBuckets.map((b) => sumRevBucket(b)) },
                { name: 'Executed Refunds', data: cashflowBuckets.map((b) => refundMap.get(b) || 0) },
                { name: 'Settled Net', data: cashflowBuckets.map((b) => settleMap.get(b) || 0) },
              ]}
            />
          </Grid>
        </Grid>

        {/* Row 2: Watch Engagement & Audience */}
        <Grid container spacing={3}>
          <Grid xs={12} lg={7}>
            <AnalyticsSeriesChart
              title="Daily Qualified Views & Watch Hours"
              subheader="Deduplicated qualified sessions & elapsed watch time"
              type="area"
              allowTypeSwitch
              loading={loading}
              categories={contentDaily.map((r) => r.metric_date)}
              series={[
                { name: 'Qualified Views', data: contentDaily.map((r) => Number(r.qualified_views || 0)) },
                { name: 'Watch Hours', data: contentDaily.map((r) => Math.round((Number(r.total_watch_seconds ?? r.watch_seconds ?? 0) / 3600) * 100) / 100) },
              ]}
            />
          </Grid>
          <Grid xs={12} lg={5}>
            <AnalyticsSeriesChart
              title="Daily Active Viewers (DAU)"
              subheader="Total distinct viewers vs authenticated viewers"
              type="line"
              allowTypeSwitch
              loading={loading}
              categories={dauRows.map((d) => d.metric_date)}
              series={[
                { name: 'Total Viewers', data: dauRows.map((d) => Number(d.dau || 0)) },
                { name: 'Authenticated', data: dauRows.map((d) => Number(d.authenticated_dau || 0)) },
              ]}
            />
          </Grid>
        </Grid>

        {/* Row 3: Subscriber Starts & Device Distribution */}
        <Grid container spacing={3}>
          <Grid xs={12} lg={7}>
            <AnalyticsSeriesChart
              title="Daily Subscription Starts (Paid vs Complimentary vs Trial)"
              subheader="Authoritative prepaid & governed entitlement starts"
              type="bar"
              stacked
              allowTypeSwitch
              loading={loading}
              categories={subGrowth.map((r) => r.metric_date)}
              series={[
                { name: 'Paid Starts', data: subGrowth.map((r) => Number(r.paid_starts || 0)) },
                { name: 'Governed Complimentary', data: subGrowth.map((r) => Number(r.governed_starts || 0)) },
                { name: 'Trial Starts', data: subGrowth.map((r) => Number(r.trial_starts || 0)) },
              ]}
            />
          </Grid>
          <Grid xs={12} lg={5}>
            <AnalyticsSeriesChart
              title="Viewer Device Class Distribution"
              subheader="Distinct viewers across web, mobile & TV"
              type="donut"
              loading={loading}
              categories={devices.map((d) => d.device_class)}
              series={devices.map((d) => Number(d.viewers || 0))}
            />
          </Grid>
        </Grid>

        {/* Row 4: Top Content & Streaming/Media Health */}
        <Grid container spacing={3}>
          <Grid xs={12} lg={6}>
            <AnalyticsSeriesChart
              title="Top Performing Content (Qualified Views)"
              subheader="Movies & episodes ranked by qualified views"
              type="bar"
              horizontal
              loading={loading}
              categories={topTitles.map((t) => `${t.title || `${t.content_type} #${t.content_id}`}`)}
              series={[{ name: 'Qualified Views', data: topTitles.map((t) => Number(t.qualified_views || 0)) }]}
            />
          </Grid>
          <Grid xs={12} lg={3}>
            <AnalyticsSeriesChart
              title="Playback QoE Diagnostics"
              subheader="Last 7 days"
              type="bar"
              horizontal
              loading={loading}
              categories={qoeEvents.map((q) => q.event_code)}
              series={[{ name: 'Events', data: qoeEvents.map((q) => Number(q.total || 0)) }]}
            />
          </Grid>
          <Grid xs={12} lg={3}>
            <AnalyticsSeriesChart
              title="Media Worker & Ads"
              subheader="Jobs status & ad revenue composition"
              type="donut"
              loading={loading}
              categories={mediaJobs.length > 0 ? mediaJobs.map((m) => m.status) : adRevenueComposition.map((a) => a.label)}
              series={mediaJobs.length > 0 ? mediaJobs.map((m) => Number(m.total || 0)) : adRevenueComposition.map((a) => a.amount)}
            />
          </Grid>
        </Grid>
      </Stack>
    </DashboardContent>
  );
}
