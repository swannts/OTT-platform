'use client';

import { z as zod } from 'zod';
import { useCallback, useEffect, useMemo, useState } from 'react';
import { useForm } from 'react-hook-form';
import { zodResolver } from '@hookform/resolvers/zod';
import Alert from '@mui/material/Alert';
import Box from '@mui/material/Box';
import Button from '@mui/material/Button';
import Card from '@mui/material/Card';
import Chip from '@mui/material/Chip';
import Checkbox from '@mui/material/Checkbox';
import Dialog from '@mui/material/Dialog';
import DialogActions from '@mui/material/DialogActions';
import DialogContent from '@mui/material/DialogContent';
import DialogTitle from '@mui/material/DialogTitle';
import MenuItem from '@mui/material/MenuItem';
import Select from '@mui/material/Select';
import Stack from '@mui/material/Stack';
import Table from '@mui/material/Table';
import TableBody from '@mui/material/TableBody';
import TableCell from '@mui/material/TableCell';
import TableContainer from '@mui/material/TableContainer';
import TableHead from '@mui/material/TableHead';
import TablePagination from '@mui/material/TablePagination';
import TableRow from '@mui/material/TableRow';
import Typography from '@mui/material/Typography';

import { Form, Field } from 'src/components/hook-form';
import { TableSkeletonRows } from 'src/components/skeletons';
import { StatusChip, ActionButton } from 'src/components/status';
import { DashboardContent } from 'src/layouts/dashboard';
import { useAuthContext } from 'src/auth/hooks';
import { PERMISSIONS, hasPermission } from 'src/features/rbac/permissions';
import { RbacPageHeader } from 'src/features/rbac/components/RbacPageHeader';
import { SectionAnalyticsSummary } from 'src/features/analytics/components/SectionAnalyticsSummary';
import { useAppDispatch, useAppSelector } from 'src/store/hooks';
import {
  bulkUpdateAdminTasks,
  clearOperationsErrors,
  commentAdminTask,
  createAdminTask,
  createTaskRecurring,
  fetchAdminTasks,
  fetchTaskAssignees,
  fetchTaskDepartments,
  fetchTaskDetail,
  fetchTaskRecurring,
  selectOperations,
  setTaskRecurringActive,
  updateAdminTask,
} from 'src/store/slices/operationsSlice';
import { RowActionsMenu } from 'src/components/row-actions-menu';

const emptyTask = { title: '', description: '', priority: 'normal', due_at: '', reminder_at: '', assigned_to: null, department_id: '' };
const TaskSchema = zod.object({
  title: zod.string().trim().min(1, 'Task title is required.').max(160),
  description: zod.string().max(10000).optional().default(''),
  priority: zod.string().default('normal'),
  due_at: zod.string().optional().default(''),
  reminder_at: zod.string().optional().default(''),
  assigned_to: zod.any().nullable().optional().default(null),
  department_id: zod.any().nullable().optional().default(''),
});
const BulkAssignSchema = zod.object({
  assigned_to: zod.any().refine((value) => Boolean(value?.id), 'Select an active staff member.'),
});
const CommentSchema = zod.object({
  comment: zod.string().trim().min(1, 'Comment is required.').max(4000),
});
const RecurringTaskSchema = zod.object({
  title: zod.string().trim().min(3, 'Enter at least three characters.').max(191),
  cadence: zod.string().default('weekly'),
  priority: zod.string().default('normal'),
  next_run_at: zod.string().min(1, 'Choose the first run time.'),
  assigned_to: zod.any().nullable().optional().default(null),
});
const errorMessage = (error) => error.response?.data?.message || 'The task operation could not be completed.';
const dateLabel = (value) => value ? new Date(`${value.replace(' ', 'T').replace(/Z$/, '')}Z`).toLocaleString() : 'No deadline';
const humanize = (value) => String(value || '').replaceAll('_', ' ');

