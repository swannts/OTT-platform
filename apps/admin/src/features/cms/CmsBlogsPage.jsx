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
import MenuItem from '@mui/material/MenuItem';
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
import { cmsBlogsApi } from './cmsBlogs.api';

const emptyForm = { title: '', title_bn: '', slug: '', summary: '', summary_bn: '', content: '', content_bn: '', seo_title: '', seo_title_bn: '', seo_description: '', seo_description_bn: '', image_url: '', category: 'General', category_bn: '', tags: '', tags_bn: '', author_name: 'NOOR Editorial', author_avatar: '', reading_time: '5', is_featured: false, publish_status: true, reason: '' };
const errorText = (error) => error.response?.data?.message || 'The blog workflow could not be completed.';
const tagsText = (tags) => Array.isArray(tags) ? tags.join(', ') : '';
const toForm = (record) => ({
  title: record.title || '', title_bn: record.title_bn || '', slug: record.slug || '',
  summary: record.summary || '', summary_bn: record.summary_bn || '', content: record.content || '', content_bn: record.content_bn || '',
  seo_title: record.seo_title || '', seo_title_bn: record.seo_title_bn || '',
  seo_description: record.seo_description || '', seo_description_bn: record.seo_description_bn || '',
  image_url: record.image_url || '', category: record.category || 'General', category_bn: record.category_bn || '',
  tags: tagsText(record.tags), tags_bn: tagsText(record.tags_bn), author_name: record.author_name || 'NOOR Editorial',
  author_avatar: record.author_avatar || '', reading_time: String(record.reading_time || 5),
  is_featured: Boolean(record.is_featured), publish_status: Boolean(record.publish_status ?? record.status), reason: '',
});

