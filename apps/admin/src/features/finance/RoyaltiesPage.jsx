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
import { useAppDispatch, useAppSelector } from 'src/store/hooks';
import {
  approvePartnerCommission,
  approveRoyaltyRule,
  decideRoyaltyStatement,
  fetchAcquisitionCommercials,
  fetchPartnerFinancialSummary,
  fetchRoyaltiesOverview,
  generateRoyaltyStatement,
  resolveRoyaltyDispute,
  selectFinance,
  storePartnerCommission,
  storeRoyaltyRule,
} from 'src/store/slices/financeSlice';
import { SectionAnalyticsSummary } from 'src/features/analytics/components/SectionAnalyticsSummary';
import { EntityAnalyticsDrawer } from 'src/features/analytics/components/EntityAnalyticsDrawer';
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

function GenerateStatementForm({ rule, onGenerate }) {
  const methods = useForm({ defaultValues: { period: new Date().toISOString().slice(0, 7) } });
  const handleSubmit = methods.handleSubmit((data) => onGenerate(rule, data.period));

  return (
    <Form methods={methods} onSubmit={handleSubmit}>
      <Stack direction="row" spacing={1} alignItems="center">
        <Field.Text name="period" size="small" type="month" label="Statement period" fullWidth={false} InputLabelProps={{ shrink: true }} sx={{ width: 170 }} />
        <ActionButton type="submit" action="generate">{rule.status === 'superseded' ? 'Generate historical' : 'Generate statement'}</ActionButton>
      </Stack>
    </Form>
  );
}

const ROYALTY_TABS = ['rules', 'statements', 'disputes'];

const RuleSchema = zod.object({
  partner_id: zod.string().trim().min(1, 'Partner UUID is required.'),
  licensing_model: zod.string().min(1),
  percentage_bps: zod.union([zod.string(), zod.number()]).optional().default(''),
  fixed_fee_minor: zod.coerce.number().min(0),
  minimum_guarantee_minor: zod.coerce.number().min(0).default(0),
  effective_from: zod.string().min(1),
});

