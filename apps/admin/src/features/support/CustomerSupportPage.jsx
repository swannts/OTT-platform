'use client';

import { z as zod } from 'zod';
import { useCallback, useEffect, useMemo, useState } from 'react';
import { useForm } from 'react-hook-form';
import { zodResolver } from '@hookform/resolvers/zod';
import { fMinorCurrency } from 'src/utils/format-number';
import { useUrlTabs } from 'src/hooks/use-url-tabs';
import Alert from '@mui/material/Alert';
import Button from '@mui/material/Button';
import Box from '@mui/material/Box';
import Card from '@mui/material/Card';
import CardContent from '@mui/material/CardContent';
import Chip from '@mui/material/Chip';
import Dialog from '@mui/material/Dialog';
import DialogActions from '@mui/material/DialogActions';
import DialogContent from '@mui/material/DialogContent';
import DialogTitle from '@mui/material/DialogTitle';
import Grid from '@mui/material/Grid';
import InputAdornment from '@mui/material/InputAdornment';
import MenuItem from '@mui/material/MenuItem';
import Stack from '@mui/material/Stack';
import Tab from '@mui/material/Tab';
import Tabs from '@mui/material/Tabs';
import Table from '@mui/material/Table';
import TableBody from '@mui/material/TableBody';
import TableCell from '@mui/material/TableCell';
import TableContainer from '@mui/material/TableContainer';
import TableHead from '@mui/material/TableHead';
import TablePagination from '@mui/material/TablePagination';
import TableRow from '@mui/material/TableRow';
import Typography from '@mui/material/Typography';
import { Form, Field } from 'src/components/hook-form';
import { DashboardContent } from 'src/layouts/dashboard';
import { useAuthContext } from 'src/auth/hooks';
import { PERMISSIONS, hasAnyPermission, hasPermission } from 'src/features/rbac/permissions';
import { RbacPageHeader } from 'src/features/rbac/components/RbacPageHeader';
import { useAppDispatch, useAppSelector } from 'src/store/hooks';
import {
  addSupportTicketNote,
  createSupportTicket,
  escalateBreachedSupportSla,
  escalateSupportTicket,
  fetchSupportAssignees,
  fetchSupportCustomer,
  fetchSupportCustomerDevices,
  fetchSupportCustomerPayments,
  fetchSupportCustomerPlayback,
  fetchSupportOverview,
  fetchSupportResponseTemplates,
  fetchSupportSlaPolicies,
  fetchSupportTicketDetail,
  fetchSupportTickets,
  logSupportFirstResponse,
  replySupportTicket,
  revokeSupportDevice,
  revokeSupportPlaybackSession,
  saveSupportResponseTemplate,
  saveSupportSlaPolicy,
  searchSupportCustomers,
  selectCustomers,
  submitSupportSurvey,
  updateSupportTicket,
  uploadSupportAttachment,
} from 'src/store/slices/customersSlice';
import { Iconify } from 'src/components/iconify';
import { SectionAnalyticsSummary } from 'src/features/analytics/components/SectionAnalyticsSummary';
import { StatusChip, ActionButton } from 'src/components/status';
import { TableSkeletonRows } from 'src/components/skeletons';
import { RowActionsMenu } from 'src/components/row-actions-menu';

const errorText = (error) => (typeof error === 'string' ? error : error?.response?.data?.message || error?.message || 'The support request could not be completed.');
const dateText = (value) => (value ? new Date(value).toLocaleString() : '—');
const paginationMeta = (response) => response?.meta || {
  total: response?.total || 0,
  current_page: response?.current_page || 1,
  last_page: response?.last_page || 1,
};
const emptyTemplate = { title: '', title_bn: '', category: '', body_en: '', body_bn: '', is_active: true, reason: '' };
const defaultSlaValues = { category: 'general', priority: 'normal', first_response_minutes: '', resolution_minutes: '', is_active: true, reason: '' };
const defaultCreateTicketValues = { customer_id: '', subject: '', category: 'general', priority: 'normal', assigned_to: '', description: '' };
const defaultTicketFilters = { search: '', status: '', priority: '', category: '', assigned_to: '', escalated: '', sla: '' };

const SlaPolicySchema = zod.object({
  category: zod.string().min(1),
  priority: zod.string().min(1),
  first_response_minutes: zod.coerce.number().min(1).max(10080),
  resolution_minutes: zod.coerce.number().min(1).max(10080),
  is_active: zod.boolean().default(true),
  reason: zod.string().trim().min(5, 'Change reason must be at least 5 characters.').max(500),
});

const CreateTicketSchema = zod.object({
  customer_id: zod.coerce.number().min(1, 'Customer ID is required.'),
  subject: zod.string().trim().min(1, 'Subject is required.').max(180),
  category: zod.string().min(1),
  priority: zod.string().min(1),
  assigned_to: zod.union([zod.string(), zod.number()]).optional().default(''),
  description: zod.string().trim().min(1, 'Issue details are required.'),
});

const FirstResponseSchema = zod.object({
  channel: zod.string().min(1),
  summary: zod.string().trim().min(3, 'Summary must be at least 3 characters.').max(2000),
});

const NoteSchema = zod.object({
  note: zod.string().trim().min(1, 'Internal note is required.'),
});

const EscalateSchema = zod.object({
  target: zod.string().min(1),
  reason: zod.string().trim().min(1, 'Escalation reason is required.'),
});

const TemplateSchema = zod.object({
  title: zod.string().trim().min(1, 'Title (English) is required.').max(120),
  title_bn: zod.string().trim().min(1, 'Title (Bangla) is required.').max(120),
  category: zod.string().optional().default(''),
  is_active: zod.boolean().default(true),
  body_en: zod.string().trim().min(1, 'Response (English) is required.').max(5000),
  body_bn: zod.string().trim().min(1, 'Response (Bangla) is required.').max(5000),
  reason: zod.string().trim().min(8, 'Change reason must be at least 8 characters.').max(500),
});

function Metric({ label, value }) {
  return <Card><CardContent><Typography variant="body2" color="text.secondary">{label}</Typography><Typography variant="h4">{value ?? '—'}</Typography></CardContent></Card>;
}

