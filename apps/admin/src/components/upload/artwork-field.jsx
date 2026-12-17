'use client';

import { useEffect, useRef, useState } from 'react';

import Alert from '@mui/material/Alert';
import Box from '@mui/material/Box';
import Button from '@mui/material/Button';
import Card from '@mui/material/Card';
import Dialog from '@mui/material/Dialog';
import DialogActions from '@mui/material/DialogActions';
import DialogContent from '@mui/material/DialogContent';
import DialogTitle from '@mui/material/DialogTitle';
import Grid from '@mui/material/Grid';
import MenuItem from '@mui/material/MenuItem';
import Slider from '@mui/material/Slider';
import Stack from '@mui/material/Stack';
import Typography from '@mui/material/Typography';
import { useForm, useWatch } from 'react-hook-form';

import { Field, Form } from 'src/components/hook-form';
import { Iconify } from 'src/components/iconify';
import { AddFilesDialog } from 'src/components/upload/add-files-dialog';
import { getCropCanvasSource, ImageCropViewport } from 'src/components/upload/image-crop-viewport';

const artworkRatios = [
  { label: 'Web & Mobile Landscape · 16:9', value: '16:9', ratio: 16 / 9 },
  { label: 'Website card · 16:10', value: '16:10', ratio: 1.6 },
  { label: 'Mobile & Poster · 2:3', value: '2:3', ratio: 2 / 3 },
  { label: 'Square · 1:1', value: '1:1', ratio: 1 },
  { label: 'Original', value: 'original', ratio: null },
];

