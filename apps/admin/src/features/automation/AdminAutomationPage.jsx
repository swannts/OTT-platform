'use client';

import { useCallback, useEffect, useState } from 'react';
import Alert from '@mui/material/Alert';
import Button from '@mui/material/Button';
import Card from '@mui/material/Card';
import Chip from '@mui/material/Chip';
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

import { DashboardContent } from 'src/layouts/dashboard';
import { useAuthContext } from 'src/auth/hooks';
import { hasPermission } from 'src/features/rbac/permissions';
import { RbacPageHeader } from 'src/features/rbac/components/RbacPageHeader';
import { automationApi } from './automation.api';

const errorMessage = (error) => error.response?.data?.message || 'The automation request could not be completed.';
const dateLabel = (value) => value ? new Date(`${value.replace(' ', 'T').replace(/Z$/, '')}Z`).toLocaleString() : '—';
const label = (value) => String(value || '').replaceAll('_', ' ');

export function AdminAutomationPage() {
  const { user } = useAuthContext();
  const canView = hasPermission(user, 'operations.automation.view') || hasPermission(user, 'operations.automation.manage');
  const canManage = hasPermission(user, 'operations.automation.manage');
  const [rules, setRules] = useState([]);
  const [runs, setRuns] = useState([]);
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');
  const [open, setOpen] = useState(false);
  const [selected, setSelected] = useState(null);
  const [retrySelected, setRetrySelected] = useState(null);
  const [retryReason, setRetryReason] = useState('');
  const [history, setHistory] = useState(null);
  const [form, setForm] = useState({ name: '', breach_kind: 'first_response', action_type: 'notify_ticket_assignee', reason: '' });

  const load = useCallback(async () => {
    if (!canView) return;
    setLoading(true); setError('');
    try {
      const [ruleResult, runResult] = await Promise.all([automationApi.rules({ per_page: 50 }), automationApi.executions({ per_page: 25 })]);
      setRules(ruleResult.data || []); setRuns(runResult.data || []);
    } catch (cause) { setError(errorMessage(cause)); }
    finally { setLoading(false); }
  }, [canView]);

  useEffect(() => { load(); }, [load]);

  const createRule = async (event) => {
    event.preventDefault(); setError(''); setNotice('');
    try {
      await automationApi.createRule(form);
      setOpen(false); setForm({ name: '', breach_kind: 'first_response', action_type: 'notify_ticket_assignee', reason: '' });
      setNotice('Automation rule saved as a draft. Review its scope, then activate it.'); await load();
    } catch (cause) { setError(errorMessage(cause)); }
  };

  const changeStatus = async (event) => {
    event.preventDefault(); if (!selected) return;
    setError(''); setNotice('');
    try {
      await automationApi.setStatus(selected.id, { status: selected.nextStatus, reason: selected.reason });
      setSelected(null); setNotice('Rule status updated and version history recorded.'); await load();
    } catch (cause) { setError(errorMessage(cause)); }
  };

  const showHistory = async (rule) => {
    try { setHistory({ name: rule.name, versions: (await automationApi.versions(rule.id)).data || [] }); }
    catch (cause) { setError(errorMessage(cause)); }
  };

  const retryExecution = async (event) => {
    event.preventDefault();
    if (!retrySelected) return;
    setError(''); setNotice('');
    try {
      await automationApi.retryExecution(retrySelected.id, { reason: retryReason.trim() });
      setRetrySelected(null); setRetryReason('');
      setNotice('One audited manual retry was queued. The normal worker will revalidate the ticket and rule before running it.');
      await load();
    } catch (cause) { setError(errorMessage(cause)); }
  };

  return (
    <DashboardContent>
      <RbacPageHeader title="Business rules and automation" description="Configure controlled operational rules and review their idempotent execution history." />
      <Stack spacing={2}>
        {error && <Alert severity="error">{error}</Alert>}
        {notice && <Alert severity="success">{notice}</Alert>}
        {!canView ? <Alert severity="warning">You do not have permission to view automation rules.</Alert> : <>
          <Card sx={{ p: 2.5 }}>
            <Stack direction="row" justifyContent="space-between" alignItems="center" spacing={2} sx={{ mb: 2 }}>
              <div><Typography variant="h6">Automation rules</Typography><Typography variant="body2" color="text.secondary">Supported actions are limited to notifying the assigned staff member or creating one idempotent follow-up task.</Typography></div>
              {canManage && <Button variant="contained" onClick={() => { setForm({ name: '', breach_kind: 'first_response', action_type: 'notify_ticket_assignee', reason: '' }); setOpen(true); }}>Create rule</Button>}
            </Stack>
            {loading ? <Typography color="text.secondary">Loading rules…</Typography> : rules.length === 0 ? <Alert severity="info">No automation rules have been created.</Alert> :
              <TableContainer><Table size="small"><TableHead><TableRow><TableCell>Name</TableCell><TableCell>Trigger</TableCell><TableCell>Action</TableCell><TableCell>Version</TableCell><TableCell>Status</TableCell><TableCell>Updated</TableCell><TableCell align="right">Action</TableCell></TableRow></TableHead><TableBody>
                {rules.map((rule) => <TableRow key={rule.id} hover><TableCell>{rule.name}</TableCell><TableCell>{label(rule.breach_kind)} SLA breach</TableCell><TableCell>{rule.action_type === 'create_assignee_task' ? 'Create follow-up task' : 'Notify ticket assignee'}</TableCell><TableCell>v{rule.version}</TableCell><TableCell><Chip size="small" label={rule.status} color={rule.status === 'active' ? 'success' : 'default'} /></TableCell><TableCell>{dateLabel(rule.updated_at)}</TableCell><TableCell align="right"><Button size="small" onClick={() => showHistory(rule)}>History</Button>{canManage && rule.status !== 'active' && <Button size="small" onClick={() => setSelected({ id: rule.id, nextStatus: 'active', reason: '' })}>Activate</Button>}{canManage && rule.status === 'active' && <Button size="small" color="warning" onClick={() => setSelected({ id: rule.id, nextStatus: 'paused', reason: '' })}>Pause</Button>}</TableCell></TableRow>)}
              </TableBody></Table></TableContainer>}
          </Card>
          <Card sx={{ p: 2.5 }}>
            <Stack direction="row" justifyContent="space-between" alignItems="center" sx={{ mb: 2 }}><Typography variant="h6">Recent executions</Typography><Button size="small" onClick={load} disabled={loading}>Refresh</Button></Stack>
            {runs.length === 0 ? <Alert severity="info">No rule executions have been recorded.</Alert> : <TableContainer><Table size="small"><TableHead><TableRow><TableCell>Rule</TableCell><TableCell>Ticket</TableCell><TableCell>Event</TableCell><TableCell>Status</TableCell><TableCell>Attempts</TableCell><TableCell>Result</TableCell><TableCell>Created</TableCell><TableCell>Recovery</TableCell></TableRow></TableHead><TableBody>
              {runs.map((run) => <TableRow key={run.id}><TableCell>{run.rule_name}</TableCell><TableCell>{run.context?.ticket_id || '—'}</TableCell><TableCell>{label(run.context?.breach_kind)}</TableCell><TableCell><Chip size="small" label={run.status} color={run.status === 'completed' ? 'success' : run.status === 'failed' ? 'error' : 'default'} /></TableCell><TableCell>{run.attempt_count}{run.manual_retry_count ? ` · manual retry ${run.manual_retry_count}/1` : ''}</TableCell><TableCell><Stack spacing={0.25}><Typography variant="body2">{run.failure_reason || '—'}</Typography>{run.manual_retry_reason && <Typography variant="caption" color="text.secondary">Manual retry: {run.manual_retry_reason}</Typography>}</Stack></TableCell><TableCell>{dateLabel(run.created_at)}</TableCell><TableCell>{canManage && run.status === 'failed' && Number(run.attempt_count) >= 5 && Number(run.manual_retry_count || 0) === 0 ? <Button size="small" onClick={() => { setRetrySelected(run); setRetryReason(''); }}>Retry once</Button> : run.manual_retry_requested_at ? <Typography variant="caption">Requested {dateLabel(run.manual_retry_requested_at)}</Typography> : '—'}</TableCell></TableRow>)}
            </TableBody></Table></TableContainer>}
          </Card>
        </>}
      </Stack>
      <Dialog open={open} onClose={() => setOpen(false)} fullWidth maxWidth="sm"><form onSubmit={createRule}><DialogTitle>Create automation rule</DialogTitle><DialogContent><Stack spacing={2} sx={{ pt: 1 }}>
        <Alert severity="info">The rule is limited to support SLA breaches. It can notify active assigned staff or create one follow-up task; it never contacts customers or changes ticket status.</Alert>
        <TextField required label="Rule name" value={form.name} onChange={(event) => setForm({ ...form, name: event.target.value })} inputProps={{ maxLength: 120 }} />
        <TextField select label="Trigger" value={form.breach_kind} onChange={(event) => setForm({ ...form, breach_kind: event.target.value })}><MenuItem value="first_response">First response SLA is overdue</MenuItem><MenuItem value="resolution">Resolution SLA is overdue</MenuItem></TextField>
        <TextField select label="Action" value={form.action_type} onChange={(event) => setForm({ ...form, action_type: event.target.value })}><MenuItem value="notify_ticket_assignee">Notify assigned staff in-app</MenuItem><MenuItem value="create_assignee_task">Create a follow-up task</MenuItem></TextField>
        <TextField required multiline minRows={2} label="Reason for creating this rule" value={form.reason} onChange={(event) => setForm({ ...form, reason: event.target.value })} inputProps={{ maxLength: 500 }} />
      </Stack></DialogContent><DialogActions><Button onClick={() => setOpen(false)}>Cancel</Button><Button type="submit" variant="contained">Save draft</Button></DialogActions></form></Dialog>
      <Dialog open={Boolean(selected)} onClose={() => setSelected(null)} fullWidth maxWidth="sm"><form onSubmit={changeStatus}><DialogTitle>{selected?.nextStatus === 'active' ? 'Activate rule' : 'Pause rule'}</DialogTitle><DialogContent><TextField required fullWidth multiline minRows={2} sx={{ mt: 1 }} label="Reason" value={selected?.reason || ''} onChange={(event) => setSelected({ ...selected, reason: event.target.value })} inputProps={{ maxLength: 500 }} /></DialogContent><DialogActions><Button onClick={() => setSelected(null)}>Cancel</Button><Button type="submit" variant="contained">Confirm</Button></DialogActions></form></Dialog>
      <Dialog open={Boolean(retrySelected)} onClose={() => setRetrySelected(null)} fullWidth maxWidth="sm"><form onSubmit={retryExecution}><DialogTitle>Retry automation once</DialogTitle><DialogContent><Stack spacing={2} sx={{ pt: 1 }}><Alert severity="warning">This execution exhausted five automatic attempts. One additional attempt will be allowed, bringing the maximum to six. The system will recheck that the rule is active and the support SLA breach still applies.</Alert><TextField autoFocus required fullWidth multiline minRows={2} label="Reason for retry" value={retryReason} onChange={(event) => setRetryReason(event.target.value)} inputProps={{ minLength: 5, maxLength: 500 }} /></Stack></DialogContent><DialogActions><Button onClick={() => setRetrySelected(null)}>Cancel</Button><Button type="submit" variant="contained" disabled={retryReason.trim().length < 5}>Queue retry</Button></DialogActions></form></Dialog>
      <Dialog open={Boolean(history)} onClose={() => setHistory(null)} fullWidth maxWidth="md"><DialogTitle>{history?.name} · version history</DialogTitle><DialogContent><TableContainer><Table size="small"><TableHead><TableRow><TableCell>Version</TableCell><TableCell>Status</TableCell><TableCell>Changed by</TableCell><TableCell>Reason</TableCell><TableCell>Date</TableCell></TableRow></TableHead><TableBody>{(history?.versions || []).map((version) => <TableRow key={version.id}><TableCell>v{version.version}</TableCell><TableCell>{version.status}</TableCell><TableCell>{version.changed_by}</TableCell><TableCell>{version.change_reason}</TableCell><TableCell>{dateLabel(version.created_at)}</TableCell></TableRow>)}</TableBody></Table></TableContainer></DialogContent><DialogActions><Button onClick={() => setHistory(null)}>Close</Button></DialogActions></Dialog>
    </DashboardContent>
  );
}
