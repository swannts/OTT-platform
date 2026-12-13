'use client';

import { z as zod } from 'zod';
import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { useForm } from 'react-hook-form';
import { zodResolver } from '@hookform/resolvers/zod';
import Link from 'next/link';
import { useParams } from 'next/navigation';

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
import Grid from '@mui/material/Grid';
import MenuItem from '@mui/material/MenuItem';
import Stack from '@mui/material/Stack';
import Table from '@mui/material/Table';
import TableBody from '@mui/material/TableBody';
import TableCell from '@mui/material/TableCell';
import TableHead from '@mui/material/TableHead';
import TableRow from '@mui/material/TableRow';
import Typography from '@mui/material/Typography';

import { Form, Field } from 'src/components/hook-form';
import { DashboardContent } from 'src/layouts/dashboard';
import { AddFilesDialog } from 'src/components/upload/add-files-dialog';
import { useAuthContext } from 'src/auth/hooks';
import { StatusChip, ActionButton } from 'src/components/status';
import { KpiRowSkeleton, ChartCardSkeleton } from 'src/components/skeletons';
import { useAppDispatch, useAppSelector } from 'src/store/hooks';
import {
  activateMediaVersion,
  addMediaTrack,
  attachMediaToContent,
  clearMediaErrors,
  deleteMediaTrack,
  fetchMediaAssetDetail,
  fetchMediaAssetHistory,
  fetchMediaContentOptions,
  fetchMediaPreview,
  fetchMediaRenditions,
  fetchMediaVersions,
  proposeMediaReplacement,
  refreshMediaProvider,
  rollbackMediaVersion,
  selectMedia,
  updateMediaAsset,
} from 'src/store/slices/mediaSlice';
import { MediaUploadManager } from './components/MediaUploadManager';
import { RowActionsMenu } from 'src/components/row-actions-menu';

const TRACK_ROLES = ['main', 'dub', 'commentary', 'description', 'captions', 'forced', 'other'];
const CATEGORIES = ['movie', 'episode', 'trailer', 'teaser', 'standalone_video', 'promotional_video', 'video', 'audio', 'subtitle', 'poster', 'backdrop', 'thumbnail', 'artwork', 'other'];
const AssetMetadataSchema = zod.object({
  display_name: zod.string().trim().min(1, 'Display name is required.').max(255),
  category: zod.string().min(1),
  description: zod.string().max(5000).optional().default(''),
});
const TrackSchema = zod.object({
  kind: zod.string().min(1),
  language: zod.string().trim().min(1, 'Language code is required.').max(16).regex(/^[A-Za-z]{2,3}([-_][A-Za-z0-9]{2,8})?$/, 'Enter a valid language code (for example, en or bn).'),
  display_name: zod.string().optional().default(''),
  role: zod.string().min(1),
  is_default: zod.boolean().default(false),
  is_forced: zod.boolean().default(false),
  is_accessibility: zod.boolean().default(false),
  is_original: zod.boolean().default(false),
  is_dubbed: zod.boolean().default(false),
});
const ReplacementSchema = zod.object({
  version_id: zod.string().optional().default(''),
  reason: zod.string().trim().min(1, 'Reason for replacement is required.').max(2000),
});
const humanize = (value) => String(value || '—').replaceAll('_', ' ').replace(/\b\w/g, (letter) => letter.toUpperCase());
const formatBytes = (value) => {
  const bytes = Number(value || 0);
  if (bytes < 1024) return `${bytes} B`;
  if (bytes < 1024 ** 2) return `${(bytes / 1024).toFixed(1)} KB`;
  if (bytes < 1024 ** 3) return `${(bytes / 1024 ** 2).toFixed(1)} MB`;
  return `${(bytes / 1024 ** 3).toFixed(2)} GB`;
};
const normalizeRenditions = (value) => {
  if (Array.isArray(value)) return value;
  if (!value || typeof value !== 'object') return [];

  if (Array.isArray(value.variants)) {
    return value.variants.map((variant) => ({
      ...variant,
      format: variant.format || 'HLS',
      profile: variant.profile || variant.name,
      segment_count: variant.segment_count,
      bytes: variant.bytes ?? variant.playlist_bytes,
    }));
  }

  if (Array.isArray(value.available_resolutions)) {
    return value.available_resolutions.map((resolution) => ({
      format: 'HLS',
      profile: typeof resolution === 'string' ? resolution : resolution?.label || resolution?.resolution,
      bitrate: typeof resolution === 'object' ? resolution?.bitrate : null,
      bytes: typeof resolution === 'object' ? resolution?.bytes ?? resolution?.size_bytes : null,
      segment_count: typeof resolution === 'object' ? resolution?.segment_count : null,
    })).filter((rendition) => rendition.profile);
  }

  return [];
};

