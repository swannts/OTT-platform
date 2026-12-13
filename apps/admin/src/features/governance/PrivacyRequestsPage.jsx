'use client';

import { z as zod } from 'zod';
import { useCallback, useEffect, useState } from 'react';
import { useForm } from 'react-hook-form';
import { zodResolver } from '@hookform/resolvers/zod';
import Alert from '@mui/material/Alert';
import Button from '@mui/material/Button';
import Card from '@mui/material/Card';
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
import Typography from '@mui/material/Typography';
import { Form, Field } from 'src/components/hook-form';
import { StatusChip, ActionButton } from 'src/components/status';
import { DashboardContent } from 'src/layouts/dashboard';
import { useAuthContext } from 'src/auth/hooks';
import { PERMISSIONS, hasPermission } from 'src/features/rbac/permissions';
import { useAppDispatch, useAppSelector } from 'src/store/hooks';
import {
  decidePrivacyRequest,
  downloadPrivacyRequestExport,
  fetchPrivacyRequestDetail,
  fetchPrivacyRequests,
  resolvePrivacyRequest,
  retryPrivacyRequestExecution,
  selectGovernance,
  startPrivacyRequestReview,
} from 'src/store/slices/governanceSlice';
import { RowActionsMenu } from 'src/components/row-actions-menu';

const statuses = ['received', 'in_review', 'approved', 'rejected', 'resolved'];
const ActionSchema = zod.object({
  note: zod.string().trim().min(1, 'This field is required.').max(2000),
  evidence: zod.string().max(255).optional().default(''),
});

