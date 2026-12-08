'use client';

import { useCallback, useEffect, useState } from 'react';
import Alert from '@mui/material/Alert';
import Button from '@mui/material/Button';
import Card from '@mui/material/Card';
import Chip from '@mui/material/Chip';
import Dialog from '@mui/material/Dialog';
import DialogActions from '@mui/material/DialogActions';
import DialogContent from '@mui/material/DialogContent';
import DialogTitle from '@mui/material/DialogTitle';
import FormControlLabel from '@mui/material/FormControlLabel';
import Stack from '@mui/material/Stack';
import Switch from '@mui/material/Switch';
import Table from '@mui/material/Table';
import TableBody from '@mui/material/TableBody';
import TableCell from '@mui/material/TableCell';
import TableContainer from '@mui/material/TableContainer';
import TableHead from '@mui/material/TableHead';
import TablePagination from '@mui/material/TablePagination';
import TableRow from '@mui/material/TableRow';
import TextField from '@mui/material/TextField';
import Typography from '@mui/material/Typography';

import { DashboardContent } from 'src/layouts/dashboard';
import { useAuthContext } from 'src/auth/hooks';
import { hasPermission } from 'src/features/rbac/permissions';
import { RbacPageHeader } from 'src/features/rbac/components/RbacPageHeader';
import { cmsFaqsApi } from './cmsFaqs.api';

const emptyForm = { question: '', question_bn: '', answer: '', answer_bn: '', publish_status: true, reason: '' };
const getError = (error) => error.response?.data?.message || 'The FAQ workflow could not be completed.';
const timestamp = (value) => value ? new Date(`${value.replace(' ', 'T').replace(/Z$/, '')}Z`).toLocaleString() : '—';

