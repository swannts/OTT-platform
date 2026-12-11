'use client';

import { z as zod } from 'zod';
import { useCallback, useEffect, useState } from 'react';
import { useForm } from 'react-hook-form';
import { zodResolver } from '@hookform/resolvers/zod';
import Alert from '@mui/material/Alert';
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
import TableRow from '@mui/material/TableRow';
import Typography from '@mui/material/Typography';

import { Form, Field } from 'src/components/hook-form';
import { KpiRowSkeleton, TableSkeletonRows } from 'src/components/skeletons';
import { ActionButton } from 'src/components/status';

import { DashboardContent } from 'src/layouts/dashboard';
import { SectionAnalyticsSummary } from 'src/features/analytics/components/SectionAnalyticsSummary';
import { useAuthContext } from 'src/auth/hooks';
import { PERMISSIONS, hasAnyPermission, hasPermission } from 'src/features/rbac/permissions';
import { RbacPageHeader } from 'src/features/rbac/components/RbacPageHeader';
import { useAppDispatch, useAppSelector } from 'src/store/hooks';
import {
  fetchFinanceOverview,
  fetchFinanceRefunds,
  fetchFinanceTransactions,
  selectFinance,
} from 'src/store/slices/financeSlice';
import { financeApi } from './finance.api';

const errorText = (error) => error?.response?.data?.message || 'The finance request could not be completed.';
const zeroDecimal = new Set(['BIF', 'CLP', 'DJF', 'GNF', 'JPY', 'KMF', 'KRW', 'MGA', 'PYG', 'RWF', 'UGX', 'VND', 'VUV', 'XAF', 'XOF', 'XPF']);
const toMinor = (amount, currency) => Math.round(Number(amount) * (zeroDecimal.has(String(currency).toUpperCase()) ? 1 : 100));
const money = (amount, currency) => {
  const value = Number(amount || 0);
  const formatted = Math.abs(value).toLocaleString('en-BD', {
    minimumFractionDigits: 2,
    maximumFractionDigits: 2,
  });
  if (String(currency || '').toUpperCase() === 'BDT') {
    return value < 0 ? `-৳${formatted}` : `৳${formatted}`;
  }
  return `${currency || 'UNRECORDED'} ${value < 0 ? '-' : ''}${formatted}`;
};

const SslConfigSchema = zod.object({
  enabled: zod.boolean().default(true),
  sandbox: zod.boolean().default(true),
  store_id: zod.string().optional().default(''),
  store_password: zod.string().optional().default(''),
});

const RefundSchema = zod.object({
  amount: zod.coerce.number().min(0.01, 'Refund amount must be at least 0.01.'),
  reason: zod.string().trim().min(5, 'Reason must be at least 5 characters.').max(2000),
});

function Metric({ title, value }) {
  return <Card><CardContent><Typography variant="body2" color="text.secondary">{title}</Typography><Typography variant="h4">{value ?? '—'}</Typography></CardContent></Card>;
}

