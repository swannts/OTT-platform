'use client';

import { z as zod } from 'zod';
import { useCallback, useEffect, useState } from 'react';
import { FormProvider, useForm } from 'react-hook-form';
import { zodResolver } from '@hookform/resolvers/zod';
import Alert from '@mui/material/Alert';
import Button from '@mui/material/Button';
import Card from '@mui/material/Card';
import Chip from '@mui/material/Chip';
import Stack from '@mui/material/Stack';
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
import { rbacApi } from '../api/rbac.api';
import { RbacPageHeader } from './RbacPageHeader';

const initialForm = { code: '', label: '', label_bn: '', guidance: '', sort_order: 90, reason: '' };

const CriterionSchema = zod.object({
  code: zod.string().trim().min(1, 'Stable code is required.'),
  label: zod.string().trim().min(1, 'Label (English) is required.'),
  label_bn: zod.string().optional().default(''),
  guidance: zod.string().optional().default(''),
  sort_order: zod.coerce.number().default(90),
  reason: zod.string().trim().min(8, 'Reason must be at least 8 characters.').max(500),
});

export function ContentSuitabilityPage() {
  const { user } = useAuthContext();
  const [rows, setRows] = useState([]);
  const [showDisabled, setShowDisabled] = useState(true);
  const [error, setError] = useState('');
  const [message, setMessage] = useState('');
  const [busy, setBusy] = useState(false);

  const createMethods = useForm({ resolver: zodResolver(CriterionSchema), defaultValues: initialForm });
  const filterMethods = useForm({ defaultValues: { show_disabled: true } });
  const watchedReason = createMethods.watch('reason');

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

  const createCriterion = createMethods.handleSubmit((formData) =>
    save(async () => {
      const { reason: changeReason, ...criterion } = formData;
      await rbacApi.createContentSuitabilityCriterion({ ...criterion, sort_order: Number(criterion.sort_order), reason: changeReason });
      createMethods.reset(initialForm);
    })
  );

  return (
    <DashboardContent>
      <RbacPageHeader title="Editorial suitability checklist" description="Configure editorial observation criteria used during content review. These observations do not assign legal age classifications." />
      <Stack spacing={2}>
        {error && <Alert severity="error">{error}</Alert>}
        {message && <Alert severity="success">{message}</Alert>}
        <Alert severity="info">Disable retired criteria instead of deleting them. A criteria change invalidates saved assessments on pending submissions, which reviewers must complete again.</Alert>
        <Card sx={{ p: 2 }}>
          <Form methods={createMethods} onSubmit={createCriterion}>
            <Stack spacing={1.5}>
              <Typography variant="h6">Add criterion</Typography>
              <Stack direction={{ xs: 'column', md: 'row' }} spacing={1.5}>
                <Field.Text name="code" required label="Stable code" fullWidth={false} helperText="Lowercase letters, numbers, underscores" />
                <Field.Text name="label" required label="Label (English)" />
                <Field.Text name="label_bn" label="Label (Bangla)" />
                <Field.Text name="sort_order" type="number" label="Order" fullWidth={false} sx={{ width: 120 }} />
              </Stack>
              <Field.Text name="guidance" multiline minRows={2} label="Reviewer guidance" />
              <Stack direction={{ xs: 'column', md: 'row' }} spacing={1.5} alignItems={{ md: 'center' }}>
                <Field.Text name="reason" required label="Reason for configuration change" inputProps={{ minLength: 8, maxLength: 500 }} />
                <Button type="submit" variant="contained" disabled={busy || (watchedReason || '').trim().length < 8}>Add criterion</Button>
              </Stack>
            </Stack>
          </Form>
        </Card>
        <Card>
          <Stack direction="row" justifyContent="space-between" alignItems="center" sx={{ px: 2, pt: 1 }}>
            <Typography variant="h6">Configured criteria</Typography>
            <Form methods={filterMethods} onSubmit={(event) => event.preventDefault()}>
              <Field.Switch
                name="show_disabled"
                label="Show disabled"
                slotProps={{
                  switch: {
                    onChange: (event) => {
                      filterMethods.setValue('show_disabled', event.target.checked);
                      setShowDisabled(event.target.checked);
                    },
                  },
                }}
              />
            </Form>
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
  const rowMethods = useForm({
    defaultValues: {
      label: row.label,
      label_bn: row.label_bn || '',
      guidance: row.guidance || '',
      sort_order: row.sort_order,
      enabled: row.enabled,
      reason: '',
    },
  });

  useEffect(() => {
    rowMethods.reset({
      label: row.label,
      label_bn: row.label_bn || '',
      guidance: row.guidance || '',
      sort_order: row.sort_order,
      enabled: row.enabled,
      reason: '',
    });
  }, [row, rowMethods]);

  const watchedEnabled = rowMethods.watch('enabled');
  const watchedRowReason = rowMethods.watch('reason');

  const handleSave = rowMethods.handleSubmit((values) =>
    onSave(
      {
        label: values.label,
        label_bn: values.label_bn || null,
        guidance: values.guidance || null,
        sort_order: Number(values.sort_order),
        enabled: values.enabled,
      },
      values.reason.trim()
    )
  );

  return (
    <FormProvider {...rowMethods}>
      <TableRow>
        <TableCell sx={{ minWidth: 240 }}><Stack spacing={1}><Typography variant="caption" color="text.secondary">{row.code}</Typography><Field.Text name="label" size="small" label="Label (English)" /><Field.Text name="label_bn" size="small" label="Label (Bangla)" /></Stack></TableCell>
        <TableCell sx={{ minWidth: 320 }}><Field.Text name="guidance" size="small" label="Guidance" /></TableCell>
        <TableCell><Field.Text name="sort_order" size="small" type="number" fullWidth={false} sx={{ width: 90 }} /></TableCell>
        <TableCell><Chip size="small" color={watchedEnabled ? 'success' : 'default'} label={watchedEnabled ? 'Active' : 'Disabled'} /><Field.Switch name="enabled" label="" slotProps={{ switch: { size: 'small', inputProps: { 'aria-label': `Enable ${row.label}` } } }} /></TableCell>
        <TableCell sx={{ minWidth: 250 }}><Stack spacing={1}><Field.Text name="reason" size="small" label="Change reason" /><Button size="small" disabled={busy || (watchedRowReason || '').trim().length < 8} onClick={handleSave}>Save</Button></Stack></TableCell>
      </TableRow>
    </FormProvider>
  );
}
