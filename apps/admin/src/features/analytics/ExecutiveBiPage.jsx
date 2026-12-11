'use client';

import { z as zod } from 'zod';
import { useCallback, useEffect } from 'react';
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
import { Iconify } from 'src/components/iconify';
import { DashboardContent } from 'src/layouts/dashboard';
import { StatusChip } from 'src/components/status';
import { useAppDispatch, useAppSelector } from 'src/store/hooks';
import { fetchExecutiveOverview, saveExecutiveTarget } from 'src/store/slices/analyticsSlice';
import { AnalyticsKpiCard, AnalyticsSeriesChart, formatBdtMinor } from './components/AnalyticsWidgets';

const TargetSchema = zod.object({
  department: zod.string().trim().min(1, 'Department is required.'),
  metric_key: zod.string().trim().min(1, 'Metric key is required.'),
  target_value: zod.coerce.number(),
});

function formatBdt(minor) {
  return formatBdtMinor(minor ?? 0);
}

const DEPARTMENT_COLORS = {
  finance: 'success',
  content: 'info',
  marketing: 'warning',
  operations: 'secondary',
  engineering: 'primary',
};

function formatMetricTitle(metricKey) {
  if (!metricKey) return '—';
  return String(metricKey)
    .replace(/_minor$/i, '')
    .split('_')
    .map((word) => (word.toLowerCase() === 'bdt' ? 'BDT' : word.charAt(0).toUpperCase() + word.slice(1)))
    .join(' ');
}

function formatTargetValue(target) {
  const num = Number(target?.target_value ?? 0);
  if (String(target?.metric_key || '').endsWith('_minor')) {
    return formatBdtMinor(num);
  }
  const formatted = num.toLocaleString('en-BD');
  if (target?.currency === 'BDT') return `৳${formatted}`;
  return target?.currency && target.currency !== 'COUNT' ? `${target.currency} ${formatted}` : formatted;
}

