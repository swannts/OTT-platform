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
import { AnalyticsKpiCard, AnalyticsSeriesChart } from './components/AnalyticsWidgets';

export function StreamingIntelligencePage() {
  const [hours, setHours] = useState(24);
  const [data, setData] = useState(null);
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState('');

  const load = useCallback(async () => {
    setLoading(true);
    setError('');
    try {
      setData(await analyticsHubApi.streaming({ hours }));
    } catch (err) {
      setError(err?.response?.data?.message || err?.message || 'Unable to load streaming intelligence.');
    } finally {
      setLoading(false);
    }
  }, [hours]);

  useEffect(() => {
    const id = setTimeout(() => { load(); }, 0);
    return () => clearTimeout(id);
  }, [load]);

  const activeSessions = data?.active_sessions || [];
  const totalSessions = activeSessions.reduce((acc, s) => acc + Number(s.sessions || 0), 0);
  const totalViewers = activeSessions.reduce((acc, s) => acc + Number(s.viewers || 0), 0);

  return (
    <DashboardContent maxWidth="xl">
      <Stack spacing={3}>
        <Stack direction={{ xs: 'column', sm: 'row' }} justifyContent="space-between" alignItems={{ sm: 'center' }} spacing={2}>
          <Box>
            <Typography variant="h4">Real-Time Streaming, QoE & Infrastructure</Typography>
            <Typography variant="body2" color="text.secondary">
              Authorized playback leases, diagnostic QoE events, Go media worker jobs, and infrastructure alert status.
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

        <Stack direction={{ xs: 'column', sm: 'row' }} spacing={2}>
          <AnalyticsKpiCard title="Active Playback Sessions" value={totalSessions} loading={loading} />
          <AnalyticsKpiCard title="Concurrent Viewers" value={totalViewers} loading={loading} />
          <AnalyticsKpiCard title="Failed Queue Jobs" value={data?.infrastructure?.failed_jobs ?? 0} loading={loading} />
          <AnalyticsKpiCard title="Open Incidents / Alerts" value={`${data?.infrastructure?.open_incidents ?? 0} / ${data?.infrastructure?.open_alerts ?? 0}`} loading={loading} />
        </Stack>

        <Stack direction={{ xs: 'column', md: 'row' }} spacing={2}>
          <Box sx={{ flex: 1 }}>
            <AnalyticsSeriesChart
              title="Playback Diagnostic QoE Events"
              type="bar"
              horizontal
              loading={loading}
              categories={(data?.qoe_events || []).map((q) => q.event_code)}
              series={[{ name: 'Events', data: (data?.qoe_events || []).map((q) => Number(q.total || 0)) }]}
            />
          </Box>
          <Box sx={{ flex: 1 }}>
            <AnalyticsSeriesChart
              title="Media Worker Processing Jobs"
              type="donut"
              loading={loading}
              categories={(data?.media_jobs || []).map((m) => m.status)}
              series={(data?.media_jobs || []).map((m) => Number(m.total || 0))}
            />
          </Box>
        </Stack>

        <Card>
          <CardContent>
            <Typography variant="h6" sx={{ mb: 1 }}>Latest Analytics Aggregation Run</Typography>
            <TableContainer>
              <Table size="small">
                <TableHead><TableRow><TableCell>Job</TableCell><TableCell>Status</TableCell><TableCell>Events Processed</TableCell><TableCell>Started</TableCell><TableCell>Finished</TableCell></TableRow></TableHead>
                <TableBody>
                  {data?.infrastructure?.last_rollup ? (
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
      </Stack>
    </DashboardContent>
  );
}
