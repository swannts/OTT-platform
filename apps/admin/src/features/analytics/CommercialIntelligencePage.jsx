'use client';

import { useCallback, useEffect, useState } from 'react';
import {
  Alert,
  Box,
  Card,
  CardContent,
  Stack,
  Table,
  TableBody,
  TableCell,
  TableContainer,
  TableHead,
  TableRow,
  Typography,
} from '@mui/material';
import Grid from '@mui/material/Unstable_Grid2';
import { DashboardContent } from 'src/layouts/dashboard';
import { TableSkeletonRows } from 'src/components/skeletons';
import { StatusChip } from 'src/components/status';
import { useAppDispatch, useAppSelector } from 'src/store/hooks';
import { fetchCommercialIntelligence } from 'src/store/slices/analyticsSlice';
import {
  AnalyticsDateFilterBar,
  AnalyticsKpiCard,
  AnalyticsSeriesChart,
  formatBdtMinor,
  getDhakaDate,
  PresetWindowSelect,
} from './components/AnalyticsWidgets';

function formatCurrencyMinor(minor, currency) {
  if (minor === null || minor === undefined) return 'Unavailable';
  const code = currency || 'BDT';
  if (code === 'BDT') return formatBdtMinor(minor);
  try {
    return new Intl.NumberFormat('en-BD', { style: 'currency', currency: code, currencyDisplay: 'code' }).format(Number(minor) / 100);
  } catch {
    return `${code} ${(Number(minor) / 100).toFixed(2)}`;
  }
}

