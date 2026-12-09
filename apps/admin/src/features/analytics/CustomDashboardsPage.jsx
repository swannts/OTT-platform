'use client';

import { useCallback, useEffect, useState } from 'react';
import {
  Alert,
  Box,
  Button,
  Card,
  CardContent,
  Chip,
  MenuItem,
  Stack,
  TextField,
  Typography,
} from '@mui/material';
import { DashboardContent } from 'src/layouts/dashboard';
import { analyticsHubApi } from './analyticsHub.api';

export function CustomDashboardsPage() {
  const [dashboards, setDashboards] = useState([]);
  const [metrics, setMetrics] = useState([]);
  const [name, setName] = useState('');
  const [scope, setScope] = useState('personal');
  const [metricKey, setMetricKey] = useState('qualified_view');
  const [chartType, setChartType] = useState('area');
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');

  const load = useCallback(async () => {
    setError('');
    try {
      const [d, m] = await Promise.all([analyticsHubApi.dashboards(), analyticsHubApi.metricDefinitions()]);
      setDashboards(d || []);
      setMetrics(m || []);
    } catch (err) {
      setError(err?.response?.data?.message || err?.message || 'Unable to load custom dashboards.');
    }
  }, []);

  useEffect(() => {
    const id = setTimeout(() => { load(); }, 0);
    return () => clearTimeout(id);
  }, [load]);

  const handleCreate = async (e) => {
    e.preventDefault();
    if (name.trim().length < 2) return;
    setError('');
    try {
      await analyticsHubApi.storeDashboard({
        name: name.trim(),
        scope,
        widgets: [{ metric_key: metricKey, chart_type: chartType, size: 'md' }],
      });
      setName('');
      setNotice('Custom dashboard saved.');
      await load();
    } catch (err) {
      setError(err?.response?.data?.message || err?.message || 'Unable to save dashboard.');
    }
  };

  return (
    <DashboardContent maxWidth="xl">
      <Stack spacing={3}>
        <Box>
          <Typography variant="h4">Custom Analytics Dashboards</Typography>
          <Typography variant="body2" color="text.secondary">
            Create personal or department-scoped dashboards using allowlisted canonical metrics (no arbitrary SQL or scripts).
          </Typography>
        </Box>

        {error && <Alert severity="error">{error}</Alert>}
        {notice && <Alert severity="success" onClose={() => setNotice('')}>{notice}</Alert>}

        <Card>
          <CardContent>
            <Box component="form" onSubmit={handleCreate}>
              <Stack direction={{ xs: 'column', md: 'row' }} spacing={1.5}>
                <TextField size="small" label="Dashboard Name *" value={name} onChange={(e) => setName(e.target.value)} required />
                <TextField select size="small" label="Scope" value={scope} onChange={(e) => setScope(e.target.value)} sx={{ minWidth: 130 }}>
                  <MenuItem value="personal">Personal</MenuItem>
                  <MenuItem value="department">Department</MenuItem>
                </TextField>
                <TextField select size="small" label="Primary Metric" value={metricKey} onChange={(e) => setMetricKey(e.target.value)} sx={{ minWidth: 200 }}>
                  {metrics.map((m) => (
                    <MenuItem key={m.metric_key} value={m.metric_key}>{m.display_name}</MenuItem>
                  ))}
                </TextField>
                <TextField select size="small" label="Chart Type" value={chartType} onChange={(e) => setChartType(e.target.value)} sx={{ minWidth: 130 }}>
                  <MenuItem value="kpi">KPI Card</MenuItem>
                  <MenuItem value="area">Area</MenuItem>
                  <MenuItem value="line">Line</MenuItem>
                  <MenuItem value="bar">Bar</MenuItem>
                  <MenuItem value="donut">Donut</MenuItem>
                </TextField>
                <Button type="submit" variant="contained">Save Dashboard</Button>
              </Stack>
            </Box>
          </CardContent>
        </Card>

        <Stack spacing={2}>
          {dashboards.map((d) => {
            const widgets = typeof d.widgets === 'string' ? JSON.parse(d.widgets) : d.widgets || [];
            return (
              <Card key={d.id}>
                <CardContent>
                  <Stack direction="row" justifyContent="space-between" alignItems="center">
                    <Box>
                      <Typography variant="h6">{d.name}</Typography>
                      <Stack direction="row" spacing={1} sx={{ mt: 0.5 }}>
                        <Chip size="small" label={d.scope} />
                        {widgets.map((w, idx) => (
                          <Chip key={idx} size="small" variant="outlined" label={`${w.metric_key} (${w.chart_type})`} />
                        ))}
                      </Stack>
                    </Box>
                    <Button
                      size="small"
                      color="error"
                      onClick={async () => {
                        await analyticsHubApi.deleteDashboard(d.id);
                        await load();
                      }}
                    >
                      Delete
                    </Button>
                  </Stack>
                </CardContent>
              </Card>
            );
          })}
          {dashboards.length === 0 && <Alert severity="info">No custom dashboards saved yet.</Alert>}
        </Stack>
      </Stack>
    </DashboardContent>
  );
}
