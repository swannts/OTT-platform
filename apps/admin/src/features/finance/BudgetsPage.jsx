'use client';

import { z as zod } from 'zod';
import { useCallback, useEffect, useState } from 'react';
import { useForm } from 'react-hook-form';
import { zodResolver } from '@hookform/resolvers/zod';
import { fMinorCurrency } from 'src/utils/format-number';
import Alert from '@mui/material/Alert';
import Button from '@mui/material/Button';
import Card from '@mui/material/Card';
import CardContent from '@mui/material/CardContent';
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
import Typography from '@mui/material/Typography';
import { Form, Field } from 'src/components/hook-form';
import { TableSkeletonRows } from 'src/components/skeletons';
import { StatusChip, ActionButton } from 'src/components/status';
import { DashboardContent } from 'src/layouts/dashboard';
import { useAuthContext } from 'src/auth/hooks';
import { PERMISSIONS, hasPermission } from 'src/features/rbac/permissions';
import { RbacPageHeader } from 'src/features/rbac/components/RbacPageHeader';
import { SectionAnalyticsSummary } from 'src/features/analytics/components/SectionAnalyticsSummary';
import { useAppDispatch, useAppSelector } from 'src/store/hooks';
import { createBudget, fetchBudgets, reviewBudget, selectFinance } from 'src/store/slices/financeSlice';
import { RowActionsMenu } from 'src/components/row-actions-menu';

const categories = [['content_acquisition', 'Content acquisition'], ['infrastructure', 'Infrastructure'], ['marketing', 'Marketing'], ['operations', 'Operations']];
const errorText = (error) => (typeof error === 'string' ? error : error?.response?.data?.message || error?.message || 'The budget operation could not be completed.');
const month = () => new Date().toISOString().slice(0, 7);

const BudgetSchema = zod.object({
  period: zod.string().trim().min(1, 'Period is required.'),
  category: zod.string().min(1, 'Category is required.'),
  currency: zod.string().trim().regex(/^[A-Za-z]{3}$/, 'Currency code must be 3 letters.'),
  amount_minor: zod.coerce.number().int('Amount must be a whole number.').min(1, 'Amount must be at least 1.'),
  submission_reason: zod.string().trim().min(5, 'Budget basis / reason must be at least 5 characters.').max(1000),
});

const ReviewSchema = zod.object({
  reason: zod.string().trim().min(5, 'Decision reason must be at least 5 characters.').max(1000),
});

