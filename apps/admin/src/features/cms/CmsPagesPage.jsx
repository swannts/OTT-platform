'use client';

import { z as zod } from 'zod';
import { useCallback, useEffect, useState } from 'react';
import { useForm } from 'react-hook-form';
import { zodResolver } from '@hookform/resolvers/zod';
import { useUrlTabs } from 'src/hooks/use-url-tabs';
import Alert from '@mui/material/Alert';
import Button from '@mui/material/Button';
import Card from '@mui/material/Card';
import CardContent from '@mui/material/CardContent';
import Dialog from '@mui/material/Dialog';
import DialogActions from '@mui/material/DialogActions';
import DialogContent from '@mui/material/DialogContent';
import DialogTitle from '@mui/material/DialogTitle';
import Grid from '@mui/material/Grid';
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
import Typography from '@mui/material/Typography';
import { Form, Field } from 'src/components/hook-form';
import { DashboardContent } from 'src/layouts/dashboard';
import { useAuthContext } from 'src/auth/hooks';
import { PERMISSIONS, hasPermission } from 'src/features/rbac/permissions';
import { RbacPageHeader } from 'src/features/rbac/components/RbacPageHeader';
import { StatusChip, ActionButton } from 'src/components/status';
import { TableSkeletonRows } from 'src/components/skeletons';
import { useAppDispatch, useAppSelector } from 'src/store/hooks';
import {
  approveCmsPageRevision,
  createCmsPageRevision,
  fetchCmsPageDetail,
  fetchCmsPageRevisions,
  fetchCmsPages,
  rejectCmsPageRevision,
  selectCms,
  submitCmsPageRevision,
  updateCmsPageRevision,
} from 'src/store/slices/cmsSlice';
import { RowActionsMenu } from 'src/components/row-actions-menu';

const emptyDraft = { slug: '', name: '', name_bn: '', description: '', description_bn: '', reason: '' };
const PageDraftSchema = zod.object({
  slug: zod.string().trim().min(1, 'URL slug is required.'),
  name: zod.string().trim().min(1, 'Title (English) is required.'),
  name_bn: zod.string().optional().default(''),
  description: zod.string().trim().min(1, 'Page content (English HTML) is required.'),
  description_bn: zod.string().optional().default(''),
  reason: zod.string().trim().min(5, 'Reason for change must be at least 5 characters.'),
});
const RejectSchema = zod.object({
  review_note: zod.string().trim().min(5, 'Reviewer feedback must be at least 5 characters.'),
});
const getError = (cause) => (typeof cause === 'string' ? cause : cause?.response?.data?.message || cause?.message || 'The CMS request could not be completed.');

const CMS_PAGE_TABS = ['published', 'revisions'];

