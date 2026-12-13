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
import Dialog from '@mui/material/Dialog';
import DialogActions from '@mui/material/DialogActions';
import DialogContent from '@mui/material/DialogContent';
import DialogTitle from '@mui/material/DialogTitle';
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
import { EntityAnalyticsDrawer } from 'src/features/analytics/components/EntityAnalyticsDrawer';
import { useAuthContext } from 'src/auth/hooks';
import { PERMISSIONS, hasPermission } from 'src/features/rbac/permissions';
import { RbacPageHeader } from 'src/features/rbac/components/RbacPageHeader';
import { SectionAnalyticsSummary } from 'src/features/analytics/components/SectionAnalyticsSummary';
import { StatusChip, ActionButton } from 'src/components/status';
import { TableSkeletonRows } from 'src/components/skeletons';
import { useAppDispatch, useAppSelector } from 'src/store/hooks';
import {
  clearOperationsErrors,
  createLiveTvChannel,
  createLiveTvSchedule,
  deleteLiveTvChannel,
  fetchLiveTvOverview,
  fetchLiveTvProbeHistory,
  probeLiveTvChannel,
  selectOperations,
  transitionLiveTvSchedule,
  updateLiveTvChannel,
  updateLiveTvChannelStatus,
} from 'src/store/slices/operationsSlice';
import { RowActionsMenu } from 'src/components/row-actions-menu';

const emptyForm = { channel_id: '', title: '', title_bn: '', program_type: 'program', starts_at: '', ends_at: '', description: '' };
const emptyChannelForm = {
  name: '',
  name_bn: '',
  category_id: '',
  description: '',
  access: 'free',
  stream_type: 'HLS',
  server_url: '',
  embedded: '',
  poster_url: '',
  status: true,
};
const dateTimeValue = (value) => (value ? new Date(value).toISOString().slice(0, 16).replace('T', ' ') : '');
const errorMessage = (err, fallback) => {
  if (typeof err === 'string') return err;
  const validation = err?.response?.data?.errors;
  return (validation && Object.values(validation).flat()[0]) || err?.response?.data?.message || err?.message || fallback;
};

const ScheduleSchema = zod.object({
  channel_id: zod.union([zod.string(), zod.number()]).refine((v) => String(v).trim().length > 0, 'Channel is required.'),
  title: zod.string().trim().min(1, 'Program title is required.').max(180),
  title_bn: zod.string().max(180).optional().default(''),
  program_type: zod.string().default('program'),
  starts_at: zod.string().min(1, 'Start time is required.'),
  ends_at: zod.string().min(1, 'End time is required.'),
  description: zod.string().optional().default(''),
});
const ChannelSchema = zod.object({
  name: zod.string().trim().min(1, 'Channel name is required.'),
  name_bn: zod.string().optional().default(''),
  category_id: zod.union([zod.string(), zod.number()]).refine((v) => String(v).trim().length > 0, 'Category is required.'),
  description: zod.string().optional().default(''),
  access: zod.string().default('free'),
  stream_type: zod.string().default('HLS'),
  server_url: zod.string().optional().default(''),
  embedded: zod.string().optional().default(''),
  poster_url: zod.string().optional().default(''),
  status: zod.boolean().default(true),
});
const StatusReasonSchema = zod.object({
  reason: zod.string().trim().min(8, 'Minimum 8 characters required for audit trail.'),
});
const CancelProgramSchema = zod.object({
  reason: zod.string().trim().min(5, 'Cancellation reason must be at least 5 characters.'),
});

