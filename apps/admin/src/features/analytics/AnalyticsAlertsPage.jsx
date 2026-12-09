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
import { useAuthContext } from 'src/auth/hooks';
import { hasPermission } from 'src/features/rbac/permissions.utils';
import { PERMISSIONS } from 'src/features/rbac/permissions';
import { analyticsHubApi } from './analyticsHub.api';

const ALERT_METRICS = [
  'revenue_decline_pct',
  'payment_failure_rate_pct',
  'settlement_delay_hours',
  'refund_rate_pct',
  'subscription_churn_rate_pct',
  'renewal_decline_pct',
  'playback_error_rate_pct',
  'startup_latency_p95_ms',
  'rebuffering_ratio_pct',
  'livetv_outage_count',
  'cdn_error_rate_pct',
  'storage_utilization_pct',
  'queue_backlog_depth',
  'licensing_expiring_days',
  'ad_overspend_pct',
  'missed_target_pct',
  'stale_analytics_minutes',
];

export function AnalyticsAlertsPage() {
  const { user } = useAuthContext();
  const canManageAlerts = hasPermission(user, PERMISSIONS.OPERATIONS_INCIDENTS_MANAGE);
  const [data, setData] = useState({ rules: [], events: [] });
  const [name, setName] = useState('');
  const [metricKey, setMetricKey] = useState('playback_error_rate_pct');
  const [warningThreshold, setWarningThreshold] = useState('5');
  const [criticalThreshold, setCriticalThreshold] = useState('20');
  const [severity, setSeverity] = useState('warning');
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');

  const load = useCallback(async () => {
    setError('');
    try {
      setData((await analyticsHubApi.alerts({})) || { rules: [], events: [] });
    } catch (err) {
      setError(err?.response?.data?.message || err?.message || 'Unable to load analytics alerts.');
    }
  }, []);

  useEffect(() => {
    const id = setTimeout(() => { load(); }, 0);
    return () => clearTimeout(id);
  }, [load]);

  const handleCreateRule = async (e) => {
    e.preventDefault();
    if (name.trim().length < 3) return;
    setError('');
    try {
      await analyticsHubApi.storeAlertRule({
        name: name.trim(),
        metric_key: metricKey.trim(),
        warning_threshold: Number(warningThreshold),
        critical_threshold: Number(criticalThreshold),
        severity,
      });
      setName('');
      setNotice('Alert threshold rule saved.');
      await load();
    } catch (err) {
      setError(err?.response?.data?.message || err?.message || 'Unable to save alert rule.');
    }
  };

  return (
    <DashboardContent maxWidth="xl">
      <Stack spacing={3}>
        <Box>
          <Typography variant="h4">Operational & Analytics Alerts</Typography>
          <Typography variant="body2" color="text.secondary">
            Allowlisted metric threshold rules, cooldowns, and alert acknowledgment/resolution history.
          </Typography>
        </Box>

        {error && <Alert severity="error">{error}</Alert>}
        {notice && <Alert severity="success" onClose={() => setNotice('')}>{notice}</Alert>}

        {canManageAlerts && (
          <Card>
            <CardContent>
              <Box component="form" onSubmit={handleCreateRule}>
                <Stack direction={{ xs: 'column', md: 'row' }} spacing={1.5}>
                  <TextField size="small" label="Rule Name *" value={name} onChange={(e) => setName(e.target.value)} required />
                  <TextField select size="small" label="Metric Key *" value={metricKey} onChange={(e) => setMetricKey(e.target.value)} sx={{ minWidth: 230 }} required>
                    {ALERT_METRICS.map((m) => (
                      <MenuItem key={m} value={m}>{m}</MenuItem>
                    ))}
                  </TextField>
                  <TextField size="small" type="number" label="Warning" value={warningThreshold} onChange={(e) => setWarningThreshold(e.target.value)} />
                  <TextField size="small" type="number" label="Critical" value={criticalThreshold} onChange={(e) => setCriticalThreshold(e.target.value)} />
                  <TextField select size="small" label="Severity" value={severity} onChange={(e) => setSeverity(e.target.value)} sx={{ minWidth: 120 }}>
                    <MenuItem value="info">Info</MenuItem>
                    <MenuItem value="warning">Warning</MenuItem>
                    <MenuItem value="critical">Critical</MenuItem>
                  </TextField>
                  <Button type="submit" variant="contained">Add Alert Rule</Button>
                </Stack>
              </Box>
            </CardContent>
          </Card>
        )}

        <Card>
          <CardContent>
            <Typography variant="h6" sx={{ mb: 1.5 }}>Triggered Alert Events</Typography>
            <TableContainer>
              <Table size="small">
                <TableHead><TableRow><TableCell>Rule</TableCell><TableCell>Metric</TableCell><TableCell>Observed / Threshold</TableCell><TableCell>Severity</TableCell><TableCell>Status</TableCell><TableCell>Action</TableCell></TableRow></TableHead>
                <TableBody>
                  {(data.events || []).map((ev) => (
                    <TableRow key={ev.id}>
                      <TableCell>{ev.rule_name || ev.rule_id}</TableCell>
                      <TableCell>{ev.metric_key}</TableCell>
                      <TableCell>{ev.observed_value} / {ev.threshold_value}</TableCell>
                      <TableCell><Chip size="small" label={ev.severity} color={ev.severity === 'critical' ? 'error' : 'warning'} /></TableCell>
                      <TableCell><Chip size="small" label={ev.status} /></TableCell>
                      <TableCell>
                        {canManageAlerts && ev.status === 'open' && (
                          <Button size="small" onClick={async () => { await analyticsHubApi.decideAlertEvent(ev.id, 'acknowledge'); await load(); }}>Acknowledge</Button>
                        )}
                        {canManageAlerts && ev.status !== 'resolved' && (
                          <Button size="small" color="success" onClick={async () => { await analyticsHubApi.decideAlertEvent(ev.id, 'resolve'); await load(); }}>Resolve</Button>
                        )}
                      </TableCell>
                    </TableRow>
                  ))}
                  {(data.events || []).length === 0 && <TableRow><TableCell colSpan={6} align="center">No alert events triggered.</TableCell></TableRow>}
                </TableBody>
              </Table>
            </TableContainer>
          </CardContent>
        </Card>
      </Stack>
    </DashboardContent>
  );
}
