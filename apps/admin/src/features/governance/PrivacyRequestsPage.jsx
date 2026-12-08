'use client';

import { useCallback, useEffect, useState } from 'react';
import Alert from '@mui/material/Alert';
import Button from '@mui/material/Button';
import Card from '@mui/material/Card';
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
import TableContainer from '@mui/material/TableContainer';
import TableHead from '@mui/material/TableHead';
import TableRow from '@mui/material/TableRow';
import TablePagination from '@mui/material/TablePagination';
import TextField from '@mui/material/TextField';
import Typography from '@mui/material/Typography';
import { DashboardContent } from 'src/layouts/dashboard';
import { useAuthContext } from 'src/auth/hooks';
import { hasPermission } from 'src/features/rbac/permissions';
import { privacyApi } from './privacy.api';

const statuses = ['received', 'in_review', 'approved', 'rejected', 'resolved'];

export function PrivacyRequestsPage() {
  const { user } = useAuthContext();
  const [status, setStatus] = useState('');
  const [requestType, setRequestType] = useState('');
  const [searchInput, setSearchInput] = useState('');
  const [search, setSearch] = useState('');
  const [page, setPage] = useState(0);
  const [meta, setMeta] = useState({ last_page: 1, total: 0 });
  const [rows, setRows] = useState([]);
  const [selected, setSelected] = useState(null);
  const [history, setHistory] = useState([]);
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);
  const [action, setAction] = useState('');
  const [note, setNote] = useState('');
  const [evidence, setEvidence] = useState('');
  const load = useCallback(async () => {
    try {
      const result = await privacyApi.list({
        ...(status ? { status } : {}),
        ...(requestType ? { request_type: requestType } : {}),
        ...(search ? { search } : {}),
        page: page + 1,
        per_page: 25,
      });
      setRows(result.data || []);
      setMeta(result.meta || { last_page: 1, total: result.data?.length || 0 });
      setError('');
    } catch (failure) {
      setError(failure.message || 'Privacy request queue could not be loaded.');
    }
  }, [status, requestType, search, page]);
  useEffect(() => { load(); }, [load]);

  const run = async (operation) => {
    if (!selected) return;
    setBusy(true);
    try {
      await operation(selected.id);
      const detail = await privacyApi.show(selected.id);
      setSelected(detail.request);
      setHistory(detail.events || []);
      await load();
      return true;
    } catch (failure) {
      setError(failure.response?.data?.message || failure.message || 'The requested change failed.');
      return false;
    } finally { setBusy(false); }
  };

  const submitAction = async () => {
    const trimmed = note.trim();
    if (!trimmed) return;
    let succeeded = false;
    if (action === 'approve' || action === 'reject') {
      succeeded = await run((id) => privacyApi.decide(id, { decision: action, note: trimmed }));
    } else {
      if (!evidence.trim()) return;
      succeeded = await run((id) => privacyApi.resolve(id, { summary: trimmed, evidence_reference: evidence.trim() }));
    }
    if (succeeded) { setAction(''); setNote(''); setEvidence(''); }
  };

  return (
    <DashboardContent>
      <Stack spacing={3}>
        <div><Typography variant="h4">Privacy requests</Typography><Typography color="text.secondary">Review customer access and account deletion requests. Completion is recorded with evidence; this portal does not export or delete data automatically.</Typography></div>
        {error && <Alert severity="error">{error}</Alert>}
        <Card sx={{ p: 2 }}><Stack direction={{ xs: 'column', md: 'row' }} spacing={1.5}>
          <TextField size="small" label="Find request" helperText="Exact request ID or customer email" value={searchInput} onChange={(event) => setSearchInput(event.target.value)} onKeyDown={(event) => { if (event.key === 'Enter') { setPage(0); setSearch(searchInput.trim()); } }} sx={{ flex: 1, minWidth: 240 }} />
          <Button variant="contained" onClick={() => { setPage(0); setSearch(searchInput.trim()); }}>Search</Button>
          <TextField select size="small" label="Status" value={status} onChange={(event) => { setPage(0); setStatus(event.target.value); }} sx={{ minWidth: 180 }}><MenuItem value="">All statuses</MenuItem>{statuses.map((item) => <MenuItem key={item} value={item}>{item.replace('_', ' ')}</MenuItem>)}</TextField>
          <TextField select size="small" label="Request type" value={requestType} onChange={(event) => { setPage(0); setRequestType(event.target.value); }} sx={{ minWidth: 200 }}><MenuItem value="">All request types</MenuItem><MenuItem value="access_export">Data access / export</MenuItem><MenuItem value="account_deletion">Account deletion</MenuItem></TextField>
        </Stack></Card>
        <Card><TableContainer><Table size="small"><TableHead><TableRow><TableCell>Customer</TableCell><TableCell>Request</TableCell><TableCell>Status</TableCell><TableCell>Submitted</TableCell><TableCell /></TableRow></TableHead><TableBody>{rows.map((row) => <TableRow key={row.id} hover selected={selected?.id === row.id} onClick={async () => { try { const detail = await privacyApi.show(row.id); setSelected(detail.request); setHistory(detail.events || []); } catch (failure) { setError(failure.message); } }}><TableCell>{`${row.first_name || ''} ${row.last_name || ''}`.trim() || row.email}<Typography variant="caption" display="block" color="text.secondary">{row.email}</Typography></TableCell><TableCell>{row.request_type === 'access_export' ? 'Data access / export' : 'Account deletion'}</TableCell><TableCell><Chip size="small" label={row.status.replace('_', ' ')} /></TableCell><TableCell>{new Date(row.created_at).toLocaleString()}</TableCell><TableCell><Button size="small" onClick={async (event) => { event.stopPropagation(); try { const detail = await privacyApi.show(row.id); setSelected(detail.request); setHistory(detail.events || []); } catch (failure) { setError(failure.message); } }}>Open</Button></TableCell></TableRow>)}{!rows.length && <TableRow><TableCell colSpan={5}>No requests match these filters.</TableCell></TableRow>}</TableBody></Table></TableContainer>
          <TablePagination component="div" count={meta.total} page={page} onPageChange={(_, nextPage) => setPage(nextPage)} rowsPerPage={25} rowsPerPageOptions={[25]} labelRowsPerPage="Requests per page:" />
        </Card>
        {selected && <Card sx={{ p: 3 }}><Stack spacing={2}><Typography variant="h6">Request details</Typography><Typography variant="body2">{selected.customer_note || 'No note provided.'}</Typography><Typography variant="caption" color="text.secondary">Request ID: {selected.id}</Typography><Stack spacing={1}><Typography variant="subtitle2">History</Typography>{history.map((event) => <Typography key={event.id} variant="caption" color="text.secondary">{new Date(event.created_at).toLocaleString()} · {event.action.replaceAll('_', ' ')}{event.note ? ` — ${event.note}` : ''}</Typography>)}</Stack><Stack direction="row" flexWrap="wrap" gap={1}>
          {selected.status === 'received' && hasPermission(user, 'privacy.requests.manage') && <Button disabled={busy} variant="contained" onClick={() => run(privacyApi.startReview)}>Start review</Button>}
          {selected.status === 'in_review' && hasPermission(user, 'privacy.requests.approve') && <><Button disabled={busy} onClick={() => setAction('approve')}>Approve</Button><Button disabled={busy} color="error" onClick={() => setAction('reject')}>Reject</Button></>}
          {selected.status === 'approved' && hasPermission(user, 'privacy.requests.manage') && <Button disabled={busy} variant="contained" onClick={() => setAction('resolve')}>Record resolution</Button>}
        </Stack><Typography variant="caption" color="text.secondary">Review and approval must be performed by different staff accounts. Resolution must be independently attested with an evidence reference.</Typography></Stack></Card>}
        <Dialog open={Boolean(action)} onClose={() => !busy && setAction('')} fullWidth maxWidth="sm"><DialogTitle>{action === 'resolve' ? 'Record resolution' : action === 'approve' ? 'Approve privacy request' : 'Reject privacy request'}</DialogTitle><DialogContent><Stack spacing={2} sx={{ pt: 1 }}><TextField autoFocus multiline minRows={3} label={action === 'resolve' ? 'Resolution summary' : action === 'approve' ? 'Review note' : 'Rejection reason'} value={note} onChange={(event) => setNote(event.target.value)} inputProps={{ maxLength: 2000 }} required />{action === 'resolve' && <TextField label="Evidence reference" helperText="Reference a secure export record, deletion job, or internal case." value={evidence} onChange={(event) => setEvidence(event.target.value)} inputProps={{ maxLength: 255 }} required />}</Stack></DialogContent><DialogActions><Button disabled={busy} onClick={() => setAction('')}>Cancel</Button><Button disabled={busy || !note.trim() || (action === 'resolve' && !evidence.trim())} variant="contained" onClick={submitAction}>{busy ? 'Saving…' : 'Save'}</Button></DialogActions></Dialog>
      </Stack>
    </DashboardContent>
  );
}
