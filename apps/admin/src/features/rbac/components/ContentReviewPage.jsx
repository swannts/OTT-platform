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
import Chip from '@mui/material/Chip';
import Accordion from '@mui/material/Accordion';
import AccordionDetails from '@mui/material/AccordionDetails';
import AccordionSummary from '@mui/material/AccordionSummary';
import Autocomplete from '@mui/material/Autocomplete';
import Dialog from '@mui/material/Dialog';
import DialogActions from '@mui/material/DialogActions';
import DialogContent from '@mui/material/DialogContent';
import DialogTitle from '@mui/material/DialogTitle';
import MenuItem from '@mui/material/MenuItem';
import Stack from '@mui/material/Stack';
import Tab from '@mui/material/Tab';
import Tabs from '@mui/material/Tabs';
import Typography from '@mui/material/Typography';
import TextField from '@mui/material/TextField';

import { Form, Field } from 'src/components/hook-form';
import { Iconify } from 'src/components/iconify';
import { StatusChip } from 'src/components/status';

import { DashboardContent } from 'src/layouts/dashboard';
import { useAuthContext } from 'src/auth/hooks';
import { useAppDispatch, useAppSelector } from 'src/store/hooks';
import {
  approveContent,
  fetchContentPublicationReadiness,
  fetchContentReviewQueue,
  fetchContentSuitabilityAssessment,
  publishContent,
  rejectContent,
  saveContentSuitabilityAssessment,
  searchPublishedContent,
  submitContent,
  submitContentRevision,
} from 'src/store/slices/rbacSlice';
import {
  fetchEntertainments,
  fetchEpisodes,
  fetchVideos,
} from 'src/store/slices/catalogSlice';
import { PERMISSIONS, hasPermission } from '../permissions';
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
  const [queueContentType, setQueueContentType] = useState('all');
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
  const [rejectError, setRejectError] = useState('');
  const [assessmentTarget, setAssessmentTarget] = useState(null);
  const [assessmentError, setAssessmentError] = useState('');
  const [assessmentCriteria, setAssessmentCriteria] = useState([]);
  const [assessmentHash, setAssessmentHash] = useState('');
  const [readinessTarget, setReadinessTarget] = useState(null);
  const [readinessReport, setReadinessReport] = useState(null);
  const [readinessById, setReadinessById] = useState({});
  const [readinessLoading, setReadinessLoading] = useState(false);
  const [selectedQueueSubmissionId, setSelectedQueueSubmissionId] = useState('');
  const [approvedSubmissionIds, setApprovedSubmissionIds] = useState(() => new Set());

  const submitMethods = useForm({ defaultValues: { content_type: 'entertainment', content_item: null } });
  const revisionMethods = useForm({ resolver: zodResolver(RevisionSchema), defaultValues: EMPTY_REVISION });
  const catalogFilterMethods = useForm({ defaultValues: { content_type: 'all' } });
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
    return dispatch(fetchContentReviewQueue({ status: activeStatus, content_type: queueContentType, per_page: 100 }));
  }, [activeStatus, canReview, canViewApproved, dispatch, queueContentType]);

  useEffect(() => {
    setSelectedQueueSubmissionId('');
  }, [activeStatus, queueContentType]);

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
          ? dispatch(fetchVideos(params)).unwrap()
          : contentType === 'episode'
            ? dispatch(fetchEpisodes(params)).unwrap()
            : dispatch(fetchEntertainments(params)).unwrap();

      req
        .then((response) => {
          if (!active) return;
          const items = response?.data || [];
          setSubmitOptions(
            items.map((item, index) => ({
              optionKey: `${contentType}:${item.id ?? 'unknown'}:${index}`,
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
      dispatch(searchPublishedContent({ content_type: revisionType, search: query }))
        .unwrap()
        .then((response) => { if (active) setRevisionOptions(response.data || []); })
        .catch((searchError) => { if (active) setError(typeof searchError === 'string' ? searchError : searchError?.message || 'Published titles could not be searched.'); })
        .finally(() => { if (active) setSearchingPublishedContent(false); });
    }, 250);

    return () => {
      active = false;
      clearTimeout(timeout);
    };
  }, [revisionSearch, revisionType]);

  const run = async (operation, successMessage, reportError = setError) => {
    setBusy(true);
    setError('');
    setMessage('');
    try {
      await operation();
      setMessage(successMessage);
      load();
      return true;
    } catch (actionError) {
      reportError(typeof actionError === 'string' ? actionError : actionError?.message || 'The workflow action could not be completed.');
      return false;
    } finally {
      setBusy(false);
    }
  };

  const approveSubmission = async (row) => {
    const approved = await run(() => dispatch(approveContent({ id: row.id, data: {} })).unwrap(), 'Revision approved.');
    if (approved) {
      setApprovedSubmissionIds((current) => new Set(current).add(String(row.id)));
      setSelectedQueueSubmissionId('');
    }
  };

  const visibleQueueRows = rows.filter((row) => activeStatus !== 'in_review' || !approvedSubmissionIds.has(String(row.id)));
  const selectedQueueSubmission = visibleQueueRows.find((row) => String(row.id) === selectedQueueSubmissionId) || null;
  const filteredQueueRows = selectedQueueSubmission
    ? visibleQueueRows.filter((row) => String(row.id) === selectedQueueSubmissionId)
    : visibleQueueRows;
  const catalogTypeLabel = {
    all: 'all catalogs',
    entertainment: 'Movies and series',
    video: 'Standalone videos',
    episode: 'Episodes',
  }[contentType];

  const openAssessment = async (row) => {
    setError('');
    setAssessmentError('');
    setAssessmentTarget(row);
    setAssessmentCriteria([]);
    setAssessmentHash('');
    assessmentMethods.reset({ notes: '', answers: {} });
    try {
      const response = await dispatch(fetchContentSuitabilityAssessment(row.id)).unwrap();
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
      setAssessmentError(typeof loadError === 'string' ? loadError : loadError?.message || 'The suitability checklist could not be loaded.');
    }
  };

  const saveAssessment = assessmentMethods.handleSubmit(async (formData) => {
    if (!assessmentTarget) return;
    const target = assessmentTarget;
    const saved = await run(async () => {
      await dispatch(saveContentSuitabilityAssessment({
        id: target.id,
        data: {
          criteria_hash: assessmentHash,
          notes: formData.notes,
          answers: assessmentCriteria.map((criterion) => ({ criterion_id: criterion.id, ...(formData.answers?.[criterion.id] || { level: '', notes: '' }) })),
        },
      })).unwrap();
    }, 'Editorial suitability assessment saved.', setAssessmentError);
    if (saved) {
      setAssessmentError('');
      setAssessmentTarget(null);
    }
  });

  const submitForReview = submitMethods.handleSubmit(async (formData) => {
    const id = String(formData.content_item?.id || '').trim();
    if (!id) return;
    await run(async () => {
      await dispatch(submitContent({ id, data: { content_type: formData.content_type } })).unwrap();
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
      await dispatch(submitContentRevision({ type: formData.revision_type, id, data: { changes, reason } })).unwrap();
      revisionMethods.reset({ ...EMPTY_REVISION, revision_type: formData.revision_type });
      setRevisionSearch('');
    }, 'Published metadata revision submitted for independent review.');
  });

  const submitReject = rejectMethods.handleSubmit(async (formData) => {
    if (!rejectTarget) return;
    const target = rejectTarget;
    const note = formData.note.trim();
    const rejected = await run(
      () => dispatch(rejectContent({ id: target.id, data: { note } })).unwrap(),
      target.status === 'approved' ? 'Submission returned to the editor.' : 'Revision rejected with feedback.',
      setRejectError,
    );
    if (rejected) {
      setRejectError('');
      setRejectTarget(null);
      rejectMethods.reset({ note: '' });
    }
  });

  const checkPublicationReadiness = async (row) => {
    setReadinessLoading(true);
    setReadinessTarget(row);
    setReadinessReport(null);
    setError('');
    try {
      const response = await dispatch(fetchContentPublicationReadiness(row.id)).unwrap();
      setReadinessReport(response.data);
      setReadinessById((current) => ({ ...current, [row.id]: response.data }));
    } catch (checkError) {
      setError(typeof checkError === 'string' ? checkError : checkError?.message || 'Publication readiness could not be checked.');
      setReadinessTarget(null);
    } finally {
      setReadinessLoading(false);
    }
  };

  const loading = queueLoading || busy;
  const displayError = error || queueError;

  return (
    <DashboardContent>
      <RbacPageHeader title="Movie & content review" description="Review each title, complete its suitability checklist, then approve it or send it back with clear feedback." />
      <Stack spacing={2}>
        {displayError && <Alert severity="error">{displayError}</Alert>}
        {message && <Alert severity="success">{message}</Alert>}
        {(canReview || canViewApproved) && (
          <Card sx={{ order: 1 }}>
            <Stack direction={{ xs: 'column', sm: 'row' }} justifyContent="space-between" alignItems={{ sm: 'center' }} spacing={1} sx={{ px: 2, pt: 1 }}>
              <Box>
                <Typography variant="h6">Review queue</Typography>
                <Typography variant="body2" color="text.secondary">
                  {activeStatus === 'in_review' ? 'Open a title to check its details and assessment before deciding.' : 'Approved titles waiting for publication.'}
                </Typography>
              </Box>
              <Stack direction="row" spacing={1} alignItems="center">
                {queueResponse?.meta?.total !== undefined && <Chip size="small" variant="outlined" label={`${queueResponse.meta.total} title${queueResponse.meta.total === 1 ? '' : 's'}`} />}
                <Form methods={catalogFilterMethods} onSubmit={(event) => event.preventDefault()}>
                  <Field.Select
                    name="content_type"
                    size="small"
                    label="Catalog"
                    fullWidth={false}
                    onChange={(event) => {
                      catalogFilterMethods.setValue('content_type', event.target.value);
                      setQueueContentType(event.target.value);
                    }}
                    sx={{ minWidth: 180 }}
                  >
                    <MenuItem value="all">All catalogs</MenuItem>
                    <MenuItem value="entertainment">Movies and series</MenuItem><MenuItem value="video">Standalone videos</MenuItem><MenuItem value="episode">Episodes</MenuItem>
                  </Field.Select>
                </Form>
              </Stack>
            </Stack>
            <Box sx={{ px: 2, pt: 1.5, pb: 1.5 }}>
              <Autocomplete
                options={visibleQueueRows}
                value={selectedQueueSubmission}
                onChange={(_, row) => setSelectedQueueSubmissionId(row ? String(row.id) : '')}
                getOptionKey={(row) => String(row.id)}
                getOptionLabel={(row) => {
                  const content = row?.content || {};
                  return [content.name || `Catalog item ${row?.content_id ?? ''}`, content.name_bn, `Revision #${row?.revision ?? ''}`].filter(Boolean).join(' · ');
                }}
                isOptionEqualToValue={(option, value) => String(option.id) === String(value.id)}
                noOptionsText={queueLoading ? 'Loading titles…' : 'No titles available for this status and catalog'}
                disabled={queueLoading || visibleQueueRows.length === 0}
                renderInput={(params) => (
                  <TextField
                    {...params}
                    size="small"
                    label="Select a video or title"
                    placeholder="Choose a title to review"
                    inputProps={{ ...params.inputProps, 'aria-label': 'Select a title in the content review queue' }}
                  />
                )}
              />
            </Box>
            <Stack spacing={1.25} sx={{ px: 2, pb: 2 }}>
              <Tabs
                value={activeStatus}
                onChange={(_, value) => { setError(''); setStatus(value); }}
                aria-label="Content review status"
              >
                {canReview && <Tab value="in_review" label="Needs review" />}
                {canViewApproved && <Tab value="approved" label="Approved" />}
              </Tabs>
              {loading && <Alert severity="info">Loading review submissions…</Alert>}
              {!loading && filteredQueueRows
                .map((row) => {
                  const content = row.content || {};
                  const changes = Object.entries(row.proposed_changes || {});
                  const assessmentComplete = Boolean(row.suitability_assessment?.criteria_hash);
                  return (
                    <Card key={row.id} variant="outlined" sx={{ p: { xs: 1.5, sm: 2 } }}>
                      <Stack direction={{ xs: 'column', sm: 'row' }} spacing={2} alignItems={{ sm: 'flex-start' }}>
                        <Box sx={{ width: 86, height: 120, flexShrink: 0, overflow: 'hidden', borderRadius: 1, bgcolor: 'action.hover', display: 'grid', placeItems: 'center' }}>
                          {content.poster_url ? (
                            <Box component="img" src={content.poster_url} alt={`${content.name || 'Content'} poster`} sx={{ width: '100%', height: '100%', objectFit: 'cover' }} />
                          ) : <Typography variant="caption" color="text.secondary" textAlign="center">No poster</Typography>}
                        </Box>
                        <Stack spacing={1} sx={{ flex: 1, minWidth: 0 }}>
                          <Stack direction={{ xs: 'column', md: 'row' }} justifyContent="space-between" spacing={1}>
                            <Box sx={{ minWidth: 0 }}>
                              <Stack direction="row" spacing={1} alignItems="center" flexWrap="wrap" useFlexGap>
                                <Typography variant="subtitle1" fontWeight={700}>{content.name || `Catalog item ${row.content_id}`}</Typography>
                                <StatusChip status={row.status} />
                              </Stack>
                              {content.name_bn && <Typography variant="body2" color="text.secondary" lang="bn">{content.name_bn}</Typography>}
                              <Typography variant="caption" color="text.secondary">
                                {[content.type || 'Content', `Revision #${row.revision}`, row.submitted_by?.name ? `Submitted by ${row.submitted_by.name}` : null, row.submitted_at ? `Submitted ${new Date(row.submitted_at).toLocaleString(undefined, { timeZone: 'UTC' })} UTC` : null].filter(Boolean).join(' · ')}
                              </Typography>
                            </Box>
                            <Chip size="small" color={assessmentComplete ? 'success' : 'warning'} variant="outlined" label={assessmentComplete ? 'Checklist complete' : 'Checklist needed'} />
                          </Stack>
                          {content.description && <Typography variant="body2" color="text.secondary" sx={{ display: '-webkit-box', WebkitLineClamp: 2, WebkitBoxOrient: 'vertical', overflow: 'hidden' }}>{content.description}</Typography>}
                          {row.revision_kind === 'published_update' ? (
                            <Stack spacing={0.4} sx={{ p: 1.25, borderRadius: 1, bgcolor: 'action.hover' }}>
                              <Typography variant="caption" color="text.secondary">Proposed metadata changes · {row.submission_reason || 'No reason provided'}</Typography>
                              {changes.map(([field, value]) => {
                                const previous = content[field];
                                const before = previous === null || previous === undefined || previous === '' ? 'Empty' : String(previous).slice(0, 100);
                                const after = value === null || value === '' ? 'Clear value' : field.includes('poster') ? 'Artwork updated' : String(value).slice(0, 100);
                                return <Typography key={field} variant="body2"><strong>{field.replaceAll('_', ' ')}:</strong> {before} → {after}</Typography>;
                              })}
                            </Stack>
                          ) : <Typography variant="caption" color="text.secondary">Initial catalog submission · ID {row.content_id}</Typography>}
                          <Stack direction="row" spacing={1} flexWrap="wrap" useFlexGap>
                            {row.status === 'in_review' && canAssess && <Button size="small" variant="outlined" onClick={() => openAssessment(row)}>Review checklist</Button>}
                            {row.status === 'in_review' && canApprove && assessmentComplete && <Button size="small" variant="contained" color="success" disabled={busy} onClick={() => approveSubmission(row)}>Approve title</Button>}
                            {['in_review', 'approved'].includes(row.status) && canReject && <Button size="small" color="error" variant="outlined" onClick={() => { setRejectError(''); setRejectTarget(row); rejectMethods.reset({ note: '' }); }}>{row.status === 'approved' ? 'Return to editor' : 'Request changes'}</Button>}
                            {row.status === 'approved' && canPublish && <Button size="small" variant="outlined" onClick={() => checkPublicationReadiness(row)} disabled={readinessLoading}>{readinessLoading && readinessTarget?.id === row.id ? 'Checking…' : 'Check publishing'}</Button>}
                            {row.status === 'approved' && canPublish && (row.readiness?.ready || readinessById[row.id]?.ready) && <Button size="small" variant="contained" onClick={() => run(() => dispatch(publishContent(row.id)).unwrap(), 'Approved content published.')}>Publish</Button>}
                          </Stack>
                        </Stack>
                      </Stack>
                    </Card>
                  );
                })}
              {!loading && filteredQueueRows.length === 0 && (
                <Box sx={{ py: 5, textAlign: 'center' }}>
                  <Typography variant="subtitle1">
                    {selectedQueueSubmission
                      ? 'This title is no longer in the queue'
                      : activeStatus === 'in_review'
                        ? `No titles need review in ${catalogTypeLabel}`
                        : `No approved titles waiting in ${catalogTypeLabel}`}
                  </Typography>
                  <Typography variant="body2" color="text.secondary">
                    {selectedQueueSubmission
                      ? 'Clear the selected title to see the full queue.'
                      : activeStatus === 'in_review'
                        ? 'New submissions for this catalog will appear here when editors send them for review.'
                        : 'Approved titles stay here until they are published. Check the selected catalog if the title is a standalone video or episode.'}
                  </Typography>
                  {!selectedQueueSubmission && activeStatus === 'approved' && contentType !== 'video' && (
                    <Button
                      size="small"
                      sx={{ mt: 1.5 }}
                      onClick={() => {
                        catalogFilterMethods.setValue('content_type', 'video');
                        submitMethods.setValue('content_type', 'video');
                        setContentType('video');
                      }}
                    >
                      View standalone videos
                    </Button>
                  )}
                </Box>
              )}
            </Stack>
          </Card>
        )}
        {canSubmit && <Accordion sx={{ order: 2 }}>
          <AccordionSummary expandIcon={<Iconify icon="eva:arrow-ios-downward-fill" />}>
            <Box>
              <Typography variant="subtitle1" fontWeight={600}>Submit or update catalog content</Typography>
              <Typography variant="body2" color="text.secondary">Editor tools for new submissions and published metadata changes</Typography>
            </Box>
          </AccordionSummary>
          <AccordionDetails>
            <Stack spacing={2}>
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
                  getOptionKey={(option) => option.optionKey}
                  isOptionEqualToValue={(option, value) => option.id === value?.id}
                  getOptionLabel={(option) =>
                    [option?.name, option?.name_bn].filter(Boolean).join(' · ')
                  }
                  noOptionsText={searchingCatalogItems ? 'Searching catalog…' : 'No matching catalog titles found'}
                  onInputChange={(_, value, reason) => {
                    setSubmitSearch(value);
                    if (reason === 'input') submitMethods.setValue('content_item', null);
                  }}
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
            </Stack>
          </AccordionDetails>
        </Accordion>}
      </Stack>

      <Dialog open={Boolean(rejectTarget)} onClose={() => { if (!busy) { setRejectTarget(null); setRejectError(''); } }} fullWidth maxWidth="sm">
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
          <DialogActions sx={{ display: 'block', px: 3, pb: 2.5 }}>
            {rejectError && <Alert severity="error" sx={{ mb: 1.5 }}>{rejectError}</Alert>}
            <Stack direction="row" justifyContent="flex-end" spacing={1}>
              <Button onClick={() => { setRejectTarget(null); setRejectError(''); }} disabled={busy}>Cancel</Button>
              <Button type="submit" color="error" variant="contained" disabled={busy || !watchedRejectNote?.trim()}>
                {rejectTarget?.status === 'approved' ? 'Return to editor' : 'Reject revision'}
              </Button>
            </Stack>
          </DialogActions>
        </Form>
      </Dialog>
      <Dialog open={Boolean(assessmentTarget)} onClose={() => { if (!busy) { setAssessmentTarget(null); setAssessmentError(''); } }} fullWidth maxWidth="md">
        <Form methods={assessmentMethods} onSubmit={saveAssessment}>
          <DialogTitle>Editorial suitability assessment</DialogTitle>
          <DialogContent>
            <Stack spacing={2} sx={{ pt: 1 }}>
              <Alert severity="info">Record observed content context only. This checklist does not determine a legal age rating.</Alert>
              <Card variant="outlined" sx={{ p: 1.5 }}>
                <Stack direction="row" spacing={1.5} alignItems="flex-start">
                  {assessmentTarget?.content?.poster_url && <Box component="img" src={assessmentTarget.content.poster_url} alt="" sx={{ width: 64, height: 90, objectFit: 'cover', borderRadius: 1, flexShrink: 0 }} />}
                  <Box sx={{ minWidth: 0 }}>
                    <Typography variant="subtitle1" fontWeight={700}>{assessmentTarget?.content?.name || `Catalog item ${assessmentTarget?.content_id}`}</Typography>
                    {assessmentTarget?.content?.name_bn && <Typography variant="body2" color="text.secondary" lang="bn">{assessmentTarget.content.name_bn}</Typography>}
                    <Typography variant="caption" color="text.secondary">{assessmentTarget?.content?.type || 'Content'} · Revision #{assessmentTarget?.revision} · ID {assessmentTarget?.content_id}</Typography>
                    {assessmentTarget?.content?.description && <Typography variant="body2" sx={{ mt: 0.75 }}>{assessmentTarget.content.description}</Typography>}
                    {assessmentTarget?.revision_kind === 'published_update' && <Typography variant="body2" color="text.secondary" sx={{ mt: 0.75 }}>Editor note: {assessmentTarget.submission_reason || 'No reason provided'}</Typography>}
                  </Box>
                </Stack>
              </Card>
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
          <DialogActions sx={{ display: 'block', px: 3, pb: 2.5 }}>
            {assessmentError && <Alert severity="error" sx={{ mb: 1.5 }}>{assessmentError}</Alert>}
            <Stack direction="row" justifyContent="flex-end" spacing={1}>
              <Button onClick={() => { setAssessmentTarget(null); setAssessmentError(''); }} disabled={busy}>Cancel</Button>
              <Button type="submit" variant="contained" disabled={busy || assessmentCriteria.length === 0 || assessmentCriteria.some((criterion) => !watchedAssessmentAnswers[criterion.id]?.level)}>Save assessment</Button>
            </Stack>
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
