'use client';

import { z as zod } from 'zod';
import { useCallback, useEffect, useState } from 'react';
import { useForm } from 'react-hook-form';
import { zodResolver } from '@hookform/resolvers/zod';
import Alert from '@mui/material/Alert';
import Button from '@mui/material/Button';
import Box from '@mui/material/Box';
import Card from '@mui/material/Card';
import CardContent from '@mui/material/CardContent';
import Chip from '@mui/material/Chip';
import Dialog from '@mui/material/Dialog';
import DialogActions from '@mui/material/DialogActions';
import DialogContent from '@mui/material/DialogContent';
import DialogTitle from '@mui/material/DialogTitle';
import Grid from '@mui/material/Grid';
import IconButton from '@mui/material/IconButton';
import Menu from '@mui/material/Menu';
import MenuItem from '@mui/material/MenuItem';
import Stack from '@mui/material/Stack';
import Table from '@mui/material/Table';
import TableBody from '@mui/material/TableBody';
import TableCell from '@mui/material/TableCell';
import TableHead from '@mui/material/TableHead';
import TableContainer from '@mui/material/TableContainer';
import TablePagination from '@mui/material/TablePagination';
import TableRow from '@mui/material/TableRow';
import Typography from '@mui/material/Typography';
import useMediaQuery from '@mui/material/useMediaQuery';
import useTheme from '@mui/material/styles/useTheme';

import { Form, Field } from 'src/components/hook-form';
import { KpiRowSkeleton, TableSkeletonRows } from 'src/components/skeletons';
import { ActionButton, StatusChip } from 'src/components/status';
import { Iconify } from 'src/components/iconify';

import { DashboardContent } from 'src/layouts/dashboard';
import { SectionAnalyticsSummary } from 'src/features/analytics/components/SectionAnalyticsSummary';
import { AnalyticsSeriesChart } from 'src/features/analytics/components/AnalyticsWidgets';
import { useAuthContext } from 'src/auth/hooks';
import { PERMISSIONS, hasAnyPermission, hasPermission } from 'src/features/rbac/permissions';
import { RbacPageHeader } from 'src/features/rbac/components/RbacPageHeader';
import { useAppDispatch, useAppSelector } from 'src/store/hooks';
import {
  executeFinanceRefund,
  exportFinancePayments,
  fetchFinanceDisputes,
  fetchFinanceFailedEvents,
  fetchFinanceInvoice,
  fetchFinanceOverview,
  fetchFinancePaymentDetail,
  fetchFinanceReconciliation,
  fetchFinanceReconciliationHistory,
  fetchFinanceRefunds,
  fetchFinanceRefundStatus,
  fetchFinanceReport,
  fetchFinanceTransactions,
  fetchSslcommerzSettings,
  reconcileFinancePayment,
  requestFinanceRefund,
  reviewFinancePaymentRisk,
  reviewFinanceRefund,
  runFinanceBatchReconciliation,
  selectFinance,
  updateSslcommerzSettings,
} from 'src/store/slices/financeSlice';
import { RowActionsMenu } from 'src/components/row-actions-menu';

const errorText = (error) => (typeof error === 'string' ? error : error?.response?.data?.message || error?.message || 'The finance request could not be completed.');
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

const paymentMethodLabel = (method) => {
  const value = String(method || '').trim();
  if (!value) return '';
  const normalized = value.toLowerCase().replace(/[\s_-]+/g, '');
  const known = {
    bkash: 'bKash',
    nagad: 'Nagad',
    rocket: 'Rocket',
    upay: 'Upay',
    visa: 'Visa',
    mastercard: 'Mastercard',
    amex: 'American Express',
    americanexpress: 'American Express',
  };
  return known[normalized] || value.replace(/\b\w/g, (letter) => letter.toUpperCase());
};

const displayDate = (value) => {
  if (!value) return '—';
  const date = new Date(value);
  return Number.isNaN(date.getTime()) ? '—' : date.toLocaleString();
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
  return <Card sx={{ minWidth: 0 }}><CardContent sx={{ p: { xs: 1.5, sm: 2 }, '&:last-child': { pb: { xs: 1.5, sm: 2 } } }}><Typography variant="body2" color="text.secondary" noWrap>{title}</Typography><Typography variant="h4" sx={{ fontSize: { xs: '1.35rem', sm: '2rem' }, mt: 0.5 }}>{value ?? '—'}</Typography></CardContent></Card>;
}

