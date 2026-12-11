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
import { useAppDispatch, useAppSelector } from 'src/store/hooks';
import { fetchSubscriberIntelligence } from 'src/store/slices/analyticsSlice';
import {
  AnalyticsDateFilterBar,
  AnalyticsKpiCard,
  AnalyticsSeriesChart,
  formatBdtMinor,
  getDhakaDate,
  PresetWindowSelect,
} from './components/AnalyticsWidgets';

export function SubscriberIntelligencePage() {
  const dispatch = useAppDispatch();
  const { data, loading, error } = useAppSelector((state) => state.analytics.subscribers);
  const [from, setFrom] = useState(() => getDhakaDate(-29));
  const [to, setTo] = useState(() => getDhakaDate(0));

  const load = useCallback(
    () => dispatch(fetchSubscriberIntelligence({ from, to })),
    [dispatch, from, to]
  );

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
            title="Renewal / Churn Rate"
            value={
              data?.summary?.renewal_rate_pct !== null && data?.summary?.renewal_rate_pct !== undefined
                ? `${data.summary.renewal_rate_pct}% / ${data.summary.churn_rate_pct ?? 0}%`
                : 'Unavailable'
            }
            subtitle={`Expiries: ${data?.summary?.eligible_expiries ?? 0}`}
            loading={loading}
          />
          <AnalyticsKpiCard
            title="ARPU (Refund-Adjusted)"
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
              title="Monthly Subscription ARPU Trend (৳)"
              subheader="Average revenue per paying subscriber per month"
              type="line"
              allowTypeSwitch
              loading={loading}
              categories={(data?.arpu_trend || []).map((r) => r.month)}
              valueFormatter={(v) => `৳${Number(v).toLocaleString('en-BD')}`}
              series={[
                { name: 'ARPU (৳)', data: (data?.arpu_trend || []).map((r) => Number(r.arpu_minor || 0) / 100) },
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

        {(() => {
          const matrix = data?.cohort_retention_matrix || [];
          const maxOffset = Math.max(0, ...matrix.flatMap((c) => (c.months || []).map((m) => Number(m.month_offset || 0))));
          const monthLabels = Array.from({ length: maxOffset + 1 }, (_, i) => `M+${i}`);
          const heatSeries = matrix.map((c) => ({
            name: `${c.cohort_month} (n=${c.initial_users})`,
            data: monthLabels.map((lbl, idx) => {
              const cell = (c.months || []).find((m) => Number(m.month_offset) === idx);
              return { x: lbl, y: cell && cell.mature !== false && cell.retention_pct !== null ? Number(cell.retention_pct) : 0 };
            }),
          }));
          return (
            <Stack spacing={3}>
              <AnalyticsSeriesChart
                title="Monthly Subscriber Cohort Retention Matrix (%)"
                subheader="Distinct paid subscribers retained in each subsequent calendar month (Asia/Dhaka)"
                type="heatmap"
                height={Math.max(240, matrix.length * 42 + 90)}
                loading={loading}
                categories={monthLabels}
                series={matrix.length > 0 ? heatSeries : []}
                valueFormatter={(v) => `${Number(v).toFixed(1)}%`}
              />
              {matrix.length > 0 && (
                <Card>
                  <CardContent>
                    <Typography variant="h6" sx={{ mb: 1.5 }}>Cohort Retention Detail (Mature vs Immature Months)</Typography>
                    <TableContainer>
                      <Table size="small">
                        <TableHead>
                          <TableRow>
                            <TableCell>Cohort Month</TableCell>
                            <TableCell>Initial Paid Users</TableCell>
                            {monthLabels.map((lbl) => <TableCell key={lbl} align="right">{lbl}</TableCell>)}
                          </TableRow>
                        </TableHead>
                        <TableBody>
                          {matrix.map((c) => (
                            <TableRow key={c.cohort_month}>
                              <TableCell>{c.cohort_month}</TableCell>
                              <TableCell>{c.initial_users}</TableCell>
                              {monthLabels.map((lbl, idx) => {
                                const cell = (c.months || []).find((m) => Number(m.month_offset) === idx);
                                if (!cell) return <TableCell key={lbl} align="right">—</TableCell>;
                                if (cell.mature === false) return <TableCell key={lbl} align="right" sx={{ color: 'text.disabled' }}>Pending</TableCell>;
                                return <TableCell key={lbl} align="right">{cell.retention_pct}% ({cell.retained_users})</TableCell>;
                              })}
                            </TableRow>
                          ))}
                        </TableBody>
                      </Table>
                    </TableContainer>
                  </CardContent>
                </Card>
              )}
            </Stack>
          );
        })()}

        <Card>
          <CardContent>
            <Typography variant="h6" sx={{ mb: 1.5 }}>Subscription Status Breakdown (Paid vs Governed vs Trial)</Typography>
            <TableContainer>
              <Table size="small">
                <TableHead><TableRow><TableCell>Status</TableCell><TableCell>Paid</TableCell><TableCell>Governed Complimentary</TableCell><TableCell>Trial</TableCell></TableRow></TableHead>
                <TableBody>
                  {loading ? (
                    <TableSkeletonRows columns={4} rows={5} hasAction={false} />
                  ) : (data?.status_breakdown || []).length === 0 ? (
                    <TableRow><TableCell colSpan={4} align="center">No subscription rows found.</TableCell></TableRow>
                  ) : (
                    (data?.status_breakdown || []).map((row) => (
                      <TableRow key={row.status}>
                        <TableCell>{row.status}</TableCell>
                        <TableCell>{row.paid_count}</TableCell>
                        <TableCell>{row.governed_count}</TableCell>
                        <TableCell>{row.trial_count}</TableCell>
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
