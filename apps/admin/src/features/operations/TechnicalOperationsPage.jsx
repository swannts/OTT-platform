'use client';

import { z as zod } from 'zod';
import { useCallback, useEffect, useState } from 'react';
import { useForm } from 'react-hook-form';
import { zodResolver } from '@hookform/resolvers/zod';
import Alert from '@mui/material/Alert';
import Box from '@mui/material/Box';
import Button from '@mui/material/Button';
import Card from '@mui/material/Card';
import CardContent from '@mui/material/CardContent';
import Chip from '@mui/material/Chip';
import Grid from '@mui/material/Grid';
import MenuItem from '@mui/material/MenuItem';
import Stack from '@mui/material/Stack';
import Table from '@mui/material/Table';
import TableBody from '@mui/material/TableBody';
import TableCell from '@mui/material/TableCell';
import TableHead from '@mui/material/TableHead';
import TablePagination from '@mui/material/TablePagination';
import TableRow from '@mui/material/TableRow';
import Typography from '@mui/material/Typography';

import { Form, Field } from 'src/components/hook-form';
import { DashboardContent } from 'src/layouts/dashboard';
import { useAuthContext } from 'src/auth/hooks';
import { PERMISSIONS, hasPermission } from 'src/features/rbac/permissions';
import { RbacPageHeader } from 'src/features/rbac/components/RbacPageHeader';
import { SectionAnalyticsSummary } from 'src/features/analytics/components/SectionAnalyticsSummary';
import { StatusChip, ActionButton } from 'src/components/status';
import { useAppDispatch, useAppSelector } from 'src/store/hooks';
import {
  createOperationsIncident,
  fetchOperationsHealth,
  fetchOperationsIncidents,
  fetchOperationsJobs,
  fetchOperationsLogs,
  fetchOperationsPlayback,
  fetchTechnicalOpsOverview,
  retryOperationsJob,
  selectOperations,
  updateOperationsIncident,
} from 'src/store/slices/operationsSlice';
import { RowActionsMenu } from 'src/components/row-actions-menu';

const serviceLabels = {
  application: 'Laravel API', database: 'Database', redis: 'Redis', laravel_queue: 'Laravel queue backend', backups: 'Backups', media_processing: 'Media processing', playback_geo: 'Playback geo trust',
  rabbitmq: 'Legacy RabbitMQ incident', go_worker: 'Retired Go worker incident',
};

function formatBytes(value) {
  if (typeof value !== 'number' || !Number.isFinite(value)) return 'not reported';
  if (value < 1024) return `${value} B`;
  const units = ['KiB', 'MiB', 'GiB', 'TiB'];
  let size = value;
  let unit = -1;
  do {
    size /= 1024;
    unit += 1;
  } while (size >= 1024 && unit < units.length - 1);
  return `${size.toFixed(1)} ${units[unit]}`;
}

function formatPercent(value) {
  return typeof value === 'number' && Number.isFinite(value) ? `${value}%` : 'not reported';
}

const IncidentSchema = zod.object({
  title: zod.string().trim().min(1, 'Title is required.').max(180),
  summary: zod.string().trim().min(1, 'Summary is required.'),
  severity: zod.string().default('medium'),
  affected_services: zod.array(zod.string()).default([]),
});

