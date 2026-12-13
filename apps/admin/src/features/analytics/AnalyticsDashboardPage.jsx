'use client';

import { z as zod } from 'zod';
import { useCallback, useEffect, useState } from 'react';
import { useForm } from 'react-hook-form';
import { zodResolver } from '@hookform/resolvers/zod';
import dayjs from 'dayjs';
import Alert from '@mui/material/Alert';
import Accordion from '@mui/material/Accordion';
import AccordionDetails from '@mui/material/AccordionDetails';
import AccordionSummary from '@mui/material/AccordionSummary';
import Box from '@mui/material/Box';
import Button from '@mui/material/Button';
import Card from '@mui/material/Card';
import CardContent from '@mui/material/CardContent';
import Chip from '@mui/material/Chip';
import Divider from '@mui/material/Divider';
import Grid from '@mui/material/Grid';
import MenuItem from '@mui/material/MenuItem';
import Stack from '@mui/material/Stack';
import Table from '@mui/material/Table';
import TableBody from '@mui/material/TableBody';
import TableCell from '@mui/material/TableCell';
import TableHead from '@mui/material/TableHead';
import TableContainer from '@mui/material/TableContainer';
import TableRow from '@mui/material/TableRow';
import ToggleButton from '@mui/material/ToggleButton';
import ToggleButtonGroup from '@mui/material/ToggleButtonGroup';
import Typography from '@mui/material/Typography';
import { useTheme } from '@mui/material/styles';
import { DatePicker } from '@mui/x-date-pickers/DatePicker';
import { Form, Field } from 'src/components/hook-form';
import { Iconify } from 'src/components/iconify';
import { Chart, useChart } from 'src/components/chart';
import { ChartCardSkeleton, KpiRowSkeleton, TableSkeletonRows } from 'src/components/skeletons';
import { ActionButton, StatusChip } from 'src/components/status';
import { DashboardContent } from 'src/layouts/dashboard';
import { useAuthContext } from 'src/auth/hooks';
import { PERMISSIONS, hasAnyPermission, hasPermission } from 'src/features/rbac/permissions';
import { RbacPageHeader } from 'src/features/rbac/components/RbacPageHeader';
import { useAppDispatch, useAppSelector } from 'src/store/hooks';
import {
  cancelAnalyticsReport,
  downloadAnalyticsReportCsv,
  exportAnalyticsCsv,
  fetchAnalyticsOverview,
  fetchAnalyticsRealtime,
  fetchAnalyticsReport,
  fetchAnalyticsReports,
  scheduleAnalyticsReport,
  selectAnalytics,
} from 'src/store/slices/analyticsSlice';

const GROUPS = [
  { key: 'audience', label: 'Audience', permission: 'analytics.audience.view' },
  { key: 'subscriptions', label: 'Subscriptions', permission: 'analytics.subscriptions.view' },
  { key: 'content', label: 'Content', permission: 'analytics.content.view' },
  { key: 'revenue', label: 'Revenue', permission: 'analytics.revenue.view' },
  { key: 'playback', label: 'Playback quality', permission: 'analytics.playback.view' },
];
const METRIC_KEYS_BY_GROUP = {
  audience: ['active_accounts', 'new_accounts', 'geography', 'popular_search_terms', 'visitor_series', 'visitor_funnel'],
  subscriptions: ['active_subscriptions', 'mrr_by_currency', 'arr', 'trial_to_paid_percent'],
  content: ['watch_hours', 'playback_session_count', 'session_watch_hours', 'session_completion_rate_percent', 'popular_playback_content', 'completion_rate_percent', 'audience_retention_percent', 'engagement_series', 'retention_curve'],
  revenue: [],
  playback: ['playback_quality', 'daily_series'],
};
const today = new Date().toISOString().slice(0, 10);
const priorMonth = new Date(Date.now() - 29 * 86400000).toISOString().slice(0, 10);
const ScheduleReportSchema = zod.object({
  group: zod.string().min(1, 'Report is required.'),
  scheduled_at: zod.string().min(1, 'Run time is required.'),
});
const errorText = (error) => (typeof error === 'string' ? error : error?.response?.data?.message || error?.message || 'The analytics request could not be completed.');
const dateText = (value) => (value ? new Date(value).toLocaleString() : '—');

