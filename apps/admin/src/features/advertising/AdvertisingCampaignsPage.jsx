'use client';

import { z as zod } from 'zod';
import { useCallback, useEffect, useMemo, useState } from 'react';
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
import { useAppDispatch, useAppSelector } from 'src/store/hooks';
import {
  approveAdRevision,
  createAdRevision,
  fetchAdCampaigns,
  fetchAdRevisions,
  fetchAdTargets,
  pauseAdCampaign,
  rejectAdRevision,
  selectMarketing,
  submitAdRevision,
  updateAdRevision,
} from 'src/store/slices/marketingSlice';
import { SectionAnalyticsSummary } from 'src/features/analytics/components/SectionAnalyticsSummary';
import { RowActionsMenu } from 'src/components/row-actions-menu';

const emptyForm = {
  name: '', type: 'pre-roll', url: '', duration: '', target_type: 'movie', target_selection: [],
  enable_skip: false, skip_after: '', frequency: '', status: true, start_date: '', end_date: '', reason: '',
};
const CampaignDraftSchema = zod.object({
  name: zod.string().trim().min(1, 'Campaign name is required.').max(255),
  type: zod.string().min(1),
  url: zod.string().trim().min(1, 'VAST tag URL is required.').max(2048),
  target_type: zod.string().min(1),
  target_selection: zod.array(zod.string()).min(1, 'Select at least one target catalog item.'),
  duration: zod.string().optional().default(''),
  start_date: zod.string().optional().default(''),
  end_date: zod.string().optional().default(''),
  enable_skip: zod.boolean().default(false),
  skip_after: zod.string().optional().default(''),
  frequency: zod.union([zod.string(), zod.number()]).optional().default(''),
  status: zod.boolean().default(true),
  reason: zod.string().trim().min(1, 'Change reason is required.').max(1000),
}).superRefine((data, ctx) => {
  if (data.enable_skip && !String(data.skip_after || '').trim()) {
    ctx.addIssue({
      code: zod.ZodIssueCode.custom,
      path: ['skip_after'],
      message: 'Skip after is required when skip is enabled.',
    });
  }
});
const ReviewSchema = zod.object({
  note: zod.string().max(1000).optional().default(''),
});
const PauseSchema = zod.object({
  reason: zod.string().trim().min(1, 'Reason for pause is required.').max(1000),
});
const targetTypes = [
  { value: 'movie', label: 'Movie' }, { value: 'video', label: 'Video' }, { value: 'tvshow', label: 'Episode' },
];
const placements = [
  { value: 'pre-roll', label: 'Pre-roll' }, { value: 'mid-roll', label: 'Mid-roll' }, { value: 'post-roll', label: 'Post-roll' },
];
const errorMessage = (error) => error.response?.data?.message || 'The advertising operation could not be completed.';
const timeLabel = (value) => value ? new Date(`${value.replace(' ', 'T').replace(/Z$/, '')}Z`).toLocaleString() : '—';