export function AdminTasksPage() {
  const dispatch = useAppDispatch();
  const { tasks: tasksState, taskRecurring: recurringState } = useAppSelector(selectOperations);
  const { user } = useAuthContext();
  const canView = hasPermission(user, PERMISSIONS.ADMIN_TASKS_VIEW) || hasPermission(user, PERMISSIONS.ADMIN_TASKS_CREATE) || hasPermission(user, PERMISSIONS.ADMIN_TASKS_ASSIGN);
  const canCreate = hasPermission(user, PERMISSIONS.ADMIN_TASKS_CREATE);
  const canAssign = hasPermission(user, PERMISSIONS.ADMIN_TASKS_ASSIGN);
  const [scope, setScope] = useState('assigned');
  const [status, setStatus] = useState('');
  const [priority, setPriority] = useState('');
  const [deadline, setDeadline] = useState('');
  const [appliedSearch, setAppliedSearch] = useState('');
  const [page, setPage] = useState(0);
  const rows = tasksState.data?.data || [];
  const meta = tasksState.data?.meta || { current_page: page + 1, last_page: 1, per_page: 25, total: 0 };
  const loading = tasksState.loading;
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');
  const [editorOpen, setEditorOpen] = useState(false);
  const [assignees, setAssignees] = useState([]);
  const [departments, setDepartments] = useState([]);
  const recurringRows = recurringState.data?.data || [];
  const displayError = error || tasksState.error || recurringState.error;
  const [recurringEditorOpen, setRecurringEditorOpen] = useState(false);
  const [recurringBusyId, setRecurringBusyId] = useState('');
  const [assigneeSearch, setAssigneeSearch] = useState('');
  const [detail, setDetail] = useState(null);
  const [saving, setSaving] = useState(false);
  const [selectedTaskIds, setSelectedTaskIds] = useState([]);
  const [bulkStatus, setBulkStatus] = useState('');
  const [bulkStatusConfirmOpen, setBulkStatusConfirmOpen] = useState(false);
  const [bulkAssignOpen, setBulkAssignOpen] = useState(false);

  const filterMethods = useForm({
    defaultValues: { scope: 'assigned', status: '', priority: '', deadline: '', search: '' },
  });
  const bulkStatusMethods = useForm({ defaultValues: { bulkStatus: '' } });
  const taskMethods = useForm({ resolver: zodResolver(TaskSchema), defaultValues: emptyTask });
  const bulkAssignMethods = useForm({ resolver: zodResolver(BulkAssignSchema), defaultValues: { assigned_to: null } });
  const commentMethods = useForm({ resolver: zodResolver(CommentSchema), defaultValues: { comment: '' } });
  const recurringMethods = useForm({
    resolver: zodResolver(RecurringTaskSchema),
    defaultValues: { title: '', cadence: 'weekly', priority: 'normal', next_run_at: '', assigned_to: null },
  });

  const load = useCallback(async () => {
    if (!canView) return;
    setError('');
    await dispatch(fetchAdminTasks({
      scope, page: page + 1, per_page: 25,
      ...(status ? { status } : {}), ...(priority ? { priority } : {}), ...(deadline ? { deadline } : {}), ...(appliedSearch ? { search: appliedSearch } : {}),
    }));
  }, [appliedSearch, canView, deadline, dispatch, page, priority, scope, status]);

  const loadRecurring = useCallback(async () => {
    if (!canView) return;
    await dispatch(fetchTaskRecurring());
  }, [canView, dispatch]);

  useEffect(() => { load(); }, [load]);
  useEffect(() => { loadRecurring(); }, [loadRecurring]);
  useEffect(() => { setSelectedTaskIds([]); }, [appliedSearch, deadline, page, priority, scope, status]);

  useEffect(() => {
    if (!canView) return undefined;
    let active = true;
    dispatch(fetchTaskDepartments()).unwrap().then((result) => {
      if (active) setDepartments(result.data || []);
    }).catch((cause) => {
      if (active) setError(typeof cause === 'string' ? cause : errorMessage(cause));
    });
    return () => { active = false; };
  }, [canView, dispatch]);

  useEffect(() => {
    const taskId = new URLSearchParams(window.location.search).get('task');
    if (!taskId || !/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i.test(taskId)) return;
    dispatch(fetchTaskDetail(taskId)).unwrap().then((result) => setDetail(result.data)).catch((cause) => setError(typeof cause === 'string' ? cause : errorMessage(cause)));
  }, [dispatch]);

  useEffect(() => {
    if ((!editorOpen && !bulkAssignOpen && !recurringEditorOpen) || !canAssign) return undefined;
    let active = true;
    const timer = setTimeout(async () => {
      try {
        const result = await dispatch(fetchTaskAssignees(assigneeSearch.trim() ? { search: assigneeSearch.trim() } : {})).unwrap();
        if (active) setAssignees(result.data || []);
      } catch (cause) {
        if (active) setError(typeof cause === 'string' ? cause : errorMessage(cause));
      }
    }, 250);
    return () => { active = false; clearTimeout(timer); };
  }, [assigneeSearch, bulkAssignOpen, canAssign, dispatch, editorOpen, recurringEditorOpen]);

  const openCreate = () => {
    taskMethods.reset(emptyTask);
    setAssigneeSearch('');
    setError('');
    setEditorOpen(true);
  };

  const openRecurringCreate = () => {
    recurringMethods.reset({ title: '', cadence: 'weekly', priority: 'normal', next_run_at: '', assigned_to: null });
    setAssigneeSearch('');
    setError('');
    setRecurringEditorOpen(true);
  };

  const saveRecurringTask = recurringMethods.handleSubmit(async (data) => {
    setSaving(true); setError(''); setNotice('');
    try {
      await dispatch(createTaskRecurring({
        title: data.title.trim(), cadence: data.cadence, priority: data.priority,
        next_run_at: new Date(data.next_run_at).toISOString(),
        ...(canAssign && data.assigned_to ? { assigned_to: data.assigned_to.id } : {}),
      })).unwrap();
      setRecurringEditorOpen(false);
      setNotice('Recurring task schedule created. It will create tasks at its scheduled run time.');
      await loadRecurring();
    } catch (cause) { setError(typeof cause === 'string' ? cause : errorMessage(cause)); }
    finally { setSaving(false); }
  });

  const setRecurringActive = async (schedule) => {
    setRecurringBusyId(schedule.id); setError(''); setNotice('');
    try {
      await dispatch(setTaskRecurringActive({ id: schedule.id, isActive: !schedule.is_active })).unwrap();
      setNotice(`Recurring schedule ${schedule.is_active ? 'paused' : 'resumed'}.`);
      await loadRecurring();
    } catch (cause) { setError(typeof cause === 'string' ? cause : errorMessage(cause)); }
    finally { setRecurringBusyId(''); }
  };

  const saveTask = taskMethods.handleSubmit(async (data) => {
    setSaving(true); setError(''); setNotice('');
    try {
      await dispatch(createAdminTask({
        ...data,
        due_at: data.due_at ? new Date(data.due_at).toISOString() : null,
        reminder_at: data.reminder_at ? new Date(data.reminder_at).toISOString() : null,
        ...(canAssign && data.assigned_to ? { assigned_to: data.assigned_to.id } : {}),
        department_id: data.department_id || null,
      })).unwrap();
      setEditorOpen(false); setNotice('Task created and recorded in its activity history.'); await load();
    } catch (cause) { setError(typeof cause === 'string' ? cause : errorMessage(cause)); }
    finally { setSaving(false); }
  });

  const openDetail = async (row) => {
    try { setDetail((await dispatch(fetchTaskDetail(row.id)).unwrap()).data); commentMethods.reset({ comment: '' }); }
    catch (cause) { setError(typeof cause === 'string' ? cause : errorMessage(cause)); }
  };

  const updateStatus = async (row, nextStatus) => {
    try {
      const result = await dispatch(updateAdminTask({ id: row.id, payload: { status: nextStatus } })).unwrap();
      setNotice(`Task marked ${humanize(nextStatus)}.`);
      if (detail?.id === row.id) setDetail(result.data);
      await load();
    } catch (cause) { setError(typeof cause === 'string' ? cause : errorMessage(cause)); }
  };

  const applyBulkStatus = async () => {
    if (!bulkStatus || selectedTaskIds.length === 0) return;
    setSaving(true); setError(''); setNotice('');
    try {
      const result = await dispatch(bulkUpdateAdminTasks({ task_ids: selectedTaskIds, status: bulkStatus })).unwrap();
      setBulkStatusConfirmOpen(false); setSelectedTaskIds([]); setBulkStatus(''); bulkStatusMethods.reset({ bulkStatus: '' });
      setNotice(`Updated ${result.data?.updated || 0} of ${result.data?.selected || selectedTaskIds.length} selected tasks.`);
      await load();
    } catch (cause) { setBulkStatusConfirmOpen(false); setError(typeof cause === 'string' ? cause : errorMessage(cause)); }
    finally { setSaving(false); }
  };

  const applyBulkAssignee = bulkAssignMethods.handleSubmit(async (data) => {
    if (!data.assigned_to || selectedTaskIds.length === 0) return;
    setSaving(true); setError(''); setNotice('');
    try {
      const result = await dispatch(bulkUpdateAdminTasks({ task_ids: selectedTaskIds, assigned_to: data.assigned_to.id })).unwrap();
      setBulkAssignOpen(false); bulkAssignMethods.reset({ assigned_to: null }); setAssigneeSearch(''); setSelectedTaskIds([]);
      setNotice(`Reassigned ${result.data?.updated || 0} of ${result.data?.selected || selectedTaskIds.length} selected tasks.`);
      await load();
    } catch (cause) { setError(typeof cause === 'string' ? cause : errorMessage(cause)); }
    finally { setSaving(false); }
  });

  const toggleTaskSelection = (taskId) => setSelectedTaskIds((current) => (
    current.includes(taskId) ? current.filter((id) => id !== taskId) : [...current, taskId]
  ));
  const pageTaskIds = rows.map((task) => task.id);
  const allPageSelected = pageTaskIds.length > 0 && pageTaskIds.every((id) => selectedTaskIds.includes(id));
  const somePageSelected = pageTaskIds.some((id) => selectedTaskIds.includes(id));
  const selectPageTasks = (checked) => {
    const next = checked
      ? Array.from(new Set([...selectedTaskIds, ...pageTaskIds]))
      : selectedTaskIds.filter((id) => !pageTaskIds.includes(id));
    if (next.length > 50) {
      setError('Bulk actions are limited to 50 tasks. Clear some selections first.');
      return;
    }
    setError('');
    setSelectedTaskIds(next);
  };

  const addComment = commentMethods.handleSubmit(async (data) => {
    if (!detail) return;
    setSaving(true); setError('');
    try {
      setDetail((await dispatch(commentAdminTask({ id: detail.id, comment: data.comment.trim() })).unwrap()).data);
      commentMethods.reset({ comment: '' });
    } catch (cause) { setError(typeof cause === 'string' ? cause : errorMessage(cause)); }
    finally { setSaving(false); }
  });

  const handleSearch = filterMethods.handleSubmit((data) => {
    const trimmed = (data.search || '').trim();
    if (trimmed && trimmed.length < 2) {
      setError('Enter at least two characters to search tasks.');
      return;
    }
    setError('');
    setPage(0);
    setAppliedSearch(trimmed);
  });

  const title = useMemo(() => canAssign ? 'Administrative tasks' : 'My tasks', [canAssign]);
  if (!canView) return <DashboardContent><Alert severity="error">You do not have permission to view administrative tasks.</Alert></DashboardContent>;

  return <DashboardContent>
    <Stack spacing={2.5}>
      <RbacPageHeader title={title} description="Assign work to active staff, track deadlines and status, and keep comments and task history together." action={canCreate ? <Button variant="contained" onClick={openCreate}>Create task</Button> : null} />
      <SectionAnalyticsSummary domain="tasks" defaultOpen={false} />
      {displayError && <Alert severity="error" onClose={() => { setError(''); dispatch(clearOperationsErrors()); }}>{displayError}</Alert>}
      {notice && <Alert severity="success" onClose={() => setNotice('')}>{notice}</Alert>}
      {canCreate && <Card sx={{ p: 2 }}>
        <Stack spacing={1.5}>
          <Stack direction={{ xs: 'column', sm: 'row' }} alignItems={{ sm: 'center' }} spacing={1}>
            <Box sx={{ flexGrow: 1 }}>
              <Typography variant="h6">Recurring task schedules</Typography>
              <Typography variant="body2" color="text.secondary">Automatically create a fresh task on each scheduled daily, weekly, or monthly run.</Typography>
            </Box>
            <Button variant="outlined" onClick={openRecurringCreate}>Create recurring schedule</Button>
          </Stack>
          <TableContainer>
            <Table size="small">
              <TableHead><TableRow><TableCell>Schedule</TableCell><TableCell>Cadence</TableCell><TableCell>Assignee</TableCell><TableCell>Next run</TableCell><TableCell>Status</TableCell><TableCell align="right">Action</TableCell></TableRow></TableHead>
              <TableBody>
                {recurringRows.map((schedule) => {
                  const canManageSchedule = canAssign || String(schedule.created_by) === String(user?.id);
                  return <TableRow key={schedule.id}>
                    <TableCell><Typography variant="subtitle2">{schedule.title}</Typography><Typography variant="caption" color="text.secondary">{humanize(schedule.priority)} priority</Typography></TableCell>
                    <TableCell>{humanize(schedule.cadence)}</TableCell>
                    <TableCell>{schedule.assignee || 'Unassigned'}</TableCell>
                    <TableCell>{dateLabel(schedule.next_run_at)}</TableCell>
                    <TableCell><StatusChip status={schedule.is_active ? 'active' : 'paused'} /></TableCell>
                    <TableCell align="right"><RowActionsMenu>{canManageSchedule && <ActionButton action={schedule.is_active ? 'pause' : 'activate'} disabled={recurringBusyId === schedule.id} onClick={() => setRecurringActive(schedule)}>{schedule.is_active ? 'Pause' : 'Resume'}</ActionButton>}</RowActionsMenu></TableCell>
                  </TableRow>;
                })}
                {recurringRows.length === 0 && <TableRow><TableCell colSpan={6} align="center"><Typography color="text.secondary" sx={{ py: 2 }}>No recurring schedules are visible to you.</Typography></TableCell></TableRow>}
              </TableBody>
            </Table>
          </TableContainer>
          <Typography variant="caption" color="text.secondary">Schedules are processed by the configured Laravel scheduler. Pausing a schedule does not cancel tasks it already created.</Typography>
        </Stack>
      </Card>}
      <Card sx={{ p: 2 }}>
        <Form methods={filterMethods} onSubmit={handleSearch}>
          <Stack direction={{ xs: 'column', lg: 'row' }} spacing={1.5}>
            <Field.Select
              name="scope"
              size="small"
              label="Scope"
              fullWidth={false}
              sx={{ minWidth: 160 }}
              onChange={(event) => {
                const val = event.target.value;
                filterMethods.setValue('scope', val);
                setScope(val);
                setPage(0);
              }}
            >
              <MenuItem value="assigned">Assigned to me</MenuItem>
              <MenuItem value="created">Created by me</MenuItem>
              {departments.length > 0 && <MenuItem value="department">My departments</MenuItem>}
              {canAssign && <MenuItem value="all">All staff tasks</MenuItem>}
            </Field.Select>
            <Field.Select
              name="status"
              size="small"
              label="Status"
              fullWidth={false}
              sx={{ minWidth: 150 }}
              onChange={(event) => {
                const val = event.target.value;
                filterMethods.setValue('status', val);
                setStatus(val);
                setPage(0);
              }}
            >
              <MenuItem value="">All statuses</MenuItem>
              <MenuItem value="open">Open</MenuItem>
              <MenuItem value="in_progress">In progress</MenuItem>
              <MenuItem value="completed">Completed</MenuItem>
              <MenuItem value="cancelled">Cancelled</MenuItem>
            </Field.Select>
            <Field.Select
              name="priority"
              size="small"
              label="Priority"
              fullWidth={false}
              sx={{ minWidth: 150 }}
              onChange={(event) => {
                const val = event.target.value;
                filterMethods.setValue('priority', val);
                setPriority(val);
                setPage(0);
              }}
            >
              <MenuItem value="">All priorities</MenuItem>
              <MenuItem value="urgent">Urgent</MenuItem>
              <MenuItem value="high">High</MenuItem>
              <MenuItem value="medium">Medium</MenuItem>
              <MenuItem value="normal">Normal</MenuItem>
              <MenuItem value="low">Low</MenuItem>
            </Field.Select>
            <Field.Select
              name="deadline"
              size="small"
              label="Deadline"
              fullWidth={false}
              sx={{ minWidth: 150 }}
              onChange={(event) => {
                const val = event.target.value;
                filterMethods.setValue('deadline', val);
                setDeadline(val);
                setPage(0);
              }}
            >
              <MenuItem value="">All deadlines</MenuItem>
              <MenuItem value="overdue">Overdue</MenuItem>
              <MenuItem value="upcoming">Upcoming</MenuItem>
            </Field.Select>
            <Field.Text name="search" size="small" label="Search tasks" />
            <Button type="submit" variant="outlined">Search</Button>
          </Stack>
        </Form>
      </Card>
      {selectedTaskIds.length > 0 && <Card sx={{ p: 1.5 }}>
        <Form methods={bulkStatusMethods} onSubmit={(e) => e.preventDefault()}>
          <Stack direction={{ xs: 'column', md: 'row' }} alignItems={{ md: 'center' }} spacing={1.5}>
            <Typography variant="body2" sx={{ flexGrow: 1 }}>{selectedTaskIds.length} task{selectedTaskIds.length === 1 ? '' : 's'} selected (up to 50 per action).</Typography>
            <Field.Select
              name="bulkStatus"
              size="small"
              label="Change status"
              fullWidth={false}
              sx={{ minWidth: 180 }}
              onChange={(event) => {
                const val = event.target.value;
                bulkStatusMethods.setValue('bulkStatus', val);
                setBulkStatus(val);
              }}
            >
              <MenuItem value="">None</MenuItem>
              {['open', 'in_progress', 'completed', 'cancelled'].map((value) => <MenuItem key={value} value={value}>{humanize(value)}</MenuItem>)}
            </Field.Select>
            <Button variant="outlined" disabled={!bulkStatus || saving || selectedTaskIds.length > 50} onClick={() => setBulkStatusConfirmOpen(true)}>Apply status</Button>
            {canAssign && <Button variant="outlined" onClick={() => { bulkAssignMethods.reset({ assigned_to: null }); setAssigneeSearch(''); setBulkAssignOpen(true); }} disabled={saving || selectedTaskIds.length > 50}>Reassign</Button>}
            <Button onClick={() => setSelectedTaskIds([])} disabled={saving}>Clear selection</Button>
          </Stack>
        </Form>
      </Card>}
      <TableContainer component={Card}>
        <Table size="small">
          <TableHead><TableRow><TableCell padding="checkbox"><Checkbox checked={allPageSelected} indeterminate={!allPageSelected && somePageSelected} onChange={(event) => selectPageTasks(event.target.checked)} inputProps={{ 'aria-label': 'Select all tasks on this page' }} /></TableCell><TableCell>Task</TableCell><TableCell>Assignee</TableCell><TableCell>Department</TableCell><TableCell>Priority</TableCell><TableCell>Deadline</TableCell><TableCell>Status</TableCell><TableCell align="right">Actions</TableCell></TableRow></TableHead>
          <TableBody>
            {loading && <TableSkeletonRows columns={8} rows={5} hasAvatar={false} hasAction />}
            {!loading && rows.map((task) => <TableRow hover key={task.id}>
              <TableCell padding="checkbox"><Checkbox checked={selectedTaskIds.includes(task.id)} disabled={!selectedTaskIds.includes(task.id) && selectedTaskIds.length >= 50} onChange={() => toggleTaskSelection(task.id)} inputProps={{ 'aria-label': `Select ${task.title}` }} /></TableCell>
              <TableCell><Typography variant="subtitle2">{task.title}</Typography><Typography variant="caption" color="text.secondary">{task.description || `Created ${dateLabel(task.created_at)}`}</Typography>{task.reminder_at && <Typography display="block" variant="caption" color="text.secondary">Reminder {task.reminder_sent_at ? `sent ${dateLabel(task.reminder_sent_at)}` : `at ${dateLabel(task.reminder_at)}`}</Typography>}</TableCell>
              <TableCell>{task.assignee || 'Unassigned'}</TableCell>
              <TableCell>{task.department || '—'}</TableCell>
              <TableCell><StatusChip status={task.priority} /></TableCell>
              <TableCell>{dateLabel(task.due_at)}</TableCell>
              <TableCell>{canAssign || String(task.assigned_to) === String(user?.id) || String(task.created_by) === String(user?.id) || departments.some((department) => department.id === task.department_id) ? <Select size="small" value={task.status} aria-label={`Update status for ${task.title}`} onChange={(event) => updateStatus(task, event.target.value)}>{['open', 'in_progress', 'completed', 'cancelled'].map((value) => <MenuItem key={value} value={value}>{humanize(value)}</MenuItem>)}</Select> : <StatusChip status={task.status} />}</TableCell>
              <TableCell align="right"><RowActionsMenu><ActionButton action="history" onClick={() => openDetail(task)}>Activity</ActionButton></RowActionsMenu></TableCell>
            </TableRow>)}
            {!loading && rows.length === 0 && <TableRow><TableCell colSpan={8} align="center"><Typography color="text.secondary" sx={{ py: 4 }}>No tasks match this view.</Typography></TableCell></TableRow>}
          </TableBody>
        </Table>
        <TablePagination component="div" count={meta.total || 0} page={page} rowsPerPage={25} rowsPerPageOptions={[25]} onPageChange={(_, next) => setPage(next)} />
      </TableContainer>
    </Stack>

    <Dialog open={editorOpen} onClose={() => !saving && setEditorOpen(false)} fullWidth maxWidth="sm">
      <Form methods={taskMethods} onSubmit={saveTask}>
        <DialogTitle>Create administrative task</DialogTitle>
        <DialogContent><Stack spacing={2} sx={{ pt: 1 }}>
          <Field.Text name="title" label="Task title *" inputProps={{ maxLength: 160 }} />
          <Field.Text name="description" multiline minRows={3} label="Description" inputProps={{ maxLength: 10000 }} />
          {departments.length > 0 && <Field.Select name="department_id" label="Department task (optional)">
            <MenuItem value="">Personal task</MenuItem>
            {departments.map((department) => <MenuItem key={department.id} value={department.id}>{department.name}</MenuItem>)}
          </Field.Select>}
          <Stack direction={{ xs: 'column', sm: 'row' }} spacing={2}>
            <Field.Select name="priority" label="Priority">
              <MenuItem value="low">Low</MenuItem>
              <MenuItem value="medium">Medium</MenuItem>
              <MenuItem value="normal">Normal</MenuItem>
              <MenuItem value="high">High</MenuItem>
              <MenuItem value="urgent">Urgent</MenuItem>
            </Field.Select>
            <Field.DateTimePicker name="due_at" label="Due date" valueFormat="YYYY-MM-DDTHH:mm" />
          </Stack>
          <Field.DateTimePicker name="reminder_at" label="Reminder time (optional)" valueFormat="YYYY-MM-DDTHH:mm" slotProps={{ textField: { helperText: 'Send one in-app reminder to the assigned staff member. Uses your device time zone.' } }} />
          {canAssign && (
            <Field.Autocomplete
              name="assigned_to"
              label="Assign to"
              helperText="Search active staff. Leave blank to assign to yourself."
              options={assignees}
              inputValue={assigneeSearch}
              onInputChange={(_, value, reason) => {
                setAssigneeSearch(value);
                if (reason === 'input') taskMethods.setValue('assigned_to', null);
              }}
              getOptionLabel={(option) => option?.name || ''}
              isOptionEqualToValue={(option, value) => option.id === value.id}
            />
          )}
        </Stack></DialogContent>
        <DialogActions><Button onClick={() => setEditorOpen(false)} disabled={saving}>Cancel</Button><Button type="submit" variant="contained" disabled={saving}>Create task</Button></DialogActions>
      </Form>
    </Dialog>

    <Dialog open={recurringEditorOpen} onClose={() => !saving && setRecurringEditorOpen(false)} fullWidth maxWidth="sm">
      <Form methods={recurringMethods} onSubmit={saveRecurringTask}>
        <DialogTitle>Create recurring task schedule</DialogTitle>
        <DialogContent><Stack spacing={2} sx={{ pt: 1 }}>
          <Field.Text name="title" label="Task title *" inputProps={{ maxLength: 191 }} />
          <Stack direction={{ xs: 'column', sm: 'row' }} spacing={2}>
            <Field.Select name="cadence" label="Repeat">
              <MenuItem value="daily">Daily</MenuItem><MenuItem value="weekly">Weekly</MenuItem><MenuItem value="monthly">Monthly</MenuItem>
            </Field.Select>
            <Field.Select name="priority" label="Priority">
              <MenuItem value="low">Low</MenuItem><MenuItem value="normal">Normal</MenuItem><MenuItem value="medium">Medium</MenuItem><MenuItem value="high">High</MenuItem><MenuItem value="urgent">Urgent</MenuItem>
            </Field.Select>
          </Stack>
          <Field.DateTimePicker name="next_run_at" label="First run *" valueFormat="YYYY-MM-DDTHH:mm" slotProps={{ textField: { helperText: 'Uses your device time zone; later runs follow the selected cadence.' } }} />
          {canAssign && <Field.Autocomplete
            name="assigned_to"
            label="Assign generated tasks to"
            helperText="Leave blank to assign generated tasks to you."
            options={assignees}
            inputValue={assigneeSearch}
            onInputChange={(_, value, reason) => {
              setAssigneeSearch(value);
              if (reason === 'input') recurringMethods.setValue('assigned_to', null);
            }}
            getOptionLabel={(option) => option?.name || ''}
            isOptionEqualToValue={(option, value) => option.id === value.id}
          />}
        </Stack></DialogContent>
        <DialogActions><Button onClick={() => setRecurringEditorOpen(false)} disabled={saving}>Cancel</Button><Button type="submit" variant="contained" disabled={saving}>Create schedule</Button></DialogActions>
      </Form>
    </Dialog>

    <Dialog open={bulkAssignOpen} onClose={() => !saving && setBulkAssignOpen(false)} fullWidth maxWidth="sm">
      <Form methods={bulkAssignMethods} onSubmit={applyBulkAssignee}>
        <DialogTitle>Reassign selected tasks</DialogTitle>
        <DialogContent><Stack spacing={2} sx={{ pt: 1 }}>
          <Typography variant="body2" color="text.secondary">Assign {selectedTaskIds.length} selected tasks to one active staff member. Every task is checked again before any changes are saved.</Typography>
          <Field.Autocomplete
            name="assigned_to"
            label="Assign to active staff"
            options={assignees}
            inputValue={assigneeSearch}
            onInputChange={(_, value, reason) => {
              setAssigneeSearch(value);
              if (reason === 'input') bulkAssignMethods.setValue('assigned_to', null);
            }}
            getOptionLabel={(option) => option?.name || ''}
            isOptionEqualToValue={(option, value) => option.id === value.id}
          />
        </Stack></DialogContent>
        <DialogActions><Button onClick={() => setBulkAssignOpen(false)} disabled={saving}>Cancel</Button><Button type="submit" variant="contained" disabled={saving || selectedTaskIds.length > 50}>Reassign tasks</Button></DialogActions>
      </Form>
    </Dialog>

    <Dialog open={bulkStatusConfirmOpen} onClose={() => !saving && setBulkStatusConfirmOpen(false)} fullWidth maxWidth="xs">
      <DialogTitle>Confirm bulk status change</DialogTitle>
      <DialogContent><Typography>Change the status of {selectedTaskIds.length} selected task{selectedTaskIds.length === 1 ? '' : 's'} to “{humanize(bulkStatus)}”?</Typography><Typography variant="body2" color="text.secondary" sx={{ mt: 1 }}>The operation updates all selected tasks together or makes no changes. Participants will receive in-app notices.</Typography></DialogContent>
      <DialogActions><Button onClick={() => setBulkStatusConfirmOpen(false)} disabled={saving}>Cancel</Button><Button variant="contained" disabled={saving || !bulkStatus || selectedTaskIds.length === 0} onClick={applyBulkStatus}>Confirm change</Button></DialogActions>
    </Dialog>

    <Dialog open={Boolean(detail)} onClose={() => setDetail(null)} fullWidth maxWidth="md">
      {detail && <>
        <DialogTitle>{detail.title}</DialogTitle>
        <DialogContent><Stack spacing={2}>
          <Typography color="text.secondary">{detail.description || 'No description provided.'}</Typography>
          <Stack direction="row" spacing={1} useFlexGap flexWrap="wrap"><StatusChip status={detail.status} /><StatusChip status={detail.priority} /><Chip label={detail.assignee || 'Unassigned'} />{detail.due_at && <Chip label={`Due ${dateLabel(detail.due_at)}`} />}{detail.reminder_at && <Chip label={detail.reminder_sent_at ? `Reminder sent ${dateLabel(detail.reminder_sent_at)}` : `Reminder ${dateLabel(detail.reminder_at)}`} />}</Stack>
          <Typography variant="subtitle2">Comments</Typography>
          {(detail.comments || []).map((entry) => <Box key={entry.id} sx={{ p: 1.5, bgcolor: 'action.hover', borderRadius: 1 }}><Typography variant="body2">{entry.body}</Typography><Typography variant="caption" color="text.secondary">{entry.author} · {dateLabel(entry.created_at)}</Typography></Box>)}
          <Form methods={commentMethods} onSubmit={addComment}><Stack direction={{ xs: 'column', sm: 'row' }} spacing={1}><Field.Text name="comment" size="small" label="Add an internal comment" inputProps={{ maxLength: 4000 }} /><Button type="submit" disabled={saving} variant="outlined">Comment</Button></Stack></Form>
          <Typography variant="subtitle2">Activity history</Typography>
          {(detail.events || []).map((event) => <Typography variant="body2" color="text.secondary" key={event.id}>{event.actor} {humanize(event.event)} · {dateLabel(event.created_at)}</Typography>)}
          {(detail.escalations || []).length > 0 && <>
            <Typography variant="subtitle2">Overdue escalations</Typography>
            {detail.escalations.map((entry) => (
              <Typography variant="body2" color="text.secondary" key={entry.id}>
                {entry.assignee}’s task was escalated to {entry.recipient} after its due date {dateLabel(entry.due_at)} · {dateLabel(entry.created_at)}
              </Typography>
            ))}
          </>}
        </Stack></DialogContent>
        <DialogActions><Button onClick={() => setDetail(null)}>Close</Button></DialogActions>
      </>}
    </Dialog>
  </DashboardContent>;
}