export function MediaAssetDetailsPage() {
  const params = useParams();
  const assetId = params?.id;
  const dispatch = useAppDispatch();
  const { data: assetPayload, loading: assetLoading, error: fetchError } = useAppSelector((state) => selectMedia(state).assetDetail);
  const asset = assetPayload?.data ?? null;
  const { user } = useAuthContext();
  const permissions = useMemo(() => new Set(user?.permissions || []), [user?.permissions]);
  const [versions, setVersions] = useState([]);
  const [renditions, setRenditions] = useState([]);
  const [history, setHistory] = useState([]);
  const [preview, setPreview] = useState(null);
  const videoRef = useRef(null);
  const hlsRef = useRef(null);
  const [qualityLevels, setQualityLevels] = useState([]);
  const [subtitleTracks, setSubtitleTracks] = useState([]);
  const [replacementDialogOpen, setReplacementDialogOpen] = useState(false);
  const [contentOptions, setContentOptions] = useState([]);
  const [contentSearch, setContentSearch] = useState('');
  const [trackToRemove, setTrackToRemove] = useState(null);
  const [trackPickerOpen, setTrackPickerOpen] = useState(false);
  const [trackFile, setTrackFile] = useState(null);
  const [initialLoading, setInitialLoading] = useState(true);
  const [busy, setBusy] = useState(false);
  const [localError, setLocalError] = useState('');
  const [notice, setNotice] = useState('');
  const loading = initialLoading || (assetLoading && !asset);
  const error = localError || fetchError;

  const previewMethods = useForm({ defaultValues: { quality: -1, subtitle: -1 } });
  const assetMethods = useForm({
    resolver: zodResolver(AssetMetadataSchema),
    defaultValues: { display_name: '', description: '', category: 'video' },
  });
  const attachMethods = useForm({ defaultValues: { content: null } });
  const trackMethods = useForm({
    resolver: zodResolver(TrackSchema),
    defaultValues: {
      kind: 'subtitle',
      language: 'en',
      display_name: '',
      role: 'main',
      is_default: false,
      is_forced: false,
      is_accessibility: false,
      is_original: false,
      is_dubbed: false,
    },
  });
  const replacementMethods = useForm({
    resolver: zodResolver(ReplacementSchema),
    defaultValues: { version_id: '', reason: '' },
  });

  const { reset: resetAssetForm } = assetMethods;
  const { setValue: setPreviewValue } = previewMethods;

  const selectedContent = attachMethods.watch('content');
  const trackKind = trackMethods.watch('kind');
  const replacementReason = replacementMethods.watch('reason');

  const load = useCallback(async (showLoading = true) => {
    if (!assetId) return;
    if (showLoading) setInitialLoading(true);
    setLocalError('');
    try {
      const [assetResponse, versionsResponse, renditionsResponse, historyResponse] = await Promise.all([
        dispatch(fetchMediaAssetDetail(assetId)).unwrap(),
        permissions.has('media.view') ? dispatch(fetchMediaVersions(assetId)).unwrap() : Promise.resolve({ data: [] }),
        permissions.has('media.view') ? dispatch(fetchMediaRenditions(assetId)).unwrap().catch(() => ({ data: [] })) : Promise.resolve({ data: [] }),
        permissions.has('media.view') ? dispatch(fetchMediaAssetHistory(assetId)).unwrap().catch(() => ({ data: [] })) : Promise.resolve({ data: [] }),
      ]);
      resetAssetForm({
        display_name: assetResponse?.data?.display_name || '',
        description: assetResponse?.data?.description || '',
        category: assetResponse?.data?.category || 'video',
      });
      setVersions(versionsResponse.data || []);
      setRenditions(normalizeRenditions(renditionsResponse?.data));
      setHistory(historyResponse.data || []);
    } catch (cause) {
      setLocalError(typeof cause === 'string' ? cause : cause?.response?.data?.message || 'Asset details could not be loaded.');
    } finally {
      setInitialLoading(false);
    }
  }, [assetId, dispatch, permissions, resetAssetForm]);

  const refreshAfterUpload = useCallback(async () => {
    try {
      const [, versionsResponse] = await Promise.all([
        dispatch(fetchMediaAssetDetail(assetId)).unwrap(),
        dispatch(fetchMediaVersions(assetId)).unwrap(),
      ]);
      setVersions(versionsResponse.data || []);
    } catch (cause) {
      setLocalError(typeof cause === 'string' ? cause : cause?.response?.data?.message || 'The uploaded version is saved, but the version list could not be refreshed.');
    }
  }, [assetId, dispatch]);

  useEffect(() => {
    const timer = window.setTimeout(() => { void load(); }, 0);
    return () => window.clearTimeout(timer);
  }, [load]);

  useEffect(() => {
    if (!permissions.has('media.preview') || !assetId || !['ready', 'processing'].includes(asset?.status)) return undefined;
    let active = true;
    dispatch(fetchMediaPreview(assetId)).unwrap().then((response) => { if (active) setPreview(response.data); })
      .catch(() => { if (active) setPreview(null); });
    return () => { active = false; };
  }, [asset?.status, assetId, permissions]);

  useEffect(() => {
    if (!permissions.has('media.preview') || !assetId || !preview?.manifest_url) return undefined;
    let delayMs = 90000;
    if (preview.expires_at) {
      delayMs = new Date(preview.expires_at).getTime() - Date.now() - 20000;
    } else if (preview.ttl_seconds) {
      delayMs = (Number(preview.ttl_seconds) - 20) * 1000;
    }
    const timer = window.setTimeout(() => {
      dispatch(fetchMediaPreview(assetId)).unwrap()
        .then((response) => { if (response?.data) setPreview(response.data); })
        .catch(() => {});
    }, Math.max(15000, delayMs));
    return () => window.clearTimeout(timer);
  }, [assetId, permissions, preview?.expires_at, preview?.manifest_url, preview?.ttl_seconds]);

  useEffect(() => {
    const video = videoRef.current;
    const manifestUrl = preview?.manifest_url;
    if (!video || !manifestUrl) return undefined;

    let cancelled = false;
    const resumeTime = video.currentTime || 0;
    const wasPlaying = !video.paused && !video.ended;

    const cleanupHls = () => {
      if (hlsRef.current) {
        hlsRef.current.destroy();
        hlsRef.current = null;
      }
    };

    const restorePlayback = () => {
      if (resumeTime > 0) {
        try { video.currentTime = resumeTime; } catch { /* ignore seek errors */ }
      }
      if (wasPlaying) {
        video.play().catch(() => {});
      }
    };

    import('hls.js')
      .then(({ default: Hls }) => {
        if (cancelled) return;
        cleanupHls();
        if (Hls?.isSupported?.()) {
          const hls = new Hls({ enableWorker: true });
          hlsRef.current = hls;
          hls.on(Hls.Events.MANIFEST_PARSED, () => {
            if (cancelled) return;
            setQualityLevels(
              (hls.levels || []).map((level, index) => ({
                index,
                label: level.height ? `${level.height}p` : `Level ${index + 1}`,
                bitrate: level.bitrate,
              }))
            );
            setPreviewValue('quality', -1);
            setSubtitleTracks(
              (hls.subtitleTracks || []).map((sub, index) => ({
                index,
                label: sub.name || sub.lang || `Subtitle ${index + 1}`,
              }))
            );
            setPreviewValue('subtitle', -1);
            restorePlayback();
          });
          hls.on(Hls.Events.SUBTITLE_TRACKS_UPDATED, () => {
            if (cancelled) return;
            setSubtitleTracks(
              (hls.subtitleTracks || []).map((sub, index) => ({
                index,
                label: sub.name || sub.lang || `Subtitle ${index + 1}`,
              }))
            );
          });
          hls.loadSource(manifestUrl);
          hls.attachMedia(video);
        } else if (video.canPlayType('application/vnd.apple.mpegurl')) {
          setQualityLevels([]);
          setSubtitleTracks([]);
          video.src = manifestUrl;
          restorePlayback();
        } else {
          setQualityLevels([]);
          setSubtitleTracks([]);
          video.src = manifestUrl;
          restorePlayback();
        }
      })
      .catch(() => {
        if (cancelled) return;
        setQualityLevels([]);
        setSubtitleTracks([]);
        video.src = manifestUrl;
      });

    return () => {
      cancelled = true;
      cleanupHls();
    };
  }, [preview?.manifest_url, setPreviewValue]);

  useEffect(() => {
    if (!permissions.has('content.view') || contentSearch.trim().length < 2) {
      const timer = window.setTimeout(() => setContentOptions([]), 0);
      return () => window.clearTimeout(timer);
    }
    let active = true;
    const timer = window.setTimeout(() => {
      dispatch(fetchMediaContentOptions(contentSearch.trim())).unwrap().then((response) => {
        if (active) setContentOptions(response.data || []);
      }).catch((cause) => { if (active) setLocalError(cause.response?.data?.message || 'Content options could not be loaded.'); });
    }, 250);
    return () => { active = false; window.clearTimeout(timer); };
  }, [contentSearch, permissions]);

  const perform = async (operation, successMessage) => {
    setBusy(true);
    setLocalError('');
    setNotice('');
    try {
      await operation();
      setNotice(successMessage);
      await load(false);
    } catch (cause) {
      setLocalError(cause.response?.data?.message || 'The media operation could not be completed.');
    } finally {
      setBusy(false);
    }
  };

  const attach = attachMethods.handleSubmit((formData) => {
    if (!formData.content) return;
    perform(() => dispatch(attachMediaToContent({ assetId: asset.id, contentId: formData.content.id, contentType: formData.content.type })).unwrap(), 'Asset attached to the selected draft content.');
  });

  const saveAssetDetails = assetMethods.handleSubmit((formData) => {
    perform(() => dispatch(updateMediaAsset({ assetId: asset.id, payload: formData })).unwrap(), 'Asset details updated.');
  });

  const addTrack = trackMethods.handleSubmit(async (formData) => {
    if (!trackFile) { setLocalError('Choose a track file before submitting.'); return; }
    const body = new FormData();
    body.append('file', trackFile, trackFile.name);
    Object.entries(formData).forEach(([key, value]) => {
      if (typeof value === 'boolean') body.append(key, value ? '1' : '0');
      else if (value !== '' && value != null) body.append(key, String(value));
    });
    await perform(() => dispatch(addMediaTrack({ assetId: asset.id, body })).unwrap(), 'Track uploaded. Existing playback remains available while its new rendition is processed.');
    trackMethods.reset({ ...formData, display_name: '' });
    setTrackFile(null);
  });

  const removeTrack = (trackAsset) => {
    perform(() => dispatch(deleteMediaTrack({ assetId: asset.id, trackAssetId: trackAsset.id })).unwrap(), 'Track removal was queued for processing.');
    setTrackToRemove(null);
  };

  const submitReplacementProposal = replacementMethods.handleSubmit(async (formData) => {
    await perform(
      () => dispatch(proposeMediaReplacement({
        assetId: asset.id,
        payload: {
          version_id: formData.version_id ? Number(formData.version_id) : undefined,
          reason: formData.reason.trim(),
        },
      })).unwrap(),
      'Replacement request submitted for approval.'
    );
    setReplacementDialogOpen(false);
    replacementMethods.reset({ version_id: '', reason: '' });
  });

  const replacementSource = [...versions]
    .filter((version) => !version.archived)
    .sort((first, second) => Number(second.version) - Number(first.version))[0] || asset;

  if (loading) {
    return (
      <DashboardContent>
        <Stack spacing={2.5}>
          <KpiRowSkeleton count={4} />
          <ChartCardSkeleton height={220} />
          <ChartCardSkeleton height={180} />
        </Stack>
      </DashboardContent>
    );
  }

  return (
    <DashboardContent>
      <Stack spacing={2.5}>
        <Stack direction={{ xs: 'column', sm: 'row' }} justifyContent="space-between" alignItems={{ sm: 'center' }} flexWrap="wrap" spacing={1} sx={{ minWidth: 0 }}>
          <Box sx={{ minWidth: 0, flex: '1 1 320px' }}>
            <Button component={Link} href={permissions.has('media.view') ? '/dashboard/media' : '/dashboard'} size="small" sx={{ mb: 0.5, ml: -1 }}>{permissions.has('media.view') ? '← Media operations' : '← Dashboard'}</Button>
            <Typography variant="h4">{asset?.display_name || asset?.original_name || `Asset ${assetId}`}</Typography>
            <Typography variant="body2" color="text.secondary">{asset?.original_name} · Version {asset?.version} · {humanize(asset?.category)}</Typography>
          </Box>
          <Stack direction="row" spacing={1} flexWrap="wrap" useFlexGap sx={{ minWidth: 0, maxWidth: '100%' }}>
            <StatusChip status={asset?.status} label={humanize(asset?.status)} />
            <StatusChip status={asset?.quality_status} label={`QC: ${humanize(asset?.quality_status)}`} />
            <Chip size="small" label={`Provider: ${humanize(asset?.processing_provider || 'local')}`} variant="outlined" />
            {asset?.is_active_version && <StatusChip status="active" label="Active version" />}
          </Stack>
        </Stack>
        {error && <Alert severity="error" onClose={() => { setLocalError(''); dispatch(clearMediaErrors()); }}>{error}</Alert>}
        {notice && <Alert severity="success" onClose={() => setNotice('')}>{notice}</Alert>}

        <Grid container spacing={2} sx={{ minWidth: 0 }}>
          <Grid item xs={12} md={7} sx={{ minWidth: 0 }}>
            <Card sx={{ width: '100%', minWidth: 0 }}><CardContent sx={{ minWidth: 0 }}>
              <Typography variant="h6" sx={{ mb: 2 }}>Asset information</Typography>
              <Grid container spacing={2} sx={{ minWidth: 0 }}>
                {[
                  ['Source size', formatBytes(asset?.size_bytes)], ['Resolution', asset?.resolution || 'Not available'],
                  ['Duration', asset?.duration_seconds ? `${Math.round(asset.duration_seconds)} seconds` : 'Not available'],
                  ['Aspect ratio', asset?.aspect_ratio || 'Not available'], ['Frame rate', asset?.frame_rate || 'Not available'],
                  ['Video codec', asset?.codec || 'Not available'], ['Audio codec', asset?.audio_codec || 'Not available'],
                  ['Bitrate', asset?.bitrate ? `${Math.round(Number(asset.bitrate) / 1000)} kbps` : 'Not available'],
                  ['Container', asset?.mime_type || asset?.extension || 'Not available'], ['Storage', asset?.storage_provider || 'Not available'],
                  ['Provider video ID', asset?.provider_video_id || 'Not available'],
                  ['Provider status', asset?.provider_status || 'Not available'],
                  ['Provider error', asset?.provider_error_code || 'None'],
                  ['Available resolutions', asset?.provider_metadata?.available_resolutions?.join(', ') || 'Not available'],
                  ['Provider duration', asset?.provider_metadata?.duration ? `${asset.provider_metadata.duration} seconds` : 'Not available'],
                  ['Provider storage', asset?.provider_metadata?.storage_size ? formatBytes(asset.provider_metadata.storage_size) : 'Not available'],
                  ['Encoding progress', Number.isFinite(asset?.provider_metadata?.encode_progress) ? `${asset.provider_metadata.encode_progress}%` : 'Not available'],
                  ['Last provider sync', asset?.provider_synced_at ? new Date(asset.provider_synced_at).toLocaleString() : 'Not available'],
                  ['Checksum', asset?.checksum || 'Not available'], ['Uploaded by', asset?.uploader?.name || 'Unknown'],
                  ['Uploaded', asset?.created_at ? new Date(asset.created_at).toLocaleString() : 'Unknown'],
                  ['Updated', asset?.updated_at ? new Date(asset.updated_at).toLocaleString() : 'Unknown'], ['Failure', asset?.failure_code || 'None'],
                ].map(([label, value]) => <Grid item xs={6} sm={4} key={label} sx={{ minWidth: 0 }}><Typography variant="caption" color="text.secondary">{label}</Typography><Typography variant="body2" title={String(value)} sx={{ minWidth: 0, overflowWrap: 'anywhere', wordBreak: 'break-word' }}>{value}</Typography></Grid>)}
              </Grid>
              {asset?.quality_notes && <Alert severity={asset.quality_status === 'rejected' ? 'error' : 'info'} sx={{ mt: 2 }}><Typography variant="subtitle2">Quality review</Typography>{asset.quality_notes}<Typography variant="caption" display="block">{asset.quality_reviewer?.name || 'Reviewer unavailable'} · {asset.quality_reviewed_at ? new Date(asset.quality_reviewed_at).toLocaleString() : 'Date unavailable'}</Typography></Alert>}
              {asset?.latest_processing_job && <Box sx={{ mt: 2, p: 1.5, bgcolor: 'background.neutral', borderRadius: 1.5 }}><Typography variant="subtitle2">Latest processing attempt</Typography><Typography variant="body2">{humanize(asset.latest_processing_job.stage)}{asset?.processing_provider === 'bunny' && !Number.isFinite(asset?.provider_metadata?.encode_progress) ? '' : ` · ${asset?.processing_provider === 'bunny' ? asset.provider_metadata.encode_progress : asset.latest_processing_job.progress ?? 0}%`} · {humanize(asset.latest_processing_job.status)}</Typography>{asset.latest_processing_job.failure_message && <Typography variant="caption" color="error.main">{asset.latest_processing_job.failure_message}</Typography>}</Box>}
              {permissions.has('media.processing.manage') && asset?.processing_provider === 'bunny' && <Button sx={{ mt: 2 }} variant="outlined" disabled={busy} onClick={() => perform(() => dispatch(refreshMediaProvider(asset.id)).unwrap(), 'Bunny status refreshed from the provider API.')}>Refresh provider status</Button>}
            </CardContent></Card>
          </Grid>
          <Grid item xs={12} md={5} sx={{ minWidth: 0 }}>
            <Card sx={{ width: '100%', minWidth: 0 }}><CardContent sx={{ minWidth: 0 }}>
              <Typography variant="h6" sx={{ mb: 1.5 }}>Authorized preview</Typography>
              {preview?.manifest_url ? (
                <Stack spacing={1.25}>
                  <Box component="video" ref={videoRef} controls preload="metadata" poster={preview.poster_url} sx={{ display: 'block', width: '100%', maxWidth: '100%', minWidth: 0, bgcolor: 'common.black', borderRadius: 1.5, aspectRatio: '16 / 9' }} />
                  {(qualityLevels.length > 0 || subtitleTracks.length > 0) && (
                    <Form methods={previewMethods}>
                      <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1}>
                        {qualityLevels.length > 0 && (
                          <Field.Select
                            name="quality"
                            size="small"
                            label="Quality"
                            onChange={(event) => {
                              const next = Number(event.target.value);
                              previewMethods.setValue('quality', next);
                              if (hlsRef.current) hlsRef.current.currentLevel = next;
                            }}
                          >
                            <MenuItem value={-1}>Auto</MenuItem>
                            {qualityLevels.map((level) => (
                              <MenuItem key={level.index} value={level.index}>
                                {level.label}{level.bitrate ? ` (${Math.round(level.bitrate / 1000)} kbps)` : ''}
                              </MenuItem>
                            ))}
                          </Field.Select>
                        )}
                        {subtitleTracks.length > 0 && (
                          <Field.Select
                            name="subtitle"
                            size="small"
                            label="Subtitles"
                            onChange={(event) => {
                              const next = Number(event.target.value);
                              previewMethods.setValue('subtitle', next);
                              if (hlsRef.current) {
                                hlsRef.current.subtitleTrack = next;
                                hlsRef.current.subtitleDisplay = next >= 0;
                              }
                            }}
                          >
                            <MenuItem value={-1}>Off</MenuItem>
                            {subtitleTracks.map((sub) => (
                              <MenuItem key={sub.index} value={sub.index}>{sub.label}</MenuItem>
                            ))}
                          </Field.Select>
                        )}
                      </Stack>
                    </Form>
                  )}
                  {preview?.dash_url && (
                    <Box sx={{ p: 1, bgcolor: 'background.neutral', borderRadius: 1 }}>
                      <Typography variant="caption" color="text.secondary" display="block">DASH manifest URL</Typography>
                      <Typography variant="caption" sx={{ wordBreak: 'break-all' }}>{preview.dash_url}</Typography>
                    </Box>
                  )}
                  <Typography variant="caption" color="text.secondary" display="block">Preview links expire after 2 minutes and refresh automatically before expiry.</Typography>
                </Stack>
              ) : (
                <Alert severity="info" sx={{ minWidth: 0, '& .MuiAlert-message': { minWidth: 0, overflowWrap: 'anywhere' } }}>{permissions.has('media.preview') ? 'A private preview is available after a rendition has been generated.' : 'Your role does not include preview permission.'}</Alert>
              )}
            </CardContent></Card>
          </Grid>
        </Grid>

        {permissions.has('media.update') && <Card><Form methods={assetMethods} onSubmit={saveAssetDetails}><CardContent><Stack spacing={1.5}>
          <Box><Typography variant="h6">Catalog metadata</Typography><Typography variant="body2" color="text.secondary">This changes the media-library record; it does not publish or rename the original source file.</Typography></Box>
          <Grid container spacing={1.5}>
            <Grid item xs={12} md={5}><Field.Text name="display_name" label="Display name *" inputProps={{ maxLength: 255 }} /></Grid>
            <Grid item xs={12} md={3}><Field.Select name="category" label="Category">{CATEGORIES.map((category) => <MenuItem key={category} value={category}>{humanize(category)}</MenuItem>)}</Field.Select></Grid>
            <Grid item xs={12} md={12}><Field.Text name="description" multiline minRows={2} label="Description" inputProps={{ maxLength: 5000 }} /></Grid>
          </Grid>
          <Box><Button type="submit" variant="contained" disabled={busy}>Save metadata</Button></Box>
        </Stack></CardContent></Form></Card>}

        {permissions.has('media.update') && permissions.has('content.update') && <Card><CardContent>
          <Stack spacing={1.5}>
            <Box><Typography variant="h6">Attach to draft content</Typography><Typography variant="body2" color="text.secondary">Published content is protected; use the review and publishing workflow for live titles.</Typography></Box>
            <Form methods={attachMethods} onSubmit={attach}>
              <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1.5} alignItems={{ sm: 'flex-start' }}>
                <Field.Autocomplete name="content" fullWidth options={contentOptions} label="Search draft titles" helperText="Type at least two characters." inputValue={contentSearch} onInputChange={(_, value) => setContentSearch(value)} getOptionLabel={(option) => `${option.title} · ${humanize(option.type)} · ${option.status}`} isOptionEqualToValue={(option, value) => option.type === value.type && option.id === value.id} />
                <Button type="submit" variant="contained" disabled={!selectedContent || busy}>Attach asset</Button>
              </Stack>
            </Form>
            {(asset?.content_attachments || []).length > 0 && <Stack direction="row" flexWrap="wrap" gap={1}>{asset.content_attachments.map((item) => <Chip key={`${item.type}:${item.id}`} label={`${item.title} · ${humanize(item.type)} · ${item.status}`} />)}</Stack>}
          </Stack>
        </CardContent></Card>}

        {permissions.has('media.update') && permissions.has('media.upload') && <MediaUploadManager replacementAsset={replacementSource} onCompleted={refreshAfterUpload} />}

        <Card><CardContent>
          <Stack direction={{ xs: 'column', sm: 'row' }} justifyContent="space-between" alignItems={{ sm: 'center' }} spacing={1} sx={{ mb: 1.5 }}>
            <Box><Typography variant="h6">Source versions</Typography><Typography variant="body2" color="text.secondary">Activation requires a ready, quality-approved source. Published titles require the publishing workflow.</Typography></Box>
            <Stack direction="row" spacing={1} flexWrap="wrap" useFlexGap>
              {permissions.has('media.update') && <Button variant="outlined" color="warning" disabled={busy} onClick={() => { replacementMethods.reset({ version_id: String(replacementSource?.id || ''), reason: '' }); setReplacementDialogOpen(true); }}>Propose replacement for published content</Button>}
              {permissions.has('media.version.activate') && !asset?.is_active_version && <Button variant="outlined" disabled={busy || asset?.status !== 'ready' || asset?.quality_status !== 'approved'} onClick={() => perform(() => dispatch(activateMediaVersion(asset.id)).unwrap(), 'Version activated for draft content.')}>Activate this version</Button>}
            </Stack>
          </Stack>
          <Table size="small"><TableHead><TableRow><TableCell>Version</TableCell><TableCell>Filename</TableCell><TableCell>Status</TableCell><TableCell>Quality</TableCell><TableCell>Uploaded</TableCell><TableCell align="right">Action</TableCell></TableRow></TableHead>
            <TableBody>{versions.map((version) => <TableRow key={version.id} selected={version.is_active}>
              <TableCell>v{version.version}{version.is_active && <StatusChip sx={{ ml: 1 }} status="active" label="Active" />}</TableCell><TableCell>{version.original_name}</TableCell><TableCell>{humanize(version.status)}</TableCell><TableCell>{humanize(version.quality_status)}</TableCell><TableCell>{version.created_at ? new Date(version.created_at).toLocaleString() : '—'}</TableCell>
              <TableCell align="right"><RowActionsMenu>{permissions.has('media.version.rollback') && !version.is_active && <ActionButton action="activate" disabled={busy || version.status !== 'ready' || version.quality_status !== 'approved'} onClick={() => perform(() => dispatch(rollbackMediaVersion({ assetId: asset.id, versionId: version.id })).unwrap(), `Version ${version.version} activated for draft content.`)}>Activate / rollback</ActionButton>}</RowActionsMenu></TableCell>
            </TableRow>)}{!versions.length && <TableRow><TableCell colSpan={6}>No replacement versions are recorded.</TableCell></TableRow>}</TableBody>
          </Table>
        </CardContent></Card>

        <Card><CardContent>
          <Stack direction={{ xs: 'column', sm: 'row' }} justifyContent="space-between" alignItems={{ sm: 'center' }} spacing={1} sx={{ mb: 2 }}>
            <Box>
              <Typography variant="h6">Audio and subtitle tracks</Typography>
              <Typography variant="body2" color="text.secondary">Manage language and accessibility options for this title.</Typography>
            </Box>
            <Chip size="small" variant="outlined" label={`${asset?.asset_tracks?.length || 0} ${asset?.asset_tracks?.length === 1 ? 'track' : 'tracks'}`} />
          </Stack>

          <Stack spacing={1}>
            {(asset?.asset_tracks || []).map((item) => {
              const canRemove = item.kind === 'subtitle' ? permissions.has('media.subtitles.manage') : permissions.has('media.audio.manage');
              const flags = [item.is_default && 'Default', item.is_forced && 'Forced', item.is_accessibility && 'Accessibility', item.is_original && 'Original', item.is_dubbed && 'Dubbed'].filter(Boolean);
              return (
                <Box key={item.id} sx={{ display: 'flex', alignItems: { xs: 'flex-start', sm: 'center' }, justifyContent: 'space-between', gap: 2, p: 1.5, border: 1, borderColor: 'divider', borderRadius: 1.5, minWidth: 0 }}>
                  <Box sx={{ minWidth: 0, flex: 1 }}>
                    <Typography variant="subtitle2" noWrap title={item.display_name || item.original_name}>{item.display_name || item.original_name}</Typography>
                    <Stack direction="row" spacing={0.75} useFlexGap flexWrap="wrap" sx={{ mt: 0.75 }}>
                      <Chip size="small" label={humanize(item.kind)} />
                      <Chip size="small" variant="outlined" label={item.language?.toUpperCase() || 'Language not set'} />
                      <Chip size="small" variant="outlined" label={humanize(item.role)} />
                      <Typography variant="caption" color="text.secondary" sx={{ alignSelf: 'center' }}>{formatBytes(item.size_bytes)}</Typography>
                      {flags.map((flag) => <Chip key={flag} size="small" color={flag === 'Accessibility' ? 'info' : 'default'} variant="outlined" label={flag} />)}
                    </Stack>
                  </Box>
                  {canRemove && <ActionButton action="remove" disabled={busy} onClick={() => setTrackToRemove(item)}>Remove</ActionButton>}
                </Box>
              );
            })}
            {!asset?.asset_tracks?.length && <Box sx={{ textAlign: 'center', py: 3, px: 2, border: 1, borderStyle: 'dashed', borderColor: 'divider', borderRadius: 1.5 }}>
              <Typography variant="subtitle2">No additional tracks yet</Typography>
              <Typography variant="body2" color="text.secondary">Add subtitle or audio tracks to make playback accessible to more viewers.</Typography>
            </Box>}
          </Stack>

          {(permissions.has('media.subtitles.manage') || permissions.has('media.audio.manage')) && <Box sx={{ mt: 2.5, p: { xs: 1.5, sm: 2 }, bgcolor: 'background.neutral', borderRadius: 2 }}>
            <Form methods={trackMethods} onSubmit={addTrack}>
              <Stack spacing={1.75}>
                <Box>
                  <Typography variant="subtitle1" fontWeight={600}>Add a track</Typography>
                  <Typography variant="caption" color="text.secondary">Choose the language, format, and accessibility options before uploading.</Typography>
                </Box>
                <Grid container spacing={1.5}>
                  <Grid item xs={12} sm={6} md={3}>
                    <Field.Select
                      name="kind"
                      size="small"
                      label="Track type"
                      onChange={(event) => {
                        trackMethods.setValue('kind', event.target.value);
                        setTrackFile(null);
                      }}
                    >
                      {['subtitle', 'audio'].filter((kind) => kind === 'subtitle' ? permissions.has('media.subtitles.manage') : permissions.has('media.audio.manage')).map((kind) => <MenuItem key={kind} value={kind}>{humanize(kind)}</MenuItem>)}
                    </Field.Select>
                  </Grid>
                  <Grid item xs={12} sm={6} md={2}><Field.Text name="language" size="small" label="Language code *" inputProps={{ maxLength: 16 }} helperText="For example, en or bn" /></Grid>
                  <Grid item xs={12} sm={6} md={3}><Field.Text name="display_name" size="small" label="Display name" placeholder={trackKind === 'subtitle' ? 'English subtitles' : 'Bangla audio'} /></Grid>
                  <Grid item xs={12} sm={6} md={2}><Field.Select name="role" size="small" label="Track role">{TRACK_ROLES.map((role) => <MenuItem key={role} value={role}>{humanize(role)}</MenuItem>)}</Field.Select></Grid>
                  <Grid item xs={12} md={2}><Button fullWidth variant="outlined" onClick={() => setTrackPickerOpen(true)} sx={{ minHeight: 40, overflow: 'hidden', textOverflow: 'ellipsis', whiteSpace: 'nowrap' }}>{trackFile?.name || 'Choose file'}</Button></Grid>
                  <Grid item xs={12}>
                    <Stack direction={{ xs: 'column', sm: 'row' }} justifyContent="space-between" alignItems={{ sm: 'center' }} spacing={1.5}>
                      <Stack direction="row" flexWrap="wrap" useFlexGap gap={{ xs: 0.5, sm: 1 }}>
                        {[
                          ['is_default', 'Default'], ['is_forced', 'Forced'], ['is_accessibility', 'Accessibility'],
                          ...(trackKind === 'audio' ? [['is_original', 'Original'], ['is_dubbed', 'Dubbed']] : []),
                        ].map(([key, label]) => <Field.Switch key={key} name={key} sx={{ mr: 1 }} slotProps={{ switch: { size: 'small' } }} label={<Typography variant="body2">{label}</Typography>} />)}
                      </Stack>
                      <Button type="submit" variant="contained" disabled={busy || !trackFile || (trackKind === 'subtitle' ? !permissions.has('media.subtitles.manage') : !permissions.has('media.audio.manage'))} sx={{ flexShrink: 0 }}>
                        {busy ? 'Uploading…' : 'Upload track'}
                      </Button>
                    </Stack>
                  </Grid>
                </Grid>
              </Stack>
            </Form>
          </Box>}
        </CardContent></Card>

        <AddFilesDialog
          open={trackPickerOpen}
          onClose={() => setTrackPickerOpen(false)}
          onUpload={(files) => setTrackFile(files[0])}
          accept={trackKind === 'subtitle' ? { 'text/vtt': ['.vtt'], 'application/x-subrip': ['.srt'] } : { 'audio/*': [], 'audio/mp4': ['.m4a', '.aac'], 'audio/mpeg': ['.mp3'], 'audio/wav': ['.wav'], 'audio/ogg': ['.ogg'] }}
          title={`Add ${trackKind} track`}
          description={trackKind === 'subtitle' ? 'Choose a WebVTT or SubRip subtitle file.' : 'Choose an audio track to add to this media asset.'}
          uploadLabel="Use this file"
        />

        <Card><CardContent>
          <Typography variant="h6" sx={{ mb: 1.5 }}>Rendition inventory</Typography>
          <Table size="small">
            <TableHead>
              <TableRow>
                <TableCell>Format</TableCell>
                <TableCell>Profile / Resolution</TableCell>
                <TableCell>Bitrate</TableCell>
                <TableCell>Segments</TableCell>
                <TableCell align="right">Tier size</TableCell>
              </TableRow>
            </TableHead>
            <TableBody>
              {(Array.isArray(renditions) ? renditions : []).map((rendition, index) => (
                <TableRow key={rendition.id || `${rendition.format}-${rendition.profile}-${index}`}>
                  <TableCell><Chip size="small" variant="outlined" label={String(rendition.format || rendition.protocol || 'HLS').toUpperCase()} /></TableCell>
                  <TableCell>{rendition.profile || rendition.resolution || rendition.label || '—'}</TableCell>
                  <TableCell>{rendition.bitrate ? `${Math.round(Number(rendition.bitrate) / 1000)} kbps` : '—'}</TableCell>
                  <TableCell>{rendition.segment_count ?? rendition.segments ?? '—'}</TableCell>
                  <TableCell align="right">{formatBytes(rendition.bytes ?? rendition.size_bytes)}</TableCell>
                </TableRow>
              ))}
              {!renditions.length && (
                <TableRow><TableCell colSpan={5}><Typography variant="body2" color="text.secondary">No rendition inventory records available.</Typography></TableCell></TableRow>
              )}
            </TableBody>
          </Table>
        </CardContent></Card>

        <Card><CardContent>
          <Typography variant="h6" sx={{ mb: 1.5 }}>Review &amp; audit history</Typography>
          {history.length ? (
            <Stack spacing={1.25}>
              {history.map((entry, index) => (
                <Box key={entry.id || index} sx={{ p: 1.5, borderLeft: 3, borderColor: 'primary.main', bgcolor: 'background.neutral', borderRadius: 1 }}>
                  <Stack direction={{ xs: 'column', sm: 'row' }} justifyContent="space-between" spacing={0.5}>
                    <Typography variant="subtitle2">{humanize(entry.action || entry.event || entry.type)}</Typography>
                    <Typography variant="caption" color="text.secondary">{entry.created_at ? new Date(entry.created_at).toLocaleString() : '—'}</Typography>
                  </Stack>
                  <Typography variant="body2" color="text.secondary">
                    {entry.actor?.name || entry.actor_name || entry.user_name || 'System'}
                    {entry.notes || entry.reason || entry.message ? ` — ${entry.notes || entry.reason || entry.message}` : ''}
                  </Typography>
                </Box>
              ))}
            </Stack>
          ) : (
            <Typography variant="body2" color="text.secondary">No review or audit history recorded for this asset yet.</Typography>
          )}
        </CardContent></Card>

        <Dialog open={replacementDialogOpen} onClose={() => !busy && setReplacementDialogOpen(false)} fullWidth maxWidth="sm">
          <Form methods={replacementMethods} onSubmit={submitReplacementProposal}>
            <DialogTitle>Propose replacement for published content</DialogTitle>
            <DialogContent>
              <Stack spacing={2} sx={{ pt: 1 }}>
                <Typography variant="body2" color="text.secondary">
                  Submitting a replacement request queues an approval workflow before live published content is updated.
                </Typography>
                <Field.Select name="version_id" label="Candidate version">
                  {versions.filter((v) => !v.archived).map((version) => (
                    <MenuItem key={version.id} value={String(version.id)}>
                      v{version.version} · {version.original_name} ({humanize(version.status)} / {humanize(version.quality_status)})
                    </MenuItem>
                  ))}
                </Field.Select>
                <Field.Text
                  name="reason"
                  multiline
                  minRows={3}
                  label="Reason for replacement *"
                  inputProps={{ maxLength: 2000 }}
                />
              </Stack>
            </DialogContent>
            <DialogActions>
              <Button onClick={() => setReplacementDialogOpen(false)} disabled={busy}>Cancel</Button>
              <Button type="submit" variant="contained" disabled={busy || !(replacementReason || '').trim()}>Submit proposal</Button>
            </DialogActions>
          </Form>
        </Dialog>

        <Dialog open={Boolean(trackToRemove)} onClose={() => setTrackToRemove(null)}>
          <DialogTitle>Remove media track?</DialogTitle>
          <DialogContent><Typography>The current rendition remains available while a new version is processed. The retained track file will not be permanently deleted.</Typography></DialogContent>
          <DialogActions><Button onClick={() => setTrackToRemove(null)}>Keep track</Button><Button color="error" variant="contained" disabled={busy} onClick={() => removeTrack(trackToRemove)}>Remove track</Button></DialogActions>
        </Dialog>
      </Stack>
    </DashboardContent>
  );
}
