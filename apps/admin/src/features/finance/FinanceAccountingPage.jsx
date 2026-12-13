'use client';

import { z as zod } from 'zod';
import { useCallback, useEffect, useState } from 'react';
import { useForm } from 'react-hook-form';
import { zodResolver } from '@hookform/resolvers/zod';
import { useUrlTabs } from 'src/hooks/use-url-tabs';
import {
  Alert,
  Box,
  Button,
  Card,
  CardContent,
  MenuItem,
  Stack,
  Tab,
  Table,
  TableBody,
  TableCell,
  TableContainer,
  TableHead,
  TableRow,
  Tabs,
  Typography,
} from '@mui/material';
import { Form, Field } from 'src/components/hook-form';
import { StatusChip, ActionButton } from 'src/components/status';
import { DashboardContent } from 'src/layouts/dashboard';
import { SectionAnalyticsSummary } from 'src/features/analytics/components/SectionAnalyticsSummary';
import { useAppDispatch, useAppSelector } from 'src/store/hooks';
import {
  exportAccountingGl,
  fetchAccountingDocuments,
  fetchAccountingGlEntries,
  fetchAccountingOverview,
  fetchAccountingReconciliationReport,
  fetchAccountingSettlements,
  fetchAccountingTaxRules,
  postAccountingSettlement,
  reviewAccountingAdjustment,
  reviewAccountingDocument,
  saveAccountingPolicy,
  saveAccountingTaxRule,
  selectFinance,
  settleAccountingDocument,
  storeAccountingDocument,
  transitionAccountingPeriod,
} from 'src/store/slices/financeSlice';
import { RowActionsMenu } from 'src/components/row-actions-menu';

function formatMinor(minor, currency = 'BDT') {
  const amount = Number(minor || 0) / 100;
  const formatted = Math.abs(amount).toLocaleString('en-BD', {
    minimumFractionDigits: 2,
    maximumFractionDigits: 2,
  });
  if (String(currency || 'BDT').toUpperCase() === 'BDT') {
    return amount < 0 ? `-৳${formatted}` : `৳${formatted}`;
  }
  return `${amount < 0 ? '-' : ''}${formatted} ${currency}`;
}

const FINANCE_TABS = ['trial-balance', 'settlements', 'ledger', 'ap-ar', 'tax-rules'];

const defaultTaxForm = { code: '', name: '', scope: 'subscription', rate_bps: 0, is_inclusive: false, is_active: true };
const defaultDocForm = { doc_type: 'ap_bill', doc_number: '', counterparty_name: '', subtotal_minor: 0, tax_minor: 0, currency: 'BDT' };

const TaxRuleSchema = zod.object({
  code: zod.string().trim().min(1, 'Code is required.'),
  name: zod.string().trim().min(1, 'Name is required.'),
  scope: zod.string().min(1),
  rate_bps: zod.coerce.number().min(0),
  is_inclusive: zod.boolean().default(false),
  is_active: zod.boolean().default(true),
});

const DocSchema = zod.object({
  doc_type: zod.string().min(1),
  doc_number: zod.string().trim().min(1, 'Doc number is required.'),
  counterparty_name: zod.string().trim().min(1, 'Counterparty is required.'),
  subtotal_minor: zod.coerce.number().min(0),
  tax_minor: zod.coerce.number().min(0),
  currency: zod.string().default('BDT'),
});

