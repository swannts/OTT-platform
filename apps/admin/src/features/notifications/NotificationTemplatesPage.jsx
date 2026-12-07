'use client';

import { useCallback, useEffect, useMemo, useState } from 'react';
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
import FormControlLabel from '@mui/material/FormControlLabel';
import Grid from '@mui/material/Grid';
import MenuItem from '@mui/material/MenuItem';
import Paper from '@mui/material/Paper';
import Skeleton from '@mui/material/Skeleton';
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
import { notificationTemplatesApi } from './notificationTemplates.api';

const emptyMapping = { subject: '', template_detail: '', notification_subject: '', notification_template_detail: '', notification_message: '', notification_link: '', status: true };
const readable = (value) => String(value || '').replaceAll('_', ' ').replace(/\b\w/g, (character) => character.toUpperCase());
const errorText = (error) => error?.response?.data?.message || 'Notification templates could not be loaded.';

export function NotificationTemplatesPage() {
  const { user } = useAuthContext();
  const canManage = hasPermission(user, 'marketing.notifications.manage');
  const [rows, setRows] = useState([]);
  const [meta, setMeta] = useState({ current_page: 1, last_page: 1, per_page: 25, total: 0 });
  const [page, setPage] = useState(0);
  const [pageSize, setPageSize] = useState(25);
  const [query, setQuery] = useState('');
  const [appliedQuery, setAppliedQuery] = useState('');
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');
  const [editorOpen, setEditorOpen] = useState(false);
  const [selected, setSelected] = useState(null);
  const [language, setLanguage] = useState('en');
  const [userType, setUserType] = useState('user');
  const [mapping, setMapping] = useState(emptyMapping);
  const [reason, setReason] = useState('');
  const [saving, setSaving] = useState(false);

  const load = useCallback(async () => {
    setLoading(true); setError('');
    try {
      const result = await notificationTemplatesApi.list({ page: page + 1, per_page: pageSize, ...(appliedQuery ? { search: appliedQuery } : {}) });
      setRows(result.data || []); setMeta(result.meta || { current_page: page + 1, last_page: 1, per_page: pageSize, total: 0 });
    } catch (cause) { setError(errorText(cause)); }
    finally { setLoading(false); }
  }, [appliedQuery, page, pageSize]);

  useEffect(() => { if (canManage) load(); }, [canManage, load]);

  const openEditor = async (template) => {
    setError(''); setNotice(''); setSelected(null); setEditorOpen(true); setMapping(emptyMapping); setReason('');
    try {
      const response = await notificationTemplatesApi.get(template.id);
      setSelected(response.data);
      const existing = (response.data.mappings || []).find((item) => item.language === language && item.user_type === userType);
      setMapping(existing ? { ...emptyMapping, ...existing } : emptyMapping);
    } catch (cause) { setError(errorText(cause)); setEditorOpen(false); }
  };

  const changeMappingScope = (nextLanguage, nextUserType) => {
    setLanguage(nextLanguage); setUserType(nextUserType);
    const existing = (selected?.mappings || []).find((item) => item.language === nextLanguage && item.user_type === nextUserType);
    setMapping(existing ? { ...emptyMapping, ...existing } : emptyMapping);
  };

  const save = async () => {
    if (!selected) return;
    setSaving(true); setError(''); setNotice('');
    try {
      const response = await notificationTemplatesApi.update(selected.id, {
        status: selected.status, channels: selected.channels || {}, language, user_type: userType,
        mapping: Object.fromEntries(Object.entries(mapping).filter(([key]) => key !== 'id').map(([key, value]) => [key, value === '' ? null : value])),
        reason: reason.trim(),
      });
      setSelected(response.data);
      setMapping({ ...emptyMapping, ...(response.data.mappings || []).find((item) => item.language === language && item.user_type === userType) });
      setEditorOpen(false);
      setNotice('Notification template saved. No notification was sent.');
      await load();
    } catch (cause) { setError(errorText(cause)); }
    finally { setSaving(false); }
  };

  const preview = useMemo(() => {
    const source = mapping.notification_message || mapping.notification_template_detail || mapping.template_detail || '';
    return source.replace(/\[\[\s*([a-zA-Z0-9_]+)\s*\]\]/g, (_match, key) => `⟨${key}⟩`);
  }, [mapping]);

  if (!canManage) return <DashboardContent><Alert severity="error">You do not have permission to manage notification templates.</Alert></DashboardContent>;

  return <DashboardContent>
    <Stack spacing={2.5}>
      <RbacPageHeader title="Notification templates" description="Edit existing transactional message templates, delivery channels, and language variants. This workspace does not send notifications." />
      {error && <Alert severity="error" onClose={() => setError('')}>{error}</Alert>}
      {notice && <Alert severity="success" onClose={() => setNotice('')}>{notice}</Alert>}
      <Card><CardContent>
        <Stack spacing={1.5} component="form" onSubmit={(event) => { event.preventDefault(); setPage(0); setAppliedQuery(query.trim()); }} direction={{ xs: 'column', sm: 'row' }}>
          <TextField fullWidth size="small" label="Search templates" value={query} onChange={(event) => setQuery(event.target.value)} />
          <Button type="submit" variant="contained">Search</Button>
          <Button onClick={() => { setQuery(''); setAppliedQuery(''); setPage(0); }}>Reset</Button>
        </Stack>
      </CardContent></Card>
      <TableContainer component={Paper} variant="outlined"><Table size="small">
        <TableHead><TableRow><TableCell>Template</TableCell><TableCell>Type</TableCell><TableCell>Status</TableCell><TableCell>Channels</TableCell><TableCell>Language variants</TableCell><TableCell align="right">Action</TableCell></TableRow></TableHead>
        <TableBody>
          {loading && Array.from({ length: 5 }, (_, index) => <TableRow key={`loading-${index}`}><TableCell colSpan={6}><Skeleton /></TableCell></TableRow>)}
          {!loading && rows.length === 0 && <TableRow><TableCell colSpan={6} align="center" sx={{ py: 5 }}>No notification templates match this search.</TableCell></TableRow>}
          {!loading && rows.map((template) => <TableRow hover key={template.id}>
            <TableCell><Typography variant="subtitle2">{template.label || readable(template.type)}</Typography><Typography variant="caption" color="text.secondary">{template.name || template.type}</Typography></TableCell>
            <TableCell>{readable(template.type)}</TableCell><TableCell><Chip size="small" color={template.status ? 'success' : 'default'} label={template.status ? 'Enabled' : 'Disabled'} /></TableCell>
            <TableCell>{Object.entries(template.channels || {}).filter(([, enabled]) => Boolean(enabled)).map(([channel]) => readable(channel)).join(', ') || 'None enabled'}</TableCell>
            <TableCell>{[...new Set((template.mappings || []).map((item) => item.language))].map((locale) => locale.toUpperCase()).join(', ') || 'No content mappings'}</TableCell>
            <TableCell align="right"><Button size="small" onClick={() => openEditor(template)}>Edit template</Button></TableCell>
          </TableRow>)}
        </TableBody>
      </Table><TablePagination component="div" count={meta.total} page={page} rowsPerPage={pageSize} onPageChange={(_event, nextPage) => setPage(nextPage)} onRowsPerPageChange={(event) => { setPage(0); setPageSize(Number(event.target.value)); }} rowsPerPageOptions={[10, 25, 50, 100]} /></TableContainer>
    </Stack>

    <Dialog open={editorOpen} onClose={() => !saving && setEditorOpen(false)} maxWidth="lg" fullWidth>
      <DialogTitle>{selected ? `Edit ${selected.label || readable(selected.type)}` : 'Loading template…'}</DialogTitle>
      <DialogContent dividers>
        {selected && <Stack spacing={2} sx={{ pt: 0.5 }}>
          <Alert severity="info">Updates affect future notifications. The current sender chooses templates by recipient type; language records are editable here, but delivery locale selection depends on the caller.</Alert>
          <Grid container spacing={1.5}>
            <Grid item xs={12} sm={6}><TextField select fullWidth label="Language record" value={language} onChange={(event) => changeMappingScope(event.target.value, userType)}><MenuItem value="en">English</MenuItem><MenuItem value="bn">Bangla</MenuItem></TextField></Grid>
            <Grid item xs={12} sm={6}><TextField select fullWidth label="Recipient type" value={userType} onChange={(event) => changeMappingScope(language, event.target.value)}><MenuItem value="user">Customer</MenuItem><MenuItem value="admin">Administrator</MenuItem><MenuItem value="demo_admin">Demo administrator</MenuItem></TextField></Grid>
            <Grid item xs={12}><FormControlLabel control={<Switch checked={Boolean(selected.status)} onChange={(event) => setSelected((current) => ({ ...current, status: event.target.checked }))} />} label="Template enabled" /></Grid>
            {Object.entries(selected.channels || {}).map(([channel, value]) => <Grid item xs={12} sm={6} key={channel}><FormControlLabel control={<Switch checked={Boolean(value)} onChange={(event) => setSelected((current) => ({ ...current, channels: { ...current.channels, [channel]: event.target.checked } }))} />} label={`${readable(channel)} channel`} /></Grid>)}
            <Grid item xs={12} md={6}><TextField fullWidth label="Email subject" value={mapping.subject || ''} onChange={(event) => setMapping((current) => ({ ...current, subject: event.target.value }))} /></Grid>
            <Grid item xs={12} md={6}><TextField fullWidth label="Push notification subject" value={mapping.notification_subject || ''} onChange={(event) => setMapping((current) => ({ ...current, notification_subject: event.target.value }))} /></Grid>
            <Grid item xs={12} md={6}><TextField fullWidth multiline minRows={7} label="Email body / HTML" value={mapping.template_detail || ''} onChange={(event) => setMapping((current) => ({ ...current, template_detail: event.target.value }))} /></Grid>
            <Grid item xs={12} md={6}><TextField fullWidth multiline minRows={7} label="Push / in-app body" value={mapping.notification_template_detail || ''} onChange={(event) => setMapping((current) => ({ ...current, notification_template_detail: event.target.value }))} /></Grid>
            <Grid item xs={12} md={6}><TextField fullWidth multiline minRows={2} label="Plain notification message" value={mapping.notification_message || ''} onChange={(event) => setMapping((current) => ({ ...current, notification_message: event.target.value }))} /></Grid>
            <Grid item xs={12} md={6}><TextField fullWidth label="Notification destination link" value={mapping.notification_link || ''} onChange={(event) => setMapping((current) => ({ ...current, notification_link: event.target.value }))} /></Grid>
            <Grid item xs={12}><Paper variant="outlined" sx={{ p: 2 }}><Typography variant="subtitle2" gutterBottom>Preview · {language.toUpperCase()}</Typography><Typography sx={{ whiteSpace: 'pre-wrap', overflowWrap: 'anywhere' }}>{preview || 'No preview content. Add a message above.'}</Typography><Typography variant="caption" color="text.secondary" display="block" sx={{ mt: 1 }}>Dynamic values appear as ⟨placeholder⟩. Preview uses no customer data and sends nothing.</Typography></Paper></Grid>
            <Grid item xs={12}><TextField fullWidth required multiline minRows={2} label="Required audit reason" value={reason} onChange={(event) => setReason(event.target.value)} inputProps={{ maxLength: 1000 }} /></Grid>
          </Grid>
        </Stack>}
      </DialogContent>
      <DialogActions sx={{ p: 2 }}><Button onClick={() => setEditorOpen(false)} disabled={saving}>Cancel</Button><Button variant="contained" onClick={save} disabled={!selected || saving || reason.trim().length < 5}>{saving ? 'Saving…' : 'Save template'}</Button></DialogActions>
    </Dialog>
  </DashboardContent>;
}
