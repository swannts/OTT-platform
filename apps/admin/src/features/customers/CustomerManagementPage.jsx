'use client';

import { useCallback, useEffect, useState } from 'react';
import Alert from '@mui/material/Alert';
import Box from '@mui/material/Box';
import Button from '@mui/material/Button';
import Chip from '@mui/material/Chip';
import Dialog from '@mui/material/Dialog';
import DialogActions from '@mui/material/DialogActions';
import DialogContent from '@mui/material/DialogContent';
import DialogTitle from '@mui/material/DialogTitle';
import MenuItem from '@mui/material/MenuItem';
import Paper from '@mui/material/Paper';
import Stack from '@mui/material/Stack';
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
import { supportApi } from 'src/features/support/support.api';
import { customersApi } from './customers.api';

const errorMessage = (error) => error?.response?.data?.message || 'The customer operation could not be completed.';
const displayName = (customer) => [customer.first_name, customer.last_name].filter(Boolean).join(' ') || customer.username || 'Unnamed customer';
const formatDate = (value) => (value ? new Date(value).toLocaleDateString() : '—');

export function CustomerManagementPage() {
  const { user } = useAuthContext();
  const canView = hasPermission(user, 'admin.users.view');
  const canEdit = hasPermission(user, 'admin.users.update');
  const canSuspend = hasPermission(user, 'admin.users.suspend');
  const canBan = hasPermission(user, 'admin.users.ban');
  const canViewPlayback = hasPermission(user, 'support.playback.view');
  const [rows, setRows] = useState([]);
  const [pagination, setPagination] = useState({ page: 0, perPage: 25, total: 0 });
  const [searchInput, setSearchInput] = useState('');
  const [filters, setFilters] = useState({ search: '', status: '', registered_from: '', registered_to: '', subscription_lifecycle: '', device_presence: '' });
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');
  const [selected, setSelected] = useState(null);
  const [detail, setDetail] = useState(null);
  const [playback, setPlayback] = useState(null);
  const [notes, setNotes] = useState([]);
  const [action, setAction] = useState(null);
  const [reason, setReason] = useState('');
  const [accountForm, setAccountForm] = useState({ first_name: '', last_name: '', username: '', email: '', mobile: '' });
  const [note, setNote] = useState('');
  const [busy, setBusy] = useState(false);

  const load = useCallback(async () => {
    setLoading(true); setError('');
    try {
      const result = await customersApi.list({ page: pagination.page + 1, per_page: pagination.perPage, ...filters });
      setRows(result.data || []);
      setPagination((current) => ({ ...current, total: result.total || 0 }));
    } catch (cause) { setError(errorMessage(cause)); }
    finally { setLoading(false); }
  }, [filters, pagination.page, pagination.perPage]);

  const updateFilter = (key, value) => {
    setPagination((current) => ({ ...current, page: 0 }));
    setFilters((current) => ({ ...current, [key]: value }));
  };

  useEffect(() => { if (canView) load(); }, [canView, load]);

  const openDetails = async (customer) => {
    setSelected(customer); setDetail(null); setPlayback(null); setNotes([]); setError('');
    try {
      const [detailResult, notesResult, playbackResult] = await Promise.allSettled([
        customersApi.get(customer.id),
        customersApi.notes(customer.id),
        canViewPlayback ? supportApi.playback(customer.id) : Promise.resolve(null),
      ]);
      if (detailResult.status === 'rejected') throw detailResult.reason;
      setDetail(detailResult.value);
      if (notesResult.status === 'fulfilled') setNotes(notesResult.value.data || []);
      else setError('Customer details loaded, but internal notes could not be retrieved.');
      if (canViewPlayback) {
        setPlayback(playbackResult.status === 'fulfilled' ? playbackResult.value : { unavailable: true, sessions: [], events: [] });
      }
    } catch (cause) { setError(errorMessage(cause)); }
  };

  const submitAction = async () => {
    if (!selected || !action) return;
    setBusy(true); setError(''); setNotice('');
    try {
      if (action.type === 'status') await customersApi.setStatus(selected.id, { status: action.status, reason });
      if (action.type === 'reset') await customersApi.sendPasswordReset(selected.id, { reason });
      if (action.type === 'edit') {
        const updated = await customersApi.update(selected.id, { ...accountForm, reason });
        setDetail((current) => current ? { ...current, customer: { ...current.customer, ...updated } } : current);
      }
      if (action.type === 'note') {
        const created = await customersApi.addNote(selected.id, { note });
        setNotes((current) => [created, ...current]); setNote('');
      }
      if (action.type !== 'note') await load();
      setNotice(action.type === 'reset' ? 'Password reset assistance was queued through the account recovery flow.' : action.type === 'note' ? 'Internal note added.' : action.type === 'edit' ? 'Customer account details updated.' : 'Customer account status updated.');
      setAction(null); setReason('');
      if (action.type === 'status') { setSelected(null); setDetail(null); }
    } catch (cause) { setError(errorMessage(cause)); }
    finally { setBusy(false); }
  };

  if (!canView) return <DashboardContent><Alert severity="error">You do not have permission to view customer accounts.</Alert></DashboardContent>;

  return (
    <DashboardContent>
      <RbacPageHeader title="Customers" description="Search customer accounts, inspect their OTT activity, and perform audited account support actions." />
      {error && <Alert severity="error" sx={{ mb: 2 }}>{error}</Alert>}
      {notice && <Alert severity="success" sx={{ mb: 2 }}>{notice}</Alert>}
      <Paper variant="outlined" sx={{ p: 2, mb: 2 }}>
        <Stack direction="row" flexWrap="wrap" alignItems="center" spacing={1.5} useFlexGap component="form" onSubmit={(event) => { event.preventDefault(); setPagination((current) => ({ ...current, page: 0 })); setFilters((current) => ({ ...current, search: searchInput.trim() })); }}>
          <TextField size="small" label="Search name, email, phone or customer ID" value={searchInput} onChange={(event) => setSearchInput(event.target.value)} sx={{ minWidth: { xs: '100%', md: 260 }, flex: '2 1 260px' }} />
          <TextField select size="small" label="Account status" value={filters.status} onChange={(event) => updateFilter('status', event.target.value)} sx={{ minWidth: 170, flex: '1 1 170px' }}>
            <MenuItem value="">All customers</MenuItem><MenuItem value="active">Active</MenuItem><MenuItem value="suspended">Suspended</MenuItem><MenuItem value="banned">Banned</MenuItem>
          </TextField>
          <TextField select size="small" label="Subscription" value={filters.subscription_lifecycle} onChange={(event) => updateFilter('subscription_lifecycle', event.target.value)} sx={{ minWidth: 210, flex: '1 1 210px' }}>
            <MenuItem value="">All subscription states</MenuItem><MenuItem value="active">Current non-trial subscription</MenuItem><MenuItem value="expiring_7_days">Non-trial expiry within 7 days</MenuItem><MenuItem value="expired">Expired, no current non-trial access</MenuItem><MenuItem value="trial">Current trial</MenuItem><MenuItem value="none">No active subscription records</MenuItem>
          </TextField>
          <TextField select size="small" label="Registered devices" value={filters.device_presence} onChange={(event) => updateFilter('device_presence', event.target.value)} sx={{ minWidth: 180, flex: '1 1 180px' }}>
            <MenuItem value="">Any device status</MenuItem><MenuItem value="registered">Has registered device</MenuItem><MenuItem value="none">No active devices</MenuItem>
          </TextField>
          <TextField type="date" size="small" label="Registered from (UTC)" InputLabelProps={{ shrink: true }} value={filters.registered_from} onChange={(event) => updateFilter('registered_from', event.target.value)} sx={{ minWidth: 175, flex: '1 1 175px' }} />
          <TextField type="date" size="small" label="Registered to (UTC)" InputLabelProps={{ shrink: true }} value={filters.registered_to} onChange={(event) => updateFilter('registered_to', event.target.value)} sx={{ minWidth: 175, flex: '1 1 175px' }} />
          <Button type="submit" variant="contained">Search</Button>
          <Button onClick={() => { setSearchInput(''); setPagination((current) => ({ ...current, page: 0 })); setFilters({ search: '', status: '', registered_from: '', registered_to: '', subscription_lifecycle: '', device_presence: '' }); }}>Reset</Button>
        </Stack>
      </Paper>
      <TableContainer component={Paper} variant="outlined">
        <Table size="small">
          <TableHead><TableRow>{['Customer', 'Email', 'Phone', 'Status', 'Joined', ''].map((title) => <TableCell key={title}>{title}</TableCell>)}</TableRow></TableHead>
          <TableBody>
            {!loading && rows.length === 0 && <TableRow><TableCell colSpan={6} align="center" sx={{ py: 5 }}>No customers match these filters.</TableCell></TableRow>}
            {rows.map((customer) => <TableRow key={customer.id} hover>
              <TableCell><Typography variant="subtitle2">{displayName(customer)}</Typography><Typography variant="caption" color="text.secondary">Customer #{customer.id}</Typography></TableCell>
              <TableCell>{customer.email || '—'}</TableCell><TableCell>{customer.mobile || '—'}</TableCell>
              <TableCell><Chip size="small" color={customer.is_banned ? 'error' : customer.status ? 'success' : 'warning'} label={customer.is_banned ? 'Banned' : customer.status ? 'Active' : 'Suspended'} /></TableCell>
              <TableCell>{formatDate(customer.created_at)}</TableCell><TableCell><Button size="small" onClick={() => openDetails(customer)}>Customer 360°</Button></TableCell>
            </TableRow>)}
            {loading && <TableRow><TableCell colSpan={6} align="center" sx={{ py: 4 }}>Loading customers…</TableCell></TableRow>}
          </TableBody>
        </Table>
        <TablePagination component="div" count={pagination.total} page={pagination.page} rowsPerPage={pagination.perPage} onPageChange={(_event, page) => setPagination((current) => ({ ...current, page }))} onRowsPerPageChange={(event) => setPagination({ page: 0, perPage: Number(event.target.value), total: pagination.total })} rowsPerPageOptions={[10, 25, 50, 100]} />
      </TableContainer>

      <Dialog open={Boolean(selected)} onClose={() => { setSelected(null); setDetail(null); }} fullWidth maxWidth="lg">
        <DialogTitle>{selected ? `Customer 360° — ${displayName(selected)}` : 'Customer details'}</DialogTitle>
        <DialogContent dividers>
          {selected && <Stack spacing={2}>
            {!detail && <Typography color="text.secondary">Loading account history…</Typography>}
            {detail && <>
              <Stack direction={{ xs: 'column', md: 'row' }} justifyContent="space-between" spacing={1}>
                <Box><Typography variant="body2">{detail.customer.email} · {detail.customer.mobile || 'No phone'} · Joined {formatDate(detail.customer.created_at)}</Typography><Chip sx={{ mt: 1 }} size="small" label={detail.customer.is_banned ? 'Banned' : detail.customer.status ? 'Active' : 'Suspended'} /></Box>
                <Stack direction="row" spacing={1} flexWrap="wrap">
                  {canEdit && <Button onClick={() => { setAccountForm({ first_name: detail.customer.first_name || '', last_name: detail.customer.last_name || '', username: detail.customer.username || '', email: detail.customer.email || '', mobile: detail.customer.mobile || '' }); setReason(''); setAction({ type: 'edit' }); }}>Edit account</Button>}
                  {canEdit && <Button onClick={() => { setReason(''); setAction({ type: 'reset' }); }}>Send password reset</Button>}
                  {(detail.customer.is_banned ? canBan : canSuspend) && <Button color={detail.customer.status && !detail.customer.is_banned ? 'warning' : 'success'} onClick={() => { setReason(''); setAction({ type: 'status', status: detail.customer.status && !detail.customer.is_banned ? 'suspended' : 'active' }); }}>{detail.customer.status && !detail.customer.is_banned ? 'Suspend account' : 'Restore account'}</Button>}
                  {canBan && !detail.customer.is_banned && <Button color="error" onClick={() => { setReason(''); setAction({ type: 'status', status: 'banned' }); }}>Ban account</Button>}
                </Stack>
              </Stack>
              <DataSection title="Profiles" rows={detail.profiles} columns={['name', 'is_child_profile']} />
              <DataSection title="Registered devices" rows={detail.devices} columns={['device_name', 'platform', 'active_profile', 'last_activity']} />
              {detail.marketing_consents !== undefined && <DataSection title="Current marketing consent preferences" rows={detail.marketing_consents} columns={['channel', 'consented', 'source', 'consented_at', 'updated_at']} />}
              {detail.marketing_consent_events !== undefined && <><Typography variant="caption" color="text.secondary">Consent history is recorded from the rollout of event logging; earlier preference changes are not reconstructed.</Typography><DataSection title="Recent marketing consent changes" rows={detail.marketing_consent_events} columns={['channel', 'consented', 'source', 'actor_type', 'changed_at']} /></>}
              {detail.subscriptions !== undefined && <DataSection title="Subscriptions and entitlement periods" rows={detail.subscriptions} columns={['name', 'status', 'start_date', 'end_date', 'total_amount']} />}
              {detail.entitlement_periods !== undefined && <DataSection title="Payment entitlement periods" rows={detail.entitlement_periods} columns={['verified_payment_id', 'subscription_id', 'duration_seconds', 'period_start_at', 'period_end_at', 'refunded_at']} />}
              {detail.rentals !== undefined && <DataSection title="PPV rentals" rows={detail.rentals} columns={['content_name', 'payment_status', 'price', 'view_expiry_date']} />}
              {detail.transactions !== undefined && <DataSection title="Transactions" rows={detail.transactions} columns={['source', 'gateway', 'reference', 'purchase_type', 'amount_minor', 'currency', 'status']} />}
              {canViewPlayback && playback && <>
                {playback.unavailable && <Alert severity="warning">Playback diagnostics could not be loaded. Your permission is present; refresh the customer view to retry.</Alert>}
                {!playback.unavailable && <>
                  <DataSection title="Playback sessions · latest 20" rows={playback.sessions} columns={['session_reference', 'content_type', 'content_id', 'last_heartbeat_at', 'expires_at', 'ended_at']} />
                  <DataSection title="Playback diagnostics · latest 20" rows={playback.events} columns={['event_code', 'content_type', 'content_id', 'session_reference', 'occurred_at']} />
                </>}
              </>}
              {detail.support_tickets !== undefined && <DataSection title="Support history" rows={detail.support_tickets} columns={['public_id', 'subject', 'priority', 'status', 'created_at']} />}
              {detail.security_events !== undefined && <DataSection title="Account security events" rows={detail.security_events} columns={['action', 'outcome', 'created_at']} />}
              <Box><Typography variant="subtitle2" sx={{ mb: 1 }}>Internal customer notes</Typography>{notes.map((item) => <Paper key={item.id} variant="outlined" sx={{ p: 1.5, mb: 1 }}><Typography>{item.note}</Typography><Typography variant="caption" color="text.secondary">Staff #{item.author_id} · {formatDate(item.created_at)}</Typography></Paper>)}
                {canEdit && <Stack direction={{ xs: 'column', md: 'row' }} spacing={1}><TextField fullWidth size="small" multiline minRows={2} label="Add internal note" value={note} onChange={(event) => setNote(event.target.value)} /><Button disabled={!note.trim()} onClick={() => { setAction({ type: 'note' }); setReason(''); }}>Add note</Button></Stack>}
              </Box>
            </>}
          </Stack>}
        </DialogContent>
        <DialogActions><Button onClick={() => { setSelected(null); setDetail(null); setPlayback(null); }}>Close</Button></DialogActions>
      </Dialog>

      <Dialog open={Boolean(action)} onClose={() => !busy && setAction(null)} fullWidth maxWidth="sm">
        <DialogTitle>{action?.type === 'reset' ? 'Password reset assistance' : action?.type === 'edit' ? 'Edit customer account' : action?.type === 'note' ? 'Add internal note' : 'Confirm account change'}</DialogTitle>
        <DialogContent><Stack spacing={2} sx={{ pt: 1 }}>
          {action?.type === 'status' && <Alert severity="warning">This changes account access and is recorded in the audit log.</Alert>}
          {action?.type === 'note' ? <TextField multiline minRows={4} label="Internal note" value={note} onChange={(event) => setNote(event.target.value)} required /> : <TextField multiline minRows={3} label="Required reason" value={reason} onChange={(event) => setReason(event.target.value)} required inputProps={{ maxLength: 1000 }} />}
          {action?.type === 'edit' && <>
            {['first_name', 'last_name', 'username', 'email', 'mobile'].map((field) => <TextField key={field} label={field.replaceAll('_', ' ')} value={accountForm[field]} onChange={(event) => setAccountForm((current) => ({ ...current, [field]: event.target.value }))} />)}
          </>}
        </Stack></DialogContent>
        <DialogActions><Button disabled={busy} onClick={() => setAction(null)}>Cancel</Button><Button disabled={busy || (action?.type === 'note' ? note.trim().length < 3 : reason.trim().length < 5) || (action?.type === 'edit' && !accountForm.email.trim())} variant="contained" onClick={submitAction}>{busy ? 'Saving…' : 'Confirm'}</Button></DialogActions>
      </Dialog>
    </DashboardContent>
  );
}

function DataSection({ title, rows = [], columns }) {
  return <Box><Typography variant="subtitle2" sx={{ mb: 1 }}>{title} ({rows.length})</Typography><TableContainer component={Paper} variant="outlined"><Table size="small"><TableHead><TableRow>{columns.map((column) => <TableCell key={column}>{column.replaceAll('_', ' ')}</TableCell>)}</TableRow></TableHead><TableBody>{rows.length === 0 ? <TableRow><TableCell colSpan={columns.length} align="center">No records.</TableCell></TableRow> : rows.slice(0, 20).map((row, index) => <TableRow key={row.id || index}>{columns.map((column) => <TableCell key={column}>{row[column] === null || row[column] === undefined || row[column] === '' ? '—' : String(row[column])}</TableCell>)}</TableRow>)}</TableBody></Table></TableContainer></Box>;
}
