'use client';

import { z as zod } from 'zod';
import { useCallback, useEffect, useState } from 'react';
import { useForm } from 'react-hook-form';
import { zodResolver } from '@hookform/resolvers/zod';
import Alert from '@mui/material/Alert';
import Button from '@mui/material/Button';
import Card from '@mui/material/Card';
import Dialog from '@mui/material/Dialog';
import DialogActions from '@mui/material/DialogActions';
import DialogContent from '@mui/material/DialogContent';
import DialogTitle from '@mui/material/DialogTitle';
import Stack from '@mui/material/Stack';
import Table from '@mui/material/Table';
import TableBody from '@mui/material/TableBody';
import TableCell from '@mui/material/TableCell';
import TableContainer from '@mui/material/TableContainer';
import TableHead from '@mui/material/TableHead';
import TablePagination from '@mui/material/TablePagination';
import TableRow from '@mui/material/TableRow';
import Typography from '@mui/material/Typography';

import { CONFIG } from 'src/config-global';
import { Form, Field } from 'src/components/hook-form';

import { DashboardContent } from 'src/layouts/dashboard';
import { useAuthContext } from 'src/auth/hooks';
import { PERMISSIONS, hasPermission } from 'src/features/rbac/permissions';
import { RbacPageHeader } from 'src/features/rbac/components/RbacPageHeader';
import { StatusChip, ActionButton } from 'src/components/status';
import { TableSkeletonRows } from 'src/components/skeletons';
import { useAppDispatch, useAppSelector } from 'src/store/hooks';
import {
  approveCmsBlogRevision,
  createCmsBlogRevision,
  fetchCmsBlogDetail,
  fetchCmsBlogRevisionDetail,
  fetchCmsBlogRevisions,
  fetchCmsBlogs,
  rejectCmsBlogRevision,
  selectCms,
  submitCmsBlogRevision,
  updateCmsBlogRevision,
} from 'src/store/slices/cmsSlice';
import { RowActionsMenu } from 'src/components/row-actions-menu';

const DEFAULT_AUTHOR_NAME = CONFIG.site.name ? `${CONFIG.site.name} Editorial` : 'Editorial';
const emptyForm = { title: '', title_bn: '', slug: '', summary: '', summary_bn: '', content: '', content_bn: '', seo_title: '', seo_title_bn: '', seo_description: '', seo_description_bn: '', image_url: '', category: 'General', category_bn: '', tags: '', tags_bn: '', author_name: DEFAULT_AUTHOR_NAME, author_avatar: '', reading_time: 5, is_featured: false, publish_status: true, reason: '' };
const BlogDraftSchema = zod.object({
  title: zod.string().trim().min(1, 'Title (English) is required.').max(255),
  title_bn: zod.string().max(255).optional().default(''),
  slug: zod.string().trim().min(1, 'URL slug is required.').max(255),
  summary: zod.string().optional().default(''),
  summary_bn: zod.string().optional().default(''),
  seo_title: zod.string().max(255).optional().default(''),
  seo_title_bn: zod.string().max(255).optional().default(''),
  seo_description: zod.string().max(500).optional().default(''),
  seo_description_bn: zod.string().max(500).optional().default(''),
  content: zod.string().trim().min(1, 'Article content (English) is required.'),
  content_bn: zod.string().optional().default(''),
  image_url: zod.string().optional().default(''),
  category: zod.string().optional().default('General'),
  category_bn: zod.string().optional().default(''),
  tags: zod.string().optional().default(''),
  tags_bn: zod.string().optional().default(''),
  author_name: zod.string().trim().min(1, 'Author name is required.'),
  author_avatar: zod.string().optional().default(''),
  reading_time: zod.coerce.number().int().min(1, 'Reading time must be at least 1 minute.').max(600, 'Reading time cannot exceed 600 minutes.'),
  is_featured: zod.boolean().default(false),
  publish_status: zod.boolean().default(true),
  reason: zod.string().trim().min(5, 'Change reason must be at least 5 characters.').max(1000),
});
const ReviewSchema = zod.object({
  note: zod.string().max(1000).optional().default(''),
});
const errorText = (error) => (typeof error === 'string' ? error : error?.response?.data?.message || error?.message || 'The blog workflow could not be completed.');
const tagsText = (tags) => Array.isArray(tags) ? tags.join(', ') : '';
const toForm = (record) => ({
  title: record.title || '', title_bn: record.title_bn || '', slug: record.slug || '',
  summary: record.summary || '', summary_bn: record.summary_bn || '', content: record.content || '', content_bn: record.content_bn || '',
  seo_title: record.seo_title || '', seo_title_bn: record.seo_title_bn || '',
  seo_description: record.seo_description || '', seo_description_bn: record.seo_description_bn || '',
  image_url: record.image_url || '', category: record.category || 'General', category_bn: record.category_bn || '',
  tags: tagsText(record.tags), tags_bn: tagsText(record.tags_bn), author_name: record.author_name || DEFAULT_AUTHOR_NAME,
  author_avatar: record.author_avatar || '', reading_time: Number(record.reading_time || 5),
  is_featured: Boolean(record.is_featured), publish_status: Boolean(record.publish_status ?? record.status), reason: '',
});