export function BudgetsPage() {
  const dispatch = useAppDispatch();
  const { data: budgetsPayload, loading, error: fetchError } = useAppSelector((state) => selectFinance(state).budgets);
  const rows = budgetsPayload?.data || [];
  const total = budgetsPayload?.total || 0;
  const { user } = useAuthContext();
  const canView = hasPermission(user, PERMISSIONS.FINANCE_BUDGETS_VIEW);
  const canManage = hasPermission(user, PERMISSIONS.FINANCE_BUDGETS_MANAGE);
  const canApprove = hasPermission(user, PERMISSIONS.FINANCE_BUDGETS_APPROVE);
  const [period, setPeriod] = useState(month());
  const [category, setCategory] = useState('');
  const [currency, setCurrency] = useState('');
  const [page, setPage] = useState(0);
  const [rowsPerPage, setRowsPerPage] = useState(25);
  const [open, setOpen] = useState(false);
  const [target, setTarget] = useState(null);
  const [busy, setBusy] = useState(false);
  const [actionError, setActionError] = useState('');
  const [notice, setNotice] = useState('');
  const error = actionError || fetchError;

  const filterMethods = useForm({ defaultValues: { period: month(), category: '', currency: '' } });
  const createMethods = useForm({
    resolver: zodResolver(BudgetSchema),
    defaultValues: { period: month(), category: 'operations', currency: 'BDT', amount_minor: '', submission_reason: '' },
  });
  const reviewMethods = useForm({
    resolver: zodResolver(ReviewSchema),
    defaultValues: { reason: '' },
  });

  const refresh = useCallback(() => {
    if (!canView) return Promise.resolve();
    return dispatch(fetchBudgets({ period: period || undefined, category: category || undefined, currency: currency || undefined, page: page + 1, per_page: rowsPerPage }));
  }, [canView, category, currency, dispatch, page, period, rowsPerPage]);

  useEffect(() => { refresh(); }, [refresh]);

  const submit = createMethods.handleSubmit(async (data) => {
    setBusy(true); setActionError(''); setNotice('');
    try {
      await dispatch(createBudget({
        period: data.period,
        category: data.category,
        currency: data.currency.toUpperCase(),
        amount_minor: String(data.amount_minor),
        submission_reason: data.submission_reason.trim(),
        idempotency_key: window.crypto.randomUUID(),
      })).unwrap();
      setOpen(false); setNotice('Budget revision submitted for independent approval.'); await refresh();
    } catch (cause) { setActionError(errorText(cause)); }
    finally { setBusy(false); }
  });

  const review = reviewMethods.handleSubmit(async (data) => {
    if (!target) return;
    setBusy(true); setActionError(''); setNotice('');
    try {
      await dispatch(reviewBudget({ id: target.id, payload: { decision: target.decision, reason: data.reason.trim() } })).unwrap(); setTarget(null);
      setNotice(target.decision === 'approve' ? 'Budget revision approved and made current.' : 'Budget revision rejected.'); await refresh();
    } catch (cause) { setActionError(errorText(cause)); }
    finally { setBusy(false); }
  });

  if (!canView) return <DashboardContent><Alert severity="error">You do not have permission to view finance budgets.</Alert></DashboardContent>;

  return <DashboardContent>
    <RbacPageHeader title="Finance budgets" description="Track monthly allocations, review immutable revisions, and compare approved supplier claims." />
    <Stack spacing={2}>
      <SectionAnalyticsSummary domain="expenses" defaultOpen={false} />
      {error && <Alert severity="error">{error}</Alert>}{notice && <Alert severity="success">{notice}</Alert>}
      <Alert severity="info">Approved and pending claims are not paid expenses. This comparison shows submitted claim obligations against an approved allocation; it does not represent cash actuals, accounting entries, or settlement.</Alert>
      <Card><CardContent>
        <Stack direction={{ xs: 'column', md: 'row' }} spacing={2} alignItems={{ md: 'center' }} justifyContent="space-between" sx={{ mb: 2 }}>
          <Typography variant="h6">Monthly allocations</Typography>
          <Form methods={filterMethods}>
            <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1}>
              <Field.Text name="period" size="small" label="Period" type="month" fullWidth={false} InputLabelProps={{ shrink: true }} onChange={(event) => { filterMethods.setValue('period', event.target.value); setPage(0); setPeriod(event.target.value); }} />
              <Field.Select name="category" size="small" label="Category" fullWidth={false} sx={{ minWidth: 180 }} onChange={(event) => { filterMethods.setValue('category', event.target.value); setPage(0); setCategory(event.target.value); }}><MenuItem value="">All categories</MenuItem>{categories.map(([value, label]) => <MenuItem key={value} value={value}>{label}</MenuItem>)}</Field.Select>
              <Field.Text name="currency" size="small" label="Currency" fullWidth={false} inputProps={{ maxLength: 3 }} sx={{ width: 110 }} onChange={(event) => { const next = event.target.value.toUpperCase().slice(0, 3); filterMethods.setValue('currency', next); setPage(0); setCurrency(next); }} />
              {canManage && <Button variant="contained" onClick={() => { createMethods.reset({ period: period || month(), category: category || 'operations', currency: currency || 'BDT', amount_minor: '', submission_reason: '' }); setOpen(true); }}>Propose budget</Button>}
            </Stack>
          </Form>
        </Stack>
        <Table size="small" sx={{ minWidth: 950 }}><TableHead><TableRow>{['Period / category', 'Currency', 'Revision', 'Allocation (minor)', 'Approved claims (minor)', 'Pending claims (minor)', 'Status', 'Submitted by', 'Actions'].map((label) => <TableCell key={label}>{label}</TableCell>)}</TableRow></TableHead><TableBody>
          {loading ? (
            <TableSkeletonRows columns={9} rows={5} hasAction statusCol={6} />
          ) : rows.length === 0 ? (
            <TableRow><TableCell colSpan={9} align="center">No budget revisions match these filters.</TableCell></TableRow>
          ) : (
            rows.map((row) => <TableRow key={row.id} hover>
              <TableCell>{row.period}<Typography display="block" variant="caption" color="text.secondary">{row.category.replaceAll('_', ' ')}</Typography></TableCell>
              <TableCell>{row.currency}</TableCell><TableCell>v{row.revision}</TableCell><TableCell sx={{ whiteSpace: 'nowrap' }}>{fMinorCurrency(row.amount_minor, row.currency)}</TableCell>
              <TableCell>{row.approved_claims_minor}</TableCell><TableCell>{row.pending_claims_minor}</TableCell>
              <TableCell><StatusChip status={row.status} />{row.decision_reason && <Typography display="block" variant="caption">{row.decision_reason}</Typography>}</TableCell>
              <TableCell>{row.submitter_name || `Staff ${row.submitted_by}`}</TableCell>
              <TableCell><RowActionsMenu>{canApprove && row.status === 'pending_approval' && Number(row.submitted_by) !== Number(user?.id) && <Stack direction="row" spacing={0.5}><ActionButton action="reject" disabled={busy} onClick={() => { reviewMethods.reset({ reason: '' }); setTarget({ id: row.id, decision: 'reject', label: `${row.period} · ${row.category}` }); }}>Reject</ActionButton><ActionButton action="approve" disabled={busy} onClick={() => { reviewMethods.reset({ reason: '' }); setTarget({ id: row.id, decision: 'approve', label: `${row.period} · ${row.category}` }); }}>Approve</ActionButton></Stack>}</RowActionsMenu></TableCell>
            </TableRow>)
          )}
        </TableBody></Table>
        <TablePagination component="div" count={total} page={page} onPageChange={(_, value) => setPage(value)} rowsPerPage={rowsPerPage} onRowsPerPageChange={(event) => { setRowsPerPage(Number(event.target.value)); setPage(0); }} rowsPerPageOptions={[10, 25, 50]} />
      </CardContent></Card>
    </Stack>
    <Dialog open={open} onClose={() => !busy && setOpen(false)} fullWidth maxWidth="sm"><DialogTitle>Propose monthly budget</DialogTitle>
      <Form methods={createMethods} onSubmit={submit}><DialogContent><Stack spacing={2} sx={{ pt: 1 }}>
        <Alert severity="warning">A proposal does not become the active allocation until an independent reviewer approves it. Amounts use invoice currency minor units.</Alert>
        <Field.Text name="period" label="Period *" type="month" InputLabelProps={{ shrink: true }} />
        <Field.Select name="category" label="Category *">{categories.map(([value, label]) => <MenuItem key={value} value={value}>{label}</MenuItem>)}</Field.Select>
        <Field.Text name="currency" label="Currency code *" inputProps={{ minLength: 3, maxLength: 3 }} />
        <Field.Text name="amount_minor" label="Monthly allocation (minor units) *" type="number" inputProps={{ min: 1, step: 1, max: 9223372036854775807 }} />
        <Field.Text name="submission_reason" label="Budget basis / reason *" multiline minRows={3} inputProps={{ minLength: 5, maxLength: 1000 }} />
      </Stack></DialogContent><DialogActions><Button onClick={() => setOpen(false)} disabled={busy}>Cancel</Button><Button type="submit" variant="contained" disabled={busy}>{busy ? 'Submitting…' : 'Submit for approval'}</Button></DialogActions></Form>
    </Dialog>
    <Dialog open={Boolean(target)} onClose={() => !busy && setTarget(null)} fullWidth maxWidth="sm"><DialogTitle>{target?.decision === 'approve' ? 'Approve budget revision' : 'Reject budget revision'}</DialogTitle>
      <Form methods={reviewMethods} onSubmit={review}><DialogContent><Stack spacing={2} sx={{ pt: 1 }}><Typography>{target?.label}</Typography><Field.Text name="reason" label="Decision reason *" multiline minRows={3} inputProps={{ minLength: 5, maxLength: 1000 }} /></Stack></DialogContent><DialogActions><Button onClick={() => setTarget(null)} disabled={busy}>Cancel</Button><Button type="submit" variant="contained" color={target?.decision === 'reject' ? 'error' : 'primary'} disabled={busy}>Record decision</Button></DialogActions></Form>
    </Dialog>
  </DashboardContent>;
}
