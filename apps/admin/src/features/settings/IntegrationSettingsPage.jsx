'use client';

import { useCallback, useEffect, useState } from 'react';
import Alert from '@mui/material/Alert';
import Box from '@mui/material/Box';
import Button from '@mui/material/Button';
import Card from '@mui/material/Card';
import CardContent from '@mui/material/CardContent';
import Chip from '@mui/material/Chip';
import CircularProgress from '@mui/material/CircularProgress';
import FormControlLabel from '@mui/material/FormControlLabel';
import Grid from '@mui/material/Grid';
import MenuItem from '@mui/material/MenuItem';
import Stack from '@mui/material/Stack';
import Switch from '@mui/material/Switch';
import TextField from '@mui/material/TextField';
import Typography from '@mui/material/Typography';

import { DashboardContent } from 'src/layouts/dashboard';
import { useAuthContext } from 'src/auth/hooks';
import { PERMISSIONS, hasPermission } from 'src/features/rbac/permissions';
import { RbacPageHeader } from 'src/features/rbac/components/RbacPageHeader';
import { useAppDispatch } from 'src/store/hooks';
import { fetchIntegrationSettings, updateIntegrationSettings } from 'src/store/slices/settingsSlice';

const empty = {
  google: { enabled: false, client_id: '', redirect_uri: '', client_secret_configured: false },
  facebook: { enabled: false, client_id: '', redirect_uri: '', client_secret_configured: false },
  bunny: {
    enabled: false, default_provider: 'local', library_id: '', cdn_hostname: '', api_key_configured: false,
    read_only_api_key_configured: false, token_auth_key_configured: false,
    webhook_secret_configured: false, upload_expiry_seconds: 86400,
    playback_token_ttl: 300, preview_token_ttl: 300, resolutions: '240p,360p,480p,720p,1080p', keep_original: false,
  },
};

const errorMessage = (error) => {
  if (typeof error === 'string') return error;
  const firstValidationError = Object.values(error?.response?.data?.errors || {}).flat()[0];
  return firstValidationError || error?.response?.data?.message || error?.message || 'Integration settings could not be saved.';
};

function SecretField({ label, configured, value, onChange }) {
  return (
    <TextField
      fullWidth
      type="password"
      autoComplete="new-password"
      label={label}
      value={value}
      onChange={onChange}
      placeholder={configured ? 'Configured · leave blank to keep current value' : 'Enter secret'}
      helperText={configured ? 'A secret is already stored securely. Enter a new value only to rotate it.' : 'Stored encrypted. It will never be returned by the API.'}
    />
  );
}

function Status({ enabled, ready }) {
  return <Chip size="small" color={!enabled ? 'default' : ready ? 'success' : 'warning'} label={!enabled ? 'Disabled' : ready ? 'Enabled' : 'Needs credentials'} />;
}