export function ArtworkField({ label, value, onChange, onUpload, uploading, disabled, urlInput }) {
  const [failedUrl, setFailedUrl] = useState('');
  const [localCropSource, setLocalCropSource] = useState('');
  const pendingLocalUpload = useRef(false);
  const previousValue = useRef(value);
  const [cropOpen, setCropOpen] = useState(false);
  const [zoom, setZoom] = useState(1);
  const [focus, setFocus] = useState([50, 50]);
  const [cropBusy, setCropBusy] = useState(false);
  const [cropError, setCropError] = useState('');
  const [filePickerOpen, setFilePickerOpen] = useState(false);
  const defaultRatio = label.toLowerCase().includes('poster') ? '2:3' : '16:9';
  const cropMethods = useForm({ defaultValues: { cropRatio: defaultRatio } });
  const cropRatio = useWatch({ control: cropMethods.control, name: 'cropRatio' });
  const imageFailed = Boolean(value && failedUrl === value);
  const selectedRatio = artworkRatios.find((ratio) => ratio.value === cropRatio) || artworkRatios[0];

  useEffect(() => () => {
    if (localCropSource) URL.revokeObjectURL(localCropSource);
  }, [localCropSource]);

  useEffect(() => {
    if (previousValue.current === value) return;
    previousValue.current = value;
    if (pendingLocalUpload.current) pendingLocalUpload.current = false;
    else setLocalCropSource('');
  }, [value]);

  const applyCrop = async () => {
    setCropError('');
    setCropBusy(true);
    try {
      const image = new Image();
      await new Promise((resolve, reject) => {
        image.onload = resolve;
        image.onerror = () => reject(new Error('This image could not be loaded for cropping.'));
        image.src = getCropCanvasSource(localCropSource || value);
      });

      const sourceRatio = image.naturalWidth / image.naturalHeight;
      const targetRatio = selectedRatio.ratio || sourceRatio;
      const baseWidth = sourceRatio > targetRatio ? image.naturalHeight * targetRatio : image.naturalWidth;
      const baseHeight = sourceRatio > targetRatio ? image.naturalHeight : image.naturalWidth / targetRatio;
      const cropWidth = baseWidth / zoom;
      const cropHeight = baseHeight / zoom;
      const sourceX = (image.naturalWidth - cropWidth) * (focus[0] / 100);
      const sourceY = (image.naturalHeight - cropHeight) * (focus[1] / 100);
      const outputWidth = targetRatio < 1 ? 1000 : 1600;
      const outputHeight = Math.round(outputWidth / targetRatio);
      const canvas = document.createElement('canvas');
      canvas.width = outputWidth;
      canvas.height = outputHeight;
      const context = canvas.getContext('2d');
      if (!context) throw new Error('Image crop is not supported by this browser.');
      context.drawImage(image, sourceX, sourceY, cropWidth, cropHeight, 0, 0, outputWidth, outputHeight);
      const blob = await new Promise((resolve) => canvas.toBlob(resolve, 'image/jpeg', 0.92));
      if (!blob) throw new Error('The cropped image could not be created.');
      const file = new File([blob], `${label.toLowerCase().replace(/[^a-z0-9]+/g, '-')}-artwork.jpg`, { type: 'image/jpeg' });
      const uploaded = await onUpload(file);
      if (uploaded) {
        setCropOpen(false);
        setLocalCropSource('');
      } else setCropError('The cropped image could not be uploaded. Check the page message and try again.');
    } catch (error) {
      setCropError(error.message || 'Cropping failed. For remote images, use an image host that allows browser access or upload the file first.');
    } finally {
      setCropBusy(false);
    }
  };

  return (
    <Grid item xs={12} md={6}>
      <Card variant="outlined" sx={{ p: 1.5, height: '100%', borderRadius: 2 }}>
        <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1.5} alignItems="stretch">
          <Stack spacing={1} sx={{ flex: 1, minWidth: 0 }}>
            {urlInput || <Typography variant="subtitle2">{label} URL</Typography>}
            {urlInput}
            <Stack direction="row" alignItems="center" spacing={1} flexWrap="wrap" useFlexGap>
              <Button size="small" variant="outlined" disabled={disabled || uploading} onClick={() => setFilePickerOpen(true)}>
                {uploading ? 'Uploading…' : 'Upload image'}
              </Button>
              <Button size="small" startIcon={<Iconify icon="solar:crop-minimalistic-line-duotone" />} disabled={!value || imageFailed || disabled || uploading} onClick={() => { setCropError(''); setCropOpen(true); }}>Adjust for visitor site</Button>
              {value && <Button size="small" color="error" disabled={disabled || uploading || cropBusy} onClick={() => {
                setLocalCropSource('');
                setFailedUrl('');
                setCropError('');
                onChange('');
              }}>Remove photo</Button>}
            </Stack>
            <Typography variant="caption" color="text.secondary">JPG, PNG, or WebP · up to 5 MB. Adjust the crop for visitor-site placements.</Typography>
          </Stack>
          <Box sx={{ width: { xs: '100%', sm: 132 }, maxWidth: { xs: '100%', sm: 132 }, aspectRatio: '16 / 10', flexShrink: 0, alignSelf: 'center', display: 'grid', placeItems: 'center', overflow: 'hidden', bgcolor: 'action.hover', borderRadius: 1.5, border: 1, borderColor: 'divider' }}>
            {(localCropSource || value) && !imageFailed ? <Box component="img" src={localCropSource || value} alt={`${label} preview`} onError={() => setFailedUrl(value)} sx={{ display: 'block', width: '100%', height: '100%', objectFit: 'cover' }} /> : <Typography variant="caption" color="text.secondary" textAlign="center" sx={{ px: 1 }}>{imageFailed ? 'Image unavailable' : 'No image'}</Typography>}
          </Box>
        </Stack>
      </Card>

      <Dialog open={cropOpen} onClose={() => !cropBusy && setCropOpen(false)} fullWidth maxWidth="sm">
        <Form methods={cropMethods} onSubmit={(event) => event.preventDefault()}>
          <DialogTitle>Adjust {label.toLowerCase()} for web &amp; mobile</DialogTitle>
          <DialogContent>
            <Stack spacing={2} sx={{ pt: 1 }}>
              <Typography variant="body2" color="text.secondary">Choose a web or mobile placement ratio, then position and zoom the image. Applying saves the cropped image to this draft.</Typography>
              <Field.Select name="cropRatio" size="small" label="Web & mobile placement">
                {artworkRatios.map((ratio) => <MenuItem key={ratio.value} value={ratio.value}>{ratio.label}</MenuItem>)}
              </Field.Select>
              <ImageCropViewport source={localCropSource || value} aspectRatio={selectedRatio.ratio} zoom={zoom} focus={focus} onFocusChange={setFocus} disabled={cropBusy || uploading} />
              <Box>
                <Stack direction="row" justifyContent="space-between" alignItems="center"><Typography variant="caption">Zoom · {zoom.toFixed(1)}×</Typography><Button size="small" onClick={() => { setZoom(1); setFocus([50, 50]); }} disabled={cropBusy || uploading}>Reset</Button></Stack>
                <Slider size="small" min={1} max={3} step={0.1} value={zoom} onChange={(_, next) => setZoom(next)} aria-label="Crop zoom" />
              </Box>
              {cropError && <Alert severity="error">{cropError}</Alert>}
            </Stack>
          </DialogContent>
          <DialogActions sx={{ p: 2 }}>
            <Button onClick={() => setCropOpen(false)} disabled={cropBusy}>Cancel</Button>
            <Button variant="contained" onClick={applyCrop} disabled={cropBusy || uploading}>{cropBusy ? 'Applying crop…' : 'Apply crop'}</Button>
          </DialogActions>
        </Form>
      </Dialog>

      <AddFilesDialog open={filePickerOpen} onClose={() => setFilePickerOpen(false)} disabled={disabled || uploading} onUpload={(files) => {
        const file = files[0];
        setLocalCropSource(URL.createObjectURL(file));
        pendingLocalUpload.current = true;
        setFailedUrl('');
        return onUpload(file).then((uploaded) => {
          if (!uploaded) {
            pendingLocalUpload.current = false;
            setLocalCropSource('');
            throw new Error('Image upload failed. Check the page message and try again.');
          }
          setZoom(1);
          setFocus([50, 50]);
          setCropError('');
          setCropOpen(true);
        });
      }} accept={{ 'image/jpeg': ['.jpg', '.jpeg'], 'image/png': ['.png'], 'image/webp': ['.webp'] }} maxSize={5 * 1024 * 1024} title={`Add ${label.toLowerCase()}`} description="JPG, PNG, or WebP · up to 5 MB · crop for visitor placements after upload" uploadLabel="Upload image" />
    </Grid>
  );
}
