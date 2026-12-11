'use client';

import Link from 'next/link';
import { useCallback, useEffect, useState } from 'react';
import { Alert, Box, Button, Card, CardContent, Collapse, Stack, Typography } from '@mui/material';
import Grid from '@mui/material/Unstable_Grid2';
import { analyticsHubApi } from '../analyticsHub.api';
import { AnalyticsKpiCard, AnalyticsSeriesChart, formatBdtMinor, getDhakaDate } from './AnalyticsWidgets';

const DOMAIN_META = {
  catalog: { title: 'Catalog Performance Snapshot (30d)', href: '/dashboard/analytics/content' },
  media: { title: 'Media Processing & Streaming Health (30d)', href: '/dashboard/analytics/streaming' },
  livetv: { title: 'Live TV & Concurrent Streaming (30d)', href: '/dashboard/analytics/streaming' },
  customers: { title: 'Audience Activity Snapshot (30d)', href: '/dashboard/analytics/audience' },
  subscriptions: { title: 'Subscription Lifecycle Snapshot (30d)', href: '/dashboard/analytics/subscribers' },
  ppv: { title: 'PPV & Rental Revenue Snapshot (30d)', href: '/dashboard/analytics/revenue' },
  finance: { title: 'Financial Collections & Settlements (30d)', href: '/dashboard/analytics/revenue' },
  accounting: { title: 'General Ledger & Periods Snapshot (30d)', href: '/dashboard/analytics/revenue' },
  expenses: { title: 'Expense Claims & Budgets Snapshot (30d)', href: '/dashboard/analytics/revenue' },
  royalties: { title: 'Royalties & Licensor Snapshot (30d)', href: '/dashboard/analytics/commercial' },
  advertising: { title: 'Advertising & Delivery Snapshot (30d)', href: '/dashboard/analytics/commercial' },
  acquisition: { title: 'Acquisition & Rights Snapshot (30d)', href: '/dashboard/analytics/commercial' },
  marketing: { title: 'Marketing & Coupon Performance (30d)', href: '/dashboard/analytics/audience' },
  support: { title: 'Customer Support & SLA Snapshot (30d)', href: '/dashboard/analytics/alerts' },
  security: { title: 'Security & Governance Snapshot (30d)', href: '/dashboard/analytics/alerts' },
  approvals: { title: 'Pending Approvals & SLA Snapshot (30d)', href: '/dashboard/analytics/executive' },
  tasks: { title: 'Operational Tasks & Queue Snapshot (30d)', href: '/dashboard/analytics/streaming' },
  partners: { title: 'Commercial Partners Snapshot (30d)', href: '/dashboard/analytics/commercial' },
  operations: { title: 'Operations & Streaming QoE (30d)', href: '/dashboard/analytics/streaming' },
};

function formatKpiValue(kpi) {
  if (kpi.value_minor !== undefined && kpi.value_minor !== null) {
    if (!kpi.currency || kpi.currency === 'BDT') {
      return formatBdtMinor(kpi.value_minor);
    }
    return `${kpi.currency} ${(Number(kpi.value_minor) / 100).toLocaleString('en-BD', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;
  }
  return kpi.value ?? 'Unavailable';
}

export function SectionAnalyticsSummary({ domain, defaultOpen = true }) {
  const meta = DOMAIN_META[domain];
  const [open, setOpen] = useState(defaultOpen);
  const [data, setData] = useState(null);
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState('');

  const fetchSummary = useCallback(() => {
    if (!meta) return;
    setLoading(true);
    setError('');
    analyticsHubApi
      .domainSummary(domain, { from: getDhakaDate(-29), to: getDhakaDate(0) })
      .then((res) => setData(res))
      .catch((err) => {
        const status = err?.response?.status;
        if (status === 403) {
          setError('You do not have permission to view this domain analytics snapshot.');
        } else {
          setError(err?.response?.data?.message || err?.message || 'Analytics unavailable.');
        }
      })
      .finally(() => setLoading(false));
  }, [domain, meta]);

  useEffect(() => {
    if (!meta || !open || data) return undefined;
    const id = setTimeout(() => {
      fetchSummary();
    }, 0);
    return () => clearTimeout(id);
  }, [meta, open, data, fetchSummary]);

  if (!meta) return null;

  const kpis = Array.isArray(data?.kpis) ? data.kpis : [];
  const charts = Array.isArray(data?.charts) ? data.charts : [];

  return (
    <Card variant="outlined" sx={{ mb: 2 }}>
      <CardContent sx={{ py: 2, '&:last-child': { pb: 2 } }}>
        <Stack direction="row" justifyContent="space-between" alignItems="center" sx={{ mb: open ? 2 : 0 }}>
          <Box>
            <Typography variant="subtitle1">{meta.title}</Typography>
            <Typography variant="caption" color="text.secondary">
              Asia/Dhaka · Live database telemetry
            </Typography>
          </Box>
          <Stack direction="row" spacing={1}>
            <Button size="small" variant="text" component={Link} href={meta.href}>
              Open Full BI
            </Button>
            <Button size="small" variant="outlined" onClick={() => setOpen((v) => !v)}>
              {open ? 'Hide Graphs' : 'Show Graphs'}
            </Button>
          </Stack>
        </Stack>

        <Collapse in={open}>
          {error ? (
            <Alert
              severity="info"
              action={
                <Button color="inherit" size="small" onClick={fetchSummary}>
                  Retry
                </Button>
              }
            >
              {error}
            </Alert>
          ) : (
            <Stack spacing={2}>
              {kpis.length > 0 && (
                <Grid container spacing={1.5}>
                  {kpis.map((kpi) => (
                    <Grid key={kpi.label} xs={12} sm={6} md={3} sx={{ display: 'flex' }}>
                      <AnalyticsKpiCard
                        title={kpi.label}
                        value={formatKpiValue(kpi)}
                        loading={loading}
                      />
                    </Grid>
                  ))}
                </Grid>
              )}
              {charts.length > 0 && (
                <Grid container spacing={2}>
                  {charts.map((chart, idx) => (
                    <Grid key={`${chart.title}-${idx}`} xs={12} md={charts.length === 1 ? 12 : 6}>
                      <AnalyticsSeriesChart
                        title={chart.title}
                        type={chart.type || 'bar'}
                        stacked={Boolean(chart.stacked)}
                        horizontal={Boolean(chart.horizontal)}
                        height={220}
                        loading={loading}
                        categories={chart.categories || []}
                        series={chart.series || []}
                        valueFormatter={
                          chart.currency === 'BDT'
                            ? (v) => `BDT ${Number(v).toLocaleString('en-BD')}`
                            : undefined
                        }
                      />
                    </Grid>
                  ))}
                </Grid>
              )}
            </Stack>
          )}
        </Collapse>
      </CardContent>
    </Card>
  );
}
