'use client';

import Link from 'next/link';
import { useEffect, useState } from 'react';
import { Alert, Box, Button, Collapse, Stack, Typography } from '@mui/material';
import Grid from '@mui/material/Unstable_Grid2';
import { analyticsHubApi } from '../analyticsHub.api';
import { AnalyticsSeriesChart } from './AnalyticsWidgets';

function getWindow() {
  const now = new Date();
  const dhakaNow = new Date(now.toLocaleString('en-US', { timeZone: 'Asia/Dhaka' }));
  const fmt = (d) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
  const to = fmt(dhakaNow);
  const from = fmt(new Date(dhakaNow.getTime() - 29 * 86400000));
  return { from, to };
}

const DOMAIN_CONFIG = {
  catalog: { title: 'Catalog Performance Snapshot (30d)', href: '/dashboard/analytics/content', loader: (w) => analyticsHubApi.content(w) },
  media: { title: 'Media Processing & Streaming Health (7d)', href: '/dashboard/analytics/streaming', loader: () => analyticsHubApi.streaming({ hours: 168 }) },
  livetv: { title: 'Live TV & Concurrent Streaming (7d)', href: '/dashboard/analytics/streaming', loader: () => analyticsHubApi.streaming({ hours: 168 }) },
  customers: { title: 'Audience Activity Snapshot (30d)', href: '/dashboard/analytics/audience', loader: (w) => analyticsHubApi.audience(w) },
  subscriptions: { title: 'Subscription Lifecycle Snapshot (30d)', href: '/dashboard/analytics/subscribers', loader: (w) => analyticsHubApi.subscribers(w) },
  ppv: { title: 'PPV & Revenue Snapshot (30d)', href: '/dashboard/analytics/revenue', loader: (w) => analyticsHubApi.revenue({ ...w, granularity: 'daily' }) },
  finance: { title: 'Financial Collections & Settlements (30d)', href: '/dashboard/analytics/revenue', loader: (w) => analyticsHubApi.revenue({ ...w, granularity: 'daily' }) },
  expenses: { title: 'Expense & Cashflow Snapshot (30d)', href: '/dashboard/analytics/revenue', loader: (w) => analyticsHubApi.revenue({ ...w, granularity: 'daily' }) },
  royalties: { title: 'Royalties & Commercial Snapshot (30d)', href: '/dashboard/analytics/commercial', loader: (w) => analyticsHubApi.commercial(w) },
  advertising: { title: 'Advertising & Delivery Snapshot (30d)', href: '/dashboard/analytics/commercial', loader: (w) => analyticsHubApi.commercial(w) },
  acquisition: { title: 'Acquisition & Rights Snapshot (30d)', href: '/dashboard/analytics/commercial', loader: (w) => analyticsHubApi.commercial(w) },
  operations: { title: 'Operations & Streaming QoE (7d)', href: '/dashboard/analytics/streaming', loader: () => analyticsHubApi.streaming({ hours: 168 }) },
};

