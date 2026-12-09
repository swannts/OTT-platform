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
import { analyticsHubApi } from './analyticsHub.api';
import {
  AnalyticsDateFilterBar,
  AnalyticsKpiCard,
  AnalyticsSeriesChart,
  formatBdtMinor,
  PresetWindowSelect,
} from './components/AnalyticsWidgets';

export function SubscriberIntelligencePage() {
  const [from, setFrom] = useState(() => new Date(Date.now() - 29 * 86400000).toISOString().slice(0, 10));
  const [to, setTo] = useState(() => new Date().toISOString().slice(0, 10));
  const [data, setData] = useState(null);
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState('');

  const load = useCallback(async () => {
    setLoading(true);
    setError('');
    try {
      setData(await analyticsHubApi.subscribers({ from, to }));
    } catch (err) {
      setError(err?.response?.data?.message || err?.message || 'Unable to load subscriber intelligence.');
    } finally {
      setLoading(false);
    }
  }, [from, to]);

  useEffect(() => {
    const id = setTimeout(() => { load(); }, 0);
    return () => clearTimeout(id);
  }, [load]);

  const plans = data?.plan_distribution || [];

  return (
    <DashboardContent maxWidth="xl">
      <Stack spacing={3}>
        <Box>
          <Typography variant="h4">Subscription & Lifecycle Intelligence</Typography>
          <Typography variant="body2" color="text.secondary">
            Bangladesh prepaid subscription lifecycle: paid vs governed complimentary vs trial access, plan distribution, and coupon redemptions.
          </Typography>
        </Box>

        {error && <Alert severity="error">{error}</Alert>}

        <AnalyticsDateFilterBar from={from} to={to} onFromChange={setFrom} onToChange={setTo} onRefresh={load}>
          <PresetWindowSelect onSelect={(f, t) => { setFrom(f); setTo(t); }} />
        </AnalyticsDateFilterBar>

        <Stack direction={{ xs: 'column', sm: 'row' }} spacing={2} flexWrap="wrap">
          <AnalyticsKpiCard title="Active Paid Users" value={data?.summary?.active_paid_unique_users ?? 0} loading={loading} />
          <AnalyticsKpiCard title="Complimentary Users" value={data?.summary?.active_complimentary_users ?? 0} loading={loading} />
          <AnalyticsKpiCard title="Trial Users" value={data?.summary?.active_trial_users ?? 0} loading={loading} />
          <AnalyticsKpiCard
            title="Renewal Rate"
            value={data?.summary?.renewal_rate_pct !== null && data?.summary?.renewal_rate_pct !== undefined ? `${data.summary.renewal_rate_pct}%` : 'Unavailable'}
            subtitle={`Expiries: ${data?.summary?.eligible_expiries ?? 0}`}
            loading={loading}
          />
          <AnalyticsKpiCard
            title="ARPU (Window)"
            value={data?.summary?.arpu_minor !== null && data?.summary?.arpu_minor !== undefined ? formatBdtMinor(data.summary.arpu_minor) : 'Unavailable'}
            subtitle={`Paying users: ${data?.summary?.paying_users_in_window ?? 0}`}
            loading={loading}
          />
        </Stack>

        <Grid container spacing={3}>
          <Grid xs={12} lg={7}>
            <AnalyticsSeriesChart
              title="Daily Subscription Starts (Paid vs Complimentary vs Trial)"
              subheader="Authoritative prepaid & governed entitlement starts in Asia/Dhaka"
              type="bar"
              stacked
              allowTypeSwitch
              loading={loading}
              categories={(data?.daily_growth || []).map((r) => r.metric_date)}
              series={[
                { name: 'Paid Starts', data: (data?.daily_growth || []).map((r) => Number(r.paid_starts || 0)) },
                { name: 'Governed Complimentary', data: (data?.daily_growth || []).map((r) => Number(r.governed_starts || 0)) },
                { name: 'Trial Starts', data: (data?.daily_growth || []).map((r) => Number(r.trial_starts || 0)) },
              ]}
            />
          </Grid>
          <Grid xs={12} lg={5}>
            <AnalyticsSeriesChart
              title="Active Subscription Plan Distribution"
              subheader="Distinct active subscriptions per plan"
              type="donut"
              loading={loading}
              categories={plans.map((p) => p.plan_name)}
              series={plans.map((p) => Number(p.active_count || 0))}
            />
          </Grid>
          <Grid xs={12} lg={6}>
            <AnalyticsSeriesChart
              title="Monthly Subscription ARPU Trend (BDT)"
              subheader="Average revenue per paying subscriber per month"
              type="line"
              allowTypeSwitch
              loading={loading}
              categories={(data?.arpu_trend || []).map((r) => r.month)}
              valueFormatter={(v) => `BDT ${Number(v).toLocaleString('en-BD')}`}
              series={[
                { name: 'ARPU (BDT)', data: (data?.arpu_trend || []).map((r) => Number(r.arpu_minor || 0) / 100) },
              ]}
            />
          </Grid>
          <Grid xs={12} lg={6}>
            <AnalyticsSeriesChart
              title="Subscription Status Breakdown"
              subheader="Paid vs governed complimentary vs trial accounts"
              type="bar"
              loading={loading}
              categories={(data?.status_breakdown || []).map((r) => r.status)}
              series={[
                { name: 'Paid', data: (data?.status_breakdown || []).map((r) => Number(r.paid_count || 0)) },
                { name: 'Governed', data: (data?.status_breakdown || []).map((r) => Number(r.governed_count || 0)) },
                { name: 'Trial', data: (data?.status_breakdown || []).map((r) => Number(r.trial_count || 0)) },
              ]}
            />
          </Grid>
        </Grid>

        <Card>
          <CardContent>
            <Typography variant="h6" sx={{ mb: 1.5 }}>Subscription Status Breakdown (Paid vs Governed vs Trial)</Typography>
            <TableContainer>
              <Table size="small">
                <TableHead><TableRow><TableCell>Status</TableCell><TableCell>Paid</TableCell><TableCell>Governed Complimentary</TableCell><TableCell>Trial</TableCell></TableRow></TableHead>
                <TableBody>
                  {(data?.status_breakdown || []).map((row) => (
                    <TableRow key={row.status}>
                      <TableCell>{row.status}</TableCell>
                      <TableCell>{row.paid_count}</TableCell>
                      <TableCell>{row.governed_count}</TableCell>
                      <TableCell>{row.trial_count}</TableCell>
                    </TableRow>
                  ))}
                  {(data?.status_breakdown || []).length === 0 && <TableRow><TableCell colSpan={4} align="center">No subscription rows found.</TableCell></TableRow>}
                </TableBody>
              </Table>
            </TableContainer>
          </CardContent>
        </Card>
      </Stack>
    </DashboardContent>
  );
}
