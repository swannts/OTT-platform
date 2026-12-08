'use client';

import { useCallback, useEffect, useState } from 'react';
import Alert from '@mui/material/Alert';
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
import TextField from '@mui/material/TextField';
import Typography from '@mui/material/Typography';

import { DashboardContent } from 'src/layouts/dashboard';
import { useAuthContext } from 'src/auth/hooks';
import { hasPermission } from 'src/features/rbac/permissions';
import { rbacApi } from 'src/features/rbac/api/rbac.api';
import { RbacPageHeader } from 'src/features/rbac/components/RbacPageHeader';

const serviceLabels = {
  application: 'Laravel API', database: 'Database', redis: 'Redis', rabbitmq: 'RabbitMQ', rabbitmq_management: 'RabbitMQ management', go_worker: 'Go worker', backups: 'Backups', media_processing: 'Media processing', playback_geo: 'Playback geo trust',
};

function StatusChip({ status }) {
  const color = status === 'ok' ? 'success' : status === 'degraded' || status === 'configured_unverified' ? 'warning' : status === 'not_configured' ? 'default' : 'error';
  const label = status === 'configured_unverified' ? 'configured · edge unverified' : status || 'unknown';
  return <Chip size="small" color={color} label={label} />;
}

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

export function TechnicalOperationsPage() {
  const { user } = useAuthContext();
  const canHealth = hasPermission(user, 'operations.health.view');
  const canLogs = hasPermission(user, 'operations.logs.view');
  const canJobs = hasPermission(user, 'operations.jobs.view');
  const canRetry = hasPermission(user, 'operations.jobs.retry');
  const canIncidents = hasPermission(user, 'operations.incidents.manage');
  const canPlayback = hasPermission(user, 'analytics.playback.view');
  const [health, setHealth] = useState(null);
  const [logs, setLogs] = useState([]);
  const [jobs, setJobs] = useState([]);
  const [incidents, setIncidents] = useState([]);
  const [incidentPage, setIncidentPage] = useState(0);
  const [incidentMeta, setIncidentMeta] = useState({ last_page: 1, total: 0 });
  const [incidentFilters, setIncidentFilters] = useState({ status: '', severity: '', service: '' });
  const [playback, setPlayback] = useState([]);
  const [playbackRecords, setPlaybackRecords] = useState([]);
  const [playbackPage, setPlaybackPage] = useState(0);
  const [playbackMeta, setPlaybackMeta] = useState({ last_page: 1, total: 0 });
  const [playbackFilters, setPlaybackFilters] = useState({ hours: 24, event_code: '' });
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);
  const [form, setForm] = useState({ title: '', summary: '', severity: 'medium', affected_services: [] });

  const loadOperations = useCallback(() => Promise.allSettled([
      ...(canHealth ? [rbacApi.operationsHealth()] : []),
      ...(canLogs ? [rbacApi.operationsLogs({ per_page: 50 })] : []),
      ...(canJobs ? [rbacApi.operationsJobs({ per_page: 50 })] : []),
      ...(canPlayback ? [rbacApi.operationsPlayback({
        hours: playbackFilters.hours,
        event_code: playbackFilters.event_code || undefined,
        page: playbackPage + 1,
        per_page: 10,
      })] : []),
    ]), [canHealth, canJobs, canLogs, canPlayback, playbackFilters, playbackPage]);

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
      } else failures.push('playback diagnostics');
    }
    if (failures.length) setError(`Could not load ${failures.join(', ')}.`);
  }, [canHealth, canJobs, canLogs, canPlayback]);

  const loadIncidents = useCallback(async (page = incidentPage) => {
    if (!canIncidents) return;
    try {
      const result = await rbacApi.operationsIncidents({
        page: page + 1,
        per_page: 5,
        ...Object.fromEntries(Object.entries(incidentFilters).filter(([, value]) => value)),
      });
      setIncidents(result.data || []);
      setIncidentMeta(result.meta || { last_page: 1, total: result.data?.length || 0 });
    } catch {
      setError((current) => current || 'Could not load incidents.');
    }
  }, [canIncidents, incidentFilters, incidentPage]);

  const refresh = useCallback(async () => {
    setError('');
    applyOperations(await loadOperations());
    await loadIncidents();
  }, [applyOperations, loadIncidents, loadOperations]);

  useEffect(() => {
    let active = true;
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
  }, [applyOperations, loadIncidents, loadOperations]);

  const runAction = async (action) => {
    setBusy(true);
    setError('');
    try { await action(); await refresh(); }
    catch (actionError) { setError(actionError.response?.data?.message || 'The operation could not be completed.'); }
    finally { setBusy(false); }
  };

  const createIncident = (event) => {
    event.preventDefault();
    return runAction(async () => {
      await rbacApi.createOperationsIncident(form);
      setForm({ title: '', summary: '', severity: 'medium', affected_services: [] });
    });
  };

  return <DashboardContent>
    <RbacPageHeader title="Technical operations" description="Live dependency checks, bounded failure queues, playback error aggregates, and an audited incident workflow." />
    {error && <Alert severity="error" sx={{ mb: 2 }}>{error}</Alert>}
    <Stack direction="row" justifyContent="flex-end" sx={{ mb: 2 }}><Button onClick={refresh} disabled={busy}>Refresh</Button></Stack>

    {canHealth && <Card sx={{ mb: 3 }}><CardContent>
      <Stack direction="row" justifyContent="space-between" sx={{ mb: 2 }}>
        <Typography variant="h6">Service health</Typography>
        <StatusChip status={health?.status || 'loading'} />
      </Stack>
      <Grid container spacing={2}>
        {Object.entries(health?.services || {}).map(([key, check]) => <Grid item xs={12} sm={6} md={4} key={key}>
          <Stack direction="row" alignItems="center" justifyContent="space-between" sx={{ p: 1.5, border: 1, borderColor: 'divider', borderRadius: 1 }}>
            <Typography>{serviceLabels[key] || key.replaceAll('_', ' ')}</Typography><StatusChip status={check.status} />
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
      {health?.rabbitmq_queues && <Stack direction="row" spacing={1} useFlexGap flexWrap="wrap" sx={{ mt: 1.5 }}>
        {health.rabbitmq_queues.map((queue) => <Chip key={queue.name} variant="outlined" label={`${queue.name}: ${queue.messages} messages, ${queue.consumers} consumers`} />)}
      </Stack>}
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
        <Stack><Typography variant="h6">Playback diagnostics</Typography><Typography variant="body2" color="text.secondary">Recent client-reported events. Viewer and device identifiers are withheld.</Typography></Stack>
        <Stack direction="row" spacing={1}>
          <TextField select size="small" label="Time window" value={playbackFilters.hours} onChange={(event) => { setPlaybackPage(0); setPlaybackFilters((current) => ({ ...current, hours: Number(event.target.value) })); }} sx={{ minWidth: 145 }}>
            {[24, 72, 168].map((hours) => <MenuItem key={hours} value={hours}>{hours === 24 ? 'Last 24 hours' : hours === 72 ? 'Last 3 days' : 'Last 7 days'}</MenuItem>)}
          </TextField>
          <TextField select size="small" label="Event type" value={playbackFilters.event_code} onChange={(event) => { setPlaybackPage(0); setPlaybackFilters((current) => ({ ...current, event_code: event.target.value })); }} sx={{ minWidth: 220 }}>
            <MenuItem value="">All event types</MenuItem>{playback.map((event) => <MenuItem key={event.event_code} value={event.event_code}>{event.event_code}</MenuItem>)}
          </TextField>
        </Stack>
      </Stack>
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
        <TableBody>{logs.map((event) => <TableRow key={event.id}><TableCell>{event.created_at}</TableCell><TableCell><Chip size="small" label={event.severity} /></TableCell><TableCell>{event.service}</TableCell><TableCell><Typography variant="body2" sx={{ fontFamily: 'monospace' }}>{event.event_code}</Typography></TableCell><TableCell>{event.occurrence_count}</TableCell><TableCell>{event.summary}</TableCell></TableRow>)}
          {logs.length === 0 && <TableRow><TableCell colSpan={6} align="center">No sanitized operations events.</TableCell></TableRow>}
        </TableBody>
      </Table>
      <Typography variant="caption" color="text.secondary" display="block" sx={{ mt: 1 }}>The feed contains allowlisted event codes and summaries only; it never exposes raw log lines, exception messages, or request payloads.</Typography>
    </CardContent></Card>}

    {canJobs && <Card sx={{ mb: 3 }}><CardContent>
      <Typography variant="h6" sx={{ mb: 2 }}>Failed Laravel jobs</Typography>
      <Table size="small"><TableHead><TableRow><TableCell>Job</TableCell><TableCell>Queue</TableCell><TableCell>Failed at</TableCell><TableCell align="right">Action</TableCell></TableRow></TableHead>
        <TableBody>{jobs.map((job) => <TableRow key={job.id}><TableCell>{job.job_type}</TableCell><TableCell>{job.queue}</TableCell><TableCell>{job.failed_at}</TableCell>
          <TableCell align="right">{canRetry && job.retry_allowed && <Button size="small" disabled={busy} onClick={() => runAction(() => rbacApi.retryOperationsJob(job.id))}>Retry</Button>}</TableCell>
        </TableRow>)}{jobs.length === 0 && <TableRow><TableCell colSpan={4} align="center">No failed Laravel jobs.</TableCell></TableRow>}</TableBody>
      </Table>
      <Typography variant="caption" color="text.secondary" display="block" sx={{ mt: 1 }}>Payloads and exception traces are not exposed. Only explicitly idempotent campaign delivery jobs can be retried here.</Typography>
    </CardContent></Card>}

    {canIncidents && <Grid container spacing={3}>
      <Grid item xs={12} md={5}><Card><CardContent component="form" onSubmit={createIncident}>
        <Typography variant="h6" sx={{ mb: 2 }}>Open incident</Typography>
        <Stack spacing={2}>
          <TextField required label="Title" inputProps={{ maxLength: 180 }} value={form.title} onChange={(event) => setForm({ ...form, title: event.target.value })} />
          <TextField required multiline minRows={3} label="Summary (no secrets or customer credentials)" value={form.summary} onChange={(event) => setForm({ ...form, summary: event.target.value })} />
          <TextField select label="Severity" value={form.severity} onChange={(event) => setForm({ ...form, severity: event.target.value })}>
            {['low', 'medium', 'high', 'critical'].map((severity) => <MenuItem key={severity} value={severity}>{severity}</MenuItem>)}
          </TextField>
          <TextField select SelectProps={{ multiple: true }} label="Affected services" value={form.affected_services} onChange={(event) => setForm({ ...form, affected_services: event.target.value })}>
            {['api', 'database', 'redis', 'rabbitmq', 'go_worker', 'playback', 'media_processing', 'cdn', 'drm'].map((service) => <MenuItem key={service} value={service}>{service.replaceAll('_', ' ')}</MenuItem>)}
          </TextField>
          <Button type="submit" variant="contained" disabled={busy}>Create incident</Button>
        </Stack>
      </CardContent></Card></Grid>
      <Grid item xs={12} md={7}><Card><CardContent>
        <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1} alignItems={{ sm: 'center' }} justifyContent="space-between" sx={{ mb: 2 }}>
          <Typography variant="h6">Incident log</Typography>
          <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1}>
            <TextField select size="small" label="Status" value={incidentFilters.status} onChange={(event) => { setIncidentPage(0); setIncidentFilters((current) => ({ ...current, status: event.target.value })); }} sx={{ minWidth: 135 }}>
              <MenuItem value="">All statuses</MenuItem>{['open', 'acknowledged', 'resolved'].map((value) => <MenuItem key={value} value={value}>{value}</MenuItem>)}
            </TextField>
            <TextField select size="small" label="Severity" value={incidentFilters.severity} onChange={(event) => { setIncidentPage(0); setIncidentFilters((current) => ({ ...current, severity: event.target.value })); }} sx={{ minWidth: 135 }}>
              <MenuItem value="">All severities</MenuItem>{['low', 'medium', 'high', 'critical'].map((value) => <MenuItem key={value} value={value}>{value}</MenuItem>)}
            </TextField>
            <TextField select size="small" label="Service" value={incidentFilters.service} onChange={(event) => { setIncidentPage(0); setIncidentFilters((current) => ({ ...current, service: event.target.value })); }} sx={{ minWidth: 155 }}>
              <MenuItem value="">All services</MenuItem>{['api', 'database', 'redis', 'rabbitmq', 'go_worker', 'playback', 'media_processing', 'cdn', 'drm'].map((value) => <MenuItem key={value} value={value}>{value.replaceAll('_', ' ')}</MenuItem>)}
            </TextField>
          </Stack>
        </Stack>
        <Stack spacing={1.5}>{incidents.map((incident) => <Stack key={incident.id} direction={{ xs: 'column', sm: 'row' }} spacing={1} alignItems={{ sm: 'center' }} justifyContent="space-between" sx={{ p: 1.5, border: 1, borderColor: 'divider', borderRadius: 1 }}>
          <Stack><Typography variant="subtitle2">{incident.title}</Typography><Typography variant="body2" color="text.secondary">{incident.summary}</Typography><Typography variant="caption">{incident.severity} · {(incident.affected_services || []).map((service) => service.replaceAll('_', ' ')).join(', ') || 'services not specified'} · opened {incident.created_at}</Typography></Stack>
          <Stack direction="row" spacing={1} alignItems="center"><Chip size="small" label={incident.status} />
            {incident.status === 'open' && <Button size="small" disabled={busy} onClick={() => runAction(() => rbacApi.updateOperationsIncident(incident.id, { status: 'acknowledged' }))}>Acknowledge</Button>}
            {incident.status !== 'resolved' && <Button size="small" disabled={busy} onClick={() => runAction(() => rbacApi.updateOperationsIncident(incident.id, { status: 'resolved' }))}>Resolve</Button>}
          </Stack>
        </Stack>)}{incidents.length === 0 && <Typography color="text.secondary">No incidents recorded.</Typography>}</Stack>
        <TablePagination component="div" count={incidentMeta.total} page={incidentPage}
          onPageChange={(_, nextPage) => { setIncidentPage(nextPage); loadIncidents(nextPage); }}
          rowsPerPage={5} rowsPerPageOptions={[5]} labelRowsPerPage="Incidents per page:" />
      </CardContent></Card></Grid>
    </Grid>}
  </DashboardContent>;
}
