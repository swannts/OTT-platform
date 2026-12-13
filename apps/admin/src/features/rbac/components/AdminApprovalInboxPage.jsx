'use client';

import { z as zod } from 'zod';
import { useCallback, useEffect, useState } from 'react';
import { useForm } from 'react-hook-form';
import { zodResolver } from '@hookform/resolvers/zod';
import Link from 'next/link';
import Alert from '@mui/material/Alert';
import Box from '@mui/material/Box';
import Button from '@mui/material/Button';
import Card from '@mui/material/Card';
import Chip from '@mui/material/Chip';
import Dialog from '@mui/material/Dialog';
import DialogActions from '@mui/material/DialogActions';
import DialogContent from '@mui/material/DialogContent';
import DialogTitle from '@mui/material/DialogTitle';
import MenuItem from '@mui/material/MenuItem';
import Skeleton from '@mui/material/Skeleton';
import Stack from '@mui/material/Stack';
import Table from '@mui/material/Table';
import TableBody from '@mui/material/TableBody';
import TableCell from '@mui/material/TableCell';
import TableContainer from '@mui/material/TableContainer';
import TableHead from '@mui/material/TableHead';
import TableRow from '@mui/material/TableRow';
import Typography from '@mui/material/Typography';

import { Form, Field } from 'src/components/hook-form';
import { TableSkeletonRows } from 'src/components/skeletons';
import { StatusChip, ActionButton } from 'src/components/status';

import { DashboardContent } from 'src/layouts/dashboard';
import { useAuthContext } from 'src/auth/hooks';
import { hasAnyPermission, hasPermission } from '../permissions';
import { useAppDispatch, useAppSelector } from 'src/store/hooks';
import {
  assignApproval,
  fetchApprovalAssignmentHistory,
  fetchApprovalInbox,
  fetchApprovalReviewers,
  selectRbac,
} from 'src/store/slices/rbacSlice';
import { AccessDeniedView } from './AccessDeniedView';
import { RbacPageHeader } from './RbacPageHeader';
import { SectionAnalyticsSummary } from 'src/features/analytics/components/SectionAnalyticsSummary';
import { RowActionsMenu } from 'src/components/row-actions-menu';

const APPROVAL_PERMISSIONS = [
  'content.approve', 'licensing.acquisition.approve', 'media.quality.review', 'marketing.campaigns.approve',
  'finance.refunds.approve', 'finance.expenses.approve', 'finance.budgets.approve',
  'partners.directory.approve', 'cms.pages.approve', 'cms.faqs.approve', 'cms.blogs.approve', 'advertising.campaigns.approve', 'privacy.requests.approve', 'subscriptions.adjustments.approve',
];
const DOMAIN_NAMES = {
  content: 'Content review', acquisition: 'Acquisition', media: 'Media replacement', media_quality: 'Media quality',
  campaigns: 'Campaigns', refunds: 'Refunds', expenses: 'Expense claims', budgets: 'Budgets', partners: 'Partner onboarding', pages: 'Static page publication', faqs: 'FAQ publication', blogs: 'Blog publication', advertising: 'Advertising campaigns', privacy: 'Privacy requests', subscription_adjustments: 'Subscription adjustments',
};
const DOMAIN_PERMISSIONS = {
  content: 'content.approve', acquisition: 'licensing.acquisition.approve', media: 'media.quality.review', media_quality: 'media.quality.review',
  campaigns: 'marketing.campaigns.approve', refunds: 'finance.refunds.approve',
  expenses: 'finance.expenses.approve', budgets: 'finance.budgets.approve', partners: 'partners.directory.approve', pages: 'cms.pages.approve',
  faqs: 'cms.faqs.approve', blogs: 'cms.blogs.approve', advertising: 'advertising.campaigns.approve', privacy: 'privacy.requests.approve', subscription_adjustments: 'subscriptions.adjustments.approve',
};

const AssignmentSchema = zod.object({
  reviewer_id: zod.string().optional().default(''),
});

