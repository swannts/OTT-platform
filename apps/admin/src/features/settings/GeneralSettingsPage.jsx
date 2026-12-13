'use client';

import { z as zod } from 'zod';
import { useCallback, useEffect, useMemo, useState } from 'react';
import { useForm } from 'react-hook-form';
import { zodResolver } from '@hookform/resolvers/zod';
import Alert from '@mui/material/Alert';
import Box from '@mui/material/Box';
import Button from '@mui/material/Button';
import Card from '@mui/material/Card';
import CardContent from '@mui/material/CardContent';
import Grid from '@mui/material/Grid';
import Skeleton from '@mui/material/Skeleton';
import Stack from '@mui/material/Stack';
import { Form, Field } from 'src/components/hook-form';
import { DashboardContent } from 'src/layouts/dashboard';
import { useAuthContext } from 'src/auth/hooks';
import { PERMISSIONS, hasPermission } from 'src/features/rbac/permissions';
import { RbacPageHeader } from 'src/features/rbac/components/RbacPageHeader';
import { useAppDispatch, useAppSelector } from 'src/store/hooks';
import { fetchGeneralSettings, selectSettings, updateGeneralSettings } from 'src/store/slices/settingsSlice';

const errorMessage = (error) => error?.response?.data?.message || 'Settings could not be saved. Please try again.';
const GeneralSettingsSchema = zod.object({
  settings: zod.record(zod.string(), zod.string().optional().default('')).default({}),
  reason: zod.string().trim().min(5, 'Reason must be at least 5 characters.').max(1000),
});

export function GeneralSettingsPage() {
  const dispatch = useAppDispatch();
  const { data: settingsResponse, loading, error: fetchError } = useAppSelector((state) => selectSettings(state).generalSettings);
  const fields = useMemo(() => settingsResponse?.data || {}, [settingsResponse]);
  const { user } = useAuthContext();
  const canManage = hasPermission(user, PERMISSIONS.SETTINGS_GENERAL_MANAGE);
  const [saving, setSaving] = useState(false);
  const [actionError, setActionError] = useState('');
  const [notice, setNotice] = useState('');
  const error = actionError || fetchError;

  const methods = useForm({
    resolver: zodResolver(GeneralSettingsSchema),
    defaultValues: { settings: {}, reason: '' },
  });

  const load = useCallback(() => dispatch(fetchGeneralSettings()), [dispatch]);

  useEffect(() => { if (canManage) load(); }, [canManage, load]);

  useEffect(() => {
    if (!settingsResponse?.data) return;
    methods.reset({
      settings: Object.fromEntries(Object.entries(settingsResponse.data).map(([key, field]) => [key, field.value ?? ''])),
      reason: '',
    });
  }, [methods, settingsResponse]);

  const save = methods.handleSubmit(async (data) => {
    setSaving(true);
    setActionError('');
    setNotice('');
    try {
      await dispatch(updateGeneralSettings({ settings: data.settings, reason: data.reason.trim() })).unwrap();
      setNotice('Settings saved. The customer website reads these public identity and contact values from its branding endpoint.');
      await load();
    } catch (cause) {
      setActionError(typeof cause === 'string' ? cause : cause?.response?.data?.errors ? Object.values(cause.response.data.errors).flat().join(' ') : errorMessage(cause));
    } finally {
      setSaving(false);
    }
  });

  if (!canManage) {
    return <DashboardContent><Alert severity="error">You do not have permission to manage general platform settings.</Alert></DashboardContent>;
  }

  return (
    <DashboardContent>
      <RbacPageHeader title="General platform settings" description="Manage public business identity and contact information through the existing platform settings service." />
      <Card sx={{ mt: 3 }}>
        <CardContent>
          {error && <Alert severity="error" sx={{ mb: 2 }}>{error}</Alert>}
          {notice && <Alert severity="success" sx={{ mb: 2 }}>{notice}</Alert>}
          <Alert severity="info" sx={{ mb: 3 }}>Integration credentials, payment keys, and security policies are intentionally not editable in this general workspace.</Alert>
          {loading ? <Stack spacing={2}>{[1, 2, 3, 4].map((item) => <Skeleton key={item} height={56} />)}</Stack> : (
            <Form methods={methods} onSubmit={save}>
              <Grid container spacing={2}>
                {Object.entries(fields).map(([key, field]) => (
                  <Grid item xs={12} md={key === 'short_description' ? 12 : 6} key={key}>
                    <Field.Text
                      name={`settings.${key}`}
                      multiline={key === 'short_description'}
                      minRows={key === 'short_description' ? 3 : undefined}
                      label={field.label}
                    />
                  </Grid>
                ))}
                <Grid item xs={12}>
                  <Field.Text
                    name="reason"
                    multiline
                    minRows={2}
                    label="Reason for change *"
                    inputProps={{ maxLength: 1000 }}
                    helperText="This reason is retained in the administrative audit log."
                  />
                </Grid>
              </Grid>
              <Box sx={{ display: 'flex', justifyContent: 'flex-end', mt: 3 }}>
                <Button type="submit" variant="contained" disabled={loading || saving || Object.keys(fields).length === 0}>
                  {saving ? 'Saving…' : 'Save changes'}
                </Button>
              </Box>
            </Form>
          )}
        </CardContent>
      </Card>
    </DashboardContent>
  );
}
