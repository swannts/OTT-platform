'use client';

import { z as zod } from 'zod';
import { useCallback, useEffect, useState } from 'react';
import { useForm } from 'react-hook-form';
import { zodResolver } from '@hookform/resolvers/zod';
import { fMinorCurrency } from 'src/utils/format-number';
import { useUrlTabs } from 'src/hooks/use-url-tabs';
import {
  Alert,
  Box,
  Button,
  Card,
  CardContent,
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
import { EntityAnalyticsDrawer } from 'src/features/analytics/components/EntityAnalyticsDrawer';
import { SectionAnalyticsSummary } from 'src/features/analytics/components/SectionAnalyticsSummary';
import { useAppDispatch, useAppSelector } from 'src/store/hooks';
import {
  approveAdDisplayCampaign,
  approveAdExperiment,
  fetchAdCampaignMetrics,
  fetchAdCommercialsOverview,
  markAdInvoicePaid,
  selectMarketing,
  storeAdAdvertiser,
  storeAdAgency,
} from 'src/store/slices/marketingSlice';
import { RowActionsMenu } from 'src/components/row-actions-menu';

const ADVERTISING_TABS = ['agencies', 'campaigns', 'experiments'];
const NameSchema = zod.object({
  name: zod.string().trim().min(1, 'Name is required.'),
});

export function AdvertisingCommercialsPage() {
  const dispatch = useAppDispatch();
  const { data, error: fetchError } = useAppSelector((state) => selectMarketing(state).adCommercials);
  const { value: tab, onChange: handleTabChange } = useUrlTabs('/dashboard/advertising/commercials', ADVERTISING_TABS, 'agencies');
  const [actionError, setActionError] = useState('');
  const [notice, setNotice] = useState('');
  const [analyticsTarget, setAnalyticsTarget] = useState(null);
  const error = actionError || fetchError;

  const agencyMethods = useForm({ resolver: zodResolver(NameSchema), defaultValues: { name: '' } });
  const advertiserMethods = useForm({ resolver: zodResolver(NameSchema), defaultValues: { name: '' } });
  const agencyName = agencyMethods.watch('name');
  const advertiserName = advertiserMethods.watch('name');

  const load = useCallback(() => dispatch(fetchAdCommercialsOverview()), [dispatch]);

  useEffect(() => { load(); }, [load]);

  const handleAddAgency = agencyMethods.handleSubmit(async (values) => {
    setActionError('');
    try {
      await dispatch(storeAdAgency({ name: values.name.trim() })).unwrap();
      agencyMethods.reset({ name: '' });
      await load();
    } catch (e) {
      setActionError(typeof e === 'string' ? e : e?.message || 'Unable to add agency.');
    }
  });

  const handleAddAdvertiser = advertiserMethods.handleSubmit(async (values) => {
    setActionError('');
    try {
      await dispatch(storeAdAdvertiser({ name: values.name.trim(), currency: 'BDT' })).unwrap();
      advertiserMethods.reset({ name: '' });
      await load();
    } catch (e) {
      setActionError(typeof e === 'string' ? e : e?.message || 'Unable to add advertiser.');
    }
  });

  return (
    <DashboardContent maxWidth="xl">
      <Stack spacing={3}>
        <Box>
          <Typography variant="h4">Advertising Agencies, Display Campaigns & Experiments</Typography>
          <Typography variant="body2" color="text.secondary">
            Manage ad agencies, advertisers, consent-enforced display campaigns, BDT ad invoices, and homepage A/B experiments.
          </Typography>
        </Box>

        <SectionAnalyticsSummary domain="advertising" defaultOpen={false} />

        {error && <Alert severity="error">{error}</Alert>}
        {notice && <Alert severity="success" onClose={() => setNotice('')}>{notice}</Alert>}

        <Tabs value={tab} onChange={handleTabChange}>
          <Tab value="agencies" label="Agencies & Advertisers" />
          <Tab value="campaigns" label="Display Campaigns & Invoices" />
          <Tab value="experiments" label="Homepage Experiments" />
        </Tabs>

        {tab === 'agencies' && (
          <Stack spacing={2}>
            <Card>
              <CardContent>
                <Stack direction={{ xs: 'column', md: 'row' }} spacing={1.5}>
                  <Form methods={agencyMethods} onSubmit={handleAddAgency}>
                    <Stack direction="row" spacing={1.5}>
                      <Field.Text name="name" size="small" label="New Agency Name" fullWidth={false} />
                      <Button type="submit" variant="contained" disabled={!agencyName?.trim()}>Add Agency</Button>
                    </Stack>
                  </Form>
                  <Form methods={advertiserMethods} onSubmit={handleAddAdvertiser}>
                    <Stack direction="row" spacing={1.5}>
                      <Field.Text name="name" size="small" label="New Advertiser Name" fullWidth={false} />
                      <Button type="submit" variant="contained" disabled={!advertiserName?.trim()}>Add Advertiser</Button>
                    </Stack>
                  </Form>
                </Stack>
              </CardContent>
            </Card>
            <Card>
              <CardContent>
                <Typography variant="h6" sx={{ mb: 1 }}>Advertisers</Typography>
                <TableContainer>
                  <Table size="small">
                    <TableHead><TableRow><TableCell>ID</TableCell><TableCell>Name</TableCell><TableCell>Currency</TableCell><TableCell>Status</TableCell><TableCell>Action</TableCell></TableRow></TableHead>
                    <TableBody>
                      {(data?.advertisers || []).map((a) => (
                        <TableRow key={a.id}><TableCell>{a.id}</TableCell><TableCell>{a.name}</TableCell><TableCell>{a.currency}</TableCell><TableCell><StatusChip status={a.status} /></TableCell><TableCell><RowActionsMenu><ActionButton action="analytics" onClick={() => setAnalyticsTarget({ type: 'advertiser', id: a.id, title: a.name })}>Analytics</ActionButton></RowActionsMenu></TableCell></TableRow>
                      ))}
                      {(data?.advertisers || []).length === 0 && <TableRow><TableCell colSpan={5} align="center">No advertisers.</TableCell></TableRow>}
                    </TableBody>
                  </Table>
                </TableContainer>
              </CardContent>
            </Card>
          </Stack>
        )}

        {tab === 'campaigns' && (
          <Stack spacing={2}>
            <Card>
              <CardContent>
                <Typography variant="h6" sx={{ mb: 1 }}>Display Campaigns</Typography>
                <TableContainer>
                  <Table size="small">
                    <TableHead><TableRow><TableCell>Campaign</TableCell><TableCell>Format</TableCell><TableCell>Budget</TableCell><TableCell>Status</TableCell><TableCell>Action</TableCell></TableRow></TableHead>
                    <TableBody>
                      {(data?.display_campaigns || []).map((c) => (
                        <TableRow key={c.id}>
                          <TableCell>{c.name}</TableCell>
                          <TableCell>{c.format}</TableCell>
                          <TableCell sx={{ whiteSpace: 'nowrap' }}>{fMinorCurrency(c.budget_minor, c.currency)}</TableCell>
                          <TableCell><StatusChip status={c.status} /></TableCell>
                          <TableCell><RowActionsMenu>
                            <Stack direction="row" spacing={1}>
                              {c.status === 'draft' && <ActionButton action="approve" onClick={async () => { await dispatch(approveAdDisplayCampaign(c.id)).unwrap(); await load(); }}>Approve</ActionButton>}
                              <ActionButton
                                action="metrics"
                                onClick={async () => {
                                  setAnalyticsTarget({ type: 'advertising_campaign', id: c.id, title: c.name });
                                  try {
                                    const m = await dispatch(fetchAdCampaignMetrics(c.id)).unwrap();
                                    setNotice(`${c.name}: ${m.verified_events?.impressions ?? 0} impressions, ${m.verified_events?.clicks ?? 0} clicks (${m.ctr_pct}% CTR), ${m.verified_events?.completions ?? 0} completions.`);
                                  } catch (err) {
                                    setActionError(typeof err === 'string' ? err : err?.message || 'Failed to load campaign metrics.');
                                  }
                                }}
                              >
                                Verified Metrics
                              </ActionButton>
                            </Stack>
                          </RowActionsMenu></TableCell>
                        </TableRow>
                      ))}
                      {(data?.display_campaigns || []).length === 0 && <TableRow><TableCell colSpan={5} align="center">No display campaigns.</TableCell></TableRow>}
                    </TableBody>
                  </Table>
                </TableContainer>
              </CardContent>
            </Card>
            <Card>
              <CardContent>
                <Typography variant="h6" sx={{ mb: 1 }}>Advertisement Invoices</Typography>
                <TableContainer>
                  <Table size="small">
                    <TableHead><TableRow><TableCell>Invoice #</TableCell><TableCell>Amount</TableCell><TableCell>Verified Evidence</TableCell><TableCell>Status</TableCell><TableCell>Action</TableCell></TableRow></TableHead>
                    <TableBody>
                      {(data?.invoices || []).map((inv) => (
                        <TableRow key={inv.id}>
                          <TableCell>{inv.invoice_number}</TableCell>
                          <TableCell sx={{ whiteSpace: 'nowrap' }}>{fMinorCurrency(inv.amount_minor, inv.currency)}</TableCell>
                          <TableCell>{inv.verified_impressions ?? 0} imp · {inv.verified_clicks ?? 0} clk · {inv.verified_completions ?? 0} cmp</TableCell>
                          <TableCell><StatusChip status={inv.status} /></TableCell>
                          <TableCell><RowActionsMenu>
                            {inv.status === 'issued' && (
                              <ActionButton
                                action="pay"
                                onClick={async () => {
                                  const ref = window.prompt('Enter payment reference (min 3 chars):');
                                  if (!ref || ref.trim().length < 3) return;
                                  try {
                                    await dispatch(markAdInvoicePaid({ id: inv.id, paymentReference: ref.trim() })).unwrap();
                                    setNotice(`Invoice ${inv.invoice_number} marked paid.`);
                                    await load();
                                  } catch (err) {
                                    setActionError(typeof err === 'string' ? err : err?.message || 'Failed to mark invoice paid.');
                                  }
                                }}
                              >
                                Mark Paid
                              </ActionButton>
                            )}
                          </RowActionsMenu></TableCell>
                        </TableRow>
                      ))}
                      {(data?.invoices || []).length === 0 && <TableRow><TableCell colSpan={5} align="center">No advertisement invoices.</TableCell></TableRow>}
                    </TableBody>
                  </Table>
                </TableContainer>
              </CardContent>
            </Card>
          </Stack>
        )}

        {tab === 'experiments' && (
          <Card>
            <CardContent>
              <TableContainer>
                <Table size="small">
                  <TableHead><TableRow><TableCell>Experiment</TableCell><TableCell>Region</TableCell><TableCell>Device</TableCell><TableCell>Split</TableCell><TableCell>Status</TableCell><TableCell>Action</TableCell></TableRow></TableHead>
                  <TableBody>
                    {(data?.homepage_experiments || []).map((e) => (
                      <TableRow key={e.id}>
                        <TableCell>{e.name}</TableCell>
                        <TableCell>{e.target_region}</TableCell>
                        <TableCell>{e.target_device}</TableCell>
                        <TableCell>{e.traffic_split_pct}%</TableCell>
                        <TableCell><StatusChip status={e.status} /></TableCell>
                        <TableCell><RowActionsMenu>
                          {e.status === 'draft' && (
                            <ActionButton
                              action="approve"
                              onClick={async () => {
                                try {
                                  await dispatch(approveAdExperiment(e.id)).unwrap();
                                  setNotice(`Experiment ${e.name} approved and activated.`);
                                  await load();
                                } catch (err) {
                                  setActionError(typeof err === 'string' ? err : err?.message || 'Failed to approve experiment.');
                                }
                              }}
                            >
                              Approve
                            </ActionButton>
                          )}
                        </RowActionsMenu></TableCell>
                      </TableRow>
                    ))}
                    {(data?.homepage_experiments || []).length === 0 && <TableRow><TableCell colSpan={6} align="center">No homepage experiments.</TableCell></TableRow>}
                  </TableBody>
                </Table>
              </TableContainer>
            </CardContent>
          </Card>
        )}
      </Stack>

      <EntityAnalyticsDrawer
        open={Boolean(analyticsTarget)}
        onClose={() => setAnalyticsTarget(null)}
        entityType={analyticsTarget?.type}
        entityId={analyticsTarget?.id}
        title={analyticsTarget?.title}
      />
    </DashboardContent>
  );
}
