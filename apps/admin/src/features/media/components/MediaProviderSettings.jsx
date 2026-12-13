'use client';

import { useEffect, useState } from 'react';

import Alert from '@mui/material/Alert';
import Button from '@mui/material/Button';
import Card from '@mui/material/Card';
import CardContent from '@mui/material/CardContent';
import Skeleton from '@mui/material/Skeleton';
import Stack from '@mui/material/Stack';
import Typography from '@mui/material/Typography';

import { StatusChip } from 'src/components/status';
import { useAppDispatch, useAppSelector } from 'src/store/hooks';
import { fetchMediaProviders, probeMediaProvider, selectMedia } from 'src/store/slices/mediaSlice';

export function MediaProviderSettings() {
  const dispatch = useAppDispatch();
  const { data: providersPayload, loading, error } = useAppSelector((state) => selectMedia(state).providers);
  const status = providersPayload?.data ?? null;
  const [probing, setProbing] = useState(false);
  const [probeResult, setProbeResult] = useState(null);
  const [probeError, setProbeError] = useState('');

  useEffect(() => {
    dispatch(fetchMediaProviders());
  }, [dispatch]);

  const testConnection = async () => {
    setProbing(true);
    setProbeError('');
    setProbeResult(null);
    try {
      const response = await dispatch(probeMediaProvider(status?.default_provider || 'bunny')).unwrap();
      setProbeResult(response.data || response);
    } catch (cause) {
      setProbeError(typeof cause === 'string' ? cause : cause?.response?.data?.message || 'Provider connection probe failed.');
    } finally {
      setProbing(false);
    }
  };

  if (error) return <Alert severity="error">{error}</Alert>;
  if (loading || !status) return <Stack spacing={1}><Skeleton variant="rounded" height={100} /><Skeleton variant="rounded" height={220} /></Stack>;

  const configured = [
    ['Stream library ID', Boolean(status.library_id)],
    ['Stream API credential', status.api_credential_configured],
    ['Read-only webhook signing key', status.webhook_signing_configured],
    ['CDN hostname', Boolean(status.cdn_hostname)],
    ['CDN token authentication key', status.cdn_token_auth_configured],
  ];

  return (
    <Stack spacing={2}>
      <Alert severity="info">Credentials are environment-managed and never returned to this screen. Set Bunny account and library options in the Bunny dashboard; this page only reports application configuration presence.</Alert>
      <Card><CardContent><Stack spacing={1.5}>
        <Stack direction="row" justifyContent="space-between" alignItems="center" gap={2} flexWrap="wrap">
          <Stack><Typography variant="h6">Media provider</Typography><Typography variant="body2" color="text.secondary">Default provider: {status.default_provider}</Typography></Stack>
          <Stack direction="row" spacing={1} alignItems="center" flexWrap="wrap">
            <StatusChip status={status.configured ? 'active' : 'warning'} label={status.configured ? 'Credentials configured · connection unverified' : 'Configuration incomplete'} />
            <Button variant="outlined" size="small" disabled={probing} onClick={testConnection}>
              {probing ? 'Testing…' : 'Test provider connection'}
            </Button>
          </Stack>
        </Stack>
        {probeError && <Alert severity="error">{probeError}</Alert>}
        {probeResult && (
          <Alert severity={probeResult.ok === false || probeResult.connected === false ? 'error' : 'success'}>
            {probeResult.message || (probeResult.connected === false ? 'Provider connection failed.' : 'Provider connection verified.')}
            {probeResult.latency_ms != null ? ` (${probeResult.latency_ms} ms)` : ''}
          </Alert>
        )}
        <Typography variant="body2">Bunny Stream is {status.bunny_enabled ? 'enabled' : 'disabled'}. Connection status is not probed from this screen.</Typography>
        <Typography variant="body2">Library: {status.library_id || 'Missing'} · CDN: {status.cdn_hostname || 'Missing'}</Typography>
        <Typography variant="body2">Maximum upload size: {Math.round(status.upload_limit_bytes / 1024 / 1024 / 1024)} GB · Network tier: {status.network_tier}</Typography>
        <Typography variant="body2">Upload signature lifetime: {status.upload_expiry_seconds}s · Playback token: {status.playback_token_ttl}s · Preview token: {status.preview_token_ttl}s</Typography>
        <Typography variant="body2">Requested upload resolutions: {status.resolutions?.join(', ') || 'Not configured'} · Last provider status check: {status.last_provider_status_check_at || 'None recorded'} · Last webhook: {status.last_webhook_at || 'None received'}</Typography>
        <Typography variant="body2">Original retention preference: {status.keep_original ? 'Requested' : 'Not requested'} (provider retention is managed in Bunny dashboard) · DRM: {status.drm_enabled ? 'Requested, but not implemented' : 'Disabled'}</Typography>
      </Stack></CardContent></Card>
      <Card><CardContent><Stack spacing={1.25}>
        <Typography variant="subtitle1">Configuration presence</Typography>
        {configured.map(([label, present]) => <Stack key={label} direction="row" justifyContent="space-between" alignItems="center"><Typography variant="body2">{label}</Typography><StatusChip status={present ? 'active' : 'not_configured'} label={present ? 'Present' : 'Missing'} /></Stack>)}
        <Typography variant="caption" color="text.secondary">Values come from deployment environment configuration. Enter or rotate them in the server secret store, then restart/reload Laravel configuration through your normal operations process.</Typography>
      </Stack></CardContent></Card>
      {!status.configured && <Alert severity="warning">Bunny uploads or protected playback will fail closed until the provider is enabled and required server-side, webhook, and CDN authentication settings are present.</Alert>}
      {status.configured && <Alert severity="warning">Credentials are present, but provider connectivity is unverified. Bunny settings are environment-managed. Customer playback also remains unavailable for accounts with a quality cap until provider-side rendition authorization can enforce that cap.</Alert>}
    </Stack>
  );
}
