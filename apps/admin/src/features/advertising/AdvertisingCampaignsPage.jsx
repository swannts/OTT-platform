'use client';

import { useCallback, useEffect, useMemo, useState } from 'react';
import Alert from '@mui/material/Alert';
import Autocomplete from '@mui/material/Autocomplete';
import Button from '@mui/material/Button';
import Card from '@mui/material/Card';
import Chip from '@mui/material/Chip';
import Dialog from '@mui/material/Dialog';
import DialogActions from '@mui/material/DialogActions';
import DialogContent from '@mui/material/DialogContent';
import DialogTitle from '@mui/material/DialogTitle';
import FormControlLabel from '@mui/material/FormControlLabel';
import MenuItem from '@mui/material/MenuItem';
import Stack from '@mui/material/Stack';
import Switch from '@mui/material/Switch';
import Table from '@mui/material/Table';
import TableBody from '@mui/material/TableBody';
import TableCell from '@mui/material/TableCell';
import TableContainer from '@mui/material/TableContainer';
import TableHead from '@mui/material/TableHead';
import TablePagination from '@mui/material/TablePagination';
import TableRow from '@mui/material/TableRow';
import TextField from '@mui/material/TextField';
import Typography from '@mui/material/Typography';

import { DashboardContent } from 'src/layouts/dashboard';
import { useAuthContext } from 'src/auth/hooks';
import { hasPermission } from 'src/features/rbac/permissions';
import { RbacPageHeader } from 'src/features/rbac/components/RbacPageHeader';
import { advertisingApi } from './advertising.api';

const emptyForm = {
  name: '', type: 'pre-roll', url: '', duration: '', target_type: 'movie', target_selection: [],
  enable_skip: false, skip_after: '', frequency: '', status: true, start_date: '', end_date: '', reason: '',
};
const targetTypes = [
  { value: 'movie', label: 'Movie' }, { value: 'video', label: 'Video' }, { value: 'tvshow', label: 'Episode' },
];
const placements = [
  { value: 'pre-roll', label: 'Pre-roll' }, { value: 'mid-roll', label: 'Mid-roll' }, { value: 'post-roll', label: 'Post-roll' },
];
const errorMessage = (error) => error.response?.data?.message || 'The advertising operation could not be completed.';
const timeLabel = (value) => value ? new Date(`${value.replace(' ', 'T').replace(/Z$/, '')}Z`).toLocaleString() : '—';

