'use client';

import { z as zod } from 'zod';
import { useCallback, useEffect, useMemo, useState } from 'react';
import { useForm } from 'react-hook-form';
import { zodResolver } from '@hookform/resolvers/zod';
import { useUrlTabs } from 'src/hooks/use-url-tabs';
import Alert from '@mui/material/Alert';
import Box from '@mui/material/Box';
import Button from '@mui/material/Button';
import Card from '@mui/material/Card';
import Dialog from '@mui/material/Dialog';
import DialogActions from '@mui/material/DialogActions';
import DialogContent from '@mui/material/DialogContent';
import DialogTitle from '@mui/material/DialogTitle';
import MenuItem from '@mui/material/MenuItem';
import Stack from '@mui/material/Stack';
import Tab from '@mui/material/Tab';
import Tabs from '@mui/material/Tabs';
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
import { useAppDispatch, useAppSelector } from 'src/store/hooks';
import { fetchContentReviewQueue } from 'src/store/slices/rbacSlice';
import { catalogApi } from 'src/features/catalog/catalog.api';
import { videoCatalogApi } from 'src/features/videos/videoCatalog.api';
import { PERMISSIONS, hasPermission } from '../permissions';
import { rbacApi } from '../api/rbac.api';
import { RbacPageHeader } from './RbacPageHeader';

const RevisionSchema = zod.object({
  revision_type: zod.string().min(1),
  revision_item: zod.any().nullable(),
  name: zod.string().optional().default(''),
  name_bn: zod.string().optional().default(''),
  clear_name_bn: zod.boolean().default(false),
  description: zod.string().optional().default(''),
  clear_description: zod.boolean().default(false),
  description_bn: zod.string().optional().default(''),
  clear_description_bn: zod.boolean().default(false),
  poster_url: zod.string().optional().default(''),
  clear_poster_url: zod.boolean().default(false),
  release_date: zod.string().optional().default(''),
  clear_release_date: zod.boolean().default(false),
  reason: zod.string().trim().min(8, 'Change reason must be at least 8 characters.').max(1000),
});

const RejectSchema = zod.object({
  note: zod.string().trim().min(1, 'Reason is required.').max(1000),
});

const EMPTY_REVISION = {
  revision_type: 'entertainment',
  revision_item: null,
  name: '',
  name_bn: '',
  clear_name_bn: false,
  description: '',
  clear_description: false,
  description_bn: '',
  clear_description_bn: false,
  poster_url: '',
  clear_poster_url: false,
  release_date: '',
  clear_release_date: false,
  reason: '',
};

