'use client';

import Link from 'next/link';
import { useCallback, useEffect } from 'react';
import { Alert, Box, Button, Card, CardContent, Collapse, Stack, Typography } from '@mui/material';
import Grid from '@mui/material/Unstable_Grid2';
import { Iconify } from 'src/components/iconify';
import { ActionButton } from 'src/components/status';
import { SectionSnapshotSkeleton } from 'src/components/skeletons';
import { useAppDispatch, useAppSelector } from 'src/store/hooks';
import {
  fetchDomainSummary,
  selectDomainSummary,
  selectDomainSummaryOpen,
  setDomainSummaryOpen,
} from 'src/store/slices/analyticsSlice';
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

function inferKpiColor(kpi, index) {
  const label = String(kpi?.label || '').toLowerCase();
  if (label.includes('pending') || label.includes('expir') || label.includes('review') || label.includes('queue')) return 'warning';
  if (label.includes('fail') || label.includes('error') || label.includes('refund') || label.includes('dispute') || label.includes('churn') || label.includes('alert') || label.includes('incident')) return 'error';
  if (label.includes('revenue') || label.includes('paid') || label.includes('settled') || label.includes('approved') || label.includes('active') || label.includes('profit')) return 'success';
  if (label.includes('view') || label.includes('watch') || label.includes('stream') || label.includes('audience') || label.includes('user')) return 'info';
  const cycle = ['primary', 'info', 'warning', 'success'];
  return cycle[index % cycle.length];
}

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
  const dispatch = useAppDispatch();
  const open = useAppSelector(selectDomainSummaryOpen(domain, defaultOpen));
  const summaryState = useAppSelector(selectDomainSummary(domain));
  const data = summaryState?.data || null;
  const loading = Boolean(summaryState?.loading);
  const error = summaryState?.error || '';

  const handleToggleOpen = useCallback(() => {
    dispatch(setDomainSummaryOpen({ domain, open: !open }));
  }, [dispatch, domain, open]);

  const fetchSummary = useCallback(
    (force = false) => {
      if (!meta) return;
      dispatch(
        fetchDomainSummary({
          domain,
          params: { from: getDhakaDate(-29), to: getDhakaDate(0) },
          force,
        })
      );
    },
    [dispatch, domain, meta]
  );

  useEffect(() => {
    if (!meta || !open) return;
    fetchSummary(false);
  }, [meta, open, fetchSummary]);

  if (!meta) return null;

  const kpis = Array.isArray(data?.kpis) ? data.kpis : [];
  const charts = Array.isArray(data?.charts) ? data.charts : [];

  return (
    <Card variant="outlined" sx={{ mb: 2 }}>
      <CardContent sx={{ p: { xs: 1.5, sm: 2 }, '&:last-child': { pb: { xs: 1.5, sm: 2 } } }}>
        <Stack direction={{ xs: 'column', sm: 'row' }} justifyContent="space-between" alignItems={{ xs: 'stretch', sm: 'center' }} spacing={1.25} sx={{ mb: open ? 2 : 0 }}>
          <Box sx={{ minWidth: 0 }}>
            <Typography variant="subtitle1" sx={{ lineHeight: 1.3 }}>{meta.title}</Typography>
            <Typography variant="caption" color="text.secondary">
              Asia/Dhaka · Live database telemetry
            </Typography>
          </Box>
          <Stack direction="row" useFlexGap flexWrap="wrap" spacing={1} sx={{ '& .MuiButton-root': { flex: { xs: '1 1 130px', sm: 'initial' }, whiteSpace: 'nowrap' } }}>
            <Button
              size="small"
              variant="outlined"
              color="inherit"
              component={Link}
              href={meta.href}
              endIcon={<Iconify icon="solar:arrow-right-up-linear" width={15} sx={{ color: 'text.secondary' }} />}
            >
              Open Full BI
            </Button>
            <Button
              size="small"
              variant={open ? 'outlined' : 'contained'}
              color="inherit"
              onClick={handleToggleOpen}
              startIcon={
                <Iconify
                  icon={open ? 'solar:alt-arrow-up-linear' : 'solar:graph-up-linear'}
                  width={15}
                />
              }
            >
              {open ? 'Hide Graphs' : 'Show Graphs'}
            </Button>
          </Stack>
        </Stack>

        <Collapse in={open}>
          {error ? (
            <Alert
              severity="info"
              action={
                <ActionButton action="retry" onClick={() => fetchSummary(true)}>
                  Retry
                </ActionButton>
              }
            >
              {error}
            </Alert>
          ) : loading && !data ? (
            <SectionSnapshotSkeleton kpis={4} charts={2} chartHeight={220} />
          ) : (
            <Stack spacing={2}>
              {kpis.length > 0 && (
                <Grid container spacing={2}>
                  {kpis.map((kpi, idx) => (
                    <Grid key={kpi.label} xs={6} sm={6} md={3} sx={{ display: 'flex', minWidth: 0 }}>
                      <AnalyticsKpiCard
                        title={kpi.label}
                        value={formatKpiValue(kpi)}
                        color={inferKpiColor(kpi, idx)}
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
                            ? (v) => `৳${Number(v).toLocaleString('en-BD')}`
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