export function RoyaltiesPage() {
  const dispatch = useAppDispatch();
  const { data: royaltiesData, error: fetchError } = useAppSelector((state) => selectFinance(state).royalties);
  const rules = royaltiesData?.rules?.data || [];
  const statements = royaltiesData?.statements?.data || [];
  const disputes = royaltiesData?.disputes?.data || [];
  const { value: tab, onChange: handleTabChange } = useUrlTabs('/dashboard/finance/royalties', ROYALTY_TABS, 'rules');
  const [analyticsPartner, setAnalyticsPartner] = useState(null);
  const [actionError, setActionError] = useState('');
  const [notice, setNotice] = useState('');
  const error = actionError || fetchError;

  const ruleMethods = useForm({
    resolver: zodResolver(RuleSchema),
    defaultValues: {
      partner_id: '',
      licensing_model: 'revenue_share',
      percentage_bps: '',
      fixed_fee_minor: 0,
      minimum_guarantee_minor: 0,
      effective_from: new Date().toISOString().slice(0, 10),
    },
  });
  const watchedPartnerId = ruleMethods.watch('partner_id');

  const loadAll = useCallback(() => dispatch(fetchRoyaltiesOverview({ page: 1 })), [dispatch]);

  useEffect(() => { loadAll(); }, [loadAll]);

  const handleCreateRule = ruleMethods.handleSubmit(async (data) => {
    setActionError('');
    try {
      await dispatch(storeRoyaltyRule({
        ...data,
        partner_id: data.partner_id.trim(),
        percentage_bps: data.percentage_bps === '' ? null : Number(data.percentage_bps),
        fixed_fee_minor: Number(data.fixed_fee_minor || 0),
        minimum_guarantee_minor: Number(data.minimum_guarantee_minor || 0),
        currency: 'BDT',
      })).unwrap();
      setNotice('Contractual royalty rule draft created.');
      await loadAll();
    } catch (e) {
      setActionError(typeof e === 'string' ? e : e?.response?.data?.message || e?.message || 'Failed to create royalty rule.');
    }
  });

  return (
    <DashboardContent maxWidth="xl">
      <Stack spacing={3}>
        <Box>
          <Typography variant="h4">Royalties & Partner Revenue Sharing</Typography>
          <Typography variant="body2" color="text.secondary">
            Contractual rule versioning, immutable calculation snapshots, adjustments, independent settlement approvals, and partner disputes.
          </Typography>
        </Box>
        <SectionAnalyticsSummary domain="royalties" />

        {error && <Alert severity="error">{error}</Alert>}
        {notice && <Alert severity="success" onClose={() => setNotice('')}>{notice}</Alert>}

        <Tabs value={tab} onChange={handleTabChange}>
          <Tab value="rules" label="Royalty Rules" />
          <Tab value="statements" label="Royalty Statements" />
          <Tab value="disputes" label="Partner Disputes" />
          <Tab value="partner-commercials" label="Partner Commissions & Acquisition" />
        </Tabs>

        {tab === 'rules' && (
          <Stack spacing={2}>
            <Card>
              <CardContent>
                <Typography variant="h6" sx={{ mb: 2 }}>New Contractual Royalty Rule</Typography>
                <Form methods={ruleMethods} onSubmit={handleCreateRule}>
                  <Stack direction={{ xs: 'column', md: 'row' }} spacing={1.5}>
                    <Field.Text name="partner_id" size="small" label="Partner UUID" fullWidth={false} />
                    <Field.Select name="licensing_model" size="small" label="Model" fullWidth={false} sx={{ minWidth: 160 }}>
                      <MenuItem value="fixed_fee">Fixed Fee</MenuItem>
                      <MenuItem value="revenue_share">Revenue Share</MenuItem>
                      <MenuItem value="minimum_guarantee">Minimum Guarantee</MenuItem>
                    </Field.Select>
                    <Field.Text name="percentage_bps" size="small" label="Share (bps)" type="number" fullWidth={false} />
                    <Field.Text name="fixed_fee_minor" size="small" label="Fixed / MG (minor)" type="number" fullWidth={false} />
                    <Field.Select name="revenue_source" size="small" label="Revenue Source" fullWidth={false} sx={{ minWidth: 140 }} defaultValue="ppv">
                      <MenuItem value="ppv">PPV</MenuItem>
                      <MenuItem value="subscription">Subscription</MenuItem>
                      <MenuItem value="advertising">Advertising</MenuItem>
                      <MenuItem value="all">All</MenuItem>
                    </Field.Select>
                    <Field.Text name="allocation_weight_bps" size="small" label="Alloc Weight (bps)" type="number" fullWidth={false} />
                    <Field.DatePicker name="effective_from" size="small" label="Effective From" fullWidth={false} valueFormat="YYYY-MM-DD" />
                    <Button type="submit" variant="contained" disabled={!watchedPartnerId}>Create Rule</Button>
                  </Stack>
                </Form>
              </CardContent>
            </Card>
            <Card>
              <CardContent>
                <TableContainer>
                  <Table size="small">
                    <TableHead><TableRow><TableCell>Partner</TableCell><TableCell>Version</TableCell><TableCell>Model</TableCell><TableCell>Share</TableCell><TableCell>Effective</TableCell><TableCell>Status</TableCell><TableCell>Action</TableCell></TableRow></TableHead>
                    <TableBody>
                      {rules.map((r) => (
                        <TableRow key={r.id}>
                          <TableCell>{r.partner_name || r.partner_id}</TableCell>
                          <TableCell>v{r.rule_version}</TableCell>
                          <TableCell>{r.licensing_model}</TableCell>
                          <TableCell>{r.percentage_bps !== null ? `${(r.percentage_bps / 100).toFixed(2)}%` : '—'}</TableCell>
                          <TableCell>{r.effective_from} – {r.effective_to || 'open'}</TableCell>
                          <TableCell><StatusChip status={r.status} /></TableCell>
                          <TableCell><RowActionsMenu>
                            {r.status === 'draft' && <ActionButton action="approve" onClick={async () => { await dispatch(approveRoyaltyRule(r.id)).unwrap(); await loadAll(); }}>Approve</ActionButton>}
                            {['approved', 'superseded'].includes(r.status) && (
                              <GenerateStatementForm
                                rule={r}
                                onGenerate={async (rule, selectedPeriod) => {
                                  setActionError('');
                                  try {
                                    await dispatch(generateRoyaltyStatement({ rule_id: rule.id, period: selectedPeriod || new Date().toISOString().slice(0, 7) })).unwrap();
                                    setNotice(rule.status === 'superseded' ? 'Historical royalty statement generated.' : 'Royalty statement generated.');
                                    await loadAll();
                                  } catch (e) {
                                    setActionError(typeof e === 'string' ? e : e?.response?.data?.message || e?.message || 'Unable to generate the statement for this period.');
                                  }
                                }}
                              />
                            )}
                          </RowActionsMenu></TableCell>
                        </TableRow>
                      ))}
                      {rules.length === 0 && <TableRow><TableCell colSpan={7} align="center">No royalty rules configured.</TableCell></TableRow>}
                    </TableBody>
                  </Table>
                </TableContainer>
              </CardContent>
            </Card>
          </Stack>
        )}

        {tab === 'statements' && (
          <Card>
            <CardContent>
              <TableContainer>
                <Table size="small">
                  <TableHead><TableRow><TableCell>Partner</TableCell><TableCell>Period</TableCell><TableCell>Eligible Revenue</TableCell><TableCell>Calculated</TableCell><TableCell>Adjustments</TableCell><TableCell>Net Payable</TableCell><TableCell>Status</TableCell><TableCell>Action</TableCell></TableRow></TableHead>
                  <TableBody>
                    {statements.map((s) => (
                      <TableRow key={s.id}>
                        <TableCell>{s.partner_name || s.partner_id}</TableCell>
                        <TableCell>{s.period}</TableCell>
                        <TableCell>{formatMinor(s.eligible_revenue_minor, s.currency)}</TableCell>
                        <TableCell>{formatMinor(s.calculated_royalty_minor, s.currency)}</TableCell>
                        <TableCell>{formatMinor(s.adjustments_minor, s.currency)}</TableCell>
                        <TableCell>{formatMinor(s.net_payable_minor, s.currency)}</TableCell>
                        <TableCell><StatusChip status={s.status} /></TableCell>
                        <TableCell><RowActionsMenu>
                          <Stack direction="row" spacing={0.5}>
                            <ActionButton action="analytics" onClick={() => setAnalyticsPartner({ id: s.partner_id, title: s.partner_name || s.partner_id })}>Analytics</ActionButton>
                            {s.status === 'pending_approval' && <ActionButton action="approve" onClick={async () => { await dispatch(decideRoyaltyStatement({ id: s.id, payload: { action: 'approve' } })).unwrap(); await loadAll(); }}>Approve</ActionButton>}
                            {s.status === 'approved' && <ActionButton action="settle" onClick={async () => { await dispatch(decideRoyaltyStatement({ id: s.id, payload: { action: 'settle', settlement_reference: `SETTLE-${s.period}` } })).unwrap(); await loadAll(); }}>Settle</ActionButton>}
                          </Stack>
                        </RowActionsMenu></TableCell>
                      </TableRow>
                    ))}
                    {statements.length === 0 && <TableRow><TableCell colSpan={8} align="center">No royalty statements generated.</TableCell></TableRow>}
                  </TableBody>
                </Table>
              </TableContainer>
            </CardContent>
          </Card>
        )}

        {tab === 'disputes' && (
          <Card>
            <CardContent>
              <TableContainer>
                <Table size="small">
                  <TableHead><TableRow><TableCell>Partner</TableCell><TableCell>Summary</TableCell><TableCell>Status</TableCell><TableCell>Created</TableCell><TableCell>Action</TableCell></TableRow></TableHead>
                  <TableBody>
                    {disputes.map((d) => (
                      <TableRow key={d.id}>
                        <TableCell>{d.partner_id}</TableCell>
                        <TableCell>{d.summary}</TableCell>
                        <TableCell><StatusChip status={d.status} /></TableCell>
                        <TableCell>{d.created_at}</TableCell>
                        <TableCell><RowActionsMenu>
                          {d.status === 'open' && (
                            <Stack direction="row" spacing={1}>
                              <ActionButton
                                action="resolve"
                                onClick={async () => {
                                  const note = window.prompt('Resolution note (min 5 chars):', 'Dispute resolved and reconciled');
                                  if (!note || note.trim().length < 5) return;
                                  try {
                                    await dispatch(resolveRoyaltyDispute({ id: d.id, payload: { status: 'resolved', resolution_note: note.trim() } })).unwrap();
                                    setNotice('Dispute resolved.');
                                    await loadAll();
                                  } catch (err) {
                                    setActionError(typeof err === 'string' ? err : err?.response?.data?.message || err?.message || 'Failed to resolve dispute.');
                                  }
                                }}
                              >
                                Resolve
                              </ActionButton>
                              <ActionButton
                                action="reject"
                                onClick={async () => {
                                  const note = window.prompt('Rejection note (min 5 chars):', 'Dispute rejected after audit');
                                  if (!note || note.trim().length < 5) return;
                                  try {
                                    await dispatch(resolveRoyaltyDispute({ id: d.id, payload: { status: 'rejected', resolution_note: note.trim() } })).unwrap();
                                    setNotice('Dispute rejected.');
                                    await loadAll();
                                  } catch (err) {
                                    setActionError(typeof err === 'string' ? err : err?.response?.data?.message || err?.message || 'Failed to reject dispute.');
                                  }
                                }}
                              >
                                Reject
                              </ActionButton>
                            </Stack>
                          )}
                        </RowActionsMenu></TableCell>
                      </TableRow>
                    ))}
                    {disputes.length === 0 && <TableRow><TableCell colSpan={5} align="center">No partner disputes.</TableCell></TableRow>}
                  </TableBody>
                </Table>
              </TableContainer>
            </CardContent>
          </Card>
        )}

        {tab === 'partner-commercials' && (
          <Stack spacing={2}>
            <Card>
              <CardContent>
                <Typography variant="h6" sx={{ mb: 1 }}>Partner Commissions & Financial Summary</Typography>
                <Typography variant="body2" color="text.secondary" sx={{ mb: 2 }}>
                  Inspect partner financial summaries, create/approve commission rules, and track acquisition contract versions and obligations.
                </Typography>
                <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1.5}>
                  <Button
                    variant="outlined"
                    onClick={async () => {
                      const pid = window.prompt('Enter Partner UUID:');
                      if (!pid) return;
                      try {
                        const summary = await dispatch(fetchPartnerFinancialSummary(pid.trim())).unwrap();
                        setNotice(`Partner ${summary.partner?.name || pid}: ${summary.statements?.length || 0} statements, ${summary.commissions?.length || 0} commission rules, ${summary.disputes?.length || 0} disputes.`);
                      } catch (err) {
                        setActionError(typeof err === 'string' ? err : err?.response?.data?.message || err?.message || 'Failed to load partner financial summary.');
                      }
                    }}
                  >
                    Lookup Partner Financial Summary
                  </Button>
                  <Button
                    variant="contained"
                    onClick={async () => {
                      const pid = window.prompt('Partner UUID for new commission:');
                      if (!pid) return;
                      const rate = window.prompt('Commission rate in bps (e.g. 1500 = 15%):', '1500');
                      if (!rate) return;
                      try {
                        const created = await dispatch(storePartnerCommission({
                          partnerId: pid.trim(),
                          payload: {
                            commission_type: 'percentage_bps',
                            rate_bps: Number(rate),
                            currency: 'BDT',
                            effective_from: new Date().toISOString().slice(0, 10),
                          },
                        })).unwrap();
                        setNotice(`Draft partner commission ${created.id} created.`);
                      } catch (err) {
                        setActionError(typeof err === 'string' ? err : err?.response?.data?.message || err?.message || 'Failed to create partner commission.');
                      }
                    }}
                  >
                    New Partner Commission
                  </Button>
                  <Button
                    variant="outlined"
                    onClick={async () => {
                      const cid = window.prompt('Commission UUID to approve:');
                      if (!cid) return;
                      try {
                        await dispatch(approvePartnerCommission(cid.trim())).unwrap();
                        setNotice(`Partner commission ${cid} approved.`);
                      } catch (err) {
                        setActionError(typeof err === 'string' ? err : err?.response?.data?.message || err?.message || 'Failed to approve partner commission.');
                      }
                    }}
                  >
                    Approve Commission
                  </Button>
                  <Button
                    variant="outlined"
                    onClick={async () => {
                      const oid = window.prompt('Acquisition Opportunity UUID:');
                      if (!oid) return;
                      try {
                        const comm = await dispatch(fetchAcquisitionCommercials(oid.trim())).unwrap();
                        setNotice(`Opportunity ${oid}: ${comm.versions?.length || 0} contract versions, ${comm.obligations?.length || 0} obligations.`);
                      } catch (err) {
                        setActionError(typeof err === 'string' ? err : err?.response?.data?.message || err?.message || 'Failed to load acquisition commercials.');
                      }
                    }}
                  >
                    Inspect Acquisition Contract & Obligations
                  </Button>
                </Stack>
              </CardContent>
            </Card>
          </Stack>
        )}
      </Stack>

      <EntityAnalyticsDrawer
        open={Boolean(analyticsPartner)}
        onClose={() => setAnalyticsPartner(null)}
        entityType="partner"
        entityId={analyticsPartner?.id}
        title={analyticsPartner?.title}
      />
    </DashboardContent>
  );
}
