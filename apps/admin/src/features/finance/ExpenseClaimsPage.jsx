'use client';

import { useCallback, useEffect, useState } from 'react';
import Alert from '@mui/material/Alert';
import Button from '@mui/material/Button';
import Card from '@mui/material/Card';
import CardContent from '@mui/material/CardContent';
import Chip from '@mui/material/Chip';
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
import TextField from '@mui/material/TextField';
import Typography from '@mui/material/Typography';
import { DashboardContent } from 'src/layouts/dashboard';
import { useAuthContext } from 'src/auth/hooks';
import { hasPermission } from 'src/features/rbac/permissions';
import { RbacPageHeader } from 'src/features/rbac/components/RbacPageHeader';
import { expenseClaimsApi } from './expenseClaims.api';

const categories = [
  ['content_acquisition', 'Content acquisition'],
  ['infrastructure', 'Infrastructure'],
  ['marketing', 'Marketing'],
  ['operations', 'Operations'],
];
const errorText = (error) => error?.response?.data?.message || 'The expense claim operation could not be completed.';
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
  const { user } = useAuthContext();
  const canView = hasPermission(user, 'finance.expenses.view');
  const canManage = hasPermission(user, 'finance.expenses.manage');
  const canApprove = hasPermission(user, 'finance.expenses.approve');
  const canAccess = hasPermission(user, 'finance.expenses.view');
  const [summary, setSummary] = useState(null);
  const [claims, setClaims] = useState([]);
  const [meta, setMeta] = useState({ total: 0, current_page: 1, last_page: 1 });
  const [filters, setFilters] = useState({ search: '', category: '', status: '' });
  const [page, setPage] = useState(0);
  const [rowsPerPage, setRowsPerPage] = useState(25);
  const [createOpen, setCreateOpen] = useState(false);
  const [decisionTarget, setDecisionTarget] = useState(null);
  const [loading, setLoading] = useState(true);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');

  const refresh = useCallback(async () => {
    if (!canView) return;
    setLoading(true);
    setError('');
    try {
      const [nextSummary, nextPage] = await Promise.all([
        expenseClaimsApi.summary(),
        expenseClaimsApi.list({ ...filters, page: page + 1, per_page: rowsPerPage }),
      ]);
      setSummary(nextSummary);
      setClaims(nextPage.data || []);
      setMeta({ total: nextPage.total || 0, current_page: nextPage.current_page || 1, last_page: nextPage.last_page || 1 });
    } catch (cause) {
      setError(errorText(cause));
    } finally {
      setLoading(false);
    }
  }, [canView, filters, page, rowsPerPage]);

  useEffect(() => { refresh(); }, [refresh]);

  const submitClaim = async (event) => {
    event.preventDefault();
    const form = new FormData(event.currentTarget);
    setBusy(true); setError(''); setNotice('');
    try {
      const result = await expenseClaimsApi.create({
        supplier_name: String(form.get('supplier_name')).trim(),
        supplier_invoice_number: String(form.get('supplier_invoice_number')).trim(),
        category: form.get('category'), description: String(form.get('description')).trim(),
        amount_minor: String(form.get('amount_minor')).trim(), currency: String(form.get('currency')).toUpperCase().trim(),
        incurred_on: form.get('incurred_on'), evidence_reference: String(form.get('evidence_reference')).trim(),
        submission_reason: String(form.get('submission_reason')).trim(), idempotency_key: window.crypto.randomUUID(),
      });
      setCreateOpen(false);
      setNotice(result.idempotent_replay ? 'The earlier expense claim submission was recovered.' : 'Expense claim submitted for independent approval.');
      await refresh();
    } catch (cause) { setError(errorText(cause)); }
    finally { setBusy(false); }
  };

  const reviewClaim = async (event) => {
    event.preventDefault();
    const reason = String(new FormData(event.currentTarget).get('reason') || '').trim();
    setBusy(true); setError(''); setNotice('');
    try {
      await expenseClaimsApi.review(decisionTarget.id, { decision: decisionTarget.decision, reason });
      setDecisionTarget(null);
      setNotice(decisionTarget.decision === 'approve' ? 'Expense claim approved. No payment was executed.' : 'Expense claim rejected.');
      await refresh();
    } catch (cause) { setError(errorText(cause)); }
    finally { setBusy(false); }
  };

  if (!canAccess) return <DashboardContent><Alert severity="error">You do not have permission to manage finance expense claims.</Alert></DashboardContent>;

  return (
    <DashboardContent>
      <RbacPageHeader title="Expense claims" description="Register supplier invoice claims and route them through independent finance review." />
      <Stack spacing={2}>
        {error && <Alert severity="error">{error}</Alert>}
        {notice && <Alert severity="success">{notice}</Alert>}
        <Alert severity="info">These records track claims and approval decisions only. Approval does not prove a payment was made, post a general-ledger entry, or create a provider settlement record. Amounts are entered in minor units to avoid floating-point currency conversion.</Alert>
        {canView && <Grid container spacing={2}>
          <Grid item xs={12} sm={6} md={3}><Metric title="Pending approval" value={summary?.pending_approval} /></Grid>
          <Grid item xs={12} sm={6} md={3}><Metric title="Rejected claims" value={summary?.rejected} /></Grid>
          {(summary?.approved_claims || []).map((item) => <Grid key={item.currency} item xs={12} sm={6} md={3}><Metric title={`Approved claims · ${item.currency} minor units`} value={item.approved_claims_minor} /></Grid>)}
        </Grid>}
        {canManage && <Stack direction="row" justifyContent="flex-end"><Button variant="contained" onClick={() => setCreateOpen(true)}>Submit expense claim</Button></Stack>}
        {canView && <Card><CardContent>
          <Stack direction={{ xs: 'column', md: 'row' }} justifyContent="space-between" spacing={1} sx={{ mb: 2 }}>
            <Typography variant="h6">Supplier invoice claims</Typography>
            <TextField size="small" label="Search supplier or invoice" value={filters.search} onChange={(event) => { setPage(0); setFilters((current) => ({ ...current, search: event.target.value })); }} />
            <TextField size="small" select label="Category" value={filters.category} onChange={(event) => { setPage(0); setFilters((current) => ({ ...current, category: event.target.value })); }} sx={{ minWidth: 180 }}><MenuItem value="">All categories</MenuItem>{categories.map(([value, label]) => <MenuItem key={value} value={value}>{label}</MenuItem>)}</TextField>
            <TextField size="small" select label="Status" value={filters.status} onChange={(event) => { setPage(0); setFilters((current) => ({ ...current, status: event.target.value })); }} sx={{ minWidth: 170 }}><MenuItem value="">All statuses</MenuItem>{[['pending_approval', 'Pending approval'], ['approved', 'Approved'], ['rejected', 'Rejected']].map(([value, label]) => <MenuItem key={value} value={value}>{label}</MenuItem>)}</TextField>
          </Stack>
          <Table size="small" sx={{ minWidth: 1000 }}><TableHead><TableRow>{['Supplier / invoice', 'Category', 'Description', 'Amount (minor units)', 'Incurred', 'Status', 'Submitted by', 'Review', 'Actions'].map((label) => <TableCell key={label}>{label}</TableCell>)}</TableRow></TableHead><TableBody>
            {claims.map((claim) => <TableRow key={claim.id} hover>
              <TableCell>{claim.supplier_name}<Typography display="block" variant="caption" color="text.secondary">{claim.supplier_invoice_number}</Typography></TableCell>
              <TableCell>{claim.category.replaceAll('_', ' ')}</TableCell><TableCell sx={{ maxWidth: 260 }}>{claim.description}<Typography display="block" variant="caption" color="text.secondary">Evidence: {claim.evidence_reference}</Typography></TableCell>
              <TableCell>{claim.amount_minor} {claim.currency}</TableCell><TableCell>{dateText(claim.incurred_on)}</TableCell>
              <TableCell><Chip size="small" color={claim.status === 'approved' ? 'success' : claim.status === 'rejected' ? 'error' : 'warning'} label={claim.status.replaceAll('_', ' ')} />{claim.decision_reason && <Typography display="block" variant="caption">{claim.decision_reason}</Typography>}</TableCell>
              <TableCell>{[claim.submitter_first_name, claim.submitter_last_name].filter(Boolean).join(' ') || claim.submitter_email || `Staff ${claim.submitted_by}`}</TableCell>
              <TableCell>{[claim.reviewer_first_name, claim.reviewer_last_name].filter(Boolean).join(' ') || claim.reviewer_email || '—'}</TableCell>
              <TableCell>{canApprove && claim.status === 'pending_approval' && Number(claim.submitted_by) !== Number(user?.id) && <Stack direction="row"><Button size="small" color="error" disabled={busy} onClick={() => setDecisionTarget({ id: claim.id, decision: 'reject', supplier: claim.supplier_name })}>Reject</Button><Button size="small" disabled={busy} onClick={() => setDecisionTarget({ id: claim.id, decision: 'approve', supplier: claim.supplier_name })}>Approve</Button></Stack>}</TableCell>
            </TableRow>)}
            {!loading && claims.length === 0 && <TableRow><TableCell colSpan={9} align="center">No expense claims match these filters.</TableCell></TableRow>}
            {loading && <TableRow><TableCell colSpan={9} align="center">Loading expense claims…</TableCell></TableRow>}
          </TableBody></Table>
          <TablePagination component="div" count={meta.total} page={page} onPageChange={(_, value) => setPage(value)} rowsPerPage={rowsPerPage} onRowsPerPageChange={(event) => { setRowsPerPage(Number(event.target.value)); setPage(0); }} rowsPerPageOptions={[10, 25, 50]} />
        </CardContent></Card>}
      </Stack>

      <Dialog open={createOpen} onClose={() => !busy && setCreateOpen(false)} fullWidth maxWidth="md">
        <DialogTitle>Submit expense claim</DialogTitle>
        <form onSubmit={submitClaim}><DialogContent><Stack spacing={2} sx={{ pt: 1 }}>
          <Alert severity="warning">Submission records a supplier claim for independent review. Use the exact currency minor-unit amount shown in the invoice; do not convert or round in this form.</Alert>
          <Grid container spacing={1.5}>
            <Grid item xs={12} sm={6}><TextField name="supplier_name" label="Supplier name" required fullWidth inputProps={{ maxLength: 160 }} /></Grid>
            <Grid item xs={12} sm={6}><TextField name="supplier_invoice_number" label="Supplier invoice number" required fullWidth inputProps={{ maxLength: 120 }} /></Grid>
            <Grid item xs={12} sm={6}><TextField name="category" label="Expense category" select required fullWidth defaultValue="operations">{categories.map(([value, label]) => <MenuItem key={value} value={value}>{label}</MenuItem>)}</TextField></Grid>
            <Grid item xs={12} sm={6}><TextField name="incurred_on" label="Invoice date" type="date" required fullWidth InputLabelProps={{ shrink: true }} /></Grid>
            <Grid item xs={12} sm={6}><TextField name="amount_minor" label="Amount (minor units)" type="number" required fullWidth inputProps={{ min: 1, step: 1, max: 9223372036854775807 }} /></Grid>
            <Grid item xs={12} sm={6}><TextField name="currency" label="Currency code" required fullWidth defaultValue="BDT" inputProps={{ minLength: 3, maxLength: 3, pattern: '[A-Za-z]{3}' }} /></Grid>
            <Grid item xs={12}><TextField name="description" label="Description" required fullWidth multiline minRows={2} inputProps={{ minLength: 5, maxLength: 5000 }} /></Grid>
            <Grid item xs={12}><TextField name="evidence_reference" label="Invoice evidence reference" required fullWidth helperText="Reference an authorized document location or finance evidence ID; no file is uploaded here." inputProps={{ minLength: 3, maxLength: 255 }} /></Grid>
            <Grid item xs={12}><TextField name="submission_reason" label="Submission justification" required fullWidth multiline minRows={2} inputProps={{ minLength: 5, maxLength: 1000 }} /></Grid>
          </Grid>
        </Stack></DialogContent><DialogActions><Button onClick={() => setCreateOpen(false)} disabled={busy}>Cancel</Button><Button type="submit" variant="contained" disabled={busy}>{busy ? 'Submitting…' : 'Submit for review'}</Button></DialogActions></form>
      </Dialog>

      <Dialog open={Boolean(decisionTarget)} onClose={() => !busy && setDecisionTarget(null)} fullWidth maxWidth="sm">
        <DialogTitle>{decisionTarget?.decision === 'approve' ? 'Approve expense claim' : 'Reject expense claim'}</DialogTitle>
        <form onSubmit={reviewClaim}><DialogContent><Stack spacing={2} sx={{ pt: 1 }}>
          <Alert severity="info">This decision records approval status only. It does not release funds or mark an invoice paid.</Alert>
          <Typography variant="body2">Supplier: {decisionTarget?.supplier}</Typography>
          <TextField name="reason" label="Decision reason" required fullWidth multiline minRows={3} inputProps={{ minLength: 5, maxLength: 1000 }} />
        </Stack></DialogContent><DialogActions><Button onClick={() => setDecisionTarget(null)} disabled={busy}>Cancel</Button><Button type="submit" variant="contained" color={decisionTarget?.decision === 'reject' ? 'error' : 'primary'} disabled={busy}>{busy ? 'Saving…' : 'Record decision'}</Button></DialogActions></form>
      </Dialog>
    </DashboardContent>
  );
}