export function FinanceOperationsPage() {
  const dispatch = useAppDispatch();
  const { user } = useAuthContext();
  const {
    overview: overviewState,
    transactions: transactionsState,
    refunds: refundsState,
  } = useAppSelector(selectFinance);
  const [disputes, setDisputes] = useState([]);
  const [failedEvents, setFailedEvents] = useState([]);
  const [reconciliation, setReconciliation] = useState(null);
  const [reconciliationHistory, setReconciliationHistory] = useState([]);
  const [report, setReport] = useState(null);
  const [selected, setSelected] = useState(null);
  const [refundTarget, setRefundTarget] = useState(null);
  const [search, setSearch] = useState('');
  const [gateway, setGateway] = useState('');
  const [status, setStatus] = useState('');
  const [sslConfig, setSslConfig] = useState(null);
  const [localLoading, setLocalLoading] = useState(true);
  const [busy, setBusy] = useState(false);
  const [localError, setLocalError] = useState('');
  const [notice, setNotice] = useState('');

  const sslMethods = useForm({
    resolver: zodResolver(SslConfigSchema),
    defaultValues: { enabled: true, sandbox: true, store_id: '', store_password: '' },
  });
  const filterMethods = useForm({ defaultValues: { search: '', gateway: '', status: '' } });
  const refundMethods = useForm({
    resolver: zodResolver(RefundSchema),
    defaultValues: { amount: '', reason: '' },
  });

  const canViewPayments = hasPermission(user, PERMISSIONS.FINANCE_PAYMENTS_VIEW);
  const canManageIntegrations = hasPermission(user, PERMISSIONS.SETTINGS_INTEGRATIONS_MANAGE);
  const canViewInvoices = hasPermission(user, PERMISSIONS.FINANCE_INVOICES_VIEW);
  const canRequestRefund = hasPermission(user, PERMISSIONS.FINANCE_REFUNDS_REQUEST);
  const canApproveRefund = hasPermission(user, PERMISSIONS.FINANCE_REFUNDS_APPROVE);
  const canReconcile = hasPermission(user, PERMISSIONS.FINANCE_RECONCILIATION_VIEW);
  const canExport = hasPermission(user, PERMISSIONS.FINANCE_REPORTS_EXPORT);
  const canAccess = hasAnyPermission(user, [PERMISSIONS.FINANCE_PAYMENTS_VIEW, PERMISSIONS.FINANCE_INVOICES_VIEW, PERMISSIONS.FINANCE_REFUNDS_REQUEST, PERMISSIONS.FINANCE_REFUNDS_APPROVE, PERMISSIONS.FINANCE_RECONCILIATION_VIEW]);

  const overview = canViewPayments ? overviewState.data : null;
  const payments = canViewPayments ? (transactionsState.data?.data || []) : [];
  const refunds = canViewPayments ? (refundsState.data?.data || []) : [];
  const loading = localLoading || overviewState.loading || transactionsState.loading || refundsState.loading;
  const error = localError || (canViewPayments ? (overviewState.error || transactionsState.error || refundsState.error) : '');

  const loadFinance = useCallback(async () => {
    const result = { paymentsEnabled: canViewPayments, reconciliationEnabled: canReconcile };
    const tasks = [];
    if (canViewPayments) {
      tasks.push(dispatch(fetchFinanceOverview()).unwrap());
      tasks.push(dispatch(fetchFinanceTransactions({ search: search || undefined, gateway: gateway || undefined, status: status || undefined, per_page: 50 })).unwrap());
      tasks.push(dispatch(fetchFinanceRefunds({ per_page: 50 })).unwrap());
      tasks.push(financeApi.disputes().then((value) => { result.disputes = value.data || []; }));
      tasks.push(financeApi.failedEvents().then((value) => { result.failedEvents = value; }));
      tasks.push(financeApi.sslcommerzSettings().then((value) => { result.sslConfig = value; }).catch(() => { result.sslConfig = null; }));
    }
    if (canReconcile) {
      tasks.push(financeApi.reconciliation().then((value) => { result.reconciliation = value; }));
      tasks.push(financeApi.reconciliationHistory().then((value) => { result.reconciliationHistory = value; }));
      tasks.push(financeApi.report({}).then((value) => { result.report = value; }));
    }
    await Promise.all(tasks);
    return result;
  }, [canReconcile, canViewPayments, dispatch, gateway, search, status]);

  const applyFinance = useCallback((result) => {
    setDisputes(result.paymentsEnabled ? result.disputes : []);
    setFailedEvents(result.paymentsEnabled ? result.failedEvents : []);
    if (result.sslConfig) {
      setSslConfig(result.sslConfig);
      sslMethods.reset({
        enabled: Boolean(result.sslConfig.enabled),
        sandbox: Boolean(result.sslConfig.sandbox),
        store_id: result.sslConfig.store_id || '',
        store_password: '',
      });
    }
    setReconciliation(result.reconciliationEnabled ? result.reconciliation : null);
    setReconciliationHistory(result.reconciliationEnabled ? result.reconciliationHistory : []);
    setReport(result.reconciliationEnabled ? result.report : null);
  }, [sslMethods]);

  const refresh = useCallback(async () => {
    setLocalLoading(true);
    setLocalError('');
    try {
      applyFinance(await loadFinance());
    } catch (cause) {
      setLocalError(typeof cause === 'string' ? cause : errorText(cause));
    } finally {
      setLocalLoading(false);
    }
  }, [applyFinance, loadFinance]);

  useEffect(() => {
    if (!canAccess) return undefined;

    let active = true;
    loadFinance()
      .then((result) => {
        if (active) {
          applyFinance(result);
          setLocalError('');
        }
      })
      .catch((cause) => {
        if (active) setLocalError(typeof cause === 'string' ? cause : errorText(cause));
      })
      .finally(() => {
        if (active) setLocalLoading(false);
      });
    return () => {
      active = false;
    };
  }, [applyFinance, canAccess, loadFinance]);

  const openPayment = async (payment) => {
    setSelected({ payment, refunds: [], disputes: [] });
    if (!payment.verified_payment_id) return;
    try { setSelected(await financeApi.payment(payment.verified_payment_id)); }
    catch (cause) { setLocalError(errorText(cause)); }
  };

  const submitRefund = refundMethods.handleSubmit(async (data) => {
    if (!refundTarget) return;
    if (refundTarget.amount && Number(data.amount) > Number(refundTarget.amount)) {
      refundMethods.setError('amount', { message: `Refund amount cannot exceed ${refundTarget.amount}.` });
      return;
    }
    setBusy(true); setLocalError(''); setNotice('');
    try {
      await financeApi.requestRefund({
        verified_payment_id: refundTarget.verified_payment_id,
        amount_minor: toMinor(data.amount, refundTarget.currency),
        reason: data.reason.trim(),
        idempotency_key: window.crypto.randomUUID(),
      });
      setRefundTarget(null); setNotice('Refund request submitted for independent approval.'); await refresh();
    } catch (cause) { setLocalError(errorText(cause)); }
    finally { setBusy(false); }
  });

  const reviewRefund = async (refund, decision) => {
    setBusy(true); setLocalError(''); setNotice('');
    try { await financeApi.reviewRefund(refund.id, { decision }); setNotice(decision === 'approve' ? 'Refund approved.' : 'Refund rejected.'); await refresh(); }
    catch (cause) { setLocalError(errorText(cause)); }
    finally { setBusy(false); }
  };

  const executeRefund = async (refund) => {
    setBusy(true); setLocalError(''); setNotice('');
    try {
      const payload = {};
      if (refund.status === 'processing' && refund.payment?.gateway === 'sslcommerz' && !refund.provider_refund_id) {
        const providerRefundId = window.prompt('SSLCOMMERZ refund submission is uncertain. If the provider gave you a refund reference, enter it here so its status can be verified. Leave blank only if provider reconciliation confirms no refund was submitted:');
        if (providerRefundId === null) return;
        if (providerRefundId.trim()) {
          payload.provider_refund_id = providerRefundId.trim();
        } else {
          const note = window.prompt('Enter the evidence and reason for the controlled resubmission:');
          if (!note?.trim()) return;
          payload.confirm_resubmit = true;
          payload.reconciliation_note = note.trim();
        }
      }
      const result = await financeApi.executeRefund(refund.id, payload);
      setNotice(result.message); await refresh();
    }
    catch (cause) { setLocalError(errorText(cause)); }
    finally { setBusy(false); }
  };

  const reconcilePayment = async (payment) => {
    setBusy(true); setLocalError(''); setNotice('');
    try {
      const result = await financeApi.reconcilePayment(payment.verified_payment_id);
      setNotice(`Provider reconciliation: ${result.result}.`);
    } catch (cause) { setLocalError(errorText(cause)); }
    finally { setBusy(false); }
  };

  const runBatchReconciliation = async () => {
    setBusy(true); setLocalError(''); setNotice('');
    try {
      const result = await financeApi.runBatchReconciliation();
      setNotice(result?.message || `Batch reconciliation completed (${result?.checked ?? result?.processed ?? 0} checked).`);
      await refresh();
    } catch (cause) { setLocalError(errorText(cause)); }
    finally { setBusy(false); }
  };

  const openInvoice = async (payment) => {
    const invoiceWindow = window.open('about:blank', '_blank');
    if (!invoiceWindow) { setLocalError('Allow pop-ups to open the invoice.'); return; }
    setBusy(true); setLocalError('');
    try {
      const response = await financeApi.invoice(payment.verified_payment_id);
      const url = URL.createObjectURL(response.data);
      invoiceWindow.location.href = url;
      window.setTimeout(() => URL.revokeObjectURL(url), 60_000);
    } catch (cause) { invoiceWindow.close(); setLocalError(errorText(cause)); }
    finally { setBusy(false); }
  };

  const exportPayments = async () => {
    setBusy(true); setLocalError('');
    try {
      const response = await financeApi.export({ search, gateway, status });
      const url = URL.createObjectURL(response.data);
      const link = document.createElement('a');
      link.href = url; link.download = 'finance-payments.csv'; link.click(); URL.revokeObjectURL(url);
    } catch (cause) { setLocalError(errorText(cause)); }
    finally { setBusy(false); }
  };

  const saveSslcommerzConfig = sslMethods.handleSubmit(async (data) => {
    setBusy(true); setLocalError(''); setNotice('');
    try {
      const updated = await financeApi.updateSslcommerzSettings({
        enabled: Boolean(data.enabled),
        sandbox: Boolean(data.sandbox),
        store_id: data.store_id,
        ...(data.store_password?.trim() ? { store_password: data.store_password.trim() } : {}),
      });
      setSslConfig(updated);
      sslMethods.setValue('store_password', '');
      setNotice('SSLCOMMERZ merchant configuration saved.');
    } catch (cause) { setLocalError(errorText(cause)); }
    finally { setBusy(false); }
  });

  const checkRefundStatus = async (refund) => {
    setBusy(true); setLocalError(''); setNotice('');
    try {
      const data = await financeApi.refundStatus(refund.id);
      setNotice(`SSLCOMMERZ refund ${data.provider_refund_id}: ${data.provider_status}`);
    } catch (cause) { setLocalError(errorText(cause)); }
    finally { setBusy(false); }
  };

  const manuallyReconcileRefund = async (refund) => {
    const payload = {};
    if (!refund.provider_refund_id) {
      const providerRefundId = window.prompt('Enter the SSLCOMMERZ refund reference from the provider or bank evidence:');
      if (!providerRefundId?.trim()) return;
      payload.provider_refund_id = providerRefundId.trim();
    }
    const outcome = window.prompt('After checking the provider and bank evidence, enter "succeeded" or "failed".');
    if (outcome === null) return;
    const normalized = outcome.trim().toLowerCase();
    if (!['succeeded', 'failed'].includes(normalized)) {
      setLocalError('Enter succeeded or failed to continue.');
      return;
    }
    const evidenceReference = window.prompt('Enter the bank statement, settlement report, or provider support evidence reference:');
    if (!evidenceReference?.trim()) return;
    const note = window.prompt('Document how the evidence confirms the exact refund amount and currency (at least 20 characters):');
    if (!note?.trim() || note.trim().length < 20) return;

    setBusy(true); setLocalError(''); setNotice('');
    try {
      const result = await financeApi.executeRefund(refund.id, {
        ...payload,
        manual_resolution: normalized === 'succeeded' ? 'confirm_succeeded' : 'confirm_failed',
        evidence_reference: evidenceReference.trim(),
        manual_reconciliation_note: note.trim(),
      });
      setNotice(result.message); await refresh();
    } catch (cause) { setLocalError(errorText(cause)); }
    finally { setBusy(false); }
  };

  const markRiskRejectedForRefund = async (payment) => {
    const note = window.prompt('Add the risk review note for this collected payment refund request:');
    if (note === null) return;
    setBusy(true); setLocalError(''); setNotice('');
    try {
      await financeApi.riskReview(payment.verified_payment_id, { decision: 'mark_for_refund', note: note.trim() || null });
      setNotice('Refund request created for independent approval.');
      await refresh();
    } catch (cause) { setLocalError(errorText(cause)); }
    finally { setBusy(false); }
  };

  if (!canAccess) return <DashboardContent><Alert severity="error">You do not have permission to access finance operations.</Alert></DashboardContent>;

  return (
    <DashboardContent>
      <RbacPageHeader title="Finance operations" description="Review verified payments, invoices, refunds, disputes, and reconciliation results." />
      <Stack spacing={2}>
        <SectionAnalyticsSummary domain="finance" />
        {error && <Alert severity="error">{error}</Alert>}
        {notice && <Alert severity="success">{notice}</Alert>}
        {canViewPayments && (loading && !overview ? (
          <KpiRowSkeleton count={4} />
        ) : (
          <Grid container spacing={2}>
            <Grid item xs={12} sm={6} md={3}><Metric title="Verified payments" value={overview?.verified_payments} /></Grid>
            <Grid item xs={12} sm={6} md={3}><Metric title="Initiated payments" value={overview?.initiated_payments} /></Grid>
            <Grid item xs={12} sm={6} md={3}><Metric title="Pending refunds" value={overview?.pending_refunds} /></Grid>
            <Grid item xs={12} sm={6} md={3}><Metric title="Open disputes" value={overview?.open_disputes} /></Grid>
          </Grid>
        ))}
        {canViewPayments && <Card><CardContent>
          <Stack direction={{ xs: 'column', md: 'row' }} justifyContent="space-between" alignItems={{ md: 'center' }} sx={{ mb: 2 }} spacing={1}>
            <div>
              <Typography variant="h6">SSLCOMMERZ merchant configuration (Bangladesh · BDT)</Typography>
              <Typography variant="caption" color="text.secondary">
                {sslConfig?.configured ? 'Merchant credentials configured' : 'Merchant credentials pending'} · Environment: {sslConfig?.sandbox ? 'Sandbox' : 'Production'} · Password stored: {sslConfig?.store_password_configured ? 'Yes' : 'No'}
              </Typography>
            </div>
          </Stack>
          <Form methods={sslMethods} onSubmit={saveSslcommerzConfig}>
            <Stack direction={{ xs: 'column', md: 'row' }} spacing={2} alignItems={{ md: 'center' }}>
              <Field.Switch name="enabled" label="Enabled" disabled={!canManageIntegrations || busy} />
              <Field.Switch name="sandbox" label="Sandbox mode" disabled={!canManageIntegrations || busy} />
              <Field.Text name="store_id" size="small" label="Store ID" fullWidth={false} disabled={!canManageIntegrations || busy} />
              <Field.Text name="store_password" size="small" label="Store Password (leave blank to keep)" type="password" fullWidth={false} disabled={!canManageIntegrations || busy} />
              {canManageIntegrations && <Button type="submit" variant="contained" disabled={busy}>Save SSLCOMMERZ</Button>}
            </Stack>
          </Form>
        </CardContent></Card>}
        {canViewPayments && <Card><CardContent>
          <Form methods={filterMethods}>
            <Stack direction={{ xs: 'column', md: 'row' }} spacing={1} alignItems={{ md: 'center' }} sx={{ mb: 2 }}>
              <Typography variant="h6" sx={{ flexGrow: 1 }}>Payment transactions</Typography>
              <Field.Text name="search" size="small" label="Search reference or customer" fullWidth={false} onChange={(event) => { filterMethods.setValue('search', event.target.value); setLocalError(''); setSearch(event.target.value); }} />
              <Field.Select name="gateway" size="small" label="Gateway" fullWidth={false} sx={{ minWidth: 130 }} onChange={(event) => { filterMethods.setValue('gateway', event.target.value); setLocalError(''); setGateway(event.target.value); }}><MenuItem value="">All</MenuItem>{['sslcommerz', 'stripe', 'razorpay', 'paystack', 'revenuecat'].map((value) => <MenuItem key={value} value={value}>{value}</MenuItem>)}</Field.Select>
              <Field.Select name="status" size="small" label="Status" fullWidth={false} sx={{ minWidth: 130 }} onChange={(event) => { filterMethods.setValue('status', event.target.value); setLocalError(''); setStatus(event.target.value); }}><MenuItem value="">All</MenuItem>{['paid', 'initiated', 'failed', 'pending', 'risk_held', 'risk_rejected', 'refunded'].map((value) => <MenuItem key={value} value={value}>{value}</MenuItem>)}</Field.Select>
              {canExport && <Button disabled={busy} onClick={exportPayments}>Export CSV</Button>}
            </Stack>
          </Form>
          {!loading && payments.length === 0 ? <Typography color="text.secondary">No payment records matched these filters.</Typography> : (
            <Table size="small"><TableHead><TableRow><TableCell>Reference</TableCell><TableCell>Customer</TableCell><TableCell>Purchase</TableCell><TableCell>Gateway</TableCell><TableCell>Amount</TableCell><TableCell>Status</TableCell><TableCell>Source</TableCell><TableCell align="right">Actions</TableCell></TableRow></TableHead>
              <TableBody>{loading ? <TableSkeletonRows columns={8} rows={5} hasAction statusCol={5} /> : payments.map((payment) => <TableRow key={`${payment.source}-${payment.source_id}`} hover>
                <TableCell>{payment.provider_reference || `record-${payment.source_id}`}</TableCell><TableCell>{payment.user_name || `#${payment.user_id}`}<Typography display="block" variant="caption" color="text.secondary">{payment.user_email}</Typography></TableCell><TableCell>{payment.purchase_type}</TableCell><TableCell>{payment.gateway}</TableCell><TableCell>{money(payment.amount, payment.currency)}</TableCell><TableCell>{payment.status}</TableCell><TableCell>{payment.source.replaceAll('_', ' ')}</TableCell>
                <TableCell align="right"><Stack direction="row" justifyContent="flex-end" spacing={0.5}><ActionButton action="details" onClick={() => openPayment(payment)}>Details</ActionButton>{payment.verified_payment_id && canViewInvoices && <ActionButton action="open" disabled={busy} onClick={() => openInvoice(payment)}>Invoice</ActionButton>}{payment.risk_refund_action && canApproveRefund && <ActionButton action="refund" disabled={busy} onClick={() => markRiskRejectedForRefund(payment)}>Mark for refund</ActionButton>}{payment.refundable && canRequestRefund && <ActionButton action="refund" onClick={() => { refundMethods.reset({ amount: payment.amount ?? '', reason: '' }); setRefundTarget(payment); }}>Request refund</ActionButton>}{payment.verified_payment_id && canReconcile && <ActionButton action="reconcile" disabled={busy} onClick={() => reconcilePayment(payment)}>Reconcile</ActionButton>}</Stack></TableCell>
              </TableRow>)}</TableBody>
            </Table>
          )}
        </CardContent></Card>}
        {canViewPayments && <Card><CardContent>
          <Typography variant="h6" sx={{ mb: 2 }}>Refund requests</Typography>
          {!loading && refunds.length === 0 ? <Typography color="text.secondary">No refund requests.</Typography> : <Table size="small"><TableHead><TableRow><TableCell>Payment</TableCell><TableCell>Requester</TableCell><TableCell>Amount</TableCell><TableCell>Reason</TableCell><TableCell>Status</TableCell><TableCell align="right">Actions</TableCell></TableRow></TableHead>
            <TableBody>{loading ? <TableSkeletonRows columns={6} rows={4} hasAction statusCol={4} /> : refunds.map((refund) => <TableRow key={refund.id}><TableCell>{refund.payment?.gateway} · {refund.payment?.provider_reference}</TableCell><TableCell>{refund.requester?.full_name || refund.requester?.email}</TableCell><TableCell>{money(refund.amount_minor / (zeroDecimal.has(refund.currency) ? 1 : 100), refund.currency)}</TableCell><TableCell>{refund.reason}</TableCell><TableCell>{refund.status}{refund.failure_code === 'provider_refund_evidence_incomplete' && <Typography variant="caption" display="block" color="warning.main">Evidence needs review</Typography>}</TableCell><TableCell align="right"><Stack direction="row" justifyContent="flex-end" spacing={0.5}>{canApproveRefund && refund.status === 'pending' && <><ActionButton action="reject" disabled={busy} onClick={() => reviewRefund(refund, 'reject')}>Reject</ActionButton><ActionButton action="approve" disabled={busy} onClick={() => reviewRefund(refund, 'approve')}>Approve</ActionButton></>}{canApproveRefund && ['approved', 'processing'].includes(refund.status) && !(refund.status === 'processing' && refund.payment?.gateway === 'sslcommerz' && (!refund.provider_refund_id || ['manual_reconciliation', 'legacy_unverified'].includes(refund.provider_refund_source))) && <ActionButton action={refund.status === 'processing' ? 'retry' : 'complete'} disabled={busy} onClick={() => executeRefund(refund)}>{refund.status === 'processing' ? 'Retry safely' : 'Execute'}</ActionButton>}{canApproveRefund && refund.status === 'processing' && refund.payment?.gateway === 'sslcommerz' && (!refund.provider_refund_id || ['manual_reconciliation', 'legacy_unverified'].includes(refund.provider_refund_source)) && <ActionButton action="review" disabled={busy} onClick={() => manuallyReconcileRefund(refund)}>Reconcile with evidence</ActionButton>}{refund.payment?.gateway === 'sslcommerz' && refund.provider_refund_id && <ActionButton action="inspect" disabled={busy} onClick={() => checkRefundStatus(refund)}>Check status</ActionButton>}</Stack></TableCell></TableRow>)}</TableBody>
          </Table>}
        </CardContent></Card>}
        {canViewPayments && <Card><CardContent>
          <Typography variant="h6" sx={{ mb: 2 }}>Disputes</Typography>
          {!loading && disputes.length === 0 ? <Typography color="text.secondary">No provider disputes received.</Typography> : <Table size="small"><TableHead><TableRow><TableCell>Provider dispute</TableCell><TableCell>Payment reference</TableCell><TableCell>Reason</TableCell><TableCell>Amount</TableCell><TableCell>Status</TableCell><TableCell>Evidence due</TableCell></TableRow></TableHead><TableBody>{loading ? <TableSkeletonRows columns={6} rows={4} hasAction={false} statusCol={4} /> : disputes.map((dispute) => <TableRow key={`${dispute.gateway}-${dispute.provider_dispute_id}`}><TableCell>{dispute.gateway} · {dispute.provider_dispute_id}</TableCell><TableCell>{dispute.provider_reference || '—'}</TableCell><TableCell>{dispute.reason || '—'}</TableCell><TableCell>{dispute.amount_minor ? money(dispute.amount_minor / (zeroDecimal.has(dispute.currency) ? 1 : 100), dispute.currency) : '—'}</TableCell><TableCell>{dispute.status}</TableCell><TableCell>{dispute.evidence_due_at ? new Date(dispute.evidence_due_at).toLocaleString() : '—'}</TableCell></TableRow>)}</TableBody></Table>}
        </CardContent></Card>}
        {canViewPayments && <Card><CardContent>
          <Typography variant="h6" sx={{ mb: 2 }}>Failed payment events</Typography>
          {!loading && failedEvents.length === 0 ? <Typography color="text.secondary">No failed or pending provider webhook events.</Typography> : <Table size="small"><TableHead><TableRow><TableCell>Provider</TableCell><TableCell>Event</TableCell><TableCell>Reference</TableCell><TableCell>Status</TableCell><TableCell>Attempts</TableCell><TableCell>Failure</TableCell><TableCell>Last update</TableCell></TableRow></TableHead><TableBody>{loading ? <TableSkeletonRows columns={7} rows={4} hasAction={false} statusCol={3} /> : failedEvents.map((event) => <TableRow key={event.id}><TableCell>{event.gateway}</TableCell><TableCell>{event.event_type}</TableCell><TableCell>{event.provider_reference || '—'}</TableCell><TableCell>{event.status}</TableCell><TableCell>{event.attempts}</TableCell><TableCell>{event.failure_code || '—'}</TableCell><TableCell>{new Date(event.updated_at).toLocaleString()}</TableCell></TableRow>)}</TableBody></Table>}
        </CardContent></Card>}
        {canReconcile && <Grid container spacing={2}>
          <Grid item xs={12} md={6}><Card><CardContent>
            <Stack direction="row" justifyContent="space-between" alignItems="center" sx={{ mb: 2 }} spacing={1}>
              <Typography variant="h6">Reconciliation</Typography>
              <Button variant="outlined" size="small" disabled={busy} onClick={runBatchReconciliation}>Run batch provider reconciliation</Button>
            </Stack>
            <Typography>Verified fulfillments missing a payment ledger: {reconciliation?.verified_fulfillments_missing_ledger ?? '—'}</Typography><Typography>Open disputes: {reconciliation?.open_disputes ?? '—'}</Typography><Typography>Provider checks compare verified amount, currency, and status. Refund matching is shown where the provider exposes refunded totals.</Typography>
          </CardContent></Card></Grid>
          <Grid item xs={12} md={6}><Card><CardContent><Typography variant="h6" sx={{ mb: 2 }}>Revenue report</Typography>{!report?.payments?.length ? <Typography color="text.secondary">No verified revenue in the selected period.</Typography> : report.payments.map((row) => <Stack key={`${row.settlement_day}-${row.gateway}-${row.currency}`} direction="row" justifyContent="space-between"><Typography variant="body2">{row.settlement_day} · {row.gateway} · {row.currency}</Typography><Typography variant="body2">Gross {row.gross_minor} minor units</Typography></Stack>)}<Typography variant="caption" color="text.secondary">Amounts are grouped by payment currency; this is a ledger report, not a provider payout statement.</Typography></CardContent></Card></Grid>
        </Grid>}
        {canReconcile && <Card><CardContent>
          <Typography variant="h6" sx={{ mb: 2 }}>Recent provider reconciliation runs</Typography>
          {!loading && reconciliationHistory.length === 0 ? <Typography color="text.secondary">No provider checks have been recorded.</Typography> : <Table size="small"><TableHead><TableRow><TableCell>Payment</TableCell><TableCell>Provider status</TableCell><TableCell>Result</TableCell><TableCell>Amount</TableCell><TableCell>Refund comparison</TableCell><TableCell>Checked by</TableCell><TableCell>Time</TableCell></TableRow></TableHead><TableBody>{loading ? <TableSkeletonRows columns={7} rows={4} hasAction={false} statusCol={2} /> : reconciliationHistory.map((run) => <TableRow key={run.id}><TableCell>{run.gateway} · {run.provider_reference}</TableCell><TableCell>{run.provider_status || '—'}</TableCell><TableCell>{run.result}</TableCell><TableCell>{run.provider_amount_minor === null ? '—' : `${run.provider_amount_minor} ${run.provider_currency}`}</TableCell><TableCell>{run.refunds_match === null ? 'not available' : run.refunds_match ? 'matched' : `mismatch (${run.local_refunded_minor} vs ${run.provider_refunded_minor})`}</TableCell><TableCell>{[run.performer_first_name, run.performer_last_name].filter(Boolean).join(' ') || run.performer_email || '—'}</TableCell><TableCell>{new Date(run.created_at).toLocaleString()}</TableCell></TableRow>)}</TableBody></Table>}
        </CardContent></Card>}
      </Stack>

      <Dialog open={Boolean(refundTarget)} onClose={() => !busy && setRefundTarget(null)} fullWidth maxWidth="sm">
        <DialogTitle>Request refund</DialogTitle>
        <Form methods={refundMethods} onSubmit={submitRefund}><DialogContent><Stack spacing={2} sx={{ pt: 1 }}>
          <Alert severity="info">An independent approver must approve this request before the refund is sent to {refundTarget?.gateway}. The original payment remains unchanged.</Alert>
          <Typography variant="body2">Payment {refundTarget?.provider_reference} · remaining check occurs on the server</Typography>
          <Field.Text name="amount" label={`Refund amount (${refundTarget?.currency || 'currency units'}) *`} type="number" inputProps={{ min: 0.01, max: refundTarget?.amount, step: '0.01' }} />
          <Field.Text name="reason" label="Reason *" multiline minRows={3} inputProps={{ minLength: 5, maxLength: 2000 }} />
        </Stack></DialogContent><DialogActions><Button onClick={() => setRefundTarget(null)} disabled={busy}>Cancel</Button><Button type="submit" variant="contained" disabled={busy}>{busy ? 'Submitting…' : 'Submit for approval'}</Button></DialogActions></Form>
      </Dialog>
      <Dialog open={Boolean(selected)} onClose={() => setSelected(null)} fullWidth maxWidth="md">
        <DialogTitle>Payment details</DialogTitle><DialogContent><Stack spacing={1} sx={{ pt: 1 }}>
          {selected?.payment && Object.entries(selected.payment).map(([key, value]) => <Stack key={key} direction="row" justifyContent="space-between" spacing={2}><Typography variant="body2" color="text.secondary">{key.replaceAll('_', ' ')}</Typography><Typography variant="body2">{typeof value === 'object' ? JSON.stringify(value) : String(value ?? '—')}</Typography></Stack>)}
          {selected?.refunds?.length > 0 && <Typography variant="subtitle2" sx={{ mt: 2 }}>Refunds: {selected.refunds.length}</Typography>}
        </Stack></DialogContent><DialogActions><Button onClick={() => setSelected(null)}>Close</Button></DialogActions>
      </Dialog>
    </DashboardContent>
  );
}
