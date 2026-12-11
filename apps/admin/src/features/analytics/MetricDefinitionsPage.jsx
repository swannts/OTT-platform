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
  TextField,
  Typography,
} from '@mui/material';
import { DashboardContent } from 'src/layouts/dashboard';
import { StatusChip } from 'src/components/status';
import { useAppDispatch, useAppSelector } from 'src/store/hooks';
import { fetchMetricDefinitions } from 'src/store/slices/analyticsSlice';

export function MetricDefinitionsPage() {
  const dispatch = useAppDispatch();
  const { data: rowsData, error } = useAppSelector((state) => state.analytics.metricDefinitions);
  const rows = rowsData || [];
  const [search, setSearch] = useState('');

  const load = useCallback(() => dispatch(fetchMetricDefinitions()), [dispatch]);

  useEffect(() => {
    const id = setTimeout(() => { load(); }, 0);
    return () => clearTimeout(id);
  }, [load]);

  const filtered = rows.filter((r) =>
    !search.trim()
      ? true
      : `${r.metric_key} ${r.display_name} ${r.module} ${r.definition}`.toLowerCase().includes(search.trim().toLowerCase())
  );

  return (
    <DashboardContent maxWidth="xl">
      <Stack spacing={3}>
        <Stack direction={{ xs: 'column', sm: 'row' }} justifyContent="space-between" alignItems={{ sm: 'center' }} spacing={2}>
          <Box>
            <Typography variant="h4">Metric Definition Registry</Typography>
            <Typography variant="body2" color="text.secondary">
              Canonical, versioned business definitions, formulas, numerators/denominators, and timezone semantics across all dashboards.
            </Typography>
          </Box>
          <TextField size="small" label="Search metrics" value={search} onChange={(e) => setSearch(e.target.value)} />
        </Stack>

        {error && <Alert severity="error">{error}</Alert>}

        <Card>
          <CardContent>
            <TableContainer>
              <Table size="small">
                <TableHead>
                  <TableRow>
                    <TableCell>Metric Key</TableCell>
                    <TableCell>Name</TableCell>
                    <TableCell>Module</TableCell>
                    <TableCell>Classification</TableCell>
                    <TableCell>Formula</TableCell>
                    <TableCell>Data Source</TableCell>
                    <TableCell>Limitations</TableCell>
                  </TableRow>
                </TableHead>
                <TableBody>
                  {filtered.map((m) => (
                    <TableRow key={m.metric_key}>
                      <TableCell><code>{m.metric_key}</code></TableCell>
                      <TableCell>{m.display_name}</TableCell>
                      <TableCell>{m.module}</TableCell>
                      <TableCell><StatusChip status={m.classification === 'measured' ? 'verified' : 'warning'} label={m.classification} /></TableCell>
                      <TableCell><code>{m.formula}</code></TableCell>
                      <TableCell>{m.data_source}</TableCell>
                      <TableCell>{m.limitations || '—'}</TableCell>
                    </TableRow>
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
