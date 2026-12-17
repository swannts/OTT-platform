'use client';

import { useCallback, useEffect, useState } from 'react';
import {
  Alert,
  Box,
  Button,
  Card,
  CardContent,
  MenuItem,
  Stack,
  Table,
  TableBody,
  TableCell,
  TableContainer,
  TableHead,
  TableRow,
  TextField,
  Typography,
} from '@mui/material';
import Grid from '@mui/material/Unstable_Grid2';
import { DashboardContent } from 'src/layouts/dashboard';
import { TableSkeletonRows } from 'src/components/skeletons';
import { useAppDispatch, useAppSelector } from 'src/store/hooks';
import { fetchRevenueIntelligence } from 'src/store/slices/analyticsSlice';
import {
  AnalyticsDateFilterBar,
  AnalyticsKpiCard,
  AnalyticsSeriesChart,
  exportRowsToCsv,
  formatBdtMinor,
  getDhakaDate,
  PresetWindowSelect,
} from './components/AnalyticsWidgets';

function formatCurrencyMinor(minor, currency) {
  if (minor === null || minor === undefined) return 'Unavailable';
  try {
    const formatter = new Intl.NumberFormat('en-BD', { style: 'currency', currency, currencyDisplay: 'code' });
    const fractionDigits = formatter.resolvedOptions().maximumFractionDigits;
    return formatter.format(Number(minor) / (10 ** fractionDigits));
  } catch {
    return `${currency} ${minor} minor units`;
  }
}