export function ContentReviewPage() {
  const { user } = useAuthContext();
  const dispatch = useAppDispatch();
  const {
    data: queueResponse,
    loading: queueLoading,
    error: queueError,
  } = useAppSelector((state) => state.rbac.contentReviewQueue);
  const rows = queueResponse?.data || [];
  const [contentType, setContentType] = useState('entertainment');
  const [submitSearch, setSubmitSearch] = useState('');
  const [submitOptions, setSubmitOptions] = useState([]);
  const [searchingCatalogItems, setSearchingCatalogItems] = useState(false);
  const [revisionType, setRevisionType] = useState('entertainment');
  const [revisionSearch, setRevisionSearch] = useState('');
  const [revisionOptions, setRevisionOptions] = useState([]);
  const [searchingPublishedContent, setSearchingPublishedContent] = useState(false);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const [message, setMessage] = useState('');
  const [rejectTarget, setRejectTarget] = useState(null);
  const [assessmentTarget, setAssessmentTarget] = useState(null);
  const [assessmentCriteria, setAssessmentCriteria] = useState([]);
  const [assessmentHash, setAssessmentHash] = useState('');
  const [readinessTarget, setReadinessTarget] = useState(null);
  const [readinessReport, setReadinessReport] = useState(null);
  const [readinessById, setReadinessById] = useState({});
  const [readinessLoading, setReadinessLoading] = useState(false);

  const submitMethods = useForm({ defaultValues: { content_type: 'entertainment', content_item: null } });
  const revisionMethods = useForm({ resolver: zodResolver(RevisionSchema), defaultValues: EMPTY_REVISION });
  const catalogFilterMethods = useForm({ defaultValues: { content_type: 'entertainment' } });
  const rejectMethods = useForm({ resolver: zodResolver(RejectSchema), defaultValues: { note: '' } });
  const assessmentMethods = useForm({ defaultValues: { notes: '', answers: {} } });

  const watchedSubmitContentItem = submitMethods.watch('content_item');
  const watchedRejectNote = rejectMethods.watch('note');
  const watchedAssessmentAnswers = assessmentMethods.watch('answers') || {};
  const canSubmit = hasPermission(user, PERMISSIONS.CONTENT_SUBMIT);
  const canUpdate = hasPermission(user, PERMISSIONS.CONTENT_UPDATE);
  const canReview = hasPermission(user, PERMISSIONS.CONTENT_REVIEW);
  const canAssess = hasPermission(user, PERMISSIONS.CONTENT_SUITABILITY_REVIEW);
  const canApprove = hasPermission(user, PERMISSIONS.CONTENT_APPROVE) && canAssess;
  const canReject = hasPermission(user, PERMISSIONS.CONTENT_REJECT);
  const canPublish = hasPermission(user, PERMISSIONS.CONTENT_PUBLISH);
  const canViewApproved = canPublish || canReject;
  const visibleStatuses = useMemo(
    () => [...(canReview ? ['in_review'] : []), ...(canViewApproved ? ['approved'] : [])],
    [canReview, canViewApproved],
  );
  const { value: activeStatus, setValue: setStatus } = useUrlTabs('/dashboard/content/review', visibleStatuses, canReview ? 'in_review' : 'approved');

  const load = useCallback(() => {
    if (!(activeStatus === 'approved' ? canViewApproved : canReview)) {
      return Promise.resolve(null);
    }
    return dispatch(fetchContentReviewQueue({ status: activeStatus, content_type: contentType, per_page: 50 }));
  }, [activeStatus, canReview, canViewApproved, contentType, dispatch]);

  useEffect(() => {
    load();
  }, [load]);

  useEffect(() => {
    if (!canSubmit) return undefined;

    let active = true;
    const query = submitSearch.trim();
    const timeout = setTimeout(() => {
      setSearchingCatalogItems(true);
      const params = { per_page: 25, ...(query ? { search: query } : {}) };
      const req =
        contentType === 'video'
          ? videoCatalogApi.list(params)
          : contentType === 'episode'
            ? catalogApi.listEpisodes(params)
            : catalogApi.listEntertainments(params);

      req
        .then((response) => {
          if (!active) return;
          const items = response?.data || [];
          setSubmitOptions(
            items.map((item) => ({
              id: item.id,
              name: item.name || item.title || `Item #${String(item.id).slice(0, 8)}`,
              name_bn: item.name_bn || item.title_bn || '',
              subtype: item.type || (contentType === 'video' ? 'video' : contentType === 'episode' ? 'episode' : 'movie'),
              status: item.review_status || (item.status ? 'published' : 'draft'),
            }))
          );
        })
        .catch(() => {
          if (active) setSubmitOptions([]);
        })
        .finally(() => {
          if (active) setSearchingCatalogItems(false);
        });
    }, query ? 250 : 0);

    return () => {
      active = false;
      clearTimeout(timeout);
    };
  }, [canSubmit, contentType, submitSearch]);

  useEffect(() => {
    const query = revisionSearch.trim();
    if (query.length < 2) {
      setRevisionOptions([]);
      setSearchingPublishedContent(false);
      return undefined;
    }

    let active = true;
    const timeout = setTimeout(() => {
      setSearchingPublishedContent(true);
      rbacApi.searchPublishedContent({ content_type: revisionType, search: query })
        .then((response) => { if (active) setRevisionOptions(response.data || []); })
        .catch((searchError) => { if (active) setError(searchError.response?.data?.message || 'Published titles could not be searched.'); })
        .finally(() => { if (active) setSearchingPublishedContent(false); });
    }, 250);

    return () => {
      active = false;
      clearTimeout(timeout);
    };
  }, [revisionSearch, revisionType]);

  const run = async (operation, successMessage) => {
    setBusy(true);
    setError('');
    setMessage('');
    try {
      await operation();
      setMessage(successMessage);
      await load();
    } catch (actionError) {
      setError(actionError.response?.data?.message || 'The workflow action could not be completed.');
    } finally {
      setBusy(false);
    }
  };

  const openAssessment = async (row) => {
    setError('');
    setAssessmentTarget(row);
    setAssessmentCriteria([]);
    setAssessmentHash('');
    assessmentMethods.reset({ notes: '', answers: {} });
    try {
      const response = await rbacApi.getContentSuitabilityAssessment(row.id);
      const payload = response.data;
      setAssessmentCriteria(payload.criteria || []);
      setAssessmentHash(payload.criteria_hash || '');
      assessmentMethods.reset({
        notes: payload.assessment?.notes || '',
        answers: Object.fromEntries((payload.criteria || []).map((criterion) => {
          const saved = payload.assessment?.answers?.find((answer) => answer.criterion_id === criterion.id);
          return [criterion.id, { level: saved?.level || '', notes: saved?.notes || '' }];
        })),
      });
    } catch (loadError) {
      setAssessmentTarget(null);
      setError(loadError.response?.data?.message || 'The suitability checklist could not be loaded.');
    }
  };

  const saveAssessment = assessmentMethods.handleSubmit(async (formData) => {
    if (!assessmentTarget) return;
    const target = assessmentTarget;
    await run(async () => {
      await rbacApi.saveContentSuitabilityAssessment(target.id, {
        criteria_hash: assessmentHash,
        notes: formData.notes,
        answers: assessmentCriteria.map((criterion) => ({ criterion_id: criterion.id, ...(formData.answers?.[criterion.id] || { level: '', notes: '' }) })),
      });
      setAssessmentTarget(null);
    }, 'Editorial suitability assessment saved.');
  });

  const submitForReview = submitMethods.handleSubmit(async (formData) => {
    const id = String(formData.content_item?.id || '').trim();
    if (!id) return;
    await run(async () => {
      await rbacApi.submitContent(id, { content_type: formData.content_type });
      submitMethods.setValue('content_item', null);
      setSubmitSearch('');
    }, 'Content submitted for review.');
  });

  const submitMetadataRevision = revisionMethods.handleSubmit(async (formData) => {
    const changes = {};
    ['name', 'name_bn', 'description', 'description_bn', 'poster_url', 'release_date'].forEach((field) => {
      const value = String(formData[field] || '').trim();
      if (formData[`clear_${field}`]) changes[field] = null;
      else if (value) changes[field] = value;
    });
    const id = formData.revision_item?.id;
    const reason = (formData.reason || '').trim();
    if (!id) {
      setError('Select a published title before submitting this revision.');
      return;
    }
    await run(async () => {
      await rbacApi.submitContentRevision(formData.revision_type, id, { changes, reason });
      revisionMethods.reset({ ...EMPTY_REVISION, revision_type: formData.revision_type });
      setRevisionSearch('');
    }, 'Published metadata revision submitted for independent review.');
  });

  const submitReject = rejectMethods.handleSubmit(async (formData) => {
    if (!rejectTarget) return;
    const target = rejectTarget;
    const note = formData.note.trim();
    setRejectTarget(null);
    rejectMethods.reset({ note: '' });
    await run(() => rbacApi.rejectContent(target.id, { note }), target.status === 'approved' ? 'Submission returned to the editor.' : 'Revision rejected with feedback.');
  });

  const checkPublicationReadiness = async (row) => {
    setReadinessLoading(true);
    setReadinessTarget(row);
    setReadinessReport(null);
    setError('');
    try {
      const response = await rbacApi.contentPublicationReadiness(row.id);
      setReadinessReport(response.data);
      setReadinessById((current) => ({ ...current, [row.id]: response.data }));
    } catch (checkError) {
      setError(checkError.response?.data?.message || 'Publication readiness could not be checked.');
      setReadinessTarget(null);
    } finally {
      setReadinessLoading(false);
    }
  };

  const loading = queueLoading || busy;
  const displayError = error || queueError;

  return (
    <DashboardContent>
      <RbacPageHeader title="Content approval" description="Submit catalog items for review, keep reviewer decisions separate from publishing, and track each revision." />
      <Stack spacing={2}>
        {displayError && <Alert severity="error">{displayError}</Alert>}
        {message && <Alert severity="success">{message}</Alert>}
        {canSubmit && (
          <Card sx={{ p: 2.5 }}>
            <Box sx={{ mb: 1.5 }}>
              <Typography variant="h6">Submit catalog item for review</Typography>
              <Typography variant="body2" color="text.secondary">
                Choose a content type and search by title or ID instead of copying raw catalog IDs.
              </Typography>
            </Box>
            <Form methods={submitMethods} onSubmit={submitForReview}>
              <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1.5} alignItems={{ sm: 'center' }}>
                <Field.Select
                  name="content_type"
                  size="small"
                  label="Content type"
                  fullWidth={false}
                  onChange={(event) => {
                    submitMethods.setValue('content_type', event.target.value);
                    submitMethods.setValue('content_item', null);
                    catalogFilterMethods.setValue('content_type', event.target.value);
                    setContentType(event.target.value);
                    setSubmitSearch('');
                  }}
                  sx={{ minWidth: 190 }}
                >
                  <MenuItem value="entertainment">Movies and series</MenuItem>
                  <MenuItem value="video">Standalone videos</MenuItem>
                  <MenuItem value="episode">Episodes</MenuItem>
                </Field.Select>
                <Field.Autocomplete
                  name="content_item"
                  fullWidth
                  size="small"
                  label="Search and select title"
                  placeholder="Type title, Bangla name, or ID…"
                  options={submitOptions}
                  inputValue={submitSearch}
                  loading={searchingCatalogItems}
                  isOptionEqualToValue={(option, value) => option.id === value?.id}
                  getOptionLabel={(option) =>
                    [option?.name, option?.name_bn].filter(Boolean).join(' · ')
                  }
                  noOptionsText={searchingCatalogItems ? 'Searching catalog…' : 'No matching catalog titles found'}
                  onInputChange={(_, value, reason) => {
                    setSubmitSearch(value);
                    if (reason === 'input') submitMethods.setValue('content_item', null);
                  }}
                  renderOption={(props, option) => (
                    <Box
                      component="li"
                      {...props}
                      key={option.id}
                      sx={{ display: 'flex', alignItems: 'center', justifyContent: 'space-between', gap: 1.5, width: '100%' }}
                    >
                      <Box sx={{ minWidth: 0 }}>
                        <Typography variant="body2" fontWeight={600} noWrap>
                          {option.name}
                        </Typography>
                        <Typography variant="caption" color="text.secondary" noWrap sx={{ display: 'block' }}>
                          {[option.name_bn, option.subtype, `ID ${String(option.id).slice(0, 8)}…`].filter(Boolean).join(' · ')}
                        </Typography>
                      </Box>
                      <StatusChip status={option.status} />
                    </Box>
                  )}
                />
                <Button
                  type="submit"
                  variant="contained"
                  color="inherit"
                  disabled={!watchedSubmitContentItem?.id}
                  sx={{ height: 40, px: 2.25, flexShrink: 0 }}
                >
                  Submit revision
                </Button>
              </Stack>
            </Form>
          </Card>
        )}
        {canSubmit && canUpdate && <Card sx={{ p: 2 }}>
          <Typography variant="h6" sx={{ mb: 1 }}>Propose changes to published metadata</Typography>
          <Alert severity="info" sx={{ mb: 2 }}>The live title remains unchanged until a separate reviewer approves the proposed fields and a publisher applies the revision. Playback rights, pricing, and media sources are not editable here.</Alert>
          <Form methods={revisionMethods} onSubmit={submitMetadataRevision}>
            <Stack spacing={1.5}>
              <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1.5}>
                <Field.Select
                  name="revision_type"
                  size="small"
                  label="Content type"
                  fullWidth={false}
                  onChange={(event) => {
                    revisionMethods.setValue('revision_type', event.target.value);
                    revisionMethods.setValue('revision_item', null);
                    setRevisionType(event.target.value);
                    setRevisionSearch('');
                    setRevisionOptions([]);
                  }}
                  sx={{ minWidth: 190 }}
                >
                  <MenuItem value="entertainment">Movie or series</MenuItem><MenuItem value="video">Standalone video</MenuItem><MenuItem value="episode">Episode</MenuItem>
                </Field.Select>
                <Field.Autocomplete
                  name="revision_item"
                  fullWidth
                  size="small"
                  label="Find published title"
                  options={revisionOptions}
                  inputValue={revisionSearch}
                  loading={searchingPublishedContent}
                  isOptionEqualToValue={(option, value) => option.id === value.id}
                  getOptionLabel={(option) => [option.name, option.name_bn].filter(Boolean).join(' · ')}
                  noOptionsText={revisionSearch.trim().length < 2 ? 'Type at least two characters' : 'No published titles found'}
                  onInputChange={(_, value, reason) => {
                    setRevisionSearch(value);
                    if (reason === 'input') revisionMethods.setValue('revision_item', null);
                  }}
                />
              </Stack>
              <Stack direction={{ xs: 'column', md: 'row' }} spacing={1.5}>
                <Field.Text name="name" size="small" label="Title (English)" />
                <Stack width="100%" spacing={0.25}><Field.Text name="name_bn" size="small" label="Title (Bangla)" /><Field.Checkbox name="clear_name_bn" label="Clear Bangla title" slotProps={{ checkbox: { size: 'small' } }} /></Stack>
              </Stack>
              <Stack direction={{ xs: 'column', md: 'row' }} spacing={1.5}>
                <Stack width="100%" spacing={0.25}><Field.Text name="description" size="small" label="Description (English)" multiline minRows={2} /><Field.Checkbox name="clear_description" label="Clear English description" slotProps={{ checkbox: { size: 'small' } }} /></Stack>
                <Stack width="100%" spacing={0.25}><Field.Text name="description_bn" size="small" label="Description (Bangla)" multiline minRows={2} /><Field.Checkbox name="clear_description_bn" label="Clear Bangla description" slotProps={{ checkbox: { size: 'small' } }} /></Stack>
              </Stack>
              <Stack direction={{ xs: 'column', md: 'row' }} spacing={1.5}>
                <Stack width="100%" spacing={0.25}><Field.Text name="poster_url" size="small" label="Poster URL" /><Field.Checkbox name="clear_poster_url" label="Remove poster" slotProps={{ checkbox: { size: 'small' } }} /></Stack>
                <Stack width="100%" spacing={0.25}><Field.DatePicker name="release_date" size="small" label="Release date" valueFormat="YYYY-MM-DD" /><Field.Checkbox name="clear_release_date" label="Clear release date" slotProps={{ checkbox: { size: 'small' } }} /></Stack>
              </Stack>
              <Field.Text name="reason" size="small" label="Change reason" required multiline minRows={2} inputProps={{ minLength: 8, maxLength: 1000 }} />
              <Button type="submit" variant="contained" sx={{ alignSelf: 'flex-start' }}>Submit metadata revision</Button>
            </Stack>
          </Form>
        </Card>}
        {(canReview || canViewApproved) && (
          <Card>
            <Stack direction={{ xs: 'column', sm: 'row' }} justifyContent="space-between" alignItems={{ sm: 'center' }} spacing={1} sx={{ px: 2, pt: 1 }}>
              <Tabs
              value={activeStatus}
              variant="standard"
              onChange={(_, value) => {
                setError('');
                setStatus(value);
              }}
              aria-label="Content review status"
            >
              {canReview && <Tab value="in_review" label="Needs review" />}
              {canViewApproved && <Tab value="approved" label="Approved" />}
              </Tabs>
              <Form methods={catalogFilterMethods} onSubmit={(event) => event.preventDefault()}>
                <Field.Select
                  name="content_type"
                  size="small"
                  label="Catalog"
                  fullWidth={false}
                  onChange={(event) => {
                    catalogFilterMethods.setValue('content_type', event.target.value);
                    submitMethods.setValue('content_type', event.target.value);
                    setContentType(event.target.value);
                  }}
                  sx={{ minWidth: 190 }}
                >
                  <MenuItem value="entertainment">Movies and series</MenuItem><MenuItem value="video">Standalone videos</MenuItem><MenuItem value="episode">Episodes</MenuItem>
                </Field.Select>
              </Form>
            </Stack>
            <TableContainer>
              <Table>
                <TableHead><TableRow><TableCell>Content</TableCell><TableCell>Type</TableCell><TableCell>Revision</TableCell><TableCell>Submitted (UTC)</TableCell><TableCell>Review details</TableCell><TableCell>Status</TableCell><TableCell>Actions</TableCell></TableRow></TableHead>
                <TableBody>
                  {loading && <TableSkeletonRows columns={7} rows={5} hasAvatar={false} hasAction />}
                  {!loading && rows.map((row) => (
                    <TableRow key={row.id} hover>
                      <TableCell><Typography variant="subtitle2">{row.content?.name || `Catalog item ${row.content_id}`}</Typography><Typography variant="caption" color="text.secondary">ID {row.content_id}</Typography></TableCell>
                      <TableCell>{row.content?.type || '—'}</TableCell>
                      <TableCell>#{row.revision}</TableCell>
                      <TableCell>{row.submitted_at ? new Date(row.submitted_at).toLocaleString(undefined, { timeZone: 'UTC' }) : '—'}</TableCell>
                      <TableCell sx={{ maxWidth: 340 }}>
                        {row.revision_kind === 'published_update' ? <Stack spacing={0.25}>
                          <Typography variant="caption" color="text.secondary">Reason: {row.submission_reason || '—'}</Typography>
                          {Object.entries(row.proposed_changes || {}).map(([field, value]) => {
                            const currentValue = row.content?.[field];
                            const current = currentValue === null || currentValue === undefined || currentValue === '' ? '—' : String(currentValue).slice(0, 100);
                            const proposed = value === null || value === '' ? 'Clear value' : String(value).slice(0, 100);
                            return <Typography key={field} variant="caption"><strong>{field.replaceAll('_', ' ')}:</strong> {current} → {proposed}</Typography>;
                          })}
                        </Stack> : <Typography variant="caption">Initial catalog submission</Typography>}
                      </TableCell>
                      <TableCell><StatusChip status={row.status} /></TableCell>
                      <TableCell>
                        <Stack direction="row" spacing={0.5}>
                          {row.status === 'in_review' && canAssess && <ActionButton action="review" onClick={() => openAssessment(row)}>Suitability</ActionButton>}
                          {row.status === 'in_review' && canApprove && row.suitability_assessment?.criteria_hash && <ActionButton action="approve" onClick={() => run(() => rbacApi.approveContent(row.id, {}), 'Revision approved.')}>Approve</ActionButton>}
                          {['in_review', 'approved'].includes(row.status) && canReject && <ActionButton action="reject" onClick={() => { setRejectTarget(row); rejectMethods.reset({ note: '' }); }}>{row.status === 'approved' ? 'Return to editor' : 'Reject'}</ActionButton>}
                          {row.status === 'approved' && canPublish && <ActionButton action="inspect" onClick={() => checkPublicationReadiness(row)} disabled={readinessLoading}>{readinessLoading && readinessTarget?.id === row.id ? 'Checking…' : 'Check readiness'}</ActionButton>}
                          {row.status === 'approved' && canPublish && (row.readiness?.ready || readinessById[row.id]?.ready) && <ActionButton action="publish" onClick={() => run(() => rbacApi.publishContent(row.id), 'Approved content published.')}>Publish</ActionButton>}
                        </Stack>
                      </TableCell>
                    </TableRow>
                  ))}
                  {!loading && rows.length === 0 && <TableRow><TableCell colSpan={7} align="center">No submissions in this queue.</TableCell></TableRow>}
                </TableBody>
              </Table>
            </TableContainer>
          </Card>
        )}
      </Stack>

      <Dialog open={Boolean(rejectTarget)} onClose={() => !loading && setRejectTarget(null)} fullWidth maxWidth="sm">
        <Form methods={rejectMethods} onSubmit={submitReject}>
          <DialogTitle>{rejectTarget?.status === 'approved' ? 'Return submission to editor' : 'Reject revision'}</DialogTitle>
          <DialogContent>
            <Stack spacing={2} sx={{ pt: 1 }}>
              <Typography variant="body2" color="text.secondary">
                {rejectTarget?.status === 'approved' ? 'Return' : 'Provide feedback for'} <strong>{rejectTarget?.content?.name || `Catalog item ${rejectTarget?.content_id}`}</strong> (Revision #{rejectTarget?.revision}). {rejectTarget?.status === 'approved' ? 'This approved but unpublished submission will return to the editor for correction.' : 'The submission will be declined and the editor can address your notes.'}
              </Typography>
              <Field.Text
                name="note"
                autoFocus
                required
                multiline
                minRows={3}
                label={rejectTarget?.status === 'approved' ? 'Changes required' : 'Reason for rejection'}
                inputProps={{ maxLength: 1000 }}
              />
            </Stack>
          </DialogContent>
          <DialogActions sx={{ px: 3, pb: 2.5 }}>
            <Button onClick={() => setRejectTarget(null)} disabled={loading}>Cancel</Button>
            <Button type="submit" color="error" variant="contained" disabled={loading || !watchedRejectNote?.trim()}>
              {rejectTarget?.status === 'approved' ? 'Return to editor' : 'Reject revision'}
            </Button>
          </DialogActions>
        </Form>
      </Dialog>
      <Dialog open={Boolean(assessmentTarget)} onClose={() => !loading && setAssessmentTarget(null)} fullWidth maxWidth="md">
        <Form methods={assessmentMethods} onSubmit={saveAssessment}>
          <DialogTitle>Editorial suitability assessment</DialogTitle>
          <DialogContent>
            <Stack spacing={2} sx={{ pt: 1 }}>
              <Alert severity="info">Record observed content context only. This checklist does not determine a legal age rating.</Alert>
              <Typography variant="body2" color="text.secondary">{assessmentTarget?.content?.name || `Catalog item ${assessmentTarget?.content_id}`} · Revision #{assessmentTarget?.revision}</Typography>
              {assessmentCriteria.map((criterion) => <Card variant="outlined" key={criterion.id} sx={{ p: 1.5 }}>
                <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1.5} alignItems={{ sm: 'center' }}>
                  <Box sx={{ flex: 1 }}><Typography variant="subtitle2">{criterion.label}{criterion.label_bn ? ` · ${criterion.label_bn}` : ''}</Typography>{criterion.guidance && <Typography variant="caption" color="text.secondary">{criterion.guidance}</Typography>}</Box>
                  <Field.Select name={`answers.${criterion.id}.level`} size="small" required label="Observed level" fullWidth={false} sx={{ minWidth: 170 }}>
                    <MenuItem value="" disabled>Select level</MenuItem><MenuItem value="none">None observed</MenuItem><MenuItem value="mild">Mild</MenuItem><MenuItem value="moderate">Moderate</MenuItem><MenuItem value="high">High</MenuItem><MenuItem value="not_applicable">Not applicable</MenuItem>
                  </Field.Select>
                  <Field.Text name={`answers.${criterion.id}.notes`} size="small" label="Evidence / notes" fullWidth={false} inputProps={{ maxLength: 1000 }} />
                </Stack>
              </Card>)}
              <Field.Text name="notes" label="Overall reviewer notes" multiline minRows={2} inputProps={{ maxLength: 2000 }} />
            </Stack>
          </DialogContent>
          <DialogActions sx={{ px: 3, pb: 2.5 }}>
            <Button onClick={() => setAssessmentTarget(null)} disabled={loading}>Cancel</Button>
            <Button type="submit" variant="contained" disabled={loading || assessmentCriteria.length === 0 || assessmentCriteria.some((criterion) => !watchedAssessmentAnswers[criterion.id]?.level)}>Save assessment</Button>
          </DialogActions>
        </Form>
      </Dialog>
      <Dialog open={Boolean(readinessTarget)} onClose={() => setReadinessTarget(null)} fullWidth maxWidth="sm">
        <DialogTitle>Publication readiness</DialogTitle>
        <DialogContent>
          <Stack spacing={1.5} sx={{ pt: 1 }}>
            <Typography variant="body2" color="text.secondary">{readinessTarget?.content?.name || `Catalog item ${readinessTarget?.content_id}`}</Typography>
            {readinessReport && <Alert severity={readinessReport.ready ? 'success' : 'warning'}>{readinessReport.ready ? 'All current publication checks passed.' : 'Resolve the blocked checks before publishing. The final publish action repeats these checks.'}</Alert>}
            {readinessReport?.checks?.map((check) => <Card variant="outlined" key={check.key} sx={{ p: 1.5 }}>
              <Stack direction="row" spacing={1} justifyContent="space-between" alignItems="center">
                <Typography variant="subtitle2">{check.label}</Typography>
                <StatusChip status={check.passed ? 'ready' : 'blocked'} />
              </Stack>
              {!check.passed && <Typography variant="body2" color="text.secondary" sx={{ mt: 0.5 }}>{check.message}</Typography>}
            </Card>)}
            {!readinessReport?.ready && readinessReport?.checks?.some((check) => !check.passed) && <Alert severity="info">If content metadata needs correction, return it to the editor with a review note, then submit a fresh revision.</Alert>}
          </Stack>
        </DialogContent>
        <DialogActions sx={{ px: 3, pb: 2.5 }}>
          <Button onClick={() => setReadinessTarget(null)}>Close</Button>
        </DialogActions>
      </Dialog>
    </DashboardContent>
  );
}