export function CommercialIntelligencePage() {
  const dispatch = useAppDispatch();
  const { data, loading, error } = useAppSelector((state) => state.analytics.commercial);
  const [from, setFrom] = useState(() => getDhakaDate(-29));
  const [to, setTo] = useState(() => getDhakaDate(0));

  const load = useCallback(
    () => dispatch(fetchCommercialIntelligence({ from, to })),
    [dispatch, from, to]
  );

  useEffect(() => {
    const id = setTimeout(() => { load(); }, 0);
    return () => clearTimeout(id);
  }, [load]);

  const royaltySummary = data?.royalty_summary || [];
  const totalRoyaltyBdtMinor = royaltySummary
    .filter((r) => r.currency === 'BDT')
    .reduce((s, r) => s + Number(r.total_minor || 0), 0);
  const adCampaigns = data?.ad_campaigns || [];
  const adInvoices = data?.ad_invoices_summary || [];
  const totalAdBilledMinor = adInvoices
    .filter((i) => i.currency === 'BDT')
    .reduce((s, i) => s + Number(i.amount_minor || 0), 0);
  const royaltyTrend = data?.royalty_trend || [];
  const periods = [...new Set(royaltyTrend.map((r) => r.period))].sort();
  const pipeline = data?.acquisition_pipeline || [];

  return (
    <DashboardContent maxWidth="xl">
      <Stack spacing={3}>
        <Box>
          <Typography variant="h4">Commercial, Licensor & Advertising Intelligence</Typography>
          <Typography variant="body2" color="text.secondary">
            Royalty obligations, expiring rights contracts, consent-verified advertising events, acquisition pipeline, and partner commissions.
          </Typography>
        </Box>

        {error && <Alert severity="error">{error}</Alert>}

        <AnalyticsDateFilterBar from={from} to={to} onFromChange={setFrom} onToChange={setTo} onRefresh={load}>
          <PresetWindowSelect onSelect={(f, t) => { setFrom(f); setTo(t); }} />
        </AnalyticsDateFilterBar>

        <Stack direction={{ xs: 'column', sm: 'row' }} spacing={2} flexWrap="wrap">
          <AnalyticsKpiCard title="Royalty Net Payable (৳)" value={formatBdtMinor(totalRoyaltyBdtMinor)} loading={loading} color="primary" />
          <AnalyticsKpiCard title="Ad Invoices Billed (৳)" value={formatBdtMinor(totalAdBilledMinor)} loading={loading} color="success" />
          <AnalyticsKpiCard title="Active Ad Campaigns" value={adCampaigns.length} loading={loading} />
          <AnalyticsKpiCard title="Contracts Expiring (60d)" value={(data?.expiring_contracts || []).length} loading={loading} color="warning" />
        </Stack>

        <Grid container spacing={3}>
          <Grid xs={12} lg={6}>
            <AnalyticsSeriesChart
              title="Royalty Obligations by Period (৳)"
              subheader="Eligible revenue vs net payable royalty"
              type="bar"
              allowTypeSwitch
              loading={loading}
              categories={periods}
              valueFormatter={(v) => `৳${Number(v).toLocaleString('en-BD')}`}
              series={[
                {
                  name: 'Eligible Revenue',
                  data: periods.map((p) => royaltyTrend.filter((r) => r.period === p).reduce((s, r) => s + Number(r.eligible_minor || 0), 0) / 100),
                },
                {
                  name: 'Net Payable',
                  data: periods.map((p) => royaltyTrend.filter((r) => r.period === p).reduce((s, r) => s + Number(r.net_payable_minor || 0), 0) / 100),
                },
              ]}
            />
          </Grid>
          <Grid xs={12} lg={6}>
            <AnalyticsSeriesChart
              title="Ad Campaign Budgets (৳)"
              subheader="Total vs daily campaign budgets"
              type="bar"
              horizontal
              loading={loading}
              categories={adCampaigns.filter((c) => c.currency === 'BDT').map((c) => c.name)}
              valueFormatter={(v) => `৳${Number(v).toLocaleString('en-BD')}`}
              series={[
                {
                  name: 'Total Budget',
                  data: adCampaigns.filter((c) => c.currency === 'BDT').map((c) => Number(c.budget_minor || 0) / 100),
                },
                {
                  name: 'Daily Budget',
                  data: adCampaigns.filter((c) => c.currency === 'BDT').map((c) => Number(c.daily_budget_minor || 0) / 100),
                },
              ]}
            />
          </Grid>
          <Grid xs={12} lg={6}>
            <AnalyticsSeriesChart
              title="Content Acquisition Pipeline"
              subheader="Opportunities by negotiation stage"
              type="bar"
              horizontal
              loading={loading}
              categories={pipeline.map((p) => p.stage)}
              series={[{ name: 'Opportunities', data: pipeline.map((p) => Number(p.total || 0)) }]}
            />
          </Grid>
          <Grid xs={12} lg={6}>
            <AnalyticsSeriesChart
              title="Ad Delivery Events (Consent-Verified vs Unverified)"
              type="bar"
              loading={loading}
              categories={[...new Set((data?.ad_events || []).map((e) => e.event_type))]}
              series={[
                {
                  name: 'Consent Verified',
                  data: [...new Set((data?.ad_events || []).map((e) => e.event_type))].map((t) =>
                    Number((data?.ad_events || []).find((e) => e.event_type === t && e.consent_verified)?.total || 0)),
                },
                {
                  name: 'Unverified',
                  data: [...new Set((data?.ad_events || []).map((e) => e.event_type))].map((t) =>
                    Number((data?.ad_events || []).find((e) => e.event_type === t && !e.consent_verified)?.total || 0)),
                },
              ]}
            />
          </Grid>
        </Grid>

        <Stack direction={{ xs: 'column', md: 'row' }} spacing={2}>
          <Card sx={{ flex: 1 }}>
            <CardContent>
              <Typography variant="h6" sx={{ mb: 1.5 }}>Royalty Statement Summary</Typography>
              <TableContainer>
                <Table size="small">
                  <TableHead><TableRow><TableCell>Status</TableCell><TableCell>Currency</TableCell><TableCell>Statements</TableCell><TableCell>Net Payable</TableCell></TableRow></TableHead>
                  <TableBody>
                    {loading ? (
                      <TableSkeletonRows columns={4} rows={5} hasAction={false} statusCol={0} />
                    ) : royaltySummary.length === 0 ? (
                      <TableRow><TableCell colSpan={4} align="center">No royalty statements.</TableCell></TableRow>
                    ) : (
                      royaltySummary.map((r, idx) => (
                        <TableRow key={`${r.status}-${r.currency || 'BDT'}-${idx}`}><TableCell><StatusChip status={r.status} /></TableCell><TableCell>{r.currency || 'BDT'}</TableCell><TableCell>{r.statements}</TableCell><TableCell>{formatCurrencyMinor(r.total_minor, r.currency)}</TableCell></TableRow>
                      ))
                    )}
                  </TableBody>
                </Table>
              </TableContainer>
            </CardContent>
          </Card>

          <Card sx={{ flex: 1 }}>
            <CardContent>
              <Typography variant="h6" sx={{ mb: 1.5 }}>Partner Commission Terms</Typography>
              <TableContainer>
                <Table size="small">
                  <TableHead><TableRow><TableCell>Partner</TableCell><TableCell>Type</TableCell><TableCell>Rate / Fixed</TableCell><TableCell>Status</TableCell></TableRow></TableHead>
                  <TableBody>
                    {loading ? (
                      <TableSkeletonRows columns={4} rows={5} hasAction={false} statusCol={3} />
                    ) : (data?.partner_commissions || []).length === 0 ? (
                      <TableRow><TableCell colSpan={4} align="center">No partner commissions.</TableCell></TableRow>
                    ) : (
                      (data?.partner_commissions || []).map((c, idx) => (
                        <TableRow key={`${c.partner_name}-${idx}`}>
                          <TableCell>{c.partner_name}</TableCell>
                          <TableCell>{c.commission_type}</TableCell>
                          <TableCell>{c.rate_bps ? `${(Number(c.rate_bps) / 100).toFixed(2)}%` : formatCurrencyMinor(c.fixed_minor, c.currency)}</TableCell>
                          <TableCell><StatusChip status={c.status} /></TableCell>
                        </TableRow>
                      ))
                    )}
                  </TableBody>
                </Table>
              </TableContainer>
            </CardContent>
          </Card>
        </Stack>

        <Card>
          <CardContent>
            <Typography variant="h6" sx={{ mb: 1.5 }}>Rights Contracts Expiring Within 60 Days</Typography>
            <TableContainer>
              <Table size="small">
                <TableHead><TableRow><TableCell>ID</TableCell><TableCell>Licensor</TableCell><TableCell>Content</TableCell><TableCell>Starts</TableCell><TableCell>Ends</TableCell><TableCell>Status</TableCell></TableRow></TableHead>
                <TableBody>
                  {loading ? (
                    <TableSkeletonRows columns={6} rows={5} hasAction={false} statusCol={5} />
                  ) : (data?.expiring_contracts || []).length === 0 ? (
                    <TableRow><TableCell colSpan={6} align="center">No contracts expiring in the next 60 days.</TableCell></TableRow>
                  ) : (
                    (data?.expiring_contracts || []).map((c) => (
                      <TableRow key={c.id}>
                        <TableCell>{c.contract_reference || c.id}</TableCell>
                        <TableCell>{c.licensor || '—'}</TableCell>
                        <TableCell>{c.content_type} #{c.content_id}</TableCell>
                        <TableCell>{c.rights_start_date}</TableCell>
                        <TableCell>{c.rights_end_date}</TableCell>
                        <TableCell><StatusChip status={c.status} /></TableCell>
                      </TableRow>
                    ))
                  )}
                </TableBody>
              </Table>
            </TableContainer>
          </CardContent>
        </Card>
      </Stack>
    </DashboardContent>
  );
}
