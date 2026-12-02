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
import TableRow from '@mui/material/TableRow';
import TextField from '@mui/material/TextField';
import Typography from '@mui/material/Typography';

import { DashboardContent } from 'src/layouts/dashboard';
import { useAuthContext } from 'src/auth/hooks';
import { hasPermission } from '../permissions';
import { rbacApi } from '../api/rbac.api';
import { RbacPageHeader } from '../components/RbacPageHeader';

const emptyForm = { channel_id: '', title: '', title_bn: '', program_type: 'program', starts_at: '', ends_at: '', description: '' };
const dateTimeValue = (value) => value ? new Date(value).toISOString().slice(0, 16).replace('T', ' ') : '';

export function LiveTvOperationsPage() {
  const { user } = useAuthContext();
  const canView = hasPermission(user, 'operations.livetv.view');
  const canSchedule = hasPermission(user, 'operations.livetv.schedule.manage');
  const canTakedown = hasPermission(user, 'operations.livetv.takedown');
  const [channels, setChannels] = useState([]);
  const [schedules, setSchedules] = useState([]);
  const [form, setForm] = useState(emptyForm);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');
  const [busy, setBusy] = useState(false);

  const refresh = useCallback(async () => {
    try {
      const [channelResult, scheduleResult] = await Promise.all([rbacApi.liveTvChannels(), rbacApi.liveTvSchedules({ per_page: 100 })]);
      const nextChannels = channelResult.data || [];
      setChannels(nextChannels);
      setSchedules(scheduleResult.data || []);
      setForm((current) => ({ ...current, channel_id: current.channel_id || nextChannels[0]?.id || '' }));
    } catch (loadError) {
      setError(loadError.response?.data?.message || 'Could not load Live TV operations.');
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
      const validation = saveError.response?.data?.errors;
      setError((validation && Object.values(validation).flat()[0]) || saveError.response?.data?.message || 'The program could not be saved.');
    } finally { setBusy(false); }
  };

  const setChannelStatus = async (channel) => {
    const enabling = !channel.status;
    const reason = window.prompt(enabling ? 'Reason for restoring this channel:' : 'Emergency takedown reason (required):');
    if (!reason || reason.trim().length < 8) return;
    if (!enabling && !window.confirm(`Immediately take “${channel.name}” offline for visitors?`)) return;
    setBusy(true); setError(''); setNotice('');
    try {
      await rbacApi.updateLiveTvChannelStatus(channel.id, { status: enabling, reason: reason.trim() });
      setNotice(enabling ? 'Channel restored.' : 'Emergency takedown completed and audited.');
      await refresh();
    } catch (actionError) { setError(actionError.response?.data?.message || 'Channel status could not be changed.'); }
    finally { setBusy(false); }
  };

  const transitionProgram = async (program, status) => {
    const reason = status === 'cancelled' ? window.prompt('Reason for cancelling this program:') : null;
    if (status === 'cancelled' && (!reason || reason.trim().length < 5)) return;
    setBusy(true); setError(''); setNotice('');
    try {
      await rbacApi.transitionLiveTvSchedule(program.id, { status, ...(reason ? { reason: reason.trim() } : {}) });
      setNotice(`Program marked ${status}.`);
      await refresh();
    } catch (actionError) { setError(actionError.response?.data?.message || 'Program status could not be changed.'); }
    finally { setBusy(false); }
  };

  return <DashboardContent>
    <RbacPageHeader title="Live TV operations" description="Manage channel availability and UTC program schedules. Stream status here reflects configuration; provider-side playback health is not probed by this page." />
    {error && <Alert severity="error" sx={{ mb: 2 }}>{error}</Alert>}
    {notice && <Alert severity="success" sx={{ mb: 2 }}>{notice}</Alert>}

    <Card sx={{ mb: 3 }}><CardContent>
      <Typography variant="h6" sx={{ mb: 2 }}>Channel status</Typography>
      <Table size="small"><TableHead><TableRow><TableCell>Channel</TableCell><TableCell>Schedule</TableCell><TableCell>Stream configuration</TableCell><TableCell>Status</TableCell>{canTakedown && <TableCell align="right">Emergency action</TableCell>}</TableRow></TableHead>
        <TableBody>{channels.map((channel) => <TableRow key={channel.id}>
          <TableCell><Typography fontWeight={600}>{channel.name || 'Untitled channel'}</Typography><Typography variant="caption" color="text.secondary">{channel.id}</Typography></TableCell>
          <TableCell>{channel.schedule_count} upcoming / live entries</TableCell>
          <TableCell><Chip size="small" label={channel.stream_configured ? 'Configured' : 'Missing stream config'} color={channel.stream_configured ? 'success' : 'warning'} variant="outlined" /></TableCell>
          <TableCell><Chip size="small" label={channel.status ? 'On air' : 'Off air'} color={channel.status ? 'success' : 'default'} /></TableCell>
          {canTakedown && <TableCell align="right"><Button color={channel.status ? 'error' : 'primary'} disabled={busy} onClick={() => setChannelStatus(channel)}>{channel.status ? 'Emergency takedown' : 'Restore channel'}</Button></TableCell>}
        </TableRow>)}{channels.length === 0 && <TableRow><TableCell colSpan={canTakedown ? 5 : 4} align="center">No channels available.</TableCell></TableRow>}</TableBody>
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
          <TableBody>{schedules.map((item) => <TableRow key={item.id}><TableCell>{item.title}</TableCell><TableCell>{item.channel_name}</TableCell><TableCell>{item.program_type}</TableCell><TableCell>{dateTimeValue(item.starts_at)} – {dateTimeValue(item.ends_at)}</TableCell><TableCell><Chip size="small" label={item.status} /></TableCell>{canSchedule && <TableCell align="right">{item.status === 'scheduled' && <Button size="small" disabled={busy} onClick={() => transitionProgram(item, 'live')}>Mark live</Button>}{['scheduled', 'live'].includes(item.status) && <Button size="small" color="error" disabled={busy} onClick={() => transitionProgram(item, 'cancelled')}>Cancel</Button>}{item.status === 'live' && <Button size="small" disabled={busy} onClick={() => transitionProgram(item, 'completed')}>Complete</Button>}</TableCell>}</TableRow>)}
            {schedules.length === 0 && <TableRow><TableCell colSpan={canSchedule ? 6 : 5} align="center">No EPG entries have been scheduled.</TableCell></TableRow>}</TableBody>
        </Table>
      </CardContent></Card></Grid>
    </Grid>
  </DashboardContent>;
}
