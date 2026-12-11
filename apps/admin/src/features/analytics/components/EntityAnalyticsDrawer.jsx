'use client';

import { useCallback, useEffect, useState } from 'react';
import {
  Alert,
  Box,
  Chip,
  Drawer,
  IconButton,
  Stack,
  Typography,
} from '@mui/material';
import Grid from '@mui/material/Unstable_Grid2';
import { Iconify } from 'src/components/iconify';
import { Scrollbar } from 'src/components/scrollbar';
import { analyticsHubApi } from '../analyticsHub.api';
import {
  AnalyticsDateFilterBar,
  AnalyticsKpiCard,
  AnalyticsSeriesChart,
  formatBdtMinor,
  getDhakaDate,
  PresetWindowSelect,
} from './AnalyticsWidgets';

const SCOPE_LABELS = {
  selected_period: 'Selected window',
  lifetime: 'Lifetime',
  current_snapshot: 'Current snapshot',
};

function formatEntityKpi(kpi) {
  if (kpi.status === 'restricted') {
    return 'Restricted';
  }
  if (kpi.status === 'unavailable') {
    return 'Unavailable';
  }
  if (kpi.value_minor !== undefined && kpi.value_minor !== null) {
    if (!kpi.currency || kpi.currency === 'BDT') {
      return formatBdtMinor(kpi.value_minor);
    }
    return `${kpi.currency} ${(Number(kpi.value_minor) / 100).toLocaleString('en-BD', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;
  }
  return kpi.value ?? 'Unavailable';
}

export function EntityAnalyticsDrawer({
  open,
  onClose,
  entityType,
  entityId,
  title,
}) {
  const [from, setFrom] = useState(() => getDhakaDate(-29));
  const [to, setTo] = useState(() => getDhakaDate(0));
  const [data, setData] = useState(null);
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState('');

  const load = useCallback(() => {
    if (!open || !entityType || !entityId) return;
    setLoading(true);
    setError('');
    analyticsHubApi
      .entityAnalytics(entityType, entityId, { from, to })
      .then((res) => setData(res))
      .catch((err) => {
        const status = err?.response?.status;
        if (status === 403) {
          setError('You do not have permission to view analytics for this item.');
        } else {
          setError(err?.response?.data?.message || err?.message || 'Unable to load entity analytics.');
        }
      })
      .finally(() => setLoading(false));
  }, [open, entityType, entityId, from, to]);

  useEffect(() => {
    if (!open || !entityType || !entityId) return undefined;
    const id = setTimeout(() => {
      load();
    }, 0);
    return () => clearTimeout(id);
  }, [open, entityType, entityId, load]);

  const kpis = Array.isArray(data?.kpis) ? data.kpis : [];
  const charts = Array.isArray(data?.charts) ? data.charts : [];

  return (
    <Drawer
      anchor="right"
      open={Boolean(open)}
      onClose={onClose}
      PaperProps={{ sx: { width: { xs: '100%', md: 820 } } }}
    >
      <Box sx={{ p: 2.5, borderBottom: (theme) => `1px solid ${theme.palette.divider}` }}>
        <Stack direction="row" justifyContent="space-between" alignItems="center" spacing={2}>
          <Box>
            <Stack direction="row" spacing={1} alignItems="center">
              <Typography variant="h6">{data?.title || title || `${entityType || 'Entity'} Analytics`}</Typography>
              {entityType && <Chip size="small" color="primary" variant="soft" label={entityType} />}
            </Stack>
            <Typography variant="caption" color="text.secondary">
              ID: {entityId} · Asia/Dhaka window ({from} to {to})
            </Typography>
          </Box>
          <IconButton aria-label="Close entity analytics drawer" onClick={onClose}>
            <Iconify icon="mingcute:close-line" width={20} />
          </IconButton>
        </Stack>
      </Box>

      <Scrollbar sx={{ p: 2.5 }}>
        <Stack spacing={2.5}>
          <AnalyticsDateFilterBar from={from} to={to} onFromChange={setFrom} onToChange={setTo} onRefresh={load}>
            <PresetWindowSelect onSelect={(f, t) => { setFrom(f); setTo(t); }} />
          </AnalyticsDateFilterBar>

          {error && <Alert severity="error">{error}</Alert>}

          {kpis.length > 0 && (
            <Grid container spacing={2}>
              {kpis.map((kpi) => (
                <Grid key={kpi.label} xs={12} sm={6} md={3} sx={{ display: 'flex' }}>
                  <AnalyticsKpiCard
                    title={kpi.label}
                    value={formatEntityKpi(kpi)}
                    subtitle={SCOPE_LABELS[kpi.period_scope] || undefined}
                    color={kpi.status === 'restricted' || kpi.status === 'unavailable' ? 'warning' : 'primary'}
                    loading={loading}
                  />
                </Grid>
              ))}
            </Grid>
          )}

          {charts.map((chart, idx) => (
            <AnalyticsSeriesChart
              key={`${chart.title}-${idx}`}
              title={chart.title}
              type={chart.type || 'area'}
              stacked={Boolean(chart.stacked)}
              horizontal={Boolean(chart.horizontal)}
              height={260}
              loading={loading}
              categories={chart.categories || []}
              series={chart.series || []}
              valueFormatter={
                chart.currency === 'BDT'
                  ? (v) => `BDT ${Number(v).toLocaleString('en-BD')}`
                  : undefined
              }
            />
          ))}

          {!loading && !error && kpis.length === 0 && charts.length === 0 && (
            <Alert severity="info">No telemetry or commercial analytics recorded for this entity in the selected window.</Alert>
          )}
        </Stack>
      </Scrollbar>
    </Drawer>
  );
}