export function TechnicalOperationsPage() {
  const dispatch = useAppDispatch();
  const { loading: overviewLoading, error: overviewError } = useAppSelector((state) => selectOperations(state).technicalOpsOverview);
  const { user } = useAuthContext();
  const canHealth = hasPermission(user, PERMISSIONS.OPERATIONS_HEALTH_VIEW);
  const canLogs = hasPermission(user, PERMISSIONS.OPERATIONS_LOGS_VIEW);
  const canJobs = hasPermission(user, PERMISSIONS.OPERATIONS_JOBS_VIEW);
  const canRetry = hasPermission(user, PERMISSIONS.OPERATIONS_JOBS_RETRY);
  const canIncidents = hasPermission(user, PERMISSIONS.OPERATIONS_INCIDENTS_MANAGE);
  const canPlayback = hasPermission(user, PERMISSIONS.ANALYTICS_PLAYBACK_VIEW);
  const [health, setHealth] = useState(null);
  const [logs, setLogs] = useState([]);
  const [jobs, setJobs] = useState([]);
  const [incidents, setIncidents] = useState([]);
  const [incidentPage, setIncidentPage] = useState(0);
  const [incidentMeta, setIncidentMeta] = useState({ last_page: 1, total: 0 });
  const [incidentFilters, setIncidentFilters] = useState({ status: '', severity: '', service: '' });
  const [playback, setPlayback] = useState([]);
  const [playbackRecords, setPlaybackRecords] = useState([]);
  const [playbackSummary, setPlaybackSummary] = useState(null);
  const [viewerTrend, setViewerTrend] = useState([]);
  const [playbackPage, setPlaybackPage] = useState(0);
  const [playbackMeta, setPlaybackMeta] = useState({ last_page: 1, total: 0 });
  const [playbackFilters, setPlaybackFilters] = useState({ hours: 24, event_code: '' });
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);

  const playbackFilterMethods = useForm({ defaultValues: { hours: 24, event_code: '' } });
  const incidentFilterMethods = useForm({ defaultValues: { status: '', severity: '', service: '' } });
  const incidentMethods = useForm({
    resolver: zodResolver(IncidentSchema),
    defaultValues: { title: '', summary: '', severity: 'medium', affected_services: [] },
  });

  const loadOperations = useCallback(() => Promise.allSettled([
      ...(canHealth ? [dispatch(fetchOperationsHealth()).unwrap()] : []),
      ...(canLogs ? [dispatch(fetchOperationsLogs({ per_page: 50 })).unwrap()] : []),
      ...(canJobs ? [dispatch(fetchOperationsJobs({ per_page: 50 })).unwrap()] : []),
      ...(canPlayback ? [dispatch(fetchOperationsPlayback({
        hours: playbackFilters.hours,
        event_code: playbackFilters.event_code || undefined,
        page: playbackPage + 1,
        per_page: 10,
      })).unwrap()] : []),
    ]), [canHealth, canJobs, canLogs, canPlayback, dispatch, playbackFilters, playbackPage]);

  const applyOperations = useCallback((requests) => {
    let index = 0;
    const failures = [];
    if (canHealth) { const result = requests[index++]; if (result.status === 'fulfilled') setHealth(result.value.data); else failures.push('service health'); }
    if (canLogs) { const result = requests[index++]; if (result.status === 'fulfilled') setLogs(result.value.data || []); else failures.push('sanitized operations log'); }
    if (canJobs) { const result = requests[index++]; if (result.status === 'fulfilled') setJobs(result.value.data || []); else failures.push('failed jobs'); }
    if (canPlayback) {
      const result = requests[index++];
      if (result.status === 'fulfilled') {
        setPlayback(result.value.data?.events || []);
        setPlaybackRecords(result.value.data?.records || []);
        setPlaybackMeta(result.value.data?.meta || { last_page: 1, total: 0 });
        setPlaybackSummary(result.value.data?.summary || null);
        setViewerTrend(result.value.data?.viewer_trend || []);
      } else failures.push('playback diagnostics');
    }
    if (failures.length) setError(`Could not load ${failures.join(', ')}.`);
  }, [canHealth, canJobs, canLogs, canPlayback]);

  const loadIncidents = useCallback(async (page = incidentPage) => {
    if (!canIncidents) return;
    try {
      const result = await dispatch(fetchOperationsIncidents({
        page: page + 1,
        per_page: 5,
        ...Object.fromEntries(Object.entries(incidentFilters).filter(([, value]) => value)),
      })).unwrap();
      setIncidents(result.data || []);
      setIncidentMeta(result.meta || { last_page: 1, total: result.data?.length || 0 });
    } catch {
      setError((current) => current || 'Could not load incidents.');
    }
  }, [canIncidents, dispatch, incidentFilters, incidentPage]);

  const refresh = useCallback(async () => {
    setError('');
    if (canHealth) dispatch(fetchTechnicalOpsOverview());
    applyOperations(await loadOperations());
    await loadIncidents();
  }, [applyOperations, canHealth, dispatch, loadIncidents, loadOperations]);

  useEffect(() => {
    let active = true;
    if (canHealth) dispatch(fetchTechnicalOpsOverview());
    loadOperations()
      .then(async (requests) => {
        if (active) {
          applyOperations(requests);
          await loadIncidents();
        }
      })
      .catch(() => {
        if (active) setError('The operations overview could not be loaded.');
      });
    return () => {
      active = false;
    };
  }, [applyOperations, canHealth, dispatch, loadIncidents, loadOperations]);

  const runAction = async (action) => {
    setBusy(true);
    setError('');
    try { await action(); await refresh(); }
    catch (actionError) { setError(typeof actionError === 'string' ? actionError : actionError?.response?.data?.message || actionError?.message || 'The operation could not be completed.'); }
    finally { setBusy(false); }
  };

  const createIncident = incidentMethods.handleSubmit((data) => (
    runAction(async () => {
      await dispatch(createOperationsIncident(data)).unwrap();
      incidentMethods.reset({ title: '', summary: '', severity: 'medium', affected_services: [] });
    })
  ));

  return <DashboardContent>
    <RbacPageHeader title="Technical operations" description="Live dependency checks, playback activity and quality signals, bounded failure queues, and audited incident response." />
    <Box sx={{ mb: 3 }}><SectionAnalyticsSummary domain="operations" /></Box>
    {(error || overviewError) && <Alert severity="error" sx={{ mb: 2 }}>{error || overviewError}</Alert>}
    <Stack direction="row" justifyContent="flex-end" sx={{ mb: 2 }}><Button onClick={refresh} disabled={busy || overviewLoading}>Refresh</Button></Stack>

    {canHealth && <Card sx={{ mb: 3 }}><CardContent>
      <Stack direction="row" justifyContent="space-between" sx={{ mb: 2 }}>
        <Typography variant="h6">Service health</Typography>
        <StatusChip status={health?.status || 'loading'} />
      </Stack>
      <Grid container spacing={2}>
        {Object.entries(health?.services || {}).map(([key, check]) => <Grid item xs={12} sm={6} md={4} key={key}>
          <Stack direction="row" alignItems="center" justifyContent="space-between" sx={{ p: 1.5, border: 1, borderColor: 'divider', borderRadius: 1 }}>
            <Typography>{serviceLabels[key] || key.replaceAll('_', ' ')}</Typography><StatusChip status={check.status === 'configured_unverified' ? 'warning' : check.status} label={check.status === 'configured_unverified' ? 'Configured · edge unverified' : undefined} />
          </Stack>
        </Grid>)}
      </Grid>
      <Typography variant="caption" color="text.secondary" display="block" sx={{ mt: 2 }}>
        Release: {health?.deployment?.release_id || 'not configured'} · Released: {health?.deployment?.released_at || 'not reported'} · Queue connection: {health?.queue?.connection || '—'} · Waiting: {health?.queue?.queued ?? 'not reported'} · Reserved: {health?.queue?.reserved ?? 'not reported'} · Failed: {health?.queue?.failed ?? 'not reported'} · Checked: {health?.checked_at || '—'}
      </Typography>
      {health?.services?.playback_geo && <Typography variant="caption" color="text.secondary" display="block" sx={{ mt: 0.5 }}>
        Trusted playback proxy ranges: {health.services.playback_geo.trusted_proxy_count} · Edge country-header forwarding and client-header stripping must be verified at deployment.
      </Typography>}
      <Typography variant="caption" color="text.secondary" display="block" sx={{ mt: 0.5 }}>
        Incident email route: {health?.alerting?.mail_configured ? 'configured (delivery unverified)' : 'not configured'} · Minimum severity: {health?.alerting?.minimum_severity || 'not reported'}
      </Typography>
      {health?.media_processing && health.media_processing.status !== 'not_configured' && <Stack direction="row" spacing={1} useFlexGap flexWrap="wrap" sx={{ mt: 1.5 }}>
        <Chip variant="outlined" label={`Media jobs: ${health.media_processing.queued} queued · ${health.media_processing.processing} processing · ${health.media_processing.failed} failed`} />
        <Chip
          variant="outlined"
          color={health.media_processing.stale_processing > 0 ? 'warning' : 'default'}
          label={`Stale processing (>15 min): ${health.media_processing.stale_processing}`}
        />
      </Stack>}
      {health?.backups?.disks?.length > 0 && <Stack direction="row" spacing={1} useFlexGap flexWrap="wrap" sx={{ mt: 1.5 }}>
        {health.backups.disks.map((disk, index) => <Chip key={index} variant="outlined" label={`Backup disk ${index + 1}: ${disk.backup_count} archives · ${disk.latest_at || 'no recent backup'}`} />)}
      </Stack>}
      {health?.runtime_resources && <Stack spacing={0.5} sx={{ mt: 2 }}>
        <Typography variant="subtitle2">Container resources</Typography>
        <Typography variant="caption" color="text.secondary">
          Memory: {formatBytes(health.runtime_resources.memory?.used_bytes)} / {formatBytes(health.runtime_resources.memory?.limit_bytes)} ({formatPercent(health.runtime_resources.memory?.used_percent)}) ·
          CPU used: {health.runtime_resources.cpu?.usage_seconds ?? 'not reported'} s ·
          Local storage available: {formatBytes(health.runtime_resources.storage?.available_bytes)} / {formatBytes(health.runtime_resources.storage?.total_bytes)}
        </Typography>
      </Stack>}
    </CardContent></Card>}

    {canPlayback && <Card sx={{ mb: 3 }}><CardContent>
      <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1.5} alignItems={{ sm: 'center' }} justifyContent="space-between" sx={{ mb: 2 }}>
        <Stack><Typography variant="h6">Playback monitoring</Typography><Typography variant="body2" color="text.secondary">Server-authorized sessions and client-reported playback outcomes. Personal viewer and device identifiers are withheld.</Typography></Stack>
        <Form methods={playbackFilterMethods} onSubmit={(e) => e.preventDefault()}>
          <Stack direction="row" spacing={1}>
            <Field.Select
              name="hours"
              size="small"
              label="Time window"
              fullWidth={false}
              sx={{ minWidth: 145 }}
              onChange={(event) => {
                const hours = Number(event.target.value);
                playbackFilterMethods.setValue('hours', hours);
                setPlaybackPage(0);
                setPlaybackFilters((current) => ({ ...current, hours }));
              }}
            >
              {[24, 72, 168].map((hours) => <MenuItem key={hours} value={hours}>{hours === 24 ? 'Last 24 hours' : hours === 72 ? 'Last 3 days' : 'Last 7 days'}</MenuItem>)}
            </Field.Select>
            <Field.Select
              name="event_code"
              size="small"
              label="Event type"
              fullWidth={false}
              sx={{ minWidth: 220 }}
              onChange={(event) => {
                const event_code = event.target.value;
                playbackFilterMethods.setValue('event_code', event_code);
                setPlaybackPage(0);
                setPlaybackFilters((current) => ({ ...current, event_code }));
              }}
            >
              <MenuItem value="">All event types</MenuItem>
              {playback.map((event) => <MenuItem key={event.event_code} value={event.event_code}>{event.event_code}</MenuItem>)}
            </Field.Select>
          </Stack>
        </Form>
      </Stack>
      <Grid container spacing={1.5} sx={{ mb: 2 }}>
        {[
          { label: 'Active playback sessions', value: playbackSummary?.active_sessions, detail: 'Unexpired server heartbeat leases' },
          { label: 'Accounts in active sessions', value: playbackSummary?.active_accounts, detail: 'Distinct signed-in accounts' },
          { label: 'Startup success', value: playbackSummary?.startup_success_rate_percent == null ? 'Not enough data' : `${playbackSummary.startup_success_rate_percent}%`, detail: `${playbackSummary?.startup_outcome_sessions || 0} unambiguous session outcomes` },
          { label: 'Average startup latency', value: playbackSummary?.average_startup_ms == null ? 'Not reported' : `${playbackSummary.average_startup_ms} ms`, detail: `${playbackSummary?.startup_latency_samples || 0} client-reported samples` },
        ].map((metric) => <Grid item xs={12} sm={6} md={3} key={metric.label}>
          <Box sx={{ height: '100%', p: 1.5, border: 1, borderColor: 'divider', borderRadius: 1.5 }}>
            <Typography variant="caption" color="text.secondary">{metric.label}</Typography>
            <Typography variant="h5" sx={{ my: 0.5 }}>{metric.value ?? 'Unavailable'}</Typography>
            <Typography variant="caption" color="text.secondary">{metric.detail}</Typography>
          </Box>
        </Grid>)}
      </Grid>
      <Box sx={{ border: 1, borderColor: 'divider', borderRadius: 1.5, p: 2, mb: 2 }}>
        <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1} justifyContent="space-between" sx={{ mb: 1.5 }}>
          <Stack><Typography variant="subtitle1">Authorized playback activity · last 7 days</Typography><Typography variant="caption" color="text.secondary">Daily server-authorized playback sessions and distinct signed-in accounts.</Typography></Stack>
          <Stack direction="row" spacing={1.5}>
            <Typography variant="caption"><Box component="span" sx={{ display: 'inline-block', width: 9, height: 9, bgcolor: 'primary.main', borderRadius: '50%', mr: 0.5 }} />Sessions</Typography>
            <Typography variant="caption"><Box component="span" sx={{ display: 'inline-block', width: 9, height: 9, bgcolor: 'success.main', borderRadius: '50%', mr: 0.5 }} />Accounts</Typography>
          </Stack>
        </Stack>
        {viewerTrend.length ? <Box role="img" aria-label="Bar chart showing daily authorized playback sessions and distinct accounts over the last seven days" sx={{ display: 'grid', gridTemplateColumns: 'repeat(7, minmax(0, 1fr))', gap: 1, alignItems: 'end' }}>
          {viewerTrend.map((day) => {
            const scale = Math.max(1, ...viewerTrend.map((item) => item.sessions));
            return <Stack key={day.date} spacing={0.75} alignItems="center" sx={{ minWidth: 0 }}>
              <Typography variant="caption" color="text.secondary">{day.sessions} / {day.accounts}</Typography>
              <Stack direction="row" spacing={0.5} alignItems="end" sx={{ height: 104, width: '100%', justifyContent: 'center', borderBottom: 1, borderColor: 'divider' }}>
                <Box title={`${day.sessions} sessions`} sx={{ width: '30%', minWidth: 6, maxWidth: 18, height: `${Math.max(day.sessions ? 5 : 0, (day.sessions / scale) * 100)}%`, bgcolor: 'primary.main', borderRadius: '4px 4px 0 0' }} />
                <Box title={`${day.accounts} accounts`} sx={{ width: '30%', minWidth: 6, maxWidth: 18, height: `${Math.max(day.accounts ? 5 : 0, (day.accounts / scale) * 100)}%`, bgcolor: 'success.main', borderRadius: '4px 4px 0 0' }} />
              </Stack>
              <Typography variant="caption" color="text.secondary">{day.date.slice(5)}</Typography>
            </Stack>;
          })}
        </Box> : <Typography variant="body2" color="text.secondary">Playback session history is unavailable.</Typography>}
        <Typography variant="caption" color="text.secondary" display="block" sx={{ mt: 1 }}>Session counts measure authorization and heartbeat activity; they do not represent anonymous web visits or independently verified video starts.</Typography>
      </Box>
      {playbackSummary && <Typography variant="caption" color="text.secondary" display="block" sx={{ mb: 1 }}>
        Startup rates use client-reported session outcomes; sessions reporting both success and failure are excluded ({playbackSummary.startup_ambiguous_sessions_excluded || 0} excluded). Failure rate: {playbackSummary.startup_failure_rate_percent == null ? 'not enough data' : `${playbackSummary.startup_failure_rate_percent}%`} · Rebuffer events: {playbackSummary.rebuffer_events ?? 'unavailable'} · Client errors: {playbackSummary.client_error_events ?? 'unavailable'}.
      </Typography>}
      {playback.length ? <Stack direction="row" spacing={1} useFlexGap flexWrap="wrap" sx={{ mb: 2 }}>
        {playback.map((event) => <Chip key={event.event_code} variant="outlined" label={`${event.event_code}: ${event.event_count}`} />)}
      </Stack> : <Typography color="text.secondary" sx={{ mb: 2 }}>No playback diagnostic events in the selected window.</Typography>}
      <Table size="small"><TableHead><TableRow><TableCell>Occurred at</TableCell><TableCell>Event</TableCell><TableCell>Content</TableCell><TableCell>Quality</TableCell><TableCell align="right">Duration</TableCell></TableRow></TableHead>
        <TableBody>{playbackRecords.map((event, index) => <TableRow key={`${event.event_code}-${event.occurred_at}-${index}`}>
          <TableCell>{event.occurred_at}</TableCell><TableCell><Typography variant="body2" sx={{ fontFamily: 'monospace' }}>{event.event_code}</Typography></TableCell>
          <TableCell>{event.content_type && event.content_id ? `${event.content_type} · ${event.content_id}` : '—'}</TableCell><TableCell>{event.quality || '—'}</TableCell><TableCell align="right">{event.duration_ms == null ? '—' : `${event.duration_ms} ms`}</TableCell>
        </TableRow>)}{playbackRecords.length === 0 && <TableRow><TableCell colSpan={5} align="center">No matching diagnostic records.</TableCell></TableRow>}</TableBody>
      </Table>
      <TablePagination component="div" count={playbackMeta.total} page={playbackPage} onPageChange={(_, page) => setPlaybackPage(page)} rowsPerPage={10} rowsPerPageOptions={[10]} labelRowsPerPage="Events per page:" />
    </CardContent></Card>}

    {canLogs && <Card sx={{ mb: 3 }}><CardContent>
      <Typography variant="h6" sx={{ mb: 2 }}>Sanitized operations log</Typography>
      <Table size="small"><TableHead><TableRow><TableCell>Time (UTC)</TableCell><TableCell>Severity</TableCell><TableCell>Service</TableCell><TableCell>Event</TableCell><TableCell>Count</TableCell><TableCell>Summary</TableCell></TableRow></TableHead>
        <TableBody>{logs.map((event) => <TableRow key={event.id}><TableCell>{event.created_at}</TableCell><TableCell><StatusChip status={event.severity} /></TableCell><TableCell>{event.service}</TableCell><TableCell><Typography variant="body2" sx={{ fontFamily: 'monospace' }}>{event.event_code}</Typography></TableCell><TableCell>{event.occurrence_count}</TableCell><TableCell>{event.summary}</TableCell></TableRow>)}
          {logs.length === 0 && <TableRow><TableCell colSpan={6} align="center">No sanitized operations events.</TableCell></TableRow>}
        </TableBody>
      </Table>
      <Typography variant="caption" color="text.secondary" display="block" sx={{ mt: 1 }}>The feed contains allowlisted event codes and summaries only; it never exposes raw log lines, exception messages, or request payloads.</Typography>
    </CardContent></Card>}

    {canJobs && <Card sx={{ mb: 3 }}><CardContent>
      <Typography variant="h6" sx={{ mb: 2 }}>Failed Laravel jobs</Typography>
      <Table size="small"><TableHead><TableRow><TableCell>Job</TableCell><TableCell>Queue</TableCell><TableCell>Failed at</TableCell><TableCell align="right">Action</TableCell></TableRow></TableHead>
        <TableBody>{jobs.map((job) => <TableRow key={job.id}><TableCell>{job.job_type}</TableCell><TableCell>{job.queue}</TableCell><TableCell>{job.failed_at}</TableCell>
          <TableCell align="right"><RowActionsMenu>{canRetry && job.retry_allowed && <ActionButton action="retry" disabled={busy} onClick={() => runAction(() => dispatch(retryOperationsJob(job.id)).unwrap())}>Retry</ActionButton>}</RowActionsMenu></TableCell>
        </TableRow>)}{jobs.length === 0 && <TableRow><TableCell colSpan={4} align="center">No failed Laravel jobs.</TableCell></TableRow>}</TableBody>
      </Table>
      <Typography variant="caption" color="text.secondary" display="block" sx={{ mt: 1 }}>Payloads and exception traces are not exposed. Only explicitly idempotent campaign delivery jobs can be retried here.</Typography>
    </CardContent></Card>}

    {canIncidents && <Grid container spacing={3}>
      <Grid item xs={12} md={5}><Card><CardContent><Form methods={incidentMethods} onSubmit={createIncident}>
        <Typography variant="h6" sx={{ mb: 2 }}>Open incident</Typography>
        <Stack spacing={2}>
          <Field.Text name="title" label="Title *" inputProps={{ maxLength: 180 }} />
          <Field.Text name="summary" multiline minRows={3} label="Summary (no secrets or customer credentials) *" />
          <Field.Select name="severity" label="Severity">
            {['low', 'medium', 'high', 'critical'].map((severity) => <MenuItem key={severity} value={severity}>{severity}</MenuItem>)}
          </Field.Select>
          <Field.Select name="affected_services" label="Affected services" SelectProps={{ multiple: true }}>
            {['api', 'database', 'redis', 'laravel_queue', 'playback', 'media_processing', 'cdn', 'drm'].map((service) => <MenuItem key={service} value={service}>{service.replaceAll('_', ' ')}</MenuItem>)}
          </Field.Select>
          <Button type="submit" variant="contained" disabled={busy}>Create incident</Button>
        </Stack>
      </Form></CardContent></Card></Grid>
      <Grid item xs={12} md={7}><Card><CardContent>
        <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1} alignItems={{ sm: 'center' }} justifyContent="space-between" sx={{ mb: 2 }}>
          <Typography variant="h6">Incident log</Typography>
          <Form methods={incidentFilterMethods} onSubmit={(e) => e.preventDefault()}>
            <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1}>
              <Field.Select
                name="status"
                size="small"
                label="Status"
                fullWidth={false}
                sx={{ minWidth: 135 }}
                onChange={(event) => {
                  const status = event.target.value;
                  incidentFilterMethods.setValue('status', status);
                  setIncidentPage(0);
                  setIncidentFilters((current) => ({ ...current, status }));
                }}
              >
                <MenuItem value="">All statuses</MenuItem>
                {['open', 'acknowledged', 'resolved'].map((value) => <MenuItem key={value} value={value}>{value}</MenuItem>)}
              </Field.Select>
              <Field.Select
                name="severity"
                size="small"
                label="Severity"
                fullWidth={false}
                sx={{ minWidth: 135 }}
                onChange={(event) => {
                  const severity = event.target.value;
                  incidentFilterMethods.setValue('severity', severity);
                  setIncidentPage(0);
                  setIncidentFilters((current) => ({ ...current, severity }));
                }}
              >
                <MenuItem value="">All severities</MenuItem>
                {['low', 'medium', 'high', 'critical'].map((value) => <MenuItem key={value} value={value}>{value}</MenuItem>)}
              </Field.Select>
              <Field.Select
                name="service"
                size="small"
                label="Service"
                fullWidth={false}
                sx={{ minWidth: 155 }}
                onChange={(event) => {
                  const service = event.target.value;
                  incidentFilterMethods.setValue('service', service);
                  setIncidentPage(0);
                  setIncidentFilters((current) => ({ ...current, service }));
                }}
              >
                <MenuItem value="">All services</MenuItem>
                {['api', 'database', 'redis', 'laravel_queue', 'playback', 'media_processing', 'cdn', 'drm'].map((value) => <MenuItem key={value} value={value}>{value.replaceAll('_', ' ')}</MenuItem>)}
              </Field.Select>
            </Stack>
          </Form>
        </Stack>
        <Stack spacing={1.5}>{incidents.map((incident) => <Stack key={incident.id} direction={{ xs: 'column', sm: 'row' }} spacing={1} alignItems={{ sm: 'center' }} justifyContent="space-between" sx={{ p: 1.5, border: 1, borderColor: 'divider', borderRadius: 1 }}>
          <Stack><Typography variant="subtitle2">{incident.title}</Typography><Typography variant="body2" color="text.secondary">{incident.summary}</Typography><Typography variant="caption">{incident.severity} · {(incident.affected_services || []).map((service) => service.replaceAll('_', ' ')).join(', ') || 'services not specified'} · opened {incident.created_at}</Typography></Stack>
          <Stack direction="row" spacing={1} alignItems="center"><StatusChip status={incident.status} />
            {incident.status === 'open' && <ActionButton action="acknowledge" disabled={busy} onClick={() => runAction(() => dispatch(updateOperationsIncident({ id: incident.id, payload: { status: 'acknowledged' } })).unwrap())}>Acknowledge</ActionButton>}
            {incident.status !== 'resolved' && <ActionButton action="resolve" disabled={busy} onClick={() => runAction(() => dispatch(updateOperationsIncident({ id: incident.id, payload: { status: 'resolved' } })).unwrap())}>Resolve</ActionButton>}
          </Stack>
        </Stack>)}{incidents.length === 0 && <Typography color="text.secondary">No incidents recorded.</Typography>}</Stack>
        <TablePagination component="div" count={incidentMeta.total} page={incidentPage}
          onPageChange={(_, nextPage) => { setIncidentPage(nextPage); loadIncidents(nextPage); }}
          rowsPerPage={5} rowsPerPageOptions={[5]} labelRowsPerPage="Incidents per page:" />
      </CardContent></Card></Grid>
    </Grid>}
  </DashboardContent>;
}