export function FinanceOperationsPage() {
  const theme = useTheme();
  const isMobile = useMediaQuery(theme.breakpoints.down('sm'));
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
  const [paymentPage, setPaymentPage] = useState(0);
  const [paymentPerPage, setPaymentPerPage] = useState(10);
  const [paymentActionMenu, setPaymentActionMenu] = useState({ anchorEl: null, payment: null });
  const [sslConfig, setSslConfig] = useState(null);
  const [localLoading, setLocalLoading] = useState(true);
  const [busy, setBusy] = useState(false);
  const [checkingRefundId, setCheckingRefundId] = useState(null);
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
  const paymentTotal = canViewPayments ? Number(transactionsState.data?.total || 0) : 0;
  const refunds = canViewPayments ? (refundsState.data?.data || []) : [];
  const loading = localLoading || overviewState.loading || refundsState.loading;
  const transactionsLoading = localLoading || transactionsState.loading;
  const error = localError || (canViewPayments ? (overviewState.error || transactionsState.error || refundsState.error) : '');

  const loadFinance = useCallback(async () => {
    const result = { paymentsEnabled: canViewPayments, reconciliationEnabled: canReconcile };
    const tasks = [];
    if (canViewPayments) {
      tasks.push(dispatch(fetchFinanceOverview()).unwrap());
      tasks.push(dispatch(fetchFinanceRefunds({ per_page: 50 })).unwrap());
      tasks.push(dispatch(fetchFinanceDisputes()).unwrap().then((value) => { result.disputes = value.data || []; }));
      tasks.push(dispatch(fetchFinanceFailedEvents()).unwrap().then((value) => { result.failedEvents = value; }));
      tasks.push(dispatch(fetchSslcommerzSettings()).unwrap().then((value) => { result.sslConfig = value; }).catch(() => { result.sslConfig = null; }));
    }
    if (canReconcile) {
      tasks.push(dispatch(fetchFinanceReconciliation()).unwrap().then((value) => { result.reconciliation = value; }));
      tasks.push(dispatch(fetchFinanceReconciliationHistory()).unwrap().then((value) => { result.reconciliationHistory = value; }));
      tasks.push(dispatch(fetchFinanceReport({})).unwrap().then((value) => { result.report = value; }));
    }
    await Promise.all(tasks);
    return result;
  }, [canReconcile, canViewPayments, dispatch]);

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
      const [result] = await Promise.all([
        loadFinance(),
        canViewPayments
          ? dispatch(fetchFinanceTransactions({ search: search || undefined, gateway: gateway || undefined, status: status || undefined, page: paymentPage + 1, per_page: paymentPerPage })).unwrap()
          : Promise.resolve(),
      ]);
      applyFinance(result);
    } catch (cause) {
      setLocalError(typeof cause === 'string' ? cause : errorText(cause));
    } finally {
      setLocalLoading(false);
    }
  }, [applyFinance, canViewPayments, dispatch, gateway, loadFinance, paymentPage, paymentPerPage, search, status]);

  useEffect(() => {
    if (!canViewPayments) return;
    dispatch(fetchFinanceTransactions({ search: search || undefined, gateway: gateway || undefined, status: status || undefined, page: paymentPage + 1, per_page: paymentPerPage }));
  }, [canViewPayments, dispatch, gateway, paymentPage, paymentPerPage, search, status]);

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
    try { setSelected(await dispatch(fetchFinancePaymentDetail(payment.verified_payment_id)).unwrap()); }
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
      await dispatch(requestFinanceRefund({
        verified_payment_id: refundTarget.verified_payment_id,
        amount_minor: toMinor(data.amount, refundTarget.currency),
        reason: data.reason.trim(),
        idempotency_key: window.crypto.randomUUID(),
      })).unwrap();
      setRefundTarget(null); setNotice('Refund request submitted for independent approval.'); await refresh();
    } catch (cause) { setLocalError(errorText(cause)); }
    finally { setBusy(false); }
  });

  const reviewRefund = async (refund, decision) => {
    setBusy(true); setLocalError(''); setNotice('');
    try { await dispatch(reviewFinanceRefund({ id: refund.id, payload: { decision } })).unwrap(); setNotice(decision === 'approve' ? 'Refund approved.' : 'Refund rejected.'); await refresh(); }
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
      const result = await dispatch(executeFinanceRefund({ id: refund.id, payload })).unwrap();
      setNotice(result.message); await refresh();
    }
    catch (cause) { setLocalError(errorText(cause)); }
    finally { setBusy(false); }
  };

  const reconcilePayment = async (payment) => {
    setBusy(true); setLocalError(''); setNotice('');
    try {
      const result = await dispatch(reconcileFinancePayment(payment.verified_payment_id)).unwrap();
      setNotice(`Provider reconciliation: ${result.result}.`);
    } catch (cause) { setLocalError(errorText(cause)); }
    finally { setBusy(false); }
  };

  const runBatchReconciliation = async () => {
    setBusy(true); setLocalError(''); setNotice('');
    try {
      const result = await dispatch(runFinanceBatchReconciliation()).unwrap();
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
      const response = await dispatch(fetchFinanceInvoice(payment.verified_payment_id)).unwrap();
      const url = URL.createObjectURL(response.data);
      invoiceWindow.location.href = url;
      window.setTimeout(() => URL.revokeObjectURL(url), 60_000);
    } catch (cause) { invoiceWindow.close(); setLocalError(errorText(cause)); }
    finally { setBusy(false); }
  };

  const exportPayments = async () => {
    setBusy(true); setLocalError('');
    try {
      const response = await dispatch(exportFinancePayments({ search, gateway, status })).unwrap();
      const url = URL.createObjectURL(response.data);
      const link = document.createElement('a');
      link.href = url; link.download = 'finance-payments.csv'; link.click(); URL.revokeObjectURL(url);
    } catch (cause) { setLocalError(errorText(cause)); }
    finally { setBusy(false); }
  };

  const saveSslcommerzConfig = sslMethods.handleSubmit(async (data) => {
    setBusy(true); setLocalError(''); setNotice('');
    try {
      const updated = await dispatch(updateSslcommerzSettings({
        enabled: Boolean(data.enabled),
        sandbox: Boolean(data.sandbox),
        store_id: data.store_id,
        ...(data.store_password?.trim() ? { store_password: data.store_password.trim() } : {}),
      })).unwrap();
      setSslConfig(updated);
      sslMethods.setValue('store_password', '');
      setNotice('SSLCOMMERZ merchant configuration saved.');
    } catch (cause) { setLocalError(errorText(cause)); }
    finally { setBusy(false); }
  });

  const checkRefundStatus = async (refund) => {
    setCheckingRefundId(refund.id); setLocalError(''); setNotice('');
    try {
      const data = await dispatch(fetchFinanceRefundStatus(refund.id)).unwrap();
      await dispatch(fetchFinanceRefunds({ per_page: 50 })).unwrap();
      const providerStatus = String(data?.provider_status || 'unknown').replaceAll('_', ' ');
      const localStatus = String(data?.local_status || refund.status || 'unknown').replaceAll('_', ' ');
      setNotice(`SSLCOMMERZ reports refund ${data?.provider_refund_id || refund.provider_refund_id} as ${providerStatus}. Local refund status: ${localStatus}.`);
    } catch (cause) { setLocalError(errorText(cause)); }
    finally { setCheckingRefundId(null); }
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
      const result = await dispatch(executeFinanceRefund({
        id: refund.id,
        payload: {
          ...payload,
          manual_resolution: normalized === 'succeeded' ? 'confirm_succeeded' : 'confirm_failed',
          evidence_reference: evidenceReference.trim(),
          manual_reconciliation_note: note.trim(),
        },
      })).unwrap();
      setNotice(result.message); await refresh();
    } catch (cause) { setLocalError(errorText(cause)); }
    finally { setBusy(false); }
  };

  const markRiskRejectedForRefund = async (payment) => {
    const note = window.prompt('Add the risk review note for this collected payment refund request:');
    if (note === null) return;
    setBusy(true); setLocalError(''); setNotice('');
    try {
      await dispatch(reviewFinancePaymentRisk({ id: payment.verified_payment_id, payload: { decision: 'mark_for_refund', note: note.trim() || null } })).unwrap();
      setNotice('Refund request created for independent approval.');
      await refresh();
    } catch (cause) { setLocalError(errorText(cause)); }
    finally { setBusy(false); }
  };

  const revenueRows = report?.payments || [];
  const revenueCategories = [...new Set(revenueRows.map((row) => row.settlement_day).filter(Boolean))].sort();
  const revenueGroups = new Map();
  revenueRows.forEach((row) => {
    const gatewayName = row.gateway || 'Unknown gateway';
    const currencyName = row.currency || 'Unrecorded currency';
    const key = `${gatewayName} · ${currencyName}`;
    if (!revenueGroups.has(key)) revenueGroups.set(key, new Map());
    const days = revenueGroups.get(key);
    days.set(row.settlement_day, (days.get(row.settlement_day) || 0) + Number(row.gross_minor || 0));
  });
  const revenueSeries = [...revenueGroups.entries()].map(([name, days]) => ({
    name,
    data: revenueCategories.map((day) => days.get(day) || 0),
  }));

  if (!canAccess) return <DashboardContent><Alert severity="error">You do not have permission to access finance operations.</Alert></DashboardContent>;

  return (
    <DashboardContent>
      <RbacPageHeader title="Finance operations" description="Review verified payments, invoices, refunds, disputes, and reconciliation results." />
      <Stack spacing={{ xs: 1.5, sm: 2 }}>
        <SectionAnalyticsSummary domain="finance" />
        {error && <Alert severity="error">{error}</Alert>}
        {notice && <Alert severity="success">{notice}</Alert>}
        {canViewPayments && (loading && !overview ? (
          <KpiRowSkeleton count={4} />
        ) : (
          <Grid container spacing={2}>
            <Grid item xs={6} sm={6} md={3}><Metric title="Verified payments" value={overview?.verified_payments} /></Grid>
            <Grid item xs={6} sm={6} md={3}><Metric title="Initiated payments" value={overview?.initiated_payments} /></Grid>
            <Grid item xs={6} sm={6} md={3}><Metric title="Pending refunds" value={overview?.pending_refunds} /></Grid>
            <Grid item xs={6} sm={6} md={3}><Metric title="Open disputes" value={overview?.open_disputes} /></Grid>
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
            <Stack direction={{ xs: 'column', sm: 'row' }} useFlexGap flexWrap={{ xs: 'wrap', md: 'nowrap' }} spacing={{ xs: 1, md: 2 }} alignItems={{ md: 'center' }}>
              <Field.Switch name="enabled" label="Enabled" disabled={!canManageIntegrations || busy} />
              <Field.Switch name="sandbox" label="Sandbox mode" disabled={!canManageIntegrations || busy} />
              <Field.Text name="store_id" size="small" label="Store ID" fullWidth={false} sx={{ width: { xs: '100%', sm: 220 } }} disabled={!canManageIntegrations || busy} />
              <Field.Text name="store_password" size="small" label="Store Password (leave blank to keep)" type="password" fullWidth={false} sx={{ width: { xs: '100%', sm: 280 } }} disabled={!canManageIntegrations || busy} />
              {canManageIntegrations && <Button type="submit" variant="contained" disabled={busy}>Save SSLCOMMERZ</Button>}
            </Stack>
          </Form>
        </CardContent></Card>}
        {canViewPayments && <Card><CardContent>
          <Form methods={filterMethods}>
            <Stack direction={{ xs: 'column', sm: 'row' }} useFlexGap flexWrap="wrap" spacing={1} alignItems={{ md: 'center' }} sx={{ mb: 2, '& > .MuiFormControl-root': { width: { xs: '100%', sm: 'auto' } } }}>
              <Typography variant="h6" sx={{ flexGrow: 1 }}>Payment transactions</Typography>
              <Field.Text name="search" size="small" label="Search reference or customer" fullWidth={false} sx={{ width: { xs: '100%', sm: 240 } }} onChange={(event) => { filterMethods.setValue('search', event.target.value); setLocalError(''); setPaymentPage(0); setSearch(event.target.value); }} />
              <Field.Select name="gateway" size="small" label="Gateway" fullWidth={false} sx={{ minWidth: { xs: 0, sm: 130 }, width: { xs: '100%', sm: 'auto' } }} onChange={(event) => { filterMethods.setValue('gateway', event.target.value); setLocalError(''); setPaymentPage(0); setGateway(event.target.value); }}><MenuItem value="">All</MenuItem>{['sslcommerz', 'stripe', 'razorpay', 'paystack', 'revenuecat'].map((value) => <MenuItem key={value} value={value}>{value}</MenuItem>)}</Field.Select>
              <Field.Select name="status" size="small" label="Status" fullWidth={false} sx={{ minWidth: { xs: 0, sm: 130 }, width: { xs: '100%', sm: 'auto' } }} onChange={(event) => { filterMethods.setValue('status', event.target.value); setLocalError(''); setPaymentPage(0); setStatus(event.target.value); }}><MenuItem value="">All</MenuItem>{['paid', 'initiated', 'failed', 'pending', 'risk_held', 'risk_rejected', 'refunded'].map((value) => <MenuItem key={value} value={value}>{value}</MenuItem>)}</Field.Select>
              {canExport && <Button fullWidth={isMobile} disabled={busy} onClick={exportPayments}>Export CSV</Button>}
            </Stack>
          </Form>
          <TableContainer sx={{ overflowX: 'auto' }}>
            <Table size="small" sx={{ minWidth: 980 }}>
              <TableHead><TableRow>
                <TableCell sx={{ width: 220 }}>Reference</TableCell><TableCell sx={{ minWidth: 200 }}>Customer</TableCell><TableCell>Purchase</TableCell><TableCell>Gateway</TableCell><TableCell align="right">Amount</TableCell><TableCell>Status</TableCell><TableCell>Source</TableCell><TableCell align="right" sx={{ width: 64 }}>Actions</TableCell>
              </TableRow></TableHead>
              <TableBody>
                {transactionsLoading ? <TableSkeletonRows columns={8} rows={5} hasAction statusCol={5} /> : payments.length === 0 ? (
                  <TableRow><TableCell colSpan={8} align="center" sx={{ py: 5 }}><Typography color="text.secondary">No payment records matched these filters.</Typography></TableCell></TableRow>
                ) : payments.map((payment, idx) => <TableRow key={`${payment.source ?? 'payment'}-${payment.source_id ?? payment.id ?? idx}`} hover>
                  <TableCell sx={{ maxWidth: 220, overflowWrap: 'anywhere' }}><Typography variant="body2" fontWeight={600}>{payment.provider_reference || `record-${payment.source_id}`}</Typography></TableCell>
                  <TableCell>{payment.user_name || `#${payment.user_id}`}<Typography display="block" variant="caption" color="text.secondary" sx={{ overflowWrap: 'anywhere' }}>{payment.user_email || 'Email unavailable'}</Typography></TableCell>
                  <TableCell sx={{ whiteSpace: 'nowrap' }}>{payment.purchase_type?.replaceAll('_', ' ') || '—'}</TableCell>
                  <TableCell sx={{ whiteSpace: 'nowrap' }}>
                    <Typography variant="body2" fontWeight={600}>{paymentMethodLabel(payment.payment_method) || 'Not reported'}</Typography>
                    <Typography variant="caption" color="text.secondary" sx={{ textTransform: 'capitalize' }}>{payment.gateway || '—'} gateway</Typography>
                  </TableCell>
                  <TableCell align="right" sx={{ whiteSpace: 'nowrap', fontWeight: 600 }}>{money(payment.amount, payment.currency)}</TableCell>
                  <TableCell><StatusChip status={payment.status} /></TableCell>
                  <TableCell sx={{ whiteSpace: 'nowrap', color: 'text.secondary' }}>{payment.source?.replaceAll('_', ' ') || '—'}</TableCell>
                  <TableCell align="right"><IconButton size="small" aria-label={`Actions for ${payment.provider_reference || `payment ${payment.source_id}`}`} disabled={busy} onClick={(event) => setPaymentActionMenu({ anchorEl: event.currentTarget, payment })}><Iconify icon="solar:menu-dots-bold" /></IconButton></TableCell>
                </TableRow>)}
              </TableBody>
            </Table>
          </TableContainer>
          <TablePagination component="div" count={paymentTotal} page={paymentPage} rowsPerPage={paymentPerPage} rowsPerPageOptions={[10, 25, 50]} onPageChange={(_event, nextPage) => setPaymentPage(nextPage)} onRowsPerPageChange={(event) => { setPaymentPerPage(Number(event.target.value)); setPaymentPage(0); }} sx={{ px: { xs: 0, sm: 2 }, '& .MuiTablePagination-toolbar': { flexWrap: 'wrap', justifyContent: { xs: 'flex-end', sm: 'flex-start' }, rowGap: 0.5, px: 0 }, '& .MuiTablePagination-spacer': { display: { xs: 'none', sm: 'block' } }, '& .MuiTablePagination-selectLabel, & .MuiTablePagination-displayedRows': { m: 0 } }} />
        </CardContent></Card>}
        {canViewPayments && <Card><CardContent>
          <Typography variant="h6" sx={{ mb: 2 }}>Refund requests</Typography>
          {!loading && refunds.length === 0 ? <Typography color="text.secondary">No refund requests.</Typography> : <TableContainer sx={{ overflowX: 'auto', WebkitOverflowScrolling: 'touch' }}><Table size="small" sx={{ minWidth: 720 }}><TableHead><TableRow><TableCell>Payment</TableCell><TableCell>Requester</TableCell><TableCell>Amount</TableCell><TableCell>Reason</TableCell><TableCell>Status</TableCell><TableCell align="right">Actions</TableCell></TableRow></TableHead>
            <TableBody>{loading ? <TableSkeletonRows columns={6} rows={4} hasAction statusCol={4} /> : refunds.map((refund) => <TableRow key={refund.id}><TableCell>{refund.payment?.gateway} · {refund.payment?.provider_reference}</TableCell><TableCell>{refund.requester?.full_name || refund.requester?.email}</TableCell><TableCell>{money(refund.amount_minor / (zeroDecimal.has(refund.currency) ? 1 : 100), refund.currency)}</TableCell><TableCell>{refund.reason}</TableCell><TableCell>{refund.status}{refund.failure_code === 'provider_refund_evidence_incomplete' && <Typography variant="caption" display="block" color="warning.main">Evidence needs review</Typography>}</TableCell><TableCell align="right"><RowActionsMenu><Stack direction="row" justifyContent="flex-end" spacing={0.5}>{canApproveRefund && refund.status === 'pending' && <><ActionButton action="reject" disabled={busy} onClick={() => reviewRefund(refund, 'reject')}>Reject</ActionButton><ActionButton action="approve" disabled={busy} onClick={() => reviewRefund(refund, 'approve')}>Approve</ActionButton></>}{canApproveRefund && ['approved', 'processing'].includes(refund.status) && !(refund.status === 'processing' && refund.payment?.gateway === 'sslcommerz' && (!refund.provider_refund_id || ['manual_reconciliation', 'legacy_unverified'].includes(refund.provider_refund_source))) && <ActionButton action={refund.status === 'processing' ? 'retry' : 'complete'} disabled={busy} onClick={() => executeRefund(refund)}>{refund.status === 'processing' ? 'Retry safely' : 'Execute'}</ActionButton>}{canApproveRefund && refund.status === 'processing' && refund.payment?.gateway === 'sslcommerz' && (!refund.provider_refund_id || ['manual_reconciliation', 'legacy_unverified'].includes(refund.provider_refund_source)) && <ActionButton action="review" disabled={busy} onClick={() => manuallyReconcileRefund(refund)}>Reconcile with evidence</ActionButton>}{refund.payment?.gateway === 'sslcommerz' && refund.provider_refund_id && <ActionButton action="inspect" disabled={busy || checkingRefundId === refund.id} onClick={() => checkRefundStatus(refund)}>{checkingRefundId === refund.id ? 'Checking…' : 'Check status'}</ActionButton>}</Stack></RowActionsMenu></TableCell></TableRow>)}</TableBody>
          </Table></TableContainer>}
        </CardContent></Card>}
        {canViewPayments && <Card><CardContent>
          <Typography variant="h6" sx={{ mb: 2 }}>Disputes</Typography>
          {!loading && disputes.length === 0 ? <Typography color="text.secondary">No provider disputes received.</Typography> : <TableContainer sx={{ overflowX: 'auto', WebkitOverflowScrolling: 'touch' }}><Table size="small" sx={{ minWidth: 760 }}><TableHead><TableRow><TableCell>Provider dispute</TableCell><TableCell>Payment reference</TableCell><TableCell>Reason</TableCell><TableCell>Amount</TableCell><TableCell>Status</TableCell><TableCell>Evidence due</TableCell></TableRow></TableHead><TableBody>{loading ? <TableSkeletonRows columns={6} rows={4} hasAction={false} statusCol={4} /> : disputes.map((dispute, idx) => <TableRow key={`${dispute.gateway ?? 'dispute'}-${dispute.provider_dispute_id ?? dispute.id ?? idx}`}><TableCell>{dispute.gateway} · {dispute.provider_dispute_id}</TableCell><TableCell>{dispute.provider_reference || '—'}</TableCell><TableCell>{dispute.reason || '—'}</TableCell><TableCell>{dispute.amount_minor ? money(dispute.amount_minor / (zeroDecimal.has(dispute.currency) ? 1 : 100), dispute.currency) : '—'}</TableCell><TableCell>{dispute.status}</TableCell><TableCell>{dispute.evidence_due_at ? new Date(dispute.evidence_due_at).toLocaleString() : '—'}</TableCell></TableRow>)}</TableBody></Table></TableContainer>}
        </CardContent></Card>}
        {canViewPayments && <Card><CardContent>
          <Typography variant="h6" sx={{ mb: 2 }}>Failed payment events</Typography>
          {!loading && failedEvents.length === 0 ? <Typography color="text.secondary">No failed or pending provider webhook events.</Typography> : <TableContainer sx={{ overflowX: 'auto', WebkitOverflowScrolling: 'touch' }}><Table size="small" sx={{ minWidth: 820 }}><TableHead><TableRow><TableCell>Provider</TableCell><TableCell>Event</TableCell><TableCell>Reference</TableCell><TableCell>Status</TableCell><TableCell>Attempts</TableCell><TableCell>Failure</TableCell><TableCell>Last update</TableCell></TableRow></TableHead><TableBody>{loading ? <TableSkeletonRows columns={7} rows={4} hasAction={false} statusCol={3} /> : failedEvents.map((event) => <TableRow key={event.id}><TableCell>{event.gateway}</TableCell><TableCell>{event.event_type}</TableCell><TableCell>{event.provider_reference || '—'}</TableCell><TableCell>{event.status}</TableCell><TableCell>{event.attempts}</TableCell><TableCell>{event.failure_code || '—'}</TableCell><TableCell>{new Date(event.updated_at).toLocaleString()}</TableCell></TableRow>)}</TableBody></Table></TableContainer>}
        </CardContent></Card>}
        {canReconcile && <Grid container spacing={2}>
          <Grid item xs={12} md={6}><Card><CardContent>
            <Stack direction={{ xs: 'column', sm: 'row' }} justifyContent="space-between" alignItems={{ sm: 'center' }} sx={{ mb: 2 }} spacing={1}>
              <Typography variant="h6">Reconciliation</Typography>
              <Button variant="outlined" size="small" fullWidth={isMobile} disabled={busy} onClick={runBatchReconciliation}>Run batch provider reconciliation</Button>
            </Stack>
            <Typography>Verified fulfillments missing a payment ledger: {reconciliation?.verified_fulfillments_missing_ledger ?? '—'}</Typography><Typography>Open disputes: {reconciliation?.open_disputes ?? '—'}</Typography><Typography>Provider checks compare verified amount, currency, and status. Refund matching is shown where the provider exposes refunded totals.</Typography>
          </CardContent></Card></Grid>
          <Grid item xs={12} md={6}>
            <AnalyticsSeriesChart
              title="Revenue report"
              subheader="Daily gross collected by gateway and currency. Values are minor currency units."
              type="area"
              allowTypeSwitch
              categories={revenueCategories}
              series={revenueSeries}
              height={280}
              unit="minor units"
              valueFormatter={(value) => Number(value || 0).toLocaleString()}
              emptyText="No verified revenue in the selected period."
            />
            <Typography variant="caption" color="text.secondary" sx={{ display: 'block', mt: 1 }}>
              Amounts are grouped by payment currency; this is a ledger report, not a provider payout statement.
            </Typography>
          </Grid>
        </Grid>}
        {canReconcile && <Card><CardContent>
          <Typography variant="h6" sx={{ mb: 2 }}>Recent provider reconciliation runs</Typography>
          {!loading && reconciliationHistory.length === 0 ? <Typography color="text.secondary">No provider checks have been recorded.</Typography> : <TableContainer sx={{ overflowX: 'auto', WebkitOverflowScrolling: 'touch' }}><Table size="small" sx={{ minWidth: 900 }}><TableHead><TableRow><TableCell>Payment</TableCell><TableCell>Provider status</TableCell><TableCell>Result</TableCell><TableCell>Amount</TableCell><TableCell>Refund comparison</TableCell><TableCell>Checked by</TableCell><TableCell>Time</TableCell></TableRow></TableHead><TableBody>{loading ? <TableSkeletonRows columns={7} rows={4} hasAction={false} statusCol={2} /> : reconciliationHistory.map((run) => <TableRow key={run.id}><TableCell>{run.gateway} · {run.provider_reference}</TableCell><TableCell>{run.provider_status || '—'}</TableCell><TableCell>{run.result}</TableCell><TableCell>{run.provider_amount_minor === null ? '—' : `${run.provider_amount_minor} ${run.provider_currency}`}</TableCell><TableCell>{run.refunds_match === null ? 'not available' : run.refunds_match ? 'matched' : `mismatch (${run.local_refunded_minor} vs ${run.provider_refunded_minor})`}</TableCell><TableCell>{[run.performer_first_name, run.performer_last_name].filter(Boolean).join(' ') || run.performer_email || '—'}</TableCell><TableCell>{new Date(run.created_at).toLocaleString()}</TableCell></TableRow>)}</TableBody></Table></TableContainer>}
        </CardContent></Card>}
      </Stack>

      <Menu
        anchorEl={paymentActionMenu.anchorEl}
        open={Boolean(paymentActionMenu.anchorEl)}
        onClose={() => setPaymentActionMenu({ anchorEl: null, payment: null })}
        anchorOrigin={{ vertical: 'bottom', horizontal: 'right' }}
        transformOrigin={{ vertical: 'top', horizontal: 'right' }}
      >
        <MenuItem onClick={() => { const payment = paymentActionMenu.payment; setPaymentActionMenu({ anchorEl: null, payment: null }); if (payment) openPayment(payment); }}>View details</MenuItem>
        {paymentActionMenu.payment?.verified_payment_id && canViewInvoices && <MenuItem disabled={busy} onClick={() => { const payment = paymentActionMenu.payment; setPaymentActionMenu({ anchorEl: null, payment: null }); openInvoice(payment); }}>Download invoice</MenuItem>}
        {paymentActionMenu.payment?.risk_refund_action && canApproveRefund && <MenuItem disabled={busy} onClick={() => { const payment = paymentActionMenu.payment; setPaymentActionMenu({ anchorEl: null, payment: null }); markRiskRejectedForRefund(payment); }}>Mark for refund</MenuItem>}
        {paymentActionMenu.payment?.refundable && canRequestRefund && <MenuItem onClick={() => { const payment = paymentActionMenu.payment; setPaymentActionMenu({ anchorEl: null, payment: null }); refundMethods.reset({ amount: payment.amount ?? '', reason: '' }); setRefundTarget(payment); }}>Request refund</MenuItem>}
        {paymentActionMenu.payment?.verified_payment_id && canReconcile && <MenuItem disabled={busy} onClick={() => { const payment = paymentActionMenu.payment; setPaymentActionMenu({ anchorEl: null, payment: null }); reconcilePayment(payment); }}>Reconcile payment</MenuItem>}
      </Menu>

      <Dialog open={Boolean(refundTarget)} onClose={() => !busy && setRefundTarget(null)} fullScreen={isMobile} fullWidth maxWidth="sm">
        <DialogTitle>Request refund</DialogTitle>
        <Form methods={refundMethods} onSubmit={submitRefund}><DialogContent><Stack spacing={2} sx={{ pt: 1 }}>
          <Alert severity="info">An independent approver must approve this request before the refund is sent to {refundTarget?.gateway}. The original payment remains unchanged.</Alert>
          <Typography variant="body2">Payment {refundTarget?.provider_reference} · remaining check occurs on the server</Typography>
          <Field.Text name="amount" label={`Refund amount (${refundTarget?.currency || 'currency units'}) *`} type="number" inputProps={{ min: 0.01, max: refundTarget?.amount, step: '0.01' }} />
          <Field.Text name="reason" label="Reason *" multiline minRows={3} inputProps={{ minLength: 5, maxLength: 2000 }} />
        </Stack></DialogContent><DialogActions><Button onClick={() => setRefundTarget(null)} disabled={busy}>Cancel</Button><Button type="submit" variant="contained" disabled={busy}>{busy ? 'Submitting…' : 'Submit for approval'}</Button></DialogActions></Form>
      </Dialog>
      <Dialog open={Boolean(selected)} onClose={() => setSelected(null)} fullScreen={isMobile} fullWidth maxWidth="md">
        <DialogTitle sx={{ pb: 1 }}>Payment details</DialogTitle>
        <DialogContent>
          {selected?.payment && (() => {
            const payment = selected.payment;
            const customer = payment.user || {};
            const customerName = [customer.first_name, customer.last_name].filter(Boolean).join(' ') || customer.full_name || selected.payment.user_name || 'Customer unavailable';
            const method = paymentMethodLabel(payment.payment_method);
            const purchaseType = payment.purchase_type?.replaceAll('_', ' ') || '—';
            const Detail = ({ label, value, secondary }) => <Box sx={{ minWidth: 0 }}>
              <Typography variant="caption" color="text.secondary" sx={{ textTransform: 'uppercase', letterSpacing: 0.45 }}>{label}</Typography>
              <Typography variant="body2" sx={{ mt: 0.35, fontWeight: 600, overflowWrap: 'anywhere' }}>{value || '—'}</Typography>
              {secondary && <Typography variant="caption" color="text.secondary" sx={{ overflowWrap: 'anywhere' }}>{secondary}</Typography>}
            </Box>;
            return <Stack spacing={2.5} sx={{ pt: 1 }}>
              <Stack direction={{ xs: 'column', sm: 'row' }} justifyContent="space-between" alignItems={{ sm: 'center' }} spacing={1}>
                <Box sx={{ minWidth: 0 }}>
                  <Typography variant="h5" fontWeight={700}>{money(payment.amount, payment.currency)}</Typography>
                  <Typography variant="body2" color="text.secondary" sx={{ overflowWrap: 'anywhere' }}>{payment.provider_reference || 'Reference unavailable'}</Typography>
                </Box>
                <Chip label={payment.status || 'Unknown'} color={payment.status === 'paid' ? 'success' : 'default'} size="small" sx={{ textTransform: 'capitalize', fontWeight: 600 }} />
              </Stack>
              <Card variant="outlined"><CardContent>
                <Typography variant="subtitle2" sx={{ mb: 1.5 }}>Customer & purchase</Typography>
                <Grid container spacing={2}>
                  <Grid item xs={12} sm={6}><Detail label="Customer" value={customerName} secondary={customer.email || selected.payment.user_email} /></Grid>
                  <Grid item xs={6} sm={3}><Detail label="Purchase" value={purchaseType} /></Grid>
                  <Grid item xs={6} sm={3}><Detail label="Purchase reference" value={payment.purchase_id} /></Grid>
                </Grid>
              </CardContent></Card>
              <Card variant="outlined"><CardContent>
                <Typography variant="subtitle2" sx={{ mb: 1.5 }}>Payment channel</Typography>
                <Grid container spacing={2}>
                  <Grid item xs={6} sm={4}><Detail label="Payment method" value={method || 'Not reported by provider'} secondary={payment.gateway === 'sslcommerz' && !method ? 'SSLCOMMERZ did not return a channel for this transaction.' : null} /></Grid>
                  <Grid item xs={6} sm={4}><Detail label="Gateway" value={payment.gateway?.toUpperCase() || '—'} /></Grid>
                  <Grid item xs={6} sm={4}><Detail label="Currency" value={payment.currency} /></Grid>
                  {payment.provider_transaction_id && <Grid item xs={12}><Detail label="Provider transaction ID" value={payment.provider_transaction_id} /></Grid>}
                </Grid>
              </CardContent></Card>
              <Card variant="outlined"><CardContent>
                <Typography variant="subtitle2" sx={{ mb: 1.5 }}>Record</Typography>
                <Grid container spacing={2}>
                  <Grid item xs={6} sm={3}><Detail label="Payment ID" value={payment.id} /></Grid>
                  <Grid item xs={6} sm={3}><Detail label="Amount (minor units)" value={payment.amount_minor} /></Grid>
                  <Grid item xs={12} sm={3}><Detail label="Created" value={displayDate(payment.created_at)} /></Grid>
                  <Grid item xs={12} sm={3}><Detail label="Fulfilled" value={displayDate(payment.fulfilled_at)} /></Grid>
                </Grid>
              </CardContent></Card>
              {(selected.refunds?.length > 0 || selected.disputes?.length > 0) && <Typography variant="body2" color="text.secondary">{selected.refunds?.length || 0} refund record(s) · {selected.disputes?.length || 0} dispute(s)</Typography>}
            </Stack>;
          })()}
        </DialogContent>
        <DialogActions sx={{ px: 3, pb: 2 }}><Button onClick={() => setSelected(null)}>Close</Button></DialogActions>
      </Dialog>
    </DashboardContent>
  );
}
