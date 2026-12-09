'use client';

import { useCallback, useEffect, useState } from 'react';
import {
  Alert,
  Box,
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
import { DashboardContent } from 'src/layouts/dashboard';
import { analyticsHubApi } from './analyticsHub.api';
import {
  AnalyticsDateFilterBar,
  formatBdtMinor,
  PresetWindowSelect,
} from './components/AnalyticsWidgets';

export function CommercialIntelligencePage() {
  const [from, setFrom] = useState(() => new Date(Date.now() - 29 * 86400000).toISOString().slice(0, 10));
  const [to, setTo] = useState(() => new Date().toISOString().slice(0, 10));
  const [data, setData] = useState(null);
  const [error, setError] = useState('');

  const load = useCallback(async () => {
    setError('');
    try {
      setData(await analyticsHubApi.commercial({ from, to }));
    } catch (err) {
      setError(err?.response?.data?.message || err?.message || 'Unable to load commercial intelligence.');
    }
  }, [from, to]);

  useEffect(() => {
    const id = setTimeout(() => { load(); }, 0);
    return () => clearTimeout(id);
  }, [load]);

  return (
    <DashboardContent maxWidth="xl">
      <Stack spacing={3}>
        <Box>
          <Typography variant="h4">Commercial, Licensor & Advertising Intelligence</Typography>
          <Typography variant="body2" color="text.secondary">
            Royalty obligations, expiring rights contracts, consent-verified advertising events, and campaign budgets.
          </Typography>
        </Box>

        {error && <Alert severity="error">{error}</Alert>}

        <AnalyticsDateFilterBar from={from} to={to} onFromChange={setFrom} onToChange={setTo} onRefresh={load}>
          <PresetWindowSelect onSelect={(f, t) => { setFrom(f); setTo(t); }} />
        </AnalyticsDateFilterBar>

        <Stack direction={{ xs: 'column', md: 'row' }} spacing={2}>
          <Card sx={{ flex: 1 }}>
            <CardContent>
              <Typography variant="h6" sx={{ mb: 1.5 }}>Royalty Statement Summary</Typography>
              <TableContainer>
                <Table size="small">
                  <TableHead><TableRow><TableCell>Status</TableCell><TableCell>Statements</TableCell><TableCell>Net Payable</TableCell></TableRow></TableHead>
                  <TableBody>
                    {(data?.royalty_summary || []).map((r, idx) => (
                      <TableRow key={`${r.status}-${idx}`}><TableCell><Chip size="small" label={r.status} /></TableCell><TableCell>{r.statements}</TableCell><TableCell>{formatBdtMinor(r.total_minor)}</TableCell></TableRow>
                    ))}
                    {(data?.royalty_summary || []).length === 0 && <TableRow><TableCell colSpan={3} align="center">No royalty statements.</TableCell></TableRow>}
                  </TableBody>
                </Table>
              </TableContainer>
            </CardContent>
          </Card>

          <Card sx={{ flex: 1 }}>
            <CardContent>
              <Typography variant="h6" sx={{ mb: 1.5 }}>Advertising Delivery Events (Verified vs Unverified)</Typography>
              <TableContainer>
                <Table size="small">
                  <TableHead><TableRow><TableCell>Event Type</TableCell><TableCell>Consent Verified</TableCell><TableCell>Count</TableCell></TableRow></TableHead>
                  <TableBody>
                    {(data?.ad_events || []).map((e, idx) => (
                      <TableRow key={`${e.event_type}-${idx}`}><TableCell>{e.event_type}</TableCell><TableCell>{e.consent_verified ? 'Yes' : 'No'}</TableCell><TableCell>{e.total}</TableCell></TableRow>
                    ))}
                    {(data?.ad_events || []).length === 0 && <TableRow><TableCell colSpan={3} align="center">No ad delivery events in window.</TableCell></TableRow>}
                  </TableBody>
                </Table>
              </TableContainer>
            </CardContent>
          </Card>
        </Stack>

        <Card>
          <CardContent>
            <Typography variant="h6" sx={{ mb: 1.5 }}>Rights Contracts Expiring Within 60 Days</Typography>
            <TableContainer>
              <Table size="small">
                <TableHead><TableRow><TableCell>ID</TableCell><TableCell>Content</TableCell><TableCell>Starts</TableCell><TableCell>Ends</TableCell><TableCell>Status</TableCell></TableRow></TableHead>
                <TableBody>
                  {(data?.expiring_contracts || []).map((c) => (
                    <TableRow key={c.id}><TableCell>{c.id}</TableCell><TableCell>{c.content_type} #{c.content_id}</TableCell><TableCell>{c.starts_at}</TableCell><TableCell>{c.ends_at}</TableCell><TableCell><Chip size="small" label={c.status} /></TableCell></TableRow>
                  ))}
                  {(data?.expiring_contracts || []).length === 0 && <TableRow><TableCell colSpan={5} align="center">No contracts expiring in the next 60 days.</TableCell></TableRow>}
                </TableBody>
              </Table>
            </TableContainer>
          </CardContent>
        </Card>
      </Stack>
    </DashboardContent>
  );
}
