'use client';

import { z as zod } from 'zod';
import { useCallback, useEffect, useState } from 'react';
import { useForm } from 'react-hook-form';
import { zodResolver } from '@hookform/resolvers/zod';
import Alert from '@mui/material/Alert';
import Button from '@mui/material/Button';
import Card from '@mui/material/Card';
import Dialog from '@mui/material/Dialog';
import DialogActions from '@mui/material/DialogActions';
import DialogContent from '@mui/material/DialogContent';
import DialogTitle from '@mui/material/DialogTitle';
import MenuItem from '@mui/material/MenuItem';
import Stack from '@mui/material/Stack';
import Table from '@mui/material/Table';
import TableBody from '@mui/material/TableBody';
import TableCell from '@mui/material/TableCell';
import TableContainer from '@mui/material/TableContainer';
import TableHead from '@mui/material/TableHead';
import TableRow from '@mui/material/TableRow';
import TextField from '@mui/material/TextField';
import Typography from '@mui/material/Typography';

import { Form, Field } from 'src/components/hook-form';
import { TableSkeletonRows } from 'src/components/skeletons';

import { DashboardContent } from 'src/layouts/dashboard';
import { useAuthContext } from 'src/auth/hooks';
import { PERMISSIONS, hasPermission } from 'src/features/rbac/permissions';
import { RbacPageHeader } from 'src/features/rbac/components/RbacPageHeader';
import { StatusChip, ActionButton } from 'src/components/status';
import { useAppDispatch, useAppSelector } from 'src/store/hooks';
import {
  createAutomationRule,
  fetchAutomationOverview,
  fetchAutomationRuleVersions,
  retryAutomationExecution,
  selectOperations,
  setAutomationRuleStatus,
} from 'src/store/slices/operationsSlice';
import { RowActionsMenu } from 'src/components/row-actions-menu';

const errorMessage = (error) => (typeof error === 'string' ? error : error?.response?.data?.message || error?.message || 'The automation request could not be completed.');
const dateLabel = (value) => value ? new Date(`${value.replace(' ', 'T').replace(/Z$/, '')}Z`).toLocaleString() : '—';
const label = (value) => String(value || '').replaceAll('_', ' ');
const actionLabel = (value) => ({
  notify_ticket_assignee: 'Notify ticket assignee',
  create_assignee_task: 'Create support follow-up task',
  notify_incident_assignee: 'Notify incident assignee',
  create_incident_task: 'Create incident follow-up task',
}[value] || label(value));
const triggerLabel = (rule) => rule.trigger_type === 'operations.incident_created'
  ? 'Incident created'
  : `${label(rule.breach_kind)} SLA breach`;

const defaultCreateValues = {
  name: '',
  trigger_type: 'support.sla_breached',
  breach_kind: 'first_response',
  action_type: 'notify_ticket_assignee',
  reason: '',
};
const CreateRuleSchema = zod.object({
  name: zod.string().trim().min(1, 'Rule name is required.').max(120),
  trigger_type: zod.string().default('support.sla_breached'),
  breach_kind: zod.string().default('first_response'),
  action_type: zod.string().default('notify_ticket_assignee'),
  reason: zod.string().trim().min(1, 'Reason is required.').max(500),
});
const StatusSchema = zod.object({
  reason: zod.string().trim().min(1, 'Reason is required.').max(500),
});
const RetrySchema = zod.object({
  reason: zod.string().trim().min(5, 'Reason must be at least 5 characters.').max(500),
});