export function LiveTvOperationsPage() {
  const dispatch = useAppDispatch();
  const { data: overviewData, error: fetchError } = useAppSelector((state) => selectOperations(state).liveTvOverview);
  const { user } = useAuthContext();
  const canView = hasPermission(user, PERMISSIONS.OPERATIONS_LIVETV_VIEW);
  const canSchedule = hasPermission(user, PERMISSIONS.OPERATIONS_LIVETV_SCHEDULE_MANAGE);
  const canTakedown = hasPermission(user, PERMISSIONS.OPERATIONS_LIVETV_TAKEDOWN);
  const canCreateChannel = canSchedule || hasPermission(user, PERMISSIONS.CONTENT_CREATE);
  const canUpdateChannel = canSchedule || hasPermission(user, PERMISSIONS.CONTENT_UPDATE);
  const canDeleteChannel = canSchedule || hasPermission(user, PERMISSIONS.CONTENT_DELETE);

  const channels = overviewData?.channels?.data || [];
  const categories = overviewData?.categories?.data || [];
  const schedules = overviewData?.schedules?.data || [];
  const [probeResults, setProbeResults] = useState({});
  const [probingId, setProbingId] = useState('');
  const [probeHistoryChannel, setProbeHistoryChannel] = useState(null);
  const [probeHistory, setProbeHistory] = useState([]);
  const [probeHistoryPage, setProbeHistoryPage] = useState(0);
  const [probeHistoryTotal, setProbeHistoryTotal] = useState(0);
  const [probeHistoryLoading, setProbeHistoryLoading] = useState(false);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');
  const [busy, setBusy] = useState(false);

  // Channel CRUD dialogs
  const [channelDialogOpen, setChannelDialogOpen] = useState(false);
  const [editingChannel, setEditingChannel] = useState(null);
  const [deleteChannelTarget, setDeleteChannelTarget] = useState(null);

  // Status takedown / restore dialog
  const [statusTarget, setStatusTarget] = useState(null);

  // Program cancel dialog
  const [cancelProgramTarget, setCancelProgramTarget] = useState(null);
  const [analyticsChannel, setAnalyticsChannel] = useState(null);

  const scheduleMethods = useForm({ resolver: zodResolver(ScheduleSchema), defaultValues: emptyForm });
  const channelMethods = useForm({ resolver: zodResolver(ChannelSchema), defaultValues: emptyChannelForm });
  const statusMethods = useForm({ resolver: zodResolver(StatusReasonSchema), defaultValues: { reason: '' } });
  const cancelProgramMethods = useForm({ resolver: zodResolver(CancelProgramSchema), defaultValues: { reason: '' } });

  const refresh = useCallback(async () => {
    setError('');
    const action = await dispatch(fetchLiveTvOverview({ scheduleParams: { per_page: 100 } }));
    if (fetchLiveTvOverview.fulfilled.match(action)) {
      const nextChannels = action.payload?.channels?.data || [];
      if (!scheduleMethods.getValues('channel_id') && nextChannels[0]?.id) {
        scheduleMethods.setValue('channel_id', nextChannels[0].id);
      }
    }
  }, [dispatch, scheduleMethods]);

  useEffect(() => { if (canView) refresh(); }, [canView, refresh]);

  const createSchedule = scheduleMethods.handleSubmit(async (data) => {
    setBusy(true); setError(''); setNotice('');
    try {
      await dispatch(createLiveTvSchedule({
        ...data,
        starts_at: `${data.starts_at}:00Z`,
        ends_at: `${data.ends_at}:00Z`,
      })).unwrap();
      scheduleMethods.reset({ ...emptyForm, channel_id: data.channel_id });
      setNotice('Program added to the channel schedule.');
      await refresh();
    } catch (saveError) {
      setError(errorMessage(saveError, 'The program could not be saved.'));
    } finally { setBusy(false); }
  });

  const openCreateChannel = () => {
    setEditingChannel(null);
    channelMethods.reset({ ...emptyChannelForm, category_id: categories[0]?.id || '' });
    setChannelDialogOpen(true);
  };

  const openEditChannel = (channel) => {
    setEditingChannel(channel);
    channelMethods.reset({
      name: channel.name || '',
      name_bn: channel.name_bn || '',
      category_id: channel.category_id || categories[0]?.id || '',
      description: channel.description || '',
      access: channel.access || 'free',
      stream_type: channel.stream_type || 'HLS',
      server_url: channel.server_url || '',
      embedded: channel.embedded || '',
      poster_url: channel.poster_url || '',
      status: Boolean(channel.status),
    });
    setChannelDialogOpen(true);
  };

  const saveChannel = channelMethods.handleSubmit(async (data) => {
    setBusy(true); setError(''); setNotice('');
    try {
      const payload = {
        ...data,
        server_url: (data.server_url || '').trim() || null,
        embedded: (data.embedded || '').trim() || null,
        poster_url: (data.poster_url || '').trim() || null,
        name_bn: (data.name_bn || '').trim() || null,
        description: (data.description || '').trim() || null,
      };
      if (editingChannel) {
        await dispatch(updateLiveTvChannel({ id: editingChannel.id, payload })).unwrap();
        setNotice('Live TV channel updated.');
      } else {
        await dispatch(createLiveTvChannel(payload)).unwrap();
        setNotice('Live TV channel created.');
      }
      setChannelDialogOpen(false);
      await refresh();
    } catch (saveError) {
      setError(errorMessage(saveError, 'Channel could not be saved.'));
    } finally { setBusy(false); }
  });

  const confirmDeleteChannel = async () => {
    if (!deleteChannelTarget) return;
    setBusy(true); setError(''); setNotice('');
    try {
      await dispatch(deleteLiveTvChannel(deleteChannelTarget.id)).unwrap();
      setNotice(`Channel "${deleteChannelTarget.name}" deleted.`);
      setDeleteChannelTarget(null);
      await refresh();
    } catch (delError) {
      setError(errorMessage(delError, 'Channel could not be deleted.'));
    } finally { setBusy(false); }
  };

  const probeChannel = async (channel) => {
    setProbingId(channel.id); setError('');
    try {
      const res = await dispatch(probeLiveTvChannel(channel.id)).unwrap();
      setProbeResults((current) => ({ ...current, [channel.id]: res.data }));
    } catch (probeError) {
      setError(errorMessage(probeError, `Could not probe stream for ${channel.name}.`));
    } finally {
      setProbingId('');
    }
  };

  const loadProbeHistory = async (channel, page = 0) => {
    if (!channel) return;
    setProbeHistoryLoading(true);
    setProbeHistoryChannel(channel);
    setProbeHistoryPage(page);
    try {
      const response = await dispatch(fetchLiveTvProbeHistory({ id: channel.id, params: { page: page + 1, per_page: 20 } })).unwrap();
      setProbeHistory(response.data || []);
      setProbeHistoryTotal(response.total || 0);
    } catch (historyError) {
      setError(errorMessage(historyError, `Could not load probe history for ${channel.name}.`));
    } finally {
      setProbeHistoryLoading(false);
    }
  };

  const submitChannelStatus = statusMethods.handleSubmit(async (data) => {
    if (!statusTarget) return;
    const enabling = !statusTarget.status;
    setBusy(true); setError(''); setNotice('');
    try {
      await dispatch(updateLiveTvChannelStatus({ id: statusTarget.id, payload: { status: enabling, reason: data.reason.trim() } })).unwrap();
      setNotice(enabling ? 'Channel restored.' : 'Emergency takedown completed and audited.');
      setStatusTarget(null);
      statusMethods.reset({ reason: '' });
      await refresh();
    } catch (actionError) {
      setError(errorMessage(actionError, 'Channel status could not be changed.'));
    } finally { setBusy(false); }
  });

  const transitionProgram = async (program, status, reason = null) => {
    setBusy(true); setError(''); setNotice('');
    try {
      await dispatch(transitionLiveTvSchedule({ id: program.id, payload: { status, ...(reason ? { reason: reason.trim() } : {}) } })).unwrap();
      setNotice(`Program marked ${status}.`);
      await refresh();
    } catch (actionError) {
      setError(errorMessage(actionError, 'Program status could not be changed.'));
    } finally { setBusy(false); }
  };

  const submitCancelProgram = cancelProgramMethods.handleSubmit(async (data) => {
    if (!cancelProgramTarget) return;
    const target = cancelProgramTarget;
    const reason = data.reason.trim();
    setCancelProgramTarget(null);
    cancelProgramMethods.reset({ reason: '' });
    await transitionProgram(target, 'cancelled', reason);
  });

  return (
    <DashboardContent>
      <RbacPageHeader title="Live TV operations" description="Manage channels, probe stream reachability, and maintain UTC program schedules." />
      <Box sx={{ mb: 3 }}><SectionAnalyticsSummary domain="livetv" /></Box>
      {(error || fetchError) && <Alert severity="error" sx={{ mb: 2 }} onClose={() => { setError(''); dispatch(clearOperationsErrors()); }}>{error || fetchError}</Alert>}
      {notice && <Alert severity="success" sx={{ mb: 2 }} onClose={() => setNotice('')}>{notice}</Alert>}

      <Card sx={{ mb: 3 }}><CardContent>
        <Stack direction="row" justifyContent="space-between" alignItems="center" sx={{ mb: 2 }}>
          <Typography variant="h6">Channels</Typography>
          {canCreateChannel && <Button variant="contained" size="small" onClick={openCreateChannel}>New channel</Button>}
        </Stack>
        <Table size="small">
          <TableHead>
            <TableRow>
              <TableCell>Channel</TableCell>
              <TableCell>Schedule</TableCell>
              <TableCell>Stream configuration</TableCell>
              <TableCell>Stream probe</TableCell>
              <TableCell>Status</TableCell>
              <TableCell align="right">Actions</TableCell>
            </TableRow>
          </TableHead>
          <TableBody>
            {channels.map((channel) => {
              const probe = probeResults[channel.id];
              return (
                <TableRow key={channel.id}>
                  <TableCell>
                    <Typography fontWeight={600}>{channel.name || 'Untitled channel'}</Typography>
                    <Typography variant="caption" color="text.secondary">{channel.id}</Typography>
                  </TableCell>
                  <TableCell>{channel.schedule_count} upcoming / live entries</TableCell>
                  <TableCell>
                    <StatusChip status={channel.stream_configured ? 'active' : 'warning'} label={channel.stream_configured ? `${channel.stream_type || 'Stream'} configured` : 'Missing stream config'} />
                  </TableCell>
                  <TableCell>
                    {probe ? (
                      <Stack spacing={0.25}>
                        <Stack direction="row" spacing={0.5} alignItems="center">
                          <StatusChip status={probe.reachable ? 'healthy' : 'error'} label={probe.reachable ? `Reachable (${probe.http_status})` : `Unreachable${probe.http_status ? ` (${probe.http_status})` : ''}`} />
                          {probe.hls_manifest_detected && <Chip size="small" variant="outlined" color="info" label="HLS" />}
                        </Stack>
                        <Typography variant="caption" color="text.secondary">
                          {probe.latency_ms != null ? `${probe.latency_ms} ms · ` : ''}
                          {probe.checked_at ? new Date(probe.checked_at).toLocaleTimeString() : ''}
                        </Typography>
                      </Stack>
                    ) : (
                      <Typography variant="caption" color="text.secondary">Not probed</Typography>
                    )}
                  </TableCell>
                  <TableCell><StatusChip status={channel.status ? 'live' : 'inactive'} label={channel.status ? 'On air' : 'Off air'} /></TableCell>
                  <TableCell align="right"><RowActionsMenu>
                    <Stack direction="row" spacing={0.5} justifyContent="flex-end" flexWrap="wrap" useFlexGap>
                      <ActionButton action="inspect" disabled={busy || probingId === channel.id || !channel.stream_configured} onClick={() => probeChannel(channel)}>
                        {probingId === channel.id ? 'Probing…' : 'Probe Stream'}
                      </ActionButton>
                      <ActionButton action="history" onClick={() => loadProbeHistory(channel)}>History</ActionButton>
                      <ActionButton action="analytics" onClick={() => setAnalyticsChannel(channel)}>Analytics</ActionButton>
                      {canUpdateChannel && <ActionButton action="edit" disabled={busy} onClick={() => openEditChannel(channel)}>Edit</ActionButton>}
                      {canDeleteChannel && <ActionButton action="delete" disabled={busy} onClick={() => setDeleteChannelTarget(channel)}>Delete</ActionButton>}
                      {canTakedown && (
                        <ActionButton action={channel.status ? 'takedown' : 'restore'} disabled={busy} onClick={() => { setStatusTarget(channel); statusMethods.reset({ reason: '' }); }}>
                          {channel.status ? 'Emergency takedown' : 'Restore channel'}
                        </ActionButton>
                      )}
                    </Stack>
                  </RowActionsMenu></TableCell>
                </TableRow>
              );
            })}
            {channels.length === 0 && <TableRow><TableCell colSpan={6} align="center">No channels available.</TableCell></TableRow>}
          </TableBody>
        </Table>
      </CardContent></Card>

      <Grid container spacing={3}>
        {canSchedule && <Grid item xs={12} lg={4}><Card><CardContent><Form methods={scheduleMethods} onSubmit={createSchedule}>
          <Typography variant="h6" sx={{ mb: 2 }}>Add EPG program</Typography>
          <Stack spacing={2}>
            <Field.Select name="channel_id" label="Channel *">{channels.map((channel) => <MenuItem key={channel.id} value={channel.id}>{channel.name}</MenuItem>)}</Field.Select>
            <Field.Text name="title" label="Program title *" inputProps={{ maxLength: 180 }} />
            <Field.Text name="title_bn" label="Program title · Bangla" inputProps={{ maxLength: 180 }} />
            <Field.Select name="program_type" label="Program type">{['program', 'prayer', 'news', 'event', 'break'].map((type) => <MenuItem key={type} value={type}>{type}</MenuItem>)}</Field.Select>
            <Field.DateTimePicker name="starts_at" label="Starts at (UTC) *" valueFormat="YYYY-MM-DDTHH:mm" />
            <Field.DateTimePicker name="ends_at" label="Ends at (UTC) *" valueFormat="YYYY-MM-DDTHH:mm" />
            <Field.Text name="description" multiline minRows={2} label="Description" />
            <Button type="submit" variant="contained" disabled={busy || !channels.length}>Add to schedule</Button>
          </Stack>
        </Form></CardContent></Card></Grid>}
        <Grid item xs={12} lg={canSchedule ? 8 : 12}><Card><CardContent>
          <Stack direction="row" justifyContent="space-between" alignItems="center" sx={{ mb: 2 }}><Typography variant="h6">Electronic program guide</Typography><Button onClick={refresh}>Refresh</Button></Stack>
          <Table size="small"><TableHead><TableRow><TableCell>Program</TableCell><TableCell>Channel</TableCell><TableCell>Type</TableCell><TableCell>UTC window</TableCell><TableCell>Status</TableCell>{canSchedule && <TableCell align="right">Actions</TableCell>}</TableRow></TableHead>
            <TableBody>{schedules.map((item) => <TableRow key={item.id}><TableCell>{item.title}</TableCell><TableCell>{item.channel_name}</TableCell><TableCell>{item.program_type}</TableCell><TableCell>{dateTimeValue(item.starts_at)} – {dateTimeValue(item.ends_at)}</TableCell><TableCell><StatusChip status={item.status} /></TableCell>{canSchedule && <TableCell align="right"><RowActionsMenu><Stack direction="row" spacing={0.5} justifyContent="flex-end">{item.status === 'scheduled' && <ActionButton action="activate" disabled={busy} onClick={() => transitionProgram(item, 'live')}>Mark live</ActionButton>}{['scheduled', 'live'].includes(item.status) && <ActionButton action="cancel" disabled={busy} onClick={() => { setCancelProgramTarget(item); cancelProgramMethods.reset({ reason: '' }); }}>Cancel</ActionButton>}{item.status === 'live' && <ActionButton action="complete" disabled={busy} onClick={() => transitionProgram(item, 'completed')}>Complete</ActionButton>}</Stack></RowActionsMenu></TableCell>}</TableRow>)}
              {schedules.length === 0 && <TableRow><TableCell colSpan={canSchedule ? 6 : 5} align="center">No EPG entries have been scheduled.</TableCell></TableRow>}</TableBody>
          </Table>
        </CardContent></Card></Grid>
      </Grid>

      {/* Channel Create / Edit Dialog */}
      <Dialog open={Boolean(probeHistoryChannel)} onClose={() => setProbeHistoryChannel(null)} fullWidth maxWidth="md">
        <DialogTitle>Stream probe history · {probeHistoryChannel?.name}</DialogTitle>
        <DialogContent>
          <Alert severity="info" sx={{ mb: 2 }}>History records endpoint reachability checks. It does not confirm playback, encoder, CDN, or viewer health.</Alert>
          <Table size="small">
            <TableHead><TableRow><TableCell>Checked</TableCell><TableCell>Result</TableCell><TableCell>HTTP</TableCell><TableCell>Latency</TableCell><TableCell>Manifest</TableCell><TableCell>Operator</TableCell></TableRow></TableHead>
            <TableBody>
              {probeHistoryLoading ? <TableSkeletonRows columns={6} rows={5} hasAvatar={false} hasAction={false} statusCol={1} /> : probeHistory.map((event) => (
                <TableRow key={event.id}>
                  <TableCell>{event.checked_at ? new Date(event.checked_at).toLocaleString() : '—'}</TableCell>
                  <TableCell><StatusChip status={event.result.reachable === true ? 'healthy' : 'error'} label={event.result.reachable === true ? 'Reachable' : event.result.reachable === false ? (event.result.reason || 'Unreachable').replaceAll('_', ' ') : 'Probe unavailable'} /></TableCell>
                  <TableCell>{event.result.http_status ?? '—'}</TableCell>
                  <TableCell>{event.result.latency_ms == null ? '—' : `${event.result.latency_ms} ms`}</TableCell>
                  <TableCell>{event.result.hls_manifest_detected == null ? '—' : event.result.hls_manifest_detected ? 'HLS detected' : 'Not detected'}</TableCell>
                  <TableCell>{event.checked_by || 'Unknown operator'}</TableCell>
                </TableRow>
              ))}
              {!probeHistoryLoading && probeHistory.length === 0 && <TableRow><TableCell colSpan={6} align="center">No probe attempts are recorded for this channel.</TableCell></TableRow>}
            </TableBody>
          </Table>
          <TablePagination component="div" count={probeHistoryTotal} page={probeHistoryPage} onPageChange={(_, nextPage) => loadProbeHistory(probeHistoryChannel, nextPage)} rowsPerPage={20} rowsPerPageOptions={[20]} />
        </DialogContent>
        <DialogActions><Button onClick={() => setProbeHistoryChannel(null)}>Close</Button></DialogActions>
      </Dialog>

      <Dialog open={channelDialogOpen} onClose={() => !busy && setChannelDialogOpen(false)} fullWidth maxWidth="sm">
        <Form methods={channelMethods} onSubmit={saveChannel}>
          <DialogTitle>{editingChannel ? 'Edit Live TV channel' : 'Create Live TV channel'}</DialogTitle>
          <DialogContent>
            <Stack spacing={2} sx={{ pt: 1 }}>
              <Field.Text name="name" label="Channel name *" />
              <Field.Text name="name_bn" label="Channel name (Bangla)" />
              <Field.Select name="category_id" label="Category *">
                {categories.map((cat) => <MenuItem key={cat.id} value={cat.id}>{cat.name}</MenuItem>)}
              </Field.Select>
              <Grid container spacing={1.5}>
                <Grid item xs={6}>
                  <Field.Select name="access" label="Access">
                    <MenuItem value="free">Free</MenuItem>
                    <MenuItem value="paid">Paid</MenuItem>
                  </Field.Select>
                </Grid>
                <Grid item xs={6}>
                  <Field.Select name="stream_type" label="Stream type">
                    {['HLS', 'URL', 'Embedded', 'YouTubeLive'].map((t) => <MenuItem key={t} value={t}>{t}</MenuItem>)}
                  </Field.Select>
                </Grid>
              </Grid>
              <Field.Text name="server_url" label="Stream server URL" placeholder="https://stream.example.com/live/playlist.m3u8" />
              <Field.Text name="embedded" label="Embedded code (optional)" />
              <Field.Text name="poster_url" label="Poster URL" />
              <Field.Text name="description" multiline minRows={2} label="Description" />
              <Field.Switch name="status" label="Channel on air" />
            </Stack>
          </DialogContent>
          <DialogActions sx={{ px: 3, pb: 2.5 }}>
            <Button onClick={() => setChannelDialogOpen(false)} disabled={busy}>Cancel</Button>
            <Button type="submit" variant="contained" disabled={busy}>Save channel</Button>
          </DialogActions>
        </Form>
      </Dialog>

      {/* Channel Delete Dialog */}
      <Dialog open={Boolean(deleteChannelTarget)} onClose={() => !busy && setDeleteChannelTarget(null)} fullWidth maxWidth="xs">
        <DialogTitle>Delete Live TV channel?</DialogTitle>
        <DialogContent>
          <Typography variant="body2" color="text.secondary">
            Delete channel <strong>{deleteChannelTarget?.name}</strong>? This action cannot be undone.
          </Typography>
        </DialogContent>
        <DialogActions sx={{ px: 3, pb: 2.5 }}>
          <Button onClick={() => setDeleteChannelTarget(null)} disabled={busy}>Cancel</Button>
          <Button color="error" variant="contained" onClick={confirmDeleteChannel} disabled={busy}>Delete channel</Button>
        </DialogActions>
      </Dialog>

      {/* Channel Takedown / Restore Dialog */}
      <Dialog open={Boolean(statusTarget)} onClose={() => !busy && setStatusTarget(null)} fullWidth maxWidth="xs">
        <Form methods={statusMethods} onSubmit={submitChannelStatus}>
          <DialogTitle>{statusTarget?.status ? 'Emergency takedown' : 'Restore channel'}</DialogTitle>
          <DialogContent>
            <Stack spacing={2} sx={{ pt: 1 }}>
              <Typography variant="body2" color="text.secondary">
                {statusTarget?.status
                  ? `Immediately take "${statusTarget?.name}" offline for visitors?`
                  : `Restore "${statusTarget?.name}" to on-air status?`}
              </Typography>
              <Field.Text
                name="reason"
                autoFocus
                multiline
                minRows={2}
                label={statusTarget?.status ? 'Emergency takedown reason (min 8 chars) *' : 'Reason for restoring (min 8 chars) *'}
                helperText="Minimum 8 characters required for audit trail."
              />
            </Stack>
          </DialogContent>
          <DialogActions sx={{ px: 3, pb: 2.5 }}>
            <Button onClick={() => setStatusTarget(null)} disabled={busy}>Cancel</Button>
            <Button type="submit" color={statusTarget?.status ? 'error' : 'primary'} variant="contained" disabled={busy}>
              {statusTarget?.status ? 'Confirm takedown' : 'Restore channel'}
            </Button>
          </DialogActions>
        </Form>
      </Dialog>

      {/* Cancel Program Dialog */}
      <Dialog open={Boolean(cancelProgramTarget)} onClose={() => !busy && setCancelProgramTarget(null)} fullWidth maxWidth="xs">
        <Form methods={cancelProgramMethods} onSubmit={submitCancelProgram}>
          <DialogTitle>Cancel scheduled program</DialogTitle>
          <DialogContent>
            <Stack spacing={2} sx={{ pt: 1 }}>
              <Typography variant="body2" color="text.secondary">
                Cancel <strong>{cancelProgramTarget?.title}</strong>?
              </Typography>
              <Field.Text
                name="reason"
                autoFocus
                multiline
                minRows={2}
                label="Cancellation reason (min 5 chars) *"
              />
            </Stack>
          </DialogContent>
          <DialogActions sx={{ px: 3, pb: 2.5 }}>
            <Button onClick={() => setCancelProgramTarget(null)} disabled={busy}>Cancel</Button>
            <Button type="submit" color="error" variant="contained" disabled={busy}>
              Cancel program
            </Button>
          </DialogActions>
        </Form>
      </Dialog>

      <EntityAnalyticsDrawer
        open={Boolean(analyticsChannel)}
        onClose={() => setAnalyticsChannel(null)}
        entityType="livetv"
        entityId={analyticsChannel?.id}
        title={analyticsChannel?.name}
      />
    </DashboardContent>
  );
}
