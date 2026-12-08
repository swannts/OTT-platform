'use client';

import { useCallback, useEffect, useState } from 'react';
import Alert from '@mui/material/Alert';
import Button from '@mui/material/Button';
import Card from '@mui/material/Card';
import CardContent from '@mui/material/CardContent';
import Checkbox from '@mui/material/Checkbox';
import Chip from '@mui/material/Chip';
import Dialog from '@mui/material/Dialog';
import DialogActions from '@mui/material/DialogActions';
import DialogContent from '@mui/material/DialogContent';
import DialogTitle from '@mui/material/DialogTitle';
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
import { RbacPageHeader } from './RbacPageHeader';

const typeOptions = [
  { value: 'entertainment', label: 'Movies and series' },
  { value: 'episode', label: 'Episodes' },
  { value: 'video', label: 'Standalone videos' },
];

const messageOf = (error, fallback) => error?.response?.data?.message || Object.values(error?.response?.data?.errors || {}).flat()[0] || fallback;
const labelOf = (value) => String(value || '').replaceAll('_', ' ').replace(/\b\w/g, (letter) => letter.toUpperCase());

export function ContentArchivePage() {
  const { user } = useAuthContext();
  const canArchive = hasPermission(user, 'content.archive');
  const canRestore = hasPermission(user, 'content.archive.restore');
  const [contentType, setContentType] = useState('entertainment');
  const [searchText, setSearchText] = useState('');
  const [searchResults, setSearchResults] = useState([]);
  const [selectedIds, setSelectedIds] = useState([]);
  const [archives, setArchives] = useState([]);
  const [archiveTypeFilter, setArchiveTypeFilter] = useState('');
  const [page, setPage] = useState(0);
  const [meta, setMeta] = useState({ last_page: 1, total: 0 });
  const [loading, setLoading] = useState(false);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');
  const [action, setAction] = useState(null);
  const [actionError, setActionError] = useState('');
  const [reason, setReason] = useState('');

  const loadArchives = useCallback(async (nextPage = page, type = archiveTypeFilter) => {
    setLoading(true);
    try {
      const response = await rbacApi.listContentArchives({ page: nextPage + 1, per_page: 20, ...(type ? { content_type: type } : {}) });
      setArchives(response.data || []);
      setMeta(response.meta || { last_page: 1, total: 0 });
      setError('');
    } catch (cause) {
      setError(messageOf(cause, 'Archived content could not be loaded.'));
    } finally {
      setLoading(false);
    }
  }, [archiveTypeFilter, page]);

  useEffect(() => { loadArchives(); }, [loadArchives]);

  const search = async (event) => {
    event.preventDefault();
    if (searchText.trim().length < 2) {
      setError('Enter at least two characters to search published content.');
      return;
    }
    setLoading(true);
    setError('');
    try {
      const response = await rbacApi.searchArchiveableContent({ content_type: contentType, search: searchText.trim() });
      setSearchResults(response.data || []);
      setSelectedIds([]);
    } catch (cause) {
      setError(messageOf(cause, 'Published content could not be searched.'));
    } finally {
      setLoading(false);
    }
  };

  const beginAction = (kind, record) => {
    setAction({ kind, record });
    setActionError('');
    setReason('');
  };

  const performAction = async (event) => {
    event.preventDefault();
    if (reason.trim().length < 8) {
      setActionError('Provide a reason with at least eight characters.');
      return;
    }
    setBusy(true);
    setError('');
    setNotice('');
    try {
      if (action.kind === 'archive') {
        await rbacApi.archiveContent(action.record.content_type, action.record.id, { reason: reason.trim() });
        setSearchResults((current) => current.filter((item) => item.id !== action.record.id));
        setSelectedIds((current) => current.filter((id) => id !== action.record.id));
        setNotice('Content archived. It is no longer published.');
      } else if (action.kind === 'archive-many') {
        await rbacApi.archiveContentMany(action.record.content_type, { content_ids: action.record.items.map((item) => item.id), reason: reason.trim() });
        const selected = new Set(action.record.items.map((item) => item.id));
        setSearchResults((current) => current.filter((item) => !selected.has(item.id)));
        setSelectedIds([]);
        setNotice(`${action.record.items.length} titles were archived together. They are no longer published.`);
      } else {
        await rbacApi.restoreArchivedContent(action.record.id, { reason: reason.trim() });
        setPage(0);
        setNotice('Content restored as an unpublished draft. Submit and approve it again before publication.');
      }
      setAction(null);
      await loadArchives(action.kind === 'restore' ? 0 : page);
    } catch (cause) {
      setActionError(messageOf(cause, 'The content action could not be completed.'));
    } finally {
      setBusy(false);
    }
  };

  return (
    <DashboardContent>
      <RbacPageHeader title="Archived content" description="Remove published titles from the catalog with a reason, retain the history, and restore them to draft for a new review before republishing." />
      {error && <Alert severity="error" sx={{ mb: 2 }}>{error}</Alert>}
      {notice && <Alert severity="success" sx={{ mb: 2 }}>{notice}</Alert>}

      <Card sx={{ mb: 3 }}>
        <CardContent>
          <Typography variant="h6" sx={{ mb: 1 }}>Archive a published title</Typography>
          <Typography variant="body2" color="text.secondary" sx={{ mb: 2 }}>Archiving changes publication status without deleting catalog, rights, payment, or media history.</Typography>
          {!canArchive && <Alert severity="info" sx={{ mb: 2 }}>You can review archived records, but your role cannot archive content.</Alert>}
          <Stack component="form" onSubmit={search} direction={{ xs: 'column', md: 'row' }} spacing={1.5}>
            <TextField select label="Content type" value={contentType} onChange={(event) => { setContentType(event.target.value); setSearchResults([]); setSelectedIds([]); }} sx={{ minWidth: 210 }}>
              {typeOptions.map((option) => <MenuItem key={option.value} value={option.value}>{option.label}</MenuItem>)}
            </TextField>
            <TextField fullWidth label="Search published titles" value={searchText} onChange={(event) => setSearchText(event.target.value)} />
            <Button type="submit" variant="contained" disabled={loading}>Search</Button>
          </Stack>
          {searchResults.length > 0 && <>
          {canArchive && <Stack direction="row" justifyContent="flex-end" sx={{ mt: 1 }}><Button variant="outlined" color="warning" disabled={!selectedIds.length || loading} onClick={() => beginAction('archive-many', { content_type: contentType, items: searchResults.filter((item) => selectedIds.includes(item.id)) })}>Archive selected ({selectedIds.length})</Button></Stack>}
          <Table size="small" sx={{ mt: 2 }}>
            <TableHead><TableRow>{canArchive && <TableCell padding="checkbox">Select</TableCell>}<TableCell>Title</TableCell><TableCell>Type</TableCell><TableCell>Release date</TableCell><TableCell align="right">Action</TableCell></TableRow></TableHead>
            <TableBody>{searchResults.map((item) => <TableRow key={`${contentType}:${item.id}`}>
              {canArchive && <TableCell padding="checkbox"><Checkbox size="small" checked={selectedIds.includes(item.id)} onChange={(event) => setSelectedIds((current) => event.target.checked ? [...current, item.id] : current.filter((id) => id !== item.id))} inputProps={{ 'aria-label': `Select ${item.name} for archival` }} /></TableCell>}
              <TableCell><Stack><Typography variant="body2">{item.name}</Typography>{item.name_bn && <Typography variant="caption" color="text.secondary">{item.name_bn}</Typography>}</Stack></TableCell>
              <TableCell>{labelOf(item.type)}</TableCell><TableCell>{item.release_date || '—'}</TableCell>
              <TableCell align="right"><Button size="small" color="warning" disabled={!canArchive} onClick={() => beginAction('archive', { ...item, content_type: contentType })}>Archive</Button></TableCell>
            </TableRow>)}</TableBody>
          </Table></>}
          {searchResults.length === 0 && searchText.length >= 2 && !loading && <Typography variant="body2" color="text.secondary" sx={{ mt: 2 }}>No published titles matched this search.</Typography>}
        </CardContent>
      </Card>

      <Card>
        <CardContent>
          <Stack direction={{ xs: 'column', sm: 'row' }} spacing={2} justifyContent="space-between" sx={{ mb: 2 }}>
            <Stack><Typography variant="h6">Currently archived</Typography><Typography variant="body2" color="text.secondary">Restored titles remain drafts and require the normal editorial approval flow.</Typography></Stack>
            <TextField select size="small" label="Content type" value={archiveTypeFilter} onChange={(event) => { setArchiveTypeFilter(event.target.value); setPage(0); }} sx={{ minWidth: 200 }}>
              <MenuItem value="">All types</MenuItem>{typeOptions.map((option) => <MenuItem key={option.value} value={option.value}>{option.label}</MenuItem>)}
            </TextField>
          </Stack>
          <Table size="small">
            <TableHead><TableRow><TableCell>Title</TableCell><TableCell>Type</TableCell><TableCell>Archived by</TableCell><TableCell>Archived at</TableCell><TableCell>Reason</TableCell><TableCell align="right">Action</TableCell></TableRow></TableHead>
            <TableBody>{archives.map((archive) => <TableRow key={archive.id}>
              <TableCell><Stack><Typography variant="body2">{archive.title}</Typography>{archive.title_bn && <Typography variant="caption" color="text.secondary">{archive.title_bn}</Typography>}</Stack></TableCell>
              <TableCell><Chip size="small" variant="outlined" label={labelOf(archive.item_type || archive.content_type)} /></TableCell>
              <TableCell>{archive.archived_by}</TableCell><TableCell>{archive.archived_at ? new Date(archive.archived_at).toLocaleString() : '—'}</TableCell><TableCell>{archive.archive_reason}</TableCell>
              <TableCell align="right">{canRestore && <Button size="small" onClick={() => beginAction('restore', archive)}>Restore as draft</Button>}</TableCell>
            </TableRow>)}{archives.length === 0 && <TableRow><TableCell colSpan={6} align="center">{loading ? 'Loading archive history…' : 'No active archive records.'}</TableCell></TableRow>}</TableBody>
          </Table>
          <TablePagination component="div" count={meta.total} page={page} onPageChange={(_, nextPage) => setPage(nextPage)} rowsPerPage={20} rowsPerPageOptions={[20]} labelRowsPerPage="Archived records:" />
        </CardContent>
      </Card>

      <Dialog open={Boolean(action)} onClose={() => !busy && setAction(null)} fullWidth maxWidth="sm">
        <Stack component="form" onSubmit={performAction}>
          <DialogTitle>{action?.kind === 'archive' || action?.kind === 'archive-many' ? 'Archive published content' : 'Restore content as draft'}</DialogTitle>
          <DialogContent>
            <Typography variant="body2" color="text.secondary" sx={{ mb: 2 }}>{action?.kind === 'archive-many' ? `${action.record.items.length} selected title${action.record.items.length === 1 ? '' : 's'} will be archived in one transaction.` : action?.record?.name || action?.record?.title}</Typography>
            {actionError && <Alert severity="error" sx={{ mb: 2 }}>{actionError}</Alert>}
            {action?.kind === 'archive-many' && <Alert severity="warning" sx={{ mb: 2 }}>The entire selection succeeds together or remains unchanged. A series with published episodes must be handled after its episodes.</Alert>}
            <TextField autoFocus required fullWidth multiline minRows={3} label="Administrative reason" value={reason} onChange={(event) => setReason(event.target.value)} inputProps={{ maxLength: 1000, minLength: 8 }} helperText="This reason is retained in the content audit history." />
            {action?.kind === 'restore' && <Alert severity="info" sx={{ mt: 2 }}>The item returns as a draft. Existing approval, licensing, and media readiness checks still apply before publication.</Alert>}
          </DialogContent>
          <DialogActions><Button onClick={() => setAction(null)} disabled={busy}>Cancel</Button><Button type="submit" variant="contained" color={action?.kind === 'archive' || action?.kind === 'archive-many' ? 'warning' : 'primary'} disabled={busy}>{busy ? 'Saving…' : action?.kind === 'archive' || action?.kind === 'archive-many' ? 'Archive content' : 'Restore as draft'}</Button></DialogActions>
        </Stack>
      </Dialog>
    </DashboardContent>
  );
}
