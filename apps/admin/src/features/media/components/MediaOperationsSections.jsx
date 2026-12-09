'use client';

import { z as zod } from 'zod';
import { useCallback, useEffect, useState } from 'react';
import { useForm } from 'react-hook-form';
import { zodResolver } from '@hookform/resolvers/zod';
import Link from 'next/link';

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
import LinearProgress from '@mui/material/LinearProgress';
import MenuItem from '@mui/material/MenuItem';
import Select from '@mui/material/Select';
import Skeleton from '@mui/material/Skeleton';
import Stack from '@mui/material/Stack';
import Table from '@mui/material/Table';
import TableBody from '@mui/material/TableBody';
import TableCell from '@mui/material/TableCell';
import TablePagination from '@mui/material/TablePagination';
import TableRow from '@mui/material/TableRow';
import TableHead from '@mui/material/TableHead';
import Typography from '@mui/material/Typography';

import { Form, Field } from 'src/components/hook-form';
import { mediaApi } from '../media.api';

const QualityReviewSchema = zod.object({
  notes: zod.string().trim().min(3, 'Review notes must be at least 3 characters.').max(2000),
});
const RejectReplacementSchema = zod.object({
  reason: zod.string().trim().min(1, 'Rejection reason is required.').max(1000),
});
const ArtworkUploadSchema = zod.object({
  title: zod.string().optional().default(''),
  category: zod.string().min(1),
});

function humanize(value) { return String(value || '—').replaceAll('_', ' ').replace(/\b\w/g, (char) => char.toUpperCase()); }
function formatBytes(value) {
  const bytes = Number(value || 0);
  if (bytes < 1024) return `${bytes} B`;
  if (bytes < 1024 ** 2) return `${(bytes / 1024).toFixed(1)} KB`;
  if (bytes < 1024 ** 3) return `${(bytes / 1024 ** 2).toFixed(1)} MB`;
  return `${(bytes / 1024 ** 3).toFixed(2)} GB`;
}

export function MediaProcessingQueue({ canManage }) {
  const [jobs, setJobs] = useState([]);
  const [meta, setMeta] = useState({ current_page: 1, last_page: 1, per_page: 25, total: 0 });
  const [page, setPage] = useState(0);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');
  const filterMethods = useForm({ defaultValues: { status: '' } });
  const status = filterMethods.watch('status');

  const load = useCallback(async (nextPage = page, nextStatus = status) => {
    try {
      const response = await mediaApi.processingJobs({ page: nextPage + 1, per_page: 25, ...(nextStatus ? { status: nextStatus } : {}) });
      setError('');
      setJobs(response.data || []);
      if (response.meta) setMeta(response.meta);
    } catch (cause) { setError(cause.response?.data?.message || 'Processing jobs could not be loaded.'); }
    finally { setLoading(false); }
  }, [page, status]);

  useEffect(() => {
    let active = true;
    Promise.resolve().then(() => { if (active) return load(); });
    return () => { active = false; };
  }, [load]);
  useEffect(() => {
    const timer = window.setInterval(() => {
      if (document.visibilityState === 'visible' && jobs.some((job) => ['queued', 'processing'].includes(job.status))) load(page, status);
    }, 10000);
    return () => window.clearInterval(timer);
  }, [jobs, load, page, status]);

  const cancel = async (job) => {
    try { await mediaApi.cancelJob(job.id); await load(); }
    catch (cause) { setError(cause.response?.data?.message || 'This processing job could not be cancelled.'); }
  };

  const changePriority = async (job, priority) => {
    try { await mediaApi.updateJobPriority(job.id, priority); await load(); }
    catch (cause) { setError(cause.response?.data?.message || 'Job priority could not be updated.'); }
  };

  return <Stack spacing={2}>
    {error && <Alert severity="error">{error}</Alert>}
    {!canManage && <Alert severity="info">You can inspect queue state. The media processing permission is required to cancel jobs.</Alert>}
    <Card><CardContent><Stack direction={{ xs: 'column', sm: 'row' }} justifyContent="space-between" alignItems={{ sm: 'center' }} spacing={1.5}>
      <Box><Typography variant="h6">Processing queue</Typography><Typography variant="body2" color="text.secondary">Refreshes every 10 seconds only while active jobs exist and this page is visible.</Typography></Box>
      <Form methods={filterMethods}>
        <Field.Select
          name="status"
          size="small"
          label="Status"
          fullWidth={false}
          onChange={(event) => { setLoading(true); filterMethods.setValue('status', event.target.value); setPage(0); }}
          sx={{ minWidth: 180 }}
        >
          <MenuItem value="">All jobs</MenuItem>
          {['queued', 'processing', 'completed', 'failed', 'cancelled'].map((value) => <MenuItem value={value} key={value}>{humanize(value)}</MenuItem>)}
        </Field.Select>
      </Form>
    </Stack></CardContent></Card>
    {loading ? <Stack spacing={1}>{[0, 1, 2].map((item) => <Skeleton key={item} height={72} variant="rounded" />)}</Stack> : <Card><Table size="small">
      <TableHead><TableRow><TableCell>Asset / job</TableCell><TableCell>Status</TableCell><TableCell>Priority</TableCell><TableCell>Stage</TableCell><TableCell>Progress</TableCell><TableCell>Worker</TableCell><TableCell>Attempts</TableCell><TableCell>Failure</TableCell><TableCell align="right">Action</TableCell></TableRow></TableHead>
      <TableBody>{jobs.map((job) => <TableRow key={job.id}>
        <TableCell><Typography variant="subtitle2">{job.asset_name || `Asset ${job.asset_id}`}</Typography><Typography variant="caption" color="text.secondary">#{job.id} · {humanize(job.type)}</Typography></TableCell>
        <TableCell><Chip size="small" label={humanize(job.status)} color={job.status === 'failed' ? 'error' : job.status === 'completed' ? 'success' : 'default'} /></TableCell>
        <TableCell>
          {canManage && ['queued', 'processing'].includes(job.status) ? (
            <Select
              size="small"
              value={job.priority || 'normal'}
              onChange={(event) => changePriority(job, event.target.value)}
              sx={{ minWidth: 110 }}
            >
              {['low', 'normal', 'high', 'urgent'].map((level) => (
                <MenuItem key={level} value={level}>{humanize(level)}</MenuItem>
              ))}
            </Select>
          ) : (
            <Chip size="small" variant="outlined" label={humanize(job.priority || 'normal')} />
          )}
        </TableCell>
        <TableCell>{humanize(job.stage)}</TableCell>
        <TableCell sx={{ minWidth: 130 }}>{(() => { const progress = job.provider === 'bunny' ? job.provider_metadata?.encode_progress : job.progress; return Number.isFinite(Number(progress)) && progress !== null ? <Stack direction="row" spacing={1} alignItems="center"><LinearProgress sx={{ flex: 1 }} variant="determinate" value={Math.min(100, Number(progress))} /><Typography variant="caption">{progress}%</Typography></Stack> : <Typography variant="caption" color="text.secondary">Not reported</Typography>; })()}</TableCell>
        <TableCell>{job.worker_name || 'Waiting for worker'}</TableCell>
        <TableCell>{job.attempts} / {job.max_attempts}</TableCell>
        <TableCell><Typography variant="caption" color={job.failure_code ? 'error.main' : 'text.secondary'}>{job.failure_code || '—'}</Typography>{job.failure_message && <Typography variant="caption" display="block" color="text.secondary">{job.failure_message}</Typography>}</TableCell>
        <TableCell align="right"><Stack direction="row" justifyContent="flex-end"><Button size="small" component={Link} href={`/dashboard/media/assets/${job.asset_id}`}>Asset</Button>{canManage && ['queued', 'processing'].includes(job.status) && <Button size="small" color="error" onClick={() => cancel(job)}>Cancel</Button>}</Stack></TableCell>
      </TableRow>)}{!jobs.length && <TableRow><TableCell colSpan={9}><Typography align="center" color="text.secondary" sx={{ py: 4 }}>No processing jobs match this filter.</Typography></TableCell></TableRow>}</TableBody>
    </Table><TablePagination component="div" count={meta.total || 0} page={page} rowsPerPage={25} rowsPerPageOptions={[25]} onPageChange={(_, next) => { setLoading(true); setPage(next); }} /></Card>}
  </Stack>;
}

