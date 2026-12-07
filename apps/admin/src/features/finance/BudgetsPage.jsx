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
import { budgetsApi } from './budgets.api';

const categories = [['content_acquisition', 'Content acquisition'], ['infrastructure', 'Infrastructure'], ['marketing', 'Marketing'], ['operations', 'Operations']];
const errorText = (error) => error?.response?.data?.message || 'The budget operation could not be completed.';
const month = () => new Date().toISOString().slice(0, 7);

export function BudgetsPage() {
  const { user } = useAuthContext();
  const canView = hasPermission(user, 'finance.budgets.view');
  const canManage = hasPermission(user, 'finance.budgets.manage');
  const canApprove = hasPermission(user, 'finance.budgets.approve');
  const [rows, setRows] = useState([]);
  const [total, setTotal] = useState(0);
  const [period, setPeriod] = useState(month());
  const [category, setCategory] = useState('');
  const [currency, setCurrency] = useState('');
  const [page, setPage] = useState(0);
  const [rowsPerPage, setRowsPerPage] = useState(25);
  const [open, setOpen] = useState(false);
  const [target, setTarget] = useState(null);
  const [busy, setBusy] = useState(false);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');

  const refresh = useCallback(async () => {
    if (!canView) return;
    setLoading(true); setError('');
    try {
      const result = await budgetsApi.list({ period: period || undefined, category: category || undefined, currency: currency || undefined, page: page + 1, per_page: rowsPerPage });
      setRows(result.data || []); setTotal(result.total || 0);
    } catch (cause) { setError(errorText(cause)); }
    finally { setLoading(false); }
  }, [canView, category, currency, page, period, rowsPerPage]);

  useEffect(() => { refresh(); }, [refresh]);

  const submit = async (event) => {
    event.preventDefault(); const form = new FormData(event.currentTarget); setBusy(true); setError(''); setNotice('');
    try {
      await budgetsApi.create({ period: form.get('period'), category: form.get('category'), currency: String(form.get('currency')).toUpperCase(), amount_minor: String(form.get('amount_minor')), submission_reason: String(form.get('submission_reason')).trim(), idempotency_key: window.crypto.randomUUID() });
      setOpen(false); setNotice('Budget revision submitted for independent approval.'); await refresh();
    } catch (cause) { setError(errorText(cause)); }
    finally { setBusy(false); }
  };

  const review = async (event) => {
    event.preventDefault(); const reason = String(new FormData(event.currentTarget).get('reason') || '').trim(); setBusy(true); setError(''); setNotice('');
    try {
      await budgetsApi.review(target.id, { decision: target.decision, reason }); setTarget(null);
      setNotice(target.decision === 'approve' ? 'Budget revision approved and made current.' : 'Budget revision rejected.'); await refresh();
    } catch (cause) { setError(errorText(cause)); }
    finally { setBusy(false); }
  };

  if (!canView) return <DashboardContent><Alert severity="error">You do not have permission to view finance budgets.</Alert></DashboardContent>;

  return <DashboardContent>
    <RbacPageHeader title="Finance budgets" description="Track monthly allocations, review immutable revisions, and compare approved supplier claims." />
    <Stack spacing={2}>
      {error && <Alert severity="error">{error}</Alert>}{notice && <Alert severity="success">{notice}</Alert>}
      <Alert severity="info">Approved and pending claims are not paid expenses. This comparison shows submitted claim obligations against an approved allocation; it does not represent cash actuals, accounting entries, or settlement.</Alert>
      <Card><CardContent>
        <Stack direction={{ xs: 'column', md: 'row' }} spacing={2} alignItems={{ md: 'center' }} justifyContent="space-between" sx={{ mb: 2 }}>
          <Typography variant="h6">Monthly allocations</Typography>
          <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1}>
            <TextField size="small" label="Period" type="month" value={period} onChange={(event) => { setPage(0); setPeriod(event.target.value); }} InputLabelProps={{ shrink: true }} />
            <TextField size="small" select label="Category" value={category} onChange={(event) => { setPage(0); setCategory(event.target.value); }} sx={{ minWidth: 180 }}><MenuItem value="">All categories</MenuItem>{categories.map(([value, label]) => <MenuItem key={value} value={value}>{label}</MenuItem>)}</TextField>
            <TextField size="small" label="Currency" value={currency} onChange={(event) => { setPage(0); setCurrency(event.target.value.toUpperCase().slice(0, 3)); }} inputProps={{ maxLength: 3 }} sx={{ width: 110 }} />
            {canManage && <Button variant="contained" onClick={() => setOpen(true)}>Propose budget</Button>}
          </Stack>
        </Stack>
        <Table size="small" sx={{ minWidth: 950 }}><TableHead><TableRow>{['Period / category', 'Currency', 'Revision', 'Allocation (minor)', 'Approved claims (minor)', 'Pending claims (minor)', 'Status', 'Submitted by', 'Actions'].map((label) => <TableCell key={label}>{label}</TableCell>)}</TableRow></TableHead><TableBody>
          {rows.map((row) => <TableRow key={row.id} hover>
            <TableCell>{row.period}<Typography display="block" variant="caption" color="text.secondary">{row.category.replaceAll('_', ' ')}</Typography></TableCell>
            <TableCell>{row.currency}</TableCell><TableCell>v{row.revision}</TableCell><TableCell>{row.amount_minor}</TableCell>
            <TableCell>{row.approved_claims_minor}</TableCell><TableCell>{row.pending_claims_minor}</TableCell>
            <TableCell><Chip size="small" label={row.status.replaceAll('_', ' ')} color={row.status === 'approved' ? 'success' : row.status === 'pending_approval' ? 'warning' : row.status === 'rejected' ? 'error' : 'default'} />{row.decision_reason && <Typography display="block" variant="caption">{row.decision_reason}</Typography>}</TableCell>
            <TableCell>{row.submitter_name || `Staff ${row.submitted_by}`}</TableCell>
            <TableCell>{canApprove && row.status === 'pending_approval' && Number(row.submitted_by) !== Number(user?.id) && <Stack direction="row"><Button size="small" color="error" disabled={busy} onClick={() => setTarget({ id: row.id, decision: 'reject', label: `${row.period} · ${row.category}` })}>Reject</Button><Button size="small" disabled={busy} onClick={() => setTarget({ id: row.id, decision: 'approve', label: `${row.period} · ${row.category}` })}>Approve</Button></Stack>}</TableCell>
          </TableRow>)}
          {!loading && rows.length === 0 && <TableRow><TableCell colSpan={9} align="center">No budget revisions match these filters.</TableCell></TableRow>}
          {loading && <TableRow><TableCell colSpan={9} align="center">Loading budget revisions…</TableCell></TableRow>}
        </TableBody></Table>
        <TablePagination component="div" count={total} page={page} onPageChange={(_, value) => setPage(value)} rowsPerPage={rowsPerPage} onRowsPerPageChange={(event) => { setRowsPerPage(Number(event.target.value)); setPage(0); }} rowsPerPageOptions={[10, 25, 50]} />
      </CardContent></Card>
    </Stack>
    <Dialog open={open} onClose={() => !busy && setOpen(false)} fullWidth maxWidth="sm"><DialogTitle>Propose monthly budget</DialogTitle>
      <form onSubmit={submit}><DialogContent><Stack spacing={2} sx={{ pt: 1 }}>
        <Alert severity="warning">A proposal does not become the active allocation until an independent reviewer approves it. Amounts use invoice currency minor units.</Alert>
        <TextField name="period" label="Period" type="month" required defaultValue={period || month()} InputLabelProps={{ shrink: true }} />
        <TextField name="category" label="Category" select required defaultValue={category || 'operations'}>{categories.map(([value, label]) => <MenuItem key={value} value={value}>{label}</MenuItem>)}</TextField>
        <TextField name="currency" label="Currency code" required defaultValue={currency || 'BDT'} inputProps={{ minLength: 3, maxLength: 3, pattern: '[A-Za-z]{3}' }} />
        <TextField name="amount_minor" label="Monthly allocation (minor units)" type="number" required inputProps={{ min: 1, step: 1, max: 9223372036854775807 }} />
        <TextField name="submission_reason" label="Budget basis / reason" required multiline minRows={3} inputProps={{ minLength: 5, maxLength: 1000 }} />
      </Stack></DialogContent><DialogActions><Button onClick={() => setOpen(false)} disabled={busy}>Cancel</Button><Button type="submit" variant="contained" disabled={busy}>{busy ? 'Submitting…' : 'Submit for approval'}</Button></DialogActions></form>
    </Dialog>
    <Dialog open={Boolean(target)} onClose={() => !busy && setTarget(null)} fullWidth maxWidth="sm"><DialogTitle>{target?.decision === 'approve' ? 'Approve budget revision' : 'Reject budget revision'}</DialogTitle>
      <form onSubmit={review}><DialogContent><Stack spacing={2} sx={{ pt: 1 }}><Typography>{target?.label}</Typography><TextField name="reason" label="Decision reason" required multiline minRows={3} inputProps={{ minLength: 5, maxLength: 1000 }} /></Stack></DialogContent><DialogActions><Button onClick={() => setTarget(null)} disabled={busy}>Cancel</Button><Button type="submit" variant="contained" color={target?.decision === 'reject' ? 'error' : 'primary'} disabled={busy}>Record decision</Button></DialogActions></form>
    </Dialog>
  </DashboardContent>;
}
