'use client';

import { useCallback, useEffect, useState } from 'react';
import { useUrlTabs } from 'src/hooks/use-url-tabs';
import Alert from '@mui/material/Alert';
import Box from '@mui/material/Box';
import Button from '@mui/material/Button';
import Card from '@mui/material/Card';
import CardContent from '@mui/material/CardContent';
import Chip from '@mui/material/Chip';
import Dialog from '@mui/material/Dialog';
import DialogActions from '@mui/material/DialogActions';
import DialogContent from '@mui/material/DialogContent';
import DialogTitle from '@mui/material/DialogTitle';
import Grid from '@mui/material/Grid';
import Skeleton from '@mui/material/Skeleton';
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
import TextField from '@mui/material/TextField';
import Typography from '@mui/material/Typography';
import { DashboardContent } from 'src/layouts/dashboard';
import { useAuthContext } from 'src/auth/hooks';
import { hasPermission } from 'src/features/rbac/permissions';
import { RbacPageHeader } from 'src/features/rbac/components/RbacPageHeader';
import { cmsPagesApi } from './cmsPages.api';

const emptyDraft = { slug: '', name: '', name_bn: '', description: '', description_bn: '', reason: '' };
const getError = (cause) => cause?.response?.data?.message || 'The CMS request could not be completed.';

const CMS_PAGE_TABS = ['published', 'revisions'];

