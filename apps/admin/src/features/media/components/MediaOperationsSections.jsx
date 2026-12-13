'use client';

import { z as zod } from 'zod';
import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { useForm } from 'react-hook-form';
import { zodResolver } from '@hookform/resolvers/zod';
import Link from 'next/link';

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
import IconButton from '@mui/material/IconButton';
import LinearProgress from '@mui/material/LinearProgress';
import MenuItem from '@mui/material/MenuItem';
import Select from '@mui/material/Select';
import Slider from '@mui/material/Slider';
import Stack from '@mui/material/Stack';
import Table from '@mui/material/Table';
import TableBody from '@mui/material/TableBody';
import TableCell from '@mui/material/TableCell';
import TablePagination from '@mui/material/TablePagination';
import TableRow from '@mui/material/TableRow';
import TableHead from '@mui/material/TableHead';
import Typography from '@mui/material/Typography';
import Tooltip from '@mui/material/Tooltip';

import { Form, Field } from 'src/components/hook-form';
import { StatusChip, ActionButton } from 'src/components/status';
import { TableSkeletonRows, KpiRowSkeleton, CardGridSkeleton, ChartCardSkeleton } from 'src/components/skeletons';
import { useAppDispatch, useAppSelector } from 'src/store/hooks';
import {
  approveMediaReplacement,
  cancelMediaJob,
  cleanMediaOrphans,
  clearMediaErrors,
  fetchMediaAnalytics,
  fetchMediaArchive,
  fetchMediaArtwork,
  fetchMediaAssets,
  fetchMediaOrphans,
  fetchMediaPreview,
  fetchMediaProcessingJobs,
  fetchMediaQuality,
  fetchMediaQualityQueue,
  fetchMediaReplacements,
  fetchMediaStorage,
  rejectMediaReplacement,
  restoreMediaAsset,
  retryMediaAsset,
  reviewMediaQuality,
  selectMedia,
  updateMediaJobPriority,
  uploadMediaArtwork,
} from 'src/store/slices/mediaSlice';
import { RowActionsMenu } from 'src/components/row-actions-menu';
import { Iconify } from 'src/components/iconify';

const QualityReviewSchema = zod.object({
  notes: zod.string().trim().min(3, 'Review notes must be at least 3 characters.').max(2000),
});
const RejectReplacementSchema = zod.object({
  reason: zod.string().trim().min(1, 'Rejection reason is required.').max(1000),
});
const ArtworkUploadSchema = zod.object({
  title: zod.string().optional().default(''),
  category: zod.string().min(1),
});

function humanize(value) { return String(value || '—').replaceAll('_', ' ').replace(/\b\w/g, (char) => char.toUpperCase()); }
function formatBytes(value) {
  const bytes = Number(value || 0);
  if (bytes < 1024) return `${bytes} B`;
  if (bytes < 1024 ** 2) return `${(bytes / 1024).toFixed(1)} KB`;
  if (bytes < 1024 ** 3) return `${(bytes / 1024 ** 2).toFixed(1)} MB`;
  return `${(bytes / 1024 ** 3).toFixed(2)} GB`;
}

function formatPlayerTime(value) {
  const seconds = Math.max(0, Math.floor(Number(value) || 0));
  const hours = Math.floor(seconds / 3600);
  const minutes = Math.floor((seconds % 3600) / 60);
  const remainder = seconds % 60;
  return hours > 0
    ? `${hours}:${String(minutes).padStart(2, '0')}:${String(remainder).padStart(2, '0')}`
    : `${minutes}:${String(remainder).padStart(2, '0')}`;
}