export function FinanceAccountingPage() {
  const dispatch = useAppDispatch();
  const { data: overview, error: fetchError } = useAppSelector((state) => selectFinance(state).accounting);
  const { value: tab, onChange: handleTabChange } = useUrlTabs('/dashboard/finance/accounting', FINANCE_TABS, 'trial-balance');
  const [period, setPeriod] = useState(() => new Date().toISOString().slice(0, 7));
  const [taxRules, setTaxRules] = useState([]);
  const [settlements, setSettlements] = useState([]);
  const [glEntries, setGlEntries] = useState([]);
  const [documents, setDocuments] = useState([]);
  const [actionError, setActionError] = useState('');
  const [notice, setNotice] = useState('');
  const error = actionError || fetchError;

  const periodMethods = useForm({ defaultValues: { period: new Date().toISOString().slice(0, 7) } });
  const taxMethods = useForm({ resolver: zodResolver(TaxRuleSchema), defaultValues: defaultTaxForm });
  const docMethods = useForm({ resolver: zodResolver(DocSchema), defaultValues: defaultDocForm });
  const watchedDocNumber = docMethods.watch('doc_number');
  const watchedCounterparty = docMethods.watch('counterparty_name');
  const watchedTaxCode = taxMethods.watch('code');
  const watchedTaxName = taxMethods.watch('name');

  const loadAll = useCallback(async () => {
    setActionError('');
    try {
      const [, tr, st, gl, dc] = await Promise.all([
        dispatch(fetchAccountingOverview({ period })),
        dispatch(fetchAccountingTaxRules()).unwrap(),
        dispatch(fetchAccountingSettlements({ page: 1 })).unwrap(),
        dispatch(fetchAccountingGlEntries({ period, page: 1 })).unwrap(),
        dispatch(fetchAccountingDocuments({ page: 1 })).unwrap(),
      ]);
      setTaxRules(tr || []);
      setSettlements(st?.data || []);
      setGlEntries(gl?.data || []);
      setDocuments(dc?.data || []);
    } catch (e) {
      setActionError(typeof e === 'string' ? e : e?.response?.data?.message || e?.message || 'Unable to load accounting workspace.');
    }
  }, [dispatch, period]);

  useEffect(() => { loadAll(); }, [loadAll]);

  const handlePeriodAction = async (action) => {
    setActionError('');
    try {
      await dispatch(transitionAccountingPeriod({ period, action })).unwrap();
      setNotice(`Period ${period} updated (${action}).`);
      await loadAll();
    } catch (e) {
      setActionError(typeof e === 'string' ? e : e?.response?.data?.message || e?.message || 'Period update failed.');
    }
  };

  const handleSaveTax = taxMethods.handleSubmit(async (data) => {
    setActionError('');
    try {
      await dispatch(saveAccountingTaxRule({
        ...data,
        rate_bps: Number(data.rate_bps || 0),
      })).unwrap();
      setNotice('Tax rule saved.');
      taxMethods.reset(defaultTaxForm);
      await loadAll();
    } catch (e) {
      setActionError(typeof e === 'string' ? e : e?.response?.data?.message || e?.message || 'Failed to save tax rule.');
    }
  });

  const handleCreateDoc = docMethods.handleSubmit(async (data) => {
    setActionError('');
    try {
      await dispatch(storeAccountingDocument({
        ...data,
        subtotal_minor: Number(data.subtotal_minor || 0),
        tax_minor: Number(data.tax_minor || 0),
        period,
        idempotency_key: crypto.randomUUID(),
      })).unwrap();
      setNotice('AP/AR document submitted for independent approval.');
      docMethods.reset(defaultDocForm);
      await loadAll();
    } catch (e) {
      setActionError(typeof e === 'string' ? e : e?.response?.data?.message || e?.message || 'Failed to create document.');
    }
  });

  return (
    <DashboardContent maxWidth="xl">
      <Stack spacing={3}>
        <SectionAnalyticsSummary domain="accounting" />
        <Stack direction={{ xs: 'column', sm: 'row' }} justifyContent="space-between" alignItems={{ sm: 'center' }} spacing={2}>
          <Box>
            <Typography variant="h4">Finance Accounting, Ledger & Periods</Typography>
            <Typography variant="body2" color="text.secondary">
              BDT general ledger, SSLCOMMERZ settlement reconciliation, AP/AR & credit notes, VAT rules, and period locking.
            </Typography>
          </Box>
          <Form methods={periodMethods}>
            <Stack direction="row" spacing={1} alignItems="center">
              <Field.Text name="period" size="small" label="Period (YYYY-MM)" fullWidth={false} sx={{ width: 150 }} onChange={(e) => { periodMethods.setValue('period', e.target.value); setPeriod(e.target.value); }} />
              <Button variant="outlined" size="small" onClick={() => handlePeriodAction('close')}>Close Period</Button>
              <Button variant="contained" size="small" color="warning" onClick={() => handlePeriodAction('lock')}>Lock Period</Button>
              <Button
                variant="outlined"
                size="small"
                onClick={async () => {
                  try {
                    const blob = await dispatch(exportAccountingGl({ period })).unwrap();
                    const url = URL.createObjectURL(blob);
                    const a = document.createElement('a');
                    a.href = url;
                    a.download = `gl-export-${period || 'all'}.csv`;
                    a.click();
                    URL.revokeObjectURL(url);
                  } catch (err) {
                    setActionError(typeof err === 'string' ? err : err?.response?.data?.message || err?.message || 'Failed to export GL CSV.');
                  }
                }}
              >
                Export GL CSV
              </Button>
            </Stack>
          </Form>
        </Stack>

        {error && <Alert severity="error">{error}</Alert>}
        {notice && <Alert severity="success" onClose={() => setNotice('')}>{notice}</Alert>}

        <Tabs value={tab} onChange={handleTabChange}>
          <Tab value="trial-balance" label="Trial Balance & Budget vs Paid Actual" />
          <Tab value="settlements" label="Settlement Batches" />
          <Tab value="ledger" label="General Ledger" />
          <Tab value="ap-ar" label="AP / AR / Credit Notes" />
          <Tab value="tax-rules" label="VAT & Tax Rules" />
          <Tab value="adjustments-policies" label="Adjustments, Policies & Reconciliation" />
        </Tabs>

        {tab === 'trial-balance' && (
          <Stack spacing={3}>
            <Card>
              <CardContent>
                <Typography variant="h6" sx={{ mb: 2 }}>Financial Periods</Typography>
                <Stack direction="row" spacing={1} flexWrap="wrap">
                  {(overview?.periods || []).map((p) => (
                    <StatusChip key={p.id} status={p.status} label={`${p.period}: ${p.status}`} color={p.status === 'locked' ? 'error' : p.status === 'closed' ? 'warning' : 'success'} />
                  ))}
                  {(overview?.periods || []).length === 0 && <Typography variant="body2" color="text.secondary">All periods default to open until closed or locked.</Typography>}
                </Stack>
              </CardContent>
            </Card>

            <Card>
              <CardContent>
                <Typography variant="h6" sx={{ mb: 2 }}>Trial Balance ({period})</Typography>
                <TableContainer>
                  <Table size="small">
                    <TableHead><TableRow><TableCell>Code</TableCell><TableCell>Account</TableCell><TableCell>Type</TableCell><TableCell>Debit</TableCell><TableCell>Credit</TableCell></TableRow></TableHead>
                    <TableBody>
                      {(overview?.trial_balance || []).map((row) => (
                        <TableRow key={`${row.code}-${row.currency}`}>
                          <TableCell>{row.code}</TableCell>
                          <TableCell>{row.name}</TableCell>
                          <TableCell>{row.account_type}</TableCell>
                          <TableCell>{formatMinor(row.total_debit_minor, row.currency)}</TableCell>
                          <TableCell>{formatMinor(row.total_credit_minor, row.currency)}</TableCell>
                        </TableRow>
                      ))}
                      {(overview?.trial_balance || []).length === 0 && <TableRow><TableCell colSpan={5} align="center">No GL entries posted for {period}.</TableCell></TableRow>}
                    </TableBody>
                  </Table>
                </TableContainer>
              </CardContent>
            </Card>

            <Card>
              <CardContent>
                <Typography variant="h6" sx={{ mb: 2 }}>Budget vs Paid Actual ({period})</Typography>
                <TableContainer>
                  <Table size="small">
                    <TableHead><TableRow><TableCell>Category</TableCell><TableCell>Budget</TableCell><TableCell>Paid Actual</TableCell><TableCell>Approved Unpaid</TableCell><TableCell>Remaining</TableCell></TableRow></TableHead>
                    <TableBody>
                      {(overview?.budget_vs_actual || []).map((row) => (
                        <TableRow key={`${row.category}-${row.currency}`}>
                          <TableCell>{row.category}</TableCell>
                          <TableCell>{formatMinor(row.budget_minor, row.currency)}</TableCell>
                          <TableCell>{formatMinor(row.paid_actual_minor, row.currency)}</TableCell>
                          <TableCell>{formatMinor(row.approved_unpaid_minor, row.currency)}</TableCell>
                          <TableCell>{formatMinor(row.remaining_minor, row.currency)}</TableCell>
                        </TableRow>
                      ))}
                      {(overview?.budget_vs_actual || []).length === 0 && <TableRow><TableCell colSpan={5} align="center">No approved budgets for {period}.</TableCell></TableRow>}
                    </TableBody>
                  </Table>
                </TableContainer>
              </CardContent>
            </Card>
          </Stack>
        )}

        {tab === 'settlements' && (
          <Card>
            <CardContent>
              <Typography variant="h6" sx={{ mb: 2 }}>SSLCOMMERZ Settlement Batches</Typography>
              <TableContainer>
                <Table size="small">
                  <TableHead><TableRow><TableCell>Ref</TableCell><TableCell>Period</TableCell><TableCell>Gross</TableCell><TableCell>Fees</TableCell><TableCell>Net</TableCell><TableCell>Matched / Mismatch</TableCell><TableCell>Status</TableCell><TableCell>Action</TableCell></TableRow></TableHead>
                  <TableBody>
                    {settlements.map((b) => (
                      <TableRow key={b.id}>
                        <TableCell>{b.reference_no}</TableCell>
                        <TableCell>{b.period}</TableCell>
                        <TableCell>{formatMinor(b.total_gross_minor, b.currency)}</TableCell>
                        <TableCell>{formatMinor(b.total_fee_minor, b.currency)}</TableCell>
                        <TableCell>{formatMinor(b.total_net_minor, b.currency)}</TableCell>
                        <TableCell>{b.matched_count} / {b.mismatch_count}</TableCell>
                        <TableCell><StatusChip status={b.status} /></TableCell>
                        <TableCell><RowActionsMenu>
                          {b.status !== 'posted' && (
                            <ActionButton action="post" onClick={async () => { await dispatch(postAccountingSettlement(b.id)).unwrap(); await loadAll(); }}>Post to GL</ActionButton>
                          )}
                        </RowActionsMenu></TableCell>
                      </TableRow>
                    ))}
                    {settlements.length === 0 && <TableRow><TableCell colSpan={8} align="center">No settlement batches imported.</TableCell></TableRow>}
                  </TableBody>
                </Table>
              </TableContainer>
            </CardContent>
          </Card>
        )}

        {tab === 'ledger' && (
          <Card>
            <CardContent>
              <Typography variant="h6" sx={{ mb: 2 }}>General Ledger Entries ({period})</Typography>
              <TableContainer>
                <Table size="small">
                  <TableHead><TableRow><TableCell>Date</TableCell><TableCell>Account</TableCell><TableCell>Description</TableCell><TableCell>Debit</TableCell><TableCell>Credit</TableCell><TableCell>Source</TableCell></TableRow></TableHead>
                  <TableBody>
                    {glEntries.map((e) => (
                      <TableRow key={e.id}>
                        <TableCell>{e.entry_date}</TableCell>
                        <TableCell>{e.account_code} · {e.account_name}</TableCell>
                        <TableCell>{e.description}</TableCell>
                        <TableCell>{formatMinor(e.debit_minor, e.currency)}</TableCell>
                        <TableCell>{formatMinor(e.credit_minor, e.currency)}</TableCell>
                        <TableCell>{e.source_type}</TableCell>
                      </TableRow>
                    ))}
                    {glEntries.length === 0 && <TableRow><TableCell colSpan={6} align="center">No GL entries found.</TableCell></TableRow>}
                  </TableBody>
                </Table>
              </TableContainer>
            </CardContent>
          </Card>
        )}

        {tab === 'ap-ar' && (
          <Stack spacing={2}>
            <Card>
              <CardContent>
                <Typography variant="h6" sx={{ mb: 2 }}>Create AP Bill / AR Invoice / Credit Note</Typography>
                <Form methods={docMethods} onSubmit={handleCreateDoc}>
                  <Stack direction={{ xs: 'column', md: 'row' }} spacing={1.5}>
                    <Field.Select name="doc_type" size="small" label="Type" fullWidth={false} sx={{ minWidth: 150 }}>
                      <MenuItem value="ap_bill">AP Bill</MenuItem>
                      <MenuItem value="ar_invoice">AR Invoice</MenuItem>
                      <MenuItem value="credit_note">Credit Note</MenuItem>
                    </Field.Select>
                    <Field.Text name="doc_number" size="small" label="Doc Number" fullWidth={false} />
                    <Field.Text name="counterparty_name" size="small" label="Counterparty" fullWidth={false} />
                    <Field.Text name="subtotal_minor" size="small" label="Subtotal (minor)" type="number" fullWidth={false} />
                    <Field.Text name="tax_minor" size="small" label="Tax (minor)" type="number" fullWidth={false} />
                    <Button type="submit" variant="contained" disabled={!watchedDocNumber || !watchedCounterparty}>Submit</Button>
                  </Stack>
                </Form>
              </CardContent>
            </Card>
            <Card>
              <CardContent>
                <TableContainer>
                  <Table size="small">
                    <TableHead><TableRow><TableCell>Number</TableCell><TableCell>Type</TableCell><TableCell>Counterparty</TableCell><TableCell>Total</TableCell><TableCell>Settled</TableCell><TableCell>Status</TableCell><TableCell>Actions</TableCell></TableRow></TableHead>
                    <TableBody>
                      {documents.map((d) => (
                        <TableRow key={d.id}>
                          <TableCell>{d.doc_number}</TableCell>
                          <TableCell>{d.doc_type}</TableCell>
                          <TableCell>{d.counterparty_name}</TableCell>
                          <TableCell>{formatMinor(d.total_minor, d.currency)}</TableCell>
                          <TableCell>{formatMinor(d.settled_minor, d.currency)}</TableCell>
                          <TableCell><StatusChip status={d.status} /></TableCell>
                          <TableCell><RowActionsMenu>
                            {d.status === 'pending_approval' && (
                              <ActionButton action="approve" onClick={async () => { await dispatch(reviewAccountingDocument({ id: d.id, payload: { decision: 'approve', note: 'Approved' } })).unwrap(); await loadAll(); }}>Approve</ActionButton>
                            )}
                            {d.status === 'approved' && (
                              <ActionButton action="settle" onClick={async () => { await dispatch(settleAccountingDocument({ id: d.id, payload: { amount_minor: Number(d.total_minor) - Number(d.settled_minor) } })).unwrap(); await loadAll(); }}>Settle</ActionButton>
                            )}
                          </RowActionsMenu></TableCell>
                        </TableRow>
                      ))}
                      {documents.length === 0 && <TableRow><TableCell colSpan={7} align="center">No AP/AR documents.</TableCell></TableRow>}
                    </TableBody>
                  </Table>
                </TableContainer>
              </CardContent>
            </Card>
          </Stack>
        )}

        {tab === 'tax-rules' && (
          <Stack spacing={2}>
            <Card>
              <CardContent>
                <Typography variant="h6" sx={{ mb: 2 }}>Configure VAT / Tax Rule</Typography>
                <Form methods={taxMethods} onSubmit={handleSaveTax}>
                  <Stack direction={{ xs: 'column', md: 'row' }} spacing={1.5}>
                    <Field.Text name="code" size="small" label="Code" fullWidth={false} />
                    <Field.Text name="name" size="small" label="Name" fullWidth={false} />
                    <Field.Select name="scope" size="small" label="Scope" fullWidth={false} sx={{ minWidth: 140 }}>
                      <MenuItem value="subscription">Subscription</MenuItem>
                      <MenuItem value="pay_per_view">Pay-Per-View</MenuItem>
                      <MenuItem value="advertising">Advertising</MenuItem>
                      <MenuItem value="general">General</MenuItem>
                    </Field.Select>
                    <Field.Text name="rate_bps" size="small" label="Rate (bps, e.g. 1500 = 15%)" type="number" fullWidth={false} />
                    <Button type="submit" variant="contained" disabled={!watchedTaxCode || !watchedTaxName}>Save Rule</Button>
                  </Stack>
                </Form>
              </CardContent>
            </Card>
            <Card>
              <CardContent>
                <TableContainer>
                  <Table size="small">
                    <TableHead><TableRow><TableCell>Code</TableCell><TableCell>Name</TableCell><TableCell>Scope</TableCell><TableCell>Rate</TableCell><TableCell>Active</TableCell></TableRow></TableHead>
                    <TableBody>
                      {taxRules.map((r) => (
                        <TableRow key={r.id}>
                          <TableCell>{r.code}</TableCell>
                          <TableCell>{r.name}</TableCell>
                          <TableCell>{r.scope}</TableCell>
                          <TableCell>{(Number(r.rate_bps) / 100).toFixed(2)}%</TableCell>
                          <TableCell><StatusChip status={r.is_active ? 'active' : 'disabled'} /></TableCell>
                        </TableRow>
                      ))}
                      {taxRules.length === 0 && <TableRow><TableCell colSpan={5} align="center">No tax rules configured.</TableCell></TableRow>}
                    </TableBody>
                  </Table>
                </TableContainer>
              </CardContent>
            </Card>
          </Stack>
        )}
        {tab === 'adjustments-policies' && (
          <Card>
            <CardContent>
              <Typography variant="h6" sx={{ mb: 1 }}>Governed Adjustments, Settlement Corrections & Accounting Policies</Typography>
              <Typography variant="body2" color="text.secondary" sx={{ mb: 2 }}>
                Submit maker-checker GL adjustments or historical settlement corrections, review pending adjustments, save accounting policies, and inspect period reconciliation reports.
              </Typography>
              <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1.5} flexWrap="wrap">
                <Button
                  variant="outlined"
                  onClick={async () => {
                    try {
                      const rep = await dispatch(fetchAccountingReconciliationReport({ period })).unwrap();
                      setNotice(`Reconciliation (${rep.period}): ${rep.collected_payments?.length || 0} currency payment groups, ${rep.trial_balance?.length || 0} GL accounts, ${rep.open_ap_ar?.length || 0} open AP/AR groups.`);
                    } catch (err) {
                      setActionError(typeof err === 'string' ? err : err?.response?.data?.message || err?.message || 'Failed to load reconciliation report.');
                    }
                  }}
                >
                  Run Period Reconciliation Report
                </Button>
                <Button
                  variant="outlined"
                  onClick={async () => {
                    const key = window.prompt('Policy key (e.g. expense_debit_account):');
                    if (!key) return;
                    const account = window.prompt('Account code value (e.g. 5200):', '5200');
                    if (!account) return;
                    try {
                      await dispatch(saveAccountingPolicy({ policy_key: key.trim(), policy_value: { account_code: account.trim() } })).unwrap();
                      setNotice(`Accounting policy [${key.trim()}] saved.`);
                    } catch (err) {
                      setActionError(typeof err === 'string' ? err : err?.response?.data?.message || err?.message || 'Failed to save accounting policy.');
                    }
                  }}
                >
                  Save Accounting Policy
                </Button>
                <Button
                  variant="contained"
                  onClick={async () => {
                    const aid = window.prompt('Adjustment UUID to approve:');
                    if (!aid) return;
                    const note = window.prompt('Approval note (min 3 chars):', 'Approved after verification');
                    if (!note) return;
                    try {
                      await dispatch(reviewAccountingAdjustment({ id: aid.trim(), payload: { decision: 'approve', note: note.trim() } })).unwrap();
                      setNotice(`Accounting adjustment ${aid} approved and posted to GL.`);
                      await loadAll();
                    } catch (err) {
                      setActionError(typeof err === 'string' ? err : err?.response?.data?.message || err?.message || 'Failed to approve adjustment.');
                    }
                  }}
                >
                  Approve Pending Adjustment
                </Button>
              </Stack>
            </CardContent>
          </Card>
        )}
      </Stack>
    </DashboardContent>
  );
}