export function CmsPagesPage() {
  const { user } = useAuthContext();
  const canView = hasPermission(user, 'cms.pages.view');
  const canManage = hasPermission(user, 'cms.pages.manage');
  const canApprove = hasPermission(user, 'cms.pages.approve');
  const { value: tab, onChange: handleTabChange } = useUrlTabs(CMS_PAGE_TABS, 'published');
  const [pages, setPages] = useState([]);
  const [revisions, setRevisions] = useState([]);
  const [pageMeta, setPageMeta] = useState({ page: 1, last_page: 1, total: 0 });
  const [revisionMeta, setRevisionMeta] = useState({ page: 1, last_page: 1, total: 0 });
  const [pageIndex, setPageIndex] = useState(0);
  const [revisionIndex, setRevisionIndex] = useState(0);
  const [search, setSearch] = useState('');
  const [appliedSearch, setAppliedSearch] = useState('');
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');
  const [editorOpen, setEditorOpen] = useState(false);
  const [draft, setDraft] = useState(emptyDraft);
  const [pageSlug, setPageSlug] = useState(null);
  const [operation, setOperation] = useState('create');
  const [revisionId, setRevisionId] = useState(null);
  const [saving, setSaving] = useState(false);
  const [rejecting, setRejecting] = useState(null);
  const [reviewNote, setReviewNote] = useState('');

  const load = useCallback(async () => {
    if (!canView) return;
    setLoading(true);
    setError('');
    try {
      const [pageResult, revisionResult] = await Promise.all([
        cmsPagesApi.pages({ page: pageIndex + 1, per_page: 10, search: appliedSearch || undefined }),
        cmsPagesApi.revisions({ page: revisionIndex + 1, per_page: 10, search: appliedSearch || undefined }),
      ]);
      setPages(pageResult.data || []);
      setRevisions(revisionResult.data || []);
      setPageMeta({ page: pageResult.current_page || 1, last_page: pageResult.last_page || 1, total: pageResult.total || 0 });
      setRevisionMeta({ page: revisionResult.current_page || 1, last_page: revisionResult.last_page || 1, total: revisionResult.total || 0 });
    } catch (cause) {
      setError(getError(cause));
    } finally {
      setLoading(false);
    }
  }, [appliedSearch, canView, pageIndex, revisionIndex]);

  useEffect(() => { load(); }, [load]);

  const openNew = async (page = null) => {
    let content = page;
    if (page) {
      try {
        content = await cmsPagesApi.page(page.slug);
      } catch (cause) {
        setError(getError(cause));
        return;
      }
    }
    setPageSlug(page?.slug ?? null);
    setOperation(page ? 'update' : 'create');
    setRevisionId(null);
    setDraft({
      ...emptyDraft,
      slug: content?.slug || '', name: content?.name || '', name_bn: content?.name_bn || '',
      description: content?.description || '', description_bn: content?.description_bn || '',
    });
    setEditorOpen(true);
    setError('');
  };

  const editRevision = (revision) => {
    setPageSlug(revision.page_slug);
    setOperation(revision.operation);
    setRevisionId(revision.id);
    setDraft({ slug: revision.slug || '', name: revision.name || '', name_bn: revision.name_bn || '', description: revision.description || '', description_bn: revision.description_bn || '', reason: '' });
    setEditorOpen(true);
    setError('');
  };

  const saveDraft = async () => {
    setSaving(true);
    setError('');
    try {
      const payload = { ...draft, reason: draft.reason.trim() };
      const response = revisionId
        ? await cmsPagesApi.updateRevision(revisionId, payload)
        : await cmsPagesApi.createRevision({ ...payload, operation, ...(pageSlug ? { page_slug: pageSlug } : {}) });
      const savedId = response?.id || revisionId;
      setRevisionId(savedId);
      setDraft((current) => ({ ...current, reason: '' }));
      setNotice('Draft saved. Published page content remains unchanged until an independent reviewer approves it.');
      setEditorOpen(false);
      await load();
    } catch (cause) {
      setError(cause?.response?.data?.errors ? Object.values(cause.response.data.errors).flat().join(' ') : getError(cause));
    } finally {
      setSaving(false);
    }
  };

  const submitRevision = async (id) => {
    setError('');
    try {
      await cmsPagesApi.submit(id);
      setNotice('Revision submitted for independent approval.');
      await load();
    } catch (cause) { setError(getError(cause)); }
  };

  const approveRevision = async (id) => {
    setError('');
    try {
      await cmsPagesApi.approve(id, { review_note: reviewNote.trim() || null });
      setRejecting(null);
      setReviewNote('');
      setNotice('Revision approved and published.');
      await load();
    } catch (cause) { setError(getError(cause)); }
  };

  const rejectRevision = async () => {
    if (!rejecting || reviewNote.trim().length < 5) return;
    setError('');
    try {
      await cmsPagesApi.reject(rejecting.id, { review_note: reviewNote.trim() });
      setRejecting(null);
      setReviewNote('');
      setNotice('Revision rejected with reviewer feedback.');
      await load();
    } catch (cause) { setError(getError(cause)); }
  };

  if (!canView) return <DashboardContent><Alert severity="error">You do not have permission to view CMS pages.</Alert></DashboardContent>;

  return (
    <DashboardContent>
      <RbacPageHeader title="Static pages" description="Manage English and Bangla policy pages through draft, independent review, and atomic publication." action={canManage ? <Button variant="contained" onClick={() => openNew()}>Create page draft</Button> : null} />
      {error && <Alert severity="error" sx={{ mb: 2 }}>{error}</Alert>}
      {notice && <Alert severity="success" sx={{ mb: 2 }}>{notice}</Alert>}
      <Card>
        <CardContent>
          <Stack direction={{ xs: 'column', sm: 'row' }} spacing={2} sx={{ mb: 2 }}>
            <TextField fullWidth size="small" label="Search title or slug" value={search} onChange={(event) => setSearch(event.target.value)} onKeyDown={(event) => { if (event.key === 'Enter') { setPageIndex(0); setRevisionIndex(0); setAppliedSearch(search.trim()); } }} />
            <Button variant="outlined" onClick={() => { setPageIndex(0); setRevisionIndex(0); setAppliedSearch(search.trim()); }}>Search</Button>
          </Stack>
          <Tabs value={tab} onChange={handleTabChange} sx={{ mb: 2 }}>
            <Tab value="published" label={`Published pages (${pageMeta.total})`} />
            <Tab value="revisions" label={`Revisions (${revisionMeta.total})`} />
          </Tabs>
          {loading ? <Stack spacing={1}>{[1, 2, 3, 4].map((value) => <Skeleton key={value} height={52} />)}</Stack> : tab === 'published' ? (
            <TableContainer>
              <Table size="small">
                <TableHead><TableRow><TableCell>Page</TableCell><TableCell>Slug</TableCell><TableCell>Status</TableCell><TableCell>Updated</TableCell><TableCell align="right">Action</TableCell></TableRow></TableHead>
                <TableBody>
                  {pages.map((page) => <TableRow key={page.slug} hover>
                    <TableCell><Typography variant="subtitle2">{page.name}</Typography><Typography variant="caption" color="text.secondary">{page.name_bn || 'Bangla title not set'}</Typography></TableCell>
                    <TableCell>{page.slug}</TableCell><TableCell><Chip size="small" color={page.status ? 'success' : 'default'} label={page.status ? 'Published' : 'Inactive'} /></TableCell><TableCell>{page.updated_at ? new Date(page.updated_at).toLocaleString() : '—'}</TableCell>
                    <TableCell align="right">{canManage && page.status && <Button size="small" onClick={() => openNew(page)}>Create revision</Button>}</TableCell>
                  </TableRow>)}
                  {!pages.length && <TableRow><TableCell colSpan={5} align="center">No pages found.</TableCell></TableRow>}
                </TableBody>
              </Table>
              <TablePagination component="div" count={pageMeta.total} page={pageIndex} rowsPerPage={10} onPageChange={(_, value) => setPageIndex(value)} rowsPerPageOptions={[10]} />
            </TableContainer>
          ) : (
            <TableContainer>
              <Table size="small">
                <TableHead><TableRow><TableCell>Revision</TableCell><TableCell>Operation</TableCell><TableCell>Status</TableCell><TableCell>Reason</TableCell><TableCell align="right">Actions</TableCell></TableRow></TableHead>
                <TableBody>
                  {revisions.map((revision) => <TableRow key={revision.id} hover>
                    <TableCell><Typography variant="subtitle2">{revision.name}</Typography><Typography variant="caption" color="text.secondary">/{revision.slug}</Typography></TableCell>
                    <TableCell>{revision.operation}</TableCell><TableCell><Chip size="small" label={revision.status.replaceAll('_', ' ')} color={revision.status === 'pending_approval' ? 'warning' : revision.status === 'approved' ? 'success' : 'default'} /></TableCell><TableCell>{revision.change_reason}</TableCell>
                    <TableCell align="right"><Stack direction="row" spacing={1} justifyContent="flex-end">
                      {canManage && ['draft', 'rejected'].includes(revision.status) && <><Button size="small" onClick={() => editRevision(revision)}>Edit</Button><Button size="small" onClick={() => submitRevision(revision.id)}>Submit</Button></>}
                      {canApprove && revision.status === 'pending_approval' && <><Button size="small" color="error" onClick={() => { setRejecting(revision); setReviewNote(''); }}>Reject</Button><Button size="small" variant="contained" onClick={() => approveRevision(revision.id)}>Approve & publish</Button></>}
                    </Stack></TableCell>
                  </TableRow>)}
                  {!revisions.length && <TableRow><TableCell colSpan={5} align="center">No revisions found.</TableCell></TableRow>}
                </TableBody>
              </Table>
              <TablePagination component="div" count={revisionMeta.total} page={revisionIndex} rowsPerPage={10} onPageChange={(_, value) => setRevisionIndex(value)} rowsPerPageOptions={[10]} />
            </TableContainer>
          )}
        </CardContent>
      </Card>

      <Dialog open={editorOpen} onClose={() => !saving && setEditorOpen(false)} fullWidth maxWidth="md">
        <DialogTitle>{revisionId ? 'Edit page draft' : operation === 'create' ? 'Create page draft' : 'Create page revision'}</DialogTitle>
        <DialogContent dividers>
          <Alert severity="info" sx={{ mb: 2 }}>Changes stay in draft until another authorized administrator approves them. HTML is sanitized before public delivery.</Alert>
          <Grid container spacing={2}>
            <Grid item xs={12} md={6}><TextField fullWidth required label="URL slug" value={draft.slug} disabled={Boolean(pageSlug)} onChange={(event) => setDraft({ ...draft, slug: event.target.value })} helperText={pageSlug ? 'Slugs stay stable so existing visitor links continue to work.' : 'Lowercase English letters, numbers, and hyphens.'} /></Grid>
            <Grid item xs={12} md={6}><TextField fullWidth required label="Title (English)" value={draft.name} onChange={(event) => setDraft({ ...draft, name: event.target.value })} /></Grid>
            <Grid item xs={12}><TextField fullWidth label="Title (Bangla)" value={draft.name_bn} onChange={(event) => setDraft({ ...draft, name_bn: event.target.value })} /></Grid>
            <Grid item xs={12}><TextField fullWidth required multiline minRows={6} label="Page content (English HTML)" value={draft.description} onChange={(event) => setDraft({ ...draft, description: event.target.value })} /></Grid>
            <Grid item xs={12}><TextField fullWidth multiline minRows={6} label="Page content (Bangla HTML)" value={draft.description_bn} onChange={(event) => setDraft({ ...draft, description_bn: event.target.value })} /></Grid>
            <Grid item xs={12}><TextField fullWidth required multiline minRows={2} label="Reason for change" value={draft.reason} onChange={(event) => setDraft({ ...draft, reason: event.target.value })} /></Grid>
          </Grid>
        </DialogContent>
        <DialogActions><Button onClick={() => setEditorOpen(false)} disabled={saving}>Cancel</Button><Button variant="contained" onClick={saveDraft} disabled={saving || draft.reason.trim().length < 5 || !draft.slug || !draft.name || !draft.description}>{saving ? 'Saving…' : 'Save draft'}</Button></DialogActions>
      </Dialog>

      <Dialog open={Boolean(rejecting)} onClose={() => setRejecting(null)} fullWidth maxWidth="sm">
        <DialogTitle>Reject page revision</DialogTitle>
        <DialogContent><TextField autoFocus fullWidth required multiline minRows={3} sx={{ mt: 1 }} label="Reviewer feedback" value={reviewNote} onChange={(event) => setReviewNote(event.target.value)} /></DialogContent>
        <DialogActions><Button onClick={() => setRejecting(null)}>Cancel</Button><Button color="error" onClick={rejectRevision} disabled={reviewNote.trim().length < 5}>Reject revision</Button></DialogActions>
      </Dialog>
    </DashboardContent>
  );
}