export function CmsPagesPage() {
  const dispatch = useAppDispatch();
  const { data: pagesPayload, loading: pagesLoading, error: pagesError } = useAppSelector((state) => selectCms(state).pages);
  const { user } = useAuthContext();
  const canView = hasPermission(user, PERMISSIONS.CMS_PAGES_VIEW);
  const canManage = hasPermission(user, PERMISSIONS.CMS_PAGES_MANAGE);
  const canApprove = hasPermission(user, PERMISSIONS.CMS_PAGES_APPROVE);
  const { value: tab, onChange: handleTabChange } = useUrlTabs('/dashboard/cms/pages', CMS_PAGE_TABS, 'published');
  const [revisions, setRevisions] = useState([]);
  const [revisionMeta, setRevisionMeta] = useState({ page: 1, last_page: 1, total: 0 });
  const [pageIndex, setPageIndex] = useState(0);
  const [revisionIndex, setRevisionIndex] = useState(0);
  const [appliedSearch, setAppliedSearch] = useState('');
  const [revisionsLoading, setRevisionsLoading] = useState(false);
  const [actionError, setError] = useState('');
  const [notice, setNotice] = useState('');
  const [editorOpen, setEditorOpen] = useState(false);
  const [pageSlug, setPageSlug] = useState(null);
  const [operation, setOperation] = useState('create');
  const [revisionId, setRevisionId] = useState(null);
  const [saving, setSaving] = useState(false);
  const [rejecting, setRejecting] = useState(null);
  const pages = pagesPayload?.data || [];
  const pageMeta = {
    page: pagesPayload?.current_page || 1,
    last_page: pagesPayload?.last_page || 1,
    total: pagesPayload?.total || 0,
  };
  const loading = pagesLoading || revisionsLoading;
  const error = actionError || pagesError;

  const searchMethods = useForm({ defaultValues: { search: '' } });
  const editorMethods = useForm({ resolver: zodResolver(PageDraftSchema), defaultValues: emptyDraft });
  const rejectMethods = useForm({ resolver: zodResolver(RejectSchema), defaultValues: { review_note: '' } });

  const load = useCallback(async () => {
    if (!canView) return;
    setRevisionsLoading(true);
    setError('');
    try {
      const [, revisionResult] = await Promise.all([
        dispatch(fetchCmsPages({ page: pageIndex + 1, per_page: 10, search: appliedSearch || undefined })),
        dispatch(fetchCmsPageRevisions({ page: revisionIndex + 1, per_page: 10, search: appliedSearch || undefined })).unwrap(),
      ]);
      setRevisions(revisionResult.data || []);
      setRevisionMeta({ page: revisionResult.current_page || 1, last_page: revisionResult.last_page || 1, total: revisionResult.total || 0 });
    } catch (cause) {
      setError(getError(cause));
    } finally {
      setRevisionsLoading(false);
    }
  }, [appliedSearch, canView, dispatch, pageIndex, revisionIndex]);

  useEffect(() => { load(); }, [load]);

  const openNew = async (page = null) => {
    let content = page;
    if (page) {
      try {
        content = await dispatch(fetchCmsPageDetail(page.slug)).unwrap();
      } catch (cause) {
        setError(getError(cause));
        return;
      }
    }
    setPageSlug(page?.slug ?? null);
    setOperation(page ? 'update' : 'create');
    setRevisionId(null);
    editorMethods.reset({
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
    editorMethods.reset({ slug: revision.slug || '', name: revision.name || '', name_bn: revision.name_bn || '', description: revision.description || '', description_bn: revision.description_bn || '', reason: '' });
    setEditorOpen(true);
    setError('');
  };

  const saveDraft = editorMethods.handleSubmit(async (data) => {
    setSaving(true);
    setError('');
    try {
      const payload = { ...data, reason: data.reason.trim() };
      const response = revisionId
        ? await dispatch(updateCmsPageRevision({ id: revisionId, payload })).unwrap()
        : await dispatch(createCmsPageRevision({ ...payload, operation, ...(pageSlug ? { page_slug: pageSlug } : {}) })).unwrap();
      const savedId = response?.id || revisionId;
      setRevisionId(savedId);
      editorMethods.reset({ ...data, reason: '' });
      setNotice('Draft saved. Published page content remains unchanged until an independent reviewer approves it.');
      setEditorOpen(false);
      await load();
    } catch (cause) {
      setError(cause?.response?.data?.errors ? Object.values(cause.response.data.errors).flat().join(' ') : getError(cause));
    } finally {
      setSaving(false);
    }
  });

  const submitRevision = async (id) => {
    setError('');
    try {
      await dispatch(submitCmsPageRevision(id)).unwrap();
      setNotice('Revision submitted for independent approval.');
      await load();
    } catch (cause) { setError(getError(cause)); }
  };

  const approveRevision = async (id) => {
    setError('');
    try {
      await dispatch(approveCmsPageRevision({ id, payload: { review_note: null } })).unwrap();
      setRejecting(null);
      rejectMethods.reset({ review_note: '' });
      setNotice('Revision approved and published.');
      await load();
    } catch (cause) { setError(getError(cause)); }
  };

  const rejectRevision = rejectMethods.handleSubmit(async (data) => {
    if (!rejecting) return;
    setError('');
    try {
      await dispatch(rejectCmsPageRevision({ id: rejecting.id, payload: { review_note: data.review_note.trim() } })).unwrap();
      setRejecting(null);
      rejectMethods.reset({ review_note: '' });
      setNotice('Revision rejected with reviewer feedback.');
      await load();
    } catch (cause) { setError(getError(cause)); }
  });

  const handleSearch = searchMethods.handleSubmit((data) => {
    setPageIndex(0);
    setRevisionIndex(0);
    setAppliedSearch((data.search || '').trim());
  });

  if (!canView) return <DashboardContent><Alert severity="error">You do not have permission to view CMS pages.</Alert></DashboardContent>;

  return (
    <DashboardContent>
      <RbacPageHeader title="Static pages" description="Manage English and Bangla policy pages through draft, independent review, and atomic publication." action={canManage ? <Button variant="contained" onClick={() => openNew()}>Create page draft</Button> : null} />
      {error && <Alert severity="error" sx={{ mb: 2 }}>{error}</Alert>}
      {notice && <Alert severity="success" sx={{ mb: 2 }}>{notice}</Alert>}
      <Card>
        <CardContent>
          <Form methods={searchMethods} onSubmit={handleSearch}>
            <Stack direction={{ xs: 'column', sm: 'row' }} spacing={2} sx={{ mb: 2 }}>
              <Field.Text name="search" size="small" label="Search title or slug" />
              <Button type="submit" variant="outlined">Search</Button>
            </Stack>
          </Form>
          <Tabs value={tab} onChange={handleTabChange} sx={{ mb: 2 }}>
            <Tab value="published" label={`Published pages (${pageMeta.total})`} />
            <Tab value="revisions" label={`Revisions (${revisionMeta.total})`} />
          </Tabs>
          {tab === 'published' ? (
            <TableContainer>
              <Table size="small">
                <TableHead><TableRow><TableCell>Page</TableCell><TableCell>Slug</TableCell><TableCell>Status</TableCell><TableCell>Updated</TableCell><TableCell align="right">Action</TableCell></TableRow></TableHead>
                <TableBody>
                  {loading ? (
                    <TableSkeletonRows columns={5} rows={5} hasAvatar={false} hasAction statusCol={2} />
                  ) : (
                    <>
                      {pages.map((page) => <TableRow key={page.slug} hover>
                        <TableCell><Typography variant="subtitle2">{page.name}</Typography><Typography variant="caption" color="text.secondary">{page.name_bn || 'Bangla title not set'}</Typography></TableCell>
                        <TableCell>{page.slug}</TableCell><TableCell><StatusChip status={page.status ? 'published' : 'inactive'} /></TableCell><TableCell>{page.updated_at ? new Date(page.updated_at).toLocaleString() : '—'}</TableCell>
                        <TableCell align="right"><RowActionsMenu>{canManage && page.status && <ActionButton action="edit" onClick={() => openNew(page)}>Create revision</ActionButton>}</RowActionsMenu></TableCell>
                      </TableRow>)}
                      {!pages.length && <TableRow><TableCell colSpan={5} align="center">No pages found.</TableCell></TableRow>}
                    </>
                  )}
                </TableBody>
              </Table>
              <TablePagination component="div" count={pageMeta.total} page={pageIndex} rowsPerPage={10} onPageChange={(_, value) => setPageIndex(value)} rowsPerPageOptions={[10]} />
            </TableContainer>
          ) : (
            <TableContainer>
              <Table size="small">
                <TableHead><TableRow><TableCell>Revision</TableCell><TableCell>Operation</TableCell><TableCell>Status</TableCell><TableCell>Reason</TableCell><TableCell align="right">Actions</TableCell></TableRow></TableHead>
                <TableBody>
                  {loading ? (
                    <TableSkeletonRows columns={5} rows={5} hasAvatar={false} hasAction statusCol={2} />
                  ) : (
                    <>
                      {revisions.map((revision) => <TableRow key={revision.id} hover>
                        <TableCell><Typography variant="subtitle2">{revision.name}</Typography><Typography variant="caption" color="text.secondary">/{revision.slug}</Typography></TableCell>
                        <TableCell>{revision.operation}</TableCell><TableCell><StatusChip status={revision.status} /></TableCell><TableCell>{revision.change_reason}</TableCell>
                        <TableCell align="right"><RowActionsMenu><Stack direction="row" spacing={0.5} justifyContent="flex-end">
                          {canManage && ['draft', 'rejected'].includes(revision.status) && <><ActionButton action="edit" onClick={() => editRevision(revision)}>Edit</ActionButton><ActionButton action="submit" onClick={() => submitRevision(revision.id)}>Submit</ActionButton></>}
                          {canApprove && revision.status === 'pending_approval' && <><ActionButton action="reject" onClick={() => { setRejecting(revision); rejectMethods.reset({ review_note: '' }); }}>Reject</ActionButton><ActionButton action="approve" onClick={() => approveRevision(revision.id)}>Approve & publish</ActionButton></>}
                        </Stack></RowActionsMenu></TableCell>
                      </TableRow>)}
                      {!revisions.length && <TableRow><TableCell colSpan={5} align="center">No revisions found.</TableCell></TableRow>}
                    </>
                  )}
                </TableBody>
              </Table>
              <TablePagination component="div" count={revisionMeta.total} page={revisionIndex} rowsPerPage={10} onPageChange={(_, value) => setRevisionIndex(value)} rowsPerPageOptions={[10]} />
            </TableContainer>
          )}
        </CardContent>
      </Card>

      <Dialog open={editorOpen} onClose={() => !saving && setEditorOpen(false)} fullWidth maxWidth="md">
        <Form methods={editorMethods} onSubmit={saveDraft}>
          <DialogTitle>{revisionId ? 'Edit page draft' : operation === 'create' ? 'Create page draft' : 'Create page revision'}</DialogTitle>
          <DialogContent dividers>
            <Alert severity="info" sx={{ mb: 2 }}>Changes stay in draft until another authorized administrator approves them. HTML is sanitized before public delivery.</Alert>
            <Grid container spacing={2}>
              <Grid item xs={12} md={6}><Field.Text name="slug" label="URL slug *" disabled={Boolean(pageSlug)} helperText={pageSlug ? 'Slugs stay stable so existing visitor links continue to work.' : 'Lowercase English letters, numbers, and hyphens.'} /></Grid>
              <Grid item xs={12} md={6}><Field.Text name="name" label="Title (English) *" /></Grid>
              <Grid item xs={12}><Field.Text name="name_bn" label="Title (Bangla)" /></Grid>
              <Grid item xs={12}><Field.Text name="description" multiline minRows={6} label="Page content (English HTML) *" /></Grid>
              <Grid item xs={12}><Field.Text name="description_bn" multiline minRows={6} label="Page content (Bangla HTML)" /></Grid>
              <Grid item xs={12}><Field.Text name="reason" multiline minRows={2} label="Reason for change *" /></Grid>
            </Grid>
          </DialogContent>
          <DialogActions><Button onClick={() => setEditorOpen(false)} disabled={saving}>Cancel</Button><Button type="submit" variant="contained" disabled={saving}>{saving ? 'Saving…' : 'Save draft'}</Button></DialogActions>
        </Form>
      </Dialog>

      <Dialog open={Boolean(rejecting)} onClose={() => setRejecting(null)} fullWidth maxWidth="sm">
        <Form methods={rejectMethods} onSubmit={rejectRevision}>
          <DialogTitle>Reject page revision</DialogTitle>
          <DialogContent><Field.Text name="review_note" autoFocus multiline minRows={3} sx={{ mt: 1 }} label="Reviewer feedback *" /></DialogContent>
          <DialogActions><Button onClick={() => setRejecting(null)}>Cancel</Button><Button type="submit" color="error">Reject revision</Button></DialogActions>
        </Form>
      </Dialog>
    </DashboardContent>
  );
}
