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
import { subscriptionOpsApi } from './subscriptionOps.api';

export function SubscriptionAdjustmentsPage() {
  const [rows, setRows] = useState([]);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');
  const [form, setForm] = useState({
    user_id: '',
    subscription_id: '',
    plan_id: '',
    adjustment_type: 'complimentary',
    days: '30',
    reason: '',
  });

  const load = useCallback(async () => {
    setError('');
    try {
      const res = await subscriptionOpsApi.adjustments({ page: 1 });
      setRows(res?.data || []);
    } catch (e) {
      setError(e?.response?.data?.message || e?.message || 'Unable to load subscription adjustments.');
    }
  }, []);

  useEffect(() => { load(); }, [load]);

  const handleSubmit = async () => {
    setError('');
    try {
      await subscriptionOpsApi.requestAdjustment({
        user_id: Number(form.user_id),
        subscription_id: form.subscription_id ? Number(form.subscription_id) : null,
        plan_id: form.plan_id ? Number(form.plan_id) : null,
        adjustment_type: form.adjustment_type,
        days: Number(form.days || 1),
        reason: form.reason,
        idempotency_key: crypto.randomUUID(),
      });
      setNotice('Subscription adjustment submitted for independent approval.');
      setForm({ user_id: '', subscription_id: '', plan_id: '', adjustment_type: 'complimentary', days: '30', reason: '' });
      await load();
    } catch (e) {
      setError(e?.response?.data?.message || e?.message || 'Failed to submit adjustment.');
    }
  };

  return (
    <DashboardContent maxWidth="xl">
      <Stack spacing={3}>
        <Box>
          <Typography variant="h4">Governed Subscription Adjustments & Complimentary Access</Typography>
          <Typography variant="body2" color="text.secondary">
            Maker-checker complimentary grants, extensions, and grace periods without fabricating financial payment records.
          </Typography>
        </Box>

        {error && <Alert severity="error">{error}</Alert>}
        {notice && <Alert severity="success" onClose={() => setNotice('')}>{notice}</Alert>}

        <Card>
          <CardContent>
            <Typography variant="h6" sx={{ mb: 2 }}>Request Subscription Adjustment</Typography>
            <Stack direction={{ xs: 'column', md: 'row' }} spacing={1.5}>
              <TextField size="small" label="Customer ID" type="number" value={form.user_id} onChange={(e) => setForm((f) => ({ ...f, user_id: e.target.value }))} />
              <TextField size="small" label="Subscription ID (optional)" type="number" value={form.subscription_id} onChange={(e) => setForm((f) => ({ ...f, subscription_id: e.target.value }))} />
              <TextField size="small" label="Plan ID (optional)" type="number" value={form.plan_id} onChange={(e) => setForm((f) => ({ ...f, plan_id: e.target.value }))} />
              <TextField select size="small" label="Type" value={form.adjustment_type} onChange={(e) => setForm((f) => ({ ...f, adjustment_type: e.target.value }))} sx={{ minWidth: 150 }}>
                <MenuItem value="complimentary">Complimentary</MenuItem>
                <MenuItem value="extension">Extension</MenuItem>
                <MenuItem value="grace_period">Grace Period</MenuItem>
                <MenuItem value="reconciliation">Reconciliation</MenuItem>
              </TextField>
              <TextField size="small" label="Days" type="number" value={form.days} onChange={(e) => setForm((f) => ({ ...f, days: e.target.value }))} sx={{ width: 90 }} />
              <TextField fullWidth size="small" label="Reason" value={form.reason} onChange={(e) => setForm((f) => ({ ...f, reason: e.target.value }))} />
              <Button variant="contained" disabled={!form.user_id || form.reason.trim().length < 5} onClick={handleSubmit}>Submit</Button>
            </Stack>
          </CardContent>
        </Card>

        <Card>
          <CardContent>
            <TableContainer>
              <Table size="small">
                <TableHead><TableRow><TableCell>Customer</TableCell><TableCell>Type</TableCell><TableCell>Days</TableCell><TableCell>Reason</TableCell><TableCell>Status</TableCell><TableCell>Actions</TableCell></TableRow></TableHead>
                <TableBody>
                  {rows.map((r) => (
                    <TableRow key={r.id}>
                      <TableCell>{r.user_email || r.user_id}</TableCell>
                      <TableCell>{r.adjustment_type}</TableCell>
                      <TableCell>{r.days}</TableCell>
                      <TableCell>{r.reason}</TableCell>
                      <TableCell><Chip size="small" label={r.status} /></TableCell>
                      <TableCell>
                        {r.status === 'pending_approval' && (
                          <Stack direction="row" spacing={1}>
                            <Button size="small" onClick={async () => { await subscriptionOpsApi.reviewAdjustment(r.id, { decision: 'approve', note: 'Approved' }); await load(); }}>Approve</Button>
                            <Button size="small" color="error" onClick={async () => { await subscriptionOpsApi.reviewAdjustment(r.id, { decision: 'reject', note: 'Rejected' }); await load(); }}>Reject</Button>
                          </Stack>
                        )}
                      </TableCell>
                    </TableRow>
                  ))}
                  {rows.length === 0 && <TableRow><TableCell colSpan={6} align="center">No adjustment requests.</TableCell></TableRow>}
                </TableBody>
              </Table>
            </TableContainer>
          </CardContent>
        </Card>
      </Stack>
    </DashboardContent>
  );
}