function QualityMediaPreview({ preview, onRetry }) {
  const videoRef = useRef(null);
  const playerRef = useRef(null);
  const hlsRef = useRef(null);
  const [levels, setLevels] = useState([]);
  const [quality, setQuality] = useState(-1);
  const [playbackError, setPlaybackError] = useState('');
  const [playing, setPlaying] = useState(false);
  const [currentTime, setCurrentTime] = useState(0);
  const [duration, setDuration] = useState(0);
  const [volume, setVolume] = useState(1);
  const [muted, setMuted] = useState(false);

  useEffect(() => {
    const video = videoRef.current;
    const sourceUrl = preview?.manifest_url || preview?.video_url || preview?.source_url || preview?.url;
    if (!video || !sourceUrl) return undefined;

    let cancelled = false;
    setLevels([]);
    setQuality(-1);
    setPlaybackError('');
    setPlaying(false);
    setCurrentTime(0);
    setDuration(0);

    const isHls = Boolean(preview?.manifest_url || /\.m3u8(?:$|[?#])/i.test(sourceUrl));
    if (!isHls) {
      video.src = sourceUrl;
      return () => {
        video.pause();
        video.removeAttribute('src');
        video.load();
      };
    }

    import('hls.js').then(({ default: Hls }) => {
      if (cancelled) return;
      if (hlsRef.current) hlsRef.current.destroy();
      if (Hls?.isSupported?.()) {
        const hls = new Hls({ enableWorker: true, capLevelToPlayerSize: true });
        hlsRef.current = hls;
        let recoveredMediaError = false;
        hls.on(Hls.Events.MANIFEST_PARSED, () => {
          if (cancelled) return;
          setLevels((hls.levels || []).map((level, index) => ({
            index,
            label: level.height ? `${level.height}p` : `Level ${index + 1}`,
            bitrate: level.bitrate,
          })));
        });
        hls.on(Hls.Events.ERROR, (_, data) => {
          if (cancelled || !data?.fatal) return;
          if (data.type === Hls.ErrorTypes.MEDIA_ERROR && !recoveredMediaError) {
            recoveredMediaError = true;
            hls.recoverMediaError();
            return;
          }
          const status = data.response?.code ? ` (HTTP ${data.response.code})` : '';
          const detail = data.details || data.type || 'unknown playback error';
          setPlaybackError(`Preview playback failed: ${detail}${status}. Refresh the preview and try again.`);
        });
        hls.loadSource(sourceUrl);
        hls.attachMedia(video);
      } else if (video.canPlayType('application/vnd.apple.mpegurl')) {
        video.src = sourceUrl;
      } else {
        setPlaybackError('This browser cannot play the HLS preview.');
      }
    }).catch(() => {
      if (!cancelled) setPlaybackError('The HLS preview player could not be loaded.');
    });

    return () => {
      cancelled = true;
      if (hlsRef.current) {
        hlsRef.current.destroy();
        hlsRef.current = null;
      }
      video.removeAttribute('src');
      video.load();
    };
  }, [preview?.manifest_url, preview?.video_url, preview?.source_url, preview?.url]);

  const sourceUrl = preview?.manifest_url || preview?.video_url || preview?.source_url || preview?.url;
  if (!sourceUrl) return null;

  return (
    <Stack spacing={1.25}>
      <Box
        ref={playerRef}
        sx={{
          position: 'relative', overflow: 'hidden', width: '100%', bgcolor: '#080b10',
          borderRadius: 2, aspectRatio: '16 / 9', maxHeight: 520, boxShadow: '0 18px 48px rgba(10, 18, 30, 0.22)',
          '&:hover .preview-controls, &:focus-within .preview-controls': { opacity: 1, transform: 'translateY(0)' },
        }}
      >
        <Box
          component="video"
          ref={videoRef}
          preload="metadata"
          playsInline
          poster={preview.poster_url}
          onClick={() => {
            const video = videoRef.current;
            if (video?.paused) video.play().catch(() => {});
            else video?.pause();
          }}
          onTimeUpdate={() => setCurrentTime(videoRef.current?.currentTime || 0)}
          onLoadedMetadata={() => setDuration(Number.isFinite(videoRef.current?.duration) ? videoRef.current.duration : 0)}
          onDurationChange={() => setDuration(Number.isFinite(videoRef.current?.duration) ? videoRef.current.duration : 0)}
          onPlay={() => setPlaying(true)}
          onPause={() => setPlaying(false)}
          onVolumeChange={() => {
            setVolume(videoRef.current?.volume ?? 1);
            setMuted(Boolean(videoRef.current?.muted));
          }}
          onError={() => {
            const code = videoRef.current?.error?.code;
            if (code) setPlaybackError(`The browser could not decode this preview (media error ${code}). Refresh the preview or try another browser.`);
          }}
          sx={{ display: 'block', width: '100%', height: '100%', objectFit: 'contain', cursor: 'pointer' }}
        />
        <Stack direction="row" spacing={0.75} sx={{ position: 'absolute', top: 16, left: 16, pointerEvents: 'none' }}>
          <Chip size="small" icon={<Box component="span" sx={{ width: 7, height: 7, borderRadius: '50%', bgcolor: '#55d6be' }} />} label="PRIVATE PREVIEW" sx={{ bgcolor: 'rgba(7, 12, 19, .72)', color: '#fff', fontWeight: 700, letterSpacing: '.06em', fontSize: 10, backdropFilter: 'blur(8px)' }} />
        </Stack>
        {!playing && (
          <Box sx={{ position: 'absolute', inset: 0, display: 'grid', placeItems: 'center', pointerEvents: 'none', background: 'linear-gradient(180deg, rgba(0,0,0,.04), rgba(0,0,0,.1) 55%, rgba(0,0,0,.5))' }}>
            <IconButton
              aria-label="Play preview"
              onClick={() => videoRef.current?.play().catch(() => {})}
              sx={{ pointerEvents: 'auto', width: 68, height: 68, color: '#111923', bgcolor: '#f2c35d', boxShadow: '0 8px 28px rgba(0,0,0,.36)', '&:hover': { bgcolor: '#ffcf68', transform: 'scale(1.05)' }, transition: 'transform .18s ease' }}
            >
              <Iconify icon="solar:play-bold" width={28} />
            </IconButton>
          </Box>
        )}
        <Box
          className="preview-controls"
          sx={{
            position: 'absolute', right: 0, bottom: 0, left: 0, px: { xs: 1.5, sm: 2.25 }, pt: 3.5, pb: 1.5,
            color: '#fff', background: 'linear-gradient(180deg, transparent, rgba(0,0,0,.88))',
            opacity: { xs: 1, md: playing ? 0.88 : 1 }, transform: 'translateY(2px)', transition: 'opacity .2s ease, transform .2s ease',
          }}
        >
          <Slider
            aria-label="Seek video"
            size="small"
            min={0}
            max={duration || 1}
            value={Math.min(currentTime, duration || 1)}
            onChange={(_, value) => setCurrentTime(Number(value))}
            onChangeCommitted={(_, value) => { if (videoRef.current) videoRef.current.currentTime = Number(value); }}
            sx={{ display: 'block', py: 0.6, color: '#f2c35d', '& .MuiSlider-rail': { bgcolor: 'rgba(255,255,255,.4)', opacity: 1 }, '& .MuiSlider-track': { border: 0 }, '& .MuiSlider-thumb': { width: 11, height: 11, boxShadow: '0 0 0 5px rgba(242,195,93,.16)' } }}
          />
          <Stack direction="row" alignItems="center" spacing={{ xs: 0.5, sm: 1 }}>
            <Tooltip title={playing ? 'Pause' : 'Play'}>
              <IconButton aria-label={playing ? 'Pause preview' : 'Play preview'} onClick={() => {
                const video = videoRef.current;
                if (video?.paused) video.play().catch(() => {});
                else video?.pause();
              }} size="small" sx={{ color: '#fff' }}>
                <Iconify icon={playing ? 'solar:pause-bold' : 'solar:play-bold'} width={21} />
              </IconButton>
            </Tooltip>
            <Typography variant="caption" sx={{ minWidth: 82, fontVariantNumeric: 'tabular-nums', color: 'rgba(255,255,255,.86)' }}>
              {formatPlayerTime(currentTime)} <Box component="span" sx={{ color: 'rgba(255,255,255,.5)' }}>/ {formatPlayerTime(duration)}</Box>
            </Typography>
            <Box sx={{ flex: 1 }} />
            {levels.length > 0 && (
              <Select
                size="small"
                value={quality}
                onChange={(event) => {
                  const next = Number(event.target.value);
                  setQuality(next);
                  if (hlsRef.current) hlsRef.current.currentLevel = next;
                }}
                inputProps={{ 'aria-label': 'Preview resolution' }}
                sx={{ color: '#fff', fontSize: 12, minWidth: 88, height: 32, '.MuiOutlinedInput-notchedOutline': { borderColor: 'rgba(255,255,255,.22)' }, '&:hover .MuiOutlinedInput-notchedOutline': { borderColor: 'rgba(255,255,255,.6)' }, '.MuiSvgIcon-root': { color: '#fff' }, '.MuiSelect-select': { py: 0.6, pl: 1 } }}
              >
                <MenuItem value={-1}>Auto</MenuItem>
                {levels.map((level) => <MenuItem key={level.index} value={level.index}>{level.label}</MenuItem>)}
              </Select>
            )}
            <Tooltip title={muted || volume === 0 ? 'Unmute' : 'Mute'}>
              <IconButton aria-label={muted || volume === 0 ? 'Unmute preview' : 'Mute preview'} size="small" onClick={() => {
                if (videoRef.current) videoRef.current.muted = !videoRef.current.muted;
              }} sx={{ color: '#fff' }}>
                <Iconify icon={muted || volume === 0 ? 'solar:volume-cross-bold' : 'solar:volume-loud-bold'} width={19} />
              </IconButton>
            </Tooltip>
            <Slider aria-label="Volume" size="small" min={0} max={1} step={0.05} value={volume} onChange={(_, value) => {
              const next = Number(value);
              setVolume(next);
              setMuted(next === 0);
              if (videoRef.current) { videoRef.current.volume = next; videoRef.current.muted = next === 0; }
            }} sx={{ width: { xs: 52, sm: 74 }, color: '#fff', '& .MuiSlider-thumb': { width: 9, height: 9 } }} />
            <Tooltip title="Fullscreen">
              <IconButton aria-label="Enter fullscreen" size="small" onClick={() => playerRef.current?.requestFullscreen?.()} sx={{ color: '#fff' }}>
                <Iconify icon="solar:full-screen-bold" width={19} />
              </IconButton>
            </Tooltip>
          </Stack>
        </Box>
      </Box>
      {playbackError && <Alert severity="warning" action={<Button color="inherit" size="small" onClick={onRetry}>Refresh preview</Button>}>{playbackError}</Alert>}
      <Typography variant="caption" color="text.secondary">Authorized private preview · Original video remains unchanged.</Typography>
    </Stack>
  );
}

export function MediaProcessingQueue({ canManage, canRetry }) {
  const dispatch = useAppDispatch();
  const { data: jobsPayload, loading, error: fetchError } = useAppSelector((state) => selectMedia(state).processingJobs);
  const jobs = useMemo(() => jobsPayload?.data || [], [jobsPayload]);
  const [page, setPage] = useState(0);
  const [localError, setLocalError] = useState('');
  const [localNotice, setLocalNotice] = useState('');
  const [retryingJobId, setRetryingJobId] = useState(null);
  const meta = jobsPayload?.meta || { current_page: page + 1, last_page: 1, per_page: 25, total: 0 };
  const error = localError || fetchError;
  const filterMethods = useForm({ defaultValues: { status: '' } });
  const status = filterMethods.watch('status');

  const load = useCallback(async (nextPage = page, nextStatus = status) => {
    await dispatch(fetchMediaProcessingJobs({ page: nextPage + 1, per_page: 25, ...(nextStatus ? { status: nextStatus } : {}) }));
  }, [dispatch, page, status]);

  useEffect(() => {
    let active = true;
    Promise.resolve().then(() => { if (active) return load(); });
    return () => { active = false; };
  }, [load]);
  useEffect(() => {
    const timer = window.setInterval(() => {
      if (document.visibilityState === 'visible' && jobs.some((job) => ['queued', 'processing'].includes(job.status))) load(page, status);
    }, 10000);
    return () => window.clearInterval(timer);
  }, [jobs, load, page, status]);

  const cancel = async (job) => {
    try { setLocalError(''); await dispatch(cancelMediaJob(job.id)).unwrap(); await load(); }
    catch (cause) { setLocalError(cause.response?.data?.message || 'This processing job could not be cancelled.'); }
  };

  const changePriority = async (job, priority) => {
    try { setLocalError(''); await dispatch(updateMediaJobPriority({ id: job.id, priority })).unwrap(); await load(); }
    catch (cause) { setLocalError(cause.response?.data?.message || 'Job priority could not be updated.'); }
  };

  const retry = async (job) => {
    setRetryingJobId(job.id);
    setLocalError('');
    setLocalNotice('');
    try {
      const response = await dispatch(retryMediaAsset(job.asset_id)).unwrap();
      if (response.data?.queue_available === false) {
        setLocalError('The retry was recorded, but the Laravel queue did not accept it. Check the queue service and retry again.');
      } else {
        setLocalNotice('The processing retry was queued.');
      }
      await load();
    } catch (cause) {
      setLocalError(cause.response?.data?.message || 'This processing job could not be retried.');
    } finally {
      setRetryingJobId(null);
    }
  };

  return <Stack spacing={2}>
    {error && <Alert severity="error">{error}</Alert>}
    {localNotice && <Alert severity="success">{localNotice}</Alert>}
    {!canManage && <Alert severity="info">You can inspect queue state. The media processing permission is required to cancel jobs.</Alert>}
    <Card><CardContent><Stack direction={{ xs: 'column', sm: 'row' }} justifyContent="space-between" alignItems={{ sm: 'center' }} spacing={1.5}>
      <Box><Typography variant="h6">Processing queue</Typography><Typography variant="body2" color="text.secondary">Refreshes every 10 seconds only while active jobs exist and this page is visible.</Typography></Box>
      <Form methods={filterMethods}>
        <Field.Select
          name="status"
          size="small"
          label="Status"
          fullWidth={false}
          onChange={(event) => { filterMethods.setValue('status', event.target.value); setPage(0); }}
          sx={{ minWidth: 180 }}
        >
          <MenuItem value="">All jobs</MenuItem>
          {['queued', 'processing', 'completed', 'failed', 'cancelled'].map((value) => <MenuItem value={value} key={value}>{humanize(value)}</MenuItem>)}
        </Field.Select>
      </Form>
    </Stack></CardContent></Card>
    <Card><Table size="small">
      <TableHead><TableRow><TableCell>Asset / job</TableCell><TableCell>Status</TableCell><TableCell>Priority</TableCell><TableCell>Stage</TableCell><TableCell>Progress</TableCell><TableCell>Worker</TableCell><TableCell>Attempts</TableCell><TableCell>Failure</TableCell><TableCell align="right">Action</TableCell></TableRow></TableHead>
      <TableBody>
        {loading ? (
          <TableSkeletonRows columns={9} rows={5} hasAvatar={false} hasAction statusCol={1} />
        ) : (
          <>
            {jobs.map((job) => <TableRow key={job.id}>
              <TableCell><Typography variant="subtitle2">{job.asset_name || `Asset ${job.asset_id}`}</Typography><Typography variant="caption" color="text.secondary">#{job.id} · {humanize(job.type)}</Typography></TableCell>
              <TableCell><StatusChip status={job.status} label={humanize(job.status)} /></TableCell>
              <TableCell>
                {canManage && ['queued', 'processing'].includes(job.status) ? (
                  <Select
                    size="small"
                    value={job.priority || 'normal'}
                    onChange={(event) => changePriority(job, event.target.value)}
                    sx={{ minWidth: 110 }}
                  >
                    {['low', 'normal', 'high', 'urgent'].map((level) => (
                      <MenuItem key={level} value={level}>{humanize(level)}</MenuItem>
                    ))}
                  </Select>
                ) : (
                  <StatusChip status={job.priority || 'normal'} label={humanize(job.priority || 'normal')} />
                )}
              </TableCell>
              <TableCell>{humanize(job.stage)}</TableCell>
              <TableCell sx={{ minWidth: 130 }}>{(() => { const progress = job.provider === 'bunny' ? job.provider_metadata?.encode_progress : job.progress; return Number.isFinite(Number(progress)) && progress !== null ? <Stack direction="row" spacing={1} alignItems="center"><LinearProgress sx={{ flex: 1 }} variant="determinate" value={Math.min(100, Number(progress))} /><Typography variant="caption">{progress}%</Typography></Stack> : <Typography variant="caption" color="text.secondary">Not reported</Typography>; })()}</TableCell>
              <TableCell>{job.worker_name || 'Waiting for worker'}</TableCell>
              <TableCell>{job.attempts} / {job.max_attempts}</TableCell>
              <TableCell><Typography variant="caption" color={job.failure_code ? 'error.main' : 'text.secondary'}>{job.failure_code || '—'}</Typography>{job.failure_message && <Typography variant="caption" display="block" color="text.secondary">{job.failure_message}</Typography>}</TableCell>
              <TableCell align="right"><RowActionsMenu><Stack direction="row" spacing={0.5} justifyContent="flex-end"><ActionButton action="open" component={Link} href={`/dashboard/media/assets/${job.asset_id}`}>Asset</ActionButton>{canRetry && job.status === 'failed' && <ActionButton action="retry" disabled={retryingJobId === job.id} onClick={() => retry(job)}>Retry processing</ActionButton>}{canManage && ['queued', 'processing'].includes(job.status) && <ActionButton action="cancel" onClick={() => cancel(job)}>Cancel</ActionButton>}</Stack></RowActionsMenu></TableCell>
            </TableRow>)}
            {!jobs.length && <TableRow><TableCell colSpan={9}><Typography align="center" color="text.secondary" sx={{ py: 4 }}>No processing jobs match this filter.</Typography></TableCell></TableRow>}
          </>
        )}
      </TableBody>
    </Table><TablePagination component="div" count={meta.total || 0} page={page} rowsPerPage={25} rowsPerPageOptions={[25]} onPageChange={(_, next) => { setPage(next); }} /></Card>
  </Stack>;
}

export function MediaQualityQueue({ onChanged }) {
  const dispatch = useAppDispatch();
  const { data: queuePayload, loading, error: fetchError } = useAppSelector((state) => selectMedia(state).qualityQueue);
  const assets = queuePayload?.data || [];
  const meta = queuePayload?.meta || { total: 0 };
  const [page, setPage] = useState(0);
  const [localError, setLocalError] = useState('');
  const [reviewError, setReviewError] = useState('');
  const [notice, setNotice] = useState('');
  const [target, setTarget] = useState(null);
  const error = localError || fetchError;
  const filterMethods = useForm({ defaultValues: { status: 'awaiting_manual_review' } });
  const reviewMethods = useForm({
    resolver: zodResolver(QualityReviewSchema),
    defaultValues: { notes: '' },
  });
  const status = filterMethods.watch('status');
  const notes = reviewMethods.watch('notes');

  const load = useCallback(async () => {
    await dispatch(fetchMediaQualityQueue({ quality_status: status, page: page + 1, per_page: 25, sort: 'created_at', sort_dir: 'asc' }));
  }, [dispatch, page, status]);
  useEffect(() => {
    let active = true;
    Promise.resolve().then(() => { if (active) return load(); });
    return () => { active = false; };
  }, [load]);

  const inspect = async (asset) => {
    setLocalError('');
    setReviewError('');
    try {
      const response = await dispatch(fetchMediaQuality(asset.id)).unwrap();
      setTarget({ ...asset, technical: response.data, preview: null, previewLoading: true, previewError: '' });
      reviewMethods.reset({ notes: asset.quality_notes || '' });
      try {
        const previewResponse = await dispatch(fetchMediaPreview(asset.id)).unwrap();
        setTarget((current) => current?.id === asset.id
          ? { ...current, preview: previewResponse.data, previewLoading: false }
          : current);
      } catch (cause) {
        setTarget((current) => current?.id === asset.id
          ? { ...current, previewLoading: false, previewError: cause.response?.data?.message || 'Authorized preview is unavailable for this asset.' }
          : current);
      }
    } catch (cause) { setLocalError(cause.response?.data?.message || 'Technical checks could not be loaded.'); }
  };
  const refreshPreview = async () => {
    if (!target) return;
    try {
      const response = await dispatch(fetchMediaPreview(target.id)).unwrap();
      setTarget((current) => current?.id === target.id
        ? { ...current, preview: response.data, previewError: '' }
        : current);
    } catch (cause) {
      setReviewError(cause.response?.data?.message || 'A fresh preview could not be created.');
    }
  };
  const decide = (decision) => reviewMethods.handleSubmit(async (formData) => {
    if (!target) return;
    try {
      setReviewError('');
      await dispatch(reviewMediaQuality({ id: target.id, payload: { decision, notes: formData.notes.trim() } })).unwrap();
      setNotice(`Quality decision recorded: ${humanize(decision)}.`);
      setTarget(null);
      await load();
      onChanged?.();
    } catch (cause) { setReviewError(cause.response?.data?.message || 'Quality decision could not be saved.'); }
  });

  return <Stack spacing={2}>
    {error && <Alert severity="error" onClose={() => { setLocalError(''); dispatch(clearMediaErrors()); }}>{error}</Alert>}{notice && <Alert severity="success" onClose={() => setNotice('')}>{notice}</Alert>}
    <Card><CardContent><Stack direction={{ xs: 'column', sm: 'row' }} justifyContent="space-between" alignItems={{ sm: 'center' }} spacing={1}><Box><Typography variant="h6">Quality control</Typography><Typography variant="body2" color="text.secondary">Open Preview &amp; inspect to watch the processed video, check resolutions, and record the QC decision.</Typography></Box><Form methods={filterMethods}><Field.Select name="status" size="small" label="Review state" fullWidth={false} onChange={(event) => { filterMethods.setValue('status', event.target.value); setPage(0); }} sx={{ minWidth: 220 }}>{['pending_inspection', 'technical_failed', 'awaiting_manual_review', 'approved', 'rejected', 'reprocessing_required'].map((value) => <MenuItem value={value} key={value}>{humanize(value)}</MenuItem>)}</Field.Select></Form></Stack></CardContent></Card>
    {loading ? <CardGridSkeleton count={4} md={6} height={110} /> : <Card>{assets.map((asset) => <Card key={asset.id} variant="outlined" sx={{ m: 1 }}><CardContent><Stack direction={{ xs: 'column', sm: 'row' }} justifyContent="space-between" alignItems={{ sm: 'center' }} spacing={1.5}><Box><Typography variant="subtitle1">{asset.display_name || asset.original_name}</Typography><Typography variant="body2" color="text.secondary">{humanize(asset.status)} · {humanize(asset.quality_status)} · Version {asset.version}</Typography></Box><Button variant="outlined" onClick={() => inspect(asset)}>Preview &amp; inspect</Button></Stack></CardContent></Card>)}<TablePagination component="div" count={meta.total || 0} page={page} rowsPerPage={25} rowsPerPageOptions={[25]} onPageChange={(_, next) => { setPage(next); }} /></Card>}
    {!loading && !assets.length && <Alert severity="success">No assets are currently in this review state.</Alert>}
    <Dialog open={Boolean(target)} onClose={() => setTarget(null)} fullWidth maxWidth="md">
      <Form methods={reviewMethods} onSubmit={(event) => event.preventDefault()}>
        <DialogTitle>Review {target?.display_name || target?.original_name}</DialogTitle>
        <DialogContent><Stack spacing={2} sx={{ pt: 1 }}>
          {reviewError && <Alert severity="error" onClose={() => setReviewError('')}>{reviewError}</Alert>}
          <Typography variant="subtitle2">Video preview</Typography>
          {target?.previewLoading && <Alert severity="info">Loading authorized preview…</Alert>}
          {target?.previewError && <Alert severity="info">{target.previewError}</Alert>}
          {target?.preview && <QualityMediaPreview preview={target.preview} onRetry={refreshPreview} />}
          <Stack direction="row" flexWrap="wrap" gap={1}>
            {[
              ['Resolution', target?.resolution],
              ['Frame rate', target?.frame_rate],
              ['Video codec', target?.codec],
              ['Audio codec', target?.audio_codec],
              ['Bitrate', target?.bitrate ? `${Math.round(Number(target.bitrate) / 1000)} kbps` : null],
            ].filter(([, value]) => value).map(([label, value]) => (
              <Chip key={label} size="small" variant="outlined" label={`${label}: ${value}`} />
            ))}
          </Stack>
          <Typography variant="subtitle2">Automated technical checks</Typography>
          <Stack direction="row" flexWrap="wrap" gap={1}>{Object.entries(target?.technical?.checks || {}).map(([key, passed]) => <StatusChip key={key} status={passed ? 'passed' : 'failed'} label={`${humanize(key)}: ${passed ? 'Passed' : 'Failed'}`} />)}</Stack>
          {!target?.technical?.ready && <Alert severity="warning">Technical readiness has not passed. Approve is unavailable until every readiness check passes.</Alert>}
          <Field.Text name="notes" multiline minRows={3} label="Review notes" inputProps={{ maxLength: 2000 }} helperText="Required for the quality-review audit record. Super admins may review their own uploads." />
        </Stack></DialogContent>
        <DialogActions><Button onClick={() => setTarget(null)}>Close</Button><Button color="warning" disabled={(notes || '').trim().length < 3} onClick={decide('reprocess')}>Request reprocessing</Button><Button color="error" disabled={(notes || '').trim().length < 3} onClick={decide('reject')}>Reject</Button><Button variant="contained" disabled={!target?.technical?.ready || (notes || '').trim().length < 3} onClick={decide('approve')}>Approve quality</Button></DialogActions>
      </Form>
    </Dialog>
  </Stack>;
}

export function MediaStoragePage() {
  const dispatch = useAppDispatch();
  const { data: storagePayload, loading, error, lastFetchedAt } = useAppSelector((state) => selectMedia(state).storage);
  const storage = storagePayload?.data ?? null;

  useEffect(() => {
    dispatch(fetchMediaStorage());
  }, [dispatch]);

  if (loading || (!storage && !error && !lastFetchedAt)) {
    return (
      <Stack spacing={2}>
        <KpiRowSkeleton count={2} />
        <ChartCardSkeleton height={220} />
      </Stack>
    );
  }
  return <Stack spacing={2}>{error && <Alert severity="error">{error}</Alert>}<Alert severity="info">{storage?.storage_source}</Alert>
    <Card><CardContent><Typography variant="h6">Storage inventory</Typography><Grid container spacing={2} sx={{ my: 0.5 }}><Grid item xs={12} sm={6}><Typography variant="caption" color="text.secondary">Estimated source bytes</Typography><Typography variant="h3">{formatBytes(storage?.estimated_source_bytes ?? storage?.source_bytes_estimated)}</Typography></Grid><Grid item xs={12} sm={6}><Typography variant="caption" color="text.secondary">Local private disk bytes</Typography><Typography variant="h3">{formatBytes(storage?.local_disk_bytes)}</Typography></Grid></Grid><Typography variant="body2" color="text.secondary">Source size from asset metadata and local private disk scan. External provider-reported byte totals are unavailable.</Typography><Stack direction="row" spacing={2} sx={{ mt: 2 }}><Chip label={`${storage?.incomplete_uploads ?? '—'} active upload sessions`} /><Chip label={`${storage?.unattached_assets ?? '—'} unattached assets`} /></Stack></CardContent></Card>
    <Card><CardContent><Typography variant="h6" sx={{ mb: 1 }}>Storage by category</Typography><Table size="small"><TableHead><TableRow><TableCell>Category</TableCell><TableCell align="right">Assets</TableCell><TableCell align="right">Estimated source size</TableCell></TableRow></TableHead><TableBody>{Object.entries(storage?.by_category || {}).map(([category, value]) => <TableRow key={category}><TableCell>{humanize(category)}</TableCell><TableCell align="right">{value.assets}</TableCell><TableCell align="right">{formatBytes(value.bytes_estimated)}</TableCell></TableRow>)}</TableBody></Table></CardContent></Card>
    <Card><CardContent><Typography variant="h6" sx={{ mb: 1 }}>Largest source assets</Typography><Table size="small"><TableHead><TableRow><TableCell>Asset</TableCell><TableCell>Provider disk</TableCell><TableCell>Status</TableCell><TableCell align="right">Size</TableCell></TableRow></TableHead><TableBody>{(storage?.largest_assets || []).map((asset) => <TableRow key={asset.id}><TableCell><ActionButton action="open" component={Link} href={`/dashboard/media/assets/${asset.id}`}>{asset.display_name || asset.original_name}</ActionButton></TableCell><TableCell>{asset.disk}</TableCell><TableCell>{humanize(asset.status)}</TableCell><TableCell align="right">{formatBytes(asset.size_bytes)}</TableCell></TableRow>)}</TableBody></Table></CardContent></Card>
    <MediaOrphanCleanup />
  </Stack>;
}

export function MediaArchivePage({ canRestore }) {
  const dispatch = useAppDispatch();
  const { data: archivePayload, loading, error: fetchError } = useAppSelector((state) => selectMedia(state).archive);
  const items = archivePayload?.data || [];
  const [appliedSearch, setAppliedSearch] = useState('');
  const [page, setPage] = useState(0);
  const [localError, setLocalError] = useState('');
  const [notice, setNotice] = useState('');
  const meta = archivePayload?.meta || { current_page: page + 1, last_page: 1, per_page: 25, total: 0 };
  const error = localError || fetchError;
  const searchMethods = useForm({ defaultValues: { search: '' } });
  const load = useCallback(async (nextPage = page) => {
    await dispatch(fetchMediaArchive({ page: nextPage + 1, per_page: 25, ...(appliedSearch ? { search: appliedSearch } : {}) }));
  }, [appliedSearch, dispatch, page]);
  useEffect(() => {
    let active = true;
    Promise.resolve().then(() => { if (active) return load(); });
    return () => { active = false; };
  }, [load]);
  const restore = async (asset) => {
    try { setLocalError(''); await dispatch(restoreMediaAsset(asset.id)).unwrap(); setNotice(`${asset.display_name || asset.original_name} restored to the library. It was not published.`); await load(); }
    catch (cause) { setLocalError(cause.response?.data?.message || 'This asset could not be restored.'); }
  };
  const handleSearch = searchMethods.handleSubmit((formData) => {
    setPage(0);
    setAppliedSearch(formData.search);
  });
  return <Stack spacing={2}>{error && <Alert severity="error">{error}</Alert>}{notice && <Alert severity="success">{notice}</Alert>}
    <Card><CardContent><Form methods={searchMethods} onSubmit={handleSearch}><Stack direction={{ xs: 'column', sm: 'row' }} spacing={1.25}><Field.Text name="search" label="Search archived assets" size="small" /><Button type="submit" variant="contained">Search</Button></Stack></Form></CardContent></Card>
    <Card><Table size="small"><TableHead><TableRow><TableCell>Asset</TableCell><TableCell>Archived at</TableCell><TableCell>Reason</TableCell><TableCell>Uploader</TableCell><TableCell align="right">Actions</TableCell></TableRow></TableHead><TableBody>{loading ? <TableSkeletonRows columns={5} rows={5} hasAvatar={false} hasAction /> : <>{items.map((asset) => <TableRow key={asset.id}><TableCell><Typography variant="subtitle2">{asset.display_name || asset.original_name}</Typography><Typography variant="caption" color="text.secondary">{humanize(asset.category)} · {formatBytes(asset.size_bytes)}</Typography></TableCell><TableCell>{asset.archived_at || 'Date unavailable'}</TableCell><TableCell>{asset.archive_reason || 'No reason recorded'}</TableCell><TableCell>{asset.archived_by?.name || 'Unknown'}</TableCell><TableCell align="right"><RowActionsMenu><Stack direction="row" spacing={0.5} justifyContent="flex-end"><ActionButton action="details" component={Link} href={`/dashboard/media/assets/${asset.id}`}>Details</ActionButton>{canRestore && <ActionButton action="restore" onClick={() => restore(asset)}>Restore</ActionButton>}</Stack></RowActionsMenu></TableCell></TableRow>)}{!items.length && <TableRow><TableCell colSpan={5}><Typography align="center" color="text.secondary" sx={{ py: 4 }}>No archived assets match this search.</Typography></TableCell></TableRow>}</>}</TableBody></Table><TablePagination component="div" count={meta.total || 0} page={page} rowsPerPage={25} rowsPerPageOptions={[25]} onPageChange={(_, next) => setPage(next)} /></Card>
  </Stack>;
}

export function AudioSubtitleAssets() {
  const dispatch = useAppDispatch();
  const [assets, setAssets] = useState([]);
  const [meta, setMeta] = useState({ total: 0 });
  const [page, setPage] = useState(0);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');
  const load = useCallback(async () => { try { const response = await dispatch(fetchMediaAssets({ per_page: 25, page: page + 1, has_tracks: 1 })).unwrap(); setAssets(response.data || []); if (response.meta) setMeta(response.meta); setError(''); } catch (cause) { setError(typeof cause === 'string' ? cause : cause?.response?.data?.message || 'Track assets could not be loaded.'); } finally { setLoading(false); } }, [dispatch, page]);
  useEffect(() => {
    let active = true;
    Promise.resolve().then(() => { if (active) return load(); });
    return () => { active = false; };
  }, [load]);
  return <Stack spacing={2}>{error && <Alert severity="error">{error}</Alert>}<Alert severity="info">Track changes are processed as a new rendition. The active version remains available until the new output completes.</Alert><Card><Table size="small"><TableHead><TableRow><TableCell>Media asset</TableCell><TableCell>Tracks</TableCell><TableCell align="right">Actions</TableCell></TableRow></TableHead><TableBody>{loading ? <TableSkeletonRows columns={3} rows={5} hasAvatar={false} hasAction /> : <>{assets.map((asset) => <TableRow key={asset.id}><TableCell><Typography variant="subtitle2">{asset.display_name || asset.original_name}</Typography><Typography variant="caption" color="text.secondary">{humanize(asset.status)} · Version {asset.version}</Typography></TableCell><TableCell><Stack direction="row" flexWrap="wrap" gap={0.75}>{(asset.asset_tracks || []).map((track) => <Chip key={track.id} size="small" variant="outlined" label={`${track.display_name || track.language} · ${humanize(track.kind)} · ${humanize(track.role)}`} />)}</Stack></TableCell><TableCell align="right"><ActionButton action="manage" component={Link} href={`/dashboard/media/assets/${asset.id}`}>Manage tracks</ActionButton></TableCell></TableRow>)}{!assets.length && <TableRow><TableCell colSpan={3}><Typography align="center" color="text.secondary" sx={{ py: 4 }}>No uploaded audio or subtitle tracks are currently available.</Typography></TableCell></TableRow>}</>}</TableBody></Table><TablePagination component="div" count={meta.total || 0} page={page} rowsPerPage={25} rowsPerPageOptions={[25]} onPageChange={(_, next) => setPage(next)} /></Card></Stack>;
}

export function MediaReplacementApprovals({ canApprove = false }) {
  const dispatch = useAppDispatch();
  const { data: replacementsPayload, loading, error: fetchError } = useAppSelector((state) => selectMedia(state).replacements);
  const requests = replacementsPayload?.data || [];
  const [busy, setBusy] = useState(false);
  const [localError, setLocalError] = useState('');
  const [notice, setNotice] = useState('');
  const [rejectTarget, setRejectTarget] = useState(null);
  const error = localError || fetchError;
  const rejectMethods = useForm({
    resolver: zodResolver(RejectReplacementSchema),
    defaultValues: { reason: '' },
  });
  const rejectReason = rejectMethods.watch('reason');

  const load = useCallback(async () => {
    await dispatch(fetchMediaReplacements());
  }, [dispatch]);

  useEffect(() => {
    let active = true;
    Promise.resolve().then(() => { if (active) return load(); });
    return () => { active = false; };
  }, [load]);

  const approve = async (request) => {
    setBusy(true); setLocalError(''); setNotice('');
    try {
      await dispatch(approveMediaReplacement(request.id)).unwrap();
      setNotice('Replacement request approved.');
      await load();
    } catch (cause) {
      setLocalError(cause.response?.data?.message || 'Replacement request could not be approved.');
    } finally {
      setBusy(false);
    }
  };

  const reject = rejectMethods.handleSubmit(async (formData) => {
    if (!rejectTarget) return;
    setBusy(true); setLocalError(''); setNotice('');
    try {
      await dispatch(rejectMediaReplacement({ id: rejectTarget.id, reason: formData.reason.trim() })).unwrap();
      setNotice('Replacement request rejected.');
      setRejectTarget(null);
      rejectMethods.reset({ reason: '' });
      await load();
    } catch (cause) {
      setLocalError(cause.response?.data?.message || 'Replacement request could not be rejected.');
    } finally {
      setBusy(false);
    }
  });

  return (
    <Stack spacing={2}>
      {error && <Alert severity="error" onClose={() => { setLocalError(''); dispatch(clearMediaErrors()); }}>{error}</Alert>}
      {notice && <Alert severity="success" onClose={() => setNotice('')}>{notice}</Alert>}
      <Card>
        <CardContent>
          <Typography variant="h6">Replacement approvals</Typography>
          <Typography variant="body2" color="text.secondary">
            Review proposed media replacements for published titles before live playback is updated.
          </Typography>
        </CardContent>
        <Table size="small">
          <TableHead>
            <TableRow>
              <TableCell>Asset / Content</TableCell>
              <TableCell>Proposed version</TableCell>
              <TableCell>Requested by</TableCell>
              <TableCell>Reason</TableCell>
              <TableCell>Status</TableCell>
              <TableCell align="right">Actions</TableCell>
            </TableRow>
          </TableHead>
          <TableBody>
            {loading ? (
              <TableSkeletonRows columns={6} rows={5} hasAvatar={false} hasAction statusCol={4} />
            ) : (
              <>
                {requests.map((item) => (
                  <TableRow key={item.id}>
                    <TableCell>
                      <Typography variant="subtitle2">{item.asset_name || `Asset #${item.asset_id}`}</Typography>
                      {item.content_title && <Typography variant="caption" color="text.secondary">{item.content_title}</Typography>}
                    </TableCell>
                    <TableCell>v{item.version || item.proposed_version || '—'}</TableCell>
                    <TableCell>{item.requested_by?.name || item.requester_name || 'Unknown'}</TableCell>
                    <TableCell>{item.reason || '—'}</TableCell>
                    <TableCell><StatusChip status={item.status || 'pending'} label={humanize(item.status || 'pending')} /></TableCell>
                    <TableCell align="right"><RowActionsMenu>
                      <Stack direction="row" justifyContent="flex-end" spacing={0.5}>
                        <ActionButton action="inspect" component={Link} href={`/dashboard/media/assets/${item.asset_id}`}>Inspect</ActionButton>
                        {canApprove && (item.status === 'pending' || !item.status) && (
                          <>
                            <ActionButton action="approve" disabled={busy} onClick={() => approve(item)}>Approve</ActionButton>
                            <ActionButton action="reject" disabled={busy} onClick={() => { setRejectTarget(item); rejectMethods.reset({ reason: '' }); }}>Reject</ActionButton>
                          </>
                        )}
                      </Stack>
                    </RowActionsMenu></TableCell>
                  </TableRow>
                ))}
                {!requests.length && (
                  <TableRow><TableCell colSpan={6}><Typography align="center" color="text.secondary" sx={{ py: 4 }}>No pending replacement requests.</Typography></TableCell></TableRow>
                )}
              </>
            )}
          </TableBody>
        </Table>
      </Card>
      <Dialog open={Boolean(rejectTarget)} onClose={() => !busy && setRejectTarget(null)} fullWidth maxWidth="sm">
        <Form methods={rejectMethods} onSubmit={reject}>
          <DialogTitle>Reject replacement request</DialogTitle>
          <DialogContent>
            <Field.Text
              name="reason"
              multiline
              minRows={3}
              label="Rejection reason *"
              inputProps={{ maxLength: 1000 }}
              sx={{ mt: 1 }}
            />
          </DialogContent>
          <DialogActions>
            <Button onClick={() => setRejectTarget(null)} disabled={busy}>Cancel</Button>
            <Button type="submit" color="error" variant="contained" disabled={busy || !(rejectReason || '').trim()}>Reject</Button>
          </DialogActions>
        </Form>
      </Dialog>
    </Stack>
  );
}

export function MediaArtworkPanel({ canUpload = false }) {
  const dispatch = useAppDispatch();
  const [items, setItems] = useState([]);
  const [file, setFile] = useState(null);
  const [loading, setLoading] = useState(true);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');

  const uploadMethods = useForm({
    resolver: zodResolver(ArtworkUploadSchema),
    defaultValues: { title: '', category: 'poster' },
  });
  const filterMethods = useForm({ defaultValues: { category: '' } });
  const category = filterMethods.watch('category');

  const load = useCallback(async () => {
    setLoading(true);
    try {
      const response = await dispatch(fetchMediaArtwork(category ? { category } : undefined)).unwrap();
      setItems(response.data || []);
      setError('');
    } catch (cause) {
      setError(cause.response?.data?.message || 'Artwork gallery could not be loaded.');
    } finally {
      setLoading(false);
    }
  }, [category]);

  useEffect(() => {
    let active = true;
    Promise.resolve().then(() => { if (active) return load(); });
    return () => { active = false; };
  }, [load]);

  const handleUpload = uploadMethods.handleSubmit(async (formData) => {
    if (!file) return;
    setBusy(true); setError(''); setNotice('');
    try {
      const body = new FormData();
      body.append('file', file, file.name);
      body.append('category', formData.category);
      if ((formData.title || '').trim()) body.append('title', formData.title.trim());
      await dispatch(uploadMediaArtwork(body)).unwrap();
      setNotice('Artwork uploaded to centralized gallery.');
      uploadMethods.reset({ title: '', category: formData.category });
      setFile(null);
      await load();
    } catch (cause) {
      setError(cause.response?.data?.message || 'Artwork upload failed.');
    } finally {
      setBusy(false);
    }
  });

  return (
    <Stack spacing={2}>
      {error && <Alert severity="error" onClose={() => setError('')}>{error}</Alert>}
      {notice && <Alert severity="success" onClose={() => setNotice('')}>{notice}</Alert>}
      {canUpload && (
        <Card>
          <Form methods={uploadMethods} onSubmit={handleUpload}>
            <CardContent>
              <Typography variant="h6" sx={{ mb: 1.5 }}>Upload centralized artwork</Typography>
              <Grid container spacing={1.5} alignItems="center">
                <Grid item xs={12} sm={4}>
                  <Field.Text name="title" size="small" label="Title / Label" />
                </Grid>
                <Grid item xs={12} sm={3}>
                  <Field.Select name="category" size="small" label="Artwork type">
                    {['poster', 'backdrop', 'thumbnail', 'artwork'].map((option) => (
                      <MenuItem key={option} value={option}>{humanize(option)}</MenuItem>
                    ))}
                  </Field.Select>
                </Grid>
                <Grid item xs={12} sm={3}>
                  <Button component="label" variant="outlined" fullWidth sx={{ height: 40 }}>
                    {file ? file.name : 'Choose image'}
                    <input type="file" hidden accept="image/*" onChange={(event) => setFile(event.target.files?.[0] || null)} />
                  </Button>
                </Grid>
                <Grid item xs={12} sm={2}>
                  <Button type="submit" variant="contained" fullWidth disabled={busy || !file} sx={{ height: 40 }}>
                    {busy ? 'Uploading…' : 'Upload'}
                  </Button>
                </Grid>
              </Grid>
            </CardContent>
          </Form>
        </Card>
      )}
      <Card>
        <CardContent>
          <Stack direction={{ xs: 'column', sm: 'row' }} justifyContent="space-between" alignItems={{ sm: 'center' }} spacing={1.5} sx={{ mb: 2 }}>
            <Box>
              <Typography variant="h6">Centralized artwork gallery</Typography>
              <Typography variant="body2" color="text.secondary">Shared posters, backdrops, and thumbnails available across catalog titles.</Typography>
            </Box>
            <Form methods={filterMethods}>
              <Field.Select name="category" size="small" label="Filter type" fullWidth={false} sx={{ minWidth: 180 }}>
                <MenuItem value="">All types</MenuItem>
                {['poster', 'backdrop', 'thumbnail', 'artwork'].map((option) => (
                  <MenuItem key={option} value={option}>{humanize(option)}</MenuItem>
                ))}
              </Field.Select>
            </Form>
          </Stack>
          {loading ? (
            <CardGridSkeleton count={8} md={3} height={220} />
          ) : items.length ? (
            <Grid container spacing={2}>
              {items.map((item) => (
                <Grid item xs={12} sm={6} md={3} key={item.id || item.url}>
                  <Card variant="outlined" sx={{ height: '100%' }}>
                    <Box component="img" src={item.url || item.preview_url} alt={item.title || item.original_name || 'Artwork'} sx={{ width: '100%', height: 160, objectFit: 'cover', display: 'block', bgcolor: 'grey.900' }} />
                    <CardContent sx={{ p: 1.5 }}>
                      <Typography variant="subtitle2" noWrap>{item.title || item.original_name || 'Untitled'}</Typography>
                      <Stack direction="row" spacing={1} alignItems="center" justifyContent="space-between" sx={{ mt: 0.75 }}>
                        <Chip size="small" label={humanize(item.category || item.type || 'artwork')} />
                        <Typography variant="caption" color="text.secondary">{formatBytes(item.size_bytes)}</Typography>
                      </Stack>
                    </CardContent>
                  </Card>
                </Grid>
              ))}
            </Grid>
          ) : (
            <Typography color="text.secondary">No centralized artwork found.</Typography>
          )}
        </CardContent>
      </Card>
    </Stack>
  );
}

export function MediaAnalyticsPanel() {
  const dispatch = useAppDispatch();
  const { data: analyticsPayload, loading, error, lastFetchedAt } = useAppSelector((state) => selectMedia(state).analytics);
  const analytics = analyticsPayload?.data || analyticsPayload || null;

  useEffect(() => {
    dispatch(fetchMediaAnalytics());
  }, [dispatch]);

  if (loading || (!analytics && !error && !lastFetchedAt)) {
    return (
      <Stack spacing={2}>
        <KpiRowSkeleton count={3} />
        <Grid container spacing={2}>
          <Grid item xs={12} md={6}><ChartCardSkeleton height={220} /></Grid>
          <Grid item xs={12} md={6}><ChartCardSkeleton height={220} /></Grid>
        </Grid>
      </Stack>
    );
  }

  return (
    <Stack spacing={2}>
      {error && <Alert severity="error">{error}</Alert>}
      <Grid container spacing={2}>
        <Grid item xs={12} sm={4}>
          <Card><CardContent>
            <Typography variant="caption" color="text.secondary">Average processing duration</Typography>
            <Typography variant="h4">{analytics?.avg_processing_duration_seconds != null ? `${Math.round(analytics.avg_processing_duration_seconds)}s` : '—'}</Typography>
          </CardContent></Card>
        </Grid>
        <Grid item xs={12} sm={4}>
          <Card><CardContent>
            <Typography variant="caption" color="text.secondary">Total uploads (window)</Typography>
            <Typography variant="h4">{analytics?.total_uploads ?? '—'}</Typography>
          </CardContent></Card>
        </Grid>
        <Grid item xs={12} sm={4}>
          <Card><CardContent>
            <Typography variant="caption" color="text.secondary">Total jobs (window)</Typography>
            <Typography variant="h4">{analytics?.total_jobs ?? '—'}</Typography>
          </CardContent></Card>
        </Grid>
      </Grid>

      <Grid container spacing={2}>
        <Grid item xs={12} md={6}>
          <Card><CardContent>
            <Typography variant="h6" sx={{ mb: 1.5 }}>Upload &amp; job trends</Typography>
            <Table size="small">
              <TableHead><TableRow><TableCell>Period</TableCell><TableCell align="right">Uploads</TableCell><TableCell align="right">Completed</TableCell><TableCell align="right">Failed</TableCell></TableRow></TableHead>
              <TableBody>
                {(analytics?.trends || []).map((row, index) => (
                  <TableRow key={row.date || row.period || index}>
                    <TableCell>{row.date || row.period}</TableCell>
                    <TableCell align="right">{row.uploads ?? 0}</TableCell>
                    <TableCell align="right">{row.completed_jobs ?? row.completed ?? 0}</TableCell>
                    <TableCell align="right">{row.failed_jobs ?? row.failed ?? 0}</TableCell>
                  </TableRow>
                ))}
                {!(analytics?.trends || []).length && <TableRow><TableCell colSpan={4}><Typography color="text.secondary">No trend data available.</Typography></TableCell></TableRow>}
              </TableBody>
            </Table>
          </CardContent></Card>
        </Grid>
        <Grid item xs={12} md={6}>
          <Card><CardContent>
            <Typography variant="h6" sx={{ mb: 1.5 }}>Failure-code breakdown</Typography>
            <Stack direction="row" flexWrap="wrap" gap={1}>
              {Object.entries(analytics?.failure_codes || {}).map(([code, count]) => (
                <Chip key={code} color="error" variant="outlined" label={`${code}: ${count}`} />
              ))}
              {!Object.keys(analytics?.failure_codes || {}).length && <Typography color="text.secondary">No failures recorded.</Typography>}
            </Stack>
            <Typography variant="h6" sx={{ mt: 2.5, mb: 1 }}>Per-tier storage</Typography>
            <Table size="small">
              <TableHead><TableRow><TableCell>Tier</TableCell><TableCell align="right">Bytes</TableCell></TableRow></TableHead>
              <TableBody>
                {Object.entries(analytics?.storage_by_tier || {}).map(([tier, bytes]) => (
                  <TableRow key={tier}><TableCell>{humanize(tier)}</TableCell><TableCell align="right">{formatBytes(bytes)}</TableCell></TableRow>
                ))}
                {!Object.keys(analytics?.storage_by_tier || {}).length && <TableRow><TableCell colSpan={2}><Typography color="text.secondary">No per-tier storage breakdown available.</Typography></TableCell></TableRow>}
              </TableBody>
            </Table>
          </CardContent></Card>
        </Grid>
      </Grid>
    </Stack>
  );
}

export function MediaOrphanCleanup() {
  const dispatch = useAppDispatch();
  const [orphans, setOrphans] = useState(null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');

  const scan = async () => {
    setBusy(true); setError(''); setNotice('');
    try {
      const response = await dispatch(fetchMediaOrphans()).unwrap();
      setOrphans(response.data || response);
    } catch (cause) {
      setError(cause.response?.data?.message || 'Orphan scan failed.');
    } finally {
      setBusy(false);
    }
  };

  const clean = async (dryRun) => {
    if (!dryRun && !window.confirm('Permanently delete unreferenced orphan files from storage?')) return;
    setBusy(true); setError(''); setNotice('');
    try {
      const response = await dispatch(cleanMediaOrphans(dryRun)).unwrap();
      const result = response.data || response;
      setNotice(dryRun
        ? `Dry run complete: ${result.count ?? result.would_delete ?? 0} orphan file(s) would be removed (${formatBytes(result.bytes ?? result.reclaimable_bytes)}).`
        : `Cleanup complete: ${result.deleted ?? result.count ?? 0} orphan file(s) removed.`);
      if (!dryRun) await scan();
    } catch (cause) {
      setError(cause.response?.data?.message || 'Orphan cleanup failed.');
    } finally {
      setBusy(false);
    }
  };

  return (
    <Card>
      <CardContent>
        <Stack direction={{ xs: 'column', sm: 'row' }} justifyContent="space-between" alignItems={{ sm: 'center' }} spacing={1.5} sx={{ mb: 1.5 }}>
          <Box>
            <Typography variant="h6">Orphan cleanup</Typography>
            <Typography variant="body2" color="text.secondary">Scan storage for unreferenced files and run safe dry-run or permanent cleanup.</Typography>
          </Box>
          <Stack direction="row" spacing={1}>
            <Button variant="outlined" disabled={busy} onClick={scan}>Scan orphans</Button>
            <Button variant="outlined" color="warning" disabled={busy || !orphans?.items?.length} onClick={() => clean(true)}>Dry run</Button>
            <Button variant="contained" color="error" disabled={busy || !orphans?.items?.length} onClick={() => clean(false)}>Clean orphans</Button>
          </Stack>
        </Stack>
        {error && <Alert severity="error" sx={{ mb: 1.5 }}>{error}</Alert>}
        {notice && <Alert severity="success" sx={{ mb: 1.5 }}>{notice}</Alert>}
        {orphans && (
          <Table size="small">
            <TableHead><TableRow><TableCell>Path</TableCell><TableCell>Disk</TableCell><TableCell align="right">Size</TableCell></TableRow></TableHead>
            <TableBody>
              {(orphans.items || []).map((item, index) => (
                <TableRow key={item.path || index}>
                  <TableCell sx={{ wordBreak: 'break-all' }}>{item.path}</TableCell>
                  <TableCell>{item.disk || 'local'}</TableCell>
                  <TableCell align="right">{formatBytes(item.size_bytes)}</TableCell>
                </TableRow>
              ))}
              {!(orphans.items || []).length && (
                <TableRow><TableCell colSpan={3}><Typography color="text.secondary">No orphan files detected.</Typography></TableCell></TableRow>
              )}
            </TableBody>
          </Table>
        )}
      </CardContent>
    </Card>
  );
}