export function MediaQualityQueue({ onChanged }) {
  const [assets, setAssets] = useState([]);
  const [meta, setMeta] = useState({ total: 0 });
  const [page, setPage] = useState(0);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');
  const [target, setTarget] = useState(null);
  const filterMethods = useForm({ defaultValues: { status: 'awaiting_manual_review' } });
  const reviewMethods = useForm({
    resolver: zodResolver(QualityReviewSchema),
    defaultValues: { notes: '' },
  });
  const status = filterMethods.watch('status');
  const notes = reviewMethods.watch('notes');

  const load = useCallback(async () => {
    try {
      const response = await mediaApi.list({ quality_status: status, page: page + 1, per_page: 25, sort: 'created_at', sort_dir: 'asc' });
      setAssets(response.data || []);
      if (response.meta) setMeta(response.meta);
      setError('');
    } catch (cause) { setError(cause.response?.data?.message || 'Quality review items could not be loaded.'); }
    finally { setLoading(false); }
  }, [page, status]);
  useEffect(() => {
    let active = true;
    Promise.resolve().then(() => { if (active) return load(); });
    return () => { active = false; };
  }, [load]);

  const inspect = async (asset) => {
    try {
      const response = await mediaApi.quality(asset.id);
      setTarget({ ...asset, technical: response.data });
      reviewMethods.reset({ notes: asset.quality_notes || '' });
    } catch (cause) { setError(cause.response?.data?.message || 'Technical checks could not be loaded.'); }
  };
  const decide = (decision) => reviewMethods.handleSubmit(async (formData) => {
    if (!target) return;
    try {
      await mediaApi.reviewQuality(target.id, { decision, notes: formData.notes.trim() });
      setNotice(`Quality decision recorded: ${humanize(decision)}.`);
      setTarget(null);
      await load();
      onChanged?.();
    } catch (cause) { setError(cause.response?.data?.message || 'Quality decision could not be saved.'); }
  });

  return <Stack spacing={2}>
    {error && <Alert severity="error" onClose={() => setError('')}>{error}</Alert>}{notice && <Alert severity="success" onClose={() => setNotice('')}>{notice}</Alert>}
    <Card><CardContent><Stack direction={{ xs: 'column', sm: 'row' }} justifyContent="space-between" alignItems={{ sm: 'center' }} spacing={1}><Box><Typography variant="h6">Quality control</Typography><Typography variant="body2" color="text.secondary">Technical checks and manual decisions are kept separate from processing status.</Typography></Box><Form methods={filterMethods}><Field.Select name="status" size="small" label="Review state" fullWidth={false} onChange={(event) => { setLoading(true); filterMethods.setValue('status', event.target.value); setPage(0); }} sx={{ minWidth: 220 }}>{['pending_inspection', 'technical_failed', 'awaiting_manual_review', 'approved', 'rejected', 'reprocessing_required'].map((value) => <MenuItem value={value} key={value}>{humanize(value)}</MenuItem>)}</Field.Select></Form></Stack></CardContent></Card>
    {loading ? <Stack spacing={1}>{[0, 1].map((item) => <Skeleton key={item} height={82} variant="rounded" />)}</Stack> : <Card>{assets.map((asset) => <Card key={asset.id} variant="outlined" sx={{ m: 1 }}><CardContent><Stack direction={{ xs: 'column', sm: 'row' }} justifyContent="space-between" alignItems={{ sm: 'center' }} spacing={1.5}><Box><Typography variant="subtitle1">{asset.display_name || asset.original_name}</Typography><Typography variant="body2" color="text.secondary">{humanize(asset.status)} · {humanize(asset.quality_status)} · Version {asset.version}</Typography></Box><Button variant="outlined" onClick={() => inspect(asset)}>Inspect</Button></Stack></CardContent></Card>)}<TablePagination component="div" count={meta.total || 0} page={page} rowsPerPage={25} rowsPerPageOptions={[25]} onPageChange={(_, next) => { setLoading(true); setPage(next); }} /></Card>}
    {!loading && !assets.length && <Alert severity="success">No assets are currently in this review state.</Alert>}
    <Dialog open={Boolean(target)} onClose={() => setTarget(null)} fullWidth maxWidth="md">
      <Form methods={reviewMethods} onSubmit={(event) => event.preventDefault()}>
        <DialogTitle>Review {target?.display_name || target?.original_name}</DialogTitle>
        <DialogContent><Stack spacing={2} sx={{ pt: 1 }}>
          <Typography variant="subtitle2">Automated technical checks</Typography>
          <Stack direction="row" flexWrap="wrap" gap={1}>{Object.entries(target?.technical?.checks || {}).map(([key, passed]) => <Chip key={key} color={passed ? 'success' : 'error'} variant="outlined" label={`${humanize(key)}: ${passed ? 'Passed' : 'Failed'}`} />)}</Stack>
          {!target?.technical?.ready && <Alert severity="warning">Technical readiness has not passed. Approve is unavailable until every readiness check passes.</Alert>}
          <Field.Text name="notes" multiline minRows={3} label="Review notes" inputProps={{ maxLength: 2000 }} helperText="Required for audit. Approval requires a different administrator from the uploader." />
        </Stack></DialogContent>
        <DialogActions><Button onClick={() => setTarget(null)}>Close</Button><Button color="warning" disabled={(notes || '').trim().length < 3} onClick={decide('reprocess')}>Request reprocessing</Button><Button color="error" disabled={(notes || '').trim().length < 3} onClick={decide('reject')}>Reject</Button><Button variant="contained" disabled={!target?.technical?.ready || (notes || '').trim().length < 3} onClick={decide('approve')}>Approve quality</Button></DialogActions>
      </Form>
    </Dialog>
  </Stack>;
}

