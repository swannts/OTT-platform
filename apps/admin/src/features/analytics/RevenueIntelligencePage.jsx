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
import { DashboardContent } from 'src/layouts/dashboard';
import { analyticsHubApi } from './analyticsHub.api';
import {
  AnalyticsDateFilterBar,
  AnalyticsKpiCard,
  AnalyticsSeriesChart,
  exportRowsToCsv,
  formatBdtMinor,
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
  const [from, setFrom] = useState(() => new Date(Date.now() - 29 * 86400000).toISOString().slice(0, 10));
  const [to, setTo] = useState(() => new Date().toISOString().slice(0, 10));
  const [granularity, setGranularity] = useState('daily');
  const [data, setData] = useState(null);
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState('');

  const load = useCallback(async () => {
    setLoading(true);
    setError('');
    try {
      setData(await analyticsHubApi.revenue({ from, to, granularity }));
    } catch (err) {
      setError(err?.response?.data?.message || err?.message || 'Unable to load revenue intelligence.');
    } finally {
      setLoading(false);
    }
  }, [from, to, granularity]);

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
    .filter((row) => row.bucket === bucket && (!type || row.purchase_type === type))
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

        <Stack direction={{ xs: 'column', sm: 'row' }} spacing={2} flexWrap="wrap">
          <AnalyticsKpiCard title="Gross Collected (BDT)" value={formatBdtMinor(grossBdtMinor)} subtitle="Fulfilled payments in this window." loading={loading} />
          <AnalyticsKpiCard title="Refunds Executed (BDT)" value={formatBdtMinor(data?.refund_total_minor ?? 0)} subtitle="Confirmed refunds by execution date." loading={loading} />
          <AnalyticsKpiCard title="Net Cash Collected (BDT)" value={formatBdtMinor(netBdtMinor)} subtitle="Gross collections less executed refunds; may be negative." loading={loading} />
          <AnalyticsKpiCard title="Settled Net (BDT)" value={formatBdtMinor(data?.settled_net_minor ?? 0)} subtitle="Matched SSLCOMMERZ settlement lines by settlement date." loading={loading} />
          <AnalyticsKpiCard title="Settled Gateway Fees (BDT)" value={formatBdtMinor(data?.gateway_fees_minor ?? 0)} subtitle="Matched settlement lines only." loading={loading} />
          <AnalyticsKpiCard title="Recognized Revenue" value="Unavailable" subtitle={data?.recognized_revenue_status || 'Awaiting accounting policy.'} loading={loading} />
        </Stack>

        <Alert severity="info">
          Collections and refunds are cash-flow measures, separate from matched settlements. Recognized revenue is unavailable until an accounting policy is configured. Attributed revenue is reported separately by attribution and profitability analytics.
        </Alert>

        <AnalyticsSeriesChart
          title="Gross Collections by Purchase Type (BDT)"
          subheader={`Granularity: ${granularity}; foreign currencies are excluded from this chart.`}
          type="bar"
          stacked
          loading={loading}
          categories={buckets}
          series={[
            { name: 'Subscription (BDT)', data: buckets.map((bucket) => sumBucket(bucket, 'subscription')) },
            { name: 'Pay-Per-View (BDT)', data: buckets.map((bucket) => sumBucket(bucket, 'pay_per_view')) },
          ]}
        />

        <Stack direction={{ xs: 'column', md: 'row' }} spacing={2}>
          <Card sx={{ flex: 1 }}>
            <CardContent>
              <Typography variant="h6" sx={{ mb: 1.5 }}>Revenue by Subscription Plan (BDT)</Typography>
              <TableContainer>
                <Table size="small">
                  <TableHead><TableRow><TableCell>Plan</TableCell><TableCell>Purchases</TableCell><TableCell>Gross</TableCell></TableRow></TableHead>
                  <TableBody>
                    {bdtPlanRows.map((plan) => (
                      <TableRow key={`${plan.plan_id}-${plan.currency}`}><TableCell>{plan.plan_name}</TableCell><TableCell>{plan.purchases}</TableCell><TableCell>{formatBdtMinor(plan.gross_minor)}</TableCell></TableRow>
                    ))}
                    {bdtPlanRows.length === 0 && <TableRow><TableCell colSpan={3} align="center">No BDT subscription purchases in window.</TableCell></TableRow>}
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
                    {(data?.ap_ar_aging || []).map((row, idx) => (
                      <TableRow key={`${row.doc_type}-${row.currency}-${idx}`}><TableCell>{row.doc_type}</TableCell><TableCell>{row.currency}</TableCell><TableCell>{row.doc_count}</TableCell><TableCell>{formatCurrencyMinor(row.open_minor, row.currency)}</TableCell></TableRow>
                    ))}
                    {(data?.ap_ar_aging || []).length === 0 && <TableRow><TableCell colSpan={4} align="center">No open AP/AR balances.</TableCell></TableRow>}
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
                  {otherCurrencyRows.map((row) => (
                    <TableRow key={row.currency}>
                      <TableCell>{row.currency}</TableCell><TableCell>{row.transaction_count}</TableCell>
                      <TableCell>{formatCurrencyMinor(row.gross_minor, row.currency)}</TableCell>
                      <TableCell>{formatCurrencyMinor(row.refund_minor, row.currency)}</TableCell>
                      <TableCell>{formatCurrencyMinor(row.net_collected_minor, row.currency)}</TableCell>
                      <TableCell>{formatCurrencyMinor(row.settled_net_minor, row.currency)}</TableCell>
                    </TableRow>
                  ))}
                  {otherCurrencyRows.length === 0 && <TableRow><TableCell colSpan={6} align="center">No non-BDT collections, refunds or settlements in this window.</TableCell></TableRow>}
                </TableBody>
              </Table>
            </TableContainer>
          </CardContent>
        </Card>
      </Stack>
    </DashboardContent>
  );
}
