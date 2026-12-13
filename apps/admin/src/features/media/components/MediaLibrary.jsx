'use client';

import { z as zod } from 'zod';
import { useCallback, useEffect, useState } from 'react';
import { useForm } from 'react-hook-form';
import { zodResolver } from '@hookform/resolvers/zod';
import Link from 'next/link';

import Alert from '@mui/material/Alert';
import Avatar from '@mui/material/Avatar';
import Box from '@mui/material/Box';
import Button from '@mui/material/Button';
import Card from '@mui/material/Card';
import CardContent from '@mui/material/CardContent';
import CardMedia from '@mui/material/CardMedia';
import Checkbox from '@mui/material/Checkbox';
import Dialog from '@mui/material/Dialog';
import DialogActions from '@mui/material/DialogActions';
import DialogContent from '@mui/material/DialogContent';
import DialogTitle from '@mui/material/DialogTitle';
import Grid from '@mui/material/Grid';
import IconButton from '@mui/material/IconButton';
import Menu from '@mui/material/Menu';
import MenuItem from '@mui/material/MenuItem';
import Stack from '@mui/material/Stack';
import Table from '@mui/material/Table';
import TableBody from '@mui/material/TableBody';
import TableCell from '@mui/material/TableCell';
import TableContainer from '@mui/material/TableContainer';
import TableHead from '@mui/material/TableHead';
import TablePagination from '@mui/material/TablePagination';
import TableRow from '@mui/material/TableRow';
import ToggleButton from '@mui/material/ToggleButton';
import ToggleButtonGroup from '@mui/material/ToggleButtonGroup';
import Typography from '@mui/material/Typography';

import { Form, Field } from 'src/components/hook-form';
import { Iconify } from 'src/components/iconify';
import { StatusChip, ActionButton } from 'src/components/status';
import { TableSkeletonRows, CardGridSkeleton } from 'src/components/skeletons';
import { useAppDispatch, useAppSelector } from 'src/store/hooks';
import {
  archiveMediaAsset,
  clearMediaErrors,
  createMediaSavedSearch,
  deleteMediaSavedSearch,
  fetchMediaAssets,
  fetchMediaSavedSearches,
  retryMediaAsset,
  selectMedia,
  setMediaSavedSearchSharing,
} from 'src/store/slices/mediaSlice';

const CATEGORIES = ['movie', 'episode', 'trailer', 'teaser', 'standalone_video', 'promotional_video', 'video', 'audio', 'subtitle', 'poster', 'backdrop', 'thumbnail', 'artwork', 'other'];
const STATUSES = ['uploaded', 'queued', 'processing', 'ready', 'failed'];
const QUALITY = ['pending_inspection', 'technical_failed', 'awaiting_manual_review', 'approved', 'rejected', 'reprocessing_required'];
const RESOLUTIONS = [
  { value: 'sd', label: 'SD (≤480p)' },
  { value: 'hd', label: 'HD (720p)' },
  { value: 'fhd', label: 'Full HD (1080p)' },
  { value: '4k', label: '4K / UHD (2160p)' },
];
const DEFAULT_FILTERS = { search: '', status: '', provider: '', category: '', quality_status: '', resolution: '', language: '', attached: '', uploaded_from: '', uploaded_to: '', sort: 'created_at', sort_dir: 'desc' };
const ArchiveSchema = zod.object({
  reason: zod.string().max(500).optional().default(''),
});
const SaveSearchSchema = zod.object({
  name: zod.string().trim().min(2, 'Search name must be at least 2 characters.').max(80),
  is_shared: zod.boolean().default(false),
});

function formatBytes(value) {
  const bytes = Number(value || 0);
  if (bytes < 1024) return `${bytes} B`;
  if (bytes < 1024 ** 2) return `${(bytes / 1024).toFixed(1)} KB`;
  if (bytes < 1024 ** 3) return `${(bytes / 1024 ** 2).toFixed(1)} MB`;
  return `${(bytes / 1024 ** 3).toFixed(2)} GB`;
}

function humanize(value) { return String(value || '—').replaceAll('_', ' ').replace(/\b\w/g, (char) => char.toUpperCase()); }
function sameFilters(left, right) {
  const normalize = (value) => JSON.stringify(Object.fromEntries(Object.entries(value || {}).sort(([a], [b]) => a.localeCompare(b))));
  return normalize(left) === normalize(right);
}

