'use client';

import { z as zod } from 'zod';
import { useCallback, useEffect, useMemo, useState } from 'react';
import { useForm } from 'react-hook-form';
import { zodResolver } from '@hookform/resolvers/zod';
import Alert from '@mui/material/Alert';
import Button from '@mui/material/Button';
import Card from '@mui/material/Card';
import CardContent from '@mui/material/CardContent';
import Dialog from '@mui/material/Dialog';
import DialogActions from '@mui/material/DialogActions';
import DialogContent from '@mui/material/DialogContent';
import DialogTitle from '@mui/material/DialogTitle';
import Grid from '@mui/material/Grid';
import MenuItem from '@mui/material/MenuItem';
import Paper from '@mui/material/Paper';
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
import { DashboardContent } from 'src/layouts/dashboard';
import { useAuthContext } from 'src/auth/hooks';
import { PERMISSIONS, hasPermission } from 'src/features/rbac/permissions';
import { RbacPageHeader } from 'src/features/rbac/components/RbacPageHeader';
import { StatusChip, ActionButton } from 'src/components/status';
import { TableSkeletonRows } from 'src/components/skeletons';
import { useAppDispatch, useAppSelector } from 'src/store/hooks';
import { clearCmsErrors, fetchNotificationTemplates, selectCms } from 'src/store/slices/cmsSlice';
import { fetchNotificationTemplateDetail, updateNotificationTemplate } from 'src/store/slices/operationsSlice';
import { RowActionsMenu } from 'src/components/row-actions-menu';

const emptyMapping = { subject: '', template_detail: '', notification_subject: '', notification_template_detail: '', notification_message: '', notification_link: '', status: true };
const emptyEditorValues = {
  language: 'en',
  user_type: 'user',
  status: false,
  channels: {},
  subject: '',
  template_detail: '',
  notification_subject: '',
  notification_template_detail: '',
  notification_message: '',
  notification_link: '',
  reason: '',
};
const EditorSchema = zod.object({
  language: zod.string().default('en'),
  user_type: zod.string().default('user'),
  status: zod.boolean().default(false),
  channels: zod.record(zod.string(), zod.boolean()).default({}),
  subject: zod.string().optional().default(''),
  template_detail: zod.string().optional().default(''),
  notification_subject: zod.string().optional().default(''),
  notification_template_detail: zod.string().optional().default(''),
  notification_message: zod.string().optional().default(''),
  notification_link: zod.string().optional().default(''),
  reason: zod.string().trim().min(5, 'Audit reason must be at least 5 characters.').max(1000),
});
const readable = (value) => String(value || '').replaceAll('_', ' ').replace(/\b\w/g, (character) => character.toUpperCase());
const errorText = (error) => error?.response?.data?.message || 'Notification templates could not be loaded.';