export function AdminAutomationPage() {
  const dispatch = useAppDispatch();
  const { data: overview, loading, error: fetchError } = useAppSelector((state) => selectOperations(state).automationOverview);
  const { user } = useAuthContext();
  const canView = hasPermission(user, PERMISSIONS.OPERATIONS_AUTOMATION_VIEW) || hasPermission(user, PERMISSIONS.OPERATIONS_AUTOMATION_MANAGE);
  const canManage = hasPermission(user, PERMISSIONS.OPERATIONS_AUTOMATION_MANAGE);
  const rules = overview?.rules?.data || [];
  const runs = overview?.executions?.data || [];
  const [actionError, setActionError] = useState('');
  const [notice, setNotice] = useState('');
  const [open, setOpen] = useState(false);
  const [selected, setSelected] = useState(null);
  const [retrySelected, setRetrySelected] = useState(null);
  const [history, setHistory] = useState(null);
  const error = actionError || fetchError;

  const createMethods = useForm({ resolver: zodResolver(CreateRuleSchema), defaultValues: defaultCreateValues });
  const statusMethods = useForm({ resolver: zodResolver(StatusSchema), defaultValues: { reason: '' } });
  const retryMethods = useForm({ resolver: zodResolver(RetrySchema), defaultValues: { reason: '' } });
  const triggerType = createMethods.watch('trigger_type');

  const load = useCallback(() => {
    if (!canView) return Promise.resolve();
    return dispatch(fetchAutomationOverview({ rulesParams: { per_page: 50 }, executionsParams: { per_page: 25 } }));
  }, [canView, dispatch]);

  useEffect(() => { load(); }, [load]);

  const createRule = createMethods.handleSubmit(async (data) => {
    setActionError(''); setNotice('');
    try {
      await dispatch(createAutomationRule(data)).unwrap();
      setOpen(false); createMethods.reset(defaultCreateValues);
      setNotice('Automation rule saved as a draft. Review its scope, then activate it.'); await load();
    } catch (cause) { setActionError(errorMessage(cause)); }
  });

  const changeStatus = statusMethods.handleSubmit(async (data) => {
    if (!selected) return;
    setActionError(''); setNotice('');
    try {
      await dispatch(setAutomationRuleStatus({ id: selected.id, payload: { status: selected.nextStatus, reason: data.reason } })).unwrap();
      setSelected(null); statusMethods.reset({ reason: '' }); setNotice('Rule status updated and version history recorded.'); await load();
    } catch (cause) { setActionError(errorMessage(cause)); }
  });

  const showHistory = async (rule) => {
    try { setHistory({ name: rule.name, versions: (await dispatch(fetchAutomationRuleVersions(rule.id)).unwrap()).data || [] }); }
    catch (cause) { setActionError(errorMessage(cause)); }
  };

  const retryExecution = retryMethods.handleSubmit(async (data) => {
    if (!retrySelected) return;
    setActionError(''); setNotice('');
    try {
      await dispatch(retryAutomationExecution({ id: retrySelected.id, payload: { reason: data.reason.trim() } })).unwrap();
      setRetrySelected(null); retryMethods.reset({ reason: '' });
      setNotice('One audited manual retry was queued. The worker will revalidate the source record and active rule before running it.');
      await load();
    } catch (cause) { setActionError(errorMessage(cause)); }
  });

  return (
    <DashboardContent>
      <RbacPageHeader title="Business rules and automation" description="Configure controlled operational rules and review their idempotent execution history." />
      <Stack spacing={2}>
        {error && <Alert severity="error">{error}</Alert>}
        {notice && <Alert severity="success">{notice}</Alert>}
        {!canView ? <Alert severity="warning">You do not have permission to view automation rules.</Alert> : <>
          <Card sx={{ p: 2.5 }}>
            <Stack direction="row" justifyContent="space-between" alignItems="center" spacing={2} sx={{ mb: 2 }}>
              <div><Typography variant="h6">Automation rules</Typography><Typography variant="body2" color="text.secondary">Rules currently support support SLA breaches and newly opened technical incidents, with staff-only notifications or idempotent follow-up tasks.</Typography></div>
              {canManage && <Button variant="contained" onClick={() => { createMethods.reset(defaultCreateValues); setOpen(true); }}>Create rule</Button>}
            </Stack>
            {!loading && rules.length === 0 ? <Alert severity="info">No automation rules have been created.</Alert> :
              <TableContainer><Table size="small"><TableHead><TableRow><TableCell>Name</TableCell><TableCell>Trigger</TableCell><TableCell>Action</TableCell><TableCell>Version</TableCell><TableCell>Status</TableCell><TableCell>Updated</TableCell><TableCell align="right">Action</TableCell></TableRow></TableHead><TableBody>
                {loading && <TableSkeletonRows columns={7} rows={5} hasAvatar={false} hasAction statusCol={4} />}
                {!loading && rules.map((rule) => <TableRow key={rule.id} hover><TableCell>{rule.name}</TableCell><TableCell>{triggerLabel(rule)}</TableCell><TableCell>{actionLabel(rule.action_type)}</TableCell><TableCell>v{rule.version}</TableCell><TableCell><StatusChip status={rule.status} /></TableCell><TableCell>{dateLabel(rule.updated_at)}</TableCell><TableCell align="right"><RowActionsMenu><Stack direction="row" spacing={0.5} justifyContent="flex-end"><ActionButton action="history" onClick={() => showHistory(rule)}>History</ActionButton>{canManage && rule.status !== 'active' && <ActionButton action="activate" onClick={() => { statusMethods.reset({ reason: '' }); setSelected({ id: rule.id, nextStatus: 'active' }); }}>Activate</ActionButton>}{canManage && rule.status === 'active' && <ActionButton action="pause" onClick={() => { statusMethods.reset({ reason: '' }); setSelected({ id: rule.id, nextStatus: 'paused' }); }}>Pause</ActionButton>}</Stack></RowActionsMenu></TableCell></TableRow>)}
              </TableBody></Table></TableContainer>}
          </Card>
          <Card sx={{ p: 2.5 }}>
            <Stack direction="row" justifyContent="space-between" alignItems="center" sx={{ mb: 2 }}><Typography variant="h6">Recent executions</Typography><Button size="small" onClick={load} disabled={loading}>Refresh</Button></Stack>
            {!loading && runs.length === 0 ? <Alert severity="info">No rule executions have been recorded.</Alert> : <TableContainer><Table size="small"><TableHead><TableRow><TableCell>Rule</TableCell><TableCell>Source</TableCell><TableCell>Event</TableCell><TableCell>Status</TableCell><TableCell>Attempts</TableCell><TableCell>Result</TableCell><TableCell>Created</TableCell><TableCell>Recovery</TableCell></TableRow></TableHead><TableBody>
              {loading && <TableSkeletonRows columns={8} rows={5} hasAvatar={false} hasAction statusCol={3} />}
              {!loading && runs.map((run) => <TableRow key={run.id}><TableCell>{run.rule_name}</TableCell><TableCell>{run.source_type === 'support_ticket' ? 'Ticket' : run.source_type === 'operations_incident' ? 'Incident' : label(run.source_type)} · {run.source_id || '—'}</TableCell><TableCell>{run.event_type === 'incident_created' ? 'Incident created' : label(run.event_type || run.context?.breach_kind)}</TableCell><TableCell><StatusChip status={run.status} /></TableCell><TableCell>{run.attempt_count}{run.manual_retry_count ? ` · manual retry ${run.manual_retry_count}/1` : ''}</TableCell><TableCell><Stack spacing={0.25}><Typography variant="body2">{run.failure_reason || '—'}</Typography>{run.manual_retry_reason && <Typography variant="caption" color="text.secondary">Manual retry: {run.manual_retry_reason}</Typography>}</Stack></TableCell><TableCell>{dateLabel(run.created_at)}</TableCell><TableCell><RowActionsMenu>{canManage && ['support_ticket', 'operations_incident'].includes(run.source_type) && run.status === 'failed' && Number(run.attempt_count) >= 5 && Number(run.manual_retry_count || 0) === 0 ? <ActionButton action="retry" onClick={() => { setRetrySelected(run); retryMethods.reset({ reason: '' }); }}>Retry once</ActionButton> : run.manual_retry_requested_at ? <Typography variant="caption">Requested {dateLabel(run.manual_retry_requested_at)}</Typography> : '—'}</RowActionsMenu></TableCell></TableRow>)}
            </TableBody></Table></TableContainer>}
          </Card>
        </>}
      </Stack>
      <Dialog open={open} onClose={() => setOpen(false)} fullWidth maxWidth="sm"><Form methods={createMethods} onSubmit={createRule}><DialogTitle>Create automation rule</DialogTitle><DialogContent><Stack spacing={2} sx={{ pt: 1 }}>
        <Alert severity="info">Rules only affect assigned staff. They do not contact customers, change source-record status, grant access, or bypass approval requirements.</Alert>
        <Field.Text name="name" label="Rule name *" inputProps={{ maxLength: 120 }} />
        <Field.Select
          name="trigger_type"
          label="Trigger"
          onChange={(event) => {
            const val = event.target.value;
            const incident = val === 'operations.incident_created';
            createMethods.setValue('trigger_type', val, { shouldValidate: true });
            createMethods.setValue('breach_kind', incident ? 'created' : 'first_response');
            createMethods.setValue('action_type', incident ? 'notify_incident_assignee' : 'notify_ticket_assignee');
          }}
        >
          <MenuItem value="support.sla_breached">Support SLA breach</MenuItem>
          <MenuItem value="operations.incident_created">Operations incident created</MenuItem>
        </Field.Select>
        {triggerType === 'support.sla_breached' ? (
          <Field.Select name="breach_kind" label="SLA">
            <MenuItem value="first_response">First response is overdue</MenuItem>
            <MenuItem value="resolution">Resolution is overdue</MenuItem>
          </Field.Select>
        ) : (
          <TextField fullWidth label="Event" value="Incident created" disabled />
        )}
        <Field.Select name="action_type" label="Action">
          {triggerType === 'support.sla_breached' ? [
            <MenuItem key="notify_ticket_assignee" value="notify_ticket_assignee">Notify assigned support staff in-app</MenuItem>,
            <MenuItem key="create_assignee_task" value="create_assignee_task">Create a support follow-up task</MenuItem>,
          ] : [
            <MenuItem key="notify_incident_assignee" value="notify_incident_assignee">Notify assigned incident staff in-app</MenuItem>,
            <MenuItem key="create_incident_task" value="create_incident_task">Create an incident follow-up task</MenuItem>,
          ]}
        </Field.Select>
        <Field.Text name="reason" multiline minRows={2} label="Reason for creating this rule *" inputProps={{ maxLength: 500 }} />
      </Stack></DialogContent><DialogActions><Button onClick={() => setOpen(false)}>Cancel</Button><Button type="submit" variant="contained">Save draft</Button></DialogActions></Form></Dialog>
      <Dialog open={Boolean(selected)} onClose={() => setSelected(null)} fullWidth maxWidth="sm"><Form methods={statusMethods} onSubmit={changeStatus}><DialogTitle>{selected?.nextStatus === 'active' ? 'Activate rule' : 'Pause rule'}</DialogTitle><DialogContent><Field.Text name="reason" multiline minRows={2} sx={{ mt: 1 }} label="Reason *" inputProps={{ maxLength: 500 }} /></DialogContent><DialogActions><Button onClick={() => setSelected(null)}>Cancel</Button><Button type="submit" variant="contained">Confirm</Button></DialogActions></Form></Dialog>
      <Dialog open={Boolean(retrySelected)} onClose={() => setRetrySelected(null)} fullWidth maxWidth="sm"><Form methods={retryMethods} onSubmit={retryExecution}><DialogTitle>Retry automation once</DialogTitle><DialogContent><Stack spacing={2} sx={{ pt: 1 }}><Alert severity="warning">This {retrySelected?.source_type === 'operations_incident' ? 'incident' : 'support'} execution exhausted five automatic attempts. One audited retry is allowed; the worker will recheck that the source is still eligible and its rule is active.</Alert><Field.Text name="reason" autoFocus multiline minRows={2} label="Reason for retry *" inputProps={{ minLength: 5, maxLength: 500 }} /></Stack></DialogContent><DialogActions><Button onClick={() => setRetrySelected(null)}>Cancel</Button><Button type="submit" variant="contained">Queue retry</Button></DialogActions></Form></Dialog>
      <Dialog open={Boolean(history)} onClose={() => setHistory(null)} fullWidth maxWidth="md"><DialogTitle>{history?.name} · version history</DialogTitle><DialogContent><TableContainer><Table size="small"><TableHead><TableRow><TableCell>Version</TableCell><TableCell>Status</TableCell><TableCell>Changed by</TableCell><TableCell>Reason</TableCell><TableCell>Date</TableCell></TableRow></TableHead><TableBody>{(history?.versions || []).map((version) => <TableRow key={version.id}><TableCell>v{version.version}</TableCell><TableCell>{version.status}</TableCell><TableCell>{version.changed_by}</TableCell><TableCell>{version.change_reason}</TableCell><TableCell>{dateLabel(version.created_at)}</TableCell></TableRow>)}</TableBody></Table></TableContainer></DialogContent><DialogActions><Button onClick={() => setHistory(null)}>Close</Button></DialogActions></Dialog>
    </DashboardContent>
  );
}
