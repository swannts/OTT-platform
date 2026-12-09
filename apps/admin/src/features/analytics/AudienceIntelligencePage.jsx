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
import { DashboardContent } from 'src/layouts/dashboard';
import { analyticsHubApi } from './analyticsHub.api';
import {
  AnalyticsDateFilterBar,
  AnalyticsSeriesChart,
  PresetWindowSelect,
} from './components/AnalyticsWidgets';

export function AudienceIntelligencePage() {
  const [from, setFrom] = useState(() => new Date(Date.now() - 29 * 86400000).toISOString().slice(0, 10));
  const [to, setTo] = useState(() => new Date().toISOString().slice(0, 10));
  const [data, setData] = useState(null);
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState('');

  const load = useCallback(async () => {
    setLoading(true);
    setError('');
    try {
      setData(await analyticsHubApi.audience({ from, to }));
    } catch (err) {
      setError(err?.response?.data?.message || err?.message || 'Unable to load audience intelligence.');
    } finally {
      setLoading(false);
    }
  }, [from, to]);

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

        <Stack direction={{ xs: 'column', md: 'row' }} spacing={2}>
          <Box sx={{ flex: 2 }}>
            <AnalyticsSeriesChart
              title="Daily Active Viewers (DAU)"
              type="line"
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
              categories={devices.map((d) => d.device_class)}
              series={devices.map((d) => Number(d.viewers || 0))}
            />
          </Box>
        </Stack>

        <Stack direction={{ xs: 'column', md: 'row' }} spacing={2}>
          <Card sx={{ flex: 1 }}>
            <CardContent>
              <Typography variant="h6" sx={{ mb: 1.5 }}>Regional Audience (Country / Division)</Typography>
              <TableContainer>
                <Table size="small">
                  <TableHead><TableRow><TableCell>Country</TableCell><TableCell>Division</TableCell><TableCell>Viewers</TableCell></TableRow></TableHead>
                  <TableBody>
                    {(data?.geography || []).map((g, idx) => (
                      <TableRow key={`${g.country_code}-${g.division_name}-${idx}`}><TableCell>{g.country_code}</TableCell><TableCell>{g.division_name || '—'}</TableCell><TableCell>{g.viewers}</TableCell></TableRow>
                    ))}
                    {(data?.geography || []).length === 0 && <TableRow><TableCell colSpan={3} align="center">No geographic telemetry recorded.</TableCell></TableRow>}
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
                    {(data?.top_searches || []).map((s) => (
                      <TableRow key={s.search_query}><TableCell>{s.search_query}</TableCell><TableCell>{s.searches}</TableCell><TableCell>{s.zero_results}</TableCell></TableRow>
                    ))}
                    {(data?.top_searches || []).length === 0 && <TableRow><TableCell colSpan={3} align="center">No search events recorded.</TableCell></TableRow>}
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