export function SectionAnalyticsSummary({ domain, defaultOpen = true }) {
  const cfg = DOMAIN_CONFIG[domain];
  const [open, setOpen] = useState(defaultOpen);
  const [data, setData] = useState(null);
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState('');

  useEffect(() => {
    if (!cfg || !open || data) return;
    let cancelled = false;
    const id = setTimeout(() => {
      setLoading(true);
      setError('');
      cfg
        .loader(getWindow())
        .then((res) => { if (!cancelled) setData(res); })
        .catch((err) => { if (!cancelled) setError(err?.response?.data?.message || err?.message || 'Analytics unavailable.'); })
        .finally(() => { if (!cancelled) setLoading(false); });
    }, 0);
    return () => {
      cancelled = true;
      clearTimeout(id);
    };
  }, [cfg, open, data]);

  if (!cfg) return null;

  const renderCharts = () => {
    if (error) return <Alert severity="info">{error}</Alert>;

    if (domain === 'catalog') {
      const daily = data?.daily_trend || [];
      const top = (data?.leaderboard || []).slice(0, 6);
      return (
        <Grid container spacing={2}>
          <Grid xs={12} md={6}>
            <AnalyticsSeriesChart title="Daily Qualified Views" type="area" height={220} loading={loading} categories={daily.map((r) => r.metric_date)} series={[{ name: 'Qualified Views', data: daily.map((r) => Number(r.qualified_views || 0)) }]} />
          </Grid>
          <Grid xs={12} md={6}>
            <AnalyticsSeriesChart title="Top Titles by Views" type="bar" horizontal height={220} loading={loading} categories={top.map((t) => t.title || `${t.content_type} #${t.content_id}`)} series={[{ name: 'Views', data: top.map((t) => Number(t.qualified_views || 0)) }]} />
          </Grid>
        </Grid>
      );
    }

    if (domain === 'media' || domain === 'livetv' || domain === 'operations') {
      const jobs = data?.media_jobs || [];
      const qoe = data?.qoe_events || [];
      const liveTv = data?.live_tv_summary || [];
      return (
        <Grid container spacing={2}>
          <Grid xs={12} md={6}>
            <AnalyticsSeriesChart
              title={domain === 'livetv' ? 'Live TV Channel Status' : 'Media Processing Jobs'}
              type="donut"
              height={220}
              loading={loading}
              categories={domain === 'livetv' ? liveTv.map((c) => (Number(c.status) === 1 || c.status === 'active' ? 'Active' : 'Inactive')) : jobs.map((m) => m.status)}
              series={domain === 'livetv' ? liveTv.map((c) => Number(c.total || 0)) : jobs.map((m) => Number(m.total || 0))}
            />
          </Grid>
          <Grid xs={12} md={6}>
            <AnalyticsSeriesChart title="Playback Diagnostic QoE Events" type="bar" horizontal height={220} loading={loading} categories={qoe.map((q) => q.event_code)} series={[{ name: 'Events', data: qoe.map((q) => Number(q.total || 0)) }]} />
          </Grid>
        </Grid>
      );
    }

    if (domain === 'customers') {
      const dau = data?.daily_active || [];
      const devices = data?.devices || [];
      return (
        <Grid container spacing={2}>
          <Grid xs={12} md={7}>
            <AnalyticsSeriesChart title="Daily Active Viewers (DAU)" type="line" height={220} loading={loading} categories={dau.map((d) => d.metric_date)} series={[{ name: 'Total Viewers', data: dau.map((d) => Number(d.dau || 0)) }]} />
          </Grid>
          <Grid xs={12} md={5}>
            <AnalyticsSeriesChart title="Device Distribution" type="donut" height={220} loading={loading} categories={devices.map((d) => d.device_class)} series={devices.map((d) => Number(d.viewers || 0))} />
          </Grid>
        </Grid>
      );
    }

    if (domain === 'subscriptions') {
      const growth = data?.daily_growth || [];
      const plans = data?.plan_distribution || [];
      return (
        <Grid container spacing={2}>
          <Grid xs={12} md={7}>
            <AnalyticsSeriesChart
              title="Daily Subscription Starts"
              type="bar"
              stacked
              height={220}
              loading={loading}
              categories={growth.map((r) => r.metric_date)}
              series={[
                { name: 'Paid', data: growth.map((r) => Number(r.paid_starts || 0)) },
                { name: 'Governed', data: growth.map((r) => Number(r.governed_starts || 0)) },
                { name: 'Trial', data: growth.map((r) => Number(r.trial_starts || 0)) },
              ]}
            />
          </Grid>
          <Grid xs={12} md={5}>
            <AnalyticsSeriesChart title="Active Plan Distribution" type="donut" height={220} loading={loading} categories={plans.map((p) => p.plan_name)} series={plans.map((p) => Number(p.active_count || 0))} />
          </Grid>
        </Grid>
      );
    }

    if (domain === 'ppv' || domain === 'finance' || domain === 'expenses') {
      const bdtRows = (data?.series || []).filter((r) => r.currency === 'BDT');
      const buckets = [...new Set(bdtRows.map((r) => r.bucket))].sort();
      const sumBucket = (b, t) => bdtRows.filter((r) => r.bucket === b && (!t || (t === 'ppv' ? (r.purchase_type === 'ppv' || r.purchase_type === 'pay_per_view') : r.purchase_type === t))).reduce((s, r) => s + Number(r.gross_minor || 0), 0) / 100;
      const expenses = data?.expense_by_category || [];
      return (
        <Grid container spacing={2}>
          <Grid xs={12} md={7}>
            <AnalyticsSeriesChart
              title="BDT Collections by Purchase Type"
              type="bar"
              stacked
              height={220}
              loading={loading}
              categories={buckets}
              valueFormatter={(v) => `BDT ${Number(v).toLocaleString('en-BD')}`}
              series={[
                { name: 'Subscription', data: buckets.map((b) => sumBucket(b, 'subscription')) },
                { name: 'PPV', data: buckets.map((b) => sumBucket(b, 'ppv')) },
              ]}
            />
          </Grid>
          <Grid xs={12} md={5}>
            <AnalyticsSeriesChart
              title="Approved & Paid Expenses (BDT)"
              type="bar"
              horizontal
              height={220}
              loading={loading}
              categories={expenses.map((e) => `${e.category} (${e.status})`)}
              valueFormatter={(v) => `BDT ${Number(v).toLocaleString('en-BD')}`}
              series={[{ name: 'Amount (BDT)', data: expenses.map((e) => Number(e.amount_minor || 0) / 100) }]}
            />
          </Grid>
        </Grid>
      );
    }

    // royalties, advertising, acquisition
    const royaltyTrend = data?.royalty_trend || [];
    const periods = [...new Set(royaltyTrend.map((r) => r.period))].sort();
    const campaigns = (data?.ad_campaigns || []).filter((c) => c.currency === 'BDT');
    const pipeline = data?.acquisition_pipeline || [];
    return (
      <Grid container spacing={2}>
        <Grid xs={12} md={6}>
          <AnalyticsSeriesChart
            title={domain === 'acquisition' ? 'Acquisition Pipeline Stages' : 'Royalty Net Payable by Period (BDT)'}
            type="bar"
            horizontal={domain === 'acquisition'}
            height={220}
            loading={loading}
            categories={domain === 'acquisition' ? pipeline.map((p) => p.stage) : periods}
            valueFormatter={domain === 'acquisition' ? undefined : (v) => `BDT ${Number(v).toLocaleString('en-BD')}`}
            series={[
              {
                name: domain === 'acquisition' ? 'Opportunities' : 'Net Payable (BDT)',
                data: domain === 'acquisition'
                  ? pipeline.map((p) => Number(p.total || 0))
                  : periods.map((p) => royaltyTrend.filter((r) => r.period === p).reduce((s, r) => s + Number(r.net_payable_minor || 0), 0) / 100),
              },
            ]}
          />
        </Grid>
        <Grid xs={12} md={6}>
          <AnalyticsSeriesChart
            title="Ad Campaign Budgets (BDT)"
            type="bar"
            horizontal
            height={220}
            loading={loading}
            categories={campaigns.map((c) => c.name)}
            valueFormatter={(v) => `BDT ${Number(v).toLocaleString('en-BD')}`}
            series={[{ name: 'Total Budget', data: campaigns.map((c) => Number(c.budget_minor || 0) / 100) }]}
          />
        </Grid>
      </Grid>
    );
  };

  return (
    <Box>
      <Stack direction="row" justifyContent="space-between" alignItems="center" sx={{ mb: open ? 1.5 : 0 }}>
        <Typography variant="subtitle1">{cfg.title}</Typography>
        <Stack direction="row" spacing={1}>
          <Button size="small" variant="text" component={Link} href={cfg.href}>
            Open Full BI
          </Button>
          <Button size="small" variant="outlined" onClick={() => setOpen((v) => !v)}>
            {open ? 'Hide Graphs' : 'Show Graphs'}
          </Button>
        </Stack>
      </Stack>
      <Collapse in={open}>{renderCharts()}</Collapse>
    </Box>
  );
}
