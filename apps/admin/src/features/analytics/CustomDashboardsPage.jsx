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
import Grid from '@mui/material/Unstable_Grid2';
import { DashboardContent } from 'src/layouts/dashboard';
import { CardGridSkeleton } from 'src/components/skeletons';
import { ActionButton } from 'src/components/status';
import { useAppDispatch, useAppSelector } from 'src/store/hooks';
import {
  deleteCustomDashboard,
  fetchAnalyticsMetricWidget,
  fetchCustomDashboards,
  fetchMetricDefinitions,
  storeCustomDashboard,
  updateCustomDashboard,
} from 'src/store/slices/analyticsSlice';
import {
  AnalyticsDateFilterBar,
  AnalyticsKpiCard,
  AnalyticsSeriesChart,
  exportRowsToCsv,
  formatBdtMinor,
  getDhakaDate,
  PresetWindowSelect,
} from './components/AnalyticsWidgets';

export function CustomDashboardsPage() {
  const dispatch = useAppDispatch();
  const {
    data: dashboardsData,
    loading: dashboardsLoading,
    error: dashboardsError,
  } = useAppSelector((state) => state.analytics.customDashboards);
  const {
    data: metricsData,
    loading: metricsLoading,
    error: metricsError,
  } = useAppSelector((state) => state.analytics.metricDefinitions);
  const dashboards = dashboardsData || [];
  const metrics = metricsData || [];

  const [from, setFrom] = useState(() => getDhakaDate(-29));
  const [to, setTo] = useState(() => getDhakaDate(0));
  const [widgetResults, setWidgetResults] = useState({});
  const [widgetsLoading, setWidgetsLoading] = useState(false);

  const [editingId, setEditingId] = useState(null);
  const [name, setName] = useState('');
  const [scope, setScope] = useState('personal');
  const [departmentId, setDepartmentId] = useState('');
  const [metricKey, setMetricKey] = useState('qualified_view');
  const [chartType, setChartType] = useState('area');
  const [widgetSize, setWidgetSize] = useState('md');
  const [draftWidgets, setDraftWidgets] = useState([{ metric_key: 'qualified_view', chart_type: 'area', size: 'md' }]);
  const [actionError, setActionError] = useState('');
  const [notice, setNotice] = useState('');

  const loading = dashboardsLoading || metricsLoading || widgetsLoading;
  const error = actionError || dashboardsError || metricsError;

  const load = useCallback(async () => {
    setActionError('');
    setWidgetsLoading(true);
    try {
      const [d] = await Promise.all([
        dispatch(fetchCustomDashboards()).unwrap(),
        dispatch(fetchMetricDefinitions()).unwrap(),
      ]);
      const list = d || [];

      const uniqueMetricKeys = [...new Set(
        list.flatMap((dash) => {
          const widgets = typeof dash.widgets === 'string' ? JSON.parse(dash.widgets) : dash.widgets || [];
          return widgets.map((w) => w.metric_key).filter(Boolean);
        }),
      )];

      const entries = await Promise.all(
        uniqueMetricKeys.map(async (key) => {
          try {
            const data = await dispatch(fetchAnalyticsMetricWidget({ metric_key: key, from, to })).unwrap();
            return [key, data];
          } catch (err) {
            return [key, { status: (err?.status ?? err?.response?.status) === 403 ? 'unauthorized' : 'unavailable', display_name: key }];
          }
        }),
      );
      setWidgetResults(Object.fromEntries(entries));
    } catch (err) {
      if (typeof err !== 'string') {
        setActionError(err?.response?.data?.message || err?.message || 'Unable to load custom dashboards.');
      }
    } finally {
      setWidgetsLoading(false);
    }
  }, [dispatch, from, to]);

  useEffect(() => {
    const id = setTimeout(() => { load(); }, 0);
    return () => clearTimeout(id);
  }, [load]);

  const handleCreate = async (e) => {
    e.preventDefault();
    if (name.trim().length < 2 || draftWidgets.length === 0) return;
    setActionError('');
    try {
      const payload = {
        name: name.trim(),
        scope,
        department_id: scope === 'department' ? departmentId.trim() : undefined,
        filters: { from, to },
        widgets: draftWidgets,
      };
      if (editingId) {
        await dispatch(updateCustomDashboard({ id: editingId, payload })).unwrap();
        setNotice('Custom dashboard updated.');
      } else {
        await dispatch(storeCustomDashboard(payload)).unwrap();
        setNotice('Custom dashboard saved.');
      }
      setEditingId(null);
      setName('');
      setDraftWidgets([{ metric_key: metricKey, chart_type: chartType, size: widgetSize }]);
      await load();
    } catch (err) {
      setActionError(typeof err === 'string' ? err : err?.response?.data?.message || err?.message || 'Unable to save dashboard.');
    }
  };

  const selectedMetricDef = metrics.find((m) => m.metric_key === metricKey);
  const supportedChartTypes = Array.isArray(selectedMetricDef?.supported_charts) && selectedMetricDef.supported_charts.length > 0
    ? selectedMetricDef.supported_charts
    : ['kpi', 'area', 'line', 'bar', 'donut', 'pie'];

  const handleMetricChange = (nextKey) => {
    setMetricKey(nextKey);
    const def = metrics.find((m) => m.metric_key === nextKey);
    const allowed = Array.isArray(def?.supported_charts) && def.supported_charts.length > 0 ? def.supported_charts : ['kpi', 'area', 'line', 'bar'];
    if (!allowed.includes(chartType)) {
      setChartType(allowed[0]);
    }
  };

  const addDraftWidget = () => {
    setDraftWidgets((prev) => [...prev, { metric_key: metricKey, chart_type: chartType, size: widgetSize }]);
  };

  const removeDraftWidget = (index) => {
    setDraftWidgets((prev) => prev.filter((_, idx) => idx !== index));
  };

  const moveDraftWidget = (index, delta) => {
    setDraftWidgets((prev) => {
      const nextIdx = index + delta;
      if (nextIdx < 0 || nextIdx >= prev.length) return prev;
      const copy = [...prev];
      const [item] = copy.splice(index, 1);
      copy.splice(nextIdx, 0, item);
      return copy;
    });
  };

  const renderWidget = (w, idx) => {
    const mDef = metrics.find((m) => m.metric_key === w.metric_key);
    const res = widgetResults[w.metric_key];
    const label = res?.display_name || mDef?.display_name || w.metric_key;

    if (res?.status === 'unauthorized') {
      return (
        <Alert key={idx} severity="warning">
          {label}: Requires permission <code>{res.permission_name || mDef?.permission_name}</code>.
        </Alert>
      );
    }

    if (res?.status === 'unavailable') {
      return (
        <Alert key={idx} severity="info">
          {label}: Unavailable for {from} to {to} ({res?.limitations || mDef?.limitations || 'No authoritative data recorded'}).
        </Alert>
      );
    }

    if (res?.status === 'non_comparable' && w.chart_type === 'kpi') {
      return (
        <Alert key={idx} severity="warning">
          {label}: Cross-period total is non-comparable ({res?.explanation || 'Archival pseudonymization boundary crossed between older and recent records'}).
        </Alert>
      );
    }

    if (w.chart_type === 'kpi') {
      let formatted = 'Unavailable';
      if (res && res.value !== null && res.value !== undefined) {
        if (res.currency === 'BDT' && res.value_minor !== undefined && res.value_minor !== null) {
          formatted = formatBdtMinor(res.value_minor);
        } else if (res.unit === '%') {
          formatted = `${res.value}%`;
        } else if (res.currency === 'BDT') {
          formatted = `৳${Number(res.value).toLocaleString('en-BD', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;
        } else {
          formatted = `${res.value} ${res.unit && res.unit !== '1' ? res.unit : ''}`.trim();
        }
      }
      return (
        <AnalyticsKpiCard
          key={idx}
          title={label}
          value={formatted}
          badge={`${res?.classification || mDef?.classification || 'measured'} · v${res?.version || 1}`}
          subtitle={`${res?.data_source || mDef?.data_source || ''} · ${from} to ${to} (Asia/Dhaka)`}
          loading={loading}
        />
      );
    }

    const categories = res?.series?.categories || [];
    const values = res?.series?.values || [];

    return (
      <AnalyticsSeriesChart
        key={idx}
        title={label}
        subheader={`${res?.definition || mDef?.definition || ''} (${res?.unit || ''}, v${res?.version || 1})`}
        type={w.chart_type === 'donut' ? 'bar' : w.chart_type || 'area'}
        loading={loading}
        categories={categories}
        series={[{ name: `${label}${res?.unit ? ` (${res.unit})` : ''}`, data: values }]}
        height={240}
        emptyText={`No ${label} observations in ${from} to ${to} (Asia/Dhaka).`}
      />
    );
  };

  return (
    <DashboardContent maxWidth="xl">
      <Stack spacing={3}>
        <Box>
          <Typography variant="h4">Custom Analytics Dashboards</Typography>
          <Typography variant="body2" color="text.secondary">
            Canonical metric-engine dashboards with server-side permission checks, provenance, and Asia/Dhaka boundaries.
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
              <Stack spacing={1.5}>
                <Stack direction={{ xs: 'column', md: 'row' }} spacing={1.5} flexWrap="wrap">
                  <TextField size="small" label="Dashboard Name *" value={name} onChange={(e) => setName(e.target.value)} required />
                  <TextField select size="small" label="Scope" value={scope} onChange={(e) => setScope(e.target.value)} sx={{ minWidth: 130 }}>
                    <MenuItem value="personal">Personal</MenuItem>
                    <MenuItem value="department">Department</MenuItem>
                  </TextField>
                  {scope === 'department' && (
                    <TextField size="small" label="Department UUID *" value={departmentId} onChange={(e) => setDepartmentId(e.target.value)} required />
                  )}
                  <TextField select size="small" label="Metric" value={metricKey} onChange={(e) => handleMetricChange(e.target.value)} sx={{ minWidth: 220 }}>
                    {metrics.map((m) => (
                      <MenuItem key={m.metric_key} value={m.metric_key}>{m.display_name}</MenuItem>
                    ))}
                  </TextField>
                  <TextField select size="small" label="Chart Type" value={supportedChartTypes.includes(chartType) ? chartType : supportedChartTypes[0]} onChange={(e) => setChartType(e.target.value)} sx={{ minWidth: 120 }}>
                    {supportedChartTypes.includes('kpi') && <MenuItem value="kpi">KPI Card</MenuItem>}
                    {supportedChartTypes.includes('area') && <MenuItem value="area">Area</MenuItem>}
                    {supportedChartTypes.includes('line') && <MenuItem value="line">Line</MenuItem>}
                    {supportedChartTypes.includes('bar') && <MenuItem value="bar">Bar</MenuItem>}
                    {supportedChartTypes.includes('donut') && <MenuItem value="donut">Donut</MenuItem>}
                    {supportedChartTypes.includes('pie') && <MenuItem value="pie">Pie</MenuItem>}
                  </TextField>
                  <TextField select size="small" label="Width" value={widgetSize} onChange={(e) => setWidgetSize(e.target.value)} sx={{ minWidth: 110 }}>
                    <MenuItem value="sm">1/3 (4 cols)</MenuItem>
                    <MenuItem value="md">1/2 (6 cols)</MenuItem>
                    <MenuItem value="lg">Full (12 cols)</MenuItem>
                  </TextField>
                  <Button type="button" variant="outlined" onClick={addDraftWidget}>Add Widget</Button>
                  <Button type="submit" variant="contained" disabled={draftWidgets.length === 0}>{editingId ? 'Update Dashboard' : 'Save Dashboard'}</Button>
                  {editingId && (
                    <Button
                      type="button"
                      color="inherit"
                      onClick={() => {
                        setEditingId(null);
                        setName('');
                        setScope('personal');
                        setDepartmentId('');
                        setDraftWidgets([{ metric_key: 'qualified_view', chart_type: 'area', size: 'md' }]);
                      }}
                    >
                      Cancel Edit
                    </Button>
                  )}
                </Stack>
                <Stack direction="row" spacing={1} flexWrap="wrap">
                  {draftWidgets.map((w, idx) => (
                    <Stack key={`${w.metric_key}-${idx}`} direction="row" spacing={0.5} alignItems="center">
                      <Chip
                        size="small"
                        label={`${w.metric_key} · ${w.chart_type} · ${w.size || 'md'}`}
                        onDelete={draftWidgets.length > 1 ? () => removeDraftWidget(idx) : undefined}
                      />
                      {idx > 0 && <Button size="small" sx={{ minWidth: 26, px: 0.5 }} onClick={() => moveDraftWidget(idx, -1)}>↑</Button>}
                      {idx < draftWidgets.length - 1 && <Button size="small" sx={{ minWidth: 26, px: 0.5 }} onClick={() => moveDraftWidget(idx, 1)}>↓</Button>}
                    </Stack>
                  ))}
                </Stack>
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
                    <Stack direction="row" spacing={1} flexWrap="wrap">
                      <ActionButton
                        action="edit"
                        onClick={() => {
                          setEditingId(d.id);
                          setName(d.name || '');
                          setScope(d.scope || 'personal');
                          setDepartmentId(d.department_id || '');
                          setDraftWidgets(widgets.length > 0 ? widgets : [{ metric_key: 'qualified_view', chart_type: 'area', size: 'md' }]);
                          const savedFilters = typeof d.filters === 'string' ? JSON.parse(d.filters || '{}') : (d.filters || {});
                          if (savedFilters.from) setFrom(savedFilters.from);
                          if (savedFilters.to) setTo(savedFilters.to);
                        }}
                      >
                        Edit
                      </ActionButton>
                      <ActionButton
                        action="export"
                        onClick={() => {
                          const rows = widgets.map((w) => {
                            const r = widgetResults[w.metric_key] || {};
                            return [w.metric_key, r.display_name || w.metric_key, w.chart_type, r.value ?? r.status ?? 'N/A', r.unit || ''];
                          });
                          exportRowsToCsv(`${d.name || 'dashboard'}-${from}-to-${to}.csv`, ['Metric Key', 'Label', 'Widget Type', 'Value', 'Unit'], rows);
                        }}
                      >
                        Export CSV
                      </ActionButton>
                      <ActionButton
                        action="duplicate"
                        onClick={async () => {
                          await dispatch(storeCustomDashboard({
                            name: `${d.name} (Copy)`,
                            scope: 'personal',
                            filters: { from, to },
                            widgets,
                          })).unwrap();
                          setNotice('Dashboard duplicated.');
                          await load();
                        }}
                      >
                        Duplicate
                      </ActionButton>
                      <ActionButton
                        action="delete"
                        onClick={async () => {
                          await dispatch(deleteCustomDashboard(d.id)).unwrap();
                          await load();
                        }}
                      >
                        Delete
                      </ActionButton>
                    </Stack>
                  </Stack>
                  <Grid container spacing={2}>
                    {widgets.map((w, idx) => {
                      const mdCols = w.size === 'lg' ? 12 : w.size === 'sm' ? 4 : 6;
                      return (
                        <Grid key={idx} xs={12} md={mdCols}>
                          {renderWidget(w, idx)}
                        </Grid>
                      );
                    })}
                  </Grid>
                </CardContent>
              </Card>
            );
          })}
          {loading && dashboards.length === 0 && (
            <CardGridSkeleton count={2} md={6} height={240} />
          )}
          {!loading && dashboards.length === 0 && (
            <Alert severity="info">No custom dashboards saved yet.</Alert>
          )}
        </Stack>
      </Stack>
    </DashboardContent>
  );
}
