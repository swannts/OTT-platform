'use client';

import { z as zod } from 'zod';
import { useCallback, useEffect, useState } from 'react';
import { useForm, useWatch } from 'react-hook-form';
import { zodResolver } from '@hookform/resolvers/zod';
import Alert from '@mui/material/Alert';
import Box from '@mui/material/Box';
import Button from '@mui/material/Button';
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
import Typography from '@mui/material/Typography';
import { Form, Field } from 'src/components/hook-form';
import { DashboardContent } from 'src/layouts/dashboard';
import { SectionAnalyticsSummary } from 'src/features/analytics/components/SectionAnalyticsSummary';
import { EntityAnalyticsDrawer } from 'src/features/analytics/components/EntityAnalyticsDrawer';
import { useAuthContext } from 'src/auth/hooks';
import { PERMISSIONS, hasPermission } from 'src/features/rbac/permissions';
import { RbacPageHeader } from 'src/features/rbac/components/RbacPageHeader';
import { StatusChip, ActionButton } from 'src/components/status';
import { TableSkeletonRows, DetailDrawerSkeleton } from 'src/components/skeletons';
import { useAppDispatch, useAppSelector } from 'src/store/hooks';
import {
  addCustomerNote,
  fetchCustomerDetail,
  fetchCustomerNotes,
  fetchCustomers,
  fetchSupportCustomerPlayback,
  selectCustomers,
  sendCustomerPasswordReset,
  setCustomerStatus,
  updateCustomerAccount,
} from 'src/store/slices/customersSlice';
import { RowActionsMenu } from 'src/components/row-actions-menu';

const errorMessage = (error) => (typeof error === 'string' ? error : error?.response?.data?.message || error?.message || 'The customer operation could not be completed.');
const displayName = (customer) => [customer.first_name, customer.last_name].filter(Boolean).join(' ') || customer.username || 'Unnamed customer';
const formatDate = (value) => (value ? new Date(value).toLocaleDateString() : '—');
const defaultFilterValues = { search: '', status: '', registered_from: '', registered_to: '', subscription_lifecycle: '', device_presence: '' };
const defaultAccountValues = { reason: '', first_name: '', last_name: '', username: '', email: '', mobile: '' };

const NoteSchema = zod.object({
  note: zod.string().trim().min(3, 'Internal note must be at least 3 characters.'),
});

const ActionSchema = zod.object({
  reason: zod.string().trim().min(5, 'Reason must be at least 5 characters.').max(1000),
  first_name: zod.string().optional().default(''),
  last_name: zod.string().optional().default(''),
  username: zod.string().optional().default(''),
  email: zod.string().optional().default(''),
  mobile: zod.string().optional().default(''),
});