export function CmsBlogsPage() {
  const { user } = useAuthContext();
  const canView = hasPermission(user, 'cms.blogs.view') || hasPermission(user, 'cms.blogs.manage') || hasPermission(user, 'cms.blogs.approve');
  const canManage = hasPermission(user, 'cms.blogs.manage');
  const canApprove = hasPermission(user, 'cms.blogs.approve');
  const [blogs, setBlogs] = useState([]);
  const [revisions, setRevisions] = useState([]);
  const [blogTotal, setBlogTotal] = useState(0);
  const [revisionTotal, setRevisionTotal] = useState(0);
  const [blogPage, setBlogPage] = useState(0);
  const [revisionPage, setRevisionPage] = useState(0);
  const [search, setSearch] = useState('');
  const [appliedSearch, setAppliedSearch] = useState('');
  const [loading, setLoading] = useState(false);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');
  const [editorOpen, setEditorOpen] = useState(false);
  const [form, setForm] = useState(emptyForm);
  const [blogSlug, setBlogSlug] = useState(null);
  const [revisionId, setRevisionId] = useState(null);
  const [review, setReview] = useState(null);

  const load = useCallback(async () => {
    if (!canView) return;
    setLoading(true); setError('');
    try {
      const [blogResult, revisionResult] = await Promise.all([
        cmsBlogsApi.blogs({ page: blogPage + 1, per_page: 10, search: appliedSearch || undefined }),
        cmsBlogsApi.revisions({ page: revisionPage + 1, per_page: 10, search: appliedSearch || undefined }),
      ]);
      setBlogs(blogResult.data || []); setBlogTotal(blogResult.total || 0);
      setRevisions(revisionResult.data || []); setRevisionTotal(revisionResult.total || 0);
    } catch (cause) { setError(errorText(cause)); }
    finally { setLoading(false); }
  }, [appliedSearch, blogPage, canView, revisionPage]);

  useEffect(() => { load(); }, [load]);

  const openCreate = () => { setBlogSlug(null); setRevisionId(null); setForm(emptyForm); setEditorOpen(true); setError(''); };
  const openBlog = async (blog) => {
    try {
      const record = await cmsBlogsApi.blog(blog.slug);
      setBlogSlug(record.slug); setRevisionId(null); setForm(toForm(record)); setEditorOpen(true); setError('');
    } catch (cause) { setError(errorText(cause)); }
  };
  const openRevision = async (revision) => {
    try {
      const record = await cmsBlogsApi.revision(revision.id);
      setBlogSlug(record.blog_slug || null); setRevisionId(record.id); setForm(toForm(record)); setEditorOpen(true); setError('');
    } catch (cause) { setError(errorText(cause)); }
  };

  const payload = () => ({
    ...form,
    reading_time: Number(form.reading_time),
    tags: form.tags.split(',').map((tag) => tag.trim()).filter(Boolean),
    tags_bn: form.tags_bn.split(',').map((tag) => tag.trim()).filter(Boolean),
    reason: form.reason.trim(),
  });
  const saveDraft = async (event) => {
    event.preventDefault(); setSaving(true); setError(''); setNotice('');
    try {
      const data = payload();
      if (revisionId) await cmsBlogsApi.updateRevision(revisionId, data);
      else await cmsBlogsApi.createRevision({ ...data, operation: blogSlug ? 'update' : 'create', ...(blogSlug ? { blog_slug: blogSlug } : {}) });
      setEditorOpen(false); setNotice('Blog draft saved. Submit it for independent publication review.'); await load();
    } catch (cause) { setError(errorText(cause)); }
    finally { setSaving(false); }
  };
  const submitRevision = async (revision) => {
    try { await cmsBlogsApi.submit(revision.id); setNotice('Blog revision submitted for independent review.'); await load(); }
    catch (cause) { setError(errorText(cause)); }
  };
  const decide = async (event) => {
    event.preventDefault(); if (!review) return;
    try {
      if (review.decision === 'approve') await cmsBlogsApi.approve(review.id, { review_note: review.note || undefined });
      else await cmsBlogsApi.reject(review.id, { review_note: review.note });
      setReview(null); setNotice(review.decision === 'approve' ? 'Blog revision published.' : 'Blog revision rejected with reviewer feedback.'); await load();
    } catch (cause) { setError(errorText(cause)); }
  };
  const editForm = (key, label, options = {}) => <TextField key={key} fullWidth label={label} value={form[key] ?? ''} onChange={(event) => setForm((current) => ({ ...current, [key]: event.target.value }))} {...options} />;

  return (
    <DashboardContent>
      <RbacPageHeader title="Blog and article CMS" description="Manage English and Bangla articles through audited drafts and independent publication review." />
      <Stack spacing={2}>
        {error && <Alert severity="error">{error}</Alert>}{notice && <Alert severity="success">{notice}</Alert>}
        {!canView ? <Alert severity="warning">You do not have permission to view blog content.</Alert> : <>
          <Card sx={{ p: 2.5 }}>
            <Stack direction={{ xs: 'column', sm: 'row' }} justifyContent="space-between" spacing={2} sx={{ mb: 2 }}>
              <div><Typography variant="h6">Articles</Typography><Typography variant="body2" color="text.secondary">Only approved active articles appear on the customer website.</Typography></div>
              <Stack direction="row" spacing={1}><TextField size="small" label="Search title or slug" value={search} onChange={(event) => setSearch(event.target.value)} onKeyDown={(event) => { if (event.key === 'Enter') { setBlogPage(0); setRevisionPage(0); setAppliedSearch(search.trim()); } }} /><Button variant="outlined" onClick={() => { setBlogPage(0); setRevisionPage(0); setAppliedSearch(search.trim()); }}>Search</Button>{canManage && <Button variant="contained" onClick={openCreate}>Create article</Button>}</Stack>
            </Stack>
            {loading ? <Typography color="text.secondary">Loading articles…</Typography> : blogs.length === 0 ? <Alert severity="info">No articles match this search.</Alert> : <TableContainer><Table size="small"><TableHead><TableRow><TableCell>Article</TableCell><TableCell>Category</TableCell><TableCell>Author</TableCell><TableCell>State</TableCell><TableCell>Updated</TableCell><TableCell align="right">Action</TableCell></TableRow></TableHead><TableBody>{blogs.map((blog) => <TableRow key={blog.slug} hover><TableCell><Typography variant="subtitle2">{blog.title}</Typography>{blog.title_bn && <Typography variant="caption" color="text.secondary" display="block">{blog.title_bn}</Typography>}<Typography variant="caption" color="text.secondary">/{blog.slug}</Typography></TableCell><TableCell>{blog.category}</TableCell><TableCell>{blog.author_name}</TableCell><TableCell><Chip size="small" label={blog.status ? 'Published' : 'Inactive'} color={blog.status ? 'success' : 'default'} /></TableCell><TableCell>{blog.updated_at ? new Date(blog.updated_at).toLocaleString() : '—'}</TableCell><TableCell align="right">{canManage && <Button size="small" onClick={() => openBlog(blog)}>Propose edit</Button>}</TableCell></TableRow>)}</TableBody></Table></TableContainer>}
            <TablePagination component="div" count={blogTotal} page={blogPage} onPageChange={(_, page) => setBlogPage(page)} rowsPerPage={10} rowsPerPageOptions={[10]} />
          </Card>
          <Card sx={{ p: 2.5 }}>
            <Typography variant="h6" sx={{ mb: 2 }}>Editorial revisions</Typography>
            {revisions.length === 0 ? <Alert severity="info">No blog revisions found.</Alert> : <TableContainer><Table size="small"><TableHead><TableRow><TableCell>Article</TableCell><TableCell>Change</TableCell><TableCell>Status</TableCell><TableCell>Submitted by</TableCell><TableCell>Reason / feedback</TableCell><TableCell align="right">Action</TableCell></TableRow></TableHead><TableBody>{revisions.map((revision) => <TableRow key={revision.id} hover><TableCell>{revision.title}<Typography variant="caption" color="text.secondary" display="block">/{revision.blog_slug || revision.slug}</Typography></TableCell><TableCell>{revision.operation}</TableCell><TableCell><Chip size="small" label={revision.status.replaceAll('_', ' ')} color={revision.status === 'published' ? 'success' : revision.status === 'rejected' ? 'error' : 'default'} /></TableCell><TableCell>{revision.submitter || 'Draft'}</TableCell><TableCell>{revision.review_note || revision.change_reason}</TableCell><TableCell align="right">{canManage && ['draft', 'rejected'].includes(revision.status) && <><Button size="small" onClick={() => openRevision(revision)}>Edit</Button><Button size="small" onClick={() => submitRevision(revision)}>Submit</Button></>}{canApprove && revision.status === 'pending_approval' && <><Button size="small" color="error" onClick={() => setReview({ id: revision.id, decision: 'reject', note: '' })}>Reject</Button><Button size="small" color="success" onClick={() => setReview({ id: revision.id, decision: 'approve', note: '' })}>Approve</Button></>}</TableCell></TableRow>)}</TableBody></Table></TableContainer>}
            <TablePagination component="div" count={revisionTotal} page={revisionPage} onPageChange={(_, page) => setRevisionPage(page)} rowsPerPage={10} rowsPerPageOptions={[10]} />
          </Card>
        </>}
      </Stack>
      <Dialog open={editorOpen} onClose={() => !saving && setEditorOpen(false)} fullWidth maxWidth="lg"><form onSubmit={saveDraft}><DialogTitle>{revisionId ? 'Edit blog draft' : blogSlug ? 'Propose article edit' : 'Create article'}</DialogTitle><DialogContent><Stack spacing={2} sx={{ pt: 1 }}>
        <Alert severity="info">Saving creates an editorial draft. A different authorized reviewer must approve it before publication. Rich text is sanitized on save.</Alert>
        {editForm('title', 'Title · English', { required: true, inputProps: { maxLength: 255 } })}
        {editForm('title_bn', 'Title · Bangla', { inputProps: { maxLength: 255 } })}
        {editForm('slug', 'URL slug', { required: true, inputProps: { maxLength: 255 } })}
        {editForm('summary', 'Summary · English', { multiline: true, minRows: 2 })}
        {editForm('summary_bn', 'Summary · Bangla', { multiline: true, minRows: 2 })}
        <Typography variant="subtitle2">Search and social metadata · optional</Typography>
        {editForm('seo_title', 'SEO title · English', { inputProps: { maxLength: 255 } })}
        {editForm('seo_title_bn', 'SEO title · Bangla', { inputProps: { maxLength: 255 } })}
        {editForm('seo_description', 'SEO description · English', { multiline: true, minRows: 2, inputProps: { maxLength: 500 } })}
        {editForm('seo_description_bn', 'SEO description · Bangla', { multiline: true, minRows: 2, inputProps: { maxLength: 500 } })}
        {editForm('content', 'Article content · English (HTML supported)', { required: true, multiline: true, minRows: 8 })}
        {editForm('content_bn', 'Article content · Bangla (HTML supported)', { multiline: true, minRows: 8 })}
        <Stack direction={{ xs: 'column', md: 'row' }} spacing={2}>{editForm('image_url', 'Article image URL')}{editForm('category', 'Category · English')}{editForm('category_bn', 'Category · Bangla')}</Stack>
        <Stack direction={{ xs: 'column', md: 'row' }} spacing={2}>{editForm('tags', 'Tags · English (comma separated)')}{editForm('tags_bn', 'Tags · Bangla (comma separated)')}</Stack>
        <Stack direction={{ xs: 'column', md: 'row' }} spacing={2}>{editForm('author_name', 'Author name', { required: true })}{editForm('author_avatar', 'Author avatar URL')}{editForm('reading_time', 'Reading time · minutes', { type: 'number', inputProps: { min: 1, max: 600 } })}</Stack>
        <FormControlLabel control={<Switch checked={form.is_featured} onChange={(event) => setForm((current) => ({ ...current, is_featured: event.target.checked }))} />} label="Feature this article" />
        <FormControlLabel control={<Switch checked={form.publish_status} onChange={(event) => setForm((current) => ({ ...current, publish_status: event.target.checked }))} />} label="Active after approval" />
        {editForm('reason', 'Change reason', { required: true, multiline: true, minRows: 2, inputProps: { minLength: 5, maxLength: 1000 } })}
      </Stack></DialogContent><DialogActions><Button onClick={() => setEditorOpen(false)} disabled={saving}>Cancel</Button><Button type="submit" variant="contained" disabled={saving}>Save draft</Button></DialogActions></form></Dialog>
      <Dialog open={Boolean(review)} onClose={() => setReview(null)} fullWidth maxWidth="sm"><form onSubmit={decide}><DialogTitle>{review?.decision === 'approve' ? 'Approve and publish article' : 'Reject article revision'}</DialogTitle><DialogContent><TextField required={review?.decision === 'reject'} fullWidth multiline minRows={2} sx={{ mt: 1 }} label={review?.decision === 'reject' ? 'Required reviewer feedback' : 'Reviewer note (optional)'} value={review?.note || ''} onChange={(event) => setReview({ ...review, note: event.target.value })} inputProps={{ maxLength: 1000 }} /></DialogContent><DialogActions><Button onClick={() => setReview(null)}>Cancel</Button><Button type="submit" variant="contained">Confirm</Button></DialogActions></form></Dialog>
    </DashboardContent>
  );
}
