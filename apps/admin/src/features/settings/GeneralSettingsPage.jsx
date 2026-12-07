'use client';

import { useCallback, useEffect, useState } from 'react';
import Alert from '@mui/material/Alert';
import Box from '@mui/material/Box';
import Button from '@mui/material/Button';
import Card from '@mui/material/Card';
import CardContent from '@mui/material/CardContent';
import Grid from '@mui/material/Grid';
import Skeleton from '@mui/material/Skeleton';
import Stack from '@mui/material/Stack';
import TextField from '@mui/material/TextField';
import { DashboardContent } from 'src/layouts/dashboard';
import { useAuthContext } from 'src/auth/hooks';
import { hasPermission } from 'src/features/rbac/permissions';
import { RbacPageHeader } from 'src/features/rbac/components/RbacPageHeader';
import { generalSettingsApi } from './generalSettings.api';

const errorMessage = (error) => error?.response?.data?.message || 'Settings could not be saved. Please try again.';

export function GeneralSettingsPage() {
  const { user } = useAuthContext();
  const canManage = hasPermission(user, 'settings.general.manage');
  const [fields, setFields] = useState({});
  const [values, setValues] = useState({});
  const [reason, setReason] = useState('');
  const [loading, setLoading] = useState(false);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');

  const load = useCallback(async () => {
    setLoading(true);
    setError('');
    try {
      const response = await generalSettingsApi.get();
      setFields(response.data || {});
      setValues(Object.fromEntries(Object.entries(response.data || {}).map(([key, field]) => [key, field.value ?? ''])));
    } catch (cause) {
      setError(errorMessage(cause));
    } finally {
      setLoading(false);
    }
  }, []);

  useEffect(() => { if (canManage) load(); }, [canManage, load]);

  const save = async () => {
    setSaving(true);
    setError('');
    setNotice('');
    try {
      const response = await generalSettingsApi.update({ settings: values, reason: reason.trim() });
      setFields(response.data || {});
      setValues(Object.fromEntries(Object.entries(response.data || {}).map(([key, field]) => [key, field.value ?? ''])));
      setReason('');
      setNotice('Settings saved. The customer website reads these public identity and contact values from its branding endpoint.');
    } catch (cause) {
      setError(cause?.response?.data?.errors ? Object.values(cause.response.data.errors).flat().join(' ') : errorMessage(cause));
    } finally {
      setSaving(false);
    }
  };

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
            <Grid container spacing={2}>
              {Object.entries(fields).map(([key, field]) => (
                <Grid item xs={12} md={key === 'short_description' ? 12 : 6} key={key}>
                  <TextField fullWidth multiline={key === 'short_description'} minRows={key === 'short_description' ? 3 : undefined}
                    label={field.label} value={values[key] ?? ''} onChange={(event) => setValues((current) => ({ ...current, [key]: event.target.value }))} />
                </Grid>
              ))}
              <Grid item xs={12}>
                <TextField fullWidth required multiline minRows={2} label="Reason for change" value={reason}
                  onChange={(event) => setReason(event.target.value)} inputProps={{ maxLength: 1000 }} helperText="This reason is retained in the administrative audit log." />
              </Grid>
            </Grid>
          )}
          <Box sx={{ display: 'flex', justifyContent: 'flex-end', mt: 3 }}>
            <Button variant="contained" disabled={loading || saving || reason.trim().length < 5 || Object.keys(fields).length === 0} onClick={save}>
              {saving ? 'Saving…' : 'Save changes'}
            </Button>
          </Box>
        </CardContent>
      </Card>
    </DashboardContent>
  );
}