function Metric({ title, value }) {
  const metricIcons = {
    'New accounts': 'solar:user-plus-bold-duotone',
    'Active accounts': 'solar:users-group-rounded-bold-duotone',
    'New subscribers': 'solar:star-bold-duotone',
    'Active subscriptions': 'solar:card-recive-bold-duotone',
    'Acquired in period': 'solar:graph-up-bold-duotone',
    'Churned in period': 'solar:graph-down-bold-duotone',
    'Trial to paid': 'solar:check-circle-bold-duotone',
    'Watch hours': 'solar:play-circle-bold-duotone',
    'Completion rate': 'solar:check-read-bold-duotone',
    'Audience retention proxy': 'solar:users-group-rounded-bold-duotone',
    'Startup failures': 'solar:danger-triangle-bold-duotone',
    'Rebuffer events': 'solar:restart-bold-duotone',
    'Average startup (ms)': 'solar:stopwatch-bold-duotone',
  };

  return <Card sx={{ height: '100%', border: 1, borderColor: 'divider', boxShadow: 'none' }}>
    <CardContent sx={{ p: 2.5, '&:last-child': { pb: 2.5 } }}>
      <Stack direction="row" justifyContent="space-between" alignItems="flex-start" spacing={1}>
        <Box>
          <Typography variant="body2" color="text.secondary" sx={{ mb: 1 }}>{title}</Typography>
          <Typography variant="h4" sx={{ fontWeight: 700, letterSpacing: '-0.03em' }}>{value ?? '—'}</Typography>
        </Box>
        <Box sx={{ display: 'grid', placeItems: 'center', width: 42, height: 42, borderRadius: 1.5, bgcolor: 'primary.lighter', color: 'primary.dark' }}>
          <Iconify icon={metricIcons[title] || 'solar:chart-2-bold-duotone'} width={24} />
        </Box>
      </Stack>
    </CardContent>
  </Card>;
}

function RevenuePaymentsChart({ rows }) {
  const theme = useTheme();
  const byDay = (rows || []).reduce((totals, row) => {
    totals[row.day] = (totals[row.day] || 0) + Number(row.payments || 0);
    return totals;
  }, {});
  const categories = Object.keys(byDay).sort();
  const options = useChart({
    colors: [theme.palette.primary.main],
    chart: { type: 'bar' },
    plotOptions: { bar: { borderRadius: 4, columnWidth: '48%' } },
    dataLabels: { enabled: false },
    xaxis: { categories, labels: { rotate: -35, hideOverlappingLabels: true } },
    yaxis: { min: 0, forceNiceScale: true, title: { text: 'Paid transactions' } },
    tooltip: { y: { formatter: (value) => `${value} transactions` } },
    grid: { strokeDashArray: 4 },
  });

  return (
    <Card sx={{ mt: 2, border: 1, borderColor: 'divider', boxShadow: 'none' }}>
      <CardContent>
        <Typography variant="subtitle1" sx={{ fontWeight: 650 }}>Paid transactions by day</Typography>
        <Typography variant="body2" color="text.secondary">Transaction counts are combined across currencies; revenue totals remain separated below.</Typography>
        {categories.length ? (
          <Chart type="bar" series={[{ name: 'Paid transactions', data: categories.map((day) => byDay[day]) }]} options={options} height={280} sx={{ mt: 1 }} />
        ) : (
          <Box sx={{ display: 'grid', placeItems: 'center', minHeight: 180 }}>
            <Typography color="text.secondary">No paid transactions in this period.</Typography>
          </Box>
        )}
      </CardContent>
    </Card>
  );
}

function AnalyticsTrendChart({ title, description, rows, series, categoryKey = 'day', percent = false }) {
  const theme = useTheme();
  const categories = (rows || []).map((row) => row[categoryKey]);
  const palette = [theme.palette.primary.main, theme.palette.info.main, theme.palette.success.main, theme.palette.warning.main];
  const options = useChart({
    colors: series.map((item, index) => item.color || palette[index % palette.length]),
    chart: { type: 'line', toolbar: { show: true }, zoom: { enabled: false } },
    stroke: { curve: 'smooth', width: 3 },
    markers: { size: 3 },
    dataLabels: { enabled: false },
    xaxis: { categories, labels: { rotate: -35, hideOverlappingLabels: true } },
    yaxis: { min: 0, ...(percent ? { max: 100 } : {}), forceNiceScale: true },
    tooltip: { shared: true, intersect: false },
    grid: { strokeDashArray: 4 },
    legend: { position: 'top', horizontalAlign: 'right' },
  });

  return <Card sx={{ mt: 2, border: 1, borderColor: 'divider', boxShadow: 'none' }}>
    <CardContent>
      <Typography variant="subtitle1" sx={{ fontWeight: 650 }}>{title}</Typography>
      {description && <Typography variant="body2" color="text.secondary">{description}</Typography>}
      {categories.length ? <Chart type="line" series={series.map((item) => ({ name: item.label, data: rows.map((row) => Number(row[item.key] || 0)) }))} options={options} height={280} sx={{ mt: 1 }} /> :
        <Box sx={{ display: 'grid', placeItems: 'center', minHeight: 180 }}><Typography color="text.secondary">No qualifying events in this period.</Typography></Box>}
    </CardContent>
  </Card>;
}

