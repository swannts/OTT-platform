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

import { DashboardContent } from 'src/layouts/dashboard';
import { useAuthContext } from 'src/auth/hooks';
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
  const [contentType, setContentType] = useState('entertainment');
  const [rows, setRows] = useState([]);
  const [revisionType, setRevisionType] = useState('entertainment');
  const [revisionSearch, setRevisionSearch] = useState('');
  const [revisionOptions, setRevisionOptions] = useState([]);
  const [searchingPublishedContent, setSearchingPublishedContent] = useState(false);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');
  const [message, setMessage] = useState('');
  const [rejectTarget, setRejectTarget] = useState(null);
  const [assessmentTarget, setAssessmentTarget] = useState(null);
  const [assessmentCriteria, setAssessmentCriteria] = useState([]);
  const [assessmentHash, setAssessmentHash] = useState('');
  const [readinessTarget, setReadinessTarget] = useState(null);
  const [readinessReport, setReadinessReport] = useState(null);
  const [readinessLoading, setReadinessLoading] = useState(false);

  const submitMethods = useForm({ defaultValues: { content_type: 'entertainment', content_id: '' } });
  const revisionMethods = useForm({ resolver: zodResolver(RevisionSchema), defaultValues: EMPTY_REVISION });
  const catalogFilterMethods = useForm({ defaultValues: { content_type: 'entertainment' } });
  const rejectMethods = useForm({ resolver: zodResolver(RejectSchema), defaultValues: { note: '' } });
  const assessmentMethods = useForm({ defaultValues: { notes: '', answers: {} } });

  const watchedSubmitContentId = submitMethods.watch('content_id');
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

  const load = useCallback(async () => {
    if (!(activeStatus === 'approved' ? canViewApproved : canReview)) {
      return null;
    }
    return rbacApi.contentReviewQueue({ status: activeStatus, content_type: contentType, per_page: 50 });
  }, [activeStatus, canReview, canViewApproved, contentType]);

  useEffect(() => {
    if (!(activeStatus === 'approved' ? canViewApproved : canReview)) return undefined;

    let active = true;
    load()
      .then((response) => {
        if (!active || !response) return;
        setRows(response.data || []);
        setError('');
      })
      .catch((loadError) => {
        if (active) setError(loadError.response?.data?.message || 'The content workflow could not be loaded.');
      })
      .finally(() => {
        if (active) setLoading(false);
      });
    return () => {
      active = false;
    };
  }, [activeStatus, canReview, canViewApproved, contentType, load]);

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
    setLoading(true);
    setError('');
    setMessage('');
    try {
      await operation();
      setMessage(successMessage);
      const response = await load();
      if (response) setRows(response.data || []);
      setLoading(false);
    } catch (actionError) {
      setError(actionError.response?.data?.message || 'The workflow action could not be completed.');
      setLoading(false);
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
      const response = await rbacApi.saveContentSuitabilityAssessment(target.id, {
        criteria_hash: assessmentHash,
        notes: formData.notes,
        answers: assessmentCriteria.map((criterion) => ({ criterion_id: criterion.id, ...(formData.answers?.[criterion.id] || { level: '', notes: '' }) })),
      });
      setRows((current) => current.map((row) => row.id === target.id ? { ...row, suitability_assessment: response.data } : row));
      setAssessmentTarget(null);
    }, 'Editorial suitability assessment saved.');
  });

  const submitForReview = submitMethods.handleSubmit(async (formData) => {
    const id = (formData.content_id || '').trim();
    if (!id) return;
    await run(async () => {
      await rbacApi.submitContent(id, { content_type: formData.content_type });
      submitMethods.setValue('content_id', '');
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
      setRows((current) => current.map((item) => item.id === row.id ? { ...item, readiness: response.data } : item));
    } catch (checkError) {
      setError(checkError.response?.data?.message || 'Publication readiness could not be checked.');
      setReadinessTarget(null);
    } finally {
      setReadinessLoading(false);
    }
  };

  return (
    <DashboardContent>
      <RbacPageHeader title="Content approval" description="Submit catalog items for review, keep reviewer decisions separate from publishing, and track each revision." />
      <Stack spacing={2}>
        {error && <Alert severity="error">{error}</Alert>}
        {message && <Alert severity="success">{message}</Alert>}
        {canSubmit && (
          <Card sx={{ p: 2 }}>
            <Form methods={submitMethods} onSubmit={submitForReview}>
              <Stack direction={{ xs: 'column', sm: 'row' }} spacing={2}>
                <Field.Select
                  name="content_type"
                  size="small"
                  label="Content type"
                  fullWidth={false}
                  onChange={(event) => {
                    submitMethods.setValue('content_type', event.target.value);
                    catalogFilterMethods.setValue('content_type', event.target.value);
                    setContentType(event.target.value);
                  }}
                  sx={{ minWidth: 190 }}
                >
                  <MenuItem value="entertainment">Movies and series</MenuItem><MenuItem value="video">Standalone videos</MenuItem><MenuItem value="episode">Episodes</MenuItem>
                </Field.Select>
                <Field.Text name="content_id" size="small" label="Catalog content ID" fullWidth={false} />
                <Button type="submit" variant="contained" disabled={!watchedSubmitContentId?.trim()}>Submit revision</Button>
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
                setLoading(true);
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
                    setLoading(true);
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
                  {rows.map((row) => (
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
                      <TableCell><Chip size="small" color={row.status === 'approved' ? 'success' : 'warning'} label={row.status} /></TableCell>
                      <TableCell>
                        <Stack direction="row" spacing={1}>
                          {row.status === 'in_review' && canAssess && <Button size="small" onClick={() => openAssessment(row)}>Suitability</Button>}
                          {row.status === 'in_review' && canApprove && row.suitability_assessment?.criteria_hash && <Button size="small" onClick={() => run(() => rbacApi.approveContent(row.id, {}), 'Revision approved.')}>Approve</Button>}
                          {['in_review', 'approved'].includes(row.status) && canReject && <Button size="small" color="error" onClick={() => { setRejectTarget(row); rejectMethods.reset({ note: '' }); }}>{row.status === 'approved' ? 'Return to editor' : 'Reject'}</Button>}
                          {row.status === 'approved' && canPublish && <Button size="small" onClick={() => checkPublicationReadiness(row)} disabled={readinessLoading}>{readinessLoading && readinessTarget?.id === row.id ? 'Checking…' : 'Check readiness'}</Button>}
                          {row.status === 'approved' && canPublish && row.readiness?.ready && <Button size="small" variant="contained" onClick={() => run(() => rbacApi.publishContent(row.id), 'Approved content published.')}>Publish</Button>}
                        </Stack>
                      </TableCell>
                    </TableRow>
                  ))}
                  {!loading && rows.length === 0 && <TableRow><TableCell colSpan={7} align="center">No submissions in this queue.</TableCell></TableRow>}
                  {loading && <TableRow><TableCell colSpan={7} align="center">Loading submissions…</TableCell></TableRow>}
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
                <Chip size="small" color={check.passed ? 'success' : 'error'} label={check.passed ? 'Ready' : 'Blocked'} />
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
