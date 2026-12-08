'use client';

import { z as zod } from 'zod';
import { useCallback, useEffect, useState } from 'react';
import { useForm } from 'react-hook-form';
import { zodResolver } from '@hookform/resolvers/zod';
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
  Typography,
} from '@mui/material';
import { Form, Field } from 'src/components/hook-form';
import { DashboardContent } from 'src/layouts/dashboard';
import { subscriptionOpsApi } from './subscriptionOps.api';

const defaultAdjustmentValues = {
  user_id: '',
  subscription_id: '',
  plan_id: '',
  adjustment_type: 'complimentary',
  days: 30,
  reason: '',
};

const AdjustmentSchema = zod.object({
  user_id: zod.coerce.number().min(1, 'Customer ID is required.'),
  subscription_id: zod.union([zod.coerce.number(), zod.literal('')]).optional().default(''),
  plan_id: zod.union([zod.coerce.number(), zod.literal('')]).optional().default(''),
  adjustment_type: zod.string().min(1),
  days: zod.coerce.number().min(1, 'Days must be at least 1.'),
  reason: zod.string().trim().min(5, 'Reason must be at least 5 characters.'),
});

export function SubscriptionAdjustmentsPage() {
  const [rows, setRows] = useState([]);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');

  const methods = useForm({
    resolver: zodResolver(AdjustmentSchema),
    defaultValues: defaultAdjustmentValues,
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

  const handleSubmit = methods.handleSubmit(async (data) => {
    setError('');
    try {
      await subscriptionOpsApi.requestAdjustment({
        user_id: Number(data.user_id),
        subscription_id: data.subscription_id && Number(data.subscription_id) > 0 ? Number(data.subscription_id) : null,
        plan_id: data.plan_id && Number(data.plan_id) > 0 ? Number(data.plan_id) : null,
        adjustment_type: data.adjustment_type,
        days: Number(data.days || 1),
        reason: data.reason.trim(),
        idempotency_key: crypto.randomUUID(),
      });
      setNotice('Subscription adjustment submitted for independent approval.');
      methods.reset(defaultAdjustmentValues);
      await load();
    } catch (e) {
      setError(e?.response?.data?.message || e?.message || 'Failed to submit adjustment.');
    }
  });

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
            <Form methods={methods} onSubmit={handleSubmit}>
              <Stack direction={{ xs: 'column', md: 'row' }} spacing={1.5}>
                <Field.Text name="user_id" size="small" label="Customer ID" type="number" fullWidth={false} />
                <Field.Text name="subscription_id" size="small" label="Subscription ID (optional)" type="number" fullWidth={false} />
                <Field.Text name="plan_id" size="small" label="Plan ID (optional)" type="number" fullWidth={false} />
                <Field.Select name="adjustment_type" size="small" label="Type" fullWidth={false} sx={{ minWidth: 150 }}>
                  <MenuItem value="complimentary">Complimentary</MenuItem>
                  <MenuItem value="extension">Extension</MenuItem>
                  <MenuItem value="grace_period">Grace Period</MenuItem>
                  <MenuItem value="reconciliation">Reconciliation</MenuItem>
                </Field.Select>
                <Field.Text name="days" size="small" label="Days" type="number" fullWidth={false} sx={{ width: 90 }} />
                <Field.Text name="reason" size="small" label="Reason" />
                <Button type="submit" variant="contained">Submit</Button>
              </Stack>
            </Form>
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
