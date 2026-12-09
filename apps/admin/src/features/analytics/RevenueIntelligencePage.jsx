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
  const buckets = [...new Set(seriesRows.map((r) => r.bucket))];
  const sumBucket = (bucket, type) =>
    seriesRows
      .filter((r) => r.bucket === bucket && (!type || r.purchase_type === type))
      .reduce((acc, r) => acc + Number(r.gross_minor || 0), 0) / 100;

  const totalCollected = seriesRows.reduce((acc, r) => acc + Number(r.gross_minor || 0), 0);

  return (
    <DashboardContent maxWidth="xl">
      <Stack spacing={3}>
        <Box>
          <Typography variant="h4">Revenue & Financial Intelligence</Typography>
          <Typography variant="body2" color="text.secondary">
            Verified SSLCOMMERZ collections, confirmed refunds, gateway fees, plan mix, and open AP/AR aging (BDT, Asia/Dhaka).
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
            onClick={() =>
              exportRowsToCsv(
                `revenue-${from}-to-${to}.csv`,
                ['Bucket', 'Purchase Type', 'Transactions', 'Gross BDT'],
                seriesRows.map((r) => [r.bucket, r.purchase_type, r.tx_count, (Number(r.gross_minor || 0) / 100).toFixed(2)]),
              )
            }
          >
            Export CSV
          </Button>
        </AnalyticsDateFilterBar>

        <Stack direction={{ xs: 'column', sm: 'row' }} spacing={2}>
          <AnalyticsKpiCard
            title="Gross Collected (Window)"
            value={formatBdtMinor(totalCollected)}
            badge="Verified"
            subtitle={
              data?.previous_period?.growth_pct !== null && data?.previous_period?.growth_pct !== undefined
                ? `Prior net: ${formatBdtMinor(data.previous_period.net_minor)} (${data.previous_period.growth_pct >= 0 ? '+' : ''}${data.previous_period.growth_pct}%)`
                : 'No prior window revenue'
            }
            loading={loading}
          />
          <AnalyticsKpiCard title="Confirmed Refunds" value={formatBdtMinor(data?.refund_total_minor ?? 0)} loading={loading} />
          <AnalyticsKpiCard title="Gateway Fees (Settled)" value={formatBdtMinor(data?.gateway_fees_minor ?? 0)} loading={loading} />
        </Stack>

        <AnalyticsSeriesChart
          title="Revenue Trend by Purchase Type (BDT)"
          subheader={`Granularity: ${granularity}`}
          type="bar"
          stacked
          loading={loading}
          categories={buckets}
          series={[
            { name: 'Subscription (BDT)', data: buckets.map((b) => sumBucket(b, 'subscription')) },
            { name: 'Pay-Per-View (BDT)', data: buckets.map((b) => sumBucket(b, 'pay_per_view')) },
          ]}
        />

        <Stack direction={{ xs: 'column', md: 'row' }} spacing={2}>
          <Card sx={{ flex: 1 }}>
            <CardContent>
              <Typography variant="h6" sx={{ mb: 1.5 }}>Revenue by Subscription Plan</Typography>
              <TableContainer>
                <Table size="small">
                  <TableHead><TableRow><TableCell>Plan</TableCell><TableCell>Purchases</TableCell><TableCell>Gross (BDT)</TableCell></TableRow></TableHead>
                  <TableBody>
                    {(data?.by_plan || []).map((p) => (
                      <TableRow key={p.plan_id}><TableCell>{p.plan_name}</TableCell><TableCell>{p.purchases}</TableCell><TableCell>{formatBdtMinor(p.gross_minor)}</TableCell></TableRow>
                    ))}
                    {(data?.by_plan || []).length === 0 && <TableRow><TableCell colSpan={3} align="center">No subscription purchases in window.</TableCell></TableRow>}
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
                  <TableHead><TableRow><TableCell>Type</TableCell><TableCell>Docs</TableCell><TableCell>Open Amount</TableCell></TableRow></TableHead>
                  <TableBody>
                    {(data?.ap_ar_aging || []).map((a, idx) => (
                      <TableRow key={`${a.doc_type}-${idx}`}><TableCell>{a.doc_type}</TableCell><TableCell>{a.doc_count}</TableCell><TableCell>{formatBdtMinor(a.open_minor)}</TableCell></TableRow>
                    ))}
                    {(data?.ap_ar_aging || []).length === 0 && <TableRow><TableCell colSpan={3} align="center">No open AP/AR balances.</TableCell></TableRow>}
                  </TableBody>
                </Table>
              </TableContainer>
            </CardContent>
          </Card>
        </Stack>
      </Stack>
    </DashboardContent>
  );
}
