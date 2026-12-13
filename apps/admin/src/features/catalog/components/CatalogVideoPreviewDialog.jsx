'use client';

import { useEffect, useRef, useState } from 'react';
import Alert from '@mui/material/Alert';
import Box from '@mui/material/Box';
import CircularProgress from '@mui/material/CircularProgress';
import Dialog from '@mui/material/Dialog';
import DialogContent from '@mui/material/DialogContent';
import DialogTitle from '@mui/material/DialogTitle';
import IconButton from '@mui/material/IconButton';
import Stack from '@mui/material/Stack';
import Typography from '@mui/material/Typography';
import { Iconify } from 'src/components/iconify';
import { useAppDispatch } from 'src/store/hooks';
import { fetchCatalogMediaPreview } from 'src/store/slices/catalogSlice';

export function CatalogVideoPreviewDialog({ open, item, onClose }) {
  const dispatch = useAppDispatch();
  const videoRef = useRef(null);
  const hlsRef = useRef(null);
  const [previewResult, setPreviewResult] = useState({ assetId: null, data: null, error: '' });
  const assetId = item?.media_asset_id ? String(item.media_asset_id) : '';
  const resultMatchesAsset = previewResult.assetId === assetId;
  const preview = resultMatchesAsset ? previewResult.data : null;
  const error = resultMatchesAsset ? previewResult.error : '';
  const loading = Boolean(open && assetId && !resultMatchesAsset);

  useEffect(() => {
    if (!open || !assetId) return undefined;
    let active = true;
    dispatch(fetchCatalogMediaPreview(assetId)).unwrap()
      .then((response) => {
        if (active) {
          setPreviewResult({
            assetId,
            data: response.data ? { ...response.data, expires_in_seconds: response.expires_in_seconds } : null,
            error: '',
          });
        }
      })
      .catch((cause) => {
        if (active) setPreviewResult({
          assetId,
          data: null,
          error: typeof cause === 'string' ? cause : cause?.response?.data?.message || cause?.message || 'A protected preview could not be loaded.',
        });
      });
    return () => { active = false; };
  }, [assetId, dispatch, open]);

  useEffect(() => {
    if (!open || !preview?.expires_in_seconds || !assetId) return undefined;
    const refreshMs = Math.max(15000, (Number(preview.expires_in_seconds) - 15) * 1000);
    const timer = window.setTimeout(() => {
      dispatch(fetchCatalogMediaPreview(assetId)).unwrap()
        .then((response) => {
          if (response?.data) {
            setPreviewResult({
              assetId,
              data: { ...response.data, expires_in_seconds: response.expires_in_seconds },
              error: '',
            });
          }
        })
        .catch(() => {});
    }, refreshMs);
    return () => window.clearTimeout(timer);
  }, [assetId, dispatch, open, preview]);

  useEffect(() => {
    const video = videoRef.current;
    const manifestUrl = preview?.manifest_url;
    if (!open || !video || !manifestUrl) return undefined;

    let cancelled = false;
    const resumeTime = video.currentTime || 0;
    const wasPlaying = !video.paused && !video.ended;
    const cleanup = () => {
      hlsRef.current?.destroy();
      hlsRef.current = null;
    };
    const resume = () => {
      if (resumeTime > 0) {
        try { video.currentTime = resumeTime; } catch { /* wait for metadata */ }
      }
      if (wasPlaying) video.play().catch(() => {});
    };

    import('hls.js').then(({ default: Hls }) => {
      if (cancelled) return;
      cleanup();
      if (Hls.isSupported()) {
        const hls = new Hls({ enableWorker: true });
        hlsRef.current = hls;
        hls.on(Hls.Events.MANIFEST_PARSED, resume);
        hls.loadSource(manifestUrl);
        hls.attachMedia(video);
      } else {
        video.src = manifestUrl;
        video.addEventListener('loadedmetadata', resume, { once: true });
      }
    }).catch(() => {
      if (!cancelled) video.src = manifestUrl;
    });

    return () => {
      cancelled = true;
      cleanup();
    };
  }, [open, preview?.manifest_url]);

  const handleClose = () => {
    hlsRef.current?.destroy();
    hlsRef.current = null;
    setPreviewResult({ assetId: null, data: null, error: '' });
    onClose();
  };

  return (
    <Dialog open={Boolean(open)} onClose={handleClose} fullWidth maxWidth="md">
      <DialogTitle sx={{ display: 'flex', alignItems: 'center', justifyContent: 'space-between', gap: 2 }}>
        <Box sx={{ minWidth: 0 }}>
          <Typography variant="h6" noWrap>{item?.name || 'Video preview'}</Typography>
          <Typography variant="caption" color="text.secondary">Authorized private media preview</Typography>
        </Box>
        <IconButton aria-label="Close video preview" onClick={handleClose}>
          <Iconify icon="mingcute:close-line" width={20} />
        </IconButton>
      </DialogTitle>
      <DialogContent dividers>
        <Stack spacing={2}>
          {error && <Alert severity="error">{error}</Alert>}
          {loading && <Box sx={{ py: 8, display: 'flex', justifyContent: 'center' }}><CircularProgress /></Box>}
          {!loading && !error && !preview?.manifest_url && (
            <Alert severity="info">No processed video preview is available for this title.</Alert>
          )}
          {preview?.manifest_url && (
            <Box
              component="video"
              ref={videoRef}
              controls
              autoPlay
              preload="metadata"
              poster={preview.poster_url}
              sx={{ display: 'block', width: '100%', aspectRatio: '16 / 9', bgcolor: 'common.black', borderRadius: 1.5 }}
            />
          )}
        </Stack>
      </DialogContent>
    </Dialog>
  );
}
