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
import { fetchAudienceIntelligence } from 'src/store/slices/analyticsSlice';
import {
  AnalyticsDateFilterBar,
  AnalyticsKpiCard,
  AnalyticsSeriesChart,
  PresetWindowSelect,
} from './components/AnalyticsWidgets';

export function AudienceIntelligencePage() {
  const dispatch = useAppDispatch();
  const { data, loading, error } = useAppSelector((state) => state.analytics.audience);
  const [from, setFrom] = useState(() => new Date(Date.now() - 29 * 86400000).toISOString().slice(0, 10));
  const [to, setTo] = useState(() => new Date().toISOString().slice(0, 10));

  const load = useCallback(
    () => dispatch(fetchAudienceIntelligence({ from, to })),
    [dispatch, from, to]
  );

  useEffect(() => {
    const id = setTimeout(() => { load(); }, 0);
    return () => clearTimeout(id);
  }, [load]);

  const dau = data?.daily_active || [];
  const devices = data?.devices || [];

  return (
    <DashboardContent maxWidth="xl">
      <Stack spacing={3}>
        <Box>
          <Typography variant="h4">Audience, Geography & Search Intelligence</Typography>
          <Typography variant="body2" color="text.secondary">
            Daily active viewers, device distribution, privacy-preserving country/Bangladesh division breakdown, and top searches (Asia/Dhaka).
          </Typography>
        </Box>

        {error && <Alert severity="error">{error}</Alert>}

        <AnalyticsDateFilterBar from={from} to={to} onFromChange={setFrom} onToChange={setTo} onRefresh={load}>
          <PresetWindowSelect onSelect={(f, t) => { setFrom(f); setTo(t); }} />
        </AnalyticsDateFilterBar>

        <Stack direction={{ xs: 'column', sm: 'row' }} spacing={2} flexWrap="wrap">
          <AnalyticsKpiCard title="Weekly Active Viewers (WAU)" value={data?.summary?.wau ?? 0} loading={loading} color="primary" />
          <AnalyticsKpiCard title="Monthly Active Viewers (MAU)" value={data?.summary?.mau ?? 0} loading={loading} color="info" />
          <AnalyticsKpiCard title="Total Searches" value={data?.summary?.total_searches ?? 0} loading={loading} />
          <AnalyticsKpiCard title="Zero-Result Searches" value={data?.summary?.zero_result_searches ?? 0} loading={loading} color="warning" />
        </Stack>

        <Stack direction={{ xs: 'column', md: 'row' }} spacing={2}>
          <Box sx={{ flex: 2 }}>
            <AnalyticsSeriesChart
              title="Daily Active Viewers (DAU)"
              type="line"
              allowTypeSwitch
              loading={loading}
              categories={dau.map((d) => d.metric_date)}
              series={[
                { name: 'Total Viewers', data: dau.map((d) => Number(d.dau || 0)) },
                { name: 'Authenticated', data: dau.map((d) => Number(d.authenticated_dau || 0)) },
              ]}
            />
          </Box>
          <Box sx={{ flex: 1 }}>
            <AnalyticsSeriesChart
              title="Device Class Distribution"
              type="donut"
              loading={loading}
              categories={devices.filter((d) => !d.suppressed && d.viewers !== null).map((d) => d.device_class)}
              series={devices.filter((d) => !d.suppressed && d.viewers !== null).map((d) => Number(d.viewers))}
            />
          </Box>
        </Stack>

        <Grid container spacing={3}>
          <Grid xs={12} lg={6}>
            <AnalyticsSeriesChart
              title="Regional Audience (Bangladesh Divisions & Countries)"
              subheader="Distinct viewers by country / division (cohorts < 5 suppressed)"
              type="bar"
              horizontal
              loading={loading}
              categories={(data?.geography || []).filter((g) => !g.suppressed && g.viewers !== null).slice(0, 12).map((g) => (g.division_name ? `${g.division_name} (${g.country_code})` : g.country_code))}
              series={[{ name: 'Viewers', data: (data?.geography || []).filter((g) => !g.suppressed && g.viewers !== null).slice(0, 12).map((g) => Number(g.viewers)) }]}
            />
          </Grid>
          <Grid xs={12} lg={6}>
            <AnalyticsSeriesChart
              title="Top Search Queries vs Zero-Result Demand"
              subheader="Customer search intent and content gaps"
              type="bar"
              horizontal
              loading={loading}
              categories={(data?.top_searches || []).slice(0, 10).map((s) => s.search_query)}
              series={[
                { name: 'Total Searches', data: (data?.top_searches || []).slice(0, 10).map((s) => Number(s.searches || 0)) },
                { name: 'Zero Results', data: (data?.top_searches || []).slice(0, 10).map((s) => Number(s.zero_results || 0)) },
              ]}
            />
          </Grid>
          <Grid xs={12} lg={6}>
            <AnalyticsSeriesChart
              title="Browser Distribution"
              type="donut"
              loading={loading}
              categories={(data?.browsers || []).filter((b) => !b.suppressed && b.viewers !== null).map((b) => b.browser_name)}
              series={(data?.browsers || []).filter((b) => !b.suppressed && b.viewers !== null).map((b) => Number(b.viewers))}
            />
          </Grid>
          <Grid xs={12} lg={6}>
            <AnalyticsSeriesChart
              title="Application Version Distribution"
              type="bar"
              horizontal
              loading={loading}
              categories={(data?.app_versions || []).filter((a) => !a.suppressed && a.viewers !== null).map((a) => `${a.app_id} v${a.app_version}`)}
              series={[{ name: 'Viewers', data: (data?.app_versions || []).filter((a) => !a.suppressed && a.viewers !== null).map((a) => Number(a.viewers)) }]}
            />
          </Grid>
          <Grid xs={12}>
            {(() => {
              const weekdayNames = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
              const heatMap = new Map();
              (data?.dhaka_heatmap || []).forEach((h) => {
                heatMap.set(`${h.weekday}-${h.hour_of_day}`, Number(h.distinct_viewers ?? h.events_count ?? 0));
              });
              const hours = Array.from({ length: 24 }, (_, i) => `${String(i).padStart(2, '0')}:00`);
              const heatSeries = weekdayNames.map((label, idx) => ({
                name: label,
                data: Array.from({ length: 24 }, (_, hr) => ({ x: hours[hr], y: heatMap.get(`${idx + 1}-${hr}`) || 0 })),
              }));
              return (
                <AnalyticsSeriesChart
                  title="Bangladesh Peak Viewing Hours (Distinct Viewers · Asia/Dhaka Weekday × Hour)"
                  subheader="Distinct viewers across local hours of the day"
                  type="heatmap"
                  height={280}
                  loading={loading}
                  categories={hours}
                  series={(data?.dhaka_heatmap || []).length > 0 ? heatSeries : []}
                />
              );
            })()}
          </Grid>
        </Grid>

        <Stack direction={{ xs: 'column', md: 'row' }} spacing={2}>
          <Card sx={{ flex: 1 }}>
            <CardContent>
              <Typography variant="h6" sx={{ mb: 0.5 }}>Regional Audience (Country / Division)</Typography>
              <Typography variant="caption" color="text.secondary" sx={{ display: 'block', mb: 1.5 }}>
                Cohorts with fewer than 5 distinct viewers are privacy-suppressed.
              </Typography>
              <TableContainer>
                <Table size="small">
                  <TableHead><TableRow><TableCell>Country</TableCell><TableCell>Division</TableCell><TableCell>Viewers</TableCell></TableRow></TableHead>
                  <TableBody>
                    {loading ? (
                      <TableSkeletonRows columns={3} rows={5} hasAction={false} />
                    ) : (data?.geography || []).length === 0 ? (
                      <TableRow><TableCell colSpan={3} align="center">No geographic telemetry recorded.</TableCell></TableRow>
                    ) : (
                      (data?.geography || []).map((g, idx) => (
                        <TableRow key={`${g.country_code}-${g.division_name}-${idx}`}><TableCell>{g.country_code}</TableCell><TableCell>{g.division_name || '—'}</TableCell><TableCell>{g.display_viewers ?? g.viewers ?? '<5'}</TableCell></TableRow>
                      ))
                    )}
                  </TableBody>
                </Table>
              </TableContainer>
            </CardContent>
          </Card>

          <Card sx={{ flex: 1 }}>
            <CardContent>
              <Typography variant="h6" sx={{ mb: 1.5 }}>Top Searches & Zero-Result Demand</Typography>
              <TableContainer>
                <Table size="small">
                  <TableHead><TableRow><TableCell>Query</TableCell><TableCell>Searches</TableCell><TableCell>Zero Results</TableCell></TableRow></TableHead>
                  <TableBody>
                    {loading ? (
                      <TableSkeletonRows columns={3} rows={5} hasAction={false} />
                    ) : (data?.top_searches || []).length === 0 ? (
                      <TableRow><TableCell colSpan={3} align="center">No search events recorded.</TableCell></TableRow>
                    ) : (
                      (data?.top_searches || []).map((s) => (
                        <TableRow key={s.search_query}><TableCell>{s.search_query}</TableCell><TableCell>{s.searches}</TableCell><TableCell>{s.zero_results}</TableCell></TableRow>
                      ))
                    )}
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