export function MediaLibrary({ canDelete, canRetry, canShareSearches = false, onRefresh }) {
  const dispatch = useAppDispatch();
  const { data: assetsPayload, loading, error: fetchError } = useAppSelector((state) => selectMedia(state).assets);
  const assets = assetsPayload?.data || [];
  const [applied, setApplied] = useState({});
  const [savedSearches, setSavedSearches] = useState([]);
  const [saveSearchOpen, setSaveSearchOpen] = useState(false);
  const [deleteSearchOpen, setDeleteSearchOpen] = useState(false);
  const [savedSearchError, setSavedSearchError] = useState('');
  const [savedSearchBusy, setSavedSearchBusy] = useState(false);
  const [page, setPage] = useState(0);
  const [pageSize, setPageSize] = useState(25);
  const [view, setView] = useState('table');
  const [localError, setLocalError] = useState('');
  const [notice, setNotice] = useState('');
  const [selected, setSelected] = useState([]);
  const [menu, setMenu] = useState({ anchor: null, asset: null });
  const [confirmOpen, setConfirmOpen] = useState(false);
  const meta = assetsPayload?.meta || { current_page: page + 1, last_page: 1, per_page: pageSize, total: 0 };
  const error = localError || fetchError;

  const filterMethods = useForm({
    defaultValues: {
      ...DEFAULT_FILTERS,
      sort_order: `${DEFAULT_FILTERS.sort}:${DEFAULT_FILTERS.sort_dir}`,
      saved_search_id: '',
    },
  });
  const archiveMethods = useForm({
    resolver: zodResolver(ArchiveSchema),
    defaultValues: { reason: '' },
  });
  const saveSearchMethods = useForm({
    resolver: zodResolver(SaveSearchSchema),
    defaultValues: { name: '', is_shared: false },
  });

  const selectedSavedSearch = filterMethods.watch('saved_search_id');
  const savedSearchName = saveSearchMethods.watch('name');
  const selectedSearch = savedSearches.find((item) => item.id === selectedSavedSearch);

  const load = useCallback(async (nextPage = page, nextPageSize = pageSize, nextFilters = applied) => {
    const params = Object.fromEntries(Object.entries({ ...nextFilters, page: nextPage + 1, per_page: nextPageSize }).filter(([, value]) => value !== '' && value != null));
    setSelected([]);
    await dispatch(fetchMediaAssets(params));
  }, [applied, dispatch, page, pageSize]);

  useEffect(() => {
    let active = true;
    Promise.resolve().then(() => { if (active) return load(); });
    return () => { active = false; };
  }, [load]);

  useEffect(() => {
    let active = true;
    dispatch(fetchMediaSavedSearches()).unwrap().then((response) => {
      if (active) setSavedSearches(response.data || []);
    }).catch((cause) => {
      if (active) setLocalError(typeof cause === 'string' ? cause : cause?.response?.data?.message || 'Saved media searches could not be loaded.');
    });
    return () => { active = false; };
  }, [dispatch]);

  const applyFilters = filterMethods.handleSubmit((formData) => {
    setPage(0);
    const [sort, sort_dir] = (formData.sort_order || 'created_at:desc').split(':');
    const { sort_order, saved_search_id, ...rest } = formData;
    const nextApplied = Object.fromEntries(Object.entries({ ...rest, sort, sort_dir }).filter(([, value]) => value !== ''));
    setApplied(nextApplied);
    const currentSelected = savedSearches.find((item) => item.id === saved_search_id);
    if (currentSelected && !sameFilters(nextApplied, currentSelected.filters)) {
      filterMethods.setValue('saved_search_id', '');
    }
  });

  const selectSavedSearch = (id) => {
    const saved = savedSearches.find((item) => item.id === id);
    const nextFilters = saved ? { ...DEFAULT_FILTERS, ...saved.filters } : DEFAULT_FILTERS;
    filterMethods.reset({
      ...nextFilters,
      sort_order: `${nextFilters.sort}:${nextFilters.sort_dir}`,
      saved_search_id: id,
    });
    setApplied(saved ? Object.fromEntries(Object.entries(saved.filters).filter(([, value]) => value !== '')) : {});
    setPage(0);
  };

  const saveSearch = saveSearchMethods.handleSubmit(async (formData) => {
    setSavedSearchBusy(true);
    setSavedSearchError('');
    try {
      const response = await dispatch(createMediaSavedSearch({ name: formData.name.trim(), filters: applied, is_shared: formData.is_shared })).unwrap();
      const created = response.data;
      setSavedSearches((current) => [...current, created].sort((left, right) => left.name.localeCompare(right.name)));
      filterMethods.setValue('saved_search_id', created.id);
      saveSearchMethods.reset({ name: '', is_shared: false });
      setSaveSearchOpen(false);
      setNotice(created.is_shared ? `Shared “${created.name}” with media staff.` : `Saved “${created.name}” for your account.`);
    } catch (cause) {
      setSavedSearchError(typeof cause === 'string' ? cause : cause?.response?.data?.message || Object.values(cause?.response?.data?.errors || {}).flat()[0] || 'This saved search could not be created.');
    } finally {
      setSavedSearchBusy(false);
    }
  });

  const updateSearchSharing = async () => {
    if (!selectedSearch?.owned_by_me || !canShareSearches) return;
    setSavedSearchBusy(true);
    setSavedSearchError('');
    try {
      const nextShared = !selectedSearch.is_shared;
      await dispatch(setMediaSavedSearchSharing({ id: selectedSearch.id, isShared: nextShared })).unwrap();
      setSavedSearches((current) => current.map((item) => item.id === selectedSearch.id ? { ...item, is_shared: nextShared } : item));
      setNotice(nextShared ? `“${selectedSearch.name}” is now shared with media staff.` : `“${selectedSearch.name}” is private again.`);
    } catch (cause) {
      setSavedSearchError(typeof cause === 'string' ? cause : cause?.response?.data?.message || 'Sharing could not be updated.');
    } finally {
      setSavedSearchBusy(false);
    }
  };

  const deleteSavedSearch = async () => {
    const target = savedSearches.find((item) => item.id === selectedSavedSearch);
    if (!target) return;
    setSavedSearchBusy(true);
    setSavedSearchError('');
    try {
      await dispatch(deleteMediaSavedSearch(target.id)).unwrap();
      setSavedSearches((current) => current.filter((item) => item.id !== target.id));
      filterMethods.setValue('saved_search_id', '');
      setDeleteSearchOpen(false);
      setNotice(`Deleted saved search “${target.name}”.`);
    } catch (cause) {
      setSavedSearchError(typeof cause === 'string' ? cause : cause?.response?.data?.message || 'This saved search could not be deleted.');
    } finally {
      setSavedSearchBusy(false);
    }
  };

  const archiveSelected = archiveMethods.handleSubmit(async (formData) => {
    setConfirmOpen(false);
    const results = await Promise.allSettled(selected.map((id) => dispatch(archiveMediaAsset({ id, reason: formData.reason || '' })).unwrap()));
    const archivedCount = results.filter((result) => result.status === 'fulfilled').length;
    const blockedCount = results.length - archivedCount;
    setNotice(`${archivedCount} asset${archivedCount === 1 ? '' : 's'} archived${blockedCount ? `; ${blockedCount} blocked by permissions or published-content dependencies` : ''}.`);
    archiveMethods.reset({ reason: '' });
    await load(page, pageSize, applied);
    onRefresh?.();
  });

  const retry = async (asset) => {
    try {
      const response = await dispatch(retryMediaAsset(asset.id)).unwrap();
      setNotice(response.data?.queue_available === false ? 'Retry was not accepted by the processing queue.' : `Processing retry queued for ${asset.display_name || asset.original_name}.`);
      await load();
      onRefresh?.();
    } catch (cause) { setLocalError(typeof cause === 'string' ? cause : cause?.response?.data?.message || 'Processing retry could not be queued.'); }
  };

  const toggleSelected = (id) => setSelected((current) => current.includes(id) ? current.filter((item) => item !== id) : [...current, id]);
  const allSelected = assets.length > 0 && assets.every((asset) => selected.includes(asset.id));
  const toggleAll = () => setSelected(allSelected ? [] : assets.map((asset) => asset.id));

  return (
    <Stack spacing={2.5}>
      {error && <Alert severity="error" onClose={() => { setLocalError(''); dispatch(clearMediaErrors()); }}>{error}</Alert>}
      {notice && <Alert severity="info" onClose={() => setNotice('')}>{notice}</Alert>}
      <Card><Form methods={filterMethods} onSubmit={applyFilters}><CardContent>
        <Stack spacing={2}>
          <Stack direction={{ xs: 'column', lg: 'row' }} spacing={1.25}>
            <Field.Text name="search" label="Search title, filename, or content" size="small" fullWidth={false} sx={{ flex: 2, minWidth: 220 }} />
            <Field.Select name="status" label="Status" size="small" fullWidth={false} sx={{ minWidth: 155 }}><MenuItem value="">All statuses</MenuItem>{STATUSES.map((value) => <MenuItem key={value} value={value}>{humanize(value)}</MenuItem>)}</Field.Select>
            <Field.Select name="provider" label="Provider" size="small" fullWidth={false} sx={{ minWidth: 150 }}><MenuItem value="">All providers</MenuItem><MenuItem value="local">Local / Laravel queue</MenuItem><MenuItem value="bunny">Bunny Stream</MenuItem></Field.Select>
            <Field.Select name="category" label="Category" size="small" fullWidth={false} sx={{ minWidth: 170 }}><MenuItem value="">All categories</MenuItem>{CATEGORIES.map((value) => <MenuItem key={value} value={value}>{humanize(value)}</MenuItem>)}</Field.Select>
            <Field.Select name="quality_status" label="Quality control" size="small" fullWidth={false} sx={{ minWidth: 190 }}><MenuItem value="">All QC states</MenuItem>{QUALITY.map((value) => <MenuItem key={value} value={value}>{humanize(value)}</MenuItem>)}</Field.Select>
            <Button type="submit" variant="contained" startIcon={<Iconify icon="solar:magnifer-bold" />}>Search</Button>
          </Stack>
          <Stack direction={{ xs: 'column', md: 'row' }} spacing={1.25} alignItems={{ md: 'center' }}>
            <Field.Text name="language" label="Track language" size="small" placeholder="en or bn" fullWidth={false} sx={{ width: { xs: '100%', md: 155 } }} />
            <Field.Select name="attached" label="Attachment" size="small" fullWidth={false} sx={{ minWidth: 160 }}><MenuItem value="">Any</MenuItem><MenuItem value="1">Attached</MenuItem><MenuItem value="0">Unattached</MenuItem></Field.Select>
            <Field.Select name="resolution" label="Resolution" size="small" fullWidth={false} sx={{ minWidth: 150 }}><MenuItem value="">All resolutions</MenuItem>{RESOLUTIONS.map((item) => <MenuItem key={item.value} value={item.value}>{item.label}</MenuItem>)}</Field.Select>
            <Field.DatePicker name="uploaded_from" label="Uploaded from" size="small" fullWidth={false} valueFormat="YYYY-MM-DD" />
            <Field.DatePicker name="uploaded_to" label="Uploaded to" size="small" fullWidth={false} valueFormat="YYYY-MM-DD" />
            <Field.Select name="sort_order" label="Sort by" size="small" fullWidth={false} sx={{ minWidth: 180 }}><MenuItem value="created_at:desc">Newest upload</MenuItem><MenuItem value="created_at:asc">Oldest upload</MenuItem><MenuItem value="original_name:asc">Name A–Z</MenuItem><MenuItem value="original_name:desc">Name Z–A</MenuItem><MenuItem value="size_bytes:desc">Largest</MenuItem><MenuItem value="size_bytes:asc">Smallest</MenuItem><MenuItem value="duration:desc">Longest</MenuItem><MenuItem value="duration:asc">Shortest</MenuItem><MenuItem value="status:asc">Status</MenuItem></Field.Select>
            <ToggleButtonGroup size="small" exclusive value={view} onChange={(_, value) => value && setView(value)} aria-label="Media library view">
              <ToggleButton value="table" aria-label="Table view"><Iconify icon="solar:list-bold" /></ToggleButton>
              <ToggleButton value="grid" aria-label="Grid view"><Iconify icon="solar:widget-5-bold" /></ToggleButton>
            </ToggleButtonGroup>
            {selected.length > 0 && canDelete && <Button color="error" variant="outlined" onClick={() => { archiveMethods.reset({ reason: '' }); setConfirmOpen(true); }}>Archive selected ({selected.length})</Button>}
          </Stack>
          {savedSearchError && <Alert severity="error">{savedSearchError}</Alert>}
          <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1.25} alignItems={{ sm: 'center' }}>
            <Field.Select name="saved_search_id" size="small" label="Saved searches" fullWidth={false} onChange={(event) => selectSavedSearch(event.target.value)} sx={{ minWidth: { xs: '100%', sm: 260 } }}>
              <MenuItem value="">Choose a saved search</MenuItem>
              {savedSearches.map((saved) => <MenuItem key={saved.id} value={saved.id}>{saved.name}{saved.is_shared ? ` · Shared by ${saved.owned_by_me ? 'you' : saved.owner_name}` : ''}</MenuItem>)}
            </Field.Select>
            <Button variant="outlined" disabled={!Object.keys(applied).length} onClick={() => { setSavedSearchError(''); saveSearchMethods.reset({ name: '', is_shared: false }); setSaveSearchOpen(true); }}>Save current filters</Button>
            {canShareSearches && selectedSearch?.owned_by_me && <Button disabled={savedSearchBusy} onClick={updateSearchSharing}>{selectedSearch.is_shared ? 'Make private' : 'Share with media staff'}</Button>}
            <Button color="error" disabled={!selectedSearch?.owned_by_me} onClick={() => { setSavedSearchError(''); setDeleteSearchOpen(true); }}>Delete saved search</Button>
            <Typography variant="caption" color="text.secondary">Private searches stay in your account. Shared searches are visible to staff with media access.</Typography>
          </Stack>
        </Stack>
      </CardContent></Form></Card>

      {view === 'table' ? (
        <Card><TableContainer>
          <Table size="small" aria-label="Media assets">
            <TableHead><TableRow><TableCell padding="checkbox"><Checkbox checked={allSelected} indeterminate={selected.length > 0 && !allSelected} onChange={toggleAll} inputProps={{ 'aria-label': 'Select all visible media' }} /></TableCell><TableCell>Asset</TableCell><TableCell>Metadata</TableCell><TableCell>Availability</TableCell><TableCell>Quality</TableCell><TableCell>Content</TableCell><TableCell align="right">Actions</TableCell></TableRow></TableHead>
            <TableBody>
              {loading ? (
                <TableSkeletonRows columns={7} rows={5} hasAvatar hasAction statusCol={3} />
              ) : (
                <>
                  {assets.map((asset) => (
                    <TableRow key={asset.id} hover>
                      <TableCell padding="checkbox"><Checkbox checked={selected.includes(asset.id)} onChange={() => toggleSelected(asset.id)} inputProps={{ 'aria-label': `Select ${asset.display_name || asset.original_name}` }} /></TableCell>
                      <TableCell><Stack direction="row" spacing={1.25} alignItems="center">
                        {asset.thumbnail_url ? <Avatar variant="rounded" src={asset.thumbnail_url} alt="" sx={{ width: 64, height: 42, bgcolor: 'action.hover' }} /> : <Avatar variant="rounded" sx={{ width: 64, height: 42, bgcolor: 'action.hover' }}><Iconify icon="solar:videocamera-record-bold" /></Avatar>}
                        <Box sx={{ minWidth: 0 }}><Typography variant="subtitle2" noWrap>{asset.display_name || asset.original_name}</Typography><Typography variant="caption" color="text.secondary" noWrap>{asset.original_name}</Typography><Typography variant="caption" display="block" color="text.secondary">{humanize(asset.category)} · {humanize(asset.processing_provider)} · v{asset.version} {asset.is_active_version ? '· active' : ''}</Typography></Box>
                      </Stack></TableCell>
                      <TableCell><Typography variant="body2">{formatBytes(asset.size_bytes)}</Typography><Typography variant="caption" color="text.secondary">{humanize(asset.processing_provider)} · {asset.resolution || 'Resolution pending'} · {asset.duration_seconds ? `${Math.round(asset.duration_seconds / 60)} min` : 'Duration pending'}</Typography></TableCell>
                      <TableCell><StatusChip status={asset.status} label={humanize(asset.status)} />{asset.latest_processing_job?.failure_code && <Typography variant="caption" color="error.main" display="block">{asset.latest_processing_job.failure_code}</Typography>}</TableCell>
                      <TableCell><StatusChip status={asset.quality_status} label={humanize(asset.quality_status)} /></TableCell>
                      <TableCell><Stack spacing={0.25}>{(asset.content_attachments || []).map((content) => <Typography key={`${content.type}:${content.id}`} variant="caption" noWrap>{content.title} · {humanize(content.type)}</Typography>)}{!asset.content_attachments?.length && <Typography variant="caption" color="text.secondary">Unattached</Typography>}</Stack></TableCell>
                      <TableCell align="right"><IconButton aria-label={`Actions for ${asset.display_name || asset.original_name}`} onClick={(event) => setMenu({ anchor: event.currentTarget, asset })}><Iconify icon="eva:more-vertical-fill" /></IconButton></TableCell>
                    </TableRow>
                  ))}
                  {!assets.length && <TableRow><TableCell colSpan={7}><Typography color="text.secondary" align="center" sx={{ py: 5 }}>No assets match these filters.</Typography></TableCell></TableRow>}
                </>
              )}
            </TableBody>
          </Table>
        </TableContainer><TablePagination component="div" count={meta.total || 0} page={page} rowsPerPage={pageSize} rowsPerPageOptions={[10, 25, 50, 100]} onPageChange={(_, next) => { setPage(next); }} onRowsPerPageChange={(event) => { setPageSize(Number(event.target.value)); setPage(0); }} /></Card>
      ) : loading ? (
        <CardGridSkeleton count={6} md={4} height={260} />
      ) : (
        <Grid container spacing={2}>
          {assets.map((asset) => <Grid item xs={12} sm={6} lg={4} key={asset.id}>
            <Card sx={{ height: '100%', display: 'flex', flexDirection: 'column' }}>
              {asset.thumbnail_url ? <CardMedia component="img" height="180" image={asset.thumbnail_url} alt="" onError={(event) => { event.currentTarget.style.display = 'none'; }} /> : <Stack alignItems="center" justifyContent="center" sx={{ height: 180, bgcolor: 'action.hover' }}><Iconify icon="solar:videocamera-record-bold" width={40} /></Stack>}
              <CardContent sx={{ flex: 1 }}><Stack spacing={1}>
                <Stack direction="row" justifyContent="space-between" alignItems="flex-start"><Box sx={{ minWidth: 0 }}><Typography variant="subtitle1" noWrap>{asset.display_name || asset.original_name}</Typography><Typography variant="caption" color="text.secondary" noWrap>{asset.original_name}</Typography></Box><Checkbox size="small" checked={selected.includes(asset.id)} onChange={() => toggleSelected(asset.id)} inputProps={{ 'aria-label': `Select ${asset.display_name || asset.original_name}` }} /></Stack>
                <Stack direction="row" spacing={0.75} flexWrap="wrap"><StatusChip status={asset.status} label={humanize(asset.status)} /><StatusChip status={asset.quality_status} label={humanize(asset.quality_status)} /></Stack>
                <Typography variant="body2" color="text.secondary">{humanize(asset.category)} · {humanize(asset.processing_provider)} · {formatBytes(asset.size_bytes)} · {asset.resolution || 'Resolution pending'}</Typography>
                <ActionButton action="open" component={Link} href={`/dashboard/media/assets/${asset.id}`} endIcon={<Iconify icon="solar:arrow-right-up-linear" />}>Open asset</ActionButton>
              </Stack></CardContent>
            </Card>
          </Grid>)}
          {!assets.length && <Grid item xs={12}><Card><CardContent><Typography align="center" color="text.secondary" sx={{ py: 4 }}>No assets match these filters.</Typography></CardContent></Card></Grid>}
          <Grid item xs={12}><TablePagination component="div" count={meta.total || 0} page={page} rowsPerPage={pageSize} rowsPerPageOptions={[10, 25, 50, 100]} onPageChange={(_, next) => setPage(next)} onRowsPerPageChange={(event) => { setPageSize(Number(event.target.value)); setPage(0); }} /></Grid>
        </Grid>
      )}

      <Menu anchorEl={menu.anchor} open={Boolean(menu.anchor)} onClose={() => setMenu({ anchor: null, asset: null })}>
        {menu.asset && <MenuItem component={Link} href={`/dashboard/media/assets/${menu.asset.id}`} onClick={() => setMenu({ anchor: null, asset: null })}>Open details</MenuItem>}
        {menu.asset && canRetry && menu.asset.latest_processing_job?.status === 'failed' && <MenuItem onClick={() => { const target = menu.asset; setMenu({ anchor: null, asset: null }); retry(target); }}>Retry processing</MenuItem>}
        {menu.asset && canDelete && <MenuItem onClick={() => { const target = menu.asset; setSelected([target.id]); setMenu({ anchor: null, asset: null }); archiveMethods.reset({ reason: '' }); setConfirmOpen(true); }}>Archive asset</MenuItem>}
      </Menu>

      <Dialog open={confirmOpen} onClose={() => setConfirmOpen(false)} fullWidth maxWidth="sm">
        <Form methods={archiveMethods} onSubmit={archiveSelected}>
          <DialogTitle>Archive selected media</DialogTitle>
          <DialogContent><Stack spacing={1.5} sx={{ pt: 1 }}>
            <Alert severity="warning">Published-content dependencies are checked separately for every asset. Blocked assets remain available in the library.</Alert>
            <Field.Text name="reason" multiline minRows={2} label="Archive reason (optional)" inputProps={{ maxLength: 500 }} />
          </Stack></DialogContent>
          <DialogActions><Button onClick={() => setConfirmOpen(false)}>Cancel</Button><Button type="submit" color="error" variant="contained">Archive {selected.length} asset{selected.length === 1 ? '' : 's'}</Button></DialogActions>
        </Form>
      </Dialog>

      <Dialog open={saveSearchOpen} onClose={() => !savedSearchBusy && setSaveSearchOpen(false)} fullWidth maxWidth="xs">
        <Form methods={saveSearchMethods} onSubmit={saveSearch}>
          <DialogTitle>Save media search</DialogTitle>
          <DialogContent><Stack spacing={1.5} sx={{ pt: 1 }}>
            <Typography variant="body2" color="text.secondary">Save the applied filters privately, or share them with media staff who can view the library. To replace a search, delete it and save the updated filters with the same name.</Typography>
            {savedSearchError && <Alert severity="error">{savedSearchError}</Alert>}
            <Field.Text name="name" autoFocus label="Search name *" inputProps={{ minLength: 2, maxLength: 80 }} />
            {canShareSearches && <Field.Switch name="is_shared" label="Share with media staff" />}
          </Stack></DialogContent>
          <DialogActions><Button onClick={() => setSaveSearchOpen(false)} disabled={savedSearchBusy}>Cancel</Button><Button type="submit" variant="contained" disabled={savedSearchBusy || (savedSearchName || '').trim().length < 2}>{savedSearchBusy ? 'Saving…' : 'Save search'}</Button></DialogActions>
        </Form>
      </Dialog>

      <Dialog open={deleteSearchOpen} onClose={() => !savedSearchBusy && setDeleteSearchOpen(false)} fullWidth maxWidth="xs">
        <DialogTitle>Delete saved search?</DialogTitle>
        <DialogContent><Stack spacing={1.5} sx={{ pt: 1 }}>
          {savedSearchError && <Alert severity="error">{savedSearchError}</Alert>}
          <Typography variant="body2">This removes “{savedSearches.find((item) => item.id === selectedSavedSearch)?.name}” from your saved searches. It does not change any media assets.</Typography>
        </Stack></DialogContent>
        <DialogActions><Button onClick={() => setDeleteSearchOpen(false)} disabled={savedSearchBusy}>Cancel</Button><Button color="error" variant="contained" onClick={deleteSavedSearch} disabled={savedSearchBusy}>{savedSearchBusy ? 'Deleting…' : 'Delete search'}</Button></DialogActions>
      </Dialog>
    </Stack>
  );
}