export function AdminApprovalInboxPage() {
  const dispatch = useAppDispatch();
  const { data: inboxResult, loading, error } = useAppSelector((state) => selectRbac(state).approvalInbox);
  const { user } = useAuthContext();
  const canView = hasAnyPermission(user, APPROVAL_PERMISSIONS);
  const [domain, setDomain] = useState('all');
  const [assignmentFilter, setAssignmentFilter] = useState('all');
  const [page, setPage] = useState(1);
  const [notice, setNotice] = useState('');
  const [assignmentItem, setAssignmentItem] = useState(null);
  const [reviewers, setReviewers] = useState([]);
  const [assignmentLoading, setAssignmentLoading] = useState(false);
  const [assignmentSaving, setAssignmentSaving] = useState(false);
  const [assignmentError, setAssignmentError] = useState('');
  const [historyItem, setHistoryItem] = useState(null);
  const [historyEvents, setHistoryEvents] = useState([]);
  const [historyLoading, setHistoryLoading] = useState(false);
  const [historyError, setHistoryError] = useState('');

  const filterMethods = useForm({ defaultValues: { domain: 'all', assignment: 'all' } });
  const assignmentMethods = useForm({
    resolver: zodResolver(AssignmentSchema),
    defaultValues: { reviewer_id: '' },
  });

  const load = useCallback(() => {
    if (!canView) return Promise.resolve();
    return dispatch(
      fetchApprovalInbox({
        ...(domain !== 'all' ? { domain } : {}),
        assignment: assignmentFilter,
        page,
        per_page: 25,
      })
    );
  }, [assignmentFilter, canView, dispatch, domain, page]);

  useEffect(() => { load(); }, [load]);

  if (!canView) return <AccessDeniedView />;

  const result = inboxResult || { data: [], meta: { total: 0, last_page: 1, counts_by_domain: {} } };
  const data = result.data || [];
  const meta = result.meta || { total: 0, last_page: 1, counts_by_domain: {} };

  const openAssignment = async (item) => {
    setAssignmentItem(item);
    assignmentMethods.reset({ reviewer_id: item.assignment ? String(item.assignment.user_id) : '' });
    setReviewers([]);
    setAssignmentError('');
    setAssignmentLoading(true);
    try {
      const response = await dispatch(fetchApprovalReviewers({ domain: item.domain })).unwrap();
      setReviewers(response.data || []);
    } catch (cause) {
      setAssignmentError(typeof cause === 'string' ? cause : cause?.message || 'Eligible reviewers could not be loaded.');
    } finally {
      setAssignmentLoading(false);
    }
  };

  const openAssignmentHistory = async (item) => {
    setHistoryItem(item);
    setHistoryEvents([]);
    setHistoryError('');
    setHistoryLoading(true);
    try {
      const response = await dispatch(fetchApprovalAssignmentHistory({ domain: item.domain, subjectId: item.subject_id })).unwrap();
      setHistoryEvents(response.data?.events || []);
    } catch (cause) {
      setHistoryError(typeof cause === 'string' ? cause : cause?.message || 'Assignment history could not be loaded.');
    } finally {
      setHistoryLoading(false);
    }
  };

  const saveAssignment = assignmentMethods.handleSubmit(async (formData) => {
    if (!assignmentItem) return;
    setAssignmentSaving(true);
    setAssignmentError('');
    try {
      await dispatch(assignApproval({
        domain: assignmentItem.domain,
        subjectId: assignmentItem.subject_id,
        data: {
          assigned_to: formData.reviewer_id ? Number(formData.reviewer_id) : null,
        },
      })).unwrap();
      setAssignmentItem(null);
      setNotice('Reviewer assignment saved. The department workflow still controls the final decision.');
      await load();
    } catch (cause) {
      setAssignmentError(typeof cause === 'string' ? cause : cause?.message || 'The reviewer assignment could not be saved.');
    } finally {
      setAssignmentSaving(false);
    }
  });

  return (
    <DashboardContent>
      <RbacPageHeader title="Approval inbox" description="Review pending decisions from content, licensing, finance, media and marketing. Final decisions stay in each domain’s controlled workflow." />
      <SectionAnalyticsSummary domain="approvals" defaultOpen={false} />
      <Stack direction="row" spacing={1} useFlexGap flexWrap="wrap" sx={{ mb: 2 }}>
        <Chip label={`${meta.total} pending`} color={meta.total ? 'warning' : 'default'} />
        {Object.entries(meta.counts_by_domain || {}).filter(([, count]) => count > 0).map(([key, count]) => (
          <Chip key={key} label={`${DOMAIN_NAMES[key] || key}: ${count}`} variant="outlined" />
        ))}
      </Stack>
      <Card>
        <Stack direction={{ xs: 'column', sm: 'row' }} alignItems={{ sm: 'center' }} justifyContent="space-between" spacing={2} sx={{ p: 2 }}>
          <Box>
            <Typography variant="h6">Pending approvals</Typography>
            <Typography variant="body2" color="text.secondary">This inbox aggregates authorized queues; approval rules and audit records remain owned by each department.</Typography>
          </Box>
          <Form methods={filterMethods} onSubmit={(event) => event.preventDefault()}>
            <Stack direction="row" spacing={1}>
              <Field.Select
                name="domain"
                size="small"
                label="Domain"
                fullWidth={false}
                onChange={(event) => {
                  filterMethods.setValue('domain', event.target.value);
                  setDomain(event.target.value);
                  setPage(1);
                }}
                inputProps={{ 'aria-label': 'Filter approval domain' }}
                sx={{ minWidth: 190 }}
              >
                <MenuItem value="all">All available domains</MenuItem>
                {Object.entries(DOMAIN_NAMES).filter(([key]) => hasPermission(user, DOMAIN_PERMISSIONS[key])).map(([key, name]) => <MenuItem key={key} value={key}>{name}</MenuItem>)}
              </Field.Select>
              <Field.Select
                name="assignment"
                size="small"
                label="Assignment"
                fullWidth={false}
                onChange={(event) => {
                  filterMethods.setValue('assignment', event.target.value);
                  setAssignmentFilter(event.target.value);
                  setPage(1);
                }}
                inputProps={{ 'aria-label': 'Filter reviewer assignment' }}
                sx={{ minWidth: 170 }}
              >
                <MenuItem value="all">All assignments</MenuItem>
                <MenuItem value="mine">Assigned to me</MenuItem>
                <MenuItem value="unassigned">Unassigned</MenuItem>
              </Field.Select>
              <Button onClick={load} disabled={loading}>Refresh</Button>
            </Stack>
          </Form>
        </Stack>
        {error && <Alert severity="error" sx={{ mx: 2, mb: 2 }}>{error}</Alert>}
        {notice && <Alert severity="success" onClose={() => setNotice('')} sx={{ mx: 2, mb: 2 }}>{notice}</Alert>}
        <TableContainer>
          <Table>
            <TableHead><TableRow><TableCell>Request</TableCell><TableCell>Department</TableCell><TableCell>Submitted</TableCell><TableCell>Reviewer</TableCell><TableCell>Status</TableCell><TableCell align="right">Action</TableCell></TableRow></TableHead>
            <TableBody>
              {loading && <TableSkeletonRows columns={6} rows={5} hasAvatar={false} hasAction />}
              {!loading && data.map((item) => (
                <TableRow key={item.id} hover>
                  <TableCell><Typography variant="subtitle2">{item.title}</Typography><Typography variant="caption" color="text.secondary">{item.summary || item.type}</Typography></TableCell>
                  <TableCell>{DOMAIN_NAMES[item.domain] || item.domain}</TableCell>
                  <TableCell>{item.submitted_at ? new Date(`${item.submitted_at.replace(' ', 'T')}Z`).toLocaleString() : '—'}</TableCell>
                  <TableCell>{item.assignment?.name || <Typography variant="caption" color="text.secondary">Unassigned</Typography>}</TableCell>
                  <TableCell><StatusChip status={item.status} /></TableCell>
                  <TableCell align="right"><RowActionsMenu><Stack direction="row" justifyContent="flex-end" spacing={0.5}><ActionButton action="history" disabled={historyLoading} onClick={() => openAssignmentHistory(item)}>History</ActionButton><ActionButton action="reassign" onClick={() => openAssignment(item)}>{item.assignment ? 'Reassign' : 'Assign'}</ActionButton><ActionButton action="open" component={Link} href={item.href}>Open workflow</ActionButton></Stack></RowActionsMenu></TableCell>
                </TableRow>
              ))}
              {!loading && data.length === 0 && <TableRow><TableCell colSpan={6} align="center"><Typography color="text.secondary" sx={{ py: 4 }}>{error ? 'Queue unavailable.' : 'No pending approvals in the selected scope.'}</Typography></TableCell></TableRow>}
            </TableBody>
          </Table>
        </TableContainer>
        <Stack direction="row" alignItems="center" justifyContent="space-between" sx={{ p: 2 }}>
          <Typography variant="body2" color="text.secondary">Page {page} of {Math.min(meta.last_page || 1, 20)} · {meta.total || 0} pending</Typography>
          <Stack direction="row" spacing={1}>
            <Button disabled={loading || page <= 1} onClick={() => setPage((value) => value - 1)}>Previous</Button>
            <Button disabled={loading || page >= Math.min(meta.last_page || 1, 20)} onClick={() => setPage((value) => value + 1)}>Next</Button>
          </Stack>
        </Stack>
      </Card>
      <Dialog open={Boolean(assignmentItem)} onClose={() => !assignmentSaving && setAssignmentItem(null)} fullWidth maxWidth="sm">
        <Form methods={assignmentMethods} onSubmit={saveAssignment}>
          <DialogTitle>Assign approval reviewer</DialogTitle>
          <DialogContent>
            <Stack spacing={2} sx={{ pt: 1 }}>
              <Typography variant="body2" color="text.secondary">{assignmentItem?.title} · {DOMAIN_NAMES[assignmentItem?.domain] || assignmentItem?.domain}. Only active staff with this domain’s approval permission can be assigned. This does not approve the request.</Typography>
              {assignmentError && <Alert severity="error">{assignmentError}</Alert>}
              <Field.Select name="reviewer_id" label="Reviewer" disabled={assignmentLoading || assignmentSaving} helperText={assignmentLoading ? 'Loading eligible reviewers…' : 'Select Unassigned to remove the current reviewer.'}>
                <MenuItem value="">Unassigned</MenuItem>
                {assignmentItem?.assignment && !reviewers.some((reviewer) => String(reviewer.id) === String(assignmentItem.assignment.user_id)) && (
                  <MenuItem value={String(assignmentItem.assignment.user_id)} disabled>{assignmentItem.assignment.name} (no longer eligible)</MenuItem>
                )}
                {reviewers.map((reviewer) => <MenuItem key={reviewer.id} value={String(reviewer.id)}>{reviewer.name}</MenuItem>)}
              </Field.Select>
            </Stack>
          </DialogContent>
          <DialogActions>
            <Button onClick={() => setAssignmentItem(null)} disabled={assignmentSaving}>Cancel</Button>
            <Button type="submit" variant="contained" disabled={assignmentLoading || assignmentSaving || !assignmentItem}>{assignmentSaving ? 'Saving…' : 'Save assignment'}</Button>
          </DialogActions>
        </Form>
      </Dialog>
      <Dialog open={Boolean(historyItem)} onClose={() => setHistoryItem(null)} fullWidth maxWidth="sm">
        <DialogTitle>Reviewer assignment history</DialogTitle>
        <DialogContent>
          <Stack spacing={1.5} sx={{ pt: 1 }}>
            <Typography variant="body2" color="text.secondary">{historyItem?.title} · {DOMAIN_NAMES[historyItem?.domain] || historyItem?.domain}</Typography>
            {historyError && <Alert severity="error">{historyError}</Alert>}
            {historyLoading && Array.from({ length: 3 }).map((_, index) => (
              <Box key={`history-sk-${index}`} sx={{ borderLeft: '2px solid', borderColor: 'divider', pl: 1.5, py: 0.5 }}>
                <Skeleton variant="text" width="60%" height={20} />
                <Skeleton variant="text" width="40%" height={14} />
              </Box>
            ))}
            {!historyLoading && !historyError && historyEvents.length === 0 && <Typography color="text.secondary">No reviewer assignment changes have been recorded.</Typography>}
            {historyEvents.map((event) => (
              <Box key={event.id} sx={{ borderLeft: '2px solid', borderColor: 'divider', pl: 1.5, py: 0.5 }}>
                <Typography variant="subtitle2">{event.action === 'assigned' ? `Assigned to ${event.to_reviewer}` : event.action === 'reassigned' ? `Moved from ${event.from_reviewer} to ${event.to_reviewer}` : `Removed ${event.from_reviewer} from the assignment`}</Typography>
                <Typography variant="caption" color="text.secondary">By {event.actor} · {event.created_at ? new Date(`${event.created_at.replace(' ', 'T')}Z`).toLocaleString() : 'Time unavailable'}</Typography>
              </Box>
            ))}
          </Stack>
        </DialogContent>
        <DialogActions><Button onClick={() => setHistoryItem(null)}>Close</Button></DialogActions>
      </Dialog>
    </DashboardContent>
  );
}
