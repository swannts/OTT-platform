'use client';

import { useCallback, useEffect, useState } from 'react';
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
  TextField,
  Typography,
} from '@mui/material';
import { DashboardContent } from 'src/layouts/dashboard';
import { executiveApi } from './executive.api';

function formatBdt(minor) {
  return `${(Number(minor || 0) / 100).toFixed(2)} BDT`;
}

export function ExecutiveBiPage() {
  const [period, setPeriod] = useState(() => new Date().toISOString().slice(0, 7));
  const [data, setData] = useState(null);
  const [error, setError] = useState('');
  const [targetForm, setTargetForm] = useState({ department: 'finance', metric_key: 'net_collected_minor', target_value: '' });

  const load = useCallback(async () => {
    setError('');
    try {
      setData(await executiveApi.overview({ period }));
    } catch (e) {
      setError(e?.response?.data?.message || e?.message || 'Unable to load executive BI.');
    }
  }, [period]);

  useEffect(() => { load(); }, [load]);

  const rev = data?.revenue_distinction || {};
  const unit = data?.unit_economics || {};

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
          <TextField size="small" label="Period (YYYY-MM)" value={period} onChange={(e) => setPeriod(e.target.value)} sx={{ width: 150 }} />
        </Stack>

        {error && <Alert severity="error">{error}</Alert>}

        <Stack direction={{ xs: 'column', md: 'row' }} spacing={2}>
          <Card sx={{ flex: 1 }}><CardContent><Typography variant="caption" color="text.secondary">Actual Collected (Net)</Typography><Typography variant="h5">{formatBdt(rev.net_collected_minor)}</Typography></CardContent></Card>
          <Card sx={{ flex: 1 }}><CardContent><Typography variant="caption" color="text.secondary">Settled Net (SSLCOMMERZ)</Typography><Typography variant="h5">{formatBdt(rev.settled_net_minor)}</Typography></CardContent></Card>
          <Card sx={{ flex: 1 }}><CardContent><Typography variant="caption" color="text.secondary">CAC Estimate</Typography><Typography variant="h5">{unit.cac_estimate_minor !== null && unit.cac_estimate_minor !== undefined ? formatBdt(unit.cac_estimate_minor) : 'Unavailable'}</Typography></CardContent></Card>
          <Card sx={{ flex: 1 }}><CardContent><Typography variant="caption" color="text.secondary">New Paid Subscribers</Typography><Typography variant="h5">{unit.new_paid_subscribers ?? 0}</Typography></CardContent></Card>
        </Stack>

        <Card>
          <CardContent>
            <Typography variant="h6" sx={{ mb: 2 }}>Business Targets ({period})</Typography>
            <Stack direction={{ xs: 'column', md: 'row' }} spacing={1.5} sx={{ mb: 2 }}>
              <TextField size="small" label="Department" value={targetForm.department} onChange={(e) => setTargetForm((f) => ({ ...f, department: e.target.value }))} />
              <TextField size="small" label="Metric Key" value={targetForm.metric_key} onChange={(e) => setTargetForm((f) => ({ ...f, metric_key: e.target.value }))} />
              <TextField size="small" label="Target Value" type="number" value={targetForm.target_value} onChange={(e) => setTargetForm((f) => ({ ...f, target_value: e.target.value }))} />
              <Button variant="contained" disabled={!targetForm.target_value} onClick={async () => { await executiveApi.saveTarget({ period, ...targetForm, target_value: Number(targetForm.target_value), currency: 'BDT' }); setTargetForm((f) => ({ ...f, target_value: '' })); await load(); }}>Save Target</Button>
            </Stack>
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
            <Typography variant="h6" sx={{ mb: 2 }}>Subscription Cohorts</Typography>
            <TableContainer>
              <Table size="small">
                <TableHead><TableRow><TableCell>Cohort Month</TableCell><TableCell>Subscribers</TableCell><TableCell>Retained Active</TableCell></TableRow></TableHead>
                <TableBody>
                  {(data?.cohorts || []).map((c) => (
                    <TableRow key={c.cohort_month}><TableCell>{c.cohort_month}</TableCell><TableCell>{c.subscribers}</TableCell><TableCell>{c.retained_active}</TableCell></TableRow>
                  ))}
                </TableBody>
              </Table>
            </TableContainer>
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