export function NotificationTemplatesPage() {
  const dispatch = useAppDispatch();
  const { data: templatesPayload, loading, error: fetchError } = useAppSelector((state) => selectCms(state).notificationTemplates);
  const { user } = useAuthContext();
  const canManage = hasPermission(user, PERMISSIONS.MARKETING_NOTIFICATIONS_MANAGE);
  const [page, setPage] = useState(0);
  const [pageSize, setPageSize] = useState(25);
  const [appliedQuery, setAppliedQuery] = useState('');
  const [actionError, setActionError] = useState('');
  const [notice, setNotice] = useState('');
  const [editorOpen, setEditorOpen] = useState(false);
  const [selected, setSelected] = useState(null);
  const [mappingExtra, setMappingExtra] = useState(emptyMapping);
  const [saving, setSaving] = useState(false);
  const rows = templatesPayload?.data || [];
  const meta = templatesPayload?.meta || { current_page: page + 1, last_page: 1, per_page: pageSize, total: 0 };
  const error = actionError || fetchError;

  const searchMethods = useForm({ defaultValues: { query: '' } });
  const editorMethods = useForm({ resolver: zodResolver(EditorSchema), defaultValues: emptyEditorValues });
  const watchedLanguage = editorMethods.watch('language');
  const watchedUserType = editorMethods.watch('user_type');
  const watchedNotificationMessage = editorMethods.watch('notification_message');
  const watchedNotificationTemplateDetail = editorMethods.watch('notification_template_detail');
  const watchedTemplateDetail = editorMethods.watch('template_detail');

  const load = useCallback(
    () => dispatch(fetchNotificationTemplates({ page: page + 1, per_page: pageSize, ...(appliedQuery ? { search: appliedQuery } : {}) })),
    [appliedQuery, dispatch, page, pageSize]
  );

  useEffect(() => { if (canManage) load(); }, [canManage, load]);

  const applyMappingToForm = useCallback((templateData, lang, type) => {
    const existing = (templateData?.mappings || []).find((item) => item.language === lang && item.user_type === type);
    const merged = existing ? { ...emptyMapping, ...existing } : emptyMapping;
    setMappingExtra(merged);
    editorMethods.setValue('subject', merged.subject || '');
    editorMethods.setValue('template_detail', merged.template_detail || '');
    editorMethods.setValue('notification_subject', merged.notification_subject || '');
    editorMethods.setValue('notification_template_detail', merged.notification_template_detail || '');
    editorMethods.setValue('notification_message', merged.notification_message || '');
    editorMethods.setValue('notification_link', merged.notification_link || '');
  }, [editorMethods]);

  const openEditor = async (template) => {
    setActionError(''); setNotice(''); setSelected(null); setEditorOpen(true);
    editorMethods.reset(emptyEditorValues);
    setMappingExtra(emptyMapping);
    try {
      const response = await dispatch(fetchNotificationTemplateDetail(template.id)).unwrap();
      const data = response.data;
      setSelected(data);
      const channels = Object.fromEntries(Object.entries(data.channels || {}).map(([k, v]) => [k, Boolean(v)]));
      const existing = (data.mappings || []).find((item) => item.language === 'en' && item.user_type === 'user');
      const merged = existing ? { ...emptyMapping, ...existing } : emptyMapping;
      setMappingExtra(merged);
      editorMethods.reset({
        language: 'en',
        user_type: 'user',
        status: Boolean(data.status),
        channels,
        subject: merged.subject || '',
        template_detail: merged.template_detail || '',
        notification_subject: merged.notification_subject || '',
        notification_template_detail: merged.notification_template_detail || '',
        notification_message: merged.notification_message || '',
        notification_link: merged.notification_link || '',
        reason: '',
      });
    } catch (cause) { setActionError(errorText(cause)); setEditorOpen(false); }
  };

  const changeMappingScope = (nextLanguage, nextUserType) => {
    editorMethods.setValue('language', nextLanguage);
    editorMethods.setValue('user_type', nextUserType);
    applyMappingToForm(selected, nextLanguage, nextUserType);
  };

  const save = editorMethods.handleSubmit(async (data) => {
    if (!selected) return;
    setSaving(true); setActionError(''); setNotice('');
    try {
      const mergedMapping = {
        ...mappingExtra,
        subject: data.subject,
        template_detail: data.template_detail,
        notification_subject: data.notification_subject,
        notification_template_detail: data.notification_template_detail,
        notification_message: data.notification_message,
        notification_link: data.notification_link,
      };
      const response = await dispatch(updateNotificationTemplate({
        id: selected.id,
        payload: {
          status: data.status,
          channels: data.channels || {},
          language: data.language,
          user_type: data.user_type,
          mapping: Object.fromEntries(Object.entries(mergedMapping).filter(([key]) => key !== 'id').map(([key, value]) => [key, value === '' ? null : value])),
          reason: data.reason.trim(),
        },
      })).unwrap();
      setSelected(response.data);
      setEditorOpen(false);
      setNotice('Notification template saved. No notification was sent.');
      await load();
    } catch (cause) { setActionError(errorText(cause)); }
    finally { setSaving(false); }
  });

  const handleSearch = searchMethods.handleSubmit((data) => {
    setPage(0);
    setAppliedQuery((data.query || '').trim());
  });

  const preview = useMemo(() => {
    const source = watchedNotificationMessage || watchedNotificationTemplateDetail || watchedTemplateDetail || '';
    return source.replace(/\[\[\s*([a-zA-Z0-9_]+)\s*\]\]/g, (_match, key) => `⟨${key}⟩`);
  }, [watchedNotificationMessage, watchedNotificationTemplateDetail, watchedTemplateDetail]);

  if (!canManage) return <DashboardContent><Alert severity="error">You do not have permission to manage notification templates.</Alert></DashboardContent>;

  return <DashboardContent>
    <Stack spacing={2.5}>
      <RbacPageHeader title="Notification templates" description="Edit existing transactional message templates, delivery channels, and language variants. This workspace does not send notifications." />
      {error && <Alert severity="error" onClose={() => { setActionError(''); dispatch(clearCmsErrors()); }}>{error}</Alert>}
      {notice && <Alert severity="success" onClose={() => setNotice('')}>{notice}</Alert>}
      <Card><CardContent>
        <Form methods={searchMethods} onSubmit={handleSearch}>
          <Stack spacing={1.5} direction={{ xs: 'column', sm: 'row' }}>
            <Field.Text name="query" size="small" label="Search templates" />
            <Button type="submit" variant="contained">Search</Button>
            <Button onClick={() => { searchMethods.reset({ query: '' }); setAppliedQuery(''); setPage(0); }}>Reset</Button>
          </Stack>
        </Form>
      </CardContent></Card>
      <TableContainer component={Paper} variant="outlined"><Table size="small">
        <TableHead><TableRow><TableCell>Template</TableCell><TableCell>Type</TableCell><TableCell>Status</TableCell><TableCell>Channels</TableCell><TableCell>Language variants</TableCell><TableCell align="right">Action</TableCell></TableRow></TableHead>
        <TableBody>
          {loading && <TableSkeletonRows columns={6} rows={5} hasAvatar={false} hasAction statusCol={2} />}
          {!loading && rows.length === 0 && <TableRow><TableCell colSpan={6} align="center" sx={{ py: 5 }}>No notification templates match this search.</TableCell></TableRow>}
          {!loading && rows.map((template) => <TableRow hover key={template.id}>
            <TableCell><Typography variant="subtitle2">{template.label || readable(template.type)}</Typography><Typography variant="caption" color="text.secondary">{template.name || template.type}</Typography></TableCell>
            <TableCell>{readable(template.type)}</TableCell><TableCell><StatusChip status={template.status ? 'enabled' : 'disabled'} /></TableCell>
            <TableCell>{Object.entries(template.channels || {}).filter(([, enabled]) => Boolean(enabled)).map(([channel]) => readable(channel)).join(', ') || 'None enabled'}</TableCell>
            <TableCell>{[...new Set((template.mappings || []).map((item) => item.language))].map((locale) => locale.toUpperCase()).join(', ') || 'No content mappings'}</TableCell>
            <TableCell align="right"><RowActionsMenu><ActionButton action="edit" onClick={() => openEditor(template)}>Edit template</ActionButton></RowActionsMenu></TableCell>
          </TableRow>)}
        </TableBody>
      </Table><TablePagination component="div" count={meta.total} page={page} rowsPerPage={pageSize} onPageChange={(_event, nextPage) => setPage(nextPage)} onRowsPerPageChange={(event) => { setPage(0); setPageSize(Number(event.target.value)); }} rowsPerPageOptions={[10, 25, 50, 100]} /></TableContainer>
    </Stack>

    <Dialog open={editorOpen} onClose={() => !saving && setEditorOpen(false)} maxWidth="lg" fullWidth>
      <Form methods={editorMethods} onSubmit={save}>
        <DialogTitle>{selected ? `Edit ${selected.label || readable(selected.type)}` : 'Loading template…'}</DialogTitle>
        <DialogContent dividers>
          {selected && <Stack spacing={2} sx={{ pt: 0.5 }}>
            <Alert severity="info">Updates affect future notifications. The current sender chooses templates by recipient type; language records are editable here, but delivery locale selection depends on the caller.</Alert>
            <Grid container spacing={1.5}>
              <Grid item xs={12} sm={6}><Field.Select name="language" label="Language record" onChange={(event) => changeMappingScope(event.target.value, watchedUserType)}><MenuItem value="en">English</MenuItem><MenuItem value="bn">Bangla</MenuItem></Field.Select></Grid>
              <Grid item xs={12} sm={6}><Field.Select name="user_type" label="Recipient type" onChange={(event) => changeMappingScope(watchedLanguage, event.target.value)}><MenuItem value="user">Customer</MenuItem><MenuItem value="admin">Administrator</MenuItem><MenuItem value="demo_admin">Demo administrator</MenuItem></Field.Select></Grid>
              <Grid item xs={12}><Field.Switch name="status" label="Template enabled" /></Grid>
              {Object.keys(selected.channels || {}).map((channel) => <Grid item xs={12} sm={6} key={channel}><Field.Switch name={`channels.${channel}`} label={`${readable(channel)} channel`} /></Grid>)}
              <Grid item xs={12} md={6}><Field.Text name="subject" label="Email subject" /></Grid>
              <Grid item xs={12} md={6}><Field.Text name="notification_subject" label="Push notification subject" /></Grid>
              <Grid item xs={12} md={6}><Field.Text name="template_detail" multiline minRows={7} label="Email body / HTML" /></Grid>
              <Grid item xs={12} md={6}><Field.Text name="notification_template_detail" multiline minRows={7} label="Push / in-app body" /></Grid>
              <Grid item xs={12} md={6}><Field.Text name="notification_message" multiline minRows={2} label="Plain notification message" /></Grid>
              <Grid item xs={12} md={6}><Field.Text name="notification_link" label="Notification destination link" /></Grid>
              <Grid item xs={12}><Paper variant="outlined" sx={{ p: 2 }}><Typography variant="subtitle2" gutterBottom>Preview · {(watchedLanguage || 'en').toUpperCase()}</Typography><Typography sx={{ whiteSpace: 'pre-wrap', overflowWrap: 'anywhere' }}>{preview || 'No preview content. Add a message above.'}</Typography><Typography variant="caption" color="text.secondary" display="block" sx={{ mt: 1 }}>Dynamic values appear as ⟨placeholder⟩. Preview uses no customer data and sends nothing.</Typography></Paper></Grid>
              <Grid item xs={12}><Field.Text name="reason" multiline minRows={2} label="Required audit reason *" inputProps={{ maxLength: 1000 }} /></Grid>
            </Grid>
          </Stack>}
        </DialogContent>
        <DialogActions sx={{ p: 2 }}><Button onClick={() => setEditorOpen(false)} disabled={saving}>Cancel</Button><Button type="submit" variant="contained" disabled={!selected || saving}>{saving ? 'Saving…' : 'Save template'}</Button></DialogActions>
      </Form>
    </Dialog>
  </DashboardContent>;
}