export function IntegrationSettingsPage() {
  const dispatch = useAppDispatch();
  const { user } = useAuthContext();
  const canManage = hasPermission(user, PERMISSIONS.SETTINGS_INTEGRATIONS_MANAGE);
  const [values, setValues] = useState(empty);
  const [secrets, setSecrets] = useState({});
  const [loading, setLoading] = useState(true);
  const [saving, setSaving] = useState('');
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');

  const load = useCallback(async () => {
    setLoading(true);
    try {
      setValues({ ...empty, ...(await dispatch(fetchIntegrationSettings()).unwrap()) });
      setError('');
    } catch (requestError) {
      setError(errorMessage(requestError));
    } finally {
      setLoading(false);
    }
  }, [dispatch]);

  useEffect(() => { if (canManage) load(); else setLoading(false); }, [canManage, load]);

  const update = (provider, field, value) => setValues((current) => ({
    ...current,
    [provider]: { ...current[provider], [field]: value },
  }));

  const save = async (provider, fields) => {
    setSaving(provider);
    setError('');
    setNotice('');
    try {
      const payload = Object.fromEntries(fields.map((field) => [`${provider}_${field}`,
        field.includes('secret') || field.includes('api_key') || field.includes('token_auth') || field.includes('webhook_secret')
          ? (secrets[`${provider}_${field}`] || '')
          : values[provider][field],
      ]));
      const updated = await dispatch(updateIntegrationSettings(payload)).unwrap();
      setValues((current) => ({ ...current, [provider]: updated[provider] }));
      setSecrets((current) => Object.fromEntries(Object.entries(current).filter(([key]) => !key.startsWith(`${provider}_`))));
      setNotice(`${provider === 'bunny' ? 'Bunny Stream' : provider[0].toUpperCase() + provider.slice(1)} settings saved.`);
    } catch (requestError) {
      setError(errorMessage(requestError));
    } finally {
      setSaving('');
    }
  };

  if (!canManage) return <DashboardContent><Alert severity="error">You do not have permission to manage integration settings.</Alert></DashboardContent>;

  const text = (provider, field, label, props = {}) => (
    <TextField fullWidth label={label} value={values[provider][field] ?? ''} onChange={(event) => update(provider, field, event.target.value)} {...props} />
  );
  const toggle = (provider, label) => (
    <FormControlLabel control={<Switch checked={Boolean(values[provider].enabled)} onChange={(event) => update(provider, 'enabled', event.target.checked)} />} label={label} />
  );
  const secret = (provider, field, label, configuredField) => (
    <SecretField label={label} configured={values[provider][configuredField]} value={secrets[`${provider}_${field}`] || ''} onChange={(event) => setSecrets((current) => ({ ...current, [`${provider}_${field}`]: event.target.value }))} />
  );
  const providerCard = (provider, title, description, ready, fields, children) => (
    <Card>
      <CardContent>
        <Stack spacing={2.5}>
          <Stack direction="row" alignItems="flex-start" justifyContent="space-between" gap={2}>
            <Box><Typography variant="h6">{title}</Typography><Typography variant="body2" color="text.secondary">{description}</Typography></Box>
            <Status enabled={values[provider].enabled} ready={ready} />
          </Stack>
          {children}
          <Box><Button variant="contained" disabled={Boolean(saving) || loading} onClick={() => save(provider, fields)}>
            {saving === provider ? <CircularProgress size={20} color="inherit" /> : `Save ${title} settings`}
          </Button></Box>
        </Stack>
      </CardContent>
    </Card>
  );

  return (
    <DashboardContent>
      <RbacPageHeader title="Integrations" description="Configure identity providers and Bunny Stream credentials used by the platform." />
      <Stack spacing={2.5}>
        {error && <Alert severity="error">{error}</Alert>}
        {notice && <Alert severity="success">{notice}</Alert>}
        {loading ? <CircularProgress /> : <>
          {providerCard('google', 'Google sign-in', 'OAuth credentials used by the customer login flow.', values.google.client_id && values.google.client_secret_configured && values.google.redirect_uri, ['enabled', 'client_id', 'client_secret', 'redirect_uri'], <>
            {toggle('google', 'Allow Google sign-in')}
            <Grid container spacing={2}>
              <Grid item xs={12} md={6}>{text('google', 'client_id', 'OAuth client ID')}</Grid>
              <Grid item xs={12} md={6}>{text('google', 'redirect_uri', 'Authorized callback URL', { placeholder: 'https://your-domain/auth/google/callback' })}</Grid>
              <Grid item xs={12}>{secret('google', 'client_secret', 'OAuth client secret', 'client_secret_configured')}</Grid>
            </Grid>
          </>)}
          {providerCard('facebook', 'Facebook sign-in', 'OAuth credentials used by the customer login flow.', values.facebook.client_id && values.facebook.client_secret_configured && values.facebook.redirect_uri, ['enabled', 'client_id', 'client_secret', 'redirect_uri'], <>
            {toggle('facebook', 'Allow Facebook sign-in')}
            <Grid container spacing={2}>
              <Grid item xs={12} md={6}>{text('facebook', 'client_id', 'App ID')}</Grid>
              <Grid item xs={12} md={6}>{text('facebook', 'redirect_uri', 'Valid OAuth redirect URI', { placeholder: 'https://your-domain/auth/facebook/callback' })}</Grid>
              <Grid item xs={12}>{secret('facebook', 'client_secret', 'App secret', 'client_secret_configured')}</Grid>
            </Grid>
          </>)}
          {providerCard('bunny', 'Bunny Stream', 'Credentials and playback settings shared by media ingest, processing, playback, and webhooks.', values.bunny.library_id && values.bunny.api_key_configured && values.bunny.cdn_hostname && values.bunny.token_auth_key_configured && (values.bunny.webhook_secret_configured || values.bunny.read_only_api_key_configured), ['enabled', 'default_provider', 'library_id', 'api_key', 'read_only_api_key', 'cdn_hostname', 'token_auth_key', 'webhook_secret', 'upload_expiry_seconds', 'playback_token_ttl', 'preview_token_ttl', 'resolutions', 'keep_original'], <>
            <FormControlLabel control={<Switch checked={Boolean(values.bunny.enabled)} onChange={(event) => { update('bunny', 'enabled', event.target.checked); if (!event.target.checked && values.bunny.default_provider === 'bunny') update('bunny', 'default_provider', 'local'); }} />} label="Enable Bunny Stream" />
            <Grid container spacing={2}>
              <Grid item xs={12} md={6}><TextField select fullWidth label="Default media provider" value={values.bunny.default_provider} onChange={(event) => update('bunny', 'default_provider', event.target.value)}><MenuItem value="local">Local storage</MenuItem><MenuItem value="bunny">Bunny Stream</MenuItem></TextField></Grid>
              <Grid item xs={12} md={6}>{text('bunny', 'library_id', 'Video library ID')}</Grid>
              <Grid item xs={12} md={6}>{text('bunny', 'cdn_hostname', 'CDN hostname')}</Grid>
              <Grid item xs={12} md={6}>{secret('bunny', 'api_key', 'API key', 'api_key_configured')}</Grid>
              <Grid item xs={12} md={6}>{secret('bunny', 'read_only_api_key', 'Read-only API key', 'read_only_api_key_configured')}</Grid>
              <Grid item xs={12} md={6}>{secret('bunny', 'token_auth_key', 'Token authentication key', 'token_auth_key_configured')}</Grid>
              <Grid item xs={12} md={6}>{secret('bunny', 'webhook_secret', 'Webhook verification secret', 'webhook_secret_configured')}</Grid>
              <Grid item xs={12} md={4}>{text('bunny', 'upload_expiry_seconds', 'Upload URL expiry (seconds)', { type: 'number', inputProps: { min: 300, max: 86400 } })}</Grid>
              <Grid item xs={12} md={4}>{text('bunny', 'playback_token_ttl', 'Playback token TTL (seconds)', { type: 'number', inputProps: { min: 30, max: 3600 } })}</Grid>
              <Grid item xs={12} md={4}>{text('bunny', 'preview_token_ttl', 'Preview token TTL (seconds)', { type: 'number', inputProps: { min: 30, max: 3600 } })}</Grid>
              <Grid item xs={12} md={8}>{text('bunny', 'resolutions', 'Encoding resolutions', { helperText: 'Comma-separated, e.g. 240p,360p,480p,720p,1080p' })}</Grid>
              <Grid item xs={12} md={4}><FormControlLabel control={<Switch checked={Boolean(values.bunny.keep_original)} onChange={(event) => update('bunny', 'keep_original', event.target.checked)} />} label="Keep original upload" /></Grid>
            </Grid>
          </>)}
          <Card><CardContent><Stack spacing={1.5}>
            <Typography variant="h6">SSLCOMMERZ</Typography>
            <Typography variant="body2" color="text.secondary">SSLCOMMERZ is managed in Finance Operations, where its sandbox/production mode and merchant credentials are already configured.</Typography>
            <Box><Button href="/dashboard/finance" variant="outlined">Open Finance Operations</Button></Box>
          </Stack></CardContent></Card>
        </>}
      </Stack>
    </DashboardContent>
  );
}
