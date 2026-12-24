'use client';

import { z as zod } from 'zod';
import { useCallback, useEffect, useState } from 'react';
import { useForm } from 'react-hook-form';
import { zodResolver } from '@hookform/resolvers/zod';
import { fMinorCurrency } from 'src/utils/format-number';
import Alert from '@mui/material/Alert';
import Box from '@mui/material/Box';
import Button from '@mui/material/Button';
import Card from '@mui/material/Card';
import CardContent from '@mui/material/CardContent';
import Dialog from '@mui/material/Dialog';
import DialogActions from '@mui/material/DialogActions';
import DialogContent from '@mui/material/DialogContent';
import DialogTitle from '@mui/material/DialogTitle';
import Grid from '@mui/material/Grid';
import MenuItem from '@mui/material/MenuItem';
import Stack from '@mui/material/Stack';
import Table from '@mui/material/Table';
import TableBody from '@mui/material/TableBody';
import TableCell from '@mui/material/TableCell';
import TableHead from '@mui/material/TableHead';
import TablePagination from '@mui/material/TablePagination';
import TableRow from '@mui/material/TableRow';
import Typography from '@mui/material/Typography';
import { Form, Field } from 'src/components/hook-form';
import { KpiRowSkeleton, TableSkeletonRows } from 'src/components/skeletons';
import { StatusChip, ActionButton } from 'src/components/status';
import { DashboardContent } from 'src/layouts/dashboard';
import { useAuthContext } from 'src/auth/hooks';
import { PERMISSIONS, hasPermission } from 'src/features/rbac/permissions';
import { RbacPageHeader } from 'src/features/rbac/components/RbacPageHeader';
import { useAppDispatch, useAppSelector } from 'src/store/hooks';
import {
  createExpenseClaim,
  fetchExpenseClaims,
  fetchExpenseClaimsSummary,
  reviewExpenseClaim,
  selectFinance,
} from 'src/store/slices/financeSlice';
import { SectionAnalyticsSummary } from 'src/features/analytics/components/SectionAnalyticsSummary';
import { RowActionsMenu } from 'src/components/row-actions-menu';

const categories = [
  ['content_acquisition', 'Content acquisition'],
  ['infrastructure', 'Infrastructure'],
  ['marketing', 'Marketing'],
  ['operations', 'Operations'],
];
const emptyClaimForm = {
  supplier_name: '',
  supplier_invoice_number: '',
  category: 'operations',
  incurred_on: '',
  amount_minor: '',
  currency: 'BDT',
  description: '',
  evidence_reference: '',
  submission_reason: '',
};
const ClaimSchema = zod.object({
  supplier_name: zod.string().trim().min(1, 'Supplier name is required.').max(160),
  supplier_invoice_number: zod.string().trim().min(1, 'Supplier invoice number is required.').max(120),
  category: zod.string().min(1, 'Expense category is required.'),
  incurred_on: zod.string().trim().min(1, 'Invoice date is required.'),
  amount_minor: zod.coerce.number().int('Amount must be a whole number.').min(1, 'Amount must be at least 1.'),
  currency: zod.string().trim().regex(/^[A-Za-z]{3}$/, 'Currency code must be 3 letters.'),
  description: zod.string().trim().min(5, 'Description must be at least 5 characters.').max(5000),
  evidence_reference: zod.string().trim().min(3, 'Invoice evidence reference must be at least 3 characters.').max(255),
  submission_reason: zod.string().trim().min(5, 'Submission justification must be at least 5 characters.').max(1000),
});
const DecisionSchema = zod.object({
  reason: zod.string().trim().min(5, 'Decision reason must be at least 5 characters.').max(1000),
});
const errorText = (error) => (typeof error === 'string' ? error : error?.response?.data?.message || error?.message || 'The expense claim operation could not be completed.');
const dateText = (value) => {
  if (!value) return '—';
  if (/^\d{4}-\d{2}-\d{2}$/.test(value)) {
    const [year, month, day] = value.split('-').map(Number);
    return new Date(year, month - 1, day).toLocaleDateString();
  }
  return new Date(value).toLocaleDateString();
};

function Metric({ title, value }) {
  return <Card><CardContent><Typography variant="body2" color="text.secondary">{title}</Typography><Typography variant="h4">{value ?? '—'}</Typography></CardContent></Card>;
}