export function CustomerSupportPage() {
  const dispatch = useAppDispatch();
  const { supportOverview, supportTickets } = useAppSelector(selectCustomers);
  const overview = supportOverview.data;
  const tickets = supportTickets.data?.data || [];
  const ticketMeta = useMemo(() => paginationMeta(supportTickets.data), [supportTickets.data]);
  const ticketLoading = supportTickets.loading;
  const { user } = useAuthContext();
  const canTickets = hasPermission(user, PERMISSIONS.SUPPORT_TICKETS_MANAGE);
  const canManageSla = hasPermission(user, PERMISSIONS.SUPPORT_SLA_MANAGE);
  const canViewTemplates = hasPermission(user, PERMISSIONS.SUPPORT_TEMPLATES_VIEW);
  const canManageTemplates = hasPermission(user, PERMISSIONS.SUPPORT_TEMPLATES_MANAGE);
  const canAccounts = hasPermission(user, PERMISSIONS.SUPPORT_ACCOUNTS_VIEW);
  const canPayments = hasPermission(user, PERMISSIONS.SUPPORT_PAYMENTS_VIEW);
  const canDevices = hasPermission(user, PERMISSIONS.SUPPORT_DEVICES_VIEW);
  const canPlayback = hasPermission(user, PERMISSIONS.SUPPORT_PLAYBACK_VIEW);
  const canRevoke = hasPermission(user, PERMISSIONS.SUPPORT_SESSIONS_REVOKE);
  const canAccess = hasAnyPermission(user, [PERMISSIONS.SUPPORT_TICKETS_MANAGE, PERMISSIONS.SUPPORT_ACCOUNTS_VIEW]);
  const visibleSupportTabs = useMemo(
    () => [...(canTickets ? ['tickets'] : []), ...(canAccounts ? ['customer-360'] : [])],
    [canAccounts, canTickets],
  );
  const { value: tab, onChange: handleTabChange } = useUrlTabs('/dashboard/support', visibleSupportTabs, visibleSupportTabs[0]);
  const [ticketPage, setTicketPage] = useState(0);
  const [ticketRowsPerPage, setTicketRowsPerPage] = useState(25);
  const [ticketFilters, setTicketFilters] = useState(defaultTicketFilters);
  const [assignees, setAssignees] = useState([]);
  const [slaPolicies, setSlaPolicies] = useState([]);
  const [responseTemplates, setResponseTemplates] = useState([]);
  const [templateDialog, setTemplateDialog] = useState(false);
  const [editingTemplateId, setEditingTemplateId] = useState(null);
  const [responseTemplateId, setResponseTemplateId] = useState('');
  const [responseLanguage, setResponseLanguage] = useState('en');
  const [selectedTicket, setSelectedTicket] = useState(null);
  const [customers, setCustomers] = useState([]);
  const [customer, setCustomer] = useState(null);
  const [payments, setPayments] = useState([]);
  const [devices, setDevices] = useState([]);
  const [playback, setPlayback] = useState(null);
  const [search, setSearch] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');
  const selectedResponseTemplate = responseTemplates.find((item) => item.id === responseTemplateId && item.is_active);

  const slaMethods = useForm({ resolver: zodResolver(SlaPolicySchema), defaultValues: defaultSlaValues });
  const createTicketMethods = useForm({ resolver: zodResolver(CreateTicketSchema), defaultValues: defaultCreateTicketValues });
  const ticketFilterMethods = useForm({ defaultValues: defaultTicketFilters });
  const ticketActionMethods = useForm({
    values: {
      status: selectedTicket?.status || 'open',
      category: selectedTicket?.category || 'general',
      priority: selectedTicket?.priority || 'normal',
      assigned_to: selectedTicket?.assigned_to ? String(selectedTicket.assigned_to) : '',
    },
  });
  const templateCopyMethods = useForm({ defaultValues: { responseTemplateId: '', responseLanguage: 'en' } });
  const firstResponseMethods = useForm({ resolver: zodResolver(FirstResponseSchema), defaultValues: { channel: 'email', summary: '' } });
  const noteMethods = useForm({ resolver: zodResolver(NoteSchema), defaultValues: { note: '' } });
  const escalateMethods = useForm({ resolver: zodResolver(EscalateSchema), defaultValues: { target: 'technical_operations', reason: '' } });
  const templateMethods = useForm({ resolver: zodResolver(TemplateSchema), defaultValues: emptyTemplate });
  const customerSearchMethods = useForm({ defaultValues: { search: '' } });

  const loadSupport = useCallback(async () => {
    const result = { customers: [] };
    const tasks = [];
    if (canTickets) {
      tasks.push(dispatch(fetchSupportOverview()));
      tasks.push(dispatch(fetchSupportAssignees()).unwrap().then((value) => { result.assignees = value; }));
      if (canManageSla) tasks.push(dispatch(fetchSupportSlaPolicies()).unwrap().then((value) => { result.slaPolicies = value; }));
      if (canViewTemplates) tasks.push(dispatch(fetchSupportResponseTemplates()).unwrap().then((value) => { result.responseTemplates = value; }));
    }
    if (canAccounts && search.trim().length >= 2) {
      tasks.push(dispatch(searchSupportCustomers(search.trim())).unwrap().then((value) => { result.customers = value.data || []; }));
    }
    await Promise.all(tasks);
    return result;
  }, [canAccounts, canManageSla, canTickets, canViewTemplates, dispatch, search]);

  const fetchTickets = useCallback(() => {
    const filters = Object.fromEntries(Object.entries(ticketFilters).filter(([, value]) => value !== ''));
    return dispatch(fetchSupportTickets({ ...filters, page: ticketPage + 1, per_page: ticketRowsPerPage }));
  }, [dispatch, ticketFilters, ticketPage, ticketRowsPerPage]);

  const applySupport = useCallback((result) => {
    setAssignees(result.assignees || []);
    setSlaPolicies(result.slaPolicies || []);
    setResponseTemplates(result.responseTemplates || []);
    setCustomers(result.customers || []);
  }, []);

  const refresh = useCallback(async () => {
    setError('');
    try {
      const [supportResult] = await Promise.all([
        loadSupport(),
        canTickets ? fetchTickets() : Promise.resolve(null),
      ]);
      applySupport(supportResult);
    } catch (cause) {
      setError(errorText(cause));
    }
  }, [applySupport, canTickets, fetchTickets, loadSupport]);

  useEffect(() => {
    if (!canAccess) return undefined;

    let active = true;
    loadSupport()
      .then((result) => {
        if (active) {
          applySupport(result);
          setError('');
        }
      })
      .catch((cause) => {
        if (active) setError(errorText(cause));
      });
    return () => {
      active = false;
    };
  }, [applySupport, canAccess, loadSupport]);

  useEffect(() => {
    if (!canTickets) return;
    fetchTickets();
  }, [canTickets, fetchTickets]);

  const updateTicketFilter = (key, value) => {
    setTicketPage(0);
    setTicketFilters((current) => ({ ...current, [key]: value }));
  };

  const searchTickets = ticketFilterMethods.handleSubmit((data) => {
    setTicketPage(0);
    setTicketFilters((current) => ({ ...current, search: (data.search || '').trim() }));
  });

  const run = async (action, message) => {
    setBusy(true); setError(''); setNotice('');
    try { await action(); setNotice(message); await refresh(); return true; }
    catch (cause) { setError(errorText(cause)); return false; }
    finally { setBusy(false); }
  };

  const openCustomer = async (id) => {
    setError('');
    try {
      const next = await dispatch(fetchSupportCustomer(id)).unwrap(); setCustomer(next);
      const jobs = [];
      if (canPayments) jobs.push(dispatch(fetchSupportCustomerPayments(id)).unwrap().then(setPayments));
      if (canDevices) jobs.push(dispatch(fetchSupportCustomerDevices(id)).unwrap().then(setDevices));
      if (canPlayback) jobs.push(dispatch(fetchSupportCustomerPlayback(id)).unwrap().then(setPlayback));
      await Promise.all(jobs);
    } catch (cause) { setError(errorText(cause)); }
  };

  const openTicket = async (id) => {
    try { setResponseTemplateId(''); templateCopyMethods.setValue('responseTemplateId', ''); setSelectedTicket(await dispatch(fetchSupportTicketDetail(id)).unwrap()); setError(''); }
    catch (cause) { setError(errorText(cause)); }
  };

  const createTicket = createTicketMethods.handleSubmit(async (data) => {
    const created = await run(async () => dispatch(createSupportTicket({
      customer_id: Number(data.customer_id),
      subject: data.subject.trim(),
      description: data.description.trim(),
      category: data.category,
      priority: data.priority,
      assigned_to: data.assigned_to ? Number(data.assigned_to) : null,
    })).unwrap(), 'Ticket created.');
    if (created) createTicketMethods.reset(defaultCreateTicketValues);
  });

  const saveSlaPolicy = slaMethods.handleSubmit(async (data) => {
    const saved = await run(async () => {
      await dispatch(saveSupportSlaPolicy({
        category: data.category,
        priority: data.priority,
        payload: {
          first_response_minutes: Number(data.first_response_minutes),
          resolution_minutes: Number(data.resolution_minutes),
          is_active: data.is_active,
          reason: data.reason.trim(),
        },
      })).unwrap();
      setSlaPolicies(await dispatch(fetchSupportSlaPolicies()).unwrap());
    }, 'SLA policy saved. Existing ticket deadlines remain unchanged.');
    if (saved) slaMethods.setValue('reason', '');
  });

  const openTemplateDialog = (template = null) => {
    setEditingTemplateId(template?.id || null);
    templateMethods.reset(template ? {
      title: template.title,
      title_bn: template.title_bn,
      category: template.category || '',
      body_en: template.body_en,
      body_bn: template.body_bn,
      is_active: Boolean(template.is_active),
      reason: '',
    } : emptyTemplate);
    setTemplateDialog(true);
  };

  const saveResponseTemplate = templateMethods.handleSubmit(async (data) => {
    const saved = await run(() => dispatch(saveSupportResponseTemplate({
      id: editingTemplateId,
      payload: {
        ...data,
        category: data.category || null,
        reason: data.reason.trim(),
      },
    })).unwrap(), editingTemplateId ? 'Saved response updated.' : 'Saved response created.');
    if (saved) setTemplateDialog(false);
  });

  const copyResponseTemplate = async () => {
    const template = responseTemplates.find((item) => item.id === responseTemplateId && item.is_active);
    if (!template || (template.category && template.category !== selectedTicket?.category)) return;
    try {
      await navigator.clipboard.writeText(responseLanguage === 'bn' ? template.body_bn : template.body_en);
      setNotice('Response copied. Send it through the approved support channel, then log the response after it has been sent.');
    } catch {
      setError('Clipboard access is unavailable in this browser. Select and copy the response text manually.');
    }
  };

  const editSlaPolicy = (policy) => slaMethods.reset({
    category: policy.category,
    priority: policy.priority,
    first_response_minutes: policy.first_response_minutes,
    resolution_minutes: policy.resolution_minutes,
    is_active: Boolean(policy.is_active),
    reason: '',
  });

  const addNote = noteMethods.handleSubmit(async (data) => {
    const note = data.note.trim();
    if (!note || !selectedTicket) return;
    const saved = await run(async () => { await dispatch(addSupportTicketNote({ id: selectedTicket.id, note })).unwrap(); setSelectedTicket(await dispatch(fetchSupportTicketDetail(selectedTicket.id)).unwrap()); }, 'Internal note added.');
    if (saved) noteMethods.reset({ note: '' });
  });

  const logFirstResponse = firstResponseMethods.handleSubmit(async (data) => {
    const saved = await run(async () => {
      await dispatch(logSupportFirstResponse({
        id: selectedTicket.id,
        payload: {
          channel: data.channel,
          summary: data.summary.trim(),
        },
      })).unwrap();
      await openTicket(selectedTicket.id);
    }, 'External response recorded. This action logs a response already sent; it does not send a customer message.');
    if (saved) firstResponseMethods.reset({ channel: 'email', summary: '' });
  });

  const escalate = escalateMethods.handleSubmit(async (data) => {
    const saved = await run(async () => { await dispatch(escalateSupportTicket({ id: selectedTicket.id, payload: { target: data.target, reason: data.reason.trim() } })).unwrap(); setSelectedTicket(await dispatch(fetchSupportTicketDetail(selectedTicket.id)).unwrap()); }, 'Ticket escalated.');
    if (saved) escalateMethods.reset({ target: 'technical_operations', reason: '' });
  });

  if (!canAccess) return <DashboardContent><Alert severity="error">You do not have permission to access customer support.</Alert></DashboardContent>;

  return (
    <DashboardContent>
      <RbacPageHeader title="Customer support" description="Investigate accounts, coordinate internal support tickets, and review authorized device and playback diagnostics." />
      <SectionAnalyticsSummary domain="support" defaultOpen={false} />
      {(error || supportOverview.error || supportTickets.error) && <Alert severity="error" sx={{ mb: 2 }}>{error || supportOverview.error || supportTickets.error}</Alert>}
      {notice && <Alert severity="success" sx={{ mb: 2 }}>{notice}</Alert>}
      {canTickets && <Grid container spacing={2} sx={{ mb: 2 }}>
        <Grid item xs={6} md={3}><Metric label="Open tickets" value={overview?.open_tickets} /></Grid>
        <Grid item xs={6} md={3}><Metric label="Unassigned" value={overview?.unassigned_tickets} /></Grid>
        <Grid item xs={6} md={3}><Metric label="Escalated" value={overview?.escalated_tickets} /></Grid>
        <Grid item xs={6} md={3}><Metric label="Resolved in 7 days" value={overview?.resolved_last_7_days} /></Grid>
        <Grid item xs={6} md={3}><Metric label="Median first response (sec)" value={overview?.median_first_response_seconds} /></Grid>
        <Grid item xs={6} md={3}><Metric label="Median resolution (sec)" value={overview?.median_resolution_seconds} /></Grid>
        <Grid item xs={6} md={3}><Metric label="Response SLA breaches" value={overview?.response_sla_breaches} /></Grid>
        <Grid item xs={6} md={3}><Metric label="Resolution SLA breaches" value={overview?.resolution_sla_breaches} /></Grid>
        <Grid item xs={6} md={3}><Metric label="Open without SLA" value={overview?.unconfigured_sla_tickets} /></Grid>
        <Grid item xs={6} md={3}><Metric label="Unverified legacy responses" value={overview?.unverified_response_history} /></Grid>
      </Grid>}
      <Tabs value={tab} variant="standard" onChange={handleTabChange} sx={{ mb: 2 }}>
        {canTickets && <Tab value="tickets" label="Ticket inbox" />}{canAccounts && <Tab value="customer-360" label="Customer 360°" />}
      </Tabs>

      {canTickets && tab === 'tickets' && <Stack spacing={2}>
        {canManageTemplates && <Card sx={{ border: 1, borderColor: 'divider', boxShadow: 'none' }}><CardContent>
          <Stack direction={{ xs: 'column', sm: 'row' }} justifyContent="space-between" spacing={1} sx={{ mb: 2 }}>
            <Box><Typography variant="h6">Saved bilingual responses</Typography><Typography variant="body2" color="text.secondary">Copy a response into your approved support channel. This workspace does not send messages.</Typography></Box>
            <Button variant="contained" onClick={() => openTemplateDialog()}>Add response</Button>
          </Stack>
          <TableContainer><Table size="small"><TableHead><TableRow>{['Title', 'Category', 'Status', ''].map((label) => <TableCell key={label}>{label}</TableCell>)}</TableRow></TableHead><TableBody>
            {responseTemplates.map((template) => <TableRow key={template.id}><TableCell>{template.title}<Typography variant="caption" display="block" color="text.secondary">{template.title_bn}</Typography></TableCell><TableCell>{template.category || 'All categories'}</TableCell><TableCell><StatusChip status={template.is_active ? 'active' : 'inactive'} /></TableCell><TableCell><RowActionsMenu><ActionButton action="edit" onClick={() => openTemplateDialog(template)}>Edit</ActionButton></RowActionsMenu></TableCell></TableRow>)}
            {!responseTemplates.length && <TableRow><TableCell colSpan={4}>No saved responses yet.</TableCell></TableRow>}
          </TableBody></Table></TableContainer>
        </CardContent></Card>}
        {canManageSla && <Card sx={{ border: 1, borderColor: 'divider', boxShadow: 'none' }}><CardContent>
          <Typography variant="h6">Support SLA policies</Typography>
          <Typography variant="body2" color="text.secondary" sx={{ mb: 2 }}>Targets use elapsed calendar time (24/7, not business hours). A policy applies to new tickets and when category or priority changes; existing ticket deadlines stay as snapshots.</Typography>
          <Form methods={slaMethods} onSubmit={saveSlaPolicy}>
            <Stack spacing={1.5} sx={{ mb: 2 }}>
              <Grid container spacing={1.25}>
                <Grid item xs={12} sm={6} md={2}><Field.Select name="category" label="Category" size="small">{['account', 'billing', 'playback', 'device', 'subscription', 'general'].map((value) => <MenuItem key={value} value={value}>{value}</MenuItem>)}</Field.Select></Grid>
                <Grid item xs={12} sm={6} md={2}><Field.Select name="priority" label="Priority" size="small">{['low', 'normal', 'high', 'urgent'].map((value) => <MenuItem key={value} value={value}>{value}</MenuItem>)}</Field.Select></Grid>
                <Grid item xs={12} sm={6} md={2}><Field.Text name="first_response_minutes" label="First response (minutes)" type="number" size="small" inputProps={{ min: 1, max: 10080 }} /></Grid>
                <Grid item xs={12} sm={6} md={2}><Field.Text name="resolution_minutes" label="Resolution (minutes)" type="number" size="small" inputProps={{ min: 1, max: 10080 }} /></Grid>
                <Grid item xs={12} sm={6} md={2}><Field.Switch name="is_active" label="Active" /></Grid>
                <Grid item xs={12} sm={6} md={2}><Button type="submit" variant="contained" disabled={busy} fullWidth sx={{ minHeight: 40 }}>Save policy</Button></Grid>
                <Grid item xs={12}><Field.Text name="reason" label="Change reason *" size="small" inputProps={{ maxLength: 500, minLength: 5 }} /></Grid>
              </Grid>
            </Stack>
          </Form>
          <TableContainer><Table size="small"><TableHead><TableRow>{['Category', 'Priority', 'First response', 'Resolution', 'Status', ''].map((label) => <TableCell key={label}>{label}</TableCell>)}</TableRow></TableHead><TableBody>
            {slaPolicies.map((policy) => <TableRow key={policy.id}><TableCell>{policy.category}</TableCell><TableCell>{policy.priority}</TableCell><TableCell>{policy.first_response_minutes} min</TableCell><TableCell>{policy.resolution_minutes} min</TableCell><TableCell><StatusChip status={policy.is_active ? 'active' : 'inactive'} /></TableCell><TableCell><RowActionsMenu><ActionButton action="edit" onClick={() => editSlaPolicy(policy)}>Edit</ActionButton></RowActionsMenu></TableCell></TableRow>)}
            {slaPolicies.length === 0 && <TableRow><TableCell colSpan={6}>No policies configured. Tickets will be marked as not configured.</TableCell></TableRow>}
          </TableBody></Table></TableContainer>
        </CardContent></Card>}
        <Card sx={{ border: 1, borderColor: 'divider', boxShadow: 'none' }}><CardContent sx={{ p: { xs: 2, md: 2.5 } }}>
          <Stack spacing={0.5} sx={{ mb: 2.5 }}>
            <Typography variant="h6">Create support ticket</Typography>
            <Typography variant="body2" color="text.secondary">Record the customer issue and route it to the right support owner.</Typography>
          </Stack>
          <Form methods={createTicketMethods} onSubmit={createTicket}>
            <Stack spacing={2}>
              <Grid container spacing={1.5}>
                <Grid item xs={12} sm={6} md={2}><Field.Text name="customer_id" label="Customer ID *" type="number" inputProps={{ min: 1 }} /></Grid>
                <Grid item xs={12} sm={6} md={3}><Field.Text name="subject" label="Subject *" inputProps={{ maxLength: 180 }} /></Grid>
                <Grid item xs={12} sm={6} md={2}><Field.Select name="category" label="Category"><MenuItem value="account">Account</MenuItem><MenuItem value="billing">Billing</MenuItem><MenuItem value="playback">Playback</MenuItem><MenuItem value="device">Device</MenuItem><MenuItem value="subscription">Subscription</MenuItem><MenuItem value="general">General</MenuItem></Field.Select></Grid>
                <Grid item xs={12} sm={6} md={2}><Field.Select name="priority" label="Priority"><MenuItem value="low">Low</MenuItem><MenuItem value="normal">Normal</MenuItem><MenuItem value="high">High</MenuItem><MenuItem value="urgent">Urgent</MenuItem></Field.Select></Grid>
                <Grid item xs={12} sm={6} md={3}><Field.Select name="assigned_to" label="Assign to"><MenuItem value="">Unassigned</MenuItem>{assignees.map((a) => <MenuItem key={a.id} value={String(a.id)}>{a.name || a.email}</MenuItem>)}</Field.Select></Grid>
                <Grid item xs={12} md={10}><Field.Text name="description" label="Issue details *" multiline minRows={2} /></Grid>
                <Grid item xs={12} md={2} sx={{ display: 'flex', alignItems: 'flex-end' }}><Button type="submit" variant="contained" disabled={busy} fullWidth sx={{ minHeight: 48 }}>Create ticket</Button></Grid>
              </Grid>
            </Stack>
          </Form>
        </CardContent></Card>
        <Card sx={{ border: 1, borderColor: 'divider', boxShadow: 'none' }}><CardContent sx={{ p: { xs: 1.5, md: 2.5 } }}>
          <Stack direction={{ xs: 'column', sm: 'row' }} justifyContent="space-between" alignItems={{ sm: 'center' }} spacing={1} sx={{ mb: 2 }}>
            <Box><Typography variant="h6">Ticket inbox</Typography><Typography variant="body2" color="text.secondary">Search and narrow tickets by current status and ownership.</Typography></Box>
            <Chip size="small" variant="outlined" label={`${ticketMeta.total} tickets`} />
          </Stack>
          <Form methods={ticketFilterMethods} onSubmit={searchTickets}>
            <Stack spacing={1.5} sx={{ p: { xs: 1.25, sm: 1.75 }, mb: 2, borderRadius: 2, bgcolor: 'background.neutral' }}>
              <Grid container spacing={1.25}>
                <Grid item xs={12} sm={6} md={4}>
                  <Field.Text name="search" size="small" placeholder="Subject, ticket ID, or customer ID" aria-label="Search support tickets" InputProps={{ startAdornment: <InputAdornment position="start"><Iconify icon="solar:magnifer-linear" /></InputAdornment> }} />
                </Grid>
                <Grid item xs={6} sm={3} md={2}><Field.Select name="status" size="small" label="Status" onChange={(event) => { ticketFilterMethods.setValue('status', event.target.value); updateTicketFilter('status', event.target.value); }}><MenuItem value="">All statuses</MenuItem>{[['open', 'Open'], ['in_progress', 'In progress'], ['waiting_customer', 'Waiting on customer'], ['escalated', 'Escalated'], ['resolved', 'Resolved'], ['closed', 'Closed']].map(([value, label]) => <MenuItem key={value} value={value}>{label}</MenuItem>)}</Field.Select></Grid>
                <Grid item xs={6} sm={3} md={2}><Field.Select name="priority" size="small" label="Priority" onChange={(event) => { ticketFilterMethods.setValue('priority', event.target.value); updateTicketFilter('priority', event.target.value); }}><MenuItem value="">All priorities</MenuItem>{['low', 'normal', 'high', 'urgent'].map((value) => <MenuItem key={value} value={value}>{value}</MenuItem>)}</Field.Select></Grid>
                <Grid item xs={6} sm={3} md={2}><Field.Select name="category" size="small" label="Category" onChange={(event) => { ticketFilterMethods.setValue('category', event.target.value); updateTicketFilter('category', event.target.value); }}><MenuItem value="">All categories</MenuItem>{['account', 'billing', 'playback', 'device', 'subscription', 'general'].map((value) => <MenuItem key={value} value={value}>{value}</MenuItem>)}</Field.Select></Grid>
                <Grid item xs={6} sm={3} md={2}><Field.Select name="assigned_to" size="small" label="Assignee" onChange={(event) => { ticketFilterMethods.setValue('assigned_to', event.target.value); updateTicketFilter('assigned_to', event.target.value); }}><MenuItem value="">Anyone</MenuItem><MenuItem value="unassigned">Unassigned</MenuItem>{assignees.map((a) => <MenuItem key={a.id} value={String(a.id)}>{a.name || a.email}</MenuItem>)}</Field.Select></Grid>
                <Grid item xs={6} sm={3} md={2}><Field.Select name="sla" size="small" label="SLA" onChange={(event) => { ticketFilterMethods.setValue('sla', event.target.value); updateTicketFilter('sla', event.target.value); }}><MenuItem value="">All SLA states</MenuItem><MenuItem value="breached">Breached</MenuItem><MenuItem value="unconfigured">Not configured</MenuItem><MenuItem value="unverified">Unverified history</MenuItem></Field.Select></Grid>
              </Grid>
              <Stack direction="row" spacing={1} justifyContent="space-between" alignItems="center">
                <Field.Select name="escalated" size="small" label="Escalation" fullWidth={false} onChange={(event) => { ticketFilterMethods.setValue('escalated', event.target.value); updateTicketFilter('escalated', event.target.value); }} sx={{ minWidth: { xs: 150, sm: 190 } }}><MenuItem value="">All tickets</MenuItem><MenuItem value="1">Escalated only</MenuItem><MenuItem value="0">Not escalated</MenuItem></Field.Select>
                <Stack direction="row" spacing={1}>
                  <Button type="button" size="small" onClick={() => { ticketFilterMethods.reset(defaultTicketFilters); setTicketPage(0); setTicketFilters(defaultTicketFilters); }}>Reset filters</Button>
                  <Button type="submit" variant="contained" size="small" startIcon={<Iconify icon="solar:magnifer-linear" />}>Search tickets</Button>
                </Stack>
              </Stack>
            </Stack>
          </Form>
          <TableContainer>
            <Table size="small" sx={{ minWidth: 1000 }}><TableHead><TableRow>{['Ticket', 'Customer', 'Subject', 'Priority', 'Status', 'Escalation', 'SLA', 'Created'].map((x) => <TableCell key={x}>{x}</TableCell>)}</TableRow></TableHead>
              <TableBody>
                {ticketLoading ? (
                  <TableSkeletonRows columns={8} rows={5} hasAvatar={false} hasAction={false} statusCol={4} />
                ) : (
                  <>
                    {tickets.map((ticket) => <TableRow key={ticket.id} hover onClick={() => openTicket(ticket.id)} sx={{ cursor: 'pointer' }}>
                      <TableCell>#{ticket.id}</TableCell><TableCell>#{ticket.customer_id}</TableCell><TableCell>{ticket.subject}</TableCell><TableCell><StatusChip status={ticket.priority} /></TableCell><TableCell><StatusChip status={ticket.status} /></TableCell><TableCell>{ticket.escalation_target?.replaceAll('_', ' ') || '—'}</TableCell><TableCell><Stack spacing={0.25}><StatusChip status={ticket.sla?.response === 'overdue' || ticket.sla?.response === 'breached' || ticket.sla?.resolution === 'overdue' || ticket.sla?.resolution === 'breached' ? 'breached' : ticket.sla?.response} label={`Response: ${ticket.sla?.response?.replaceAll('_', ' ') || '—'}`} /><Typography variant="caption" color="text.secondary">Resolve: {ticket.sla?.resolution?.replaceAll('_', ' ') || '—'}</Typography></Stack></TableCell><TableCell>{dateText(ticket.created_at)}</TableCell>
                    </TableRow>)}
                    {tickets.length === 0 && <TableRow><TableCell colSpan={8} align="center" sx={{ py: 5 }}><Typography variant="subtitle2">No tickets match these filters</Typography><Typography variant="body2" color="text.secondary">Try a different search or reset your filters.</Typography></TableCell></TableRow>}
                  </>
                )}
              </TableBody>
            </Table>
          </TableContainer>
          <TablePagination component="div" count={ticketMeta.total} page={ticketPage} onPageChange={(_, page) => { setTicketPage(page); }} rowsPerPage={ticketRowsPerPage} onRowsPerPageChange={(event) => { setTicketRowsPerPage(Number(event.target.value)); setTicketPage(0); }} rowsPerPageOptions={[10, 25, 50]} />
        </CardContent></Card>
        {selectedTicket && <Card><CardContent><Stack direction="row" justifyContent="space-between"><Typography variant="h6">Ticket #{selectedTicket.id}: {selectedTicket.subject}</Typography><StatusChip status={selectedTicket.status} /></Stack>
          <Typography variant="body2" sx={{ my: 1, whiteSpace: 'pre-wrap' }}>{selectedTicket.description}</Typography>
          <Alert severity={selectedTicket.sla?.response === 'overdue' || selectedTicket.sla?.response === 'breached' || selectedTicket.sla?.resolution === 'overdue' || selectedTicket.sla?.resolution === 'breached' ? 'warning' : 'info'} sx={{ mb: 2 }}>
            SLA uses elapsed calendar time. First response: {selectedTicket.sla?.response?.replaceAll('_', ' ') || '—'} (due {dateText(selectedTicket.first_response_due_at)}); resolution: {selectedTicket.sla?.resolution?.replaceAll('_', ' ') || '—'} (due {dateText(selectedTicket.resolution_due_at)}).
          </Alert>
          <Form methods={ticketActionMethods} onSubmit={(event) => event.preventDefault()}>
            <Stack direction={{ xs: 'column', md: 'row' }} spacing={1} sx={{ mb: 2 }}>
              <Field.Select name="status" label="Status" size="small" fullWidth={false} onChange={(e) => { ticketActionMethods.setValue('status', e.target.value); run(async () => { await dispatch(updateSupportTicket({ id: selectedTicket.id, payload: { status: e.target.value } })).unwrap(); await openTicket(selectedTicket.id); }, 'Ticket status updated.'); }} sx={{ minWidth: 180 }}>
                {['open', 'in_progress', 'waiting_customer', 'resolved', 'closed'].map((s) => <MenuItem key={s} value={s}>{s.replace('_', ' ')}</MenuItem>)}
              </Field.Select>
              <Field.Select name="category" label="Category" size="small" fullWidth={false} onChange={(e) => { ticketActionMethods.setValue('category', e.target.value); run(async () => { await dispatch(updateSupportTicket({ id: selectedTicket.id, payload: { category: e.target.value } })).unwrap(); await openTicket(selectedTicket.id); }, 'Ticket category and SLA snapshot updated.'); }} sx={{ minWidth: 170 }}>
                {['account', 'billing', 'playback', 'device', 'subscription', 'general'].map((category) => <MenuItem key={category} value={category}>{category}</MenuItem>)}
              </Field.Select>
              <Field.Select name="priority" label="Priority" size="small" fullWidth={false} onChange={(e) => { ticketActionMethods.setValue('priority', e.target.value); run(async () => { await dispatch(updateSupportTicket({ id: selectedTicket.id, payload: { priority: e.target.value } })).unwrap(); await openTicket(selectedTicket.id); }, 'Priority updated.'); }} sx={{ minWidth: 140 }}>
                {['low', 'normal', 'high', 'urgent'].map((s) => <MenuItem key={s} value={s}>{s}</MenuItem>)}
              </Field.Select>
              <Field.Select name="assigned_to" label="Assignee" size="small" fullWidth={false} onChange={(e) => { ticketActionMethods.setValue('assigned_to', e.target.value); run(async () => { await dispatch(updateSupportTicket({ id: selectedTicket.id, payload: { assigned_to: e.target.value ? Number(e.target.value) : null } })).unwrap(); await openTicket(selectedTicket.id); }, 'Ticket assignment updated.'); }} sx={{ minWidth: 200 }}>
                <MenuItem value="">Unassigned</MenuItem>{assignees.map((a) => <MenuItem key={a.id} value={String(a.id)}>{a.name || a.email}</MenuItem>)}
              </Field.Select>
              <Button variant="outlined" onClick={() => openCustomer(selectedTicket.customer_id)}>Open customer 360°</Button>
            </Stack>
          </Form>
          <Typography variant="subtitle2">Internal notes</Typography>
          {(selectedTicket.notes || []).map((note) => <Alert key={note.id} severity="info" sx={{ my: 1 }}><Typography variant="caption">Staff #{note.author_id} · {dateText(note.created_at)}</Typography><br />{note.note}</Alert>)}
          {selectedTicket.sla?.response === 'unverified_history' && <Alert severity="warning" sx={{ mb: 1 }}>A legacy response timestamp exists, but the system cannot verify whether it was an external customer response. Record a new response after sending it to establish a verified first response.</Alert>}
          {canViewTemplates && selectedTicket.status !== 'closed' && <Form methods={templateCopyMethods} onSubmit={(event) => event.preventDefault()}><Stack direction={{ xs: 'column', sm: 'row' }} spacing={1} sx={{ my: 2 }}>
            <Field.Select name="responseTemplateId" size="small" label="Saved response" fullWidth={false} onChange={(event) => { templateCopyMethods.setValue('responseTemplateId', event.target.value); setResponseTemplateId(event.target.value); }} sx={{ minWidth: 240 }}><MenuItem value="">Choose a response</MenuItem>{responseTemplates.filter((template) => template.is_active && (!template.category || template.category === selectedTicket.category)).map((template) => <MenuItem key={template.id} value={template.id}>{responseLanguage === 'bn' ? template.title_bn : template.title}</MenuItem>)}</Field.Select>
            <Field.Select name="responseLanguage" size="small" label="Language" fullWidth={false} onChange={(event) => { templateCopyMethods.setValue('responseLanguage', event.target.value); setResponseLanguage(event.target.value); }} sx={{ minWidth: 150 }}><MenuItem value="en">English</MenuItem><MenuItem value="bn">বাংলা</MenuItem></Field.Select>
            <Button variant="outlined" disabled={!responseTemplateId} onClick={copyResponseTemplate}>Copy response</Button>
          </Stack></Form>}
          {canViewTemplates && selectedResponseTemplate && <Alert severity="info" sx={{ mb: 2, whiteSpace: 'pre-wrap' }}>{responseLanguage === 'bn' ? selectedResponseTemplate.body_bn : selectedResponseTemplate.body_en}</Alert>}
          {selectedTicket.sla?.response !== 'met' && selectedTicket.sla?.response !== 'breached' && selectedTicket.first_response_source !== 'external_logged' && <Form methods={firstResponseMethods} onSubmit={logFirstResponse}><Stack direction={{ xs: 'column', md: 'row' }} spacing={1} sx={{ my: 2 }}>
            <Field.Select name="channel" label="Response channel" size="small" fullWidth={false} sx={{ minWidth: 180 }}><MenuItem value="email">Email</MenuItem><MenuItem value="phone">Phone</MenuItem><MenuItem value="live_chat">Live chat</MenuItem><MenuItem value="other">Other</MenuItem></Field.Select>
            <Field.Text name="summary" label="Summary of response already sent *" inputProps={{ minLength: 3, maxLength: 2000 }} size="small" />
            <Button type="submit" variant="outlined" disabled={busy}>Log sent response</Button>
          </Stack></Form>}
          <Form methods={noteMethods} onSubmit={addNote}><Stack direction="row" spacing={1}><Field.Text name="note" multiline label="Add internal note *" size="small" /><Button type="submit" variant="contained" disabled={busy}>Add note</Button></Stack></Form>
          <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1} sx={{ mt: 2 }} flexWrap="wrap">
            <Button
              size="small"
              variant="contained"
              disabled={busy}
              onClick={() => {
                const msg = window.prompt('Customer reply message:');
                if (!msg || msg.trim().length < 2) return;
                run(async () => { await dispatch(replySupportTicket({ id: selectedTicket.id, message: msg.trim() })).unwrap(); await openTicket(selectedTicket.id); }, 'Customer reply recorded.');
              }}
            >
              Send Customer Reply
            </Button>
            <Button
              size="small"
              variant="outlined"
              component="label"
              disabled={busy}
            >
              Upload Attachment
              <input
                type="file"
                hidden
                onChange={(e) => {
                  const file = e.target.files?.[0];
                  if (!file) return;
                  run(async () => { await dispatch(uploadSupportAttachment({ id: selectedTicket.id, file })).unwrap(); await openTicket(selectedTicket.id); }, 'Attachment uploaded.');
                }}
              />
            </Button>
            {(selectedTicket.status === 'resolved' || selectedTicket.status === 'closed') && (
              <Button
                size="small"
                variant="outlined"
                disabled={busy}
                onClick={() => {
                  const rating = Number(window.prompt('Customer satisfaction rating (1-5):', '5'));
                  if (!rating || rating < 1 || rating > 5) return;
                  const feedback = window.prompt('Feedback (optional):', '') || '';
                  run(async () => { await dispatch(submitSupportSurvey({ id: selectedTicket.id, payload: { rating, feedback } })).unwrap(); }, 'Satisfaction survey recorded.');
                }}
              >
                Record CSAT Survey
              </Button>
            )}
            <Button
              size="small"
              color="warning"
              variant="outlined"
              disabled={busy}
              onClick={() => run(async () => {
                const res = await dispatch(escalateBreachedSupportSla(100)).unwrap();
                setNotice(`Checked ${res.checked} tickets; escalated ${res.escalated_count} SLA-breached tickets.`);
              })}
            >
              Escalate Breached SLAs
            </Button>
          </Stack>
          <Form methods={escalateMethods} onSubmit={escalate}><Stack direction={{ xs: 'column', md: 'row' }} spacing={1} sx={{ mt: 2 }}>
            <Field.Select name="target" label="Escalate to" size="small" fullWidth={false} sx={{ minWidth: 210 }}><MenuItem value="finance">Finance</MenuItem><MenuItem value="technical_operations">Technical Operations</MenuItem></Field.Select>
            <Field.Text name="reason" label="Escalation reason *" size="small" /><Button type="submit" variant="outlined" disabled={busy}>Escalate</Button>
          </Stack></Form>
        </CardContent></Card>}
      </Stack>}

      <Dialog open={templateDialog} onClose={() => !busy && setTemplateDialog(false)} fullWidth maxWidth="md">
        <Form methods={templateMethods} onSubmit={saveResponseTemplate}>
          <DialogTitle>{editingTemplateId ? 'Edit saved response' : 'Add saved response'}</DialogTitle>
          <DialogContent><Stack spacing={2} sx={{ pt: 1 }}>
            <Grid container spacing={1.5}>
              <Grid item xs={12} sm={6}><Field.Text name="title" label="Title · English *" inputProps={{ maxLength: 120 }} /></Grid>
              <Grid item xs={12} sm={6}><Field.Text name="title_bn" label="Title · Bangla *" inputProps={{ maxLength: 120 }} /></Grid>
              <Grid item xs={12} sm={6}><Field.Select name="category" label="Category"><MenuItem value="">All categories</MenuItem>{['account', 'billing', 'playback', 'device', 'subscription', 'general'].map((category) => <MenuItem key={category} value={category}>{category}</MenuItem>)}</Field.Select></Grid>
              <Grid item xs={12} sm={6}><Field.Switch name="is_active" label="Available to agents" /></Grid>
              <Grid item xs={12}><Field.Text name="body_en" label="Response · English *" multiline minRows={3} inputProps={{ maxLength: 5000 }} /></Grid>
              <Grid item xs={12}><Field.Text name="body_bn" label="Response · Bangla *" multiline minRows={3} inputProps={{ maxLength: 5000 }} /></Grid>
              <Grid item xs={12}><Field.Text name="reason" label="Change reason *" inputProps={{ minLength: 8, maxLength: 500 }} /></Grid>
            </Grid>
          </Stack></DialogContent>
          <DialogActions><Button onClick={() => setTemplateDialog(false)} disabled={busy}>Cancel</Button><Button type="submit" variant="contained" disabled={busy}>Save response</Button></DialogActions>
        </Form>
      </Dialog>

      {canAccounts && tab === 'customer-360' && <Stack spacing={2}>
        <Form methods={customerSearchMethods} onSubmit={customerSearchMethods.handleSubmit(() => refresh())}>
          <Stack direction="row" spacing={1}>
            <Field.Text name="search" onChange={(e) => { customerSearchMethods.setValue('search', e.target.value); setSearch(e.target.value); }} label="Search customer by email, name, username or ID" size="small" />
            <Button type="submit" variant="contained">Search</Button>
          </Stack>
        </Form>
        <Card><CardContent><Typography variant="h6">Customer matches</Typography><Table size="small"><TableHead><TableRow>{['ID', 'Name', 'Email', 'Status', 'Joined', ''].map((x) => <TableCell key={x}>{x}</TableCell>)}</TableRow></TableHead><TableBody>
          {customers.map((item) => <TableRow key={item.id}><TableCell>{item.id}</TableCell><TableCell>{item.name || '—'}</TableCell><TableCell>{item.email}</TableCell><TableCell>{item.banned ? 'Banned' : item.status ? 'Active' : 'Disabled'}</TableCell><TableCell>{dateText(item.created_at)}</TableCell><TableCell><RowActionsMenu><ActionButton action="view" onClick={() => openCustomer(item.id)}>View</ActionButton></RowActionsMenu></TableCell></TableRow>)}
        </TableBody></Table></CardContent></Card>
        {customer && <Card><CardContent><Typography variant="h6">Customer 360° — {customer.customer.name} (#{customer.customer.id})</Typography><Typography color="text.secondary">{customer.customer.email} · {customer.customer.banned ? 'Banned' : customer.customer.status ? 'Active' : 'Disabled'} · Joined {dateText(customer.customer.created_at)}</Typography>
          {customer.subscriptions && <><Typography variant="subtitle1" sx={{ mt: 2 }}>Subscription history (read-only)</Typography><Table size="small"><TableHead><TableRow>{['Plan', 'Status', 'Start', 'End', 'Amount', 'Level'].map((x) => <TableCell key={x}>{x}</TableCell>)}</TableRow></TableHead><TableBody>{customer.subscriptions.map((s) => <TableRow key={s.id}><TableCell>{s.name}</TableCell><TableCell>{s.status}</TableCell><TableCell>{dateText(s.start_date)}</TableCell><TableCell>{dateText(s.end_date)}</TableCell><TableCell>{s.amount}</TableCell><TableCell>{s.level}</TableCell></TableRow>)}</TableBody></Table></>}
          {canPayments && <><Typography variant="subtitle1" sx={{ mt: 2 }}>Payment investigation (masked references)</Typography><Table size="small"><TableHead><TableRow>{['Source', 'Gateway', 'Reference', 'Purchase', 'Amount', 'Status', 'Date'].map((x) => <TableCell key={x}>{x}</TableCell>)}</TableRow></TableHead><TableBody>{payments.map((p) => <TableRow key={`${p.source}-${p.id}`}><TableCell>{p.source}</TableCell><TableCell>{p.gateway}</TableCell><TableCell>{p.reference || '—'}</TableCell><TableCell>{p.purchase_type} #{p.purchase_id}</TableCell><TableCell sx={{ whiteSpace: 'nowrap' }}>{fMinorCurrency(p.amount_minor, p.currency)}</TableCell><TableCell>{p.status}</TableCell><TableCell>{dateText(p.created_at)}</TableCell></TableRow>)}</TableBody></Table></>}
          {canDevices && <><Typography variant="subtitle1" sx={{ mt: 2 }}>Registered devices and sessions</Typography><Table size="small"><TableHead><TableRow>{['Device', 'Platform', 'Profile', 'Session', 'Last activity', ''].map((x) => <TableCell key={x}>{x}</TableCell>)}</TableRow></TableHead><TableBody>{devices.map((d) => <TableRow key={d.id}><TableCell>{d.device_name || `Device #${d.id}`}</TableCell><TableCell>{d.platform}</TableCell><TableCell>{d.active_profile || '—'}</TableCell><TableCell>{d.session_active ? 'Active' : 'Inactive'}</TableCell><TableCell>{dateText(d.last_activity)}</TableCell><TableCell><RowActionsMenu>{canRevoke && d.session_active && <ActionButton action="revoke" disabled={busy} onClick={() => { if (window.confirm('Revoke this customer device session?')) run(() => dispatch(revokeSupportDevice({ customerId: customer.customer.id, deviceId: d.id })).unwrap().then(() => openCustomer(customer.customer.id)), 'Device session revoked.'); }}>Revoke</ActionButton>}</RowActionsMenu></TableCell></TableRow>)}</TableBody></Table></>}
          {canPlayback && <><Typography variant="subtitle1" sx={{ mt: 2 }}>Playback diagnostics</Typography><Table size="small"><TableHead><TableRow>{['Event', 'Session', 'Content', 'Occurred'].map((x) => <TableCell key={x}>{x}</TableCell>)}</TableRow></TableHead><TableBody>{(playback?.events || []).map((event) => <TableRow key={event.id}><TableCell>{event.event_code}</TableCell><TableCell>{event.session_reference || '—'}</TableCell><TableCell>{event.content_type} #{event.content_id}</TableCell><TableCell>{dateText(event.occurred_at)}</TableCell></TableRow>)}</TableBody></Table><Typography variant="subtitle2" sx={{ mt: 1 }}>Recent playback sessions</Typography><Table size="small"><TableHead><TableRow>{['Session', 'Content', 'Last heartbeat', 'Status', ''].map((x) => <TableCell key={x}>{x}</TableCell>)}</TableRow></TableHead><TableBody>{(playback?.sessions || []).map((session) => <TableRow key={session.id}><TableCell>{session.session_reference}</TableCell><TableCell>{session.content_type} #{session.content_id}</TableCell><TableCell>{dateText(session.last_heartbeat_at)}</TableCell><TableCell>{session.ended_at ? 'Ended' : 'Active'}</TableCell><TableCell><RowActionsMenu>{canRevoke && !session.ended_at && <ActionButton action="revoke" disabled={busy} onClick={() => { if (window.confirm('End this playback session for the customer?')) run(() => dispatch(revokeSupportPlaybackSession({ customerId: customer.customer.id, sessionId: session.id })).unwrap().then(() => openCustomer(customer.customer.id)), 'Playback session revoked.'); }}>Revoke</ActionButton>}</RowActionsMenu></TableCell></TableRow>)}</TableBody></Table></>}
        </CardContent></Card>}
      </Stack>}
    </DashboardContent>
  );
}