function DataTable({ title, columns, rows, keyField, loading = false }) {
  return <Card sx={{ mt: 2, border: 1, borderColor: 'divider', boxShadow: 'none' }}>
    <CardContent sx={{ p: 0 }}>
      <Typography variant="subtitle1" sx={{ px: 2.5, py: 2, fontWeight: 650 }}>{title}</Typography>
      <Divider />
      {!loading && !rows?.length ? <Typography color="text.secondary" sx={{ p: 2.5 }}>No qualifying data for this period.</Typography> :
        <TableContainer>
          <Table size="small" sx={{ minWidth: 480 }}>
            <TableHead><TableRow>{columns.map((column) => <TableCell key={column.key} sx={{ fontWeight: 650, color: 'text.secondary' }}>{column.label}</TableCell>)}</TableRow></TableHead>
            <TableBody>
              {loading ? (
                <TableSkeletonRows columns={columns.length} rows={5} hasAction={false} />
              ) : (
                rows.map((row, index) => <TableRow hover key={row[keyField] || `${title}-${index}`}>{columns.map((column) => <TableCell key={column.key}>{row[column.key] ?? '—'}</TableCell>)}</TableRow>)
              )}
            </TableBody>
          </Table>
        </TableContainer>}
    </CardContent>
  </Card>;
}

function SectionHeading({ title }) {
  return <Stack direction="row" alignItems="center" spacing={1} sx={{ mt: 3, mb: 1.5 }}>
    <Box sx={{ width: 4, height: 22, borderRadius: 4, bgcolor: 'primary.main' }} />
    <Typography variant="h6" sx={{ fontWeight: 700 }}>{title}</Typography>
  </Stack>;
}