export function ExpenseClaimsPage() {
  const dispatch = useAppDispatch();
  const { data: claimsPage, loading, error: fetchError } = useAppSelector((state) => selectFinance(state).expenseClaims);
  const claims = claimsPage?.data || [];
  const meta = {
    total: claimsPage?.total || 0,
    current_page: claimsPage?.current_page || 1,
    last_page: claimsPage?.last_page || 1,
  };
  const { user } = useAuthContext();
  const canView = hasPermission(user, PERMISSIONS.FINANCE_EXPENSES_VIEW);
  const canManage = hasPermission(user, PERMISSIONS.FINANCE_EXPENSES_MANAGE);
  const canApprove = hasPermission(user, PERMISSIONS.FINANCE_EXPENSES_APPROVE);
  const canAccess = hasPermission(user, PERMISSIONS.FINANCE_EXPENSES_VIEW);
  const [summary, setSummary] = useState(null);
  const [filters, setFilters] = useState({ search: '', category: '', status: '' });
  const [page, setPage] = useState(0);
  const [rowsPerPage, setRowsPerPage] = useState(25);
  const [createOpen, setCreateOpen] = useState(false);
  const [decisionTarget, setDecisionTarget] = useState(null);
  const [busy, setBusy] = useState(false);
  const [actionError, setActionError] = useState('');
  const [notice, setNotice] = useState('');
  const error = actionError || fetchError;

  const filterMethods = useForm({ defaultValues: { search: '', category: '', status: '' } });
  const createMethods = useForm({ resolver: zodResolver(ClaimSchema), defaultValues: emptyClaimForm });
  const decisionMethods = useForm({ resolver: zodResolver(DecisionSchema), defaultValues: { reason: '' } });

  const refresh = useCallback(async () => {
    if (!canView) return;
    setActionError('');
    await Promise.all([
      dispatch(fetchExpenseClaims({ ...filters, page: page + 1, per_page: rowsPerPage })),
      dispatch(fetchExpenseClaimsSummary()).unwrap()
        .then((nextSummary) => setSummary(nextSummary))
        .catch((cause) => setActionError(errorText(cause))),
    ]);
  }, [canView, dispatch, filters, page, rowsPerPage]);

  useEffect(() => {
    if (!canView) return undefined;
    let cancelled = false;
    (async () => {
      await Promise.all([
        dispatch(fetchExpenseClaims({ ...filters, page: page + 1, per_page: rowsPerPage })),
        dispatch(fetchExpenseClaimsSummary()).unwrap()
          .then((nextSummary) => {
            if (!cancelled) {
              setActionError('');
              setSummary(nextSummary);
            }
          })
          .catch((cause) => {
            if (!cancelled) setActionError(errorText(cause));
          }),
      ]);
    })();
    return () => {
      cancelled = true;
    };
  }, [canView, dispatch, filters, page, rowsPerPage]);

  const submitClaim = createMethods.handleSubmit(async (data) => {
    setBusy(true); setActionError(''); setNotice('');
    try {
      const result = await dispatch(createExpenseClaim({
        supplier_name: data.supplier_name.trim(),
        supplier_invoice_number: data.supplier_invoice_number.trim(),
        category: data.category,
        description: data.description.trim(),
        amount_minor: String(data.amount_minor).trim(),
        currency: data.currency.toUpperCase().trim(),
        incurred_on: data.incurred_on,
        evidence_reference: data.evidence_reference.trim(),
        submission_reason: data.submission_reason.trim(),
        idempotency_key: window.crypto.randomUUID(),
      })).unwrap();
      setCreateOpen(false);
      setNotice(result.idempotent_replay ? 'The earlier expense claim submission was recovered.' : 'Expense claim submitted for independent approval.');
      await refresh();
    } catch (cause) { setActionError(errorText(cause)); }
    finally { setBusy(false); }
  });

  const reviewClaim = decisionMethods.handleSubmit(async (data) => {
    if (!decisionTarget) return;
    const reason = data.reason.trim();
    setBusy(true); setActionError(''); setNotice('');
    try {
      await dispatch(reviewExpenseClaim({ id: decisionTarget.id, payload: { decision: decisionTarget.decision, reason } })).unwrap();
      setDecisionTarget(null);
      setNotice(decisionTarget.decision === 'approve' ? 'Expense claim approved. No payment was executed.' : 'Expense claim rejected.');
      await refresh();
    } catch (cause) { setActionError(errorText(cause)); }
    finally { setBusy(false); }
  });

  if (!canAccess) return <DashboardContent><Alert severity="error">You do not have permission to manage finance expense claims.</Alert></DashboardContent>;

  return (
    <DashboardContent>
      <RbacPageHeader title="Expense claims" description="Register supplier invoice claims and route them through independent finance review." />
      <Box sx={{ mb: 3 }}><SectionAnalyticsSummary domain="expenses" /></Box>
      <Stack spacing={2}>
        {error && <Alert severity="error">{error}</Alert>}
        {notice && <Alert severity="success">{notice}</Alert>}
        <Alert severity="info">These records track claims and approval decisions only. Approval does not prove a payment was made, post a general-ledger entry, or create a provider settlement record. Amounts are entered in minor units to avoid floating-point currency conversion.</Alert>
        {canView && (loading && !summary ? (
          <KpiRowSkeleton count={4} />
        ) : (
          <Grid container spacing={2}>
            <Grid item xs={12} sm={6} md={3}><Metric title="Pending approval" value={summary?.pending_approval} /></Grid>
            <Grid item xs={12} sm={6} md={3}><Metric title="Rejected claims" value={summary?.rejected} /></Grid>
            {(summary?.approved_claims || []).map((item) => <Grid key={item.currency} item xs={12} sm={6} md={3}><Metric title={`Approved claims · ${item.currency} minor units`} value={item.approved_claims_minor} /></Grid>)}
          </Grid>
        ))}
        {canManage && <Stack direction="row" justifyContent="flex-end"><Button variant="contained" onClick={() => { createMethods.reset(emptyClaimForm); setCreateOpen(true); }}>Submit expense claim</Button></Stack>}
        {canView && <Card><CardContent>
          <Form methods={filterMethods}>
            <Stack direction={{ xs: 'column', md: 'row' }} justifyContent="space-between" spacing={1} sx={{ mb: 2 }}>
              <Typography variant="h6">Supplier invoice claims</Typography>
              <Field.Text name="search" size="small" label="Search supplier or invoice" fullWidth={false} onChange={(event) => { filterMethods.setValue('search', event.target.value); setPage(0); setFilters((current) => ({ ...current, search: event.target.value })); }} />
              <Field.Select name="category" size="small" label="Category" fullWidth={false} sx={{ minWidth: 180 }} onChange={(event) => { filterMethods.setValue('category', event.target.value); setPage(0); setFilters((current) => ({ ...current, category: event.target.value })); }}><MenuItem value="">All categories</MenuItem>{categories.map(([value, label]) => <MenuItem key={value} value={value}>{label}</MenuItem>)}</Field.Select>
              <Field.Select name="status" size="small" label="Status" fullWidth={false} sx={{ minWidth: 170 }} onChange={(event) => { filterMethods.setValue('status', event.target.value); setPage(0); setFilters((current) => ({ ...current, status: event.target.value })); }}><MenuItem value="">All statuses</MenuItem>{[['pending_approval', 'Pending approval'], ['approved', 'Approved'], ['rejected', 'Rejected']].map(([value, label]) => <MenuItem key={value} value={value}>{label}</MenuItem>)}</Field.Select>
            </Stack>
          </Form>
          <Table size="small" sx={{ minWidth: 1000 }}><TableHead><TableRow>{['Supplier / invoice', 'Category', 'Description', 'Amount (minor units)', 'Incurred', 'Status', 'Submitted by', 'Review', 'Actions'].map((label) => <TableCell key={label}>{label}</TableCell>)}</TableRow></TableHead><TableBody>
            {loading ? (
              <TableSkeletonRows columns={9} rows={5} hasAction statusCol={5} />
            ) : claims.length === 0 ? (
              <TableRow><TableCell colSpan={9} align="center">No expense claims match these filters.</TableCell></TableRow>
            ) : (
              claims.map((claim) => <TableRow key={claim.id} hover>
                <TableCell>{claim.supplier_name}<Typography display="block" variant="caption" color="text.secondary">{claim.supplier_invoice_number}</Typography></TableCell>
                <TableCell>{claim.category.replaceAll('_', ' ')}</TableCell><TableCell sx={{ maxWidth: 260 }}>{claim.description}<Typography display="block" variant="caption" color="text.secondary">Evidence: {claim.evidence_reference}</Typography></TableCell>
                <TableCell sx={{ whiteSpace: 'nowrap' }}>{fMinorCurrency(claim.amount_minor, claim.currency)}</TableCell><TableCell>{dateText(claim.incurred_on)}</TableCell>
                <TableCell><StatusChip status={claim.status} />{claim.decision_reason && <Typography display="block" variant="caption">{claim.decision_reason}</Typography>}</TableCell>
                <TableCell>{[claim.submitter_first_name, claim.submitter_last_name].filter(Boolean).join(' ') || claim.submitter_email || `Staff ${claim.submitted_by}`}</TableCell>
                <TableCell>{[claim.reviewer_first_name, claim.reviewer_last_name].filter(Boolean).join(' ') || claim.reviewer_email || '—'}</TableCell>
                <TableCell><RowActionsMenu>{canApprove && claim.status === 'pending_approval' && Number(claim.submitted_by) !== Number(user?.id) && <Stack direction="row" spacing={0.5}><ActionButton action="reject" disabled={busy} onClick={() => { decisionMethods.reset({ reason: '' }); setDecisionTarget({ id: claim.id, decision: 'reject', supplier: claim.supplier_name }); }}>Reject</ActionButton><ActionButton action="approve" disabled={busy} onClick={() => { decisionMethods.reset({ reason: '' }); setDecisionTarget({ id: claim.id, decision: 'approve', supplier: claim.supplier_name }); }}>Approve</ActionButton></Stack>}</RowActionsMenu></TableCell>
              </TableRow>)
            )}
          </TableBody></Table>
          <TablePagination component="div" count={meta.total} page={page} onPageChange={(_, value) => setPage(value)} rowsPerPage={rowsPerPage} onRowsPerPageChange={(event) => { setRowsPerPage(Number(event.target.value)); setPage(0); }} rowsPerPageOptions={[10, 25, 50]} />
        </CardContent></Card>}
      </Stack>

      <Dialog open={createOpen} onClose={() => !busy && setCreateOpen(false)} fullWidth maxWidth="md">
        <DialogTitle>Submit expense claim</DialogTitle>
        <Form methods={createMethods} onSubmit={submitClaim}><DialogContent><Stack spacing={2} sx={{ pt: 1 }}>
          <Alert severity="warning">Submission records a supplier claim for independent review. Use the exact currency minor-unit amount shown in the invoice; do not convert or round in this form.</Alert>
          <Grid container spacing={1.5}>
            <Grid item xs={12} sm={6}><Field.Text name="supplier_name" label="Supplier name *" inputProps={{ maxLength: 160 }} /></Grid>
            <Grid item xs={12} sm={6}><Field.Text name="supplier_invoice_number" label="Supplier invoice number *" inputProps={{ maxLength: 120 }} /></Grid>
            <Grid item xs={12} sm={6}><Field.Select name="category" label="Expense category *">{categories.map(([value, label]) => <MenuItem key={value} value={value}>{label}</MenuItem>)}</Field.Select></Grid>
            <Grid item xs={12} sm={6}><Field.DatePicker name="incurred_on" label="Invoice date *" valueFormat="YYYY-MM-DD" /></Grid>
            <Grid item xs={12} sm={6}><Field.Text name="amount_minor" label="Amount (minor units) *" type="number" inputProps={{ min: 1, step: 1, max: 9223372036854775807 }} /></Grid>
            <Grid item xs={12} sm={6}><Field.Text name="currency" label="Currency code *" inputProps={{ minLength: 3, maxLength: 3 }} /></Grid>
            <Grid item xs={12}><Field.Text name="description" label="Description *" multiline minRows={2} inputProps={{ minLength: 5, maxLength: 5000 }} /></Grid>
            <Grid item xs={12}><Field.Text name="evidence_reference" label="Invoice evidence reference *" helperText="Reference an authorized document location or finance evidence ID; no file is uploaded here." inputProps={{ minLength: 3, maxLength: 255 }} /></Grid>
            <Grid item xs={12}><Field.Text name="submission_reason" label="Submission justification *" multiline minRows={2} inputProps={{ minLength: 5, maxLength: 1000 }} /></Grid>
          </Grid>
        </Stack></DialogContent><DialogActions><Button onClick={() => setCreateOpen(false)} disabled={busy}>Cancel</Button><Button type="submit" variant="contained" disabled={busy}>{busy ? 'Submitting…' : 'Submit for review'}</Button></DialogActions></Form>
      </Dialog>

      <Dialog open={Boolean(decisionTarget)} onClose={() => !busy && setDecisionTarget(null)} fullWidth maxWidth="sm">
        <DialogTitle>{decisionTarget?.decision === 'approve' ? 'Approve expense claim' : 'Reject expense claim'}</DialogTitle>
        <Form methods={decisionMethods} onSubmit={reviewClaim}><DialogContent><Stack spacing={2} sx={{ pt: 1 }}>
          <Alert severity="info">This decision records approval status only. It does not release funds or mark an invoice paid.</Alert>
          <Typography variant="body2">Supplier: {decisionTarget?.supplier}</Typography>
          <Field.Text name="reason" label="Decision reason *" multiline minRows={3} inputProps={{ minLength: 5, maxLength: 1000 }} />
        </Stack></DialogContent><DialogActions><Button onClick={() => setDecisionTarget(null)} disabled={busy}>Cancel</Button><Button type="submit" variant="contained" color={decisionTarget?.decision === 'reject' ? 'error' : 'primary'} disabled={busy}>{busy ? 'Saving…' : 'Record decision'}</Button></DialogActions></Form>
      </Dialog>
    </DashboardContent>
  );
}
