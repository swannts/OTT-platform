'use client';

import dayjs from 'dayjs';
import { z as zod } from 'zod';
import { useCallback, useEffect, useRef, useState } from 'react';
import { useForm } from 'react-hook-form';
import { zodResolver } from '@hookform/resolvers/zod';
import { useUrlTabs } from 'src/hooks/use-url-tabs';
import {
  Alert,
  Box,
  Button,
  Card,
  CardContent,
  Checkbox,
  Dialog,
  DialogActions,
  DialogContent,
  DialogTitle,
  MenuItem,
  ListItemText,
  Stack,
  Tab,
  Table,
  TableBody,
  TableCell,
  TableContainer,
  TableHead,
  TablePagination,
  TableRow,
  Tabs,
  TextField,
  Typography,
} from '@mui/material';
import { DateTimePicker } from '@mui/x-date-pickers/DateTimePicker';

import { formatStr } from 'src/utils/format-time';
import { Form, Field } from 'src/components/hook-form';
import { StatusChip, ActionButton } from 'src/components/status';
import { DashboardContent } from 'src/layouts/dashboard';
import { useAuthContext } from 'src/auth/hooks';
import { PERMISSIONS, hasPermission } from 'src/features/rbac/permissions';
import { SectionAnalyticsSummary } from 'src/features/analytics/components/SectionAnalyticsSummary';
import { useAppDispatch, useAppSelector } from 'src/store/hooks';
import {
  addSecurityCaseNote,
  approveAccessReviewCampaignItemWaiver,
  approveTempPermission,
  createAccessReviewCampaign,
  fetchAccessReviewAssignments,
  fetchAccessReviewCampaignItems,
  fetchAccessReviewCampaigns,
  fetchAccessReviewSubjects,
  fetchSecurityCaseEvents,
  fetchSecurityCases,
  fetchSecurityGovernanceOverview,
  reassignAccessReviewCampaignItem,
  recordAccessReview,
  resolveSecurityCase,
  revokeSecuritySession,
  selectGovernance,
  storeSecurityCase,
  updateMfaPolicy,
  verifyAccessReviewRemediation,
  waiveAccessReviewCampaignItem,
} from 'src/store/slices/governanceSlice';
import { RowActionsMenu } from 'src/components/row-actions-menu';

const SECURITY_GOVERNANCE_TABS = ['cases', 'temporary-permissions', 'delegations', 'sessions', 'access-reviews'];
const CaseSchema = zod.object({
  case_type: zod.string().default('fraud'),
  severity: zod.string().default('medium'),
  summary: zod.string().trim().min(5, 'Summary must be at least 5 characters.'),
});