export function CmsBlogsPage() {
  const dispatch = useAppDispatch();
  const { data: blogsPayload, loading: blogsLoading, error: blogsError } = useAppSelector((state) => selectCms(state).blogs);
  const { user } = useAuthContext();
  const canView = hasPermission(user, PERMISSIONS.CMS_BLOGS_VIEW) || hasPermission(user, PERMISSIONS.CMS_BLOGS_MANAGE) || hasPermission(user, PERMISSIONS.CMS_BLOGS_APPROVE);
  const canManage = hasPermission(user, PERMISSIONS.CMS_BLOGS_MANAGE);
  const canApprove = hasPermission(user, PERMISSIONS.CMS_BLOGS_APPROVE);
  const [revisions, setRevisions] = useState([]);
  const [revisionTotal, setRevisionTotal] = useState(0);
  const [blogPage, setBlogPage] = useState(0);
  const [revisionPage, setRevisionPage] = useState(0);
  const [appliedSearch, setAppliedSearch] = useState('');
  const [revisionsLoading, setRevisionsLoading] = useState(false);
  const [saving, setSaving] = useState(false);
  const [actionError, setError] = useState('');
  const [notice, setNotice] = useState('');
  const [editorOpen, setEditorOpen] = useState(false);
  const [blogSlug, setBlogSlug] = useState(null);
  const [revisionId, setRevisionId] = useState(null);
  const [review, setReview] = useState(null);
  const blogs = blogsPayload?.data || [];
  const blogTotal = blogsPayload?.total || 0;
  const loading = blogsLoading || revisionsLoading;
  const error = actionError || blogsError;

  const searchMethods = useForm({ defaultValues: { search: '' } });
  const editorMethods = useForm({ resolver: zodResolver(BlogDraftSchema), defaultValues: emptyForm });
  const reviewMethods = useForm({ resolver: zodResolver(ReviewSchema), defaultValues: { note: '' } });

  const load = useCallback(async () => {
    if (!canView) return;
    setRevisionsLoading(true); setError('');
    try {
      const [, revisionResult] = await Promise.all([
        dispatch(fetchCmsBlogs({ page: blogPage + 1, per_page: 10, search: appliedSearch || undefined })),
        dispatch(fetchCmsBlogRevisions({ page: revisionPage + 1, per_page: 10, search: appliedSearch || undefined })).unwrap(),
      ]);
      setRevisions(revisionResult.data || []); setRevisionTotal(revisionResult.total || 0);
    } catch (cause) { setError(errorText(cause)); }
    finally { setRevisionsLoading(false); }
  }, [appliedSearch, blogPage, canView, dispatch, revisionPage]);

  useEffect(() => { load(); }, [load]);

  const openCreate = () => { setBlogSlug(null); setRevisionId(null); editorMethods.reset(emptyForm); setEditorOpen(true); setError(''); };
  const openBlog = async (blog) => {
    try {
      const record = await dispatch(fetchCmsBlogDetail(blog.slug)).unwrap();
      setBlogSlug(record.slug); setRevisionId(null); editorMethods.reset(toForm(record)); setEditorOpen(true); setError('');
    } catch (cause) { setError(errorText(cause)); }
  };
  const openRevision = async (revision) => {
    try {
      const record = await dispatch(fetchCmsBlogRevisionDetail(revision.id)).unwrap();
      setBlogSlug(record.blog_slug || null); setRevisionId(record.id); editorMethods.reset(toForm(record)); setEditorOpen(true); setError('');
    } catch (cause) { setError(errorText(cause)); }
  };

  const saveDraft = editorMethods.handleSubmit(async (data) => {
    setSaving(true); setError(''); setNotice('');
    try {
      const payload = {
        ...data,
        reading_time: Number(data.reading_time),
        tags: (data.tags || '').split(',').map((tag) => tag.trim()).filter(Boolean),
        tags_bn: (data.tags_bn || '').split(',').map((tag) => tag.trim()).filter(Boolean),
        reason: data.reason.trim(),
      };
      if (revisionId) await dispatch(updateCmsBlogRevision({ id: revisionId, payload })).unwrap();
      else await dispatch(createCmsBlogRevision({ ...payload, operation: blogSlug ? 'update' : 'create', ...(blogSlug ? { blog_slug: blogSlug } : {}) })).unwrap();
      setEditorOpen(false); setNotice('Blog draft saved. Submit it for independent publication review.'); await load();
    } catch (cause) { setError(errorText(cause)); }
    finally { setSaving(false); }
  });
  const submitRevision = async (revision) => {
    try { await dispatch(submitCmsBlogRevision(revision.id)).unwrap(); setNotice('Blog revision submitted for independent review.'); await load(); }
    catch (cause) { setError(errorText(cause)); }
  };
  const decide = reviewMethods.handleSubmit(async (data) => {
    if (!review) return;
    const trimmedNote = (data.note || '').trim();
    if (review.decision === 'reject' && !trimmedNote) {
      reviewMethods.setError('note', { message: 'Reviewer feedback is required when rejecting.' });
      return;
    }
    try {
      if (review.decision === 'approve') await dispatch(approveCmsBlogRevision({ id: review.id, payload: { review_note: trimmedNote || undefined } })).unwrap();
      else await dispatch(rejectCmsBlogRevision({ id: review.id, payload: { review_note: trimmedNote } })).unwrap();
      setReview(null); reviewMethods.reset({ note: '' }); setNotice(review.decision === 'approve' ? 'Blog revision published.' : 'Blog revision rejected with reviewer feedback.'); await load();
    } catch (cause) { setError(errorText(cause)); }
  });
  const handleSearch = searchMethods.handleSubmit((data) => {
    setBlogPage(0); setRevisionPage(0); setAppliedSearch((data.search || '').trim());
  });

  return (
    <DashboardContent>
      <RbacPageHeader title="Blog and article CMS" description="Manage English and Bangla articles through audited drafts and independent publication review." />
      <Stack spacing={2}>
        {error && <Alert severity="error">{error}</Alert>}{notice && <Alert severity="success">{notice}</Alert>}
        {!canView ? <Alert severity="warning">You do not have permission to view blog content.</Alert> : <>
          <Card sx={{ p: 2.5 }}>
            <Stack direction={{ xs: 'column', sm: 'row' }} justifyContent="space-between" spacing={2} sx={{ mb: 2 }}>
              <div><Typography variant="h6">Articles</Typography><Typography variant="body2" color="text.secondary">Only approved active articles appear on the customer website.</Typography></div>
              <Form methods={searchMethods} onSubmit={handleSearch}>
                <Stack direction="row" spacing={1}>
                  <Field.Text name="search" size="small" label="Search title or slug" fullWidth={false} />
                  <Button type="submit" variant="outlined">Search</Button>
                  {canManage && <Button variant="contained" onClick={openCreate}>Create article</Button>}
                </Stack>
              </Form>
            </Stack>
            {!loading && blogs.length === 0 ? <Alert severity="info">No articles match this search.</Alert> : <TableContainer><Table size="small"><TableHead><TableRow><TableCell>Article</TableCell><TableCell>Category</TableCell><TableCell>Author</TableCell><TableCell>State</TableCell><TableCell>Updated</TableCell><TableCell align="right">Action</TableCell></TableRow></TableHead><TableBody>{loading ? <TableSkeletonRows columns={6} rows={5} hasAvatar={false} hasAction statusCol={3} /> : blogs.map((blog) => <TableRow key={blog.slug} hover><TableCell><Typography variant="subtitle2">{blog.title}</Typography>{blog.title_bn && <Typography variant="caption" color="text.secondary" display="block">{blog.title_bn}</Typography>}<Typography variant="caption" color="text.secondary">/{blog.slug}</Typography></TableCell><TableCell>{blog.category}</TableCell><TableCell>{blog.author_name}</TableCell><TableCell><StatusChip status={blog.status ? 'published' : 'inactive'} /></TableCell><TableCell>{blog.updated_at ? new Date(blog.updated_at).toLocaleString() : '—'}</TableCell><TableCell align="right"><RowActionsMenu>{canManage && <ActionButton action="edit" onClick={() => openBlog(blog)}>Propose edit</ActionButton>}</RowActionsMenu></TableCell></TableRow>)}</TableBody></Table></TableContainer>}
            <TablePagination component="div" count={blogTotal} page={blogPage} onPageChange={(_, page) => setBlogPage(page)} rowsPerPage={10} rowsPerPageOptions={[10]} />
          </Card>
          <Card sx={{ p: 2.5 }}>
            <Typography variant="h6" sx={{ mb: 2 }}>Editorial revisions</Typography>
            {!loading && revisions.length === 0 ? <Alert severity="info">No blog revisions found.</Alert> : <TableContainer><Table size="small"><TableHead><TableRow><TableCell>Article</TableCell><TableCell>Change</TableCell><TableCell>Status</TableCell><TableCell>Submitted by</TableCell><TableCell>Reason / feedback</TableCell><TableCell align="right">Action</TableCell></TableRow></TableHead><TableBody>{loading ? <TableSkeletonRows columns={6} rows={5} hasAvatar={false} hasAction statusCol={2} /> : revisions.map((revision) => <TableRow key={revision.id} hover><TableCell>{revision.title}<Typography variant="caption" color="text.secondary" display="block">/{revision.blog_slug || revision.slug}</Typography></TableCell><TableCell>{revision.operation}</TableCell><TableCell><StatusChip status={revision.status} /></TableCell><TableCell>{revision.submitter || 'Draft'}</TableCell><TableCell>{revision.review_note || revision.change_reason}</TableCell><TableCell align="right"><RowActionsMenu><Stack direction="row" spacing={0.5} justifyContent="flex-end">{canManage && ['draft', 'rejected'].includes(revision.status) && <><ActionButton action="edit" onClick={() => openRevision(revision)}>Edit</ActionButton><ActionButton action="submit" onClick={() => submitRevision(revision)}>Submit</ActionButton></>}{canApprove && revision.status === 'pending_approval' && <><ActionButton action="reject" onClick={() => { setReview({ id: revision.id, decision: 'reject' }); reviewMethods.reset({ note: '' }); }}>Reject</ActionButton><ActionButton action="approve" onClick={() => { setReview({ id: revision.id, decision: 'approve' }); reviewMethods.reset({ note: '' }); }}>Approve</ActionButton></>}</Stack></RowActionsMenu></TableCell></TableRow>)}</TableBody></Table></TableContainer>}
            <TablePagination component="div" count={revisionTotal} page={revisionPage} onPageChange={(_, page) => setRevisionPage(page)} rowsPerPage={10} rowsPerPageOptions={[10]} />
          </Card>
        </>}
      </Stack>
      <Dialog open={editorOpen} onClose={() => !saving && setEditorOpen(false)} fullWidth maxWidth="lg"><Form methods={editorMethods} onSubmit={saveDraft}><DialogTitle>{revisionId ? 'Edit blog draft' : blogSlug ? 'Propose article edit' : 'Create article'}</DialogTitle><DialogContent><Stack spacing={2} sx={{ pt: 1 }}>
        <Alert severity="info">Saving creates an editorial draft. A different authorized reviewer must approve it before publication. Rich text is sanitized on save.</Alert>
        <Field.Text name="title" label="Title · English *" inputProps={{ maxLength: 255 }} />
        <Field.Text name="title_bn" label="Title · Bangla" inputProps={{ maxLength: 255 }} />
        <Field.Text name="slug" label="URL slug *" inputProps={{ maxLength: 255 }} />
        <Field.Text name="summary" label="Summary · English" multiline minRows={2} />
        <Field.Text name="summary_bn" label="Summary · Bangla" multiline minRows={2} />
        <Typography variant="subtitle2">Search and social metadata · optional</Typography>
        <Field.Text name="seo_title" label="SEO title · English" inputProps={{ maxLength: 255 }} />
        <Field.Text name="seo_title_bn" label="SEO title · Bangla" inputProps={{ maxLength: 255 }} />
        <Field.Text name="seo_description" label="SEO description · English" multiline minRows={2} inputProps={{ maxLength: 500 }} />
        <Field.Text name="seo_description_bn" label="SEO description · Bangla" multiline minRows={2} inputProps={{ maxLength: 500 }} />
        <Field.Text name="content" label="Article content · English (HTML supported) *" multiline minRows={8} />
        <Field.Text name="content_bn" label="Article content · Bangla (HTML supported)" multiline minRows={8} />
        <Stack direction={{ xs: 'column', md: 'row' }} spacing={2}><Field.Text name="image_url" label="Article image URL" /><Field.Text name="category" label="Category · English" /><Field.Text name="category_bn" label="Category · Bangla" /></Stack>
        <Stack direction={{ xs: 'column', md: 'row' }} spacing={2}><Field.Text name="tags" label="Tags · English (comma separated)" /><Field.Text name="tags_bn" label="Tags · Bangla (comma separated)" /></Stack>
        <Stack direction={{ xs: 'column', md: 'row' }} spacing={2}><Field.Text name="author_name" label="Author name *" /><Field.Text name="author_avatar" label="Author avatar URL" /><Field.Text name="reading_time" label="Reading time · minutes" type="number" inputProps={{ min: 1, max: 600 }} /></Stack>
        <Field.Switch name="is_featured" label="Feature this article" />
        <Field.Switch name="publish_status" label="Active after approval" />
        <Field.Text name="reason" label="Change reason *" multiline minRows={2} inputProps={{ minLength: 5, maxLength: 1000 }} />
      </Stack></DialogContent><DialogActions><Button onClick={() => setEditorOpen(false)} disabled={saving}>Cancel</Button><Button type="submit" variant="contained" disabled={saving}>Save draft</Button></DialogActions></Form></Dialog>
      <Dialog open={Boolean(review)} onClose={() => setReview(null)} fullWidth maxWidth="sm"><Form methods={reviewMethods} onSubmit={decide}><DialogTitle>{review?.decision === 'approve' ? 'Approve and publish article' : 'Reject article revision'}</DialogTitle><DialogContent><Field.Text name="note" multiline minRows={2} sx={{ mt: 1 }} label={review?.decision === 'reject' ? 'Required reviewer feedback *' : 'Reviewer note (optional)'} inputProps={{ maxLength: 1000 }} /></DialogContent><DialogActions><Button onClick={() => setReview(null)}>Cancel</Button><Button type="submit" variant="contained">Confirm</Button></DialogActions></Form></Dialog>
    </DashboardContent>
  );
}