export function AdvertisingCampaignsPage() {
  const dispatch = useAppDispatch();
  const { user } = useAuthContext();
  const { adCampaigns: campaignsState, adRevisions: revisionsState } = useAppSelector(selectMarketing);
  const canView = hasPermission(user, PERMISSIONS.ADVERTISING_CAMPAIGNS_VIEW);
  const canManage = hasPermission(user, PERMISSIONS.ADVERTISING_CAMPAIGNS_MANAGE);
  const canApprove = hasPermission(user, PERMISSIONS.ADVERTISING_CAMPAIGNS_APPROVE);
  const campaigns = campaignsState.data?.data || [];
  const campaignTotal = campaignsState.data?.total || 0;
  const revisions = revisionsState.data?.data || [];
  const revisionTotal = revisionsState.data?.total || 0;
  const [targetOptions, setTargetOptions] = useState([]);
  const [campaignPage, setCampaignPage] = useState(0);
  const [revisionPage, setRevisionPage] = useState(0);
  const [appliedSearch, setAppliedSearch] = useState('');
  const [targetSearch, setTargetSearch] = useState('');
  const [localError, setLocalError] = useState('');
  const [notice, setNotice] = useState('');
  const [editorOpen, setEditorOpen] = useState(false);
  const [campaignPublicId, setCampaignPublicId] = useState(null);
  const [revisionId, setRevisionId] = useState(null);
  const [review, setReview] = useState(null);
  const [pause, setPause] = useState(null);
  const loading = campaignsState.loading || revisionsState.loading;
  const error = localError || campaignsState.error || revisionsState.error;

  const searchMethods = useForm({ defaultValues: { search: '' } });
  const editorMethods = useForm({ resolver: zodResolver(CampaignDraftSchema), defaultValues: emptyForm });
  const reviewMethods = useForm({ resolver: zodResolver(ReviewSchema), defaultValues: { note: '' } });
  const pauseMethods = useForm({ resolver: zodResolver(PauseSchema), defaultValues: { reason: '' } });

  const watchedTargetType = editorMethods.watch('target_type');
  const watchedTargetSelection = editorMethods.watch('target_selection');
  const watchedEnableSkip = editorMethods.watch('enable_skip');

  const load = useCallback(async () => {
    if (!canView) return;
    setLocalError('');
    await Promise.all([
      dispatch(fetchAdCampaigns({ page: campaignPage + 1, per_page: 10, search: appliedSearch || undefined })),
      dispatch(fetchAdRevisions({ page: revisionPage + 1, per_page: 10 })),
    ]);
  }, [appliedSearch, canView, campaignPage, dispatch, revisionPage]);

  useEffect(() => { load(); }, [load]);
  useEffect(() => {
    if (!canManage || !watchedTargetType) return undefined;
    let active = true;
    dispatch(fetchAdTargets({ type: watchedTargetType, search: targetSearch || undefined, per_page: 50 }))
      .unwrap()
      .then((result) => { if (active) setTargetOptions(result.data || []); })
      .catch((cause) => { if (active) setLocalError(typeof cause === 'string' ? cause : errorMessage(cause)); });
    return () => { active = false; };
  }, [canManage, dispatch, watchedTargetType, targetSearch]);

  const openCreate = () => {
    setCampaignPublicId(null); setRevisionId(null); editorMethods.reset(emptyForm); setEditorOpen(true); setLocalError('');
  };
  const openCampaign = (campaign) => {
    setCampaignPublicId(campaign.public_id); setRevisionId(null);
    editorMethods.reset({
      ...emptyForm,
      ...campaign,
      duration: campaign.duration || '',
      start_date: campaign.start_date || '',
      end_date: campaign.end_date || '',
      skip_after: campaign.skip_after || '',
      frequency: campaign.frequency ?? '',
      enable_skip: Boolean(campaign.enable_skip),
      status: Boolean(campaign.status),
      target_selection: (campaign.target_selection || []).map(String),
      reason: '',
    });
    setEditorOpen(true); setLocalError('');
  };
  const openRevision = (revision) => {
    setCampaignPublicId(revision.campaign_public_id); setRevisionId(revision.id);
    editorMethods.reset({
      ...emptyForm,
      ...revision.snapshot,
      duration: revision.snapshot.duration || '',
      start_date: revision.snapshot.start_date || '',
      end_date: revision.snapshot.end_date || '',
      skip_after: revision.snapshot.skip_after || '',
      frequency: revision.snapshot.frequency ?? '',
      enable_skip: Boolean(revision.snapshot.enable_skip),
      status: Boolean(revision.snapshot.status),
      target_selection: (revision.snapshot.target_selection || []).map(String),
      reason: '',
    });
    setEditorOpen(true); setLocalError('');
  };

  const saveDraft = editorMethods.handleSubmit(async (data) => {
    setLocalError(''); setNotice('');
    const payload = { ...data, reason: data.reason.trim(), target_selection: (data.target_selection || []).map(String) };
    try {
      if (revisionId) await dispatch(updateAdRevision({ id: revisionId, payload })).unwrap();
      else await dispatch(createAdRevision({ ...payload, campaign_public_id: campaignPublicId || undefined })).unwrap();
      setEditorOpen(false); setNotice('Campaign draft saved. Submit it for independent approval before it changes delivery.'); await load();
    } catch (cause) { setLocalError(typeof cause === 'string' ? cause : errorMessage(cause)); }
  });
  const submitRevision = async (revision) => {
    try { await dispatch(submitAdRevision(revision.id)).unwrap(); setNotice('Campaign revision submitted for review.'); await load(); }
    catch (cause) { setLocalError(typeof cause === 'string' ? cause : errorMessage(cause)); }
  };
  const decide = reviewMethods.handleSubmit(async (data) => {
    if (!review) return;
    const trimmedNote = (data.note || '').trim();
    if (review.decision === 'reject' && !trimmedNote) {
      reviewMethods.setError('note', { message: 'Reviewer feedback is required when rejecting.' });
      return;
    }
    try {
      if (review.decision === 'approve') await dispatch(approveAdRevision({ id: review.id, payload: { review_note: trimmedNote || undefined } })).unwrap();
      else await dispatch(rejectAdRevision({ id: review.id, payload: { review_note: trimmedNote } })).unwrap();
      setReview(null); reviewMethods.reset({ note: '' }); setNotice(review.decision === 'approve' ? 'Campaign change approved and published.' : 'Campaign revision rejected with feedback.'); await load();
    } catch (cause) { setLocalError(typeof cause === 'string' ? cause : errorMessage(cause)); }
  });
  const pauseCampaign = pauseMethods.handleSubmit(async (data) => {
    if (!pause) return;
    try { await dispatch(pauseAdCampaign({ publicId: pause.public_id, payload: { reason: data.reason.trim() } })).unwrap(); setPause(null); pauseMethods.reset({ reason: '' }); setNotice('Campaign paused immediately and recorded in the audit log.'); await load(); }
    catch (cause) { setLocalError(typeof cause === 'string' ? cause : errorMessage(cause)); }
  });
  const handleSearch = searchMethods.handleSubmit((data) => {
    setCampaignPage(0); setAppliedSearch((data.search || '').trim());
  });

  const selectedTargets = useMemo(() => {
    const selected = (watchedTargetSelection || []).map(String);
    const known = new Set(targetOptions.map((target) => String(target.id)));
    return [...targetOptions.filter((target) => selected.includes(String(target.id))), ...selected.filter((id) => !known.has(id)).map((id) => ({ id, name: `Catalog item ${id}` }))];
  }, [watchedTargetSelection, targetOptions]);

  return (
    <DashboardContent>
      <RbacPageHeader title="Advertising operations" description="Manage player-supported VAST campaigns with reviewed changes and auditable emergency pauses." />
      <Stack spacing={2}>
        <SectionAnalyticsSummary domain="advertising" />
        {error && <Alert severity="error">{error}</Alert>}{notice && <Alert severity="success">{notice}</Alert>}
        {!canView ? <Alert severity="warning">You do not have permission to view advertising campaigns.</Alert> : <>
          <Card sx={{ p: 2.5 }}>
            <Stack direction={{ xs: 'column', sm: 'row' }} justifyContent="space-between" spacing={2} sx={{ mb: 2 }}>
              <div><Typography variant="h6">VAST campaigns</Typography><Typography variant="body2" color="text.secondary">Delivery supports pre-roll, mid-roll and post-roll targeting for movies, videos and episodes.</Typography></div>
              <Form methods={searchMethods} onSubmit={handleSearch}>
                <Stack direction="row" spacing={1}>
                  <Field.Text name="search" size="small" label="Search campaigns" fullWidth={false} />
                  <Button type="submit" variant="outlined">Search</Button>
                  {canManage && <Button variant="contained" onClick={openCreate}>Create campaign</Button>}
                </Stack>
              </Form>
            </Stack>
            {!loading && campaigns.length === 0 ? (
              <Alert severity="info">No campaigns match this search.</Alert>
            ) : (
              <TableContainer>
                <Table size="small">
                  <TableHead>
                    <TableRow>
                      <TableCell>Campaign</TableCell>
                      <TableCell>Placement</TableCell>
                      <TableCell>Target</TableCell>
                      <TableCell>Schedule</TableCell>
                      <TableCell>Status</TableCell>
                      <TableCell align="right">Actions</TableCell>
                    </TableRow>
                  </TableHead>
                  <TableBody>
                    {loading ? (
                      <TableSkeletonRows columns={6} rows={5} hasAction statusCol={4} />
                    ) : (
                      campaigns.map((campaign) => (
                        <TableRow key={campaign.public_id}>
                          <TableCell>
                            <Typography variant="body2" fontWeight={600}>{campaign.name}</Typography>
                            <Typography variant="caption" color="text.secondary">{campaign.target_selection.length} selected catalog items</Typography>
                          </TableCell>
                          <TableCell>{campaign.type}</TableCell>
                          <TableCell>{campaign.target_type}</TableCell>
                          <TableCell>{campaign.start_date || 'Open'} – {campaign.end_date || 'Open'}</TableCell>
                          <TableCell><StatusChip status={campaign.status ? 'active' : 'paused'} /></TableCell>
                          <TableCell align="right"><RowActionsMenu>
                            {canManage && (
                              <Stack direction="row" spacing={0.5} justifyContent="flex-end">
                                <ActionButton action="edit" onClick={() => openCampaign(campaign)}>Propose edit</ActionButton>
                                {campaign.status && (
                                  <ActionButton action="pause" onClick={() => { setPause({ public_id: campaign.public_id, name: campaign.name }); pauseMethods.reset({ reason: '' }); }}>Pause</ActionButton>
                                )}
                              </Stack>
                            )}
                          </RowActionsMenu></TableCell>
                        </TableRow>
                      ))
                    )}
                  </TableBody>
                </Table>
              </TableContainer>
            )}
            <TablePagination component="div" count={campaignTotal} page={campaignPage} onPageChange={(_, value) => setCampaignPage(value)} rowsPerPage={10} rowsPerPageOptions={[10]} />
          </Card>
          <Card sx={{ p: 2.5 }}>
            <Typography variant="h6" sx={{ mb: 2 }}>Campaign change review</Typography>
            {!loading && revisions.length === 0 ? (
              <Alert severity="info">No campaign revisions are waiting in the review history.</Alert>
            ) : (
              <TableContainer>
                <Table size="small">
                  <TableHead>
                    <TableRow>
                      <TableCell>Campaign</TableCell>
                      <TableCell>Change</TableCell>
                      <TableCell>Status</TableCell>
                      <TableCell>Submitted</TableCell>
                      <TableCell>Reason / review note</TableCell>
                      <TableCell align="right">Actions</TableCell>
                    </TableRow>
                  </TableHead>
                  <TableBody>
                    {loading ? (
                      <TableSkeletonRows columns={6} rows={5} hasAction statusCol={2} />
                    ) : (
                      revisions.map((revision) => (
                        <TableRow key={revision.id}>
                          <TableCell>{revision.snapshot.name}</TableCell>
                          <TableCell>{revision.operation}</TableCell>
                          <TableCell><StatusChip status={revision.status} /></TableCell>
                          <TableCell>{timeLabel(revision.submitted_at)}</TableCell>
                          <TableCell>{revision.review_note || revision.change_reason}</TableCell>
                          <TableCell align="right"><RowActionsMenu>
                            <Stack direction="row" spacing={0.5} justifyContent="flex-end">
                              {canManage && ['draft', 'rejected'].includes(revision.status) && (
                                <>
                                  <ActionButton action="edit" onClick={() => openRevision(revision)}>Edit</ActionButton>
                                  <ActionButton action="submit" onClick={() => submitRevision(revision)}>Submit</ActionButton>
                                </>
                              )}
                              {canApprove && revision.status === 'pending_approval' && (
                                <>
                                  <ActionButton action="reject" onClick={() => { setReview({ id: revision.id, decision: 'reject' }); reviewMethods.reset({ note: '' }); }}>Reject</ActionButton>
                                  <ActionButton action="approve" onClick={() => { setReview({ id: revision.id, decision: 'approve' }); reviewMethods.reset({ note: '' }); }}>Approve</ActionButton>
                                </>
                              )}
                            </Stack>
                          </RowActionsMenu></TableCell>
                        </TableRow>
                      ))
                    )}
                  </TableBody>
                </Table>
              </TableContainer>
            )}
            <TablePagination component="div" count={revisionTotal} page={revisionPage} onPageChange={(_, value) => setRevisionPage(value)} rowsPerPage={10} rowsPerPageOptions={[10]} />
          </Card>
        </>}
      </Stack>

      <Dialog open={editorOpen} onClose={() => setEditorOpen(false)} fullWidth maxWidth="md"><Form methods={editorMethods} onSubmit={saveDraft}><DialogTitle>{revisionId ? 'Edit campaign draft' : campaignPublicId ? 'Propose campaign change' : 'Create VAST campaign'}</DialogTitle><DialogContent><Stack spacing={2} sx={{ pt: 1 }}>
        <Alert severity="info">Changes stay in draft until an independent reviewer approves them. Emergency pause takes effect immediately and is audited.</Alert>
        <Field.Text name="name" label="Campaign name *" inputProps={{ maxLength: 255 }} />
        <Field.Select name="type" label="Placement *">{placements.map((item) => <MenuItem key={item.value} value={item.value}>{item.label}</MenuItem>)}</Field.Select>
        <Field.Text name="url" label="VAST tag URL *" type="url" inputProps={{ maxLength: 2048 }} />
        <Stack direction={{ xs: 'column', sm: 'row' }} spacing={2}>
          <Field.Select name="target_type" label="Target type *" onChange={(event) => { editorMethods.setValue('target_type', event.target.value); editorMethods.setValue('target_selection', []); }}>{targetTypes.map((item) => <MenuItem key={item.value} value={item.value}>{item.label}</MenuItem>)}</Field.Select>
          <Field.Autocomplete name="target_selection" multiple fullWidth options={targetOptions} value={selectedTargets} label="Target catalog items" placeholder="Search title" getOptionLabel={(option) => option.name || `Catalog item ${option.id}`} isOptionEqualToValue={(option, value) => String(option.id) === String(value.id)} onInputChange={(_, value) => setTargetSearch(value)} onChange={(_, values) => editorMethods.setValue('target_selection', values.map((value) => String(value.id)), { shouldValidate: true })} />
        </Stack>
        <Stack direction={{ xs: 'column', sm: 'row' }} spacing={2}>
          <Field.Text name="duration" label="Duration (mm:ss)" placeholder="00:30" />
          <Field.DatePicker name="start_date" label="Starts on" valueFormat="YYYY-MM-DD" />
          <Field.DatePicker name="end_date" label="Ends on" valueFormat="YYYY-MM-DD" />
        </Stack>
        <Stack direction={{ xs: 'column', sm: 'row' }} spacing={2}>
          <Field.Switch name="enable_skip" label="Allow skip" />
          {watchedEnableSkip && <Field.Text name="skip_after" label="Skip after (mm:ss) *" placeholder="00:05" />}
          <Field.Switch name="status" label="Active after approval" />
        </Stack>
        <Field.Text name="reason" multiline minRows={2} label="Change reason *" inputProps={{ maxLength: 1000 }} />
      </Stack></DialogContent><DialogActions><Button onClick={() => setEditorOpen(false)}>Cancel</Button><Button type="submit" variant="contained">Save draft</Button></DialogActions></Form></Dialog>
      <Dialog open={Boolean(review)} onClose={() => setReview(null)} fullWidth maxWidth="sm"><Form methods={reviewMethods} onSubmit={decide}><DialogTitle>{review?.decision === 'approve' ? 'Approve and publish campaign' : 'Reject campaign change'}</DialogTitle><DialogContent><Field.Text name="note" multiline minRows={2} sx={{ mt: 1 }} label={review?.decision === 'reject' ? 'Required reviewer feedback *' : 'Reviewer note (optional)'} inputProps={{ maxLength: 1000 }} /></DialogContent><DialogActions><Button onClick={() => setReview(null)}>Cancel</Button><Button type="submit" variant="contained">Confirm</Button></DialogActions></Form></Dialog>
      <Dialog open={Boolean(pause)} onClose={() => setPause(null)} fullWidth maxWidth="sm"><Form methods={pauseMethods} onSubmit={pauseCampaign}><DialogTitle>Pause {pause?.name}</DialogTitle><DialogContent><Alert severity="warning" sx={{ mb: 2 }}>Pausing stops this VAST campaign from being returned to the player.</Alert><Field.Text name="reason" multiline minRows={2} label="Reason for pause *" inputProps={{ maxLength: 1000 }} /></DialogContent><DialogActions><Button onClick={() => setPause(null)}>Cancel</Button><Button type="submit" color="error" variant="contained">Pause campaign</Button></DialogActions></Form></Dialog>
    </DashboardContent>
  );
}
