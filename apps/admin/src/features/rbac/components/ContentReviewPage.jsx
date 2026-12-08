'use client';

import { useCallback, useEffect, useMemo, useState } from 'react';
import { useUrlTabs } from 'src/hooks/use-url-tabs';
import Alert from '@mui/material/Alert';
import Autocomplete from '@mui/material/Autocomplete';
import Box from '@mui/material/Box';
import Button from '@mui/material/Button';
import Card from '@mui/material/Card';
import Checkbox from '@mui/material/Checkbox';
import Chip from '@mui/material/Chip';
import Dialog from '@mui/material/Dialog';
import DialogActions from '@mui/material/DialogActions';
import DialogContent from '@mui/material/DialogContent';
import DialogTitle from '@mui/material/DialogTitle';
import FormControl from '@mui/material/FormControl';
import FormControlLabel from '@mui/material/FormControlLabel';
import InputLabel from '@mui/material/InputLabel';
import MenuItem from '@mui/material/MenuItem';
import Select from '@mui/material/Select';
import Stack from '@mui/material/Stack';
import Tab from '@mui/material/Tab';
import Tabs from '@mui/material/Tabs';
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
import { hasPermission } from '../permissions';
import { rbacApi } from '../api/rbac.api';
import { RbacPageHeader } from './RbacPageHeader';