export function AdvertisingCampaignsPage() {
  const { user } = useAuthContext();
  const canView = hasPermission(user, 'advertising.campaigns.view');
  const canManage = hasPermission(user, 'advertising.campaigns.manage');
  const canApprove = hasPermission(user, 'advertising.campaigns.approve');
  const [campaigns, setCampaigns] = useState([]);
  const [revisions, setRevisions] = useState([]);
  const [targetOptions, setTargetOptions] = useState([]);
  const [campaignPage, setCampaignPage] = useState(0);
  const [revisionPage, setRevisionPage] = useState(0);
  const [campaignTotal, setCampaignTotal] = useState(0);
  const [revisionTotal, setRevisionTotal] = useState(0);
  const [search, setSearch] = useState('');
  const [appliedSearch, setAppliedSearch] = useState('');
  const [targetSearch, setTargetSearch] = useState('');
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');
  const [editorOpen, setEditorOpen] = useState(false);
  const [form, setForm] = useState(emptyForm);
  const [campaignPublicId, setCampaignPublicId] = useState(null);
  const [revisionId, setRevisionId] = useState(null);
  const [review, setReview] = useState(null);
  const [pause, setPause] = useState(null);

  const load = useCallback(async () => {
    if (!canView) return;
    setLoading(true); setError('');
    try {
      const [campaignResult, revisionResult] = await Promise.all([
        advertisingApi.campaigns({ page: campaignPage + 1, per_page: 10, search: appliedSearch || undefined }),
        advertisingApi.revisions({ page: revisionPage + 1, per_page: 10 }),
      ]);
      setCampaigns(campaignResult.data || []); setCampaignTotal(campaignResult.total || 0);
      setRevisions(revisionResult.data || []); setRevisionTotal(revisionResult.total || 0);
    } catch (cause) { setError(errorMessage(cause)); }
    finally { setLoading(false); }
  }, [appliedSearch, canView, campaignPage, revisionPage]);

  useEffect(() => { load(); }, [load]);
  useEffect(() => {
    if (!canManage || !form.target_type) return;
    let active = true;
    advertisingApi.targets({ type: form.target_type, search: targetSearch || undefined, per_page: 50 })
      .then((result) => { if (active) setTargetOptions(result.data || []); })
      .catch((cause) => { if (active) setError(errorMessage(cause)); });
    return () => { active = false; };
  }, [canManage, form.target_type, targetSearch]);

  const openCreate = () => { setCampaignPublicId(null); setRevisionId(null); setForm(emptyForm); setEditorOpen(true); setError(''); };
  const openCampaign = (campaign) => {
    setCampaignPublicId(campaign.public_id); setRevisionId(null);
    setForm({ ...campaign, target_selection: campaign.target_selection || [], reason: '' });
    setEditorOpen(true); setError('');
  };
  const openRevision = (revision) => {
    setCampaignPublicId(revision.campaign_public_id); setRevisionId(revision.id);
    setForm({ ...emptyForm, ...revision.snapshot, target_selection: revision.snapshot.target_selection || [], reason: '' });
    setEditorOpen(true); setError('');
  };

  const saveDraft = async (event) => {
    event.preventDefault(); setError(''); setNotice('');
    const payload = { ...form, reason: form.reason.trim(), target_selection: form.target_selection.map(String) };
    try {
      if (revisionId) await advertisingApi.updateRevision(revisionId, payload);
      else await advertisingApi.createRevision({ ...payload, campaign_public_id: campaignPublicId || undefined });
      setEditorOpen(false); setNotice('Campaign draft saved. Submit it for independent approval before it changes delivery.'); await load();
    } catch (cause) { setError(errorMessage(cause)); }
  };
  const submitRevision = async (revision) => {
    try { await advertisingApi.submit(revision.id); setNotice('Campaign revision submitted for review.'); await load(); }
    catch (cause) { setError(errorMessage(cause)); }
  };
  const decide = async (event) => {
    event.preventDefault(); if (!review) return;
    try {
      if (review.decision === 'approve') await advertisingApi.approve(review.id, { review_note: review.note || undefined });
      else await advertisingApi.reject(review.id, { review_note: review.note });
      setReview(null); setNotice(review.decision === 'approve' ? 'Campaign change approved and published.' : 'Campaign revision rejected with feedback.'); await load();
    } catch (cause) { setError(errorMessage(cause)); }
  };
  const pauseCampaign = async (event) => {
    event.preventDefault(); if (!pause) return;
    try { await advertisingApi.pause(pause.public_id, { reason: pause.reason }); setPause(null); setNotice('Campaign paused immediately and recorded in the audit log.'); await load(); }
    catch (cause) { setError(errorMessage(cause)); }
  };

  const selectedTargets = useMemo(() => {
    const selected = (form.target_selection || []).map(String);
    const known = new Set(targetOptions.map((target) => String(target.id)));
    return [...targetOptions.filter((target) => selected.includes(String(target.id))), ...selected.filter((id) => !known.has(id)).map((id) => ({ id, name: `Catalog item ${id}` }))];
  }, [form.target_selection, targetOptions]);

  return (
    <DashboardContent>
      <RbacPageHeader title="Advertising operations" description="Manage player-supported VAST campaigns with reviewed changes and auditable emergency pauses." />
      <Stack spacing={2}>
        {error && <Alert severity="error">{error}</Alert>}{notice && <Alert severity="success">{notice}</Alert>}
        {!canView ? <Alert severity="warning">You do not have permission to view advertising campaigns.</Alert> : <>
          <Card sx={{ p: 2.5 }}>
            <Stack direction={{ xs: 'column', sm: 'row' }} justifyContent="space-between" spacing={2} sx={{ mb: 2 }}>
              <div><Typography variant="h6">VAST campaigns</Typography><Typography variant="body2" color="text.secondary">Delivery supports pre-roll, mid-roll and post-roll targeting for movies, videos and episodes.</Typography></div>
              <Stack direction="row" spacing={1}><TextField size="small" label="Search campaigns" value={search} onChange={(event) => setSearch(event.target.value)} onKeyDown={(event) => { if (event.key === 'Enter') { setCampaignPage(0); setAppliedSearch(search.trim()); } }} /><Button variant="outlined" onClick={() => { setCampaignPage(0); setAppliedSearch(search.trim()); }}>Search</Button>{canManage && <Button variant="contained" onClick={openCreate}>Create campaign</Button>}</Stack>
            </Stack>
            {loading ? <Typography color="text.secondary">Loading campaigns…</Typography> : campaigns.length === 0 ? <Alert severity="info">No campaigns match this search.</Alert> : <TableContainer><Table size="small"><TableHead><TableRow><TableCell>Campaign</TableCell><TableCell>Placement</TableCell><TableCell>Target</TableCell><TableCell>Schedule</TableCell><TableCell>Status</TableCell><TableCell align="right">Actions</TableCell></TableRow></TableHead><TableBody>{campaigns.map((campaign) => <TableRow key={campaign.public_id}><TableCell><Typography variant="body2" fontWeight={600}>{campaign.name}</Typography><Typography variant="caption" color="text.secondary">{campaign.target_selection.length} selected catalog items</Typography></TableCell><TableCell>{campaign.type}</TableCell><TableCell>{campaign.target_type}</TableCell><TableCell>{campaign.start_date || 'Open'} – {campaign.end_date || 'Open'}</TableCell><TableCell><Chip size="small" color={campaign.status ? 'success' : 'default'} label={campaign.status ? 'Active' : 'Paused'} /></TableCell><TableCell align="right">{canManage && <><Button size="small" onClick={() => openCampaign(campaign)}>Propose edit</Button>{campaign.status && <Button size="small" color="error" onClick={() => setPause({ public_id: campaign.public_id, name: campaign.name, reason: '' })}>Pause</Button>}</>}</TableCell></TableRow>)}</TableBody></Table></TableContainer>}
            <TablePagination component="div" count={campaignTotal} page={campaignPage} onPageChange={(_, value) => setCampaignPage(value)} rowsPerPage={10} rowsPerPageOptions={[10]} />
          </Card>
          <Card sx={{ p: 2.5 }}>
            <Typography variant="h6" sx={{ mb: 2 }}>Campaign change review</Typography>
            {revisions.length === 0 ? <Alert severity="info">No campaign revisions are waiting in the review history.</Alert> : <TableContainer><Table size="small"><TableHead><TableRow><TableCell>Campaign</TableCell><TableCell>Change</TableCell><TableCell>Status</TableCell><TableCell>Submitted</TableCell><TableCell>Reason / review note</TableCell><TableCell align="right">Actions</TableCell></TableRow></TableHead><TableBody>{revisions.map((revision) => <TableRow key={revision.id}><TableCell>{revision.snapshot.name}</TableCell><TableCell>{revision.operation}</TableCell><TableCell><Chip size="small" label={revision.status.replaceAll('_', ' ')} color={revision.status === 'published' ? 'success' : revision.status === 'rejected' ? 'error' : 'default'} /></TableCell><TableCell>{timeLabel(revision.submitted_at)}</TableCell><TableCell>{revision.review_note || revision.change_reason}</TableCell><TableCell align="right">{canManage && ['draft', 'rejected'].includes(revision.status) && <><Button size="small" onClick={() => openRevision(revision)}>Edit</Button><Button size="small" onClick={() => submitRevision(revision)}>Submit</Button></>}{canApprove && revision.status === 'pending_approval' && <><Button size="small" color="error" onClick={() => setReview({ id: revision.id, decision: 'reject', note: '' })}>Reject</Button><Button size="small" color="success" onClick={() => setReview({ id: revision.id, decision: 'approve', note: '' })}>Approve</Button></>}</TableCell></TableRow>)}</TableBody></Table></TableContainer>}
            <TablePagination component="div" count={revisionTotal} page={revisionPage} onPageChange={(_, value) => setRevisionPage(value)} rowsPerPage={10} rowsPerPageOptions={[10]} />
          </Card>
        </>}
      </Stack>

      <Dialog open={editorOpen} onClose={() => setEditorOpen(false)} fullWidth maxWidth="md"><form onSubmit={saveDraft}><DialogTitle>{revisionId ? 'Edit campaign draft' : campaignPublicId ? 'Propose campaign change' : 'Create VAST campaign'}</DialogTitle><DialogContent><Stack spacing={2} sx={{ pt: 1 }}>
        <Alert severity="info">Changes stay in draft until an independent reviewer approves them. Emergency pause takes effect immediately and is audited.</Alert>
        <TextField required label="Campaign name" value={form.name} onChange={(event) => setForm({ ...form, name: event.target.value })} inputProps={{ maxLength: 255 }} />
        <TextField select required label="Placement" value={form.type} onChange={(event) => setForm({ ...form, type: event.target.value })}>{placements.map((item) => <MenuItem key={item.value} value={item.value}>{item.label}</MenuItem>)}</TextField>
        <TextField required label="VAST tag URL" type="url" value={form.url} onChange={(event) => setForm({ ...form, url: event.target.value })} inputProps={{ maxLength: 2048 }} />
        <Stack direction={{ xs: 'column', sm: 'row' }} spacing={2}>
          <TextField select required fullWidth label="Target type" value={form.target_type} onChange={(event) => setForm({ ...form, target_type: event.target.value, target_selection: [] })}>{targetTypes.map((item) => <MenuItem key={item.value} value={item.value}>{item.label}</MenuItem>)}</TextField>
          <Autocomplete multiple fullWidth options={targetOptions} value={selectedTargets} getOptionLabel={(option) => option.name || `Catalog item ${option.id}`} isOptionEqualToValue={(option, value) => String(option.id) === String(value.id)} onInputChange={(_, value) => setTargetSearch(value)} onChange={(_, values) => setForm({ ...form, target_selection: values.map((value) => String(value.id)) })} renderInput={(params) => <TextField {...params} required={!form.target_selection.length} label="Target catalog items" placeholder="Search title" />} />
        </Stack>
        <Stack direction={{ xs: 'column', sm: 'row' }} spacing={2}>
          <TextField fullWidth label="Duration (mm:ss)" value={form.duration || ''} onChange={(event) => setForm({ ...form, duration: event.target.value })} placeholder="00:30" />
          <TextField fullWidth type="date" label="Starts on" value={form.start_date || ''} onChange={(event) => setForm({ ...form, start_date: event.target.value })} InputLabelProps={{ shrink: true }} />
          <TextField fullWidth type="date" label="Ends on" value={form.end_date || ''} onChange={(event) => setForm({ ...form, end_date: event.target.value })} InputLabelProps={{ shrink: true }} />
        </Stack>
        <Stack direction={{ xs: 'column', sm: 'row' }} spacing={2}>
          <FormControlLabel control={<Switch checked={Boolean(form.enable_skip)} onChange={(event) => setForm({ ...form, enable_skip: event.target.checked })} />} label="Allow skip" />
          {form.enable_skip && <TextField fullWidth required label="Skip after (mm:ss)" value={form.skip_after || ''} onChange={(event) => setForm({ ...form, skip_after: event.target.value })} placeholder="00:05" />}
          <FormControlLabel control={<Switch checked={Boolean(form.status)} onChange={(event) => setForm({ ...form, status: event.target.checked })} />} label="Active after approval" />
        </Stack>
        <TextField required multiline minRows={2} label="Change reason" value={form.reason} onChange={(event) => setForm({ ...form, reason: event.target.value })} inputProps={{ maxLength: 1000 }} />
      </Stack></DialogContent><DialogActions><Button onClick={() => setEditorOpen(false)}>Cancel</Button><Button type="submit" variant="contained">Save draft</Button></DialogActions></form></Dialog>
      <Dialog open={Boolean(review)} onClose={() => setReview(null)} fullWidth maxWidth="sm"><form onSubmit={decide}><DialogTitle>{review?.decision === 'approve' ? 'Approve and publish campaign' : 'Reject campaign change'}</DialogTitle><DialogContent><TextField required={review?.decision === 'reject'} fullWidth multiline minRows={2} sx={{ mt: 1 }} label={review?.decision === 'reject' ? 'Required reviewer feedback' : 'Reviewer note (optional)'} value={review?.note || ''} onChange={(event) => setReview({ ...review, note: event.target.value })} inputProps={{ maxLength: 1000 }} /></DialogContent><DialogActions><Button onClick={() => setReview(null)}>Cancel</Button><Button type="submit" variant="contained">Confirm</Button></DialogActions></form></Dialog>
      <Dialog open={Boolean(pause)} onClose={() => setPause(null)} fullWidth maxWidth="sm"><form onSubmit={pauseCampaign}><DialogTitle>Pause {pause?.name}</DialogTitle><DialogContent><Alert severity="warning" sx={{ mb: 2 }}>Pausing stops this VAST campaign from being returned to the player.</Alert><TextField required fullWidth multiline minRows={2} label="Reason for pause" value={pause?.reason || ''} onChange={(event) => setPause({ ...pause, reason: event.target.value })} inputProps={{ maxLength: 1000 }} /></DialogContent><DialogActions><Button onClick={() => setPause(null)}>Cancel</Button><Button type="submit" color="error" variant="contained">Pause campaign</Button></DialogActions></form></Dialog>
    </DashboardContent>
  );
}
