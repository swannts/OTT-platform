'use client';

import { useCallback, useEffect, useState } from 'react';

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
import FormControlLabel from '@mui/material/FormControlLabel';
import Grid from '@mui/material/Grid';
import MenuItem from '@mui/material/MenuItem';
import Stack from '@mui/material/Stack';
import Switch from '@mui/material/Switch';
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
import { hasPermission } from '../permissions';
import { rbacApi } from '../api/rbac.api';
import { RbacPageHeader } from '../components/RbacPageHeader';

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
  const validation = err?.response?.data?.errors;
  return (validation && Object.values(validation).flat()[0]) || err?.response?.data?.message || fallback;
};

export function LiveTvOperationsPage() {
  const { user } = useAuthContext();
  const canView = hasPermission(user, 'operations.livetv.view');
  const canSchedule = hasPermission(user, 'operations.livetv.schedule.manage');
  const canTakedown = hasPermission(user, 'operations.livetv.takedown');
  const canCreateChannel = canSchedule || hasPermission(user, 'content.create');
  const canUpdateChannel = canSchedule || hasPermission(user, 'content.update');
  const canDeleteChannel = canSchedule || hasPermission(user, 'content.delete');

  const [channels, setChannels] = useState([]);
  const [categories, setCategories] = useState([]);
  const [schedules, setSchedules] = useState([]);
  const [probeResults, setProbeResults] = useState({});
  const [probingId, setProbingId] = useState('');
  const [probeHistoryChannel, setProbeHistoryChannel] = useState(null);
  const [probeHistory, setProbeHistory] = useState([]);
  const [probeHistoryPage, setProbeHistoryPage] = useState(0);
  const [probeHistoryTotal, setProbeHistoryTotal] = useState(0);
  const [probeHistoryLoading, setProbeHistoryLoading] = useState(false);
  const [form, setForm] = useState(emptyForm);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');
  const [busy, setBusy] = useState(false);

  // Channel CRUD dialogs
  const [channelDialogOpen, setChannelDialogOpen] = useState(false);
  const [editingChannel, setEditingChannel] = useState(null);
  const [channelForm, setChannelForm] = useState(emptyChannelForm);
  const [deleteChannelTarget, setDeleteChannelTarget] = useState(null);

  // Status takedown / restore dialog
  const [statusTarget, setStatusTarget] = useState(null);
  const [statusReason, setStatusReason] = useState('');

  // Program cancel dialog
  const [cancelProgramTarget, setCancelProgramTarget] = useState(null);
  const [cancelProgramReason, setCancelProgramReason] = useState('');

  const refresh = useCallback(async () => {
    try {
      const [channelResult, scheduleResult, categoryResult] = await Promise.all([
        rbacApi.liveTvChannels(),
        rbacApi.liveTvSchedules({ per_page: 100 }),
        rbacApi.liveTvCategories(),
      ]);
      const nextChannels = channelResult.data || [];
      setChannels(nextChannels);
      setSchedules(scheduleResult.data || []);
      setCategories(categoryResult.data || []);
      setForm((current) => ({ ...current, channel_id: current.channel_id || nextChannels[0]?.id || '' }));
    } catch (loadError) {
      setError(errorMessage(loadError, 'Could not load Live TV operations.'));
    }
  }, []);

  useEffect(() => { if (canView) refresh(); }, [canView, refresh]);

  const createSchedule = async (event) => {
    event.preventDefault();
    setBusy(true); setError(''); setNotice('');
    try {
      await rbacApi.createLiveTvSchedule({
        ...form,
        starts_at: `${form.starts_at}:00Z`,
        ends_at: `${form.ends_at}:00Z`,
      });
      setForm((current) => ({ ...emptyForm, channel_id: current.channel_id }));
      setNotice('Program added to the channel schedule.');
      await refresh();
    } catch (saveError) {
      setError(errorMessage(saveError, 'The program could not be saved.'));
    } finally { setBusy(false); }
  };

  const openCreateChannel = () => {
    setEditingChannel(null);
    setChannelForm({ ...emptyChannelForm, category_id: categories[0]?.id || '' });
    setChannelDialogOpen(true);
  };

  const openEditChannel = (channel) => {
    setEditingChannel(channel);
    setChannelForm({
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

  const saveChannel = async (event) => {
    event.preventDefault();
    setBusy(true); setError(''); setNotice('');
    try {
      const payload = {
        ...channelForm,
        server_url: channelForm.server_url.trim() || null,
        embedded: channelForm.embedded.trim() || null,
        poster_url: channelForm.poster_url.trim() || null,
        name_bn: channelForm.name_bn.trim() || null,
        description: channelForm.description.trim() || null,
      };
      if (editingChannel) {
        await rbacApi.updateLiveTvChannel(editingChannel.id, payload);
        setNotice('Live TV channel updated.');
      } else {
        await rbacApi.createLiveTvChannel(payload);
        setNotice('Live TV channel created.');
      }
      setChannelDialogOpen(false);
      await refresh();
    } catch (saveError) {
      setError(errorMessage(saveError, 'Channel could not be saved.'));
    } finally { setBusy(false); }
  };

  const confirmDeleteChannel = async () => {
    if (!deleteChannelTarget) return;
    setBusy(true); setError(''); setNotice('');
    try {
      await rbacApi.deleteLiveTvChannel(deleteChannelTarget.id);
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
      const res = await rbacApi.probeLiveTvChannel(channel.id);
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
      const response = await rbacApi.liveTvProbeHistory(channel.id, { page: page + 1, per_page: 20 });
      setProbeHistory(response.data || []);
      setProbeHistoryTotal(response.total || 0);
    } catch (historyError) {
      setError(errorMessage(historyError, `Could not load probe history for ${channel.name}.`));
    } finally {
      setProbeHistoryLoading(false);
    }
  };

  const submitChannelStatus = async (event) => {
    event.preventDefault();
    if (!statusTarget || statusReason.trim().length < 8) return;
    const enabling = !statusTarget.status;
    setBusy(true); setError(''); setNotice('');
    try {
      await rbacApi.updateLiveTvChannelStatus(statusTarget.id, { status: enabling, reason: statusReason.trim() });
      setNotice(enabling ? 'Channel restored.' : 'Emergency takedown completed and audited.');
      setStatusTarget(null);
      setStatusReason('');
      await refresh();
    } catch (actionError) {
      setError(errorMessage(actionError, 'Channel status could not be changed.'));
    } finally { setBusy(false); }
  };

  const transitionProgram = async (program, status, reason = null) => {
    setBusy(true); setError(''); setNotice('');
    try {
      await rbacApi.transitionLiveTvSchedule(program.id, { status, ...(reason ? { reason: reason.trim() } : {}) });
      setNotice(`Program marked ${status}.`);
      await refresh();
    } catch (actionError) {
      setError(errorMessage(actionError, 'Program status could not be changed.'));
    } finally { setBusy(false); }
  };

  return (
    <DashboardContent>
      <RbacPageHeader title="Live TV operations" description="Manage channels, probe stream reachability, and maintain UTC program schedules." />
      {error && <Alert severity="error" sx={{ mb: 2 }} onClose={() => setError('')}>{error}</Alert>}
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
                    <Chip size="small" label={channel.stream_configured ? `${channel.stream_type || 'Stream'} configured` : 'Missing stream config'} color={channel.stream_configured ? 'success' : 'warning'} variant="outlined" />
                  </TableCell>
                  <TableCell>
                    {probe ? (
                      <Stack spacing={0.25}>
                        <Stack direction="row" spacing={0.5} alignItems="center">
                          <Chip size="small" color={probe.reachable ? 'success' : 'error'} label={probe.reachable ? `Reachable (${probe.http_status})` : `Unreachable${probe.http_status ? ` (${probe.http_status})` : ''}`} />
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
                  <TableCell><Chip size="small" label={channel.status ? 'On air' : 'Off air'} color={channel.status ? 'success' : 'default'} /></TableCell>
                  <TableCell align="right">
                    <Stack direction="row" spacing={0.5} justifyContent="flex-end" flexWrap="wrap" useFlexGap>
                      <Button size="small" variant="outlined" disabled={busy || probingId === channel.id || !channel.stream_configured} onClick={() => probeChannel(channel)}>
                        {probingId === channel.id ? 'Probing…' : 'Probe Stream'}
                      </Button>
                      <Button size="small" onClick={() => loadProbeHistory(channel)}>History</Button>
                      {canUpdateChannel && <Button size="small" disabled={busy} onClick={() => openEditChannel(channel)}>Edit</Button>}
                      {canDeleteChannel && <Button size="small" color="error" disabled={busy} onClick={() => setDeleteChannelTarget(channel)}>Delete</Button>}
                      {canTakedown && (
                        <Button size="small" color={channel.status ? 'error' : 'primary'} disabled={busy} onClick={() => { setStatusTarget(channel); setStatusReason(''); }}>
                          {channel.status ? 'Emergency takedown' : 'Restore channel'}
                        </Button>
                      )}
                    </Stack>
                  </TableCell>
                </TableRow>
              );
            })}
            {channels.length === 0 && <TableRow><TableCell colSpan={6} align="center">No channels available.</TableCell></TableRow>}
          </TableBody>
        </Table>
      </CardContent></Card>

      <Grid container spacing={3}>
        {canSchedule && <Grid item xs={12} lg={4}><Card><CardContent component="form" onSubmit={createSchedule}>
          <Typography variant="h6" sx={{ mb: 2 }}>Add EPG program</Typography>
          <Stack spacing={2}>
            <TextField select required label="Channel" value={form.channel_id} onChange={(event) => setForm({ ...form, channel_id: event.target.value })}>{channels.map((channel) => <MenuItem key={channel.id} value={channel.id}>{channel.name}</MenuItem>)}</TextField>
            <TextField required label="Program title" value={form.title} onChange={(event) => setForm({ ...form, title: event.target.value })} inputProps={{ maxLength: 180 }} />
            <TextField label="Program title · Bangla" value={form.title_bn} onChange={(event) => setForm({ ...form, title_bn: event.target.value })} inputProps={{ maxLength: 180 }} />
            <TextField select label="Program type" value={form.program_type} onChange={(event) => setForm({ ...form, program_type: event.target.value })}>{['program', 'prayer', 'news', 'event', 'break'].map((type) => <MenuItem key={type} value={type}>{type}</MenuItem>)}</TextField>
            <TextField required type="datetime-local" label="Starts at (UTC)" InputLabelProps={{ shrink: true }} value={form.starts_at} onChange={(event) => setForm({ ...form, starts_at: event.target.value })} />
            <TextField required type="datetime-local" label="Ends at (UTC)" InputLabelProps={{ shrink: true }} value={form.ends_at} onChange={(event) => setForm({ ...form, ends_at: event.target.value })} />
            <TextField multiline minRows={2} label="Description" value={form.description} onChange={(event) => setForm({ ...form, description: event.target.value })} />
            <Button type="submit" variant="contained" disabled={busy || !channels.length}>Add to schedule</Button>
          </Stack>
        </CardContent></Card></Grid>}
        <Grid item xs={12} lg={canSchedule ? 8 : 12}><Card><CardContent>
          <Stack direction="row" justifyContent="space-between" alignItems="center" sx={{ mb: 2 }}><Typography variant="h6">Electronic program guide</Typography><Button onClick={refresh}>Refresh</Button></Stack>
          <Table size="small"><TableHead><TableRow><TableCell>Program</TableCell><TableCell>Channel</TableCell><TableCell>Type</TableCell><TableCell>UTC window</TableCell><TableCell>Status</TableCell>{canSchedule && <TableCell align="right">Actions</TableCell>}</TableRow></TableHead>
            <TableBody>{schedules.map((item) => <TableRow key={item.id}><TableCell>{item.title}</TableCell><TableCell>{item.channel_name}</TableCell><TableCell>{item.program_type}</TableCell><TableCell>{dateTimeValue(item.starts_at)} – {dateTimeValue(item.ends_at)}</TableCell><TableCell><Chip size="small" label={item.status} /></TableCell>{canSchedule && <TableCell align="right">{item.status === 'scheduled' && <Button size="small" disabled={busy} onClick={() => transitionProgram(item, 'live')}>Mark live</Button>}{['scheduled', 'live'].includes(item.status) && <Button size="small" color="error" disabled={busy} onClick={() => { setCancelProgramTarget(item); setCancelProgramReason(''); }}>Cancel</Button>}{item.status === 'live' && <Button size="small" disabled={busy} onClick={() => transitionProgram(item, 'completed')}>Complete</Button>}</TableCell>}</TableRow>)}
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
              {probeHistoryLoading ? <TableRow><TableCell colSpan={6}>Loading probe history…</TableCell></TableRow> : probeHistory.map((event) => (
                <TableRow key={event.id}>
                  <TableCell>{event.checked_at ? new Date(event.checked_at).toLocaleString() : '—'}</TableCell>
                  <TableCell><Chip size="small" label={event.result.reachable === true ? 'Reachable' : event.result.reachable === false ? (event.result.reason || 'Unreachable').replaceAll('_', ' ') : 'Probe unavailable'} color={event.result.reachable === true ? 'success' : 'error'} /></TableCell>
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
        <Box component="form" onSubmit={saveChannel}>
          <DialogTitle>{editingChannel ? 'Edit Live TV channel' : 'Create Live TV channel'}</DialogTitle>
          <DialogContent>
            <Stack spacing={2} sx={{ pt: 1 }}>
              <TextField required fullWidth label="Channel name" value={channelForm.name} onChange={(e) => setChannelForm({ ...channelForm, name: e.target.value })} />
              <TextField fullWidth label="Channel name (Bangla)" value={channelForm.name_bn} onChange={(e) => setChannelForm({ ...channelForm, name_bn: e.target.value })} />
              <TextField select required fullWidth label="Category" value={channelForm.category_id} onChange={(e) => setChannelForm({ ...channelForm, category_id: e.target.value })}>
                {categories.map((cat) => <MenuItem key={cat.id} value={cat.id}>{cat.name}</MenuItem>)}
              </TextField>
              <Grid container spacing={1.5}>
                <Grid item xs={6}>
                  <TextField select fullWidth label="Access" value={channelForm.access} onChange={(e) => setChannelForm({ ...channelForm, access: e.target.value })}>
                    <MenuItem value="free">Free</MenuItem>
                    <MenuItem value="paid">Paid</MenuItem>
                  </TextField>
                </Grid>
                <Grid item xs={6}>
                  <TextField select fullWidth label="Stream type" value={channelForm.stream_type} onChange={(e) => setChannelForm({ ...channelForm, stream_type: e.target.value })}>
                    {['HLS', 'URL', 'Embedded', 'YouTubeLive'].map((t) => <MenuItem key={t} value={t}>{t}</MenuItem>)}
                  </TextField>
                </Grid>
              </Grid>
              <TextField fullWidth label="Stream server URL" placeholder="https://stream.example.com/live/playlist.m3u8" value={channelForm.server_url} onChange={(e) => setChannelForm({ ...channelForm, server_url: e.target.value })} />
              <TextField fullWidth label="Embedded code (optional)" value={channelForm.embedded} onChange={(e) => setChannelForm({ ...channelForm, embedded: e.target.value })} />
              <TextField fullWidth label="Poster URL" value={channelForm.poster_url} onChange={(e) => setChannelForm({ ...channelForm, poster_url: e.target.value })} />
              <TextField fullWidth multiline minRows={2} label="Description" value={channelForm.description} onChange={(e) => setChannelForm({ ...channelForm, description: e.target.value })} />
              <FormControlLabel control={<Switch checked={Boolean(channelForm.status)} onChange={(e) => setChannelForm({ ...channelForm, status: e.target.checked })} />} label="Channel on air" />
            </Stack>
          </DialogContent>
          <DialogActions sx={{ px: 3, pb: 2.5 }}>
            <Button onClick={() => setChannelDialogOpen(false)} disabled={busy}>Cancel</Button>
            <Button type="submit" variant="contained" disabled={busy || !channelForm.name.trim() || !channelForm.category_id}>Save channel</Button>
          </DialogActions>
        </Box>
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
        <Box component="form" onSubmit={submitChannelStatus}>
          <DialogTitle>{statusTarget?.status ? 'Emergency takedown' : 'Restore channel'}</DialogTitle>
          <DialogContent>
            <Stack spacing={2} sx={{ pt: 1 }}>
              <Typography variant="body2" color="text.secondary">
                {statusTarget?.status
                  ? `Immediately take "${statusTarget?.name}" offline for visitors?`
                  : `Restore "${statusTarget?.name}" to on-air status?`}
              </Typography>
              <TextField
                autoFocus
                required
                fullWidth
                multiline
                minRows={2}
                label={statusTarget?.status ? 'Emergency takedown reason (min 8 chars)' : 'Reason for restoring (min 8 chars)'}
                value={statusReason}
                onChange={(e) => setStatusReason(e.target.value)}
                helperText="Minimum 8 characters required for audit trail."
              />
            </Stack>
          </DialogContent>
          <DialogActions sx={{ px: 3, pb: 2.5 }}>
            <Button onClick={() => setStatusTarget(null)} disabled={busy}>Cancel</Button>
            <Button type="submit" color={statusTarget?.status ? 'error' : 'primary'} variant="contained" disabled={busy || statusReason.trim().length < 8}>
              {statusTarget?.status ? 'Confirm takedown' : 'Restore channel'}
            </Button>
          </DialogActions>
        </Box>
      </Dialog>

      {/* Cancel Program Dialog */}
      <Dialog open={Boolean(cancelProgramTarget)} onClose={() => !busy && setCancelProgramTarget(null)} fullWidth maxWidth="xs">
        <Box
          component="form"
          onSubmit={async (event) => {
            event.preventDefault();
            if (!cancelProgramTarget || cancelProgramReason.trim().length < 5) return;
            const target = cancelProgramTarget;
            const reason = cancelProgramReason.trim();
            setCancelProgramTarget(null);
            setCancelProgramReason('');
            await transitionProgram(target, 'cancelled', reason);
          }}
        >
          <DialogTitle>Cancel scheduled program</DialogTitle>
          <DialogContent>
            <Stack spacing={2} sx={{ pt: 1 }}>
              <Typography variant="body2" color="text.secondary">
                Cancel <strong>{cancelProgramTarget?.title}</strong>?
              </Typography>
              <TextField
                autoFocus
                required
                fullWidth
                multiline
                minRows={2}
                label="Cancellation reason (min 5 chars)"
                value={cancelProgramReason}
                onChange={(e) => setCancelProgramReason(e.target.value)}
              />
            </Stack>
          </DialogContent>
          <DialogActions sx={{ px: 3, pb: 2.5 }}>
            <Button onClick={() => setCancelProgramTarget(null)} disabled={busy}>Cancel</Button>
            <Button type="submit" color="error" variant="contained" disabled={busy || cancelProgramReason.trim().length < 5}>
              Cancel program
            </Button>
          </DialogActions>
        </Box>
      </Dialog>
    </DashboardContent>
  );
}
