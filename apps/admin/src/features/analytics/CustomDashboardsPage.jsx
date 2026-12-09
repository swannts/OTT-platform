'use client';

import { useCallback, useEffect, useState } from 'react';
import {
  Alert,
  Box,
  Button,
  Card,
  CardContent,
  Chip,
  MenuItem,
  Stack,
  TextField,
  Typography,
} from '@mui/material';
import { DashboardContent } from 'src/layouts/dashboard';
import { analyticsHubApi } from './analyticsHub.api';
import {
  AnalyticsDateFilterBar,
  AnalyticsKpiCard,
  AnalyticsSeriesChart,
  formatBdtMinor,
  PresetWindowSelect,
} from './components/AnalyticsWidgets';

export function CustomDashboardsPage() {
  const [from, setFrom] = useState(() => new Date(Date.now() - 29 * 86400000).toISOString().slice(0, 10));
  const [to, setTo] = useState(() => new Date().toISOString().slice(0, 10));
  const [dashboards, setDashboards] = useState([]);
  const [metrics, setMetrics] = useState([]);
  const [liveData, setLiveData] = useState(null);
  const [loading, setLoading] = useState(false);

  const [name, setName] = useState('');
  const [scope, setScope] = useState('personal');
  const [departmentId, setDepartmentId] = useState('');
  const [metricKey, setMetricKey] = useState('qualified_view');
  const [chartType, setChartType] = useState('area');
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');

  const load = useCallback(async () => {
    setLoading(true);
    setError('');
    try {
      const [d, m, content, revenue, subscribers, streaming] = await Promise.all([
        analyticsHubApi.dashboards(),
        analyticsHubApi.metricDefinitions(),
        analyticsHubApi.content({ from, to }).catch(() => null),
        analyticsHubApi.revenue({ from, to, granularity: 'daily' }).catch(() => null),
        analyticsHubApi.subscribers({ from, to }).catch(() => null),
        analyticsHubApi.streaming({ hours: 24 }).catch(() => null),
      ]);
      setDashboards(d || []);
      setMetrics(m || []);
      setLiveData({ content, revenue, subscribers, streaming });
    } catch (err) {
      setError(err?.response?.data?.message || err?.message || 'Unable to load custom dashboards.');
    } finally {
      setLoading(false);
    }
  }, [from, to]);

  useEffect(() => {
    const id = setTimeout(() => { load(); }, 0);
    return () => clearTimeout(id);
  }, [load]);

  const handleCreate = async (e) => {
    e.preventDefault();
    if (name.trim().length < 2) return;
    setError('');
    try {
      await analyticsHubApi.storeDashboard({
        name: name.trim(),
        scope,
        department_id: scope === 'department' ? departmentId.trim() : undefined,
        widgets: [{ metric_key: metricKey, chart_type: chartType, size: 'md' }],
      });
      setName('');
      setNotice('Custom dashboard saved.');
      await load();
    } catch (err) {
      setError(err?.response?.data?.message || err?.message || 'Unable to save dashboard.');
    }
  };

  const renderWidget = (w, idx) => {
    const mDef = metrics.find((m) => m.metric_key === w.metric_key);
    const label = mDef?.display_name || w.metric_key;
    const trend = liveData?.content?.daily_trend || [];
    const revSeries = liveData?.revenue?.series || [];
    const bdtRevSeries = revSeries.filter((row) => row.currency === 'BDT');

    if (w.chart_type === 'kpi') {
      let val = 'Unavailable';
      if (w.metric_key === 'qualified_view') {
        val = trend.reduce((s, r) => s + Number(r.qualified_views || 0), 0);
      } else if (w.metric_key === 'unique_viewer') {
        val = liveData?.content?.window_unique_viewers ?? 0;
      } else if (w.metric_key === 'active_paid_subscriber') {
        val = liveData?.subscribers?.summary?.active_paid_unique_users ?? 0;
      } else if (w.metric_key === 'net_collected_revenue') {
        const gross = bdtRevSeries.reduce((s, r) => s + Number(r.gross_minor || 0), 0);
        val = formatBdtMinor(gross - Number(liveData?.revenue?.refund_total_minor || 0));
      } else if (w.metric_key === 'concurrent_viewer') {
        val = liveData?.streaming?.concurrent_sessions?.active_sessions ?? 0;
      }
      return (
        <AnalyticsKpiCard
          key={idx}
          title={label}
          value={val}
          badge={mDef?.classification || 'measured'}
          subtitle={`${from} to ${to} (Asia/Dhaka)`}
          loading={loading}
        />
      );
    }

    const isRevenue = String(w.metric_key).includes('revenue') || String(w.metric_key).includes('arpu');
    const categories = isRevenue
      ? [...new Set(bdtRevSeries.map((r) => r.bucket))]
      : trend.map((r) => r.metric_date);
    const values = isRevenue
      ? categories.map((b) =>
          bdtRevSeries
            .filter((r) => r.bucket === b)
            .reduce((s, r) => s + Number(r.gross_minor || 0), 0) / 100,
        )
      : trend.map((r) => Number(r.qualified_views || 0));

    return (
      <AnalyticsSeriesChart
        key={idx}
        title={label}
        subheader={mDef?.definition || 'Canonical allowlisted metric'}
        type={w.chart_type === 'donut' ? 'bar' : w.chart_type || 'area'}
        loading={loading}
        categories={categories}
        series={[{ name: label, data: values }]}
        height={240}
      />
    );
  };

  return (
    <DashboardContent maxWidth="xl">
      <Stack spacing={3}>
        <Box>
          <Typography variant="h4">Custom Analytics Dashboards</Typography>
          <Typography variant="body2" color="text.secondary">
            Create personal or department-scoped dashboards using allowlisted canonical metrics (no arbitrary SQL or scripts).
          </Typography>
        </Box>

        {error && <Alert severity="error">{error}</Alert>}
        {notice && <Alert severity="success" onClose={() => setNotice('')}>{notice}</Alert>}

        <AnalyticsDateFilterBar from={from} to={to} onFromChange={setFrom} onToChange={setTo} onRefresh={load}>
          <PresetWindowSelect onSelect={(f, t) => { setFrom(f); setTo(t); }} />
        </AnalyticsDateFilterBar>

        <Card>
          <CardContent>
            <Box component="form" onSubmit={handleCreate}>
              <Stack direction={{ xs: 'column', md: 'row' }} spacing={1.5} flexWrap="wrap">
                <TextField size="small" label="Dashboard Name *" value={name} onChange={(e) => setName(e.target.value)} required />
                <TextField select size="small" label="Scope" value={scope} onChange={(e) => setScope(e.target.value)} sx={{ minWidth: 130 }}>
                  <MenuItem value="personal">Personal</MenuItem>
                  <MenuItem value="department">Department</MenuItem>
                </TextField>
                {scope === 'department' && (
                  <TextField size="small" label="Department UUID *" value={departmentId} onChange={(e) => setDepartmentId(e.target.value)} required />
                )}
                <TextField select size="small" label="Primary Metric" value={metricKey} onChange={(e) => setMetricKey(e.target.value)} sx={{ minWidth: 220 }}>
                  {metrics.map((m) => (
                    <MenuItem key={m.metric_key} value={m.metric_key}>{m.display_name}</MenuItem>
                  ))}
                </TextField>
                <TextField select size="small" label="Chart Type" value={chartType} onChange={(e) => setChartType(e.target.value)} sx={{ minWidth: 130 }}>
                  <MenuItem value="kpi">KPI Card</MenuItem>
                  <MenuItem value="area">Area</MenuItem>
                  <MenuItem value="line">Line</MenuItem>
                  <MenuItem value="bar">Bar</MenuItem>
                </TextField>
                <Button type="submit" variant="contained">Save Dashboard</Button>
              </Stack>
            </Box>
          </CardContent>
        </Card>

        <Stack spacing={2.5}>
          {dashboards.map((d) => {
            const widgets = typeof d.widgets === 'string' ? JSON.parse(d.widgets) : d.widgets || [];
            return (
              <Card key={d.id}>
                <CardContent>
                  <Stack direction="row" justifyContent="space-between" alignItems="center" sx={{ mb: 2 }}>
                    <Box>
                      <Typography variant="h6">{d.name}</Typography>
                      <Stack direction="row" spacing={1} sx={{ mt: 0.5 }}>
                        <Chip size="small" label={d.scope} />
                        {widgets.map((w, idx) => (
                          <Chip key={idx} size="small" variant="outlined" label={`${w.metric_key} (${w.chart_type})`} />
                        ))}
                      </Stack>
                    </Box>
                    <Stack direction="row" spacing={1}>
                      <Button
                        size="small"
                        variant="outlined"
                        onClick={async () => {
                          await analyticsHubApi.storeDashboard({
                            name: `${d.name} (Copy)`,
                            scope: 'personal',
                            widgets,
                          });
                          setNotice('Dashboard duplicated.');
                          await load();
                        }}
                      >
                        Duplicate
                      </Button>
                      <Button
                        size="small"
                        color="error"
                        onClick={async () => {
                          await analyticsHubApi.deleteDashboard(d.id);
                          await load();
                        }}
                      >
                        Delete
                      </Button>
                    </Stack>
                  </Stack>
                  <Stack spacing={2}>
                    {widgets.map((w, idx) => renderWidget(w, idx))}
                  </Stack>
                </CardContent>
              </Card>
            );
          })}
          {dashboards.length === 0 && (
            <Alert severity="info">No custom dashboards saved yet.</Alert>
          )}
        </Stack>
      </Stack>
    </DashboardContent>
  );
}
