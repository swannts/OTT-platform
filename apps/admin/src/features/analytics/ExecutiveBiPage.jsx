'use client';

import { z as zod } from 'zod';
import { useCallback, useEffect, useState } from 'react';
import { useForm } from 'react-hook-form';
import { zodResolver } from '@hookform/resolvers/zod';
import {
  Alert,
  Box,
  Button,
  Card,
  CardContent,
  Chip,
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
import { Form, Field } from 'src/components/hook-form';
import { DashboardContent } from 'src/layouts/dashboard';
import { executiveApi } from './executive.api';
import { AnalyticsKpiCard, AnalyticsSeriesChart, formatBdtMinor } from './components/AnalyticsWidgets';

const TargetSchema = zod.object({
  department: zod.string().trim().min(1, 'Department is required.'),
  metric_key: zod.string().trim().min(1, 'Metric key is required.'),
  target_value: zod.coerce.number(),
});

function formatBdt(minor) {
  return `${(Number(minor || 0) / 100).toFixed(2)} BDT`;
}

export function ExecutiveBiPage() {
  const [data, setData] = useState(null);
  const [error, setError] = useState('');

  const periodMethods = useForm({
    defaultValues: { period: new Date().toISOString().slice(0, 7) },
  });
  const period = periodMethods.watch('period');

  const targetMethods = useForm({
    resolver: zodResolver(TargetSchema),
    defaultValues: { department: 'finance', metric_key: 'net_collected_minor', target_value: '' },
  });
  const targetValue = targetMethods.watch('target_value');

  const load = useCallback(async () => {
    setError('');
    try {
      setData(await executiveApi.overview({ period }));
    } catch (e) {
      setError(e?.response?.data?.message || e?.message || 'Unable to load executive BI.');
    }
  }, [period]);

  useEffect(() => { load(); }, [load]);

  const handleSaveTarget = targetMethods.handleSubmit(async (formData) => {
    await executiveApi.saveTarget({
      period,
      department: formData.department,
      metric_key: formData.metric_key,
      target_value: Number(formData.target_value),
      currency: 'BDT',
    });
    targetMethods.reset({
      department: formData.department,
      metric_key: formData.metric_key,
      target_value: '',
    });
    await load();
  });

  const rev = data?.revenue_distinction || {};
  const unit = data?.unit_economics || {};
  const customers = data?.customer_metrics || {};

  return (
    <DashboardContent maxWidth="xl">
      <Stack spacing={3}>
        <Stack direction={{ xs: 'column', sm: 'row' }} justifyContent="space-between" alignItems={{ sm: 'center' }}>
          <Box>
            <Typography variant="h4">Executive Business Intelligence</Typography>
            <Typography variant="body2" color="text.secondary">
              Collected vs settled vs recognized revenue, unit economics, subscription cohorts, and departmental targets.
            </Typography>
          </Box>
          <Form methods={periodMethods} onSubmit={periodMethods.handleSubmit(() => load())}>
            <Field.Text name="period" size="small" label="Period (YYYY-MM)" fullWidth={false} sx={{ width: 150 }} />
          </Form>
        </Stack>

        {error && <Alert severity="error">{error}</Alert>}

        <Stack direction={{ xs: 'column', md: 'row' }} spacing={2}>
          <Card sx={{ flex: 1 }}><CardContent><Typography variant="caption" color="text.secondary">Actual Collected (Net)</Typography><Typography variant="h5">{formatBdt(rev.net_collected_minor)}</Typography></CardContent></Card>
          <Card sx={{ flex: 1 }}><CardContent><Typography variant="caption" color="text.secondary">Settled Net (SSLCOMMERZ)</Typography><Typography variant="h5">{formatBdt(rev.settled_net_minor)}</Typography></CardContent></Card>
          <Card sx={{ flex: 1 }}><CardContent><Typography variant="caption" color="text.secondary">CAC Estimate</Typography><Typography variant="h5">{unit.cac_estimate_minor !== null && unit.cac_estimate_minor !== undefined ? formatBdt(unit.cac_estimate_minor) : 'Unavailable'}</Typography></CardContent></Card>
          <Card sx={{ flex: 1 }}><CardContent><Typography variant="caption" color="text.secondary">CLV Estimate ({unit.clv_estimate_status || 'pending'})</Typography><Typography variant="h5">{unit.clv_estimate_minor !== null && unit.clv_estimate_minor !== undefined ? formatBdt(unit.clv_estimate_minor) : 'Unavailable'}</Typography></CardContent></Card>
          <Card sx={{ flex: 1 }}><CardContent><Typography variant="caption" color="text.secondary">Revenue Forecast ({data?.revenue_forecast?.status || 'pending'})</Typography><Typography variant="h5">{data?.revenue_forecast?.next_period_estimate_minor !== null && data?.revenue_forecast?.next_period_estimate_minor !== undefined ? formatBdt(data.revenue_forecast.next_period_estimate_minor) : 'Insufficient history'}</Typography></CardContent></Card>
          <Card sx={{ flex: 1 }}><CardContent><Typography variant="caption" color="text.secondary">New Paid Subscribers</Typography><Typography variant="h5">{unit.new_paid_subscribers ?? 0}</Typography></CardContent></Card>
        </Stack>

        <Grid container spacing={3}>
          <Grid xs={12} lg={6}>
            <AnalyticsSeriesChart
              title={`Revenue Distinction & Cash Position (${period})`}
              subheader="Collected gross, confirmed refunds, net collected, settled net, and paid ad revenue (BDT)"
              type="bar"
              allowTypeSwitch
              categories={['Collected Gross', 'Confirmed Refunds', 'Net Collected', 'Settled Net', 'Paid Ad Rev']}
              valueFormatter={(v) => `BDT ${Number(v).toLocaleString('en-BD')}`}
              series={[
                {
                  name: 'BDT',
                  data: [
                    Number(rev.collected_gross_minor || 0) / 100,
                    Number(rev.confirmed_refunds_minor || 0) / 100,
                    Number(rev.net_collected_minor || 0) / 100,
                    Number(rev.settled_net_minor || 0) / 100,
                    Number(data?.advertising_revenue?.paid_minor || 0) / 100,
                  ],
                },
              ]}
            />
          </Grid>
          <Grid xs={12} lg={6}>
            <AnalyticsSeriesChart
              title="Subscriber Lifecycle Mix"
              subheader="Active paid, trial, and expired paid subscriber accounts"
              type="donut"
              categories={['Active Paid', 'Trial', 'Expired Paid']}
              series={[
                Number(customers.active_paid_subscribers || 0),
                Number(customers.trial_subscribers || 0),
                Number(customers.expired_paid_subscribers || 0),
              ]}
            />
          </Grid>
          <Grid xs={12} lg={6}>
            <AnalyticsSeriesChart
              title="Subscription Cohort Retention"
              subheader="Monthly subscriber cohorts vs currently retained active subscribers"
              type="bar"
              allowTypeSwitch
              categories={(data?.cohorts || []).map((c) => c.cohort_month)}
              series={[
                { name: 'Cohort Subscribers', data: (data?.cohorts || []).map((c) => Number(c.subscribers || 0)) },
                { name: 'Retained Active', data: (data?.cohorts || []).map((c) => Number(c.retained_active || 0)) },
              ]}
            />
          </Grid>
          <Grid xs={12} lg={6}>
            <AnalyticsSeriesChart
              title={`Content Profitability Breakdown (${period})`}
              subheader="Eligible revenue vs royalty cost vs gross margin (BDT)"
              type="bar"
              allowTypeSwitch
              categories={(data?.content_profitability || []).map((r) => (r.content_type ? `${r.content_type} #${r.content_id}` : 'Partner-wide'))}
              valueFormatter={(v) => `BDT ${Number(v).toLocaleString('en-BD')}`}
              series={[
                { name: 'Eligible Revenue', data: (data?.content_profitability || []).map((r) => Number(r.eligible_revenue_minor || 0) / 100) },
                { name: 'Royalty Cost', data: (data?.content_profitability || []).map((r) => Number(r.royalty_cost_minor || 0) / 100) },
                { name: 'Gross Margin', data: (data?.content_profitability || []).map((r) => Number(r.gross_margin_minor || 0) / 100) },
              ]}
            />
          </Grid>
        </Grid>

        <Card>
          <CardContent>
            <Typography variant="h6" sx={{ mb: 1.5 }}>Advertising Revenue & Verified Delivery ({period})</Typography>
            <Stack direction={{ xs: 'column', sm: 'row' }} spacing={2}>
              <Card variant="outlined" sx={{ flex: 1 }}><CardContent><Typography variant="caption" color="text.secondary">Issued Invoices</Typography><Typography variant="h6">{formatBdt(data?.advertising_revenue?.issued_minor)}</Typography></CardContent></Card>
              <Card variant="outlined" sx={{ flex: 1 }}><CardContent><Typography variant="caption" color="text.secondary">Paid Ad Revenue</Typography><Typography variant="h6">{formatBdt(data?.advertising_revenue?.paid_minor)}</Typography></CardContent></Card>
              <Card variant="outlined" sx={{ flex: 1 }}><CardContent><Typography variant="caption" color="text.secondary">Verified Impressions</Typography><Typography variant="h6">{data?.advertising_revenue?.verified_impressions ?? 0}</Typography></CardContent></Card>
              <Card variant="outlined" sx={{ flex: 1 }}><CardContent><Typography variant="caption" color="text.secondary">Verified Clicks / Completions</Typography><Typography variant="h6">{data?.advertising_revenue?.verified_clicks ?? 0} / {data?.advertising_revenue?.verified_completions ?? 0}</Typography></CardContent></Card>
            </Stack>
          </CardContent>
        </Card>

        <Card>
          <CardContent>
            <Typography variant="h6" sx={{ mb: 2 }}>Content Profitability ({period})</Typography>
            <TableContainer>
              <Table size="small">
                <TableHead><TableRow><TableCell>Content</TableCell><TableCell>Eligible Revenue</TableCell><TableCell>Royalty Cost</TableCell><TableCell>Gross Margin</TableCell></TableRow></TableHead>
                <TableBody>
                  {(data?.content_profitability || []).map((row, idx) => (
                    <TableRow key={`${row.content_type}-${row.content_id}-${idx}`}>
                      <TableCell>{row.content_type ? `${row.content_type} #${row.content_id}` : 'Partner-wide'}</TableCell>
                      <TableCell>{formatBdt(row.eligible_revenue_minor)}</TableCell>
                      <TableCell>{formatBdt(row.royalty_cost_minor)}</TableCell>
                      <TableCell>{formatBdt(row.gross_margin_minor)}</TableCell>
                    </TableRow>
                  ))}
                  {(data?.content_profitability || []).length === 0 && <TableRow><TableCell colSpan={4} align="center">No approved royalty profitability records for {period}.</TableCell></TableRow>}
                </TableBody>
              </Table>
            </TableContainer>
          </CardContent>
        </Card>

        <Box>
          <Typography variant="h6" sx={{ mb: 1 }}>Customer and subscriber health</Typography>
          <Typography variant="caption" color="text.secondary" sx={{ display: 'block', mb: 2 }}>
            Account totals use customer records; active and expired access is evaluated as of {customers.as_of ? new Date(customers.as_of).toLocaleString() : 'the current time'}.
          </Typography>
          <Stack direction={{ xs: 'column', sm: 'row' }} spacing={2}>
            <Card sx={{ flex: 1 }}><CardContent><Typography variant="caption" color="text.secondary">Registered customers</Typography><Typography variant="h5">{customers.registered_customers ?? 'Unavailable'}</Typography></CardContent></Card>
            <Card sx={{ flex: 1 }}><CardContent><Typography variant="caption" color="text.secondary">New customers ({period})</Typography><Typography variant="h5">{customers.new_customers_in_period ?? 'Unavailable'}</Typography></CardContent></Card>
            <Card sx={{ flex: 1 }}><CardContent><Typography variant="caption" color="text.secondary">Active paid subscribers</Typography><Typography variant="h5">{customers.active_paid_subscribers ?? 'Unavailable'}</Typography></CardContent></Card>
            <Card sx={{ flex: 1 }}><CardContent><Typography variant="caption" color="text.secondary">Trial subscribers</Typography><Typography variant="h5">{customers.trial_subscribers ?? 'Unavailable'}</Typography></CardContent></Card>
            <Card sx={{ flex: 1 }}><CardContent><Typography variant="caption" color="text.secondary">Expired paid access</Typography><Typography variant="h5">{customers.expired_paid_subscribers ?? 'Unavailable'}</Typography></CardContent></Card>
          </Stack>
        </Box>

        <Card>
          <CardContent>
            <Typography variant="h6" sx={{ mb: 2 }}>Business Targets ({period})</Typography>
            <Form methods={targetMethods} onSubmit={handleSaveTarget}>
              <Stack direction={{ xs: 'column', md: 'row' }} spacing={1.5} sx={{ mb: 2 }}>
                <Field.Text name="department" size="small" label="Department" fullWidth={false} />
                <Field.Text name="metric_key" size="small" label="Metric Key" fullWidth={false} />
                <Field.Text name="target_value" size="small" label="Target Value" type="number" fullWidth={false} />
                <Button type="submit" variant="contained" disabled={!targetValue}>Save Target</Button>
              </Stack>
            </Form>
            <TableContainer>
              <Table size="small">
                <TableHead><TableRow><TableCell>Department</TableCell><TableCell>Metric</TableCell><TableCell>Target</TableCell><TableCell>Currency</TableCell></TableRow></TableHead>
                <TableBody>
                  {(data?.targets || []).map((t) => (
                    <TableRow key={t.id}><TableCell>{t.department}</TableCell><TableCell>{t.metric_key}</TableCell><TableCell>{t.target_value}</TableCell><TableCell>{t.currency || '—'}</TableCell></TableRow>
                  ))}
                  {(data?.targets || []).length === 0 && <TableRow><TableCell colSpan={4} align="center">No targets set for {period}.</TableCell></TableRow>}
                </TableBody>
              </Table>
            </TableContainer>
          </CardContent>
        </Card>

        <Card>
          <CardContent>
            <Typography variant="h6" sx={{ mb: 2 }}>Subscription Cohorts (Month-by-Month Retention)</Typography>
            {(() => {
              const cohorts = data?.cohorts || [];
              const maxOffset = Math.max(0, ...cohorts.flatMap((c) => (c.months || []).map((m) => Number(m.month_offset || 0))));
              const cols = Array.from({ length: maxOffset + 1 }, (_, i) => `M+${i}`);
              const heat = cohorts.map((c) => ({
                name: `${c.cohort_month} (${c.subscribers})`,
                data: cols.map((lbl, idx) => {
                  const cell = (c.months || []).find((m) => Number(m.month_offset) === idx);
                  return { x: lbl, y: cell && cell.mature !== false && cell.retention_pct !== null ? Number(cell.retention_pct) : 0 };
                }),
              }));
              return (
                <Stack spacing={2.5}>
                  {cohorts.some((c) => Array.isArray(c.months) && c.months.length > 0) && (
                    <AnalyticsSeriesChart
                      title="Cohort Retention Matrix (%)"
                      type="heatmap"
                      height={Math.max(220, cohorts.length * 40 + 80)}
                      categories={cols}
                      series={heat}
                      valueFormatter={(v) => `${Number(v).toFixed(1)}%`}
                    />
                  )}
                  <TableContainer>
                    <Table size="small">
                      <TableHead>
                        <TableRow>
                          <TableCell>Cohort Month</TableCell>
                          <TableCell>Subscribers</TableCell>
                          <TableCell>Retained Active</TableCell>
                          {cols.map((lbl) => <TableCell key={lbl} align="right">{lbl}</TableCell>)}
                        </TableRow>
                      </TableHead>
                      <TableBody>
                        {cohorts.map((c) => (
                          <TableRow key={c.cohort_month}>
                            <TableCell>{c.cohort_month}</TableCell>
                            <TableCell>{c.subscribers}</TableCell>
                            <TableCell>{c.retained_active}</TableCell>
                            {cols.map((lbl, idx) => {
                              const cell = (c.months || []).find((m) => Number(m.month_offset) === idx);
                              if (!cell) return <TableCell key={lbl} align="right">—</TableCell>;
                              if (cell.mature === false) return <TableCell key={lbl} align="right" sx={{ color: 'text.disabled' }}>Pending</TableCell>;
                              return <TableCell key={lbl} align="right">{cell.retention_pct}%</TableCell>;
                            })}
                          </TableRow>
                        ))}
                        {cohorts.length === 0 && <TableRow><TableCell colSpan={3 + cols.length} align="center">No cohort rows recorded for this window.</TableCell></TableRow>}
                      </TableBody>
                    </Table>
                  </TableContainer>
                </Stack>
              );
            })()}
          </CardContent>
        </Card>

        <Card>
          <CardContent>
            <Typography variant="h6" sx={{ mb: 2 }}>Metric Definition Registry</Typography>
            <TableContainer>
              <Table size="small">
                <TableHead><TableRow><TableCell>Key</TableCell><TableCell>Classification</TableCell><TableCell>Source</TableCell></TableRow></TableHead>
                <TableBody>
                  {(data?.metric_registry || []).map((m) => (
                    <TableRow key={m.key}><TableCell>{m.key}</TableCell><TableCell><Chip size="small" label={m.classification} /></TableCell><TableCell>{m.source}</TableCell></TableRow>
                  ))}
                </TableBody>
              </Table>
            </TableContainer>
          </CardContent>
        </Card>
      </Stack>
    </DashboardContent>
  );
}