export function RevenueIntelligencePage() {
  const dispatch = useAppDispatch();
  const { data, loading, error } = useAppSelector((state) => state.analytics.revenue);
  const [from, setFrom] = useState(() => getDhakaDate(-29));
  const [to, setTo] = useState(() => getDhakaDate(0));
  const [granularity, setGranularity] = useState('daily');

  const load = useCallback(
    () => dispatch(fetchRevenueIntelligence({ from, to, granularity })),
    [dispatch, from, to, granularity]
  );

  useEffect(() => {
    const id = setTimeout(() => { load(); }, 0);
    return () => clearTimeout(id);
  }, [load]);

  const seriesRows = data?.series || [];
  const bdtSeriesRows = seriesRows.filter((row) => row.currency === 'BDT');
  const otherCurrencyTotals = new Map();
  (data?.collected_by_currency || []).filter((row) => row.currency !== 'BDT').forEach((row) => {
    otherCurrencyTotals.set(row.currency, { ...row, settled_net_minor: 0 });
  });
  (data?.settlements_by_currency || []).filter((row) => row.currency !== 'BDT').forEach((row) => {
    const current = otherCurrencyTotals.get(row.currency) || {
      currency: row.currency, transaction_count: 0, gross_minor: 0, refund_minor: 0, net_collected_minor: 0,
    };
    otherCurrencyTotals.set(row.currency, { ...current, settled_net_minor: Number(row.net_minor || 0) });
  });
  const otherCurrencyRows = [...otherCurrencyTotals.values()];
  const bdtPlanRows = (data?.by_plan || []).filter((row) => row.currency === 'BDT');
  const buckets = [...new Set(bdtSeriesRows.map((row) => row.bucket))];
  const grossBdtMinor = bdtSeriesRows.reduce((total, row) => total + Number(row.gross_minor || 0), 0);
  const netBdtMinor = grossBdtMinor - Number(data?.refund_total_minor || 0);
  const sumBucket = (bucket, type) => bdtSeriesRows
    .filter((row) => row.bucket === bucket && (!type || (type === 'ppv' ? (row.purchase_type === 'ppv' || row.purchase_type === 'pay_per_view') : row.purchase_type === type)))
    .reduce((total, row) => total + Number(row.gross_minor || 0), 0) / 100;

  return (
    <DashboardContent maxWidth="xl">
      <Stack spacing={3}>
        <Box>
          <Typography variant="h4">Revenue & Financial Intelligence</Typography>
          <Typography variant="body2" color="text.secondary">
            BDT is reported separately from historical foreign-currency transactions. All dates use Asia/Dhaka.
          </Typography>
        </Box>

        {error && <Alert severity="error">{error}</Alert>}

        <AnalyticsDateFilterBar from={from} to={to} onFromChange={setFrom} onToChange={setTo} onRefresh={load}>
          <PresetWindowSelect onSelect={(f, t) => { setFrom(f); setTo(t); }} />
          <TextField select size="small" label="Granularity" value={granularity} onChange={(e) => setGranularity(e.target.value)} sx={{ minWidth: 130 }}>
            <MenuItem value="daily">Daily</MenuItem>
            <MenuItem value="weekly">Weekly</MenuItem>
            <MenuItem value="monthly">Monthly</MenuItem>
          </TextField>
          <Button
            size="small"
            variant="outlined"
            disabled={!seriesRows.length}
            onClick={() => exportRowsToCsv(
              `revenue-${from}-to-${to}.csv`,
              ['Bucket', 'Purchase Type', 'Currency', 'Transactions', 'Gross Amount', 'Gross Minor Units'],
              seriesRows.map((row) => [row.bucket, row.purchase_type, row.currency, row.tx_count, formatCurrencyMinor(row.gross_minor, row.currency), row.gross_minor]),
            )}
          >
            Export CSV
          </Button>
        </AnalyticsDateFilterBar>

        <Box
          sx={{
            display: 'grid',
            gridTemplateColumns: {
              xs: '1fr',
              sm: 'repeat(2, minmax(0, 1fr))',
              md: 'repeat(3, minmax(0, 1fr))',
              xl: 'repeat(6, minmax(0, 1fr))',
            },
            gap: 2,
            alignItems: 'stretch',
          }}
        >
          <AnalyticsKpiCard
            title="Gross Collected (৳)"
            value={formatBdtMinor(grossBdtMinor)}
            deltaPct={data?.previous_period?.gross_growth_pct ?? data?.previous_period?.growth_pct}
            subtitle="Fulfilled payments in this window."
            loading={loading}
          />
          <AnalyticsKpiCard title="Refunds Executed (৳)" value={formatBdtMinor(data?.refund_total_minor ?? 0)} subtitle="Confirmed refunds by execution date." loading={loading} />
          <AnalyticsKpiCard
            title="Net Cash Collected (৳)"
            value={formatBdtMinor(netBdtMinor)}
            deltaPct={data?.previous_period?.net_growth_pct}
            subtitle="Gross collections less executed refunds."
            loading={loading}
          />
          <AnalyticsKpiCard title="Settled Net (৳)" value={formatBdtMinor(data?.settled_net_minor ?? 0)} subtitle={`Gateway fees: ${formatBdtMinor(data?.gateway_fees_minor ?? 0)}`} loading={loading} />
          <AnalyticsKpiCard
            title="Recognized Revenue (GL)"
            value={
              data?.recognized_revenue_minor !== null && data?.recognized_revenue_minor !== undefined
                ? formatBdtMinor(data.recognized_revenue_minor)
                : 'Unavailable'
            }
            subtitle={data?.recognized_revenue_status || 'Posted GL revenue accounts (4xxx).'}
            loading={loading}
          />
          <AnalyticsKpiCard
            title="Paid vs Unpaid Expenses"
            value={data ? formatBdtMinor(data.paid_expenses_minor ?? 0) : 'Unavailable'}
            subtitle={`Approved unpaid: ${data ? formatBdtMinor(data.approved_unpaid_expenses_minor ?? 0) : '—'} · Ad paid: ${data ? formatBdtMinor(data.ad_paid_revenue_minor ?? 0) : '—'}`}
            loading={loading}
          />
        </Box>

        <Alert severity="info">
          Collections and refunds are cash-flow measures, separate from matched SSLCOMMERZ settlements and posted GL recognized revenue.
        </Alert>

        <AnalyticsSeriesChart
          title="Gross Collections by Purchase Type (৳)"
          subheader={`Granularity: ${granularity}; foreign currencies are excluded from this chart.`}
          type="bar"
          stacked
          allowTypeSwitch
          loading={loading}
          categories={buckets}
          valueFormatter={(v) => `৳${Number(v).toLocaleString('en-BD')}`}
          series={[
            { name: 'Subscription (৳)', data: buckets.map((bucket) => sumBucket(bucket, 'subscription')) },
            { name: 'Pay-Per-View (৳)', data: buckets.map((bucket) => sumBucket(bucket, 'ppv')) },
          ]}
        />

        {(() => {
          const refundMap = new Map((data?.refund_series || []).map((r) => [r.bucket, Number(r.refund_minor || 0) / 100]));
          const settleMap = new Map((data?.settlement_series || []).map((r) => [r.bucket, r]));
          const allBuckets = [...new Set([...buckets, ...refundMap.keys(), ...settleMap.keys()])].sort();
          const payStates = (data?.payment_status_breakdown || []).filter((r) => r.currency === 'BDT');
          const expenses = data?.expense_by_category || [];
          const apAr = (data?.ap_ar_aging || []).filter((r) => r.currency === 'BDT');
          return (
            <Grid container spacing={3}>
              <Grid xs={12} lg={6}>
                <AnalyticsSeriesChart
                  title="Net Cash, Refunds & Settled Revenue Trend (৳)"
                  subheader="Gross collections, executed refunds, and matched SSLCOMMERZ settlements"
                  type="line"
                  allowTypeSwitch
                  loading={loading}
                  categories={allBuckets}
                  valueFormatter={(v) => `৳${Number(v).toLocaleString('en-BD')}`}
                  series={[
                    { name: 'Gross Collected', data: allBuckets.map((b) => sumBucket(b)) },
                    { name: 'Executed Refunds', data: allBuckets.map((b) => refundMap.get(b) || 0) },
                    { name: 'Settled Net', data: allBuckets.map((b) => Number(settleMap.get(b)?.net_minor || 0) / 100) },
                    { name: 'Gateway Fees', data: allBuckets.map((b) => Number(settleMap.get(b)?.fee_minor || 0) / 100) },
                  ]}
                />
              </Grid>
              <Grid xs={12} lg={6}>
                <AnalyticsSeriesChart
                  title="Revenue by Subscription Plan (৳)"
                  subheader="Distribution of fulfilled subscription revenue"
                  type="donut"
                  loading={loading}
                  categories={bdtPlanRows.map((p) => p.plan_name)}
                  valueFormatter={(v) => `৳${Number(v).toLocaleString('en-BD')}`}
                  series={bdtPlanRows.map((p) => Number(p.gross_minor || 0) / 100)}
                />
              </Grid>
              <Grid xs={12} lg={4}>
                <AnalyticsSeriesChart
                  title="Payment Fulfillment Status (৳)"
                  subheader="Fulfilled vs unfulfilled attempts"
                  type="donut"
                  loading={loading}
                  categories={payStates.map((s) => `${s.gateway} (${s.state})`)}
                  series={payStates.map((s) => Number(s.total || 0))}
                />
              </Grid>
              <Grid xs={12} lg={4}>
                <AnalyticsSeriesChart
                  title="Approved & Paid Expenses by Category (৳)"
                  subheader="Operating expense claims in selected window"
                  type="bar"
                  horizontal
                  loading={loading}
                  categories={expenses.map((e) => `${e.category} (${e.status})`)}
                  valueFormatter={(v) => `৳${Number(v).toLocaleString('en-BD')}`}
                  series={[{ name: 'Amount (৳)', data: expenses.map((e) => Number(e.amount_minor || 0) / 100) }]}
                />
              </Grid>
              <Grid xs={12} lg={4}>
                <AnalyticsSeriesChart
                  title="Open AP / AR Aging (৳)"
                  subheader="Unsettled payable & receivable documents"
                  type="bar"
                  loading={loading}
                  categories={apAr.map((a) => a.doc_type.toUpperCase())}
                  valueFormatter={(v) => `৳${Number(v).toLocaleString('en-BD')}`}
                  series={[{ name: 'Open Amount (৳)', data: apAr.map((a) => Number(a.open_minor || 0) / 100) }]}
                />
              </Grid>
            </Grid>
          );
        })()}

        <Stack direction={{ xs: 'column', md: 'row' }} spacing={2}>
          <Card sx={{ flex: 1 }}>
            <CardContent>
              <Typography variant="h6" sx={{ mb: 1.5 }}>Revenue by Subscription Plan (৳)</Typography>
              <TableContainer>
                <Table size="small">
                  <TableHead><TableRow><TableCell>Plan</TableCell><TableCell>Purchases</TableCell><TableCell>Gross</TableCell></TableRow></TableHead>
                  <TableBody>
                    {loading ? (
                      <TableSkeletonRows columns={3} rows={5} hasAction={false} />
                    ) : bdtPlanRows.length === 0 ? (
                      <TableRow><TableCell colSpan={3} align="center">No BDT subscription purchases in window.</TableCell></TableRow>
                    ) : (
                      bdtPlanRows.map((plan) => (
                        <TableRow key={`${plan.plan_id}-${plan.currency}`}><TableCell>{plan.plan_name}</TableCell><TableCell>{plan.purchases}</TableCell><TableCell>{formatBdtMinor(plan.gross_minor)}</TableCell></TableRow>
                      ))
                    )}
                  </TableBody>
                </Table>
              </TableContainer>
            </CardContent>
          </Card>

          <Card sx={{ flex: 1 }}>
            <CardContent>
              <Typography variant="h6" sx={{ mb: 1.5 }}>Open AP / AR Aging</Typography>
              <TableContainer>
                <Table size="small">
                  <TableHead><TableRow><TableCell>Type</TableCell><TableCell>Currency</TableCell><TableCell>Docs</TableCell><TableCell>Open Amount</TableCell></TableRow></TableHead>
                  <TableBody>
                    {loading ? (
                      <TableSkeletonRows columns={4} rows={5} hasAction={false} />
                    ) : (data?.ap_ar_aging || []).length === 0 ? (
                      <TableRow><TableCell colSpan={4} align="center">No open AP/AR balances.</TableCell></TableRow>
                    ) : (
                      (data?.ap_ar_aging || []).map((row, idx) => (
                        <TableRow key={`${row.doc_type}-${row.currency}-${idx}`}><TableCell>{row.doc_type}</TableCell><TableCell>{row.currency}</TableCell><TableCell>{row.doc_count}</TableCell><TableCell>{formatCurrencyMinor(row.open_minor, row.currency)}</TableCell></TableRow>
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
            <Typography variant="h6" sx={{ mb: 1 }}>Historical collections in other currencies</Typography>
            <Typography variant="body2" color="text.secondary" sx={{ mb: 1.5 }}>
              Kept separate from BDT totals and converted only for display using each row’s own currency code.
            </Typography>
            <TableContainer>
              <Table size="small">
                <TableHead><TableRow><TableCell>Currency</TableCell><TableCell>Transactions</TableCell><TableCell>Gross</TableCell><TableCell>Refunds</TableCell><TableCell>Net collected</TableCell><TableCell>Settled net</TableCell></TableRow></TableHead>
                <TableBody>
                  {loading ? (
                    <TableSkeletonRows columns={6} rows={5} hasAction={false} />
                  ) : otherCurrencyRows.length === 0 ? (
                    <TableRow><TableCell colSpan={6} align="center">No non-BDT collections, refunds or settlements in this window.</TableCell></TableRow>
                  ) : (
                    otherCurrencyRows.map((row) => (
                      <TableRow key={row.currency}>
                        <TableCell>{row.currency}</TableCell><TableCell>{row.transaction_count}</TableCell>
                        <TableCell>{formatCurrencyMinor(row.gross_minor, row.currency)}</TableCell>
                        <TableCell>{formatCurrencyMinor(row.refund_minor, row.currency)}</TableCell>
                        <TableCell>{formatCurrencyMinor(row.net_collected_minor, row.currency)}</TableCell>
                        <TableCell>{formatCurrencyMinor(row.settled_net_minor, row.currency)}</TableCell>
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
