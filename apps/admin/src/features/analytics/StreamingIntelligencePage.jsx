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
import { fetchStreamingIntelligence } from 'src/store/slices/analyticsSlice';
import { AnalyticsKpiCard, AnalyticsSeriesChart } from './components/AnalyticsWidgets';

export function StreamingIntelligencePage() {
  const dispatch = useAppDispatch();
  const { data, loading, error } = useAppSelector((state) => state.analytics.streaming);
  const [hours, setHours] = useState(24);

  const load = useCallback(
    () => dispatch(fetchStreamingIntelligence({ hours })),
    [dispatch, hours]
  );

  useEffect(() => {
    const id = setTimeout(() => { load(); }, 0);
    return () => clearTimeout(id);
  }, [load]);

  const activeSessions = data?.active_sessions || [];
  const summary = data?.summary || {};
  const totalSessions = summary.total_concurrent_sessions ?? activeSessions.reduce((acc, s) => acc + Number(s.sessions || 0), 0);
  const authorizedSessions = summary.authorized_active_sessions ?? totalSessions;
  const confirmedActive = summary.confirmed_active_playback_sessions ?? 0;
  const totalViewers =
    summary.total_concurrent_viewers !== null && summary.total_concurrent_viewers !== undefined
      ? Number(summary.total_concurrent_viewers)
      : activeSessions.reduce((acc, s) => acc + Number(s.viewers || 0), 0);
  const overlapRows = data?.hourly_overlap_concurrency || data?.hourly_concurrency || [];
  const peakConcurrent = summary.historical_peak_concurrency ?? overlapRows.reduce((max, r) => Math.max(max, Number(r.peak_sessions ?? r.peak_concurrent ?? r.sessions ?? 0)), 0);
  const successRateLabel = summary.playback_success_rate_pct !== null && summary.playback_success_rate_pct !== undefined
    ? `${summary.playback_success_rate_pct}%`
    : 'Unavailable';
  const midStreamFailLabel = summary.mid_stream_failure_rate_pct !== null && summary.mid_stream_failure_rate_pct !== undefined
    ? `Mid-stream fail: ${summary.mid_stream_failure_rate_pct}%`
    : 'Mid-stream fail: Unavailable';

  return (
    <DashboardContent maxWidth="xl">
      <Stack spacing={3}>
        <Stack direction={{ xs: 'column', sm: 'row' }} justifyContent="space-between" alignItems={{ sm: 'center' }} spacing={2}>
          <Box>
            <Typography variant="h4">Real-Time Streaming, QoE & Infrastructure</Typography>
            <Typography variant="body2" color="text.secondary">
              Authorized playback leases, diagnostic QoE events, Laravel media queue jobs, and infrastructure alert status.
            </Typography>
          </Box>
          <Stack direction="row" spacing={1.5}>
            <TextField select size="small" label="Window" value={hours} onChange={(e) => setHours(Number(e.target.value))} sx={{ minWidth: 130 }}>
              <MenuItem value={1}>Last 1 hour</MenuItem>
              <MenuItem value={24}>Last 24 hours</MenuItem>
              <MenuItem value={168}>Last 7 days</MenuItem>
            </TextField>
            <Button variant="outlined" onClick={load}>Refresh</Button>
          </Stack>
        </Stack>

        {error && <Alert severity="error">{error}</Alert>}
        {data?.infrastructure?.data_completeness === 'partial_pruned' && (
          <Alert severity="warning">
            Part of the historical raw telemetry was pruned prior to the last backfill; snapshot-preserved totals are marked partial.
          </Alert>
        )}

        <Stack direction={{ xs: 'column', sm: 'row' }} spacing={2}>
          <AnalyticsKpiCard
            title="Live Concurrent Viewers"
            value={totalViewers}
            subtitle={`Active streams: ${confirmedActive} confirmed / ${authorizedSessions} leases`}
            loading={loading}
          />
          <AnalyticsKpiCard
            title="Live Active Sessions"
            value={totalSessions}
            subtitle={`Window peak overlap: ${peakConcurrent}`}
            loading={loading}
          />
          <AnalyticsKpiCard
            title="Startup Success Rate"
            value={successRateLabel}
            subtitle={midStreamFailLabel}
            loading={loading}
          />
          <AnalyticsKpiCard
            title="Startup Latency (p95)"
            value={summary.startup_latency_p95_ms !== null && summary.startup_latency_p95_ms !== undefined ? `${summary.startup_latency_p95_ms} ms` : 'Unavailable'}
            subtitle={`Incidents: ${data?.infrastructure?.open_incidents ?? 0} · Alerts: ${data?.infrastructure?.open_alerts ?? 0}`}
            loading={loading}
          />
        </Stack>

        {(() => {
          const hourly = data?.hourly_overlap_concurrency || data?.hourly_concurrency || [];
          const hourBuckets = hourly.map((r) => r.hour_bucket);
          const startsRows = data?.hourly_session_starts || [];
          const startBuckets = [...new Set(startsRows.map((r) => r.hour_bucket))].sort();
          const startTypes = [...new Set(startsRows.map((r) => r.content_type))];
          const deviceConcurrency = data?.device_concurrency || [];
          const errorTrend = data?.error_trend || [];
          const resolutions = data?.resolution_distribution || [];
          const liveTv = data?.live_tv_summary || [];
          return (
            <Grid container spacing={3}>
              <Grid xs={12} lg={7}>
                <AnalyticsSeriesChart
                  title="Concurrent Playback Activity (True Interval Overlap)"
                  subheader="Peak & average simultaneous active playback sessions per hour (Asia/Dhaka)"
                  type="area"
                  allowTypeSwitch
                  loading={loading}
                  categories={hourBuckets}
                  series={[
                    { name: 'Peak Concurrent Sessions', data: hourly.map((r) => Number(r.peak_sessions ?? 0)) },
                    { name: 'Avg Concurrent Sessions', data: hourly.map((r) => Number(r.avg_sessions ?? 0)) },
                    { name: 'Concurrent Viewers', data: hourly.map((r) => Number(r.concurrent_viewers ?? 0)) },
                    { name: 'Live TV Viewers', data: hourly.map((r) => Number(r.livetv_viewers ?? 0)) },
                  ]}
                />
              </Grid>
              <Grid xs={12} lg={5}>
                <AnalyticsSeriesChart
                  title="Hourly Session Starts (New Leases)"
                  subheader="Distinct playback sessions initiated per hour (separate from concurrency)"
                  type="bar"
                  stacked
                  allowTypeSwitch
                  loading={loading}
                  categories={startBuckets}
                  series={startTypes.map((ct) => ({
                    name: ct,
                    data: startBuckets.map((hb) => {
                      const match = startsRows.find((r) => r.hour_bucket === hb && r.content_type === ct);
                      return Number(match?.sessions || 0);
                    }),
                  }))}
                />
              </Grid>
              <Grid xs={12} lg={6}>
                <AnalyticsSeriesChart
                  title="Playback Diagnostic Error Trend"
                  subheader="Hourly diagnostic events"
                  type="line"
                  allowTypeSwitch
                  loading={loading}
                  categories={errorTrend.map((e) => e.hour_bucket)}
                  series={[{ name: 'Diagnostic Events', data: errorTrend.map((e) => Number(e.total || 0)) }]}
                />
              </Grid>
              <Grid xs={12} lg={6}>
                <AnalyticsSeriesChart
                  title="Live Concurrency by Device Class"
                  subheader="Current active streams by client platform"
                  type="donut"
                  loading={loading}
                  categories={deviceConcurrency.map((d) => d.device_class)}
                  series={deviceConcurrency.map((d) => Number(d.viewers ?? d.sessions ?? 0))}
                />
              </Grid>
              <Grid xs={12} lg={6}>
                <AnalyticsSeriesChart
                  title="Playback Diagnostic QoE Events"
                  type="bar"
                  horizontal
                  loading={loading}
                  categories={(data?.qoe_events || []).map((q) => q.event_code)}
                  series={[{ name: 'Events', data: (data?.qoe_events || []).map((q) => Number(q.total || 0)) }]}
                />
              </Grid>
              <Grid xs={12} lg={3}>
                <AnalyticsSeriesChart
                  title="Media Worker Jobs"
                  type="donut"
                  loading={loading}
                  categories={(data?.media_jobs || []).map((m) => m.status)}
                  series={(data?.media_jobs || []).map((m) => Number(m.total || 0))}
                />
              </Grid>
              <Grid xs={12} lg={3}>
                <AnalyticsSeriesChart
                  title="Video Resolution Mix"
                  type="donut"
                  loading={loading}
                  categories={resolutions.map((r) => r.resolution)}
                  series={resolutions.map((r) => Number(r.events_count || 0))}
                />
              </Grid>
              <Grid xs={12} lg={6}>
                <AnalyticsSeriesChart
                  title="Live TV Channel Status"
                  type="donut"
                  loading={loading}
                  categories={liveTv.map((c) => (Number(c.status) === 1 || c.status === 'active' ? 'Active' : 'Inactive'))}
                  series={liveTv.map((c) => Number(c.total || 0))}
                />
              </Grid>
              <Grid xs={12} lg={6}>
                <AnalyticsSeriesChart
                  title="Active Sessions by Content Type"
                  type="bar"
                  loading={loading}
                  categories={activeSessions.map((s) => s.content_type)}
                  series={[
                    { name: 'Active Sessions', data: activeSessions.map((s) => Number(s.sessions || 0)) },
                    { name: 'Concurrent Viewers', data: activeSessions.map((s) => Number(s.viewers || 0)) },
                  ]}
                />
              </Grid>
            </Grid>
          );
        })()}

        <Card>
          <CardContent>
            <Typography variant="h6" sx={{ mb: 1 }}>Latest Analytics Aggregation Run</Typography>
            <TableContainer>
              <Table size="small">
                <TableHead><TableRow><TableCell>Job</TableCell><TableCell>Status</TableCell><TableCell>Events Processed</TableCell><TableCell>Started</TableCell><TableCell>Finished</TableCell></TableRow></TableHead>
                <TableBody>
                  {loading ? (
                    <TableSkeletonRows columns={5} rows={2} hasAction={false} statusCol={1} />
                  ) : data?.infrastructure?.last_rollup ? (
                    <TableRow>
                      <TableCell>{data.infrastructure.last_rollup.job_name}</TableCell>
                      <TableCell>{data.infrastructure.last_rollup.status}</TableCell>
                      <TableCell>{data.infrastructure.last_rollup.events_processed}</TableCell>
                      <TableCell>{data.infrastructure.last_rollup.started_at}</TableCell>
                      <TableCell>{data.infrastructure.last_rollup.finished_at || 'Running'}</TableCell>
                    </TableRow>
                  ) : (
                    <TableRow><TableCell colSpan={5} align="center">No aggregation runs recorded yet.</TableCell></TableRow>
                  )}
                </TableBody>
              </Table>
            </TableContainer>
          </CardContent>
        </Card>

        {(data?.content_qoe || []).length > 0 && (
          <Card>
            <CardContent>
              <Typography variant="h6" sx={{ mb: 1 }}>Content-Specific Playback QoE (Errors & Buffering)</Typography>
              <TableContainer>
                <Table size="small">
                  <TableHead>
                    <TableRow>
                      <TableCell>Content Type</TableCell>
                      <TableCell>Content ID</TableCell>
                      <TableCell>Attempted Sessions</TableCell>
                      <TableCell>Started Sessions</TableCell>
                      <TableCell>Playback Errors</TableCell>
                      <TableCell>Total Buffer (ms)</TableCell>
                    </TableRow>
                  </TableHead>
                  <TableBody>
                    {(data?.content_qoe || []).map((row) => (
                      <TableRow key={`${row.content_type}-${row.content_id}`}>
                        <TableCell>{row.content_type}</TableCell>
                        <TableCell>{row.content_id}</TableCell>
                        <TableCell>{row.sessions}</TableCell>
                        <TableCell>{row.started_sessions}</TableCell>
                        <TableCell>{row.errors}</TableCell>
                        <TableCell>{row.total_buffer_ms}</TableCell>
                      </TableRow>
                    ))}
                  </TableBody>
                </Table>
              </TableContainer>
            </CardContent>
          </Card>
        )}
      </Stack>
    </DashboardContent>
  );
}