export function CustomerManagementPage() {
  const dispatch = useAppDispatch();
  const { data: customersResult, loading, error: fetchError } = useAppSelector((state) => selectCustomers(state).customers);
  const { user } = useAuthContext();
  const canView = hasPermission(user, PERMISSIONS.ADMIN_USERS_VIEW);
  const canEdit = hasPermission(user, PERMISSIONS.ADMIN_USERS_UPDATE);
  const canSuspend = hasPermission(user, PERMISSIONS.ADMIN_USERS_SUSPEND);
  const canBan = hasPermission(user, PERMISSIONS.ADMIN_USERS_BAN);
  const canViewPlayback = hasPermission(user, PERMISSIONS.SUPPORT_PLAYBACK_VIEW);
  const rows = customersResult?.data || [];
  const total = customersResult?.total || 0;
  const [pagination, setPagination] = useState({ page: 0, perPage: 25 });
  const [filters, setFilters] = useState(defaultFilterValues);
  const [actionError, setActionError] = useState('');
  const [notice, setNotice] = useState('');
  const [selected, setSelected] = useState(null);
  const [detail, setDetail] = useState(null);
  const [playback, setPlayback] = useState(null);
  const [notes, setNotes] = useState([]);
  const [action, setAction] = useState(null);
  const [busy, setBusy] = useState(false);
  const [analyticsCustomer, setAnalyticsCustomer] = useState(null);
  const error = actionError || fetchError;

  const filterMethods = useForm({ defaultValues: defaultFilterValues });
  const noteMethods = useForm({ resolver: zodResolver(NoteSchema), defaultValues: { note: '' } });
  const actionMethods = useForm({ resolver: zodResolver(ActionSchema), defaultValues: defaultAccountValues });
  const noteInputValue = useWatch({ control: noteMethods.control, name: 'note' });

  const load = useCallback(() => {
    return dispatch(fetchCustomers({ page: pagination.page + 1, per_page: pagination.perPage, ...filters }));
  }, [dispatch, filters, pagination.page, pagination.perPage]);

  const updateFilter = (key, value) => {
    setPagination((current) => ({ ...current, page: 0 }));
    setFilters((current) => ({ ...current, [key]: value }));
  };

  useEffect(() => { if (canView) load(); }, [canView, load]);

  const openDetails = async (customer) => {
    setSelected(customer); setDetail(null); setPlayback(null); setNotes([]); setActionError('');
    try {
      const [detailResult, notesResult, playbackResult] = await Promise.allSettled([
        dispatch(fetchCustomerDetail(customer.id)).unwrap(),
        dispatch(fetchCustomerNotes(customer.id)).unwrap(),
        canViewPlayback ? dispatch(fetchSupportCustomerPlayback(customer.id)).unwrap() : Promise.resolve(null),
      ]);
      if (detailResult.status === 'rejected') throw detailResult.reason;
      setDetail(detailResult.value);
      if (notesResult.status === 'fulfilled') setNotes(Array.isArray(notesResult.value) ? notesResult.value : []);
      else setActionError('Customer details loaded, but internal notes could not be retrieved.');
      if (canViewPlayback) {
        setPlayback(playbackResult.status === 'fulfilled' ? playbackResult.value : { unavailable: true, sessions: [], events: [] });
      }
    } catch (cause) { setActionError(errorMessage(cause)); }
  };

  const handleSearch = filterMethods.handleSubmit((data) => {
    setPagination((current) => ({ ...current, page: 0 }));
    setFilters((current) => ({ ...current, search: (data.search || '').trim() }));
  });

  const submitNoteAction = noteMethods.handleSubmit(async (data) => {
    if (!selected || action?.type !== 'note') return;
    setBusy(true); setActionError(''); setNotice('');
    try {
      const created = await dispatch(addCustomerNote({ id: selected.id, payload: { note: data.note.trim() } })).unwrap();
      setNotes((current) => [created, ...current]);
      noteMethods.reset({ note: '' });
      setNotice('Internal note added.');
      setAction(null);
    } catch (cause) { setActionError(errorMessage(cause)); }
    finally { setBusy(false); }
  });

  const submitAction = actionMethods.handleSubmit(async (data) => {
    if (!selected || !action || action.type === 'note') return;
    if (action.type === 'edit' && !data.email.trim()) {
      actionMethods.setError('email', { message: 'Email is required.' });
      return;
    }
    setBusy(true); setActionError(''); setNotice('');
    try {
      if (action.type === 'status') await dispatch(setCustomerStatus({ id: selected.id, payload: { status: action.status, reason: data.reason.trim() } })).unwrap();
      if (action.type === 'reset') await dispatch(sendCustomerPasswordReset({ id: selected.id, payload: { reason: data.reason.trim() } })).unwrap();
      if (action.type === 'edit') {
        const accountPayload = {
          first_name: data.first_name,
          last_name: data.last_name,
          username: data.username,
          email: data.email,
          mobile: data.mobile,
          reason: data.reason.trim(),
        };
        const updated = await dispatch(updateCustomerAccount({ id: selected.id, payload: accountPayload })).unwrap();
        setDetail((current) => current ? { ...current, customer: { ...current.customer, ...updated } } : current);
      }
      await load();
      setNotice(action.type === 'reset' ? 'Password reset assistance was queued through the account recovery flow.' : action.type === 'edit' ? 'Customer account details updated.' : 'Customer account status updated.');
      setAction(null);
      actionMethods.reset(defaultAccountValues);
      if (action.type === 'status') { setSelected(null); setDetail(null); }
    } catch (cause) { setActionError(errorMessage(cause)); }
    finally { setBusy(false); }
  });

  if (!canView) return <DashboardContent><Alert severity="error">You do not have permission to view customer accounts.</Alert></DashboardContent>;

  return (
    <DashboardContent>
      <RbacPageHeader title="Customers" description="Search customer accounts, inspect their OTT activity, and perform audited account support actions." />
      <Box sx={{ mb: 3 }}><SectionAnalyticsSummary domain="customers" /></Box>
      {error && <Alert severity="error" sx={{ mb: 2 }}>{error}</Alert>}
      {notice && <Alert severity="success" sx={{ mb: 2 }}>{notice}</Alert>}
      <Paper variant="outlined" sx={{ p: 2, mb: 2 }}>
        <Form methods={filterMethods} onSubmit={handleSearch}>
          <Stack direction="row" flexWrap="wrap" alignItems="center" spacing={1.5} useFlexGap>
            <Field.Text name="search" size="small" label="Search name, email, phone or customer ID" fullWidth={false} sx={{ minWidth: { xs: '100%', md: 260 }, flex: '2 1 260px' }} />
            <Field.Select name="status" size="small" label="Account status" fullWidth={false} onChange={(event) => { filterMethods.setValue('status', event.target.value); updateFilter('status', event.target.value); }} sx={{ minWidth: 170, flex: '1 1 170px' }}>
              <MenuItem value="">All customers</MenuItem><MenuItem value="active">Active</MenuItem><MenuItem value="suspended">Suspended</MenuItem><MenuItem value="banned">Banned</MenuItem>
            </Field.Select>
            <Field.Select name="subscription_lifecycle" size="small" label="Subscription" fullWidth={false} onChange={(event) => { filterMethods.setValue('subscription_lifecycle', event.target.value); updateFilter('subscription_lifecycle', event.target.value); }} sx={{ minWidth: 210, flex: '1 1 210px' }}>
              <MenuItem value="">All subscription states</MenuItem><MenuItem value="active">Current non-trial subscription</MenuItem><MenuItem value="expiring_7_days">Non-trial expiry within 7 days</MenuItem><MenuItem value="expired">Expired, no current non-trial access</MenuItem><MenuItem value="trial">Current trial</MenuItem><MenuItem value="none">No active subscription records</MenuItem>
            </Field.Select>
            <Field.Select name="device_presence" size="small" label="Registered devices" fullWidth={false} onChange={(event) => { filterMethods.setValue('device_presence', event.target.value); updateFilter('device_presence', event.target.value); }} sx={{ minWidth: 180, flex: '1 1 180px' }}>
              <MenuItem value="">Any device status</MenuItem><MenuItem value="registered">Has registered device</MenuItem><MenuItem value="none">No active devices</MenuItem>
            </Field.Select>
            <Field.DatePicker name="registered_from" size="small" label="Registered from (UTC)" fullWidth={false} valueFormat="YYYY-MM-DD" onValueChange={(value) => updateFilter('registered_from', value)} sx={{ minWidth: 175, flex: '1 1 175px' }} />
            <Field.DatePicker name="registered_to" size="small" label="Registered to (UTC)" fullWidth={false} valueFormat="YYYY-MM-DD" onValueChange={(value) => updateFilter('registered_to', value)} sx={{ minWidth: 175, flex: '1 1 175px' }} />
            <Button type="submit" variant="contained">Search</Button>
            <Button onClick={() => { filterMethods.reset(defaultFilterValues); setPagination((current) => ({ ...current, page: 0 })); setFilters(defaultFilterValues); }}>Reset</Button>
          </Stack>
        </Form>
      </Paper>
      <TableContainer component={Paper} variant="outlined">
        <Table size="small">
          <TableHead><TableRow>{['Customer', 'Email', 'Phone', 'Status', 'Joined', ''].map((title) => <TableCell key={title}>{title}</TableCell>)}</TableRow></TableHead>
          <TableBody>
            {loading ? (
              <TableSkeletonRows columns={6} rows={5} hasAvatar={false} hasAction statusCol={3} />
            ) : (
              <>
                {rows.length === 0 && <TableRow><TableCell colSpan={6} align="center" sx={{ py: 5 }}>No customers match these filters.</TableCell></TableRow>}
                {rows.map((customer) => <TableRow key={customer.id} hover>
                  <TableCell><Typography variant="subtitle2">{displayName(customer)}</Typography><Typography variant="caption" color="text.secondary">Customer #{customer.id}</Typography></TableCell>
                  <TableCell>{customer.email || '—'}</TableCell><TableCell>{customer.mobile || '—'}</TableCell>
                  <TableCell><StatusChip status={customer.is_banned ? 'banned' : customer.status ? 'active' : 'suspended'} /></TableCell>
                  <TableCell>{formatDate(customer.created_at)}</TableCell><TableCell><RowActionsMenu><Stack direction="row" spacing={0.5}><ActionButton action="details" onClick={() => openDetails(customer)}>Customer 360°</ActionButton><ActionButton action="analytics" onClick={() => setAnalyticsCustomer(customer)}>Analytics</ActionButton></Stack></RowActionsMenu></TableCell>
                </TableRow>)}
              </>
            )}
          </TableBody>
        </Table>
        <TablePagination component="div" count={total} page={pagination.page} rowsPerPage={pagination.perPage} onPageChange={(_event, page) => setPagination((current) => ({ ...current, page }))} onRowsPerPageChange={(event) => setPagination({ page: 0, perPage: Number(event.target.value) })} rowsPerPageOptions={[10, 25, 50, 100]} />
      </TableContainer>

      <Dialog open={Boolean(selected)} onClose={() => { setSelected(null); setDetail(null); }} fullWidth maxWidth="lg">
        <DialogTitle>{selected ? `Customer 360° — ${displayName(selected)}` : 'Customer details'}</DialogTitle>
        <DialogContent dividers>
          {selected && <Stack spacing={2}>
            {!detail && <DetailDrawerSkeleton kpis={4} charts={1} />}
            {detail && <>
              <Stack direction={{ xs: 'column', md: 'row' }} justifyContent="space-between" spacing={1}>
                <Box><Typography variant="body2">{detail.customer.email} · {detail.customer.mobile || 'No phone'} · Joined {formatDate(detail.customer.created_at)}</Typography><StatusChip sx={{ mt: 1 }} status={detail.customer.is_banned ? 'banned' : detail.customer.status ? 'active' : 'suspended'} /></Box>
                <Stack direction="row" spacing={1} flexWrap="wrap">
                  {canEdit && <Button onClick={() => { actionMethods.reset({ reason: '', first_name: detail.customer.first_name || '', last_name: detail.customer.last_name || '', username: detail.customer.username || '', email: detail.customer.email || '', mobile: detail.customer.mobile || '' }); setAction({ type: 'edit' }); }}>Edit account</Button>}
                  {canEdit && <Button onClick={() => { actionMethods.reset(defaultAccountValues); setAction({ type: 'reset' }); }}>Send password reset</Button>}
                  {(detail.customer.is_banned ? canBan : canSuspend) && <Button color={detail.customer.status && !detail.customer.is_banned ? 'warning' : 'success'} onClick={() => { actionMethods.reset(defaultAccountValues); setAction({ type: 'status', status: detail.customer.status && !detail.customer.is_banned ? 'suspended' : 'active' }); }}>{detail.customer.status && !detail.customer.is_banned ? 'Suspend account' : 'Restore account'}</Button>}
                  {canBan && !detail.customer.is_banned && <Button color="error" onClick={() => { actionMethods.reset(defaultAccountValues); setAction({ type: 'status', status: 'banned' }); }}>Ban account</Button>}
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
                {canEdit && <Form methods={noteMethods} onSubmit={(event) => { event.preventDefault(); setAction({ type: 'note' }); }}><Stack direction={{ xs: 'column', md: 'row' }} spacing={1}><Field.Text name="note" size="small" multiline minRows={2} label="Add internal note" /><Button type="submit" disabled={!noteInputValue?.trim()}>Add note</Button></Stack></Form>}
              </Box>
            </>}
          </Stack>}
        </DialogContent>
        <DialogActions><Button onClick={() => { setSelected(null); setDetail(null); setPlayback(null); }}>Close</Button></DialogActions>
      </Dialog>

      <Dialog open={Boolean(action)} onClose={() => !busy && setAction(null)} fullWidth maxWidth="sm">
        {action?.type === 'note' ? (
          <Form methods={noteMethods} onSubmit={submitNoteAction}>
            <DialogTitle>Add internal note</DialogTitle>
            <DialogContent><Stack spacing={2} sx={{ pt: 1 }}>
              <Field.Text name="note" multiline minRows={4} label="Internal note *" />
            </Stack></DialogContent>
            <DialogActions><Button disabled={busy} onClick={() => setAction(null)}>Cancel</Button><Button type="submit" disabled={busy} variant="contained">{busy ? 'Saving…' : 'Confirm'}</Button></DialogActions>
          </Form>
        ) : (
          <Form methods={actionMethods} onSubmit={submitAction}>
            <DialogTitle>{action?.type === 'reset' ? 'Password reset assistance' : action?.type === 'edit' ? 'Edit customer account' : 'Confirm account change'}</DialogTitle>
            <DialogContent><Stack spacing={2} sx={{ pt: 1 }}>
              {action?.type === 'status' && <Alert severity="warning">This changes account access and is recorded in the audit log.</Alert>}
              <Field.Text name="reason" multiline minRows={3} label="Required reason *" inputProps={{ maxLength: 1000 }} />
              {action?.type === 'edit' && <>
                {['first_name', 'last_name', 'username', 'email', 'mobile'].map((field) => <Field.Text key={field} name={field} label={field.replaceAll('_', ' ')} />)}
              </>}
            </Stack></DialogContent>
            <DialogActions><Button disabled={busy} onClick={() => setAction(null)}>Cancel</Button><Button type="submit" disabled={busy} variant="contained">{busy ? 'Saving…' : 'Confirm'}</Button></DialogActions>
          </Form>
        )}
      </Dialog>

      <EntityAnalyticsDrawer
        open={Boolean(analyticsCustomer)}
        onClose={() => setAnalyticsCustomer(null)}
        entityType="customer"
        entityId={analyticsCustomer?.id}
        title={analyticsCustomer ? displayName(analyticsCustomer) : ''}
      />
    </DashboardContent>
  );
}

function DataSection({ title, rows = [], columns }) {
  return <Box><Typography variant="subtitle2" sx={{ mb: 1 }}>{title} ({rows.length})</Typography><TableContainer component={Paper} variant="outlined"><Table size="small"><TableHead><TableRow>{columns.map((column) => <TableCell key={column}>{column.replaceAll('_', ' ')}</TableCell>)}</TableRow></TableHead><TableBody>{rows.length === 0 ? <TableRow><TableCell colSpan={columns.length} align="center">No records.</TableCell></TableRow> : rows.slice(0, 20).map((row, index) => <TableRow key={row.id || index}>{columns.map((column) => <TableCell key={column}>{row[column] === null || row[column] === undefined || row[column] === '' ? '—' : String(row[column])}</TableCell>)}</TableRow>)}</TableBody></Table></TableContainer></Box>;
}
