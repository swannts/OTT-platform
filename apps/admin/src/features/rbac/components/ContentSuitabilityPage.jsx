'use client';

import { useCallback, useEffect, useState } from 'react';
import Alert from '@mui/material/Alert';
import Button from '@mui/material/Button';
import Card from '@mui/material/Card';
import Chip from '@mui/material/Chip';
import Stack from '@mui/material/Stack';
import Switch from '@mui/material/Switch';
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
import { rbacApi } from '../api/rbac.api';
import { RbacPageHeader } from './RbacPageHeader';

const initialForm = { code: '', label: '', label_bn: '', guidance: '', sort_order: 90 };

export function ContentSuitabilityPage() {
  const { user } = useAuthContext();
  const [rows, setRows] = useState([]);
  const [form, setForm] = useState(initialForm);
  const [reason, setReason] = useState('');
  const [showDisabled, setShowDisabled] = useState(true);
  const [error, setError] = useState('');
  const [message, setMessage] = useState('');
  const [busy, setBusy] = useState(false);

  const load = useCallback(async () => {
    const response = await rbacApi.contentSuitabilityCriteria({ include_disabled: showDisabled });
    setRows(response.data || []);
  }, [showDisabled]);

  useEffect(() => { load().catch((loadError) => setError(loadError.response?.data?.message || 'Checklist criteria could not be loaded.')); }, [load]);

  const save = async (operation) => {
    setBusy(true); setError(''); setMessage('');
    try { await operation(); await load(); setMessage('Checklist configuration saved and audited.'); }
    catch (saveError) { setError(saveError.response?.data?.message || 'Checklist change could not be saved.'); }
    finally { setBusy(false); }
  };

  return (
    <DashboardContent>
      <RbacPageHeader title="Editorial suitability checklist" description="Configure editorial observation criteria used during content review. These observations do not assign legal age classifications." />
      <Stack spacing={2}>
        {error && <Alert severity="error">{error}</Alert>}
        {message && <Alert severity="success">{message}</Alert>}
        <Alert severity="info">Disable retired criteria instead of deleting them. A criteria change invalidates saved assessments on pending submissions, which reviewers must complete again.</Alert>
        <Card sx={{ p: 2 }}>
          <Stack spacing={1.5} component="form" onSubmit={(event) => {
            event.preventDefault();
            save(async () => {
              await rbacApi.createContentSuitabilityCriterion({ ...form, sort_order: Number(form.sort_order), reason });
              setForm(initialForm); setReason('');
            });
          }}>
            <Typography variant="h6">Add criterion</Typography>
            <Stack direction={{ xs: 'column', md: 'row' }} spacing={1.5}>
              <TextField required label="Stable code" value={form.code} onChange={(event) => setForm({ ...form, code: event.target.value })} helperText="Lowercase letters, numbers, underscores" />
              <TextField required fullWidth label="Label (English)" value={form.label} onChange={(event) => setForm({ ...form, label: event.target.value })} />
              <TextField fullWidth label="Label (Bangla)" value={form.label_bn} onChange={(event) => setForm({ ...form, label_bn: event.target.value })} />
              <TextField type="number" label="Order" value={form.sort_order} onChange={(event) => setForm({ ...form, sort_order: event.target.value })} sx={{ width: 120 }} />
            </Stack>
            <TextField fullWidth multiline minRows={2} label="Reviewer guidance" value={form.guidance} onChange={(event) => setForm({ ...form, guidance: event.target.value })} />
            <Stack direction={{ xs: 'column', md: 'row' }} spacing={1.5} alignItems={{ md: 'center' }}>
              <TextField required fullWidth label="Reason for configuration change" value={reason} onChange={(event) => setReason(event.target.value)} inputProps={{ minLength: 8, maxLength: 500 }} />
              <Button type="submit" variant="contained" disabled={busy || reason.trim().length < 8}>Add criterion</Button>
            </Stack>
          </Stack>
        </Card>
        <Card>
          <Stack direction="row" justifyContent="space-between" alignItems="center" sx={{ px: 2, pt: 1 }}>
            <Typography variant="h6">Configured criteria</Typography>
            <Stack direction="row" alignItems="center"><Typography variant="body2">Show disabled</Typography><Switch checked={showDisabled} onChange={(event) => setShowDisabled(event.target.checked)} /></Stack>
          </Stack>
          <TableContainer>
            <Table>
              <TableHead><TableRow><TableCell>Criterion</TableCell><TableCell>Guidance</TableCell><TableCell>Order</TableCell><TableCell>Status</TableCell><TableCell>Change</TableCell></TableRow></TableHead>
              <TableBody>{rows.map((row) => <CriterionRow key={row.id} row={row} busy={busy} onSave={(changes, why) => save(() => rbacApi.updateContentSuitabilityCriterion(row.id, { ...changes, reason: why }))} />)}
                {!rows.length && <TableRow><TableCell colSpan={5} align="center">No criteria found.</TableCell></TableRow>}
              </TableBody>
            </Table>
          </TableContainer>
        </Card>
        <Typography variant="caption" color="text.secondary">Signed in as {user?.name || user?.email || 'authorized staff'}. Criteria edits require a reason and are recorded in the audit log.</Typography>
      </Stack>
    </DashboardContent>
  );
}

function CriterionRow({ row, busy, onSave }) {
  const [values, setValues] = useState({ label: row.label, label_bn: row.label_bn || '', guidance: row.guidance || '', sort_order: row.sort_order, enabled: row.enabled, reason: '' });
  useEffect(() => setValues({ label: row.label, label_bn: row.label_bn || '', guidance: row.guidance || '', sort_order: row.sort_order, enabled: row.enabled, reason: '' }), [row]);
  return (
    <TableRow>
      <TableCell sx={{ minWidth: 240 }}><Stack spacing={1}><Typography variant="caption" color="text.secondary">{row.code}</Typography><TextField size="small" label="Label (English)" value={values.label} onChange={(event) => setValues({ ...values, label: event.target.value })} /><TextField size="small" label="Label (Bangla)" value={values.label_bn} onChange={(event) => setValues({ ...values, label_bn: event.target.value })} /></Stack></TableCell>
      <TableCell sx={{ minWidth: 320 }}><TextField fullWidth size="small" label="Guidance" value={values.guidance} onChange={(event) => setValues({ ...values, guidance: event.target.value })} /></TableCell>
      <TableCell><TextField size="small" type="number" value={values.sort_order} onChange={(event) => setValues({ ...values, sort_order: Number(event.target.value) })} sx={{ width: 90 }} /></TableCell>
      <TableCell><Chip size="small" color={values.enabled ? 'success' : 'default'} label={values.enabled ? 'Active' : 'Disabled'} /><Switch size="small" checked={values.enabled} onChange={(event) => setValues({ ...values, enabled: event.target.checked })} inputProps={{ 'aria-label': `Enable ${row.label}` }} /></TableCell>
      <TableCell sx={{ minWidth: 250 }}><Stack spacing={1}><TextField size="small" label="Change reason" value={values.reason} onChange={(event) => setValues({ ...values, reason: event.target.value })} /><Button size="small" disabled={busy || values.reason.trim().length < 8} onClick={() => onSave({ label: values.label, label_bn: values.label_bn || null, guidance: values.guidance || null, sort_order: Number(values.sort_order), enabled: values.enabled }, values.reason.trim())}>Save</Button></Stack></TableCell>
    </TableRow>
  );
}
