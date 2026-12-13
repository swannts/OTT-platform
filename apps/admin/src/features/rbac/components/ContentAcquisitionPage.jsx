'use client';

import { z as zod } from 'zod';
import { useCallback, useEffect, useState } from 'react';
import { useForm } from 'react-hook-form';
import { zodResolver } from '@hookform/resolvers/zod';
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
import Stack from '@mui/material/Stack';
import Table from '@mui/material/Table';
import TableBody from '@mui/material/TableBody';
import TableCell from '@mui/material/TableCell';
import TableContainer from '@mui/material/TableContainer';
import TableHead from '@mui/material/TableHead';
import TableRow from '@mui/material/TableRow';
import Typography from '@mui/material/Typography';

import { Form, Field } from 'src/components/hook-form';
import { StatusChip, ActionButton } from 'src/components/status';

import { DashboardContent } from 'src/layouts/dashboard';
import { useAuthContext } from 'src/auth/hooks';
import { useAppDispatch, useAppSelector } from 'src/store/hooks';
import {
  createContentAcquisitionLicensor,
  createContentAcquisitionOpportunity,
  decideContentAcquisitionOpportunity,
  fetchContentAcquisitionLicensors,
  fetchContentAcquisitionNegotiations,
  fetchContentAcquisitions,
  recordContentAcquisitionNegotiation,
  submitContentAcquisitionOpportunity,
  updateContentAcquisitionLicensor,
  updateContentAcquisitionOpportunity,
} from 'src/store/slices/rbacSlice';
import { PERMISSIONS, hasAnyPermission, hasPermission } from '../permissions';
import { RbacPageHeader } from './RbacPageHeader';
import { SectionAnalyticsSummary } from 'src/features/analytics/components/SectionAnalyticsSummary';
import { EntityAnalyticsDrawer } from 'src/features/analytics/components/EntityAnalyticsDrawer';
import { RowActionsMenu } from 'src/components/row-actions-menu';

const EMPTY_LICENSOR = {
  legal_name: '', display_name: '', country_code: '', primary_contact_name: '',
  primary_contact_email: '', primary_contact_phone: '', website_url: '', notes: '', status: 'active', status_reason: '',
};
const EMPTY_OPPORTUNITY = {
  licensor_id: '', content_type: 'movie', content_title: '', content_title_bn: '', synopsis: '', proposal_rationale: '',
  original_language: '', territory_codes: '', proposed_rights_start_date: '', proposed_rights_end_date: '',
};
const CONTENT_TYPES = ['movie', 'tvshow', 'documentary', 'video', 'short_form', 'other'];

const LicensorSchema = zod.object({
  legal_name: zod.string().trim().min(1, 'Legal name is required.'),
  display_name: zod.string().optional().default(''),
  country_code: zod.string().max(2).optional().default(''),
  primary_contact_name: zod.string().optional().default(''),
  primary_contact_email: zod.string().email('Enter a valid email address.').or(zod.literal('')).optional().default(''),
  primary_contact_phone: zod.string().optional().default(''),
  website_url: zod.string().optional().default(''),
  notes: zod.string().optional().default(''),
  status: zod.string().optional().default('active'),
  status_reason: zod.string().max(1000).optional().default(''),
});

const OpportunitySchema = zod.object({
  licensor_id: zod.union([zod.string(), zod.number()]).refine((value) => String(value).trim().length > 0, 'Licensor is required.'),
  content_type: zod.string().min(1, 'Content type is required.'),
  content_title: zod.string().trim().min(1, 'Proposed title (English) is required.'),
  content_title_bn: zod.string().optional().default(''),
  synopsis: zod.string().optional().default(''),
  proposal_rationale: zod.string().trim().min(8, 'Acquisition rationale must be at least 8 characters.').max(5000),
  original_language: zod.string().optional().default(''),
  territory_codes: zod.string().optional().default(''),
  proposed_rights_start_date: zod.string().optional().default(''),
  proposed_rights_end_date: zod.string().optional().default(''),
});

const DecisionSchema = zod.object({
  decision: zod.string().min(1),
  reason: zod.string().trim().min(8, 'Decision reason must be at least 8 characters.').max(1000),
});