export function AnalyticsDashboardPage() {
  const dispatch = useAppDispatch();
  const { data, loading: overviewLoading, error: overviewError } = useAppSelector((state) => selectAnalytics(state).overview);
  const { data: reportsPayload, loading: reportsLoading, error: reportsError } = useAppSelector((state) => selectAnalytics(state).reports);
  const { user } = useAuthContext();
  const permissions = GROUPS.filter((group) => hasPermission(user, group.permission));
  const canExport = hasPermission(user, PERMISSIONS.ANALYTICS_EXPORT);
  const [selectedGroup, setSelectedGroup] = useState('audience');
  const [appliedRange, setAppliedRange] = useState({ from: priorMonth, to: today });
  const [appliedFilters, setAppliedFilters] = useState({});
  const [realtime, setRealtime] = useState(null);
  const [actionReportsBusy, setActionReportsBusy] = useState(false);
  const [actionBusy, setActionBusy] = useState(false);
  const [actionError, setActionError] = useState('');
  const [notice, setNotice] = useState('');
  const reports = Array.isArray(reportsPayload) ? reportsPayload : (reportsPayload?.data || []);
  const busy = overviewLoading || actionBusy;
  const reportsBusy = reportsLoading || actionReportsBusy;
  const error = actionError || overviewError || reportsError;
  const filterMethods = useForm({
    defaultValues: {
      from: priorMonth,
      to: today,
      content_type: '',
      content_id: '',
      platform: '',
    },
  });
  const scheduleMethods = useForm({
    resolver: zodResolver(ScheduleReportSchema),
    defaultValues: {
      group: permissions[0]?.key || 'audience',
      scheduled_at: '',
    },
  });
  const from = filterMethods.watch('from');
  const to = filterMethods.watch('to');
  const contentTypeFilter = filterMethods.watch('content_type');
  const canAccess = hasAnyPermission(user, GROUPS.map((group) => group.permission));
  const canViewRealtime = hasPermission(user, PERMISSIONS.ANALYTICS_AUDIENCE_VIEW) || hasPermission(user, PERMISSIONS.ANALYTICS_PLAYBACK_VIEW);
  const activeGroup = permissions.some((group) => group.key === selectedGroup)
    ? selectedGroup
    : permissions[0]?.key || (canExport ? 'reports' : '');
  const selectedPermissionGroup = permissions.find((group) => group.key === activeGroup);
  const visibleMetricDefinitions = Object.entries(data?.metric_definitions || {}).filter(([key]) =>
    (METRIC_KEYS_BY_GROUP[activeGroup] || []).includes(key)
  );
  const fromDate = from ? dayjs(from) : null;
  const toDate = to ? dayjs(to) : null;
  const contentOptions = [...new Map([
    ...(data?.content?.popular_playback_content || []),
    ...(data?.content?.popular_content || []),
  ].map((item) => [String(item.content_id), item])).values()];
  const setPreset = (days) => {
    const end = dayjs();
    filterMethods.setValue('from', end.subtract(days - 1, 'day').format('YYYY-MM-DD'));
    filterMethods.setValue('to', end.format('YYYY-MM-DD'));
  };

  const loadDashboard = useCallback(async () => {
    setActionError('');
    const tasks = [dispatch(fetchAnalyticsOverview({ ...appliedRange, ...appliedFilters }))];
    if (canExport) tasks.push(dispatch(fetchAnalyticsReports()));
    await Promise.all(tasks);
  }, [appliedRange, appliedFilters, canExport, dispatch]);

  const refresh = useCallback(async () => {
    await loadDashboard();
  }, [loadDashboard]);

  useEffect(() => {
    if (!canAccess) return;
    void loadDashboard();
  }, [canAccess, loadDashboard]);

  useEffect(() => {
    if (!canViewRealtime) return undefined;
    let active = true;
    const loadRealtime = () => dispatch(fetchAnalyticsRealtime()).unwrap().then((result) => {
      if (active) setRealtime(result);
    }).catch(() => undefined);
    void loadRealtime();
    const timer = window.setInterval(loadRealtime, 30_000);
    return () => {
      active = false;
      window.clearInterval(timer);
    };
  }, [canViewRealtime, dispatch]);

  const download = async (group) => {
    try {
      const blob = await dispatch(exportAnalyticsCsv({ group, ...appliedRange, ...appliedFilters })).unwrap();
      const url = window.URL.createObjectURL(blob); const anchor = document.createElement('a');
      anchor.href = url; anchor.download = `ott-${group}-analytics-${appliedRange.from}-${appliedRange.to}.csv`; anchor.click(); window.URL.revokeObjectURL(url);
    } catch (cause) { setActionError(errorText(cause)); }
  };

  const refreshReports = async () => {
    if (!canExport) return;
    setActionError('');
    await dispatch(fetchAnalyticsReports());
  };

  const cancelReport = async (report) => {
    setActionReportsBusy(true);
    setActionError('');
    try {
      await dispatch(cancelAnalyticsReport(report.id)).unwrap();
      setNotice(`Report #${report.id} cancelled.`);
      await dispatch(fetchAnalyticsReports());
    } catch (cause) {
      setActionError(errorText(cause));
    } finally {
      setActionReportsBusy(false);
    }
  };

  const applyPeriodFilters = filterMethods.handleSubmit((formData) => {
    setAppliedRange({ from: formData.from, to: formData.to });
    setAppliedFilters({
      content_type: formData.content_type,
      content_id: formData.content_id,
      platform: formData.platform,
    });
  });

  const schedule = scheduleMethods.handleSubmit(async (formData) => {
    setActionBusy(true); setActionError(''); setNotice('');
    try {
      await dispatch(scheduleAnalyticsReport({ group: formData.group, ...appliedRange, scheduled_at: new Date(formData.scheduled_at).toISOString() })).unwrap();
      setNotice('Aggregate report scheduled. It will appear here after the report runner processes it.');
      await refreshReports();
    } catch (cause) { setActionError(errorText(cause)); }
    finally { setActionBusy(false); }
  });

  const downloadReportCsv = async (report) => {
    try {
      const blob = await dispatch(downloadAnalyticsReportCsv(report.id)).unwrap();
      const url = window.URL.createObjectURL(blob);
      const anchor = document.createElement('a');
      anchor.href = url;
      anchor.download = `ott-${report.metric_group}-report-${report.id}.csv`;
      anchor.click();
      window.URL.revokeObjectURL(url);
    } catch (cause) { setActionError(errorText(cause)); }
  };

  const downloadReport = async (id) => {
    try {
      const report = await dispatch(fetchAnalyticsReport(id)).unwrap();
      const payload = typeof report.result === 'string' ? JSON.parse(report.result) : report.result;
      const blob = new Blob([JSON.stringify(payload, null, 2)], { type: 'application/json' });
      const url = window.URL.createObjectURL(blob); const anchor = document.createElement('a');
      anchor.href = url; anchor.download = `ott-${report.metric_group}-report-${report.date_from}-${report.date_to}.json`; anchor.click(); window.URL.revokeObjectURL(url);
    } catch (cause) { setActionError(errorText(cause)); }
  };

  if (!canAccess) return <DashboardContent><Alert severity="error">You do not have permission to view analytics.</Alert></DashboardContent>;
  const audience = data?.audience; const subscriptions = data?.subscriptions; const content = data?.content; const revenue = data?.revenue; const playback = data?.playback;

  return <DashboardContent>
    <RbacPageHeader title="OTT analytics" description="Permission-scoped audience, content, subscription, revenue, and playback metrics from the selected date range." />
    {error && <Alert severity="error" sx={{ mb: 2 }}>{error}</Alert>}{notice && <Alert severity="success" sx={{ mb: 2 }}>{notice}</Alert>}
    {canViewRealtime && <Grid container spacing={2} sx={{ mb: 3 }}>
      <Grid item xs={6} md={3}><Metric title="Active VOD playback sessions" value={realtime?.active_viewers ?? '—'} /></Grid>
      <Grid item xs={6} md={3}><Metric title="Active visitor sessions" value={realtime?.active_visitor_sessions ?? '—'} /></Grid>
      <Grid item xs={12} md={6}><Card sx={{ height: '100%', border: 1, borderColor: 'divider', boxShadow: 'none' }}><CardContent><Typography variant="subtitle2" sx={{ fontWeight: 700 }}>Live monitoring</Typography><Typography variant="body2" color="text.secondary">Viewer counts use playback heartbeats from the last 2 minutes. Visitor sessions use page activity from the last 5 minutes.</Typography><Typography variant="caption" color="text.secondary" display="block" sx={{ mt: 1 }}>Updated {realtime?.measured_at ? dateText(realtime.measured_at) : 'waiting for first sample'} · refreshes every 30 seconds</Typography></CardContent></Card></Grid>
      {(realtime?.alerts || []).map((alert) => <Grid item xs={12} key={alert.code}><Alert severity={alert.severity}>{alert.message}</Alert></Grid>)}
    </Grid>}
    <Card sx={{ mb: 3, border: 1, borderColor: 'divider', borderRadius: 2.5, boxShadow: '0 8px 24px rgba(15, 23, 42, 0.04)', overflow: 'visible' }}>
      <CardContent sx={{ p: { xs: 2, md: 2.5 }, '&:last-child': { pb: { xs: 2, md: 2.5 } } }}>
        <Form methods={filterMethods} onSubmit={applyPeriodFilters}>
          <Stack direction={{ xs: 'column', lg: 'row' }} spacing={2} justifyContent="space-between" alignItems={{ lg: 'center' }}>
            <Stack direction="row" spacing={1.5} alignItems="center" sx={{ minWidth: { lg: 250 } }}>
              <Box sx={{ display: 'grid', placeItems: 'center', width: 44, height: 44, borderRadius: 1.5, bgcolor: 'primary.lighter', color: 'primary.dark', flexShrink: 0 }}>
                <Iconify icon="solar:calendar-date-bold-duotone" width={25} />
              </Box>
              <Box>
                <Typography variant="subtitle1" sx={{ fontWeight: 700 }}>Reporting period</Typography>
                <Typography variant="body2" color="text.secondary">Choose dates for the metrics below.</Typography>
              </Box>
            </Stack>
            <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1} alignItems={{ sm: 'center' }} sx={{ p: 1, borderRadius: 2, bgcolor: 'background.neutral' }}>
              <DatePicker
                label="From"
                value={fromDate}
                maxDate={toDate || undefined}
                onChange={(value) => filterMethods.setValue('from', value?.isValid() ? value.format('YYYY-MM-DD') : '')}
                slotProps={{ textField: { size: 'small', sx: { width: { xs: '100%', sm: 160 }, bgcolor: 'background.paper', borderRadius: 1 } } }}
              />
              <DatePicker
                label="To"
                value={toDate}
                minDate={fromDate || undefined}
                onChange={(value) => filterMethods.setValue('to', value?.isValid() ? value.format('YYYY-MM-DD') : '')}
                slotProps={{ textField: { size: 'small', sx: { width: { xs: '100%', sm: 160 }, bgcolor: 'background.paper', borderRadius: 1 } } }}
              />
              <Button type="submit" variant="contained" disabled={busy || !from || !to || from > to} sx={{ minHeight: 40, px: 2, whiteSpace: 'nowrap' }}>Apply period</Button>
              <Button type="button" variant="outlined" onClick={refresh} disabled={busy} startIcon={<Iconify icon="solar:refresh-bold" />} sx={{ minHeight: 40, px: 1.5, whiteSpace: 'nowrap', bgcolor: 'background.paper' }}>Refresh</Button>
            </Stack>
          </Stack>
          <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1} alignItems={{ sm: 'center' }} sx={{ mt: 1.5 }}>
            <Typography variant="caption" color="text.secondary" sx={{ minWidth: 150 }}>Content and playback filters</Typography>
            <Field.Select
              name="content_type"
              size="small"
              label="Content type"
              fullWidth={false}
              onChange={(event) => {
                filterMethods.setValue('content_type', event.target.value);
                filterMethods.setValue('content_id', '');
              }}
              sx={{ minWidth: 150, bgcolor: 'background.paper' }}
            >
              <MenuItem value="">All types</MenuItem>
              {['movie', 'tvshow', 'episode', 'video', 'livetv'].map((type) => <MenuItem key={type} value={type}>{type}</MenuItem>)}
            </Field.Select>
            <Field.Select name="content_id" size="small" label="Title" fullWidth={false} sx={{ minWidth: 220, bgcolor: 'background.paper' }}>
              <MenuItem value="">All titles</MenuItem>
              {contentOptions.filter((item) => !contentTypeFilter || item.type === contentTypeFilter).map((item) => <MenuItem key={item.content_id} value={String(item.content_id)}>{item.title || item.name}</MenuItem>)}
            </Field.Select>
            <Field.Select name="platform" size="small" label="Device platform" fullWidth={false} sx={{ minWidth: 170, bgcolor: 'background.paper' }}>
              <MenuItem value="">All platforms</MenuItem>
              {(data?.playback?.platform_distribution || []).map((item) => <MenuItem key={item.platform} value={item.platform}>{item.platform}</MenuItem>)}
            </Field.Select>
          </Stack>
        </Form>
        <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1.5} justifyContent="space-between" alignItems={{ sm: 'center' }} sx={{ mt: 1.5 }}>
          <Stack direction="row" spacing={0.75} alignItems="center">
            <Typography variant="caption" color="text.secondary" sx={{ mr: 0.5 }}>Quick range</Typography>
            {[7, 30, 90].map((days) => (
              <Button key={days} size="small" variant="text" onClick={() => setPreset(days)} disabled={busy} sx={{ minWidth: 0, px: 1, borderRadius: 1.5, color: 'text.primary', fontWeight: 600 }}>
                {days} days
              </Button>
            ))}
          </Stack>
          <Chip size="small" icon={<Iconify icon="solar:calendar-minimalistic-bold" />} label={data ? `${data.range.from} – ${data.range.to}` : 'Loading metrics'} variant="outlined" sx={{ alignSelf: { xs: 'flex-start', sm: 'center' }, bgcolor: 'background.paper', borderColor: 'divider', fontWeight: 600 }} />
        </Stack>
        {canExport && selectedPermissionGroup && <>
          <Divider sx={{ my: 2.25 }} />
          <Stack direction={{ xs: 'column', sm: 'row' }} spacing={2} alignItems={{ sm: 'center' }} justifyContent="space-between" sx={{ p: 1.5, borderRadius: 2, bgcolor: 'action.hover' }}>
            <Stack direction="row" spacing={1.25} alignItems="center">
              <Box sx={{ display: 'grid', placeItems: 'center', width: 38, height: 38, borderRadius: 1.25, bgcolor: 'background.paper', color: 'primary.main' }}>
                <Iconify icon="solar:download-square-bold-duotone" width={22} />
              </Box>
              <Box>
              <Typography variant="subtitle2" sx={{ fontWeight: 700 }}>Export data</Typography>
                <Typography variant="caption" color="text.secondary">CSV for {selectedPermissionGroup.label.toLowerCase()} · selected period</Typography>
              </Box>
            </Stack>
            <Button size="small" variant="outlined" startIcon={<Iconify icon="solar:download-outline" />} onClick={() => download(selectedPermissionGroup.key)} disabled={busy} sx={{ minHeight: 40, px: 1.75, whiteSpace: 'nowrap', bgcolor: 'background.paper', borderColor: 'divider' }}>
              Export CSV
            </Button>
          </Stack>
        </>}
      </CardContent>
    </Card>

    {busy && !data && (
      <Stack spacing={2} sx={{ mb: 3 }}>
        <KpiRowSkeleton count={4} />
        <ChartCardSkeleton height={240} />
      </Stack>
    )}

    <Card sx={{ mb: 3, border: 1, borderColor: 'divider', boxShadow: 'none' }}>
      <CardContent sx={{ p: { xs: 1.5, sm: 2 }, '&:last-child': { pb: { xs: 1.5, sm: 2 } } }}>
        <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1.5} alignItems={{ sm: 'center' }} justifyContent="space-between">
          <Box>
            <Typography variant="subtitle1" sx={{ fontWeight: 700 }}>Explore analytics</Typography>
            <Typography variant="body2" color="text.secondary">Choose one area to focus the dashboard.</Typography>
          </Box>
          <ToggleButtonGroup
            exclusive
            size="small"
            value={activeGroup}
            onChange={(_, value) => value && setSelectedGroup(value)}
            aria-label="Analytics area"
            sx={{ maxWidth: '100%', overflowX: 'auto', '& .MuiToggleButton-root': { px: 1.5, whiteSpace: 'nowrap' } }}
          >
            {permissions.map((group) => <ToggleButton key={group.key} value={group.key}>{group.label}</ToggleButton>)}
            {canExport && <ToggleButton value="reports">Reports</ToggleButton>}
          </ToggleButtonGroup>
        </Stack>
      </CardContent>
    </Card>

    {activeGroup === 'audience' && audience && <><SectionHeading title="Audience" /><Grid container spacing={2}>
      <Grid item xs={6} md={3}><Metric title="New accounts" value={audience.new_accounts} /></Grid><Grid item xs={6} md={3}><Metric title="Active accounts" value={audience.active_accounts} /></Grid><Grid item xs={6} md={3}><Metric title="New subscribers" value={audience.new_subscribers} /></Grid>
    </Grid><AnalyticsTrendChart title="Visitors and conversion activity" description="Visitor IDs are tab-scoped anonymous sessions; subscription counts are successful confirmations." rows={audience.visitor_series} series={[{ key: 'visitors', label: 'Visitor sessions' }, { key: 'playback_starts', label: 'Playback starts' }, { key: 'registrations', label: 'Registrations' }, { key: 'subscriptions', label: 'Subscriptions' }]} />
      <DataTable title="Visitor funnel (distinct anonymous sessions)" columns={[{ key: 'stage', label: 'Stage' }, { key: 'visitors', label: 'Sessions' }]} rows={Object.entries(audience.visitor_funnel || {}).map(([stage, visitors]) => ({ stage: stage.replaceAll('_', ' '), visitors }))} keyField="stage" />
      <DataTable title="Audience by country (groups under five are hidden)" columns={[{ key: 'country', label: 'Country code' }, { key: 'accounts', label: 'Active accounts' }]} rows={audience.geography} keyField="country" />
      <DataTable title="Popular search terms (minimum five searches)" columns={[{ key: 'term', label: 'Search term' }, { key: 'searches', label: 'Searches' }]} rows={audience.popular_search_terms} keyField="term" />
    </>}

    {activeGroup === 'subscriptions' && subscriptions && <><SectionHeading title="Subscriptions" /><Grid container spacing={2}>
      <Grid item xs={6} md={3}><Metric title="Active subscriptions" value={subscriptions.active_subscriptions} /></Grid><Grid item xs={6} md={3}><Metric title="Acquired in period" value={subscriptions.acquired_subscriptions} /></Grid><Grid item xs={6} md={3}><Metric title="Churned in period" value={subscriptions.churned_subscriptions} /></Grid><Grid item xs={6} md={3}><Metric title="Trial to paid" value={`${subscriptions.trial_to_paid_percent}%`} /></Grid>
    </Grid><DataTable title="Recurring revenue by currency" columns={[{ key: 'currency', label: 'Currency' }, { key: 'mrr', label: 'MRR' }, { key: 'arr', label: 'ARR' }]} rows={subscriptions.mrr_by_currency} keyField="currency" /></>}

    {activeGroup === 'content' && content && <><SectionHeading title="Content performance" /><Grid container spacing={2}>
      <Grid item xs={6} md={3}><Metric title="Watch hours" value={content.watch_hours} /></Grid><Grid item xs={6} md={3}><Metric title="Completion rate" value={`${content.completion_rate_percent}%`} /></Grid><Grid item xs={6} md={3}><Metric title="Audience retention proxy" value={`${content.audience_retention_percent}%`} /></Grid>
    </Grid><AnalyticsTrendChart title="Playback engagement" description="Counts playback sessions and unique tab-scoped viewer sessions by day." rows={content.engagement_series} series={[{ key: 'starts', label: 'Playback starts' }, { key: 'viewers', label: 'Unique viewer sessions' }, { key: 'completions', label: 'Completions' }]} />
      <AnalyticsTrendChart title="Audience retention curve" description="Share of started playback sessions that reached each watched milestone. A completion is recorded at 90%." rows={content.retention_curve} categoryKey="milestone" percent series={[{ key: 'retention_percent', label: 'Sessions retained (%)' }]} />
      <DataTable title="Popular content" columns={[{ key: 'title', label: 'Title' }, { key: 'type', label: 'Type' }, { key: 'views', label: 'Views' }]} rows={content.popular_content} keyField="content_id" /></>}

    {activeGroup === 'revenue' && revenue && <><SectionHeading title="Revenue and cash collections" /><Grid container spacing={2}>
      <Grid item xs={6} md={3}><Metric title="Fulfilled verified payments" value={revenue.verified_payment_count ?? 0} /></Grid>
      <Grid item xs={6} md={3}><Metric title="Legacy paid transaction rows" value={revenue.paid_payment_count} /></Grid>
    </Grid>
      <Alert severity="info">Verified cash is shown in integer minor units, grouped by original currency, gateway and purchase type. Collections use fulfillment date; only confirmed refunds reduce the period cash flow. This is not a settlement or accounting revenue report.</Alert>
      <DataTable title="Verified collections and confirmed refunds by day (minor units)" columns={[{ key: 'day', label: 'Day' }, { key: 'currency', label: 'Currency' }, { key: 'gateway', label: 'Gateway' }, { key: 'purchase_type', label: 'Purchase' }, { key: 'collected_payment_count', label: 'Payments' }, { key: 'collected_minor', label: 'Collected minor units' }, { key: 'confirmed_refund_count', label: 'Refunds' }, { key: 'refunded_minor', label: 'Refunded minor units' }, { key: 'net_after_refunds_minor', label: 'Net cash flow minor units' }]} rows={revenue.verified_cash_series || []} keyField="id" />
      <RevenuePaymentsChart rows={revenue.payment_series} /><DataTable title="Legacy paid transaction rows by day and currency" columns={[{ key: 'day', label: 'Day' }, { key: 'currency', label: 'Currency' }, { key: 'payments', label: 'Rows' }, { key: 'gross_amount', label: 'Recorded amount' }]} rows={revenue.payment_series} keyField="id" />
    </>}

    {activeGroup === 'playback' && playback && <><SectionHeading title="Playback quality" /><Grid container spacing={2}>
      <Grid item xs={6} md={3}><Metric title="Startup failures" value={playback.startup_failures} /></Grid><Grid item xs={6} md={3}><Metric title="Rebuffer events" value={playback.rebuffer_events} /></Grid><Grid item xs={6} md={3}><Metric title="Average startup (ms)" value={playback.average_startup_ms === null ? 'Not collected' : Math.round(playback.average_startup_ms)} /></Grid>
    </Grid><DataTable title="Playback event counts" columns={[{ key: 'event_code', label: 'Event' }, { key: 'occurrences', label: 'Count' }]} rows={playback.event_counts} keyField="event_code" />
      <DataTable title="Selected quality distribution" columns={[{ key: 'quality', label: 'Quality' }, { key: 'occurrences', label: 'Events' }]} rows={playback.quality_distribution} keyField="quality" />
      <AnalyticsTrendChart title="Playback health over time" description="Client-reported startup failures, rebuffer events, and playback errors." rows={playback.daily_series} series={[{ key: 'startup_failures', label: 'Startup failures' }, { key: 'rebuffer_events', label: 'Rebuffer events' }, { key: 'playback_errors', label: 'Playback errors' }]} />
      <DataTable title="Devices by platform" columns={[{ key: 'platform', label: 'Platform' }, { key: 'devices', label: 'Devices' }, { key: 'accounts', label: 'Accounts' }]} rows={playback.platform_distribution} keyField="platform" />
    </>}

    {visibleMetricDefinitions.length > 0 && <Accordion sx={{ mt: 3, border: 1, borderColor: 'divider', boxShadow: 'none', '&:before': { display: 'none' } }}>
      <AccordionSummary expandIcon={<Iconify icon="solar:alt-arrow-down-line-duotone" />}><Typography variant="subtitle2">Metric definitions</Typography></AccordionSummary>
      <AccordionDetails sx={{ pt: 0 }}>{visibleMetricDefinitions.map(([key, value]) => <Typography key={key} variant="body2" sx={{ mt: 0.75 }}><b>{key.replaceAll('_', ' ')}:</b> {value}</Typography>)}</AccordionDetails>
    </Accordion>}

    {activeGroup === 'reports' && canExport && <><Typography variant="h6" sx={{ mt: 3, mb: 1.5 }}>Report builder</Typography><Card><CardContent>
      <Form methods={scheduleMethods} onSubmit={schedule}>
        <Stack direction={{ xs: 'column', md: 'row' }} spacing={1}>
          <Field.Select name="group" label="Report" size="small" fullWidth={false} sx={{ minWidth: 190 }}>
            {permissions.map((group) => <MenuItem key={group.key} value={group.key}>{group.label}</MenuItem>)}
          </Field.Select>
          <Field.DateTimePicker name="scheduled_at" label="Run at" size="small" fullWidth={false} valueFormat="YYYY-MM-DDTHH:mm" />
          <Button type="submit" variant="contained" disabled={busy}>Schedule report</Button>
        </Stack>
      </Form>
    </CardContent></Card>
    <Stack direction="row" justifyContent="flex-end" sx={{ mt: 2 }}><Button onClick={refreshReports} disabled={reportsBusy}>{reportsBusy ? 'Refreshing…' : 'Refresh report status'}</Button></Stack>
    <DataTable title="Scheduled and generated reports" loading={reportsBusy} columns={[{ key: 'metric_group', label: 'Report' }, { key: 'date_from', label: 'From' }, { key: 'date_to', label: 'To' }, { key: 'scheduled_at', label: 'Scheduled' }, { key: 'status', label: 'Status' }, { key: 'attempt_display', label: 'Attempts' }, { key: 'claimed_at', label: 'Processing since' }, { key: 'generated_at', label: 'Generated' }, { key: 'error_code', label: 'Issue' }]} rows={reports.map((report) => ({ ...report, status: <StatusChip status={report.status} />, attempt_display: `${report.attempts ?? 0} / 3`, claimed_at: dateText(report.claimed_at), scheduled_at: dateText(report.scheduled_at), generated_at: dateText(report.generated_at) }))} keyField="id" />
    <Stack direction="row" spacing={1} sx={{ mt: 1, flexWrap: 'wrap' }}>
      {reports.filter((report) => report.status === 'queued').map((report) => <ActionButton key={report.id} action="cancel" disabled={reportsBusy} onClick={() => cancelReport(report)}>Cancel report #{report.id}</ActionButton>)}
    </Stack>
    <Stack direction="row" spacing={1} sx={{ mt: 1, flexWrap: 'wrap' }}>
      {reports.filter((report) => ['ready', 'completed'].includes(report.status)).map((report) => (
        <Stack key={report.id} direction="row" spacing={0.5}>
          <ActionButton action="download" startIcon={<Iconify icon="solar:download-outline" />} onClick={() => downloadReportCsv(report)}>
            Download CSV (#{report.id})
          </ActionButton>
          <ActionButton action="download" onClick={() => downloadReport(report.id)}>
            Download JSON (#{report.id})
          </ActionButton>
        </Stack>
      ))}
    </Stack>
    </>}
  </DashboardContent>;
}