export function CmsFaqsPage() {
  const { user } = useAuthContext();
  const canView = hasPermission(user, 'cms.faqs.view') || hasPermission(user, 'cms.faqs.manage') || hasPermission(user, 'cms.faqs.approve');
  const canManage = hasPermission(user, 'cms.faqs.manage');
  const canApprove = hasPermission(user, 'cms.faqs.approve');
  const [faqs, setFaqs] = useState([]);
  const [revisions, setRevisions] = useState([]);
  const [faqPage, setFaqPage] = useState(0);
  const [revisionPage, setRevisionPage] = useState(0);
  const [faqTotal, setFaqTotal] = useState(0);
  const [revisionTotal, setRevisionTotal] = useState(0);
  const [search, setSearch] = useState('');
  const [appliedSearch, setAppliedSearch] = useState('');
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');
  const [editorOpen, setEditorOpen] = useState(false);
  const [form, setForm] = useState(emptyForm);
  const [faqPublicId, setFaqPublicId] = useState(null);
  const [revisionId, setRevisionId] = useState(null);
  const [review, setReview] = useState(null);
  const [restoreTarget, setRestoreTarget] = useState(null);
  const [restoreReason, setRestoreReason] = useState('');
  const [restoring, setRestoring] = useState(false);

  const load = useCallback(async () => {
    if (!canView) return;
    setLoading(true); setError('');
    try {
      const [faqResult, revisionResult] = await Promise.all([
        cmsFaqsApi.faqs({ page: faqPage + 1, per_page: 10, search: appliedSearch || undefined }),
        cmsFaqsApi.revisions({ page: revisionPage + 1, per_page: 10, search: appliedSearch || undefined }),
      ]);
      setFaqs(faqResult.data || []); setFaqTotal(faqResult.total || 0);
      setRevisions(revisionResult.data || []); setRevisionTotal(revisionResult.total || 0);
    } catch (cause) { setError(getError(cause)); }
    finally { setLoading(false); }
  }, [appliedSearch, canView, faqPage, revisionPage]);

  useEffect(() => { load(); }, [load]);

  const openCreate = () => {
    setFaqPublicId(null); setRevisionId(null); setForm(emptyForm); setEditorOpen(true); setError('');
  };

  const openFaq = (faq) => {
    setFaqPublicId(faq.public_id); setRevisionId(null);
    setForm({ question: faq.question || '', question_bn: faq.question_bn || '', answer: faq.answer || '', answer_bn: faq.answer_bn || '', publish_status: faq.status, reason: '' });
    setEditorOpen(true); setError('');
  };

  const openRevision = (revision) => {
    setFaqPublicId(revision.faq_public_id); setRevisionId(revision.id);
    setForm({ question: revision.question || '', question_bn: revision.question_bn || '', answer: revision.answer || '', answer_bn: revision.answer_bn || '', publish_status: revision.publish_status, reason: '' });
    setEditorOpen(true); setError('');
  };

  const saveDraft = async (event) => {
    event.preventDefault(); setError(''); setNotice('');
    const payload = { ...form, reason: form.reason.trim() };
    try {
      if (revisionId) await cmsFaqsApi.updateRevision(revisionId, payload);
      else await cmsFaqsApi.createRevision({ ...payload, operation: faqPublicId ? 'update' : 'create', faq_public_id: faqPublicId });
      setEditorOpen(false); setNotice('FAQ draft saved. Submit it for independent review before it appears on the customer site.'); await load();
    } catch (cause) { setError(getError(cause)); }
  };

  const submitRevision = async (revision) => {
    try { await cmsFaqsApi.submit(revision.id); setNotice('FAQ revision submitted for review.'); await load(); }
    catch (cause) { setError(getError(cause)); }
  };

  const restoreRevision = async (event) => {
    event.preventDefault();
    if (!restoreTarget) return;
    setRestoring(true); setError('');
    try {
      await cmsFaqsApi.restoreAsDraft(restoreTarget.id, { reason: restoreReason.trim() });
      setRestoreTarget(null); setRestoreReason('');
      setNotice('A new FAQ draft was created from that published version. The live FAQ is unchanged until independent approval.');
      if (revisionPage === 0) await load();
      else setRevisionPage(0);
    } catch (cause) { setError(getError(cause)); }
    finally { setRestoring(false); }
  };

  const decide = async (event) => {
    event.preventDefault(); if (!review) return;
    try {
      if (review.decision === 'approve') await cmsFaqsApi.approve(review.id, { review_note: review.note || undefined });
      else await cmsFaqsApi.reject(review.id, { review_note: review.note });
      setReview(null); setNotice(review.decision === 'approve' ? 'FAQ revision approved and published.' : 'FAQ revision rejected with reviewer feedback.'); await load();
    } catch (cause) { setError(getError(cause)); }
  };

  return (
    <DashboardContent>
      <RbacPageHeader title="FAQ content" description="Manage bilingual customer FAQs through audited drafts and independent publication review." />
      <Stack spacing={2}>
        {error && <Alert severity="error">{error}</Alert>}{notice && <Alert severity="success">{notice}</Alert>}
        {!canView ? <Alert severity="warning">You do not have permission to view FAQ content.</Alert> : <>
          <Card sx={{ p: 2.5 }}>
            <Stack direction={{ xs: 'column', sm: 'row' }} justifyContent="space-between" spacing={2} sx={{ mb: 2 }}>
              <div><Typography variant="h6">Published FAQ records</Typography><Typography variant="body2" color="text.secondary">Only approved active entries appear on the public FAQ page.</Typography></div>
              <Stack direction="row" spacing={1}><TextField size="small" label="Search questions" value={search} onChange={(event) => setSearch(event.target.value)} onKeyDown={(event) => { if (event.key === 'Enter') { setFaqPage(0); setRevisionPage(0); setAppliedSearch(search.trim()); } }} /><Button variant="outlined" onClick={() => { setFaqPage(0); setRevisionPage(0); setAppliedSearch(search.trim()); }}>Search</Button>{canManage && <Button variant="contained" onClick={openCreate}>Create FAQ</Button>}</Stack>
            </Stack>
            {loading ? <Typography color="text.secondary">Loading FAQ records…</Typography> : faqs.length === 0 ? <Alert severity="info">No FAQ records match this search.</Alert> : <TableContainer><Table size="small"><TableHead><TableRow><TableCell>Question · English</TableCell><TableCell>Question · Bangla</TableCell><TableCell>Status</TableCell><TableCell>Updated</TableCell><TableCell align="right">Action</TableCell></TableRow></TableHead><TableBody>{faqs.map((faq) => <TableRow key={faq.public_id}><TableCell>{faq.question}</TableCell><TableCell>{faq.question_bn || '—'}</TableCell><TableCell><Chip size="small" label={faq.status ? 'Active' : 'Inactive'} color={faq.status ? 'success' : 'default'} /></TableCell><TableCell>{timestamp(faq.updated_at)}</TableCell><TableCell align="right">{canManage && <Button size="small" onClick={() => openFaq(faq)}>Propose edit</Button>}</TableCell></TableRow>)}</TableBody></Table></TableContainer>}
            <TablePagination component="div" count={faqTotal} page={faqPage} onPageChange={(_, value) => setFaqPage(value)} rowsPerPage={10} rowsPerPageOptions={[10]} />
          </Card>
          <Card sx={{ p: 2.5 }}>
            <Typography variant="h6" sx={{ mb: 2 }}>Editorial revisions</Typography>
            {revisions.length === 0 ? <Alert severity="info">No FAQ revisions are waiting in the editorial history.</Alert> : <TableContainer><Table size="small"><TableHead><TableRow><TableCell>Question</TableCell><TableCell>Change</TableCell><TableCell>Status</TableCell><TableCell>Submitted by</TableCell><TableCell>Reason / review note</TableCell><TableCell align="right">Action</TableCell></TableRow></TableHead><TableBody>{revisions.map((revision) => <TableRow key={revision.id}><TableCell>{revision.question}</TableCell><TableCell>{revision.operation}</TableCell><TableCell><Chip size="small" label={revision.status.replaceAll('_', ' ')} color={revision.status === 'published' ? 'success' : revision.status === 'rejected' ? 'error' : 'default'} /></TableCell><TableCell>{revision.submitter || 'Draft'}</TableCell><TableCell>{revision.review_note || revision.change_reason}</TableCell><TableCell align="right">{canManage && ['draft', 'rejected'].includes(revision.status) && <><Button size="small" onClick={() => openRevision(revision)}>Edit</Button><Button size="small" onClick={() => submitRevision(revision)}>Submit</Button></>}{canManage && revision.status === 'published' && revision.faq_public_id && <Button size="small" onClick={() => { setRestoreTarget(revision); setRestoreReason(''); }}>Restore as draft</Button>}{canApprove && revision.status === 'pending_approval' && <><Button size="small" color="error" onClick={() => setReview({ id: revision.id, decision: 'reject', note: '' })}>Reject</Button><Button size="small" color="success" onClick={() => setReview({ id: revision.id, decision: 'approve', note: '' })}>Approve</Button></>}</TableCell></TableRow>)}</TableBody></Table></TableContainer>}
            <TablePagination component="div" count={revisionTotal} page={revisionPage} onPageChange={(_, value) => setRevisionPage(value)} rowsPerPage={10} rowsPerPageOptions={[10]} />
          </Card>
        </>}
      </Stack>

      <Dialog open={editorOpen} onClose={() => setEditorOpen(false)} fullWidth maxWidth="md"><form onSubmit={saveDraft}><DialogTitle>{revisionId ? 'Edit FAQ draft' : faqPublicId ? 'Propose FAQ revision' : 'Create FAQ draft'}</DialogTitle><DialogContent><Stack spacing={2} sx={{ pt: 1 }}>
        <Alert severity="info">Saving creates an editorial draft. A different authorized reviewer must approve it before publication.</Alert>
        <TextField required label="Question · English" value={form.question} onChange={(event) => setForm({ ...form, question: event.target.value })} inputProps={{ maxLength: 255 }} />
        <TextField label="Question · Bangla" value={form.question_bn} onChange={(event) => setForm({ ...form, question_bn: event.target.value })} inputProps={{ maxLength: 255 }} />
        <TextField required multiline minRows={4} label="Answer · English (HTML supported; sanitized on save)" value={form.answer} onChange={(event) => setForm({ ...form, answer: event.target.value })} />
        <TextField multiline minRows={4} label="Answer · Bangla (HTML supported; sanitized on save)" value={form.answer_bn} onChange={(event) => setForm({ ...form, answer_bn: event.target.value })} />
        <FormControlLabel control={<Switch checked={form.publish_status} onChange={(event) => setForm({ ...form, publish_status: event.target.checked })} />} label="Active after approval" />
        <TextField required multiline minRows={2} label="Change reason" value={form.reason} onChange={(event) => setForm({ ...form, reason: event.target.value })} inputProps={{ maxLength: 1000 }} />
      </Stack></DialogContent><DialogActions><Button onClick={() => setEditorOpen(false)}>Cancel</Button><Button type="submit" variant="contained">Save draft</Button></DialogActions></form></Dialog>
      <Dialog open={Boolean(restoreTarget)} onClose={() => !restoring && setRestoreTarget(null)} fullWidth maxWidth="sm"><form onSubmit={restoreRevision}><DialogTitle>Restore published FAQ version</DialogTitle><DialogContent><Stack spacing={2} sx={{ pt: 1 }}><Alert severity="info">This copies the selected historical text into a new draft. The published FAQ stays unchanged until another reviewer approves the draft.</Alert><Typography variant="body2">Restore “{restoreTarget?.question}” as a draft?</Typography><TextField required fullWidth multiline minRows={2} label="Restoration reason" value={restoreReason} onChange={(event) => setRestoreReason(event.target.value)} inputProps={{ minLength: 5, maxLength: 1000 }} /></Stack></DialogContent><DialogActions><Button onClick={() => setRestoreTarget(null)} disabled={restoring}>Cancel</Button><Button type="submit" variant="contained" disabled={restoring || restoreReason.trim().length < 5}>Create draft</Button></DialogActions></form></Dialog>
      <Dialog open={Boolean(review)} onClose={() => setReview(null)} fullWidth maxWidth="sm"><form onSubmit={decide}><DialogTitle>{review?.decision === 'approve' ? 'Approve and publish FAQ' : 'Reject FAQ revision'}</DialogTitle><DialogContent><TextField required={review?.decision === 'reject'} fullWidth multiline minRows={2} sx={{ mt: 1 }} label={review?.decision === 'reject' ? 'Required reviewer feedback' : 'Reviewer note (optional)'} value={review?.note || ''} onChange={(event) => setReview({ ...review, note: event.target.value })} inputProps={{ maxLength: 1000 }} /></DialogContent><DialogActions><Button onClick={() => setReview(null)}>Cancel</Button><Button type="submit" variant="contained">Confirm</Button></DialogActions></form></Dialog>
    </DashboardContent>
  );
}