const NegotiationSchema = zod.object({
  contact_method: zod.string().min(1),
  summary: zod.string().trim().min(8, 'Contact summary must be at least 8 characters.').max(5000),
  follow_up: zod.string().max(5000).optional().default(''),
  create_follow_up_task: zod.boolean().default(false),
  idempotency_key: zod.string().optional(),
});

function firstError(error, fallback) {
  if (typeof error === 'string') return error;
  const errors = error?.response?.data?.errors;
  return (errors && Object.values(errors).flat()[0]) || error?.response?.data?.message || error?.message || fallback;
}

function opportunityPayload(form) {
  return {
    ...form,
    licensor_id: form.licensor_id,
    territory_codes: form.territory_codes.split(',').map((code) => code.trim().toUpperCase()).filter(Boolean),
    proposed_rights_start_date: form.proposed_rights_start_date || null,
    proposed_rights_end_date: form.proposed_rights_end_date || null,
  };
}

export function ContentAcquisitionPage() {
  const { user } = useAuthContext();
  const dispatch = useAppDispatch();
  const {
    data: opportunitiesResponse,
    error: opportunitiesError,
  } = useAppSelector((state) => state.rbac.contentAcquisitions);
  const opportunities = opportunitiesResponse?.data || [];
  const [licensors, setLicensors] = useState([]);
  const [licensorDialog, setLicensorDialog] = useState(false);
  const [opportunityDialog, setOpportunityDialog] = useState(false);
  const [licensorTarget, setLicensorTarget] = useState(null);
  const [opportunityTarget, setOpportunityTarget] = useState(null);
  const [decisionTarget, setDecisionTarget] = useState(null);
  const [negotiationTarget, setNegotiationTarget] = useState(null);
  const [analyticsTarget, setAnalyticsTarget] = useState(null);
  const [negotiationEntries, setNegotiationEntries] = useState([]);
  const [searchInput, setSearchInput] = useState('');
  const [search, setSearch] = useState('');
  const [stageFilter, setStageFilter] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const [message, setMessage] = useState('');

  const filterMethods = useForm({ defaultValues: { search: '', stage: '' } });
  const licensorMethods = useForm({ resolver: zodResolver(LicensorSchema), defaultValues: EMPTY_LICENSOR });
  const opportunityMethods = useForm({ resolver: zodResolver(OpportunitySchema), defaultValues: EMPTY_OPPORTUNITY });
  const decisionMethods = useForm({ resolver: zodResolver(DecisionSchema), defaultValues: { decision: 'approved_to_negotiate', reason: '' } });
  const negotiationMethods = useForm({
    resolver: zodResolver(NegotiationSchema),
    defaultValues: { contact_method: 'email', summary: '', follow_up: '', create_follow_up_task: false, idempotency_key: '' },
  });

  const watchedLicensorStatus = licensorMethods.watch('status');
  const watchedDecision = decisionMethods.watch('decision');
  const watchedCreateTask = negotiationMethods.watch('create_follow_up_task');
  const canView = hasPermission(user, PERMISSIONS.LICENSING_ACQUISITION_VIEW);
  const canManage = hasPermission(user, PERMISSIONS.LICENSING_ACQUISITION_MANAGE);
  const canApprove = hasPermission(user, PERMISSIONS.LICENSING_ACQUISITION_APPROVE);
  const canCreateTask = hasPermission(user, PERMISSIONS.ADMIN_TASKS_CREATE);

  const load = useCallback(async () => {
    if (!canView) return null;
    const [supplierResult] = await Promise.all([
      dispatch(fetchContentAcquisitionLicensors({ per_page: 100, search: search || undefined })).unwrap(),
      dispatch(
        fetchContentAcquisitions({
          per_page: 100,
          search: search || undefined,
          stage: stageFilter || undefined,
        })
      ),
    ]);
    return supplierResult;
  }, [canView, dispatch, search, stageFilter]);

  useEffect(() => {
    let active = true;
    load()
      .then((supplierResult) => { if (active && supplierResult) setLicensors(supplierResult.data || []); })
      .catch((loadError) => { if (active) setError(firstError(loadError, 'Acquisition records could not be loaded.')); });
    return () => { active = false; };
  }, [load]);

  useEffect(() => {
    const timeout = setTimeout(() => setSearch(searchInput.trim()), 250);
    return () => clearTimeout(timeout);
  }, [searchInput]);

  const run = async (operation, success) => {
    setBusy(true); setError(''); setMessage('');
    try {
      await operation();
      const supplierResult = await load();
      if (supplierResult) setLicensors(supplierResult.data || []);
      setMessage(success);
    } catch (actionError) {
      setError(firstError(actionError, 'The acquisition action could not be completed.'));
    } finally {
      setBusy(false);
    }
  };

  const openLicensor = (licensor = null) => {
    setLicensorTarget(licensor);
    licensorMethods.reset(licensor ? {
      legal_name: licensor.legal_name || '', display_name: licensor.display_name || '', country_code: licensor.country_code || '',
      primary_contact_name: licensor.primary_contact_name || '', primary_contact_email: licensor.primary_contact_email || '',
      primary_contact_phone: licensor.primary_contact_phone || '', website_url: licensor.website_url || '', notes: licensor.notes || '', status: licensor.status || 'active', status_reason: '',
    } : EMPTY_LICENSOR);
    setLicensorDialog(true);
  };

  const openOpportunity = (opportunity = null) => {
    setOpportunityTarget(opportunity);
    opportunityMethods.reset(opportunity ? {
      licensor_id: opportunity.licensor_id,
      content_type: opportunity.content_type,
      content_title: opportunity.content_title || '', content_title_bn: opportunity.content_title_bn || '',
      synopsis: opportunity.synopsis || '', proposal_rationale: opportunity.proposal_rationale || '', original_language: opportunity.original_language || '',
      territory_codes: (opportunity.territory_codes || []).join(', '),
      proposed_rights_start_date: opportunity.proposed_rights_start_date || '',
      proposed_rights_end_date: opportunity.proposed_rights_end_date || '',
    } : EMPTY_OPPORTUNITY);
    setOpportunityDialog(true);
  };

  const saveLicensor = licensorMethods.handleSubmit(async (formData) => {
    if (licensorTarget && formData.status !== licensorTarget.status && (formData.status_reason || '').trim().length < 8) {
      licensorMethods.setError('status_reason', { message: 'Reason for status change must be at least 8 characters.' });
      return;
    }
    await run(async () => {
      const payload = { ...formData, country_code: (formData.country_code || '').trim().toUpperCase() || null };
      if (licensorTarget) await dispatch(updateContentAcquisitionLicensor({ id: licensorTarget.id, data: payload })).unwrap();
      else {
        const createPayload = { ...payload };
        delete createPayload.status;
        delete createPayload.status_reason;
        await dispatch(createContentAcquisitionLicensor(createPayload)).unwrap();
      }
      setLicensorDialog(false);
    }, licensorTarget ? 'Licensor record updated.' : 'Licensor added.');
  });

  const saveOpportunity = opportunityMethods.handleSubmit(async (formData) => {
    await run(async () => {
      const payload = opportunityPayload(formData);
      if (opportunityTarget) await dispatch(updateContentAcquisitionOpportunity({ id: opportunityTarget.id, data: payload })).unwrap();
      else await dispatch(createContentAcquisitionOpportunity(payload)).unwrap();
      setOpportunityDialog(false);
    }, opportunityTarget ? 'Acquisition opportunity saved as a draft.' : 'Acquisition opportunity created as a draft.');
  });

  const submitOpportunity = (opportunity) => run(
    () => dispatch(submitContentAcquisitionOpportunity(opportunity.id)).unwrap(),
    'Opportunity submitted for independent review.'
  );

  const decideOpportunity = decisionMethods.handleSubmit(async (formData) => {
    if (!decisionTarget) return;
    const target = decisionTarget;
    await run(async () => {
      await dispatch(decideContentAcquisitionOpportunity({ id: target.id, data: { decision: formData.decision, reason: formData.reason.trim() } })).unwrap();
      setDecisionTarget(null);
      decisionMethods.reset({ decision: 'approved_to_negotiate', reason: '' });
    }, formData.decision === 'rejected' ? 'Opportunity rejected with an audit reason.' : 'Opportunity approved to proceed to negotiation.');
  });

  const openNegotiations = async (opportunity) => {
    setError('');
    try {
      const result = await dispatch(fetchContentAcquisitionNegotiations(opportunity.id)).unwrap();
      setNegotiationEntries(result.data || []);
      negotiationMethods.reset({ contact_method: 'email', summary: '', follow_up: '', create_follow_up_task: false, idempotency_key: result.idempotency_key });
      setNegotiationTarget(opportunity);
    } catch (loadError) {
      setError(firstError(loadError, 'Negotiation history could not be loaded.'));
    }
  };

  const recordNegotiation = negotiationMethods.handleSubmit(async (formData) => {
    if (!negotiationTarget) return;
    if (formData.create_follow_up_task && !(formData.follow_up || '').trim()) {
      negotiationMethods.setError('follow_up', { message: 'Follow-up details are required to create a task.' });
      return;
    }
    setBusy(true); setError(''); setMessage('');
    try {
      await dispatch(recordContentAcquisitionNegotiation({ id: negotiationTarget.id, data: formData })).unwrap();
      const result = await dispatch(fetchContentAcquisitionNegotiations(negotiationTarget.id)).unwrap();
      setNegotiationEntries(result.data || []);
      negotiationMethods.reset({ contact_method: 'email', summary: '', follow_up: '', create_follow_up_task: false, idempotency_key: result.idempotency_key });
      setMessage('Negotiation update recorded in the opportunity history.');
    } catch (actionError) {
      setError(firstError(actionError, 'The negotiation update could not be recorded.'));
    } finally {
      setBusy(false);
    }
  });

  if (!hasAnyPermission(user, [PERMISSIONS.LICENSING_ACQUISITION_VIEW, PERMISSIONS.LICENSING_ACQUISITION_MANAGE, PERMISSIONS.LICENSING_ACQUISITION_APPROVE])) {
    return <DashboardContent><Alert severity="warning">You do not have permission to access content acquisition.</Alert></DashboardContent>;
  }

  const displayError = error || opportunitiesError;

  return (
    <DashboardContent>
      <RbacPageHeader title="Content acquisition" description="Maintain licensor contacts and review acquisition opportunities before contract negotiation." />
      <Stack spacing={2}>
        <SectionAnalyticsSummary domain="acquisition" defaultOpen={false} />
        {displayError && <Alert severity="error">{displayError}</Alert>}
        {message && <Alert severity="success">{message}</Alert>}
        <Alert severity="info">An approval only permits negotiation to proceed. It does not approve a budget, grant content rights, create a signed contract, or authorize payment. Record executed rights in the existing Content licensing workspace.</Alert>

        <Card sx={{ p: 2 }}>
          <Stack direction={{ xs: 'column', sm: 'row' }} justifyContent="space-between" alignItems={{ sm: 'center' }} spacing={1} sx={{ mb: 2 }}>
            <Box><Typography variant="h6">Acquisition opportunities</Typography><Typography variant="body2" color="text.secondary">Track title proposals, claimed terms, and independent negotiation approval.</Typography></Box>
            <Form methods={filterMethods} onSubmit={(event) => event.preventDefault()}>
              <Stack direction={{ xs: 'column', md: 'row' }} spacing={1}>
                <Field.Text
                  name="search"
                  size="small"
                  label="Search title or licensor"
                  fullWidth={false}
                  onChange={(event) => {
                    filterMethods.setValue('search', event.target.value);
                    setSearchInput(event.target.value);
                  }}
                />
                <Field.Select
                  name="stage"
                  size="small"
                  label="Stage"
                  fullWidth={false}
                  onChange={(event) => {
                    filterMethods.setValue('stage', event.target.value);
                    setStageFilter(event.target.value);
                  }}
                  sx={{ minWidth: 190 }}
                >
                  <MenuItem value="">All stages</MenuItem><MenuItem value="draft">Draft</MenuItem><MenuItem value="in_review">In review</MenuItem><MenuItem value="approved_to_negotiate">Approved to negotiate</MenuItem><MenuItem value="rejected">Rejected</MenuItem>
                </Field.Select>
                {canManage && <Button variant="contained" onClick={() => openOpportunity()}>Add opportunity</Button>}
              </Stack>
            </Form>
          </Stack>
          <TableContainer>
            <Table size="small">
              <TableHead><TableRow><TableCell>Proposed title</TableCell><TableCell>Licensor</TableCell><TableCell>Scope</TableCell><TableCell>Proposed term</TableCell><TableCell>Stage</TableCell><TableCell>Actions</TableCell></TableRow></TableHead>
              <TableBody>
                {opportunities.map((item) => <TableRow key={item.id} hover>
                  <TableCell><Typography variant="subtitle2">{item.content_title}</Typography>{item.content_title_bn && <Typography variant="caption" display="block" color="text.secondary">{item.content_title_bn}</Typography>}<Typography variant="caption" color="text.secondary">{item.content_type} · {item.original_language || 'Language not set'}</Typography></TableCell>
                  <TableCell>{item.licensor_display_name || item.licensor_name}</TableCell>
                  <TableCell>{(item.territory_codes || []).join(', ') || 'Territory not proposed'}</TableCell>
                  <TableCell>{item.proposed_rights_start_date || 'Open'} – {item.proposed_rights_end_date || 'Open'}</TableCell>
                  <TableCell><Stack spacing={0.5}><StatusChip status={item.stage} />{item.decision_reason && <Typography variant="caption" color="text.secondary">{item.decision_reason}</Typography>}</Stack></TableCell>
                  <TableCell><RowActionsMenu><Stack direction="row" spacing={0.5}>
                    {canManage && ['draft', 'rejected'].includes(item.stage) && <><ActionButton action="edit" onClick={() => openOpportunity(item)}>Edit</ActionButton><ActionButton action="submit" onClick={() => submitOpportunity(item)} disabled={busy}>Submit</ActionButton></>}
                    {canApprove && item.stage === 'in_review' && <><ActionButton action="review" onClick={() => { setDecisionTarget(item); decisionMethods.reset({ decision: 'approved_to_negotiate', reason: '' }); }}>Review</ActionButton></>}
                    {item.stage === 'approved_to_negotiate' && <ActionButton action="history" onClick={() => openNegotiations(item)}>Negotiation history</ActionButton>}
                  </Stack></RowActionsMenu></TableCell>
                </TableRow>)}
                {!opportunities.length && <TableRow><TableCell colSpan={6} align="center">No acquisition opportunities match this search.</TableCell></TableRow>}
              </TableBody>
            </Table>
          </TableContainer>
        </Card>

        <Card sx={{ p: 2 }}>
          <Stack direction={{ xs: 'column', sm: 'row' }} justifyContent="space-between" alignItems={{ sm: 'center' }} spacing={1} sx={{ mb: 2 }}>
            <Box><Typography variant="h6">Licensor directory</Typography><Typography variant="body2" color="text.secondary">Keep supplier and primary contact details in one permission-controlled place.</Typography></Box>
            {canManage && <Button variant="outlined" onClick={() => openLicensor()}>Add licensor</Button>}
          </Stack>
          <TableContainer><Table size="small"><TableHead><TableRow><TableCell>Licensor</TableCell><TableCell>Country</TableCell><TableCell>Primary contact</TableCell><TableCell>Status</TableCell><TableCell>Action</TableCell></TableRow></TableHead>
            <TableBody>{licensors.map((licensor) => <TableRow key={licensor.id} hover><TableCell><Typography variant="subtitle2">{licensor.display_name || licensor.legal_name}</Typography>{licensor.display_name && <Typography variant="caption" color="text.secondary">{licensor.legal_name}</Typography>}</TableCell><TableCell>{licensor.country_code || '—'}</TableCell><TableCell>{licensor.primary_contact_name || '—'}<Typography variant="caption" display="block" color="text.secondary">{licensor.primary_contact_email || licensor.primary_contact_phone || ''}</Typography></TableCell><TableCell><StatusChip status={licensor.status} /></TableCell><TableCell><RowActionsMenu><Stack direction="row" spacing={0.5}><ActionButton action="analytics" onClick={() => setAnalyticsTarget(licensor)}>Analytics</ActionButton>{canManage && <ActionButton action="edit" onClick={() => openLicensor(licensor)}>Edit</ActionButton>}</Stack></RowActionsMenu></TableCell></TableRow>)}
              {!licensors.length && <TableRow><TableCell colSpan={5} align="center">No licensors match this search.</TableCell></TableRow>}
            </TableBody></Table></TableContainer>
        </Card>
      </Stack>

      <Dialog open={licensorDialog} onClose={() => !busy && setLicensorDialog(false)} fullWidth maxWidth="sm">
        <Form methods={licensorMethods} onSubmit={saveLicensor}><DialogTitle>{licensorTarget ? 'Edit licensor' : 'Add licensor'}</DialogTitle><DialogContent><Stack spacing={1.5} sx={{ pt: 1 }}>
          <Field.Text name="legal_name" required label="Legal name" />
          <Field.Text name="display_name" label="Display name" />
          <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1.5}>
            <Field.Text name="country_code" label="Country code" fullWidth={false} inputProps={{ maxLength: 2 }} onChange={(event) => licensorMethods.setValue('country_code', event.target.value.toUpperCase())} />
            <Field.Text name="primary_contact_name" label="Primary contact" />
          </Stack>
          <Field.Text name="primary_contact_email" type="email" label="Contact email" />
          <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1.5}>
            <Field.Text name="primary_contact_phone" label="Contact phone" />
            <Field.Text name="website_url" label="Website" />
          </Stack>
          {licensorTarget && <Field.Select name="status" label="Status"><MenuItem value="active">Active</MenuItem><MenuItem value="inactive">Inactive</MenuItem></Field.Select>}
          {licensorTarget && watchedLicensorStatus !== licensorTarget.status && <Field.Text name="status_reason" required multiline minRows={2} label="Reason for status change" inputProps={{ minLength: 8, maxLength: 1000 }} />}
          <Field.Text name="notes" multiline minRows={2} label="Internal notes" />
        </Stack></DialogContent><DialogActions><Button onClick={() => setLicensorDialog(false)}>Cancel</Button><Button type="submit" variant="contained" disabled={busy}>Save licensor</Button></DialogActions></Form>
      </Dialog>

      <Dialog open={opportunityDialog} onClose={() => !busy && setOpportunityDialog(false)} fullWidth maxWidth="md">
        <Form methods={opportunityMethods} onSubmit={saveOpportunity}><DialogTitle>{opportunityTarget ? 'Edit acquisition opportunity' : 'New acquisition opportunity'}</DialogTitle><DialogContent>
          <Alert severity="info" sx={{ mb: 2 }}>Dates and territories below are proposed by the licensor and are not active playback rights.</Alert>
          <Stack spacing={1.5} sx={{ pt: 1 }}>
            <Field.Select name="licensor_id" required label="Licensor">{licensors.filter((item) => item.status === 'active').map((item) => <MenuItem key={item.id} value={item.id}>{item.display_name || item.legal_name}</MenuItem>)}</Field.Select>
            <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1.5}>
              <Field.Select name="content_type" required label="Content type" fullWidth={false}>{CONTENT_TYPES.map((type) => <MenuItem key={type} value={type}>{type.replaceAll('_', ' ')}</MenuItem>)}</Field.Select>
              <Field.Text name="content_title" required label="Proposed title (English)" />
              <Field.Text name="content_title_bn" label="Proposed title (Bangla)" />
            </Stack>
            <Field.Text name="synopsis" multiline minRows={3} label="Synopsis" />
            <Field.Text name="proposal_rationale" required multiline minRows={2} label="Acquisition rationale" helperText="Explain why this title is being considered. This is not a budget or rights approval." inputProps={{ minLength: 8, maxLength: 5000 }} />
            <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1.5}>
              <Field.Text name="original_language" label="Original language" fullWidth={false} />
              <Field.Text name="territory_codes" label="Proposed territories (ISO codes, comma separated)" placeholder="BD, MY, ID" />
            </Stack>
            <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1.5}>
              <Field.DatePicker name="proposed_rights_start_date" label="Proposed rights start" fullWidth={false} valueFormat="YYYY-MM-DD" />
              <Field.DatePicker name="proposed_rights_end_date" label="Proposed rights end" fullWidth={false} valueFormat="YYYY-MM-DD" />
            </Stack>
          </Stack>
        </DialogContent><DialogActions><Button onClick={() => setOpportunityDialog(false)}>Cancel</Button><Button type="submit" variant="contained" disabled={busy}>Save draft</Button></DialogActions></Form>
      </Dialog>

      <Dialog open={Boolean(decisionTarget)} onClose={() => !busy && setDecisionTarget(null)} fullWidth maxWidth="sm">
        <Form methods={decisionMethods} onSubmit={decideOpportunity}><DialogTitle>Review acquisition opportunity</DialogTitle><DialogContent><Stack spacing={1.5} sx={{ pt: 1 }}>
          <Typography variant="body2">{decisionTarget?.content_title} · {decisionTarget?.licensor_display_name || decisionTarget?.licensor_name}</Typography>
          <Typography variant="body2" color="text.secondary">Rationale: {decisionTarget?.proposal_rationale}</Typography>
          <Field.Select name="decision" label="Decision"><MenuItem value="approved_to_negotiate">Approve to negotiate</MenuItem><MenuItem value="rejected">Reject</MenuItem></Field.Select>
          <Field.Text name="reason" required multiline minRows={3} label="Decision reason" inputProps={{ minLength: 8, maxLength: 1000 }} />
        </Stack></DialogContent><DialogActions><Button onClick={() => setDecisionTarget(null)}>Cancel</Button><Button type="submit" variant="contained" color={watchedDecision === 'rejected' ? 'error' : 'primary'} disabled={busy}>Record decision</Button></DialogActions></Form>
      </Dialog>

      <Dialog open={Boolean(negotiationTarget)} onClose={() => !busy && setNegotiationTarget(null)} fullWidth maxWidth="md">
        <DialogTitle>Negotiation history</DialogTitle>
        <DialogContent>
          <Stack spacing={2} sx={{ pt: 1 }}>
            {error && <Alert severity="error">{error}</Alert>}
            {message && <Alert severity="success">{message}</Alert>}
            <Alert severity="info">Record factual contact summaries and follow-up tasks only. This history does not approve commercial terms, create a contract, grant rights, or authorize payment.</Alert>
            <Typography variant="subtitle2">{negotiationTarget?.content_title} · {negotiationTarget?.licensor_display_name || negotiationTarget?.licensor_name}</Typography>
            {negotiationEntries.length ? negotiationEntries.map((entry) => (
              <Card variant="outlined" key={entry.id} sx={{ p: 1.5 }}>
                <Stack direction="row" justifyContent="space-between" spacing={1}>
                  <Chip size="small" label={entry.contact_method} />
                  <Typography variant="caption" color="text.secondary">{entry.recorder_name || 'Former staff'} · {new Date(entry.created_at).toLocaleString()}</Typography>
                </Stack>
                <Typography sx={{ mt: 1, whiteSpace: 'pre-wrap' }}>{entry.summary}</Typography>
                {entry.follow_up && <Typography variant="body2" color="text.secondary" sx={{ mt: 1, whiteSpace: 'pre-wrap' }}>Follow-up: {entry.follow_up}</Typography>}
                {entry.follow_up_task_id && <Button size="small" component="a" href={`/dashboard/tasks?task=${encodeURIComponent(entry.follow_up_task_id)}`} sx={{ mt: 1, px: 0, justifyContent: 'flex-start' }}>Open follow-up task</Button>}
              </Card>
            )) : <Typography color="text.secondary">No negotiation updates recorded yet.</Typography>}
            {canManage && <Form methods={negotiationMethods} onSubmit={recordNegotiation}>
              <Stack spacing={1.5}>
                <Typography variant="subtitle1">Record an update</Typography>
                <Field.Select name="contact_method" label="Contact method">
                  <MenuItem value="email">Email</MenuItem><MenuItem value="phone">Phone</MenuItem><MenuItem value="meeting">Meeting</MenuItem><MenuItem value="other">Other</MenuItem>
                </Field.Select>
                <Field.Text name="summary" required multiline minRows={3} label="Contact summary" helperText="Do not enter proposed prices or other terms that require formal approval." inputProps={{ minLength: 8, maxLength: 5000 }} />
                <Field.Text name="follow_up" required={watchedCreateTask} multiline minRows={2} label="Follow-up" inputProps={{ maxLength: 5000 }} />
                {canCreateTask && <Field.Checkbox name="create_follow_up_task" label="Create a task assigned to me" />}
                <Button type="submit" variant="contained" disabled={busy}>Add to history</Button>
              </Stack>
            </Form>}
          </Stack>
        </DialogContent>
        <DialogActions><Button onClick={() => setNegotiationTarget(null)} disabled={busy}>Close</Button></DialogActions>
      </Dialog>

      <EntityAnalyticsDrawer
        open={Boolean(analyticsTarget)}
        onClose={() => setAnalyticsTarget(null)}
        entityType="licensor"
        entityId={analyticsTarget?.id}
        title={analyticsTarget?.display_name || analyticsTarget?.legal_name}
      />
    </DashboardContent>
  );
}
