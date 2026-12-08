'use client';

import { useCallback, useEffect, useState } from 'react';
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
import FormControlLabel from '@mui/material/FormControlLabel';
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
import { hasAnyPermission, hasPermission } from '../permissions';
import { rbacApi } from '../api/rbac.api';
import { RbacPageHeader } from './RbacPageHeader';

const EMPTY_LICENSOR = {
  legal_name: '', display_name: '', country_code: '', primary_contact_name: '',
  primary_contact_email: '', primary_contact_phone: '', website_url: '', notes: '', status: 'active', status_reason: '',
};
const EMPTY_OPPORTUNITY = {
  licensor_id: '', content_type: 'movie', content_title: '', content_title_bn: '', synopsis: '', proposal_rationale: '',
  original_language: '', territory_codes: '', proposed_rights_start_date: '', proposed_rights_end_date: '',
};
const CONTENT_TYPES = ['movie', 'tvshow', 'documentary', 'video', 'short_form', 'other'];

function firstError(error, fallback) {
  const errors = error.response?.data?.errors;
  return (errors && Object.values(errors).flat()[0]) || error.response?.data?.message || fallback;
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
  const [licensors, setLicensors] = useState([]);
  const [opportunities, setOpportunities] = useState([]);
  const [licensorDialog, setLicensorDialog] = useState(false);
  const [opportunityDialog, setOpportunityDialog] = useState(false);
  const [licensorTarget, setLicensorTarget] = useState(null);
  const [opportunityTarget, setOpportunityTarget] = useState(null);
  const [licensorForm, setLicensorForm] = useState(EMPTY_LICENSOR);
  const [opportunityForm, setOpportunityForm] = useState(EMPTY_OPPORTUNITY);
  const [decisionTarget, setDecisionTarget] = useState(null);
  const [decision, setDecision] = useState('approved_to_negotiate');
  const [decisionReason, setDecisionReason] = useState('');
  const [negotiationTarget, setNegotiationTarget] = useState(null);
  const [negotiationEntries, setNegotiationEntries] = useState([]);
  const [negotiationForm, setNegotiationForm] = useState({ contact_method: 'email', summary: '', follow_up: '', create_follow_up_task: false });
  const [searchInput, setSearchInput] = useState('');
  const [search, setSearch] = useState('');
  const [stageFilter, setStageFilter] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const [message, setMessage] = useState('');
  const canView = hasPermission(user, 'licensing.acquisition.view');
  const canManage = hasPermission(user, 'licensing.acquisition.manage');
  const canApprove = hasPermission(user, 'licensing.acquisition.approve');
  const canCreateTask = hasPermission(user, 'admin.tasks.create');

  const load = useCallback(async () => {
    if (!canView) return null;
    return Promise.all([
      rbacApi.contentAcquisitionLicensors({ per_page: 100, search: search || undefined }),
      rbacApi.contentAcquisitionOpportunities({ per_page: 100, search: search || undefined, stage: stageFilter || undefined }),
    ]);
  }, [canView, search, stageFilter]);

  const applyLoad = useCallback(([supplierResult, opportunityResult]) => {
    setLicensors(supplierResult.data || []);
    setOpportunities(opportunityResult.data || []);
  }, []);

  useEffect(() => {
    let active = true;
    load().then((result) => { if (active && result) applyLoad(result); })
      .catch((loadError) => { if (active) setError(firstError(loadError, 'Acquisition records could not be loaded.')); });
    return () => { active = false; };
  }, [applyLoad, load]);

  useEffect(() => {
    const timeout = setTimeout(() => setSearch(searchInput.trim()), 250);
    return () => clearTimeout(timeout);
  }, [searchInput]);

  const run = async (operation, success) => {
    setBusy(true); setError(''); setMessage('');
    try {
      await operation();
      const result = await load();
      if (result) applyLoad(result);
      setMessage(success);
    } catch (actionError) {
      setError(firstError(actionError, 'The acquisition action could not be completed.'));
    } finally {
      setBusy(false);
    }
  };

  const openLicensor = (licensor = null) => {
    setLicensorTarget(licensor);
    setLicensorForm(licensor ? {
      legal_name: licensor.legal_name || '', display_name: licensor.display_name || '', country_code: licensor.country_code || '',
      primary_contact_name: licensor.primary_contact_name || '', primary_contact_email: licensor.primary_contact_email || '',
      primary_contact_phone: licensor.primary_contact_phone || '', website_url: licensor.website_url || '', notes: licensor.notes || '', status: licensor.status || 'active', status_reason: '',
    } : EMPTY_LICENSOR);
    setLicensorDialog(true);
  };

  const openOpportunity = (opportunity = null) => {
    setOpportunityTarget(opportunity);
    setOpportunityForm(opportunity ? {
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

  const saveLicensor = async (event) => {
    event.preventDefault();
    await run(async () => {
      const payload = { ...licensorForm, country_code: licensorForm.country_code.trim().toUpperCase() || null };
      if (licensorTarget) await rbacApi.updateContentAcquisitionLicensor(licensorTarget.id, payload);
      else {
        const createPayload = { ...payload };
        delete createPayload.status;
        delete createPayload.status_reason;
        await rbacApi.createContentAcquisitionLicensor(createPayload);
      }
      setLicensorDialog(false);
    }, licensorTarget ? 'Licensor record updated.' : 'Licensor added.');
  };

  const saveOpportunity = async (event) => {
    event.preventDefault();
    await run(async () => {
      const payload = opportunityPayload(opportunityForm);
      if (opportunityTarget) await rbacApi.updateContentAcquisitionOpportunity(opportunityTarget.id, payload);
      else await rbacApi.createContentAcquisitionOpportunity(payload);
      setOpportunityDialog(false);
    }, opportunityTarget ? 'Acquisition opportunity saved as a draft.' : 'Acquisition opportunity created as a draft.');
  };

  const submitOpportunity = (opportunity) => run(
    () => rbacApi.submitContentAcquisitionOpportunity(opportunity.id),
    'Opportunity submitted for independent review.'
  );

  const decideOpportunity = async (event) => {
    event.preventDefault();
    if (!decisionTarget) return;
    const target = decisionTarget;
    await run(async () => {
      await rbacApi.decideContentAcquisitionOpportunity(target.id, { decision, reason: decisionReason.trim() });
      setDecisionTarget(null); setDecisionReason('');
    }, decision === 'rejected' ? 'Opportunity rejected with an audit reason.' : 'Opportunity approved to proceed to negotiation.');
  };

  const openNegotiations = async (opportunity) => {
    setError('');
    try {
      const result = await rbacApi.contentAcquisitionNegotiations(opportunity.id);
      setNegotiationEntries(result.data || []);
      setNegotiationForm({ contact_method: 'email', summary: '', follow_up: '', create_follow_up_task: false, idempotency_key: result.idempotency_key });
      setNegotiationTarget(opportunity);
    } catch (loadError) {
      setError(firstError(loadError, 'Negotiation history could not be loaded.'));
    }
  };

  const recordNegotiation = async (event) => {
    event.preventDefault();
    if (!negotiationTarget) return;
    setBusy(true); setError(''); setMessage('');
    try {
      await rbacApi.recordContentAcquisitionNegotiation(negotiationTarget.id, negotiationForm);
      const result = await rbacApi.contentAcquisitionNegotiations(negotiationTarget.id);
      setNegotiationEntries(result.data || []);
      setNegotiationForm({ contact_method: 'email', summary: '', follow_up: '', create_follow_up_task: false, idempotency_key: result.idempotency_key });
      setMessage('Negotiation update recorded in the opportunity history.');
    } catch (actionError) {
      setError(firstError(actionError, 'The negotiation update could not be recorded.'));
    } finally {
      setBusy(false);
    }
  };

  if (!hasAnyPermission(user, ['licensing.acquisition.view', 'licensing.acquisition.manage', 'licensing.acquisition.approve'])) {
    return <DashboardContent><Alert severity="warning">You do not have permission to access content acquisition.</Alert></DashboardContent>;
  }

  return (
    <DashboardContent>
      <RbacPageHeader title="Content acquisition" description="Maintain licensor contacts and review acquisition opportunities before contract negotiation." />
      <Stack spacing={2}>
        {error && <Alert severity="error">{error}</Alert>}
        {message && <Alert severity="success">{message}</Alert>}
        <Alert severity="info">An approval only permits negotiation to proceed. It does not approve a budget, grant content rights, create a signed contract, or authorize payment. Record executed rights in the existing Content licensing workspace.</Alert>

        <Card sx={{ p: 2 }}>
          <Stack direction={{ xs: 'column', sm: 'row' }} justifyContent="space-between" alignItems={{ sm: 'center' }} spacing={1} sx={{ mb: 2 }}>
            <Box><Typography variant="h6">Acquisition opportunities</Typography><Typography variant="body2" color="text.secondary">Track title proposals, claimed terms, and independent negotiation approval.</Typography></Box>
            <Stack direction={{ xs: 'column', md: 'row' }} spacing={1}>
              <TextField size="small" label="Search title or licensor" value={searchInput} onChange={(event) => setSearchInput(event.target.value)} />
              <TextField select size="small" label="Stage" value={stageFilter} onChange={(event) => setStageFilter(event.target.value)} sx={{ minWidth: 190 }}>
                <MenuItem value="">All stages</MenuItem><MenuItem value="draft">Draft</MenuItem><MenuItem value="in_review">In review</MenuItem><MenuItem value="approved_to_negotiate">Approved to negotiate</MenuItem><MenuItem value="rejected">Rejected</MenuItem>
              </TextField>
              {canManage && <Button variant="contained" onClick={() => openOpportunity()}>Add opportunity</Button>}
            </Stack>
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
                  <TableCell><Stack spacing={0.5}><Chip size="small" label={item.stage.replaceAll('_', ' ')} color={item.stage === 'approved_to_negotiate' ? 'success' : item.stage === 'rejected' ? 'error' : item.stage === 'in_review' ? 'warning' : 'default'} />{item.decision_reason && <Typography variant="caption" color="text.secondary">{item.decision_reason}</Typography>}</Stack></TableCell>
                  <TableCell><Stack direction="row" spacing={0.5}>
                    {canManage && ['draft', 'rejected'].includes(item.stage) && <><Button size="small" onClick={() => openOpportunity(item)}>Edit</Button><Button size="small" onClick={() => submitOpportunity(item)} disabled={busy}>Submit</Button></>}
                    {canApprove && item.stage === 'in_review' && <><Button size="small" onClick={() => { setDecisionTarget(item); setDecision('approved_to_negotiate'); }}>Review</Button></>}
                    {item.stage === 'approved_to_negotiate' && <Button size="small" onClick={() => openNegotiations(item)}>Negotiation history</Button>}
                  </Stack></TableCell>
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
            <TableBody>{licensors.map((licensor) => <TableRow key={licensor.id} hover><TableCell><Typography variant="subtitle2">{licensor.display_name || licensor.legal_name}</Typography>{licensor.display_name && <Typography variant="caption" color="text.secondary">{licensor.legal_name}</Typography>}</TableCell><TableCell>{licensor.country_code || '—'}</TableCell><TableCell>{licensor.primary_contact_name || '—'}<Typography variant="caption" display="block" color="text.secondary">{licensor.primary_contact_email || licensor.primary_contact_phone || ''}</Typography></TableCell><TableCell><Chip size="small" label={licensor.status} color={licensor.status === 'active' ? 'success' : 'default'} /></TableCell><TableCell>{canManage && <Button size="small" onClick={() => openLicensor(licensor)}>Edit</Button>}</TableCell></TableRow>)}
              {!licensors.length && <TableRow><TableCell colSpan={5} align="center">No licensors match this search.</TableCell></TableRow>}
            </TableBody></Table></TableContainer>
        </Card>
      </Stack>

      <Dialog open={licensorDialog} onClose={() => !busy && setLicensorDialog(false)} fullWidth maxWidth="sm">
        <Box component="form" onSubmit={saveLicensor}><DialogTitle>{licensorTarget ? 'Edit licensor' : 'Add licensor'}</DialogTitle><DialogContent><Stack spacing={1.5} sx={{ pt: 1 }}>
          <TextField required label="Legal name" value={licensorForm.legal_name} onChange={(event) => setLicensorForm({ ...licensorForm, legal_name: event.target.value })} />
          <TextField label="Display name" value={licensorForm.display_name} onChange={(event) => setLicensorForm({ ...licensorForm, display_name: event.target.value })} />
          <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1.5}><TextField label="Country code" inputProps={{ maxLength: 2 }} value={licensorForm.country_code} onChange={(event) => setLicensorForm({ ...licensorForm, country_code: event.target.value.toUpperCase() })} /><TextField label="Primary contact" fullWidth value={licensorForm.primary_contact_name} onChange={(event) => setLicensorForm({ ...licensorForm, primary_contact_name: event.target.value })} /></Stack>
      <TextField type="email" label="Contact email" value={licensorForm.primary_contact_email} onChange={(event) => setLicensorForm({ ...licensorForm, primary_contact_email: event.target.value })} />
          <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1.5}><TextField label="Contact phone" fullWidth value={licensorForm.primary_contact_phone} onChange={(event) => setLicensorForm({ ...licensorForm, primary_contact_phone: event.target.value })} /><TextField label="Website" fullWidth value={licensorForm.website_url} onChange={(event) => setLicensorForm({ ...licensorForm, website_url: event.target.value })} /></Stack>
          {licensorTarget && <TextField select label="Status" value={licensorForm.status} onChange={(event) => setLicensorForm({ ...licensorForm, status: event.target.value })}><MenuItem value="active">Active</MenuItem><MenuItem value="inactive">Inactive</MenuItem></TextField>}
          {licensorTarget && licensorForm.status !== licensorTarget.status && <TextField required multiline minRows={2} label="Reason for status change" value={licensorForm.status_reason} onChange={(event) => setLicensorForm({ ...licensorForm, status_reason: event.target.value })} inputProps={{ minLength: 8, maxLength: 1000 }} />}
          <TextField multiline minRows={2} label="Internal notes" value={licensorForm.notes} onChange={(event) => setLicensorForm({ ...licensorForm, notes: event.target.value })} />
        </Stack></DialogContent><DialogActions><Button onClick={() => setLicensorDialog(false)}>Cancel</Button><Button type="submit" variant="contained" disabled={busy}>Save licensor</Button></DialogActions></Box>
      </Dialog>

      <Dialog open={opportunityDialog} onClose={() => !busy && setOpportunityDialog(false)} fullWidth maxWidth="md">
        <Box component="form" onSubmit={saveOpportunity}><DialogTitle>{opportunityTarget ? 'Edit acquisition opportunity' : 'New acquisition opportunity'}</DialogTitle><DialogContent>
          <Alert severity="info" sx={{ mb: 2 }}>Dates and territories below are proposed by the licensor and are not active playback rights.</Alert>
          <Stack spacing={1.5} sx={{ pt: 1 }}>
            <TextField select required label="Licensor" value={opportunityForm.licensor_id} onChange={(event) => setOpportunityForm({ ...opportunityForm, licensor_id: event.target.value })}>{licensors.filter((item) => item.status === 'active').map((item) => <MenuItem key={item.id} value={item.id}>{item.display_name || item.legal_name}</MenuItem>)}</TextField>
            <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1.5}><TextField select required label="Content type" value={opportunityForm.content_type} onChange={(event) => setOpportunityForm({ ...opportunityForm, content_type: event.target.value })}>{CONTENT_TYPES.map((type) => <MenuItem key={type} value={type}>{type.replaceAll('_', ' ')}</MenuItem>)}</TextField><TextField required fullWidth label="Proposed title (English)" value={opportunityForm.content_title} onChange={(event) => setOpportunityForm({ ...opportunityForm, content_title: event.target.value })} /><TextField fullWidth label="Proposed title (Bangla)" value={opportunityForm.content_title_bn} onChange={(event) => setOpportunityForm({ ...opportunityForm, content_title_bn: event.target.value })} /></Stack>
            <TextField multiline minRows={3} label="Synopsis" value={opportunityForm.synopsis} onChange={(event) => setOpportunityForm({ ...opportunityForm, synopsis: event.target.value })} />
            <TextField required multiline minRows={2} label="Acquisition rationale" helperText="Explain why this title is being considered. This is not a budget or rights approval." value={opportunityForm.proposal_rationale} onChange={(event) => setOpportunityForm({ ...opportunityForm, proposal_rationale: event.target.value })} inputProps={{ minLength: 8, maxLength: 5000 }} />
            <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1.5}><TextField label="Original language" value={opportunityForm.original_language} onChange={(event) => setOpportunityForm({ ...opportunityForm, original_language: event.target.value })} /><TextField fullWidth label="Proposed territories (ISO codes, comma separated)" placeholder="BD, MY, ID" value={opportunityForm.territory_codes} onChange={(event) => setOpportunityForm({ ...opportunityForm, territory_codes: event.target.value })} /></Stack>
            <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1.5}><TextField type="date" label="Proposed rights start" InputLabelProps={{ shrink: true }} value={opportunityForm.proposed_rights_start_date} onChange={(event) => setOpportunityForm({ ...opportunityForm, proposed_rights_start_date: event.target.value })} /><TextField type="date" label="Proposed rights end" InputLabelProps={{ shrink: true }} value={opportunityForm.proposed_rights_end_date} onChange={(event) => setOpportunityForm({ ...opportunityForm, proposed_rights_end_date: event.target.value })} /></Stack>
          </Stack>
        </DialogContent><DialogActions><Button onClick={() => setOpportunityDialog(false)}>Cancel</Button><Button type="submit" variant="contained" disabled={busy}>Save draft</Button></DialogActions></Box>
      </Dialog>

      <Dialog open={Boolean(decisionTarget)} onClose={() => !busy && setDecisionTarget(null)} fullWidth maxWidth="sm">
        <Box component="form" onSubmit={decideOpportunity}><DialogTitle>Review acquisition opportunity</DialogTitle><DialogContent><Stack spacing={1.5} sx={{ pt: 1 }}>
          <Typography variant="body2">{decisionTarget?.content_title} · {decisionTarget?.licensor_display_name || decisionTarget?.licensor_name}</Typography>
          <Typography variant="body2" color="text.secondary">Rationale: {decisionTarget?.proposal_rationale}</Typography>
          <TextField select label="Decision" value={decision} onChange={(event) => setDecision(event.target.value)}><MenuItem value="approved_to_negotiate">Approve to negotiate</MenuItem><MenuItem value="rejected">Reject</MenuItem></TextField>
          <TextField required multiline minRows={3} label="Decision reason" value={decisionReason} onChange={(event) => setDecisionReason(event.target.value)} inputProps={{ minLength: 8, maxLength: 1000 }} />
        </Stack></DialogContent><DialogActions><Button onClick={() => setDecisionTarget(null)}>Cancel</Button><Button type="submit" variant="contained" color={decision === 'rejected' ? 'error' : 'primary'} disabled={busy}>Record decision</Button></DialogActions></Box>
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
            {canManage && <Box component="form" onSubmit={recordNegotiation}>
              <Stack spacing={1.5}>
                <Typography variant="subtitle1">Record an update</Typography>
                <TextField select label="Contact method" value={negotiationForm.contact_method} onChange={(event) => setNegotiationForm({ ...negotiationForm, contact_method: event.target.value })}>
                  <MenuItem value="email">Email</MenuItem><MenuItem value="phone">Phone</MenuItem><MenuItem value="meeting">Meeting</MenuItem><MenuItem value="other">Other</MenuItem>
                </TextField>
                <TextField required multiline minRows={3} label="Contact summary" helperText="Do not enter proposed prices or other terms that require formal approval." value={negotiationForm.summary} onChange={(event) => setNegotiationForm({ ...negotiationForm, summary: event.target.value })} inputProps={{ minLength: 8, maxLength: 5000 }} />
                <TextField required={negotiationForm.create_follow_up_task} multiline minRows={2} label="Follow-up" value={negotiationForm.follow_up} onChange={(event) => setNegotiationForm({ ...negotiationForm, follow_up: event.target.value })} inputProps={{ maxLength: 5000 }} />
                {canCreateTask && <FormControlLabel control={<Checkbox checked={negotiationForm.create_follow_up_task} onChange={(event) => setNegotiationForm({ ...negotiationForm, create_follow_up_task: event.target.checked })} />} label="Create a task assigned to me" />}
                <Button type="submit" variant="contained" disabled={busy}>Add to history</Button>
              </Stack>
            </Box>}
          </Stack>
        </DialogContent>
        <DialogActions><Button onClick={() => setNegotiationTarget(null)} disabled={busy}>Close</Button></DialogActions>
      </Dialog>
    </DashboardContent>
  );
}