export function SecurityGovernancePage() {
  const dispatch = useAppDispatch();
  const { data, error: fetchError } = useAppSelector((state) => selectGovernance(state).securityGovernanceOverview);
  const { user } = useAuthContext();
  const canManageSecurity = hasPermission(user, PERMISSIONS.SECURITY_GOVERNANCE_MANAGE);
  const canApproveSecurity = hasPermission(user, PERMISSIONS.SECURITY_GOVERNANCE_APPROVE);
  const canReviewAccess = hasPermission(user, PERMISSIONS.SECURITY_GOVERNANCE_APPROVE);
  const { value: tab, onChange: handleTabChange } = useUrlTabs('/dashboard/governance/security', SECURITY_GOVERNANCE_TABS, 'cases');
  const [reviewSubjects, setReviewSubjects] = useState([]);
  const [reviewSearch, setReviewSearch] = useState('');
  const [selectedReviewStaffId, setSelectedReviewStaffId] = useState('');
  const [reviewDecision, setReviewDecision] = useState('certified');
  const [reviewNotes, setReviewNotes] = useState('');
  const [reviewBusy, setReviewBusy] = useState(false);
  const [reviewSubjectOverride, setReviewSubjectOverride] = useState(null);
  const [activeReviewCampaignId, setActiveReviewCampaignId] = useState('');
  const [reviewCampaigns, setReviewCampaigns] = useState([]);
  const [reviewAssignments, setReviewAssignments] = useState([]);
  const [campaignDialogOpen, setCampaignDialogOpen] = useState(false);
  const [campaignName, setCampaignName] = useState('');
  const [campaignDueAt, setCampaignDueAt] = useState('');
  const [campaignSubjectIds, setCampaignSubjectIds] = useState([]);
  const [campaignReviewerIds, setCampaignReviewerIds] = useState([]);
  const [campaignBusy, setCampaignBusy] = useState(false);
  const [managedCampaign, setManagedCampaign] = useState(null);
  const [managedCampaignItems, setManagedCampaignItems] = useState([]);
  const [managedCampaignEvents, setManagedCampaignEvents] = useState([]);
  const [campaignItemDrafts, setCampaignItemDrafts] = useState({});
  const [campaignItemBusyId, setCampaignItemBusyId] = useState('');
  const reviewSubjectsRequest = useRef(0);
  const [caseHistoryId, setCaseHistoryId] = useState('');
  const [caseEvents, setCaseEvents] = useState([]);
  const [caseNoteDraft, setCaseNoteDraft] = useState('');
  const [caseNoteBusy, setCaseNoteBusy] = useState(false);
  const [caseTransition, setCaseTransition] = useState(null);
  const [caseTransitionNote, setCaseTransitionNote] = useState('');
  const [caseTransitionBusy, setCaseTransitionBusy] = useState(false);
  const [caseFilters, setCaseFilters] = useState({ status: 'all', case_type: 'all', severity: 'all', search: '' });
  const [casePage, setCasePage] = useState(0);
  const [casePerPage, setCasePerPage] = useState(25);
  const [caseListing, setCaseListing] = useState({ data: [], meta: { total: 0, last_page: 1, status_counts: {} } });
  const caseRequestSequence = useRef(0);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');

  const mfaMethods = useForm({ defaultValues: { mfa_enforced: false } });
  const caseMethods = useForm({
    resolver: zodResolver(CaseSchema),
    defaultValues: { case_type: 'fraud', severity: 'medium', summary: '' },
  });

  const loadReviewSubjects = useCallback(async () => {
    if (!canReviewAccess && !canManageSecurity) return;
    const requestSequence = ++reviewSubjectsRequest.current;
    try {
      const result = await dispatch(fetchAccessReviewSubjects({ per_page: 100, search: reviewSearch.trim() || undefined })).unwrap();
      if (requestSequence !== reviewSubjectsRequest.current) return;
      const subjects = result?.data || [];
      setReviewSubjects((current) => [...new Map([...current, ...subjects].map((subject) => [String(subject.staff_id), subject])).values()]);
      setSelectedReviewStaffId((current) => current || String(subjects[0]?.staff_id || ''));
    } catch (e) {
      if (requestSequence === reviewSubjectsRequest.current) setError(typeof e === 'string' ? e : e?.response?.data?.message || e?.message || 'Unable to load staff access for review.');
    }
  }, [canManageSecurity, canReviewAccess, dispatch, reviewSearch]);

  const loadCampaignWork = useCallback(async () => {
    try {
      const [campaigns, assignments] = await Promise.all([
        dispatch(fetchAccessReviewCampaigns()).unwrap(),
        canReviewAccess ? dispatch(fetchAccessReviewAssignments()).unwrap() : Promise.resolve([]),
      ]);
      setReviewCampaigns(campaigns || []);
      setReviewAssignments(assignments || []);
    } catch (e) {
      setError(typeof e === 'string' ? e : e?.response?.data?.message || e?.message || 'Unable to load access review campaigns.');
    }
  }, [canReviewAccess, dispatch]);

  const load = useCallback(async () => {
    setError('');
    const action = await dispatch(fetchSecurityGovernanceOverview());
    if (fetchSecurityGovernanceOverview.fulfilled.match(action)) {
      mfaMethods.reset({ mfa_enforced: Boolean(action.payload?.mfa_enforced) });
    }
  }, [dispatch, mfaMethods]);

  const loadSecurityCases = useCallback(async () => {
    const requestSequence = ++caseRequestSequence.current;
    try {
      const result = await dispatch(fetchSecurityCases({
        ...caseFilters, search: caseFilters.search.trim() || undefined,
        page: casePage + 1, per_page: casePerPage,
      })).unwrap();
      if (requestSequence === caseRequestSequence.current) setCaseListing(result);
    } catch (e) {
      if (requestSequence === caseRequestSequence.current) setError(typeof e === 'string' ? e : e?.response?.data?.message || e?.message || 'Unable to load security cases.');
    }
  }, [caseFilters, casePage, casePerPage, dispatch]);

  useEffect(() => { load(); }, [load]);
  useEffect(() => {
    if (tab !== 'cases') return undefined;
    const timeout = setTimeout(loadSecurityCases, 250);
    return () => clearTimeout(timeout);
  }, [tab, loadSecurityCases]);
  useEffect(() => {
    if (tab !== 'access-reviews' || (!canReviewAccess && !canManageSecurity)) return undefined;
    const timeout = setTimeout(loadReviewSubjects, 250);
    return () => clearTimeout(timeout);
  }, [tab, canManageSecurity, canReviewAccess, loadReviewSubjects]);
  useEffect(() => {
    if (tab !== 'access-reviews') return undefined;
    const timeout = setTimeout(loadCampaignWork, 250);
    return () => clearTimeout(timeout);
  }, [tab, loadCampaignWork]);

  const openCase = caseMethods.handleSubmit(async (formData) => {
    await dispatch(storeSecurityCase(formData)).unwrap();
    caseMethods.reset({ case_type: 'fraud', severity: 'medium', summary: '' });
    setNotice('Security case opened.');
    await Promise.all([load(), loadSecurityCases()]);
  });

  const submitAccessReview = async (event) => {
    event.preventDefault();
    if (!selectedReviewStaffId || reviewNotes.trim().length < 5) return;
    setReviewBusy(true);
    setError('');
    try {
      await dispatch(recordAccessReview({
        subject_staff_id: Number(selectedReviewStaffId), decision: reviewDecision, notes: reviewNotes.trim(),
        ...(activeReviewCampaignId ? { campaign_id: activeReviewCampaignId } : {}),
      })).unwrap();
      setNotice('Access review recorded with a hash-verified snapshot of the staff member’s current access.');
      setReviewNotes('');
      setReviewDecision('certified');
      setReviewSubjectOverride(null);
      setActiveReviewCampaignId('');
      await Promise.all([load(), loadReviewSubjects(), loadCampaignWork()]);
    } catch (e) {
      setError(typeof e === 'string' ? e : e?.response?.data?.message || e?.message || 'Unable to record this access review.');
    } finally {
      setReviewBusy(false);
    }
  };

  const loadAssignedReview = async (assignment) => {
    setError('');
    const requestSequence = ++reviewSubjectsRequest.current;
    try {
      const result = await dispatch(fetchAccessReviewSubjects({ staff_id: assignment.subject_staff_id, per_page: 1 })).unwrap();
      if (requestSequence !== reviewSubjectsRequest.current) return;
      const subject = result?.data?.[0];
      if (!subject) throw new Error('The assigned staff account is no longer eligible for review.');
      setReviewSubjects((current) => [...new Map([...current, subject].map((item) => [String(item.staff_id), item])).values()]);
      setReviewSubjectOverride(subject);
      setSelectedReviewStaffId(String(subject.staff_id));
      setActiveReviewCampaignId(assignment.campaign_id);
      setReviewDecision('certified');
      setReviewNotes('');
      setNotice(`${assignment.campaign_name}: review the current access snapshot and record the assigned certification.`);
    } catch (e) {
      setError(typeof e === 'string' ? e : e?.response?.data?.message || e?.message || 'Unable to load the assigned staff access.');
    }
  };

  const submitReviewCampaign = async (event) => {
    event.preventDefault();
    if (!campaignName.trim() || !campaignDueAt || !campaignSubjectIds.length || !campaignReviewerIds.length) return;
    setCampaignBusy(true);
    setError('');
    try {
      await dispatch(createAccessReviewCampaign({
        name: campaignName.trim(), due_at: new Date(campaignDueAt).toISOString(),
        subject_staff_ids: campaignSubjectIds.map(Number), reviewer_staff_ids: campaignReviewerIds.map(Number),
      })).unwrap();
      setCampaignDialogOpen(false);
      setCampaignName('');
      setCampaignDueAt('');
      setCampaignSubjectIds([]);
      setCampaignReviewerIds([]);
      setNotice('Access review campaign created and assignments distributed to independent reviewers.');
      await loadCampaignWork();
    } catch (e) {
      setError(typeof e === 'string' ? e : e?.response?.data?.message || e?.message || 'Unable to create this access review campaign.');
    } finally {
      setCampaignBusy(false);
    }
  };

  const manageCampaign = async (campaign) => {
    setError('');
    try {
      const result = await dispatch(fetchAccessReviewCampaignItems(campaign.id)).unwrap();
      setManagedCampaign(campaign);
      setManagedCampaignItems(result.data || []);
      setManagedCampaignEvents(result.events || []);
      setCampaignItemDrafts({});
    } catch (e) {
      setError(typeof e === 'string' ? e : e?.response?.data?.message || e?.message || 'Unable to load campaign assignments.');
    }
  };

  const updateCampaignItemDraft = (itemId, key, value) => {
    setCampaignItemDrafts((current) => ({ ...current, [itemId]: { ...current[itemId], [key]: value } }));
  };

  const resolveCampaignItem = async (item, action) => {
    const draft = campaignItemDrafts[item.id] || {};
    if (draft.reason?.trim().length < 5 || (action === 'reassign' && !draft.reviewerId)) return;
    setCampaignItemBusyId(item.id);
    setError('');
    try {
      const payload = { reason: draft.reason.trim() };
      if (action === 'reassign') payload.reviewer_staff_id = Number(draft.reviewerId);
      if (action === 'reassign') await dispatch(reassignAccessReviewCampaignItem({ campaignId: managedCampaign.id, itemId: item.id, payload })).unwrap();
      else await dispatch(waiveAccessReviewCampaignItem({ campaignId: managedCampaign.id, itemId: item.id, payload })).unwrap();
      setNotice(action === 'reassign' ? 'Review assignment reassigned and recorded in campaign history.' : 'Review assignment waived with an audited reason.');
      await manageCampaign(managedCampaign);
      await loadCampaignWork();
    } catch (e) {
      setError(typeof e === 'string' ? e : e?.response?.data?.message || e?.message || 'Unable to update campaign assignment.');
    } finally {
      setCampaignItemBusyId('');
    }
  };

  const showCaseHistory = async (caseId) => {
    if (caseHistoryId === caseId) {
      setCaseHistoryId('');
      setCaseEvents([]);
      return;
    }
    setError('');
    try {
      setCaseEvents(await dispatch(fetchSecurityCaseEvents(caseId)).unwrap());
      setCaseHistoryId(caseId);
      setCaseNoteDraft('');
    } catch (e) {
      setError(typeof e === 'string' ? e : e?.response?.data?.message || e?.message || 'Unable to load the investigation history.');
    }
  };

  const submitCaseNote = async (event) => {
    event.preventDefault();
    if (!caseHistoryId || caseNoteDraft.trim().length < 5) return;
    setCaseNoteBusy(true);
    setError('');
    try {
      await dispatch(addSecurityCaseNote({ caseId: caseHistoryId, note: caseNoteDraft.trim() })).unwrap();
      setCaseNoteDraft('');
      setCaseEvents(await dispatch(fetchSecurityCaseEvents(caseHistoryId)).unwrap());
      setNotice('Investigation note added to the case history.');
    } catch (e) {
      setError(typeof e === 'string' ? e : e?.response?.data?.message || e?.message || 'Unable to add the investigation note.');
    } finally {
      setCaseNoteBusy(false);
    }
  };

  const submitCaseTransition = async (event) => {
    event.preventDefault();
    if (!caseTransition || caseTransitionNote.trim().length < 5) return;
    setCaseTransitionBusy(true);
    setError('');
    try {
      await dispatch(resolveSecurityCase({ caseId: caseTransition.id, payload: { status: caseTransition.status, resolution_note: caseTransitionNote.trim() } })).unwrap();
      setCaseTransition(null);
      setCaseTransitionNote('');
      setNotice(`Case moved to ${caseTransition.status}.`);
      await Promise.all([load(), loadSecurityCases()]);
      if (caseHistoryId === caseTransition.id) setCaseEvents(await dispatch(fetchSecurityCaseEvents(caseTransition.id)).unwrap());
    } catch (e) {
      setError(typeof e === 'string' ? e : e?.response?.data?.message || e?.message || 'Unable to update the security case.');
    } finally {
      setCaseTransitionBusy(false);
    }
  };

  const selectedReviewSubject = reviewSubjectOverride?.staff_id === Number(selectedReviewStaffId)
    ? reviewSubjectOverride : reviewSubjects.find((subject) => String(subject.staff_id) === selectedReviewStaffId);
  const reviewSubjectOptions = selectedReviewSubject && !reviewSubjects.some((subject) => String(subject.staff_id) === String(selectedReviewSubject.staff_id))
    ? [selectedReviewSubject, ...reviewSubjects] : reviewSubjects;
  const currentUserReviewer = canReviewAccess && user?.id && !reviewSubjects.some((subject) => String(subject.staff_id) === String(user.id))
    ? [{ staff_id: user.id, name: user.name || user.email, email: user.email, effective_permissions: user.permissions || [] }] : [];
  const reviewerOptions = [...reviewSubjects, ...currentUserReviewer].filter((subject) =>
    subject.effective_permissions?.includes('security.governance.approve')
    || subject.temporary_permissions?.some((grant) => grant.permission === 'security.governance.approve'));
  const searchTerm = reviewSearch.trim().toLocaleLowerCase();
  const visibleReviewSubjects = searchTerm
    ? reviewSubjects.filter((subject) => `${subject.name} ${subject.email}`.toLocaleLowerCase().includes(searchTerm))
    : reviewSubjects;
  const visibleReviewerOptions = searchTerm
    ? reviewerOptions.filter((subject) => `${subject.name} ${subject.email}`.toLocaleLowerCase().includes(searchTerm))
    : reviewerOptions;
  const securityCases = caseListing?.data || [];
  const caseHistoryCase = securityCases.find((item) => item.id === caseHistoryId);
  const updateCaseFilter = (key, value) => {
    setCasePage(0);
    setCaseHistoryId('');
    setCaseEvents([]);
    setCaseFilters((current) => ({ ...current, [key]: value }));
  };

  return (
    <DashboardContent maxWidth="xl">
      <Stack spacing={3}>
        <SectionAnalyticsSummary domain="security" defaultOpen={false} />
        <Stack direction={{ xs: 'column', sm: 'row' }} justifyContent="space-between" alignItems={{ sm: 'center' }}>
          <Box>
            <Typography variant="h4">Security & Access Governance</Typography>
            <Typography variant="body2" color="text.secondary">
              Staff MFA policy, privileged sessions, temporary permissions, approval delegations, periodic access reviews, and fraud/security cases.
            </Typography>
          </Box>
          <Form methods={mfaMethods} onSubmit={(e) => e.preventDefault()}>
            <Field.Switch
              name="mfa_enforced"
              label="Enforce Staff MFA"
              slotProps={{
                switch: {
                  onChange: async (e) => {
                    const checked = e.target.checked;
                    mfaMethods.setValue('mfa_enforced', checked);
                    await dispatch(updateMfaPolicy(checked)).unwrap();
                    setNotice('Staff MFA policy updated.');
                    await load();
                  },
                },
              }}
            />
          </Form>
        </Stack>

        {(error || fetchError) && <Alert severity="error">{error || fetchError}</Alert>}
        {notice && <Alert severity="success" onClose={() => setNotice('')}>{notice}</Alert>}

        <Tabs value={tab} onChange={handleTabChange}>
          <Tab value="cases" label="Security & Fraud Cases" />
          <Tab value="temporary-permissions" label="Temporary Permissions" />
          <Tab value="delegations" label="Approval Delegations" />
          <Tab value="sessions" label="Privileged Sessions" />
          <Tab value="access-reviews" label="Access Reviews" />
        </Tabs>

        {tab === 'cases' && (
          <Stack spacing={2}>
            {canManageSecurity && <Card>
              <CardContent>
                <Typography variant="h6" sx={{ mb: 2 }}>Open Security / Fraud Case</Typography>
                <Form methods={caseMethods} onSubmit={openCase}>
                  <Stack direction={{ xs: 'column', md: 'row' }} spacing={1.5}>
                    <Field.Select name="case_type" size="small" label="Type" fullWidth={false} sx={{ minWidth: 160 }}>
                      <MenuItem value="fraud">Fraud</MenuItem>
                      <MenuItem value="account_takeover">Account Takeover</MenuItem>
                      <MenuItem value="abuse">Abuse</MenuItem>
                      <MenuItem value="payment_risk">Payment Risk</MenuItem>
                    </Field.Select>
                    <Field.Select name="severity" size="small" label="Severity" fullWidth={false} sx={{ minWidth: 130 }}>
                      <MenuItem value="low">Low</MenuItem>
                      <MenuItem value="medium">Medium</MenuItem>
                      <MenuItem value="high">High</MenuItem>
                      <MenuItem value="critical">Critical</MenuItem>
                    </Field.Select>
                    <Field.Text name="summary" size="small" label="Summary" />
                    <Button type="submit" variant="contained">Open Case</Button>
                  </Stack>
                </Form>
              </CardContent>
            </Card>}
            <Card>
              <CardContent>
                <Stack direction={{ xs: 'column', md: 'row' }} spacing={1.5} sx={{ mb: 2 }}>
                  <TextField label="Search summary or case UUID" size="small" value={caseFilters.search} onChange={(event) => updateCaseFilter('search', event.target.value)} sx={{ flex: 2 }} />
                  <TextField select label="Status" size="small" value={caseFilters.status} onChange={(event) => updateCaseFilter('status', event.target.value)} sx={{ minWidth: 150 }}>
                    {['all', 'open', 'investigating', 'resolved', 'dismissed'].map((value) => <MenuItem key={value} value={value}>{value === 'all' ? `All statuses (${Object.values(caseListing.meta?.status_counts || {}).reduce((sum, count) => sum + count, 0)})` : `${value} (${caseListing.meta?.status_counts?.[value] || 0})`}</MenuItem>)}
                  </TextField>
                  <TextField select label="Type" size="small" value={caseFilters.case_type} onChange={(event) => updateCaseFilter('case_type', event.target.value)} sx={{ minWidth: 170 }}>
                    {['all', 'fraud', 'account_takeover', 'abuse', 'payment_risk'].map((value) => <MenuItem key={value} value={value}>{value === 'all' ? 'All types' : value.replaceAll('_', ' ')}</MenuItem>)}
                  </TextField>
                  <TextField select label="Severity" size="small" value={caseFilters.severity} onChange={(event) => updateCaseFilter('severity', event.target.value)} sx={{ minWidth: 150 }}>
                    {['all', 'low', 'medium', 'high', 'critical'].map((value) => <MenuItem key={value} value={value}>{value === 'all' ? 'All severities' : value}</MenuItem>)}
                  </TextField>
                </Stack>
                <TableContainer>
                  <Table size="small">
                    <TableHead><TableRow><TableCell>Type</TableCell><TableCell>Severity</TableCell><TableCell>Summary</TableCell><TableCell>Status</TableCell><TableCell>Action</TableCell></TableRow></TableHead>
                    <TableBody>
                      {securityCases.map((c) => (
                        <TableRow key={c.id}>
                          <TableCell>{c.case_type}</TableCell>
                          <TableCell><StatusChip status={c.severity} /></TableCell>
                          <TableCell>{c.summary}</TableCell>
                          <TableCell><StatusChip status={c.status} /></TableCell>
                          <TableCell><RowActionsMenu>
                            <Stack direction="row" spacing={0.5} flexWrap="wrap" useFlexGap>
                              {canApproveSecurity && c.status === 'open' && <ActionButton action="review" onClick={() => { setCaseTransition({ id: c.id, status: 'investigating' }); setCaseTransitionNote(''); }}>Investigate</ActionButton>}
                              {canApproveSecurity && ['open', 'investigating'].includes(c.status) && <>
                                <ActionButton action="resolve" onClick={() => { setCaseTransition({ id: c.id, status: 'resolved' }); setCaseTransitionNote(''); }}>Resolve</ActionButton>
                                <ActionButton action="reject" onClick={() => { setCaseTransition({ id: c.id, status: 'dismissed' }); setCaseTransitionNote(''); }}>Dismiss</ActionButton>
                              </>}
                              <ActionButton action="history" onClick={() => showCaseHistory(c.id)}>{caseHistoryId === c.id ? 'Hide history' : 'History'}</ActionButton>
                            </Stack>
                          </RowActionsMenu></TableCell>
                        </TableRow>
                      ))}
                      {securityCases.length === 0 && <TableRow><TableCell colSpan={5} align="center">No security cases match these filters.</TableCell></TableRow>}
                    </TableBody>
                  </Table>
                </TableContainer>
                <TablePagination component="div" count={caseListing.meta?.total || 0} page={casePage} onPageChange={(_, page) => setCasePage(page)} rowsPerPage={casePerPage} onRowsPerPageChange={(event) => { setCasePerPage(Number(event.target.value)); setCasePage(0); }} rowsPerPageOptions={[10, 25, 50, 100]} />
                {caseHistoryId && <Stack spacing={1.5} sx={{ mt: 2, p: 2, border: 1, borderColor: 'divider', borderRadius: 1 }}>
                  <Typography variant="subtitle1">Investigation history</Typography>
                  {caseEvents.map((event) => <Box key={event.id} sx={{ pl: 1.5, borderLeft: 2, borderColor: 'divider' }}>
                    <Typography variant="caption" color="text.secondary">{event.created_at} · {event.actor_email || 'Former staff'} · {event.event_type}{event.from_status ? ` · ${event.from_status} → ${event.to_status}` : ''}</Typography>
                    <Typography variant="body2" sx={{ whiteSpace: 'pre-wrap', overflowWrap: 'anywhere' }}>{event.note}</Typography>
                  </Box>)}
                  {caseEvents.length === 0 && <Typography variant="body2" color="text.secondary">No investigation events are recorded.</Typography>}
                  {canManageSecurity && ['open', 'investigating'].includes(caseHistoryCase?.status) && <Stack component="form" direction={{ xs: 'column', sm: 'row' }} spacing={1} onSubmit={submitCaseNote}>
                    <TextField fullWidth multiline minRows={2} label="Add internal investigation note" value={caseNoteDraft} onChange={(event) => setCaseNoteDraft(event.target.value)} inputProps={{ minLength: 5, maxLength: 2000 }} />
                    <Button type="submit" variant="outlined" disabled={caseNoteBusy || caseNoteDraft.trim().length < 5}>{caseNoteBusy ? 'Saving…' : 'Add note'}</Button>
                  </Stack>}
                </Stack>}
              </CardContent>
            </Card>
          </Stack>
        )}

        {tab === 'temporary-permissions' && (
          <Card>
            <CardContent>
              <TableContainer>
                <Table size="small">
                  <TableHead><TableRow><TableCell>Staff</TableCell><TableCell>Permission</TableCell><TableCell>Expires</TableCell><TableCell>Status</TableCell><TableCell>Action</TableCell></TableRow></TableHead>
                  <TableBody>
                    {(data?.temporary_permissions || []).map((tp) => (
                      <TableRow key={tp.id}>
                        <TableCell>{tp.grantee_email || tp.grantee_id}</TableCell>
                        <TableCell>{tp.permission}</TableCell>
                        <TableCell>{tp.expires_at}</TableCell>
                        <TableCell><StatusChip status={tp.status} /></TableCell>
                        <TableCell><RowActionsMenu>{tp.status === 'pending_approval' && <ActionButton action="approve" onClick={async () => { await dispatch(approveTempPermission(tp.id)).unwrap(); await load(); }}>Approve</ActionButton>}</RowActionsMenu></TableCell>
                      </TableRow>
                    ))}
                    {(data?.temporary_permissions || []).length === 0 && <TableRow><TableCell colSpan={5} align="center">No temporary permissions.</TableCell></TableRow>}
                  </TableBody>
                </Table>
              </TableContainer>
            </CardContent>
          </Card>
        )}

        {tab === 'delegations' && (
          <Card>
            <CardContent>
              <TableContainer>
                <Table size="small">
                  <TableHead><TableRow><TableCell>Delegator</TableCell><TableCell>Delegate</TableCell><TableCell>Domain</TableCell><TableCell>Expires</TableCell><TableCell>Status</TableCell></TableRow></TableHead>
                  <TableBody>
                    {(data?.delegations || []).map((d) => (
                      <TableRow key={d.id}>
                        <TableCell>{d.delegator_email || d.delegator_id}</TableCell>
                        <TableCell>{d.delegate_email || d.delegate_id}</TableCell>
                        <TableCell>{d.domain}</TableCell>
                        <TableCell>{d.expires_at}</TableCell>
                        <TableCell><StatusChip status={d.status} /></TableCell>
                      </TableRow>
                    ))}
                    {(data?.delegations || []).length === 0 && <TableRow><TableCell colSpan={5} align="center">No approval delegations.</TableCell></TableRow>}
                  </TableBody>
                </Table>
              </TableContainer>
            </CardContent>
          </Card>
        )}

        {tab === 'sessions' && (
          <Card>
            <CardContent>
              <TableContainer>
                <Table size="small">
                  <TableHead><TableRow><TableCell>Staff</TableCell><TableCell>Token Name</TableCell><TableCell>Last Used</TableCell><TableCell>Action</TableCell></TableRow></TableHead>
                  <TableBody>
                    {(data?.active_staff_sessions || []).map((s) => (
                      <TableRow key={s.id}>
                        <TableCell>{s.email}</TableCell>
                        <TableCell>{s.name}</TableCell>
                        <TableCell>{s.last_used_at || s.created_at}</TableCell>
                        <TableCell><RowActionsMenu><ActionButton action="revoke" onClick={async () => { await dispatch(revokeSecuritySession(s.id)).unwrap(); await load(); }}>Revoke</ActionButton></RowActionsMenu></TableCell>
                      </TableRow>
                    ))}
                    {(data?.active_staff_sessions || []).length === 0 && <TableRow><TableCell colSpan={4} align="center">No active staff sessions.</TableCell></TableRow>}
                  </TableBody>
                </Table>
              </TableContainer>
            </CardContent>
          </Card>
        )}

        {tab === 'access-reviews' && (
          <Stack spacing={2}>
            <Card>
              <CardContent>
                <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1} justifyContent="space-between" alignItems={{ sm: 'center' }} sx={{ mb: 2 }}>
                  <Box>
                    <Typography variant="h6">Review cycles</Typography>
                    <Typography variant="body2" color="text.secondary">Assign active staff access reviews to independent security reviewers with a due date.</Typography>
                  </Box>
                  {canManageSecurity && <Button variant="contained" onClick={() => setCampaignDialogOpen(true)}>Create review cycle</Button>}
                </Stack>
                {canManageSecurity && !canReviewAccess && <TextField fullWidth size="small" label="Search active staff for cycle selection" value={reviewSearch} onChange={(event) => setReviewSearch(event.target.value)} sx={{ mb: 2 }} />}
                {reviewCampaigns.length ? <Stack spacing={1}>{reviewCampaigns.map((campaign) => (
                  <Box key={campaign.id} sx={{ display: 'flex', flexWrap: 'wrap', gap: 1, alignItems: 'center', justifyContent: 'space-between', p: 1.5, border: 1, borderColor: 'divider', borderRadius: 1 }}>
                    <Box><Typography variant="subtitle2">{campaign.name}</Typography><Typography variant="caption" color="text.secondary">Due {new Date(campaign.due_at).toLocaleString()} · Created by {campaign.creator_email || 'staff'}</Typography></Box>
                    <Stack direction="row" spacing={1} alignItems="center">
                      <StatusChip status={campaign.status === 'completed' ? 'completed' : new Date(campaign.due_at) < new Date() ? 'overdue' : 'default'} label={`${Number(campaign.completed_items) + Number(campaign.waived_items)}/${campaign.total_items} resolved${Number(campaign.waived_items) ? ` · ${campaign.waived_items} waived` : ''}`} />
                      {canManageSecurity && <ActionButton action="manage" onClick={() => manageCampaign(campaign)}>Manage assignments</ActionButton>}
                    </Stack>
                  </Box>
                ))}</Stack> : <Typography variant="body2" color="text.secondary">No review cycles have been created.</Typography>}
              </CardContent>
            </Card>
            {canReviewAccess && reviewAssignments.length > 0 && <Card>
              <CardContent>
                <Typography variant="h6" sx={{ mb: 1 }}>Reviews assigned to you</Typography>
                <Stack spacing={1}>{reviewAssignments.map((assignment) => (
                  <Box key={assignment.id} sx={{ display: 'flex', flexWrap: 'wrap', gap: 1, alignItems: 'center', justifyContent: 'space-between', p: 1.5, border: 1, borderColor: 'divider', borderRadius: 1 }}>
                    <Box><Typography variant="subtitle2">{`${assignment.first_name || ''} ${assignment.last_name || ''}`.trim() || assignment.email}</Typography><Typography variant="caption" color="text.secondary">{assignment.campaign_name} · due {new Date(assignment.due_at).toLocaleString()}</Typography></Box>
                    <ActionButton action="review" onClick={() => loadAssignedReview(assignment)}>Review access</ActionButton>
                  </Box>
                ))}</Stack>
              </CardContent>
            </Card>}
            {canReviewAccess && <Card>
              <CardContent>
                <Typography variant="h6" sx={{ mb: 1 }}>Review current staff access</Typography>
                <Typography variant="body2" color="text.secondary" sx={{ mb: 2 }}>
                  Review active roles, effective permissions, temporary grants, and approval delegations. Your own account is excluded.
                </Typography>
                {activeReviewCampaignId && <Alert severity="info">This certification will complete the assigned review cycle item.</Alert>}
                <Stack component="form" spacing={2} onSubmit={submitAccessReview}>
                  <TextField fullWidth label="Search staff by name or email" value={reviewSearch} onChange={(event) => setReviewSearch(event.target.value)} />
                  <TextField select fullWidth label="Staff account" value={selectedReviewStaffId} onChange={(event) => { setSelectedReviewStaffId(event.target.value); setReviewSubjectOverride(null); setActiveReviewCampaignId(''); }}>
                    {reviewSubjectOptions.map((subject) => <MenuItem key={subject.staff_id} value={String(subject.staff_id)}>{subject.name} · {subject.email}</MenuItem>)}
                  </TextField>
                  {selectedReviewSubject && <Card variant="outlined"><CardContent>
                    <Typography variant="subtitle2">Roles</Typography>
                    <Typography variant="body2" sx={{ mb: 1 }}>{selectedReviewSubject.roles.map((role) => role.name).join(', ') || 'No active admin roles'}</Typography>
                    <Typography variant="subtitle2">Effective permissions ({selectedReviewSubject.effective_permissions.length})</Typography>
                    <Typography variant="body2" sx={{ maxHeight: 120, overflow: 'auto', overflowWrap: 'anywhere' }}>{selectedReviewSubject.effective_permissions.join(', ') || 'None'}</Typography>
                    <Typography variant="body2" sx={{ mt: 1 }}>Temporary grants: {selectedReviewSubject.temporary_permissions.length ? selectedReviewSubject.temporary_permissions.map((grant) => `${grant.permission}${grant.department_scope ? ` (${grant.department_scope})` : ''} until ${grant.expires_at}`).join('; ') : 'None'}</Typography>
                    <Typography variant="body2">Approval delegations: {selectedReviewSubject.approval_delegations.length ? selectedReviewSubject.approval_delegations.map((delegation) => `${delegation.domain} · ${Number(delegation.delegator_id) === selectedReviewSubject.staff_id ? `delegated to #${delegation.delegate_id}` : `delegated by #${delegation.delegator_id}`} until ${delegation.expires_at}`).join('; ') : 'None'}</Typography>
                    <Typography variant="body2">MFA enrolled: {selectedReviewSubject.mfa.enrolled ? 'Yes' : 'No'} · Last verified: {selectedReviewSubject.mfa.last_verified_at || 'Never recorded'}</Typography>
                    <Typography variant="body2">Active privileged sessions: {selectedReviewSubject.privileged_sessions.length ? selectedReviewSubject.privileged_sessions.map((session) => `${session.name} · last used ${session.last_used_at || 'never'}`).join('; ') : 'None'}</Typography>
                  </CardContent></Card>}
                  {reviewDecision === 'revoke_required' && <Alert severity="warning">This flags access for correction. It does not automatically remove roles or permissions; apply the change through the staff access controls and record the follow-up separately.</Alert>}
                  <Stack direction={{ xs: 'column', md: 'row' }} spacing={1.5}>
                    <TextField select fullWidth label="Review decision" value={reviewDecision} onChange={(event) => setReviewDecision(event.target.value)}>
                      <MenuItem value="certified">Access certified</MenuItem>
                      <MenuItem value="revoke_required">Access correction required</MenuItem>
                    </TextField>
                    <TextField fullWidth multiline minRows={2} label="Review notes *" value={reviewNotes} onChange={(event) => setReviewNotes(event.target.value)} inputProps={{ minLength: 5, maxLength: 500 }} />
                    <Button type="submit" variant="contained" disabled={reviewBusy || !selectedReviewSubject || reviewNotes.trim().length < 5}>{reviewBusy ? 'Saving…' : 'Record review'}</Button>
                  </Stack>
                </Stack>
              </CardContent>
            </Card>}
            <Card>
              <CardContent>
                <TableContainer>
                  <Table size="small">
                    <TableHead><TableRow><TableCell>Staff</TableCell><TableCell>Decision</TableCell><TableCell>Access snapshot</TableCell><TableCell>Notes</TableCell><TableCell>Reviewed At</TableCell></TableRow></TableHead>
                    <TableBody>
                      {(data?.access_reviews || []).map((ar) => (
                        <TableRow key={ar.id}>
                          <TableCell>{ar.staff_email || ar.subject_staff_id}</TableCell>
                          <TableCell>
                            <Stack direction="row" spacing={0.75} alignItems="center">
                              <StatusChip status={ar.decision} label={ar.decision === 'revoke_required' ? 'Correction required' : undefined} />
                              {ar.remediation_status && ar.remediation_status !== 'none' && (
                                <StatusChip status={ar.remediation_status} variant="outlined" />
                              )}
                            </Stack>
                          </TableCell>
                          <TableCell>{ar.snapshot_role_count ?? '—'} roles · {ar.snapshot_permission_count ?? '—'} permissions<Typography variant="caption" display="block" color="text.secondary">{ar.snapshot_hash ? `SHA-256 ${ar.snapshot_hash.slice(0, 12)}…` : 'Legacy review without snapshot'}</Typography></TableCell>
                          <TableCell><RowActionsMenu>
                            {ar.notes}
                            {ar.remediation_status === 'pending_remediation' && canApprove && Number(ar.subject_staff_id) !== Number(user?.id) && (
                              <Box sx={{ mt: 0.75 }}>
                                <ActionButton
                                  action="verify"
                                  onClick={async () => {
                                    const notes = window.prompt('Verification notes for permission correction (min 5 chars):', 'Verified revoked roles/permissions');
                                    if (!notes || notes.trim().length < 5) return;
                                    try {
                                      await dispatch(verifyAccessReviewRemediation({ id: ar.id, notes: notes.trim() })).unwrap();
                                      setNotice('Access review remediation verified against updated snapshot.');
                                      await load();
                                    } catch (err) {
                                      setError(err?.response?.data?.message || err?.message || 'Failed to verify remediation.');
                                    }
                                  }}
                                >
                                  Verify Remediation
                                </ActionButton>
                              </Box>
                            )}
                          </RowActionsMenu></TableCell>
                          <TableCell>{ar.reviewed_at}</TableCell>
                        </TableRow>
                      ))}
                      {(data?.access_reviews || []).length === 0 && <TableRow><TableCell colSpan={5} align="center">No access reviews recorded.</TableCell></TableRow>}
                    </TableBody>
                  </Table>
                </TableContainer>
              </CardContent>
            </Card>
          </Stack>
        )}
        <Dialog open={Boolean(caseTransition)} onClose={() => !caseTransitionBusy && setCaseTransition(null)} fullWidth maxWidth="sm">
          <DialogTitle>{caseTransition?.status === 'investigating' ? 'Start investigation' : caseTransition?.status === 'resolved' ? 'Resolve security case' : 'Dismiss security case'}</DialogTitle>
          <Box component="form" onSubmit={submitCaseTransition}>
            <DialogContent>
              <Typography variant="body2" color="text.secondary" sx={{ mb: 2 }}>Enter the reason and investigation outcome. This is saved in the append-only case history.</Typography>
              <TextField autoFocus fullWidth multiline minRows={3} label="Reason / outcome *" value={caseTransitionNote} onChange={(event) => setCaseTransitionNote(event.target.value)} inputProps={{ minLength: 5, maxLength: 1000 }} />
            </DialogContent>
            <DialogActions>
              <Button onClick={() => setCaseTransition(null)} disabled={caseTransitionBusy}>Cancel</Button>
              <Button type="submit" variant="contained" disabled={caseTransitionBusy || caseTransitionNote.trim().length < 5}>{caseTransitionBusy ? 'Saving…' : 'Confirm'}</Button>
            </DialogActions>
          </Box>
        </Dialog>
        <Dialog open={campaignDialogOpen} onClose={() => !campaignBusy && setCampaignDialogOpen(false)} fullWidth maxWidth="md">
          <Box component="form" onSubmit={submitReviewCampaign}>
            <DialogTitle>Create staff access review cycle</DialogTitle>
            <DialogContent><Stack spacing={2} sx={{ pt: 1 }}>
              <Alert severity="info">The campaign records review assignments and completion. Reviewers cannot certify their own account; access correction is still applied through the staff access controls.</Alert>
              <TextField required label="Cycle name" value={campaignName} onChange={(event) => setCampaignName(event.target.value)} inputProps={{ maxLength: 160 }} />
              <DateTimePicker
                label="Due at"
                value={campaignDueAt && dayjs(campaignDueAt).isValid() ? dayjs(campaignDueAt) : null}
                onChange={(newValue) =>
                  setCampaignDueAt(newValue && dayjs(newValue).isValid() ? dayjs(newValue).format('YYYY-MM-DDTHH:mm') : '')
                }
                format={formatStr.split.dateTime}
                slotProps={{
                  actionBar: { actions: ['clear', 'today', 'accept'] },
                  textField: { required: true, fullWidth: true },
                }}
              />
              <TextField select required SelectProps={{ multiple: true, renderValue: (selected) => selected.map((id) => reviewSubjects.find((subject) => String(subject.staff_id) === String(id))?.name || String(id)).join(', ') }} label="Staff to review" value={campaignSubjectIds} onChange={(event) => setCampaignSubjectIds(event.target.value)} helperText="Choose from active staff. Use the search field above to narrow the options; selected staff remain selected as you search.">
                {visibleReviewSubjects.map((subject) => <MenuItem key={subject.staff_id} value={String(subject.staff_id)}><Checkbox checked={campaignSubjectIds.includes(String(subject.staff_id))} /><ListItemText primary={subject.name} secondary={subject.email} /></MenuItem>)}
              </TextField>
              <TextField select required SelectProps={{ multiple: true, renderValue: (selected) => selected.map((id) => reviewerOptions.find((subject) => String(subject.staff_id) === String(id))?.name || String(id)).join(', ') }} label="Independent reviewers" value={campaignReviewerIds} onChange={(event) => setCampaignReviewerIds(event.target.value)} helperText="Only staff with access-review approval permission can be selected.">
                {visibleReviewerOptions.map((subject) => <MenuItem key={subject.staff_id} value={String(subject.staff_id)}><Checkbox checked={campaignReviewerIds.includes(String(subject.staff_id))} /><ListItemText primary={subject.name} secondary={subject.email} /></MenuItem>)}
              </TextField>
            </Stack></DialogContent>
            <DialogActions><Button onClick={() => setCampaignDialogOpen(false)} disabled={campaignBusy}>Cancel</Button><Button type="submit" variant="contained" disabled={campaignBusy || !campaignName.trim() || !campaignDueAt || !campaignSubjectIds.length || !campaignReviewerIds.length}>{campaignBusy ? 'Creating…' : 'Create cycle'}</Button></DialogActions>
          </Box>
        </Dialog>
        <Dialog open={Boolean(managedCampaign)} onClose={() => !campaignItemBusyId && setManagedCampaign(null)} fullWidth maxWidth="lg">
          <DialogTitle>Manage review assignments{managedCampaign ? ` · ${managedCampaign.name}` : ''}</DialogTitle>
          <DialogContent><Stack spacing={2} sx={{ pt: 1 }}>
            <Alert severity="info">Reassignment and waiver require a reason and are recorded in the immutable campaign event history. Waived items are excluded from outstanding work.</Alert>
            {managedCampaignItems.map((item) => {
              const draft = campaignItemDrafts[item.id] || {};
              const subjectName = `${item.subject_first_name || ''} ${item.subject_last_name || ''}`.trim() || item.subject_email;
              const reviewerName = `${item.reviewer_first_name || ''} ${item.reviewer_last_name || ''}`.trim() || item.reviewer_email;
              return <Card variant="outlined" key={item.id}><CardContent><Stack spacing={1.5}>
                <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1} justifyContent="space-between">
                  <Box><Typography variant="subtitle2">{subjectName}</Typography><Typography variant="caption" color="text.secondary">{item.subject_email} · Current reviewer: {reviewerName} · {item.status}</Typography></Box>
                  {item.status === 'pending' && <StatusChip status="pending" />}
                </Stack>
                {item.status === 'pending' && <>
                  <TextField select size="small" label="Reassign to reviewer" value={draft.reviewerId || ''} onChange={(event) => updateCampaignItemDraft(item.id, 'reviewerId', event.target.value)}>
                    {reviewerOptions.filter((reviewer) => String(reviewer.staff_id) !== String(item.subject_staff_id)).map((reviewer) => <MenuItem key={reviewer.staff_id} value={String(reviewer.staff_id)}>{reviewer.name} · {reviewer.email}</MenuItem>)}
                  </TextField>
                  <TextField size="small" label="Reason for reassignment or waiver" value={draft.reason || ''} onChange={(event) => updateCampaignItemDraft(item.id, 'reason', event.target.value)} inputProps={{ maxLength: 500 }} />
                  <Stack direction="row" spacing={1} justifyContent="flex-end">
                    <Button color="warning" onClick={() => resolveCampaignItem(item, 'waive')} disabled={Boolean(campaignItemBusyId) || (draft.reason || '').trim().length < 5}>Request Waiver</Button>
                    <Button variant="contained" onClick={() => resolveCampaignItem(item, 'reassign')} disabled={Boolean(campaignItemBusyId) || !draft.reviewerId || String(draft.reviewerId) === String(item.reviewer_staff_id) || (draft.reason || '').trim().length < 5}>Reassign</Button>
                  </Stack>
                </>}
                {item.status === 'pending_waiver' && canApprove && Number(item.waiver_requested_by) !== Number(user?.id) && Number(item.subject_staff_id) !== Number(user?.id) && (
                  <Stack direction="row" spacing={0.5} justifyContent="flex-end">
                    <ActionButton
                      action="approve"
                      onClick={async () => {
                        try {
                          await dispatch(approveAccessReviewCampaignItemWaiver({ campaignId: managedCampaign.id, itemId: item.id, payload: { decision: 'approve', reason: draft.reason || 'Independent waiver approved' } })).unwrap();
                          setNotice('Access review waiver approved.');
                          await openCampaignManager(managedCampaign);
                          await load();
                        } catch (err) {
                          setError(err?.response?.data?.message || err?.message || 'Failed to approve waiver.');
                        }
                      }}
                    >
                      Approve Waiver
                    </ActionButton>
                    <ActionButton
                      action="reject"
                      onClick={async () => {
                        try {
                          await dispatch(approveAccessReviewCampaignItemWaiver({ campaignId: managedCampaign.id, itemId: item.id, payload: { decision: 'reject', reason: draft.reason || 'Waiver rejected' } })).unwrap();
                          setNotice('Access review waiver rejected.');
                          await openCampaignManager(managedCampaign);
                          await load();
                        } catch (err) {
                          setError(err?.response?.data?.message || err?.message || 'Failed to reject waiver.');
                        }
                      }}
                    >
                      Reject Waiver
                    </ActionButton>
                  </Stack>
                )}
              </Stack></CardContent></Card>;
            })}
            <Typography variant="subtitle1">Assignment history</Typography>
            {managedCampaignEvents.length ? managedCampaignEvents.map((event) => <Typography variant="body2" color="text.secondary" key={event.id}>
              {new Date(event.created_at).toLocaleString()} · {event.event_type} · {event.from_reviewer_email || '—'} → {event.to_reviewer_email || '—'} · by {event.actor_email}: {event.reason}
            </Typography>) : <Typography variant="body2" color="text.secondary">No history available.</Typography>}
          </Stack></DialogContent>
          <DialogActions><Button onClick={() => setManagedCampaign(null)} disabled={Boolean(campaignItemBusyId)}>Close</Button></DialogActions>
        </Dialog>
      </Stack>
    </DashboardContent>
  );
}
