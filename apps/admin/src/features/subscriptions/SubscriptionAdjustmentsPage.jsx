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
  Dialog,
  DialogActions,
  DialogContent,
  DialogTitle,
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
import { Form, Field } from 'src/components/hook-form';
import { StatusChip, ActionButton } from 'src/components/status';
import { DashboardContent } from 'src/layouts/dashboard';
import { useAuthContext } from 'src/auth/hooks';
import { PERMISSIONS, hasPermission } from 'src/features/rbac/permissions';
import { useAppDispatch, useAppSelector } from 'src/store/hooks';
import {
  fetchSubscriptionAdjustments,
  reconcileCustomerEntitlements,
  requestSubscriptionAdjustment,
  reviewSubscriptionAdjustment,
  revokeSubscriptionAdjustment,
  selectSubscriptions,
} from 'src/store/slices/subscriptionsSlice';
import { RowActionsMenu } from 'src/components/row-actions-menu';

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
  const dispatch = useAppDispatch();
  const { data: adjustmentsPayload, error: fetchError } = useAppSelector((state) => selectSubscriptions(state).adjustments);
  const rows = adjustmentsPayload?.data || [];
  const { user } = useAuthContext();
  const canView = hasPermission(user, PERMISSIONS.SUBSCRIPTIONS_ADJUSTMENTS_VIEW);
  const canManage = hasPermission(user, PERMISSIONS.SUBSCRIPTIONS_ADJUSTMENTS_MANAGE);
  const canApprove = hasPermission(user, PERMISSIONS.SUBSCRIPTIONS_ADJUSTMENTS_APPROVE);
  const [actionError, setActionError] = useState('');
  const [notice, setNotice] = useState('');
  const [reviewItem, setReviewItem] = useState(null);
  const [reviewNote, setReviewNote] = useState('');
  const [reviewBusy, setReviewBusy] = useState(false);
  const error = actionError || fetchError;

  const methods = useForm({
    resolver: zodResolver(AdjustmentSchema),
    defaultValues: defaultAdjustmentValues,
  });

  const load = useCallback(() => dispatch(fetchSubscriptionAdjustments({ page: 1 })), [dispatch]);

  useEffect(() => { if (canView) load(); }, [canView, load]);

  const handleSubmit = methods.handleSubmit(async (data) => {
    setActionError('');
    try {
      await dispatch(requestSubscriptionAdjustment({
        user_id: Number(data.user_id),
        subscription_id: data.subscription_id && Number(data.subscription_id) > 0 ? Number(data.subscription_id) : null,
        plan_id: data.plan_id && Number(data.plan_id) > 0 ? Number(data.plan_id) : null,
        adjustment_type: data.adjustment_type,
        days: Number(data.days || 1),
        reason: data.reason.trim(),
        idempotency_key: crypto.randomUUID(),
      })).unwrap();
      setNotice('Subscription adjustment submitted for independent approval.');
      methods.reset(defaultAdjustmentValues);
      await load();
    } catch (e) {
      setActionError(typeof e === 'string' ? e : e?.response?.data?.message || e?.message || 'Failed to submit adjustment.');
    }
  });

  const submitReview = async () => {
    if (!reviewItem || reviewNote.trim().length < 5) return;
    setReviewBusy(true);
    setActionError('');
    try {
      if (reviewItem.decision === 'revoke') {
        await dispatch(revokeSubscriptionAdjustment({ id: reviewItem.id, payload: { reason: reviewNote.trim() } })).unwrap();
        setNotice('Applied subscription grant revoked and subsequent grants reflowed.');
      } else {
        await dispatch(reviewSubscriptionAdjustment({ id: reviewItem.id, payload: { decision: reviewItem.decision, note: reviewNote.trim() } })).unwrap();
        setNotice(`Subscription adjustment ${reviewItem.decision === 'approve' ? 'approved' : 'rejected'}.`);
      }
      setReviewItem(null);
      setReviewNote('');
      await load();
    } catch (e) {
      setActionError(typeof e === 'string' ? e : e?.response?.data?.message || e?.message || 'Failed to process subscription adjustment.');
    } finally {
      setReviewBusy(false);
    }
  };

  const handleReconcile = async (customerId) => {
    setActionError('');
    try {
      await dispatch(reconcileCustomerEntitlements(customerId)).unwrap();
      setNotice(`Entitlements reconciled for customer #${customerId}.`);
      await load();
    } catch (e) {
      setActionError(typeof e === 'string' ? e : e?.response?.data?.message || e?.message || 'Failed to reconcile customer entitlements.');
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
        {!canView && <Alert severity="error">You do not have permission to view subscription adjustments.</Alert>}

        {canView && canManage && <Card>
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
        </Card>}

        {canView && <Card>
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
                      <TableCell><StatusChip status={r.status} /></TableCell>
                      <TableCell><RowActionsMenu>
                        <Stack direction="row" spacing={1}>
                          {r.status === 'pending_approval' && canApprove && Number(r.submitted_by) !== Number(user?.id) && (
                            <>
                              <ActionButton action="approve" onClick={() => { setReviewItem({ id: r.id, decision: 'approve' }); setReviewNote(''); }}>Approve</ActionButton>
                              <ActionButton action="reject" onClick={() => { setReviewItem({ id: r.id, decision: 'reject' }); setReviewNote(''); }}>Reject</ActionButton>
                            </>
                          )}
                          {r.status === 'applied' && canApprove && (
                            <ActionButton action="revoke" onClick={() => { setReviewItem({ id: r.id, decision: 'revoke' }); setReviewNote(''); }}>Revoke</ActionButton>
                          )}
                          {canManage && r.user_id && (
                            <ActionButton action="reconcile" onClick={() => handleReconcile(r.user_id)}>Reconcile</ActionButton>
                          )}
                        </Stack>
                      </RowActionsMenu></TableCell>
                    </TableRow>
                  ))}
                  {rows.length === 0 && <TableRow><TableCell colSpan={6} align="center">No adjustment requests.</TableCell></TableRow>}
                </TableBody>
              </Table>
            </TableContainer>
          </CardContent>
        </Card>}

        <Dialog open={Boolean(reviewItem)} onClose={() => !reviewBusy && setReviewItem(null)} fullWidth maxWidth="sm">
          <DialogTitle>
            {reviewItem?.decision === 'revoke'
              ? 'Revoke applied grant'
              : reviewItem?.decision === 'approve'
                ? 'Approve adjustment'
                : 'Reject adjustment'}
          </DialogTitle>
          <DialogContent>
            <Typography variant="body2" color="text.secondary" sx={{ mb: 2 }}>
              Record the reason for this entitlement decision. The requestor cannot review their own request.
            </Typography>
            <TextField
              autoFocus
              fullWidth
              multiline
              minRows={3}
              label="Decision reason"
              value={reviewNote}
              inputProps={{ maxLength: 500, minLength: 5 }}
              onChange={(event) => setReviewNote(event.target.value)}
            />
          </DialogContent>
          <DialogActions>
            <Button disabled={reviewBusy} onClick={() => setReviewItem(null)}>Cancel</Button>
            <Button disabled={reviewBusy || reviewNote.trim().length < 5} color={reviewItem?.decision === 'reject' ? 'error' : 'primary'} variant="contained" onClick={submitReview}>
              {reviewBusy ? 'Saving…' : reviewItem?.decision === 'approve' ? 'Confirm approval' : 'Confirm rejection'}
            </Button>
          </DialogActions>
        </Dialog>
      </Stack>
    </DashboardContent>
  );
}