export function ContentReviewPage() {
  const { user } = useAuthContext();
  const [contentType, setContentType] = useState('entertainment');
  const [rows, setRows] = useState([]);
  const [contentId, setContentId] = useState('');
  const [revisionType, setRevisionType] = useState('entertainment');
  const [revisionSearch, setRevisionSearch] = useState('');
  const [revisionOptions, setRevisionOptions] = useState([]);
  const [revisionItem, setRevisionItem] = useState(null);
  const [searchingPublishedContent, setSearchingPublishedContent] = useState(false);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');
  const [message, setMessage] = useState('');
  const [rejectTarget, setRejectTarget] = useState(null);
  const [rejectNote, setRejectNote] = useState('');
  const [assessmentTarget, setAssessmentTarget] = useState(null);
  const [assessmentCriteria, setAssessmentCriteria] = useState([]);
  const [assessmentHash, setAssessmentHash] = useState('');
  const [assessmentAnswers, setAssessmentAnswers] = useState({});
  const [assessmentNotes, setAssessmentNotes] = useState('');
  const [readinessTarget, setReadinessTarget] = useState(null);
  const [readinessReport, setReadinessReport] = useState(null);
  const [readinessLoading, setReadinessLoading] = useState(false);
  const canSubmit = hasPermission(user, 'content.submit');
  const canUpdate = hasPermission(user, 'content.update');
  const canReview = hasPermission(user, 'content.review');
  const canAssess = hasPermission(user, 'content.suitability.review');
  const canApprove = hasPermission(user, 'content.approve') && canAssess;
  const canReject = hasPermission(user, 'content.reject');
  const canPublish = hasPermission(user, 'content.publish');
  const canViewApproved = canPublish || canReject;
  const visibleStatuses = useMemo(
    () => [...(canReview ? ['in_review'] : []), ...(canViewApproved ? ['approved'] : [])],
    [canReview, canViewApproved],
  );
  const { value: activeStatus, setValue: setStatus } = useUrlTabs(visibleStatuses, canReview ? 'in_review' : 'approved');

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
    setAssessmentAnswers({});
    setAssessmentNotes('');
    try {
      const response = await rbacApi.getContentSuitabilityAssessment(row.id);
      const payload = response.data;
      setAssessmentCriteria(payload.criteria || []);
      setAssessmentHash(payload.criteria_hash || '');
      setAssessmentNotes(payload.assessment?.notes || '');
      setAssessmentAnswers(Object.fromEntries((payload.criteria || []).map((criterion) => {
        const saved = payload.assessment?.answers?.find((answer) => answer.criterion_id === criterion.id);
        return [criterion.id, { level: saved?.level || '', notes: saved?.notes || '' }];
      })));
    } catch (loadError) {
      setAssessmentTarget(null);
      setError(loadError.response?.data?.message || 'The suitability checklist could not be loaded.');
    }
  };

  const saveAssessment = async (event) => {
    event.preventDefault();
    if (!assessmentTarget) return;
    const target = assessmentTarget;
    await run(async () => {
      const response = await rbacApi.saveContentSuitabilityAssessment(target.id, {
        criteria_hash: assessmentHash,
        notes: assessmentNotes,
        answers: assessmentCriteria.map((criterion) => ({ criterion_id: criterion.id, ...assessmentAnswers[criterion.id] })),
      });
      setRows((current) => current.map((row) => row.id === target.id ? { ...row, suitability_assessment: response.data } : row));
      setAssessmentTarget(null);
    }, 'Editorial suitability assessment saved.');
  };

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
            <Stack direction={{ xs: 'column', sm: 'row' }} spacing={2}>
              <FormControl size="small" sx={{ minWidth: 190 }}><InputLabel>Content type</InputLabel><Select label="Content type" value={contentType} onChange={(event) => setContentType(event.target.value)}><MenuItem value="entertainment">Movies and series</MenuItem><MenuItem value="video">Standalone videos</MenuItem><MenuItem value="episode">Episodes</MenuItem></Select></FormControl>
              <TextField size="small" label="Catalog content ID" value={contentId} onChange={(event) => setContentId(event.target.value)} />
              <Button variant="contained" disabled={!contentId.trim()} onClick={() => run(async () => { await rbacApi.submitContent(contentId.trim(), { content_type: contentType }); setContentId(''); }, 'Content submitted for review.')}>Submit revision</Button>
            </Stack>
          </Card>
        )}
        {canSubmit && canUpdate && <Card sx={{ p: 2 }}>
          <Typography variant="h6" sx={{ mb: 1 }}>Propose changes to published metadata</Typography>
          <Alert severity="info" sx={{ mb: 2 }}>The live title remains unchanged until a separate reviewer approves the proposed fields and a publisher applies the revision. Playback rights, pricing, and media sources are not editable here.</Alert>
          <Box component="form" onSubmit={async (event) => {
            event.preventDefault();
            const formElement = event.currentTarget;
            const form = new FormData(formElement);
            const changes = {};
            ['name', 'name_bn', 'description', 'description_bn', 'poster_url', 'release_date'].forEach((field) => {
              const value = String(form.get(field) || '').trim();
              if (form.get(`clear_${field}`) === 'on') changes[field] = null;
              else if (value) changes[field] = value;
            });
            const id = revisionItem?.id;
            const reason = String(form.get('reason') || '').trim();
            if (!id) {
              setError('Select a published title before submitting this revision.');
              return;
            }
            await run(async () => {
              await rbacApi.submitContentRevision(revisionType, id, { changes, reason });
              formElement.reset();
              setRevisionItem(null);
              setRevisionSearch('');
            }, 'Published metadata revision submitted for independent review.');
          }}>
            <Stack spacing={1.5}>
              <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1.5}>
                <FormControl size="small" sx={{ minWidth: 190 }}><InputLabel>Content type</InputLabel><Select label="Content type" value={revisionType} onChange={(event) => { setRevisionType(event.target.value); setRevisionItem(null); setRevisionSearch(''); setRevisionOptions([]); }}><MenuItem value="entertainment">Movie or series</MenuItem><MenuItem value="video">Standalone video</MenuItem><MenuItem value="episode">Episode</MenuItem></Select></FormControl>
                <Autocomplete
                  fullWidth
                  options={revisionOptions}
                  value={revisionItem}
                  inputValue={revisionSearch}
                  loading={searchingPublishedContent}
                  isOptionEqualToValue={(option, value) => option.id === value.id}
                  getOptionLabel={(option) => [option.name, option.name_bn].filter(Boolean).join(' · ')}
                  noOptionsText={revisionSearch.trim().length < 2 ? 'Type at least two characters' : 'No published titles found'}
                  onInputChange={(_, value, reason) => {
                    setRevisionSearch(value);
                    if (reason === 'input') setRevisionItem(null);
                  }}
                  onChange={(_, value) => setRevisionItem(value)}
                  renderInput={(params) => <TextField {...params} size="small" label="Find published title" required={!revisionItem} />}
                />
              </Stack>
              <Stack direction={{ xs: 'column', md: 'row' }} spacing={1.5}>
                <TextField name="name" size="small" label="Title (English)" fullWidth />
                <Stack width="100%" spacing={0.25}><TextField name="name_bn" size="small" label="Title (Bangla)" fullWidth /><FormControlLabel control={<Checkbox name="clear_name_bn" size="small" />} label="Clear Bangla title" /></Stack>
              </Stack>
              <Stack direction={{ xs: 'column', md: 'row' }} spacing={1.5}>
                <Stack width="100%" spacing={0.25}><TextField name="description" size="small" label="Description (English)" multiline minRows={2} fullWidth /><FormControlLabel control={<Checkbox name="clear_description" size="small" />} label="Clear English description" /></Stack>
                <Stack width="100%" spacing={0.25}><TextField name="description_bn" size="small" label="Description (Bangla)" multiline minRows={2} fullWidth /><FormControlLabel control={<Checkbox name="clear_description_bn" size="small" />} label="Clear Bangla description" /></Stack>
              </Stack>
              <Stack direction={{ xs: 'column', md: 'row' }} spacing={1.5}>
                <Stack width="100%" spacing={0.25}><TextField name="poster_url" size="small" label="Poster URL" fullWidth /><FormControlLabel control={<Checkbox name="clear_poster_url" size="small" />} label="Remove poster" /></Stack>
                <Stack width="100%" spacing={0.25}><TextField name="release_date" size="small" label="Release date" type="date" InputLabelProps={{ shrink: true }} fullWidth /><FormControlLabel control={<Checkbox name="clear_release_date" size="small" />} label="Clear release date" /></Stack>
              </Stack>
              <TextField name="reason" size="small" label="Change reason" required multiline minRows={2} inputProps={{ minLength: 8, maxLength: 1000 }} />
              <Button type="submit" variant="contained" sx={{ alignSelf: 'flex-start' }}>Submit metadata revision</Button>
            </Stack>
          </Box>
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
              <FormControl size="small" sx={{ minWidth: 190 }}><InputLabel>Catalog</InputLabel><Select label="Catalog" value={contentType} onChange={(event) => { setLoading(true); setContentType(event.target.value); }}><MenuItem value="entertainment">Movies and series</MenuItem><MenuItem value="video">Standalone videos</MenuItem><MenuItem value="episode">Episodes</MenuItem></Select></FormControl>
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
                          {['in_review', 'approved'].includes(row.status) && canReject && <Button size="small" color="error" onClick={() => { setRejectTarget(row); setRejectNote(''); }}>{row.status === 'approved' ? 'Return to editor' : 'Reject'}</Button>}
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
        <Box
          component="form"
          onSubmit={async (event) => {
            event.preventDefault();
            if (!rejectTarget || !rejectNote.trim()) return;
            const target = rejectTarget;
            const note = rejectNote.trim();
            setRejectTarget(null);
            setRejectNote('');
            await run(() => rbacApi.rejectContent(target.id, { note }), target.status === 'approved' ? 'Submission returned to the editor.' : 'Revision rejected with feedback.');
          }}
        >
          <DialogTitle>{rejectTarget?.status === 'approved' ? 'Return submission to editor' : 'Reject revision'}</DialogTitle>
          <DialogContent>
            <Stack spacing={2} sx={{ pt: 1 }}>
              <Typography variant="body2" color="text.secondary">
                {rejectTarget?.status === 'approved' ? 'Return' : 'Provide feedback for'} <strong>{rejectTarget?.content?.name || `Catalog item ${rejectTarget?.content_id}`}</strong> (Revision #{rejectTarget?.revision}). {rejectTarget?.status === 'approved' ? 'This approved but unpublished submission will return to the editor for correction.' : 'The submission will be declined and the editor can address your notes.'}
              </Typography>
              <TextField
                autoFocus
                required
                fullWidth
                multiline
                minRows={3}
                label={rejectTarget?.status === 'approved' ? 'Changes required' : 'Reason for rejection'}
                value={rejectNote}
                onChange={(event) => setRejectNote(event.target.value)}
                inputProps={{ maxLength: 1000 }}
              />
            </Stack>
          </DialogContent>
          <DialogActions sx={{ px: 3, pb: 2.5 }}>
            <Button onClick={() => setRejectTarget(null)} disabled={loading}>Cancel</Button>
            <Button type="submit" color="error" variant="contained" disabled={loading || !rejectNote.trim()}>
              {rejectTarget?.status === 'approved' ? 'Return to editor' : 'Reject revision'}
            </Button>
          </DialogActions>
        </Box>
      </Dialog>
      <Dialog open={Boolean(assessmentTarget)} onClose={() => !loading && setAssessmentTarget(null)} fullWidth maxWidth="md">
        <Box component="form" onSubmit={saveAssessment}>
          <DialogTitle>Editorial suitability assessment</DialogTitle>
          <DialogContent>
            <Stack spacing={2} sx={{ pt: 1 }}>
              <Alert severity="info">Record observed content context only. This checklist does not determine a legal age rating.</Alert>
              <Typography variant="body2" color="text.secondary">{assessmentTarget?.content?.name || `Catalog item ${assessmentTarget?.content_id}`} · Revision #{assessmentTarget?.revision}</Typography>
              {assessmentCriteria.map((criterion) => <Card variant="outlined" key={criterion.id} sx={{ p: 1.5 }}>
                <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1.5} alignItems={{ sm: 'center' }}>
                  <Box sx={{ flex: 1 }}><Typography variant="subtitle2">{criterion.label}{criterion.label_bn ? ` · ${criterion.label_bn}` : ''}</Typography>{criterion.guidance && <Typography variant="caption" color="text.secondary">{criterion.guidance}</Typography>}</Box>
                  <FormControl size="small" required sx={{ minWidth: 170 }}><InputLabel>Observed level</InputLabel><Select label="Observed level" value={assessmentAnswers[criterion.id]?.level || ''} onChange={(event) => setAssessmentAnswers((current) => ({ ...current, [criterion.id]: { ...current[criterion.id], level: event.target.value } }))}><MenuItem value="" disabled>Select level</MenuItem><MenuItem value="none">None observed</MenuItem><MenuItem value="mild">Mild</MenuItem><MenuItem value="moderate">Moderate</MenuItem><MenuItem value="high">High</MenuItem><MenuItem value="not_applicable">Not applicable</MenuItem></Select></FormControl>
                  <TextField size="small" label="Evidence / notes" value={assessmentAnswers[criterion.id]?.notes || ''} onChange={(event) => setAssessmentAnswers((current) => ({ ...current, [criterion.id]: { ...current[criterion.id], notes: event.target.value } }))} inputProps={{ maxLength: 1000 }} />
                </Stack>
              </Card>)}
              <TextField label="Overall reviewer notes" multiline minRows={2} value={assessmentNotes} onChange={(event) => setAssessmentNotes(event.target.value)} inputProps={{ maxLength: 2000 }} />
            </Stack>
          </DialogContent>
          <DialogActions sx={{ px: 3, pb: 2.5 }}>
            <Button onClick={() => setAssessmentTarget(null)} disabled={loading}>Cancel</Button>
            <Button type="submit" variant="contained" disabled={loading || assessmentCriteria.length === 0 || assessmentCriteria.some((criterion) => !assessmentAnswers[criterion.id]?.level)}>Save assessment</Button>
          </DialogActions>
        </Box>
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