export function PrivacyRequestsPage() {
  const dispatch = useAppDispatch();
  const { data: privacyResult, error: fetchError } = useAppSelector((state) => selectGovernance(state).privacyRequests);
  const { user } = useAuthContext();
  const [status, setStatus] = useState('');
  const [requestType, setRequestType] = useState('');
  const [search, setSearch] = useState('');
  const [page, setPage] = useState(0);
  const rows = privacyResult?.data || [];
  const meta = privacyResult?.meta || { last_page: 1, total: privacyResult?.data?.length || 0 };
  const [selected, setSelected] = useState(null);
  const [history, setHistory] = useState([]);
  const [actionError, setActionError] = useState('');
  const [busy, setBusy] = useState(false);
  const [action, setAction] = useState('');
  const error = actionError || fetchError;

  const filterMethods = useForm({ defaultValues: { search: '', status: '', requestType: '' } });
  const actionMethods = useForm({ resolver: zodResolver(ActionSchema), defaultValues: { note: '', evidence: '' } });
  const load = useCallback(() => {
    return dispatch(
      fetchPrivacyRequests({
        ...(status ? { status } : {}),
        ...(requestType ? { request_type: requestType } : {}),
        ...(search ? { search } : {}),
        page: page + 1,
        per_page: 25,
      })
    );
  }, [dispatch, status, requestType, search, page]);
  useEffect(() => { load(); }, [load]);

  const run = async (operation) => {
    if (!selected) return;
    setBusy(true);
    setActionError('');
    try {
      await operation(selected.id);
      const detail = await dispatch(fetchPrivacyRequestDetail(selected.id)).unwrap();
      setSelected(detail.request);
      setHistory(detail.events || []);
      await load();
      return true;
    } catch (failure) {
      setActionError(typeof failure === 'string' ? failure : failure?.response?.data?.message || failure?.message || 'The requested change failed.');
      return false;
    } finally { setBusy(false); }
  };

  const handleSearch = filterMethods.handleSubmit((data) => {
    setPage(0);
    setSearch((data.search || '').trim());
  });

  const openAction = (nextAction) => {
    actionMethods.reset({ note: '', evidence: '' });
    setAction(nextAction);
  };

  const submitAction = actionMethods.handleSubmit(async (data) => {
    const trimmed = data.note.trim();
    let succeeded = false;
    if (action === 'approve' || action === 'reject') {
      succeeded = await run((id) => dispatch(decidePrivacyRequest({ id, payload: { decision: action, note: trimmed } })).unwrap());
    } else {
      const trimmedEvidence = (data.evidence || '').trim();
      if (!trimmedEvidence) {
        actionMethods.setError('evidence', { message: 'Evidence reference is required.' });
        return;
      }
      succeeded = await run((id) => dispatch(resolvePrivacyRequest({ id, payload: { summary: trimmed, evidence_reference: trimmedEvidence } })).unwrap());
    }
    if (succeeded) { setAction(''); actionMethods.reset({ note: '', evidence: '' }); }
  });

  return (
    <DashboardContent>
      <Stack spacing={3}>
        <div><Typography variant="h4">Privacy requests</Typography><Typography color="text.secondary">Review customer access and account deletion requests. Completion is recorded with evidence; this portal does not export or delete data automatically.</Typography></div>
        {error && <Alert severity="error">{error}</Alert>}
        <Card sx={{ p: 2 }}><Form methods={filterMethods} onSubmit={handleSearch}><Stack direction={{ xs: 'column', md: 'row' }} spacing={1.5}>
          <Field.Text name="search" size="small" label="Find request" helperText="Exact request ID or customer email" fullWidth={false} sx={{ flex: 1, minWidth: 240 }} />
          <Button type="submit" variant="contained">Search</Button>
          <Field.Select
            name="status"
            size="small"
            label="Status"
            fullWidth={false}
            sx={{ minWidth: 180 }}
            onChange={(event) => {
              const val = event.target.value;
              filterMethods.setValue('status', val);
              setPage(0);
              setStatus(val);
            }}
          >
            <MenuItem value="">All statuses</MenuItem>
            {statuses.map((item) => <MenuItem key={item} value={item}>{item.replace('_', ' ')}</MenuItem>)}
          </Field.Select>
          <Field.Select
            name="requestType"
            size="small"
            label="Request type"
            fullWidth={false}
            sx={{ minWidth: 200 }}
            onChange={(event) => {
              const val = event.target.value;
              filterMethods.setValue('requestType', val);
              setPage(0);
              setRequestType(val);
            }}
          >
            <MenuItem value="">All request types</MenuItem>
            <MenuItem value="access_export">Data access / export</MenuItem>
            <MenuItem value="account_deletion">Account deletion</MenuItem>
          </Field.Select>
        </Stack></Form></Card>
        <Card><TableContainer><Table size="small"><TableHead><TableRow><TableCell>Customer</TableCell><TableCell>Request</TableCell><TableCell>Status</TableCell><TableCell>Submitted</TableCell><TableCell /></TableRow></TableHead><TableBody>{rows.map((row) => <TableRow key={row.id} hover selected={selected?.id === row.id} onClick={async () => { try { const detail = await dispatch(fetchPrivacyRequestDetail(row.id)).unwrap(); setSelected(detail.request); setHistory(detail.events || []); } catch (failure) { setActionError(typeof failure === 'string' ? failure : failure?.message || 'Unable to load privacy request details.'); } }}><TableCell>{`${row.first_name || ''} ${row.last_name || ''}`.trim() || row.email}<Typography variant="caption" display="block" color="text.secondary">{row.email}</Typography></TableCell><TableCell>{row.request_type === 'access_export' ? 'Data access / export' : 'Account deletion'}</TableCell><TableCell><StatusChip status={row.status} /></TableCell><TableCell>{new Date(row.created_at).toLocaleString()}</TableCell><TableCell><RowActionsMenu><ActionButton action="open" onClick={async (event) => { event.stopPropagation(); try { const detail = await dispatch(fetchPrivacyRequestDetail(row.id)).unwrap(); setSelected(detail.request); setHistory(detail.events || []); } catch (failure) { setActionError(typeof failure === 'string' ? failure : failure?.message || 'Unable to load privacy request details.'); } }}>Open</ActionButton></RowActionsMenu></TableCell></TableRow>)}{!rows.length && <TableRow><TableCell colSpan={5}>No requests match these filters.</TableCell></TableRow>}</TableBody></Table></TableContainer>
          <TablePagination component="div" count={meta.total} page={page} onPageChange={(_, nextPage) => setPage(nextPage)} rowsPerPage={25} rowsPerPageOptions={[25]} labelRowsPerPage="Requests per page:" />
        </Card>
        {selected && <Card sx={{ p: 3 }}><Stack spacing={2}><Typography variant="h6">Request details</Typography><Typography variant="body2">{selected.customer_note || 'No note provided.'}</Typography><Typography variant="caption" color="text.secondary">Request ID: {selected.id}</Typography><Stack spacing={1}><Typography variant="subtitle2">History</Typography>{history.map((event) => <Typography key={event.id} variant="caption" color="text.secondary">{new Date(event.created_at).toLocaleString()} · {event.action.replaceAll('_', ' ')}{event.note ? ` — ${event.note}` : ''}</Typography>)}</Stack><Stack direction="row" flexWrap="wrap" gap={1}>
          {selected.status === 'received' && hasPermission(user, PERMISSIONS.PRIVACY_REQUESTS_MANAGE) && <Button disabled={busy} variant="contained" onClick={() => run((id) => dispatch(startPrivacyRequestReview(id)).unwrap())}>Start review</Button>}
          {selected.status === 'in_review' && hasPermission(user, PERMISSIONS.PRIVACY_REQUESTS_APPROVE) && <><Button disabled={busy} onClick={() => openAction('approve')}>Approve</Button><Button disabled={busy} color="error" onClick={() => openAction('reject')}>Reject</Button></>}
          {selected.status === 'approved' && hasPermission(user, PERMISSIONS.PRIVACY_REQUESTS_MANAGE) && <Button disabled={busy} variant="contained" onClick={() => openAction('resolve')}>Record & execute resolution</Button>}
          {(selected.status === 'approved' || selected.status === 'resolved') && hasPermission(user, PERMISSIONS.PRIVACY_REQUESTS_MANAGE) && (
            <Button disabled={busy} variant="outlined" onClick={() => run((id) => dispatch(retryPrivacyRequestExecution(id)).unwrap())}>Retry execution</Button>
          )}
          {selected.request_type === 'export' && selected.status === 'resolved' && selected.export_path && hasPermission(user, PERMISSIONS.PRIVACY_REQUESTS_VIEW) && (
            <Button
              disabled={busy}
              variant="outlined"
              onClick={async () => {
                try {
                  const blob = await dispatch(downloadPrivacyRequestExport(selected.id)).unwrap();
                  const url = URL.createObjectURL(blob);
                  const a = document.createElement('a');
                  a.href = url;
                  a.download = `privacy-export-${selected.id}.json`;
                  a.click();
                  URL.revokeObjectURL(url);
                } catch (failure) {
                  setActionError(typeof failure === 'string' ? failure : failure?.response?.data?.message || failure?.message || 'Unable to download privacy export.');
                }
              }}
            >
              Download export JSON
            </Button>
          )}
        </Stack><Typography variant="caption" color="text.secondary">Review and approval must be performed by different staff accounts. Resolution must be independently attested with an evidence reference.</Typography></Stack></Card>}
        <Dialog open={Boolean(action)} onClose={() => !busy && setAction('')} fullWidth maxWidth="sm"><Form methods={actionMethods} onSubmit={submitAction}><DialogTitle>{action === 'resolve' ? 'Record resolution' : action === 'approve' ? 'Approve privacy request' : 'Reject privacy request'}</DialogTitle><DialogContent><Stack spacing={2} sx={{ pt: 1 }}><Field.Text name="note" autoFocus multiline minRows={3} label={action === 'resolve' ? 'Resolution summary *' : action === 'approve' ? 'Review note *' : 'Rejection reason *'} inputProps={{ maxLength: 2000 }} />{action === 'resolve' && <Field.Text name="evidence" label="Evidence reference *" helperText="Reference a secure export record, deletion job, or internal case." inputProps={{ maxLength: 255 }} />}</Stack></DialogContent><DialogActions><Button disabled={busy} onClick={() => setAction('')}>Cancel</Button><Button type="submit" disabled={busy} variant="contained">{busy ? 'Saving…' : 'Save'}</Button></DialogActions></Form></Dialog>
      </Stack>
    </DashboardContent>
  );
}