export function MediaStoragePage() {
  const [storage, setStorage] = useState(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');
  const load = useCallback(async () => { try { const response = await mediaApi.storage(); setStorage(response.data); } catch (cause) { setError(cause.response?.data?.message || 'Storage metrics could not be loaded.'); } finally { setLoading(false); } }, []);
  useEffect(() => {
    let active = true;
    Promise.resolve().then(() => { if (active) return load(); });
    return () => { active = false; };
  }, [load]);
  if (loading) return <Skeleton height={300} variant="rounded" />;
  return <Stack spacing={2}>{error && <Alert severity="error">{error}</Alert>}<Alert severity="info">{storage?.storage_source}</Alert>
    <Card><CardContent><Typography variant="h6">Storage inventory</Typography><Grid container spacing={2} sx={{ my: 0.5 }}><Grid item xs={12} sm={6}><Typography variant="caption" color="text.secondary">Estimated source bytes</Typography><Typography variant="h3">{formatBytes(storage?.estimated_source_bytes ?? storage?.source_bytes_estimated)}</Typography></Grid><Grid item xs={12} sm={6}><Typography variant="caption" color="text.secondary">Local private disk bytes</Typography><Typography variant="h3">{formatBytes(storage?.local_disk_bytes)}</Typography></Grid></Grid><Typography variant="body2" color="text.secondary">Source size from asset metadata and local private disk scan. External provider-reported byte totals are unavailable.</Typography><Stack direction="row" spacing={2} sx={{ mt: 2 }}><Chip label={`${storage?.incomplete_uploads ?? '—'} active upload sessions`} /><Chip label={`${storage?.unattached_assets ?? '—'} unattached assets`} /></Stack></CardContent></Card>
    <Card><CardContent><Typography variant="h6" sx={{ mb: 1 }}>Storage by category</Typography><Table size="small"><TableHead><TableRow><TableCell>Category</TableCell><TableCell align="right">Assets</TableCell><TableCell align="right">Estimated source size</TableCell></TableRow></TableHead><TableBody>{Object.entries(storage?.by_category || {}).map(([category, value]) => <TableRow key={category}><TableCell>{humanize(category)}</TableCell><TableCell align="right">{value.assets}</TableCell><TableCell align="right">{formatBytes(value.bytes_estimated)}</TableCell></TableRow>)}</TableBody></Table></CardContent></Card>
    <Card><CardContent><Typography variant="h6" sx={{ mb: 1 }}>Largest source assets</Typography><Table size="small"><TableHead><TableRow><TableCell>Asset</TableCell><TableCell>Provider disk</TableCell><TableCell>Status</TableCell><TableCell align="right">Size</TableCell></TableRow></TableHead><TableBody>{(storage?.largest_assets || []).map((asset) => <TableRow key={asset.id}><TableCell><Button component={Link} href={`/dashboard/media/assets/${asset.id}`} size="small">{asset.display_name || asset.original_name}</Button></TableCell><TableCell>{asset.disk}</TableCell><TableCell>{humanize(asset.status)}</TableCell><TableCell align="right">{formatBytes(asset.size_bytes)}</TableCell></TableRow>)}</TableBody></Table></CardContent></Card>
    <MediaOrphanCleanup />
  </Stack>;
}

export function MediaArchivePage({ canRestore }) {
  const [appliedSearch, setAppliedSearch] = useState('');
  const [items, setItems] = useState([]);
  const [meta, setMeta] = useState({ current_page: 1, last_page: 1, per_page: 25, total: 0 });
  const [page, setPage] = useState(0);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');
  const searchMethods = useForm({ defaultValues: { search: '' } });
  const load = useCallback(async (nextPage = page) => {
    setLoading(true);
    try { const response = await mediaApi.archived({ page: nextPage + 1, per_page: 25, ...(appliedSearch ? { search: appliedSearch } : {}) }); setItems(response.data || []); if (response.meta) setMeta(response.meta); setError(''); }
    catch (cause) { setError(cause.response?.data?.message || 'Archived assets could not be loaded.'); }
    finally { setLoading(false); }
  }, [appliedSearch, page]);
  useEffect(() => {
    let active = true;
    Promise.resolve().then(() => { if (active) return load(); });
    return () => { active = false; };
  }, [load]);
  const restore = async (asset) => {
    try { await mediaApi.restore(asset.id); setNotice(`${asset.display_name || asset.original_name} restored to the library. It was not published.`); await load(); }
    catch (cause) { setError(cause.response?.data?.message || 'This asset could not be restored.'); }
  };
  const handleSearch = searchMethods.handleSubmit((formData) => {
    setPage(0);
    setAppliedSearch(formData.search);
  });
  return <Stack spacing={2}>{error && <Alert severity="error">{error}</Alert>}{notice && <Alert severity="success">{notice}</Alert>}
    <Card><CardContent><Form methods={searchMethods} onSubmit={handleSearch}><Stack direction={{ xs: 'column', sm: 'row' }} spacing={1.25}><Field.Text name="search" label="Search archived assets" size="small" /><Button type="submit" variant="contained">Search</Button></Stack></Form></CardContent></Card>
    {loading ? <Skeleton height={180} variant="rounded" /> : <Card><Table size="small"><TableHead><TableRow><TableCell>Asset</TableCell><TableCell>Archived at</TableCell><TableCell>Reason</TableCell><TableCell>Uploader</TableCell><TableCell align="right">Actions</TableCell></TableRow></TableHead><TableBody>{items.map((asset) => <TableRow key={asset.id}><TableCell><Typography variant="subtitle2">{asset.display_name || asset.original_name}</Typography><Typography variant="caption" color="text.secondary">{humanize(asset.category)} · {formatBytes(asset.size_bytes)}</Typography></TableCell><TableCell>{asset.archived_at || 'Date unavailable'}</TableCell><TableCell>{asset.archive_reason || 'No reason recorded'}</TableCell><TableCell>{asset.archived_by?.name || 'Unknown'}</TableCell><TableCell align="right"><Stack direction="row" justifyContent="flex-end"><Button component={Link} href={`/dashboard/media/assets/${asset.id}`} size="small">Details</Button>{canRestore && <Button size="small" onClick={() => restore(asset)}>Restore</Button>}</Stack></TableCell></TableRow>)}{!items.length && <TableRow><TableCell colSpan={5}><Typography align="center" color="text.secondary" sx={{ py: 4 }}>No archived assets match this search.</Typography></TableCell></TableRow>}</TableBody></Table><TablePagination component="div" count={meta.total || 0} page={page} rowsPerPage={25} rowsPerPageOptions={[25]} onPageChange={(_, next) => setPage(next)} /></Card>}
  </Stack>;
}

export function AudioSubtitleAssets() {
  const [assets, setAssets] = useState([]);
  const [meta, setMeta] = useState({ total: 0 });
  const [page, setPage] = useState(0);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');
  const load = useCallback(async () => { try { const response = await mediaApi.list({ per_page: 25, page: page + 1, has_tracks: 1 }); setAssets(response.data || []); if (response.meta) setMeta(response.meta); setError(''); } catch (cause) { setError(cause.response?.data?.message || 'Track assets could not be loaded.'); } finally { setLoading(false); } }, [page]);
  useEffect(() => {
    let active = true;
    Promise.resolve().then(() => { if (active) return load(); });
    return () => { active = false; };
  }, [load]);
  return <Stack spacing={2}>{error && <Alert severity="error">{error}</Alert>}<Alert severity="info">Track changes are processed as a new rendition. The active version remains available until the new output completes.</Alert>{loading ? <Skeleton height={150} variant="rounded" /> : <Card><Table size="small"><TableHead><TableRow><TableCell>Media asset</TableCell><TableCell>Tracks</TableCell><TableCell align="right">Actions</TableCell></TableRow></TableHead><TableBody>{assets.map((asset) => <TableRow key={asset.id}><TableCell><Typography variant="subtitle2">{asset.display_name || asset.original_name}</Typography><Typography variant="caption" color="text.secondary">{humanize(asset.status)} · Version {asset.version}</Typography></TableCell><TableCell><Stack direction="row" flexWrap="wrap" gap={0.75}>{(asset.asset_tracks || []).map((track) => <Chip key={track.id} size="small" variant="outlined" label={`${track.display_name || track.language} · ${humanize(track.kind)} · ${humanize(track.role)}`} />)}</Stack></TableCell><TableCell align="right"><Button component={Link} href={`/dashboard/media/assets/${asset.id}`}>Manage tracks</Button></TableCell></TableRow>)}{!assets.length && <TableRow><TableCell colSpan={3}><Typography align="center" color="text.secondary" sx={{ py: 4 }}>No uploaded audio or subtitle tracks are currently available.</Typography></TableCell></TableRow>}</TableBody></Table><TablePagination component="div" count={meta.total || 0} page={page} rowsPerPage={25} rowsPerPageOptions={[25]} onPageChange={(_, next) => setPage(next)} /></Card>}</Stack>;
}

export function MediaReplacementApprovals({ canApprove = false }) {
  const [requests, setRequests] = useState([]);
  const [loading, setLoading] = useState(true);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');
  const [rejectTarget, setRejectTarget] = useState(null);
  const rejectMethods = useForm({
    resolver: zodResolver(RejectReplacementSchema),
    defaultValues: { reason: '' },
  });
  const rejectReason = rejectMethods.watch('reason');

  const load = useCallback(async () => {
    setLoading(true);
    try {
      const response = await mediaApi.fetchReplacementRequests();
      setRequests(response.data || []);
      setError('');
    } catch (cause) {
      setError(cause.response?.data?.message || 'Replacement requests could not be loaded.');
    } finally {
      setLoading(false);
    }
  }, []);

  useEffect(() => {
    let active = true;
    Promise.resolve().then(() => { if (active) return load(); });
    return () => { active = false; };
  }, [load]);

  const approve = async (request) => {
    setBusy(true); setError(''); setNotice('');
    try {
      await mediaApi.approveReplacement(request.id);
      setNotice('Replacement request approved.');
      await load();
    } catch (cause) {
      setError(cause.response?.data?.message || 'Replacement request could not be approved.');
    } finally {
      setBusy(false);
    }
  };

  const reject = rejectMethods.handleSubmit(async (formData) => {
    if (!rejectTarget) return;
    setBusy(true); setError(''); setNotice('');
    try {
      await mediaApi.rejectReplacement(rejectTarget.id, formData.reason.trim());
      setNotice('Replacement request rejected.');
      setRejectTarget(null);
      rejectMethods.reset({ reason: '' });
      await load();
    } catch (cause) {
      setError(cause.response?.data?.message || 'Replacement request could not be rejected.');
    } finally {
      setBusy(false);
    }
  });

  return (
    <Stack spacing={2}>
      {error && <Alert severity="error" onClose={() => setError('')}>{error}</Alert>}
      {notice && <Alert severity="success" onClose={() => setNotice('')}>{notice}</Alert>}
      <Card>
        <CardContent>
          <Typography variant="h6">Replacement approvals</Typography>
          <Typography variant="body2" color="text.secondary">
            Review proposed media replacements for published titles before live playback is updated.
          </Typography>
        </CardContent>
        {loading ? (
          <Box sx={{ p: 2 }}><Skeleton height={160} variant="rounded" /></Box>
        ) : (
          <Table size="small">
            <TableHead>
              <TableRow>
                <TableCell>Asset / Content</TableCell>
                <TableCell>Proposed version</TableCell>
                <TableCell>Requested by</TableCell>
                <TableCell>Reason</TableCell>
                <TableCell>Status</TableCell>
                <TableCell align="right">Actions</TableCell>
              </TableRow>
            </TableHead>
            <TableBody>
              {requests.map((item) => (
                <TableRow key={item.id}>
                  <TableCell>
                    <Typography variant="subtitle2">{item.asset_name || `Asset #${item.asset_id}`}</Typography>
                    {item.content_title && <Typography variant="caption" color="text.secondary">{item.content_title}</Typography>}
                  </TableCell>
                  <TableCell>v{item.version || item.proposed_version || '—'}</TableCell>
                  <TableCell>{item.requested_by?.name || item.requester_name || 'Unknown'}</TableCell>
                  <TableCell>{item.reason || '—'}</TableCell>
                  <TableCell><Chip size="small" label={humanize(item.status || 'pending')} color={item.status === 'approved' ? 'success' : item.status === 'rejected' ? 'error' : 'warning'} /></TableCell>
                  <TableCell align="right">
                    <Stack direction="row" justifyContent="flex-end" spacing={1}>
                      <Button size="small" component={Link} href={`/dashboard/media/assets/${item.asset_id}`}>Inspect</Button>
                      {canApprove && (item.status === 'pending' || !item.status) && (
                        <>
                          <Button size="small" color="success" variant="contained" disabled={busy} onClick={() => approve(item)}>Approve</Button>
                          <Button size="small" color="error" variant="outlined" disabled={busy} onClick={() => { setRejectTarget(item); rejectMethods.reset({ reason: '' }); }}>Reject</Button>
                        </>
                      )}
                    </Stack>
                  </TableCell>
                </TableRow>
              ))}
              {!requests.length && (
                <TableRow><TableCell colSpan={6}><Typography align="center" color="text.secondary" sx={{ py: 4 }}>No pending replacement requests.</Typography></TableCell></TableRow>
              )}
            </TableBody>
          </Table>
        )}
      </Card>
      <Dialog open={Boolean(rejectTarget)} onClose={() => !busy && setRejectTarget(null)} fullWidth maxWidth="sm">
        <Form methods={rejectMethods} onSubmit={reject}>
          <DialogTitle>Reject replacement request</DialogTitle>
          <DialogContent>
            <Field.Text
              name="reason"
              multiline
              minRows={3}
              label="Rejection reason *"
              inputProps={{ maxLength: 1000 }}
              sx={{ mt: 1 }}
            />
          </DialogContent>
          <DialogActions>
            <Button onClick={() => setRejectTarget(null)} disabled={busy}>Cancel</Button>
            <Button type="submit" color="error" variant="contained" disabled={busy || !(rejectReason || '').trim()}>Reject</Button>
          </DialogActions>
        </Form>
      </Dialog>
    </Stack>
  );
}

export function MediaArtworkPanel({ canUpload = false }) {
  const [items, setItems] = useState([]);
  const [file, setFile] = useState(null);
  const [loading, setLoading] = useState(true);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');

  const uploadMethods = useForm({
    resolver: zodResolver(ArtworkUploadSchema),
    defaultValues: { title: '', category: 'poster' },
  });
  const filterMethods = useForm({ defaultValues: { category: '' } });
  const category = filterMethods.watch('category');

  const load = useCallback(async () => {
    setLoading(true);
    try {
      const response = await mediaApi.fetchArtwork(category ? { category } : undefined);
      setItems(response.data || []);
      setError('');
    } catch (cause) {
      setError(cause.response?.data?.message || 'Artwork gallery could not be loaded.');
    } finally {
      setLoading(false);
    }
  }, [category]);

  useEffect(() => {
    let active = true;
    Promise.resolve().then(() => { if (active) return load(); });
    return () => { active = false; };
  }, [load]);

  const handleUpload = uploadMethods.handleSubmit(async (formData) => {
    if (!file) return;
    setBusy(true); setError(''); setNotice('');
    try {
      const body = new FormData();
      body.append('file', file, file.name);
      body.append('category', formData.category);
      if ((formData.title || '').trim()) body.append('title', formData.title.trim());
      await mediaApi.uploadArtwork(body);
      setNotice('Artwork uploaded to centralized gallery.');
      uploadMethods.reset({ title: '', category: formData.category });
      setFile(null);
      await load();
    } catch (cause) {
      setError(cause.response?.data?.message || 'Artwork upload failed.');
    } finally {
      setBusy(false);
    }
  });

  return (
    <Stack spacing={2}>
      {error && <Alert severity="error" onClose={() => setError('')}>{error}</Alert>}
      {notice && <Alert severity="success" onClose={() => setNotice('')}>{notice}</Alert>}
      {canUpload && (
        <Card>
          <Form methods={uploadMethods} onSubmit={handleUpload}>
            <CardContent>
              <Typography variant="h6" sx={{ mb: 1.5 }}>Upload centralized artwork</Typography>
              <Grid container spacing={1.5} alignItems="center">
                <Grid item xs={12} sm={4}>
                  <Field.Text name="title" size="small" label="Title / Label" />
                </Grid>
                <Grid item xs={12} sm={3}>
                  <Field.Select name="category" size="small" label="Artwork type">
                    {['poster', 'backdrop', 'thumbnail', 'artwork'].map((option) => (
                      <MenuItem key={option} value={option}>{humanize(option)}</MenuItem>
                    ))}
                  </Field.Select>
                </Grid>
                <Grid item xs={12} sm={3}>
                  <Button component="label" variant="outlined" fullWidth sx={{ height: 40 }}>
                    {file ? file.name : 'Choose image'}
                    <input type="file" hidden accept="image/*" onChange={(event) => setFile(event.target.files?.[0] || null)} />
                  </Button>
                </Grid>
                <Grid item xs={12} sm={2}>
                  <Button type="submit" variant="contained" fullWidth disabled={busy || !file} sx={{ height: 40 }}>
                    {busy ? 'Uploading…' : 'Upload'}
                  </Button>
                </Grid>
              </Grid>
            </CardContent>
          </Form>
        </Card>
      )}
      <Card>
        <CardContent>
          <Stack direction={{ xs: 'column', sm: 'row' }} justifyContent="space-between" alignItems={{ sm: 'center' }} spacing={1.5} sx={{ mb: 2 }}>
            <Box>
              <Typography variant="h6">Centralized artwork gallery</Typography>
              <Typography variant="body2" color="text.secondary">Shared posters, backdrops, and thumbnails available across catalog titles.</Typography>
            </Box>
            <Form methods={filterMethods}>
              <Field.Select name="category" size="small" label="Filter type" fullWidth={false} sx={{ minWidth: 180 }}>
                <MenuItem value="">All types</MenuItem>
                {['poster', 'backdrop', 'thumbnail', 'artwork'].map((option) => (
                  <MenuItem key={option} value={option}>{humanize(option)}</MenuItem>
                ))}
              </Field.Select>
            </Form>
          </Stack>
          {loading ? (
            <Skeleton height={220} variant="rounded" />
          ) : items.length ? (
            <Grid container spacing={2}>
              {items.map((item) => (
                <Grid item xs={12} sm={6} md={3} key={item.id || item.url}>
                  <Card variant="outlined" sx={{ height: '100%' }}>
                    <Box component="img" src={item.url || item.preview_url} alt={item.title || item.original_name || 'Artwork'} sx={{ width: '100%', height: 160, objectFit: 'cover', display: 'block', bgcolor: 'grey.900' }} />
                    <CardContent sx={{ p: 1.5 }}>
                      <Typography variant="subtitle2" noWrap>{item.title || item.original_name || 'Untitled'}</Typography>
                      <Stack direction="row" spacing={1} alignItems="center" justifyContent="space-between" sx={{ mt: 0.75 }}>
                        <Chip size="small" label={humanize(item.category || item.type || 'artwork')} />
                        <Typography variant="caption" color="text.secondary">{formatBytes(item.size_bytes)}</Typography>
                      </Stack>
                    </CardContent>
                  </Card>
                </Grid>
              ))}
            </Grid>
          ) : (
            <Typography color="text.secondary">No centralized artwork found.</Typography>
          )}
        </CardContent>
      </Card>
    </Stack>
  );
}

export function MediaAnalyticsPanel() {
  const [analytics, setAnalytics] = useState(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');

  useEffect(() => {
    let active = true;
    mediaApi.fetchMediaAnalytics()
      .then((response) => { if (active) setAnalytics(response.data || response); })
      .catch((cause) => { if (active) setError(cause.response?.data?.message || 'Media analytics could not be loaded.'); })
      .finally(() => { if (active) setLoading(false); });
    return () => { active = false; };
  }, []);

  if (loading) return <Skeleton height={260} variant="rounded" />;

  return (
    <Stack spacing={2}>
      {error && <Alert severity="error">{error}</Alert>}
      <Grid container spacing={2}>
        <Grid item xs={12} sm={4}>
          <Card><CardContent>
            <Typography variant="caption" color="text.secondary">Average processing duration</Typography>
            <Typography variant="h4">{analytics?.avg_processing_duration_seconds != null ? `${Math.round(analytics.avg_processing_duration_seconds)}s` : '—'}</Typography>
          </CardContent></Card>
        </Grid>
        <Grid item xs={12} sm={4}>
          <Card><CardContent>
            <Typography variant="caption" color="text.secondary">Total uploads (window)</Typography>
            <Typography variant="h4">{analytics?.total_uploads ?? '—'}</Typography>
          </CardContent></Card>
        </Grid>
        <Grid item xs={12} sm={4}>
          <Card><CardContent>
            <Typography variant="caption" color="text.secondary">Total jobs (window)</Typography>
            <Typography variant="h4">{analytics?.total_jobs ?? '—'}</Typography>
          </CardContent></Card>
        </Grid>
      </Grid>

      <Grid container spacing={2}>
        <Grid item xs={12} md={6}>
          <Card><CardContent>
            <Typography variant="h6" sx={{ mb: 1.5 }}>Upload &amp; job trends</Typography>
            <Table size="small">
              <TableHead><TableRow><TableCell>Period</TableCell><TableCell align="right">Uploads</TableCell><TableCell align="right">Completed</TableCell><TableCell align="right">Failed</TableCell></TableRow></TableHead>
              <TableBody>
                {(analytics?.trends || []).map((row, index) => (
                  <TableRow key={row.date || row.period || index}>
                    <TableCell>{row.date || row.period}</TableCell>
                    <TableCell align="right">{row.uploads ?? 0}</TableCell>
                    <TableCell align="right">{row.completed_jobs ?? row.completed ?? 0}</TableCell>
                    <TableCell align="right">{row.failed_jobs ?? row.failed ?? 0}</TableCell>
                  </TableRow>
                ))}
                {!(analytics?.trends || []).length && <TableRow><TableCell colSpan={4}><Typography color="text.secondary">No trend data available.</Typography></TableCell></TableRow>}
              </TableBody>
            </Table>
          </CardContent></Card>
        </Grid>
        <Grid item xs={12} md={6}>
          <Card><CardContent>
            <Typography variant="h6" sx={{ mb: 1.5 }}>Failure-code breakdown</Typography>
            <Stack direction="row" flexWrap="wrap" gap={1}>
              {Object.entries(analytics?.failure_codes || {}).map(([code, count]) => (
                <Chip key={code} color="error" variant="outlined" label={`${code}: ${count}`} />
              ))}
              {!Object.keys(analytics?.failure_codes || {}).length && <Typography color="text.secondary">No failures recorded.</Typography>}
            </Stack>
            <Typography variant="h6" sx={{ mt: 2.5, mb: 1 }}>Per-tier storage</Typography>
            <Table size="small">
              <TableHead><TableRow><TableCell>Tier</TableCell><TableCell align="right">Bytes</TableCell></TableRow></TableHead>
              <TableBody>
                {Object.entries(analytics?.storage_by_tier || {}).map(([tier, bytes]) => (
                  <TableRow key={tier}><TableCell>{humanize(tier)}</TableCell><TableCell align="right">{formatBytes(bytes)}</TableCell></TableRow>
                ))}
                {!Object.keys(analytics?.storage_by_tier || {}).length && <TableRow><TableCell colSpan={2}><Typography color="text.secondary">No per-tier storage breakdown available.</Typography></TableCell></TableRow>}
              </TableBody>
            </Table>
          </CardContent></Card>
        </Grid>
      </Grid>
    </Stack>
  );
}

export function MediaOrphanCleanup() {
  const [orphans, setOrphans] = useState(null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');

  const scan = async () => {
    setBusy(true); setError(''); setNotice('');
    try {
      const response = await mediaApi.fetchOrphans();
      setOrphans(response.data || response);
    } catch (cause) {
      setError(cause.response?.data?.message || 'Orphan scan failed.');
    } finally {
      setBusy(false);
    }
  };

  const clean = async (dryRun) => {
    if (!dryRun && !window.confirm('Permanently delete unreferenced orphan files from storage?')) return;
    setBusy(true); setError(''); setNotice('');
    try {
      const response = await mediaApi.cleanOrphans(dryRun);
      const result = response.data || response;
      setNotice(dryRun
        ? `Dry run complete: ${result.count ?? result.would_delete ?? 0} orphan file(s) would be removed (${formatBytes(result.bytes ?? result.reclaimable_bytes)}).`
        : `Cleanup complete: ${result.deleted ?? result.count ?? 0} orphan file(s) removed.`);
      if (!dryRun) await scan();
    } catch (cause) {
      setError(cause.response?.data?.message || 'Orphan cleanup failed.');
    } finally {
      setBusy(false);
    }
  };

  return (
    <Card>
      <CardContent>
        <Stack direction={{ xs: 'column', sm: 'row' }} justifyContent="space-between" alignItems={{ sm: 'center' }} spacing={1.5} sx={{ mb: 1.5 }}>
          <Box>
            <Typography variant="h6">Orphan cleanup</Typography>
            <Typography variant="body2" color="text.secondary">Scan storage for unreferenced files and run safe dry-run or permanent cleanup.</Typography>
          </Box>
          <Stack direction="row" spacing={1}>
            <Button variant="outlined" disabled={busy} onClick={scan}>Scan orphans</Button>
            <Button variant="outlined" color="warning" disabled={busy || !orphans?.items?.length} onClick={() => clean(true)}>Dry run</Button>
            <Button variant="contained" color="error" disabled={busy || !orphans?.items?.length} onClick={() => clean(false)}>Clean orphans</Button>
          </Stack>
        </Stack>
        {error && <Alert severity="error" sx={{ mb: 1.5 }}>{error}</Alert>}
        {notice && <Alert severity="success" sx={{ mb: 1.5 }}>{notice}</Alert>}
        {orphans && (
          <Table size="small">
            <TableHead><TableRow><TableCell>Path</TableCell><TableCell>Disk</TableCell><TableCell align="right">Size</TableCell></TableRow></TableHead>
            <TableBody>
              {(orphans.items || []).map((item, index) => (
                <TableRow key={item.path || index}>
                  <TableCell sx={{ wordBreak: 'break-all' }}>{item.path}</TableCell>
                  <TableCell>{item.disk || 'local'}</TableCell>
                  <TableCell align="right">{formatBytes(item.size_bytes)}</TableCell>
                </TableRow>
              ))}
              {!(orphans.items || []).length && (
                <TableRow><TableCell colSpan={3}><Typography color="text.secondary">No orphan files detected.</Typography></TableCell></TableRow>
              )}
            </TableBody>
          </Table>
        )}
      </CardContent>
    </Card>
  );
}