export function ExecutiveBiPage() {
  const dispatch = useAppDispatch();
  const { data, error } = useAppSelector((state) => state.analytics.executive);

  const periodMethods = useForm({
    defaultValues: { period: new Date().toISOString().slice(0, 7) },
  });
  const period = periodMethods.watch('period');

  const targetMethods = useForm({
    resolver: zodResolver(TargetSchema),
    defaultValues: { department: 'finance', metric_key: 'net_collected_minor', target_value: '' },
  });
  const targetValue = targetMethods.watch('target_value');

  const load = useCallback(() => dispatch(fetchExecutiveOverview({ period })), [dispatch, period]);

  useEffect(() => { load(); }, [load]);

  const handleSaveTarget = targetMethods.handleSubmit(async (formData) => {
    await dispatch(
      saveExecutiveTarget({
        period,
        department: formData.department,
        metric_key: formData.metric_key,
        target_value: Number(formData.target_value),
        currency: 'BDT',
      })
    ).unwrap();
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
          <CardContent sx={{ p: 3 }}>
            <Stack
              direction={{ xs: 'column', sm: 'row' }}
              justifyContent="space-between"
              alignItems={{ sm: 'center' }}
              spacing={1}
              sx={{ mb: 2.5 }}
            >
              <Box>
                <Stack direction="row" spacing={1} alignItems="center">
                  <Typography variant="h6">Business Targets</Typography>
                  <Chip size="small" variant="soft" color="primary" label={period} sx={{ fontWeight: 600 }} />
                  <Chip
                    size="small"
                    variant="soft"
                    color="default"
                    label={`${(data?.targets || []).length} ${(data?.targets || []).length === 1 ? 'target' : 'targets'}`}
                    sx={{ fontWeight: 600 }}
                  />
                </Stack>
                <Typography variant="body2" color="text.secondary" sx={{ mt: 0.25 }}>
                  Monthly departmental KPIs and financial goals for the selected reporting period.
                </Typography>
              </Box>
            </Stack>

            <Box
              sx={{
                p: 2,
                mb: 2.5,
                borderRadius: 1.5,
                bgcolor: 'background.neutral',
                border: (theme) => `1px solid ${theme.vars.palette.divider}`,
              }}
            >
              <Form methods={targetMethods} onSubmit={handleSaveTarget}>
                <Stack direction={{ xs: 'column', md: 'row' }} spacing={1.5} alignItems={{ md: 'center' }}>
                  <Field.Text
                    name="department"
                    size="small"
                    label="Department"
                    fullWidth={false}
                    sx={{ minWidth: { md: 160 }, bgcolor: 'background.paper', borderRadius: 1 }}
                  />
                  <Field.Text
                    name="metric_key"
                    size="small"
                    label="Metric Key"
                    fullWidth={false}
                    sx={{ minWidth: { md: 220 }, flex: { md: 1 }, bgcolor: 'background.paper', borderRadius: 1 }}
                  />
                  <Field.Text
                    name="target_value"
                    size="small"
                    label="Target Value"
                    type="number"
                    fullWidth={false}
                    sx={{ minWidth: { md: 160 }, bgcolor: 'background.paper', borderRadius: 1 }}
                  />
                  <Button
                    type="submit"
                    variant="contained"
                    color="inherit"
                    disabled={!targetValue}
                    startIcon={<Iconify icon="solar:target-linear" width={16} />}
                    sx={{ height: 40, px: 2, flexShrink: 0 }}
                  >
                    Save Target
                  </Button>
                </Stack>
              </Form>
            </Box>

            <TableContainer
              sx={{
                borderRadius: 1.5,
                border: (theme) => `1px solid ${theme.vars.palette.divider}`,
                overflow: 'hidden',
              }}
            >
              <Table size="small">
                <TableHead>
                  <TableRow>
                    <TableCell sx={{ fontWeight: 600, py: 1.5 }}>Department</TableCell>
                    <TableCell sx={{ fontWeight: 600, py: 1.5 }}>Metric</TableCell>
                    <TableCell align="right" sx={{ fontWeight: 600, py: 1.5 }}>Target Value</TableCell>
                    <TableCell align="right" sx={{ fontWeight: 600, py: 1.5 }}>Unit</TableCell>
                  </TableRow>
                </TableHead>
                <TableBody>
                  {(data?.targets || []).map((t) => {
                    const deptKey = String(t.department || '').toLowerCase();
                    const unit = t.currency || 'COUNT';
                    const isCurrency = unit !== 'COUNT' && unit !== '—';
                    return (
                      <TableRow key={t.id} hover sx={{ '&:last-child td': { borderBottom: 0 } }}>
                        <TableCell sx={{ py: 1.5 }}>
                          <Chip
                            size="small"
                            variant="soft"
                            color={DEPARTMENT_COLORS[deptKey] || 'default'}
                            label={deptKey ? deptKey.charAt(0).toUpperCase() + deptKey.slice(1) : 'General'}
                            sx={{ fontWeight: 600 }}
                          />
                        </TableCell>
                        <TableCell sx={{ py: 1.5 }}>
                          <Typography variant="subtitle2">{formatMetricTitle(t.metric_key)}</Typography>
                          <Typography
                            variant="caption"
                            color="text.secondary"
                            sx={{ fontFamily: 'monospace', display: 'block' }}
                          >
                            {t.metric_key}
                          </Typography>
                        </TableCell>
                        <TableCell align="right" sx={{ py: 1.5 }}>
                          <Typography
                            variant="subtitle2"
                            sx={{ fontVariantNumeric: 'tabular-nums', fontWeight: 700 }}
                          >
                            {formatTargetValue(t)}
                          </Typography>
                        </TableCell>
                        <TableCell align="right" sx={{ py: 1.5 }}>
                          <Chip
                            size="small"
                            variant="soft"
                            color={isCurrency ? 'success' : 'default'}
                            label={unit === 'BDT' ? '৳' : unit}
                            sx={{ fontWeight: 600, minWidth: 64 }}
                          />
                        </TableCell>
                      </TableRow>
                    );
                  })}
                  {(data?.targets || []).length === 0 && (
                    <TableRow>
                      <TableCell colSpan={4} align="center" sx={{ py: 5 }}>
                        <Typography variant="body2" color="text.secondary">
                          No business targets set for {period}. Use the form above to add one.
                        </Typography>
                      </TableCell>
                    </TableRow>
                  )}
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
                    <TableRow key={m.key}><TableCell>{m.key}</TableCell><TableCell><StatusChip status={m.classification === 'measured' ? 'verified' : 'warning'} label={m.classification} /></TableCell><TableCell>{m.source}</TableCell></TableRow>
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
