'use client';

import { z as zod } from 'zod';
import { useCallback, useEffect, useRef, useState } from 'react';
import { useForm } from 'react-hook-form';
import { zodResolver } from '@hookform/resolvers/zod';
import Link from 'next/link';

import Alert from '@mui/material/Alert';
import Avatar from '@mui/material/Avatar';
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
import InputAdornment from '@mui/material/InputAdornment';
import MenuItem from '@mui/material/MenuItem';
import Slider from '@mui/material/Slider';
import Stack from '@mui/material/Stack';
import Table from '@mui/material/Table';
import TableBody from '@mui/material/TableBody';
import TableCell from '@mui/material/TableCell';
import TableContainer from '@mui/material/TableContainer';
import TableHead from '@mui/material/TableHead';
import TablePagination from '@mui/material/TablePagination';
import TableRow from '@mui/material/TableRow';
import Typography from '@mui/material/Typography';

import { Form, Field } from 'src/components/hook-form';
import { DashboardContent } from 'src/layouts/dashboard';
import { Iconify } from 'src/components/iconify';
import { AddFilesDialog } from 'src/components/upload/add-files-dialog';
import { getCropCanvasSource, ImageCropViewport } from 'src/components/upload/image-crop-viewport';
import { useAuthContext } from 'src/auth/hooks';
import { PERMISSIONS, hasPermission } from 'src/features/rbac/permissions';
import { rbacApi } from 'src/features/rbac/api/rbac.api';
import { EntityAnalyticsDrawer } from 'src/features/analytics/components/EntityAnalyticsDrawer';
import { StatusChip, ActionButton } from 'src/components/status';
import { TableSkeletonRows } from 'src/components/skeletons';
import { useAppDispatch, useAppSelector } from 'src/store/hooks';
import { clearCatalogErrors, fetchVideos, selectCatalog } from 'src/store/slices/catalogSlice';
import { videoCatalogApi } from './videoCatalog.api';

const emptyForm = {
  name: '', name_bn: '', short_desc: '', description: '', description_bn: '', poster_url: '',
  poster_tv_url: '', thumbnail_url: '', duration: '', release_date: '', access: 'free', plan_id: '',
  media_asset_id: '',
  IMDb_rating: '', content_rating: '', is_restricted: false, price: '', available_for: '',
  purchase_type: 'rental', access_duration: '', discount: '',
};

const emptyFilters = {
  search: '', status: '', access: '', media_source: '', artwork: '', review_status: '', sort_by: '',
};

const VideoDraftSchema = zod.object({
  name: zod.string().trim().min(1, 'Title is required.').max(255),
  name_bn: zod.string().max(255).optional().default(''),
  short_desc: zod.string().max(1000).optional().default(''),
  description: zod.string().optional().default(''),
  description_bn: zod.string().optional().default(''),
  poster_url: zod.string().optional().default(''),
  poster_tv_url: zod.string().optional().default(''),
  thumbnail_url: zod.string().optional().default(''),
  duration: zod.string().optional().default(''),
  release_date: zod.string().optional().default(''),
  access: zod.enum(['free', 'paid', 'pay-per-view']).default('free'),
  plan_id: zod.union([zod.string(), zod.number()]).optional().default(''),
  media_asset_id: zod.union([zod.string(), zod.number()]).optional().default(''),
  IMDb_rating: zod.union([zod.string(), zod.number()]).optional().default(''),
  content_rating: zod.string().optional().default(''),
  is_restricted: zod.boolean().default(false),
  price: zod.union([zod.string(), zod.number()]).optional().default(''),
  available_for: zod.union([zod.string(), zod.number()]).optional().default(''),
  purchase_type: zod.enum(['rental', 'onetime']).optional().default('rental'),
  access_duration: zod.union([zod.string(), zod.number()]).optional().default(''),
  discount: zod.union([zod.string(), zod.number()]).optional().default(''),
}).superRefine((data, ctx) => {
  if (data.access === 'paid' && !data.plan_id) {
    ctx.addIssue({ code: zod.ZodIssueCode.custom, path: ['plan_id'], message: 'Subscription plan is required.' });
  }
  if (data.access === 'pay-per-view') {
    if (data.price === '' || data.price === null || data.price === undefined) {
      ctx.addIssue({ code: zod.ZodIssueCode.custom, path: ['price'], message: 'Price is required.' });
    }
    if (data.available_for === '' || data.available_for === null || data.available_for === undefined) {
      ctx.addIssue({ code: zod.ZodIssueCode.custom, path: ['available_for'], message: 'Availability window is required.' });
    }
    if (data.purchase_type === 'rental' && (data.access_duration === '' || data.access_duration === null || data.access_duration === undefined)) {
      ctx.addIssue({ code: zod.ZodIssueCode.custom, path: ['access_duration'], message: 'Rental access duration is required.' });
    }
  }
});

const humanize = (value) => String(value || '—').replaceAll('_', ' ').replace(/\b\w/g, (letter) => letter.toUpperCase());

const artworkRatios = [
  { label: 'Website card · 16:10', value: '16:10', ratio: 1.6 },
  { label: 'Poster rail · 2:3', value: '2:3', ratio: 2 / 3 },
  { label: 'Square · 1:1', value: '1:1', ratio: 1 },
  { label: 'Original', value: 'original', ratio: null },
];

function ArtworkField({ label, value, onChange, onUpload, uploading, disabled }) {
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
  const cropMethods = useForm({ defaultValues: { cropRatio: '16:10' } });
  const cropRatio = cropMethods.watch('cropRatio');
  const imageFailed = Boolean(value && failedUrl === value);
  const selectedRatio = artworkRatios.find((ratio) => ratio.value === cropRatio) || artworkRatios[0];

  useEffect(() => {
    setZoom(1);
    setFocus([50, 50]);
  }, [cropRatio]);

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
      }
      else setCropError('The cropped image could not be uploaded. Check the page message and try again.');
    } catch (error) {
      setCropError(error.message || 'Cropping failed. For remote images, use an image host that allows browser access or upload the file first.');
    } finally {
      setCropBusy(false);
    }
  };

  return (
    <Grid item xs={12} md={6}>
      <Card variant="outlined" sx={{ p: 1.5, height: '100%', borderRadius: 2 }}>
        <Stack direction="row" spacing={1.5} alignItems="stretch">
          <Stack spacing={1} sx={{ flex: 1, minWidth: 0 }}>
            <Typography variant="subtitle2">{label}</Typography>
            <Stack direction="row" alignItems="center" spacing={1} flexWrap="wrap" useFlexGap>
              <Button size="small" variant="outlined" disabled={disabled || uploading} onClick={() => setFilePickerOpen(true)}>
                {uploading ? 'Uploading…' : 'Upload image'}
              </Button>
              <Button size="small" startIcon={<Iconify icon="solar:crop-minimalistic-line-duotone" />} disabled={!value || imageFailed || disabled || uploading} onClick={() => { setCropError(''); setCropOpen(true); }}>Adjust for visitor site</Button>
              {value && <Button size="small" color="error" disabled={disabled || uploading || cropBusy} onClick={() => {
                setLocalCropSource('');
                setFailedUrl('');
                setCropError('');
                onChange({ target: { value: '' } });
              }}>Remove photo</Button>}
            </Stack>
            <Typography variant="caption" color="text.secondary">Landscape cards and portrait rails use different crops.</Typography>
          </Stack>
          <Box sx={{ width: { xs: 96, sm: 112 }, aspectRatio: '16 / 10', flexShrink: 0, alignSelf: 'center', display: 'grid', placeItems: 'center', overflow: 'hidden', bgcolor: 'action.hover', borderRadius: 1.5, border: 1, borderColor: 'divider' }}>
            {(localCropSource || value) && !imageFailed ? <Box component="img" src={localCropSource || value} alt={`${label} preview`} onError={() => setFailedUrl(value)} sx={{ display: 'block', width: '100%', height: '100%', objectFit: 'cover' }} /> : <Typography variant="caption" color="text.secondary" textAlign="center" sx={{ px: 1 }}>{imageFailed ? 'Image unavailable' : 'No image'}</Typography>}
          </Box>
        </Stack>
      </Card>

      <Dialog open={cropOpen} onClose={() => !cropBusy && setCropOpen(false)} fullWidth maxWidth="sm">
        <Form methods={cropMethods} onSubmit={(event) => event.preventDefault()}>
          <DialogTitle>Adjust {label.toLowerCase()} for visitor cards</DialogTitle>
          <DialogContent>
            <Stack spacing={2} sx={{ pt: 1 }}>
              <Typography variant="body2" color="text.secondary">Choose a real website placement, then position and zoom the image. Applying uploads a new cropped image to this draft.</Typography>
              <Field.Select name="cropRatio" size="small" label="Visitor placement">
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
      <AddFilesDialog open={filePickerOpen} onClose={() => setFilePickerOpen(false)} onUpload={(files) => {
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
        });
      }} accept={{ 'image/jpeg': ['.jpg', '.jpeg'], 'image/png': ['.png'], 'image/webp': ['.webp'] }} maxSize={10 * 1024 * 1024} title={`Add ${label.toLowerCase()}`} description="JPG, PNG, or WebP · up to 10 MB · crop for visitor placements after upload" uploadLabel="Upload image" />
    </Grid>
  );
}

export function VideoCatalogPage() {
  const dispatch = useAppDispatch();
  const { data: videosPayload, loading, error: fetchError } = useAppSelector((state) => selectCatalog(state).videos);
  const { user } = useAuthContext();
  const canCreate = hasPermission(user, PERMISSIONS.CONTENT_CREATE);
  const canUpdate = hasPermission(user, PERMISSIONS.CONTENT_UPDATE);
  const canDelete = hasPermission(user, PERMISSIONS.CONTENT_DELETE);
  const canSubmit = hasPermission(user, PERMISSIONS.CONTENT_SUBMIT);
  const canAccessMedia = hasPermission(user, PERMISSIONS.MEDIA_VIEW) || hasPermission(user, PERMISSIONS.MEDIA_UPLOAD);
  const canAttachMedia = hasPermission(user, PERMISSIONS.MEDIA_VIEW) && hasPermission(user, PERMISSIONS.MEDIA_UPDATE);
  const [mediaAssets, setMediaAssets] = useState([]);
  const [applied, setApplied] = useState({});
  const [filterDialogOpen, setFilterDialogOpen] = useState(false);
  const [page, setPage] = useState(0);
  const [pageSize, setPageSize] = useState(25);
  const [actionError, setError] = useState('');
  const [notice, setNotice] = useState('');
  const [editorOpen, setEditorOpen] = useState(false);
  const [saving, setSaving] = useState(false);
  const [deleteTarget, setDeleteTarget] = useState(null);
  const [deleting, setDeleting] = useState(false);
  const [artworkUploading, setArtworkUploading] = useState({});
  const [editing, setEditing] = useState(null);
  const [analyticsVideo, setAnalyticsVideo] = useState(null);
  const [duplicateMatches, setDuplicateMatches] = useState([]);
  const [duplicateCheckError, setDuplicateCheckError] = useState('');
  const videos = videosPayload?.data || [];
  const plans = videosPayload?.plans || [];
  const meta = videosPayload?.meta || { current_page: page + 1, last_page: 1, per_page: pageSize, total: 0 };
  const error = actionError || fetchError;

  const searchMethods = useForm({ defaultValues: { search: '' } });
  const filterMethods = useForm({ defaultValues: { status: '', access: '', media_source: '', artwork: '', review_status: '', sort_by: '' } });
  const editorMethods = useForm({ resolver: zodResolver(VideoDraftSchema), defaultValues: emptyForm });

  const watchedName = editorMethods.watch('name');
  const watchedNameBn = editorMethods.watch('name_bn');
  const watchedAccess = editorMethods.watch('access');
  const watchedPurchaseType = editorMethods.watch('purchase_type');
  const watchedMediaAssetId = editorMethods.watch('media_asset_id');
  const watchedPosterUrl = editorMethods.watch('poster_url');
  const watchedThumbnailUrl = editorMethods.watch('thumbnail_url');
  const watchedPosterTvUrl = editorMethods.watch('poster_tv_url');

  const load = useCallback(() => {
    setError('');
    return dispatch(fetchVideos({ ...applied, page: page + 1, per_page: pageSize }));
  }, [applied, dispatch, page, pageSize]);

  useEffect(() => {
    const timer = window.setTimeout(() => { void load(); }, 0);
    return () => window.clearTimeout(timer);
  }, [load]);

  useEffect(() => {
    if (!canAttachMedia) return undefined;
    let active = true;
    Promise.all([
      videoCatalogApi.listMediaAssets({ category: 'standalone_video', status: 'ready', per_page: 100, sort: 'created_at', sort_dir: 'desc' }),
      videoCatalogApi.listMediaAssets({ category: 'video', status: 'ready', per_page: 100, sort: 'created_at', sort_dir: 'desc' }),
    ])
      .then((responses) => { if (active) setMediaAssets(responses.flatMap((response) => response.data || [])); })
      .catch(() => { if (active) setMediaAssets([]); });
    return () => { active = false; };
  }, [canAttachMedia]);

  useEffect(() => {
    if (!editorOpen) return undefined;
    const title = (watchedName || '').trim();
    const titleBn = (watchedNameBn || '').trim();
    if (title.length < 3 && titleBn.length < 3) {
      setDuplicateMatches([]);
      setDuplicateCheckError('');
      return undefined;
    }
    setDuplicateMatches([]);
    setDuplicateCheckError('');
    let active = true;
    const timer = window.setTimeout(() => {
      rbacApi.contentDuplicates({
        content_type: 'video',
        title: title.length >= 3 ? title : undefined,
        title_bn: titleBn.length >= 3 ? titleBn : undefined,
        exclude_id: editing?.id,
      }).then((response) => {
        if (active) { setDuplicateMatches(response.data || []); setDuplicateCheckError(''); }
      }).catch((cause) => {
        if (active) { setDuplicateMatches([]); setDuplicateCheckError(cause.response?.data?.message || 'Possible duplicate titles could not be checked.'); }
      });
    }, 300);
    return () => { active = false; window.clearTimeout(timer); };
  }, [editorOpen, watchedName, watchedNameBn, editing]);

  const openCreate = () => { setEditing(null); editorMethods.reset(emptyForm); setEditorOpen(true); };
  const openEdit = (video) => {
    if (video.status !== 'draft') return;
    setEditing(video);
    const nextForm = { ...emptyForm, ...video };
    Object.keys(emptyForm).forEach((field) => {
      if (typeof emptyForm[field] === 'string') nextForm[field] = video[field] == null ? emptyForm[field] : String(video[field]);
    });
    nextForm.access ||= 'free';
    nextForm.purchase_type ||= 'rental';
    nextForm.is_restricted = Boolean(video.is_restricted);
    editorMethods.reset(nextForm);
    setEditorOpen(true);
  };

  const save = editorMethods.handleSubmit(async (data) => {
    setSaving(true);
    setError('');
    setNotice('');
    const { media_asset_id: selectedAsset, ...editableFields } = data;
    const payload = { ...editableFields, ...(canAttachMedia ? { media_asset_id: selectedAsset ? Number(selectedAsset) : null } : {}), plan_id: data.plan_id || null, price: data.price || null, available_for: data.available_for || null, access_duration: data.access_duration || null, discount: data.discount || null, purchase_type: data.access === 'pay-per-view' ? data.purchase_type : null, IMDb_rating: data.IMDb_rating || null };
    try {
      if (editing) await videoCatalogApi.update(editing.id, payload);
      else await videoCatalogApi.create(payload);
      setEditorOpen(false);
      setNotice(editing ? 'Draft video updated.' : 'Video draft created. Add its artwork and media asset, then submit it for review.');
      if (!editing) setPage(0);
      await load();
    } catch (cause) {
      setError(cause.response?.data?.message || 'The video draft could not be saved.');
    } finally {
      setSaving(false);
    }
  });

  const submitForReview = async (video) => {
    setError('');
    setNotice('');
    try {
      await rbacApi.submitContent(video.id, { content_type: 'video' });
      setNotice(`“${video.name}” was submitted for review.`);
      await load();
    } catch (cause) {
      setError(cause.response?.data?.message || 'This video could not be submitted for review.');
    }
  };

  const deleteVideo = async () => {
    if (!deleteTarget) return;
    setDeleting(true);
    setError('');
    setNotice('');
    try {
      await videoCatalogApi.delete(deleteTarget.id);
      setDeleteTarget(null);
      setNotice(`“${deleteTarget.name || 'Untitled video'}” was deleted. Its media asset remains in the media library.`);
      if (videos.length === 1 && page > 0) setPage((current) => current - 1);
      else await load();
    } catch (cause) {
      setError(cause.response?.data?.message || 'This video could not be deleted. It may be published or awaiting review.');
    } finally {
      setDeleting(false);
    }
  };

  const uploadArtwork = async (field, file) => {
    setError('');
    setNotice('');
    setArtworkUploading((current) => ({ ...current, [field]: true }));
    try {
      const response = await videoCatalogApi.uploadArtwork(file);
      editorMethods.setValue(field, response.data.url, { shouldDirty: true });
      setNotice(`${humanize(field)} uploaded. Save the draft to keep this image.`);
      return true;
    } catch (cause) {
      setError(cause.response?.data?.message || 'The artwork image could not be uploaded.');
      return false;
    } finally {
      setArtworkUploading((current) => ({ ...current, [field]: false }));
    }
  };
  const applyCombinedFilters = (searchData, dialogData) => {
    const merged = { ...dialogData, search: (searchData.search || '').trim() };
    setPage(0);
    setApplied(Object.fromEntries(Object.entries(merged).filter(([, value]) => value !== '')));
    setFilterDialogOpen(false);
  };
  const handleSearch = searchMethods.handleSubmit((data) => applyCombinedFilters(data, filterMethods.getValues()));
  const applyFilters = filterMethods.handleSubmit((data) => applyCombinedFilters(searchMethods.getValues(), data));
  const artworkBusy = Object.values(artworkUploading).some(Boolean);
  const activeFilterEntries = Object.entries(applied).filter(([, value]) => Boolean(value));
  const activeFilters = activeFilterEntries.filter(([key]) => key !== 'search').length;
  const clearAppliedFilter = (name) => {
    setApplied((current) => {
      const next = { ...current };
      delete next[name];
      return next;
    });
    if (name === 'search') searchMethods.setValue('search', '');
    else filterMethods.setValue(name, '');
    setPage(0);
  };
  const clearAllFilters = () => {
    searchMethods.reset({ search: '' });
    filterMethods.reset({ status: '', access: '', media_source: '', artwork: '', review_status: '', sort_by: '' });
    setApplied({});
    setPage(0);
    setFilterDialogOpen(false);
  };
  const discardFilterChanges = () => {
    filterMethods.reset({
      status: applied.status || '', access: applied.access || '',
      media_source: applied.media_source || '', artwork: applied.artwork || '',
      review_status: applied.review_status || '', sort_by: applied.sort_by || '',
    });
    setFilterDialogOpen(false);
  };
  const filterLabels = {
    search: 'Search', status: 'Status', access: 'Access', media_source: 'Media source',
    artwork: 'Artwork', review_status: 'Review', sort_by: 'Sort',
  };
  const filterValueLabels = {
    draft: 'Draft', published: 'Published', free: 'Free', paid: 'Subscription',
    'pay-per-view': 'Pay per view', linked: 'Linked asset', missing: 'Missing',
    complete: 'Complete', not_submitted: 'Not submitted', in_review: 'In review',
    approved: 'Approved', rejected: 'Rejected', recently_updated: 'Recently updated',
    oldest_updated: 'Oldest updated', title_asc: 'Title: A to Z', title_desc: 'Title: Z to A',
    release_newest: 'Release: newest', release_oldest: 'Release: oldest',
  };

  return (
    <DashboardContent>
      <Stack spacing={2.5}>
        <Stack direction={{ xs: 'column', md: 'row' }} justifyContent="space-between" alignItems={{ md: 'center' }} spacing={1.5}>
          <Box>
            <Typography variant="h4">Video catalog</Typography>
            <Typography variant="body2" color="text.secondary" sx={{ mt: 0.5 }}>Create and manage standalone video drafts, access rules, artwork, and review submissions.</Typography>
          </Box>
          <Stack direction="row" spacing={1}>
            {canAccessMedia && <Button component={Link} href="/dashboard/media" variant="outlined" startIcon={<Iconify icon="solar:folder-with-files-bold" />}>Media library</Button>}
            {canCreate && <Button variant="contained" onClick={openCreate} startIcon={<Iconify icon="mingcute:add-line" />}>New video</Button>}
          </Stack>
        </Stack>

        {error && <Alert severity="error" onClose={() => { setError(''); dispatch(clearCatalogErrors()); }}>{error}</Alert>}
        {notice && <Alert severity="success" onClose={() => setNotice('')}>{notice}</Alert>}
        <Alert severity="info">Link a ready source asset in the draft editor. Reviewers can approve the video after its artwork, access rules and playback source are ready. Upload and processing remain in Media library.</Alert>

        <Grid container spacing={1.5}>
          {[
            ['All videos', meta.total],
            ['Drafts on this page', videos.filter((video) => video.status === 'draft').length],
            ['Published on this page', videos.filter((video) => video.status === 'published').length],
            ['Missing artwork on this page', videos.filter((video) => !video.poster_url && !video.thumbnail_url).length],
          ].map(([label, value]) => <Grid item xs={6} md={3} key={label}><Card><CardContent sx={{ py: 2 }}><Typography variant="body2" color="text.secondary">{label}</Typography><Typography variant="h4">{loading ? '—' : Number(value).toLocaleString()}</Typography></CardContent></Card></Grid>)}
        </Grid>

        <Card sx={{ borderRadius: 2.5 }}>
          <CardContent sx={{ p: { xs: 1.5, sm: 2 }, '&:last-child': { pb: { xs: 1.5, sm: 2 } } }}>
            <Stack spacing={activeFilterEntries.length ? 1.5 : 0}>
              <Form methods={searchMethods} onSubmit={handleSearch}>
                <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1.25}>
                  <Field.Text
                    name="search"
                    size="small"
                    placeholder="Search videos by title or slug"
                    InputProps={{ startAdornment: <InputAdornment position="start"><Iconify icon="solar:magnifer-linear" width={19} /></InputAdornment> }}
                  />
                  <Stack direction="row" spacing={1} flexShrink={0}>
                    <Button variant="outlined" onClick={() => setFilterDialogOpen(true)} startIcon={<Iconify icon="solar:filter-bold" />}>
                      Filters{activeFilters ? ` (${activeFilters})` : ''}
                    </Button>
                    <Button type="submit" variant="contained" startIcon={<Iconify icon="solar:magnifer-bold" />}>Search</Button>
                  </Stack>
                </Stack>
              </Form>

              {activeFilterEntries.length > 0 && <Stack direction="row" spacing={0.75} useFlexGap flexWrap="wrap" alignItems="center">
                <Typography variant="caption" color="text.secondary" sx={{ mr: 0.25 }}>Applied</Typography>
                {activeFilterEntries.map(([key, value]) => <Chip key={key} size="small" variant="outlined" label={`${filterLabels[key]}: ${filterValueLabels[value] || value}`} onDelete={() => clearAppliedFilter(key)} />)}
                <Button size="small" onClick={clearAllFilters}>Clear all</Button>
              </Stack>}
            </Stack>
          </CardContent>
        </Card>

        <Dialog open={filterDialogOpen} onClose={discardFilterChanges} fullWidth maxWidth="sm">
          <Form methods={filterMethods} onSubmit={applyFilters}>
            <DialogTitle sx={{ pb: 0.5 }}>Filter videos</DialogTitle>
            <DialogContent>
              <Typography variant="body2" color="text.secondary" sx={{ mb: 2 }}>Choose the catalog details you want to narrow down.</Typography>
              <Grid container spacing={1.5}>
                <Grid item xs={12} sm={6}><Field.Select name="status" size="small" label="Status"><MenuItem value="">All statuses</MenuItem><MenuItem value="draft">Draft</MenuItem><MenuItem value="published">Published</MenuItem></Field.Select></Grid>
                <Grid item xs={12} sm={6}><Field.Select name="access" size="small" label="Access"><MenuItem value="">All access types</MenuItem><MenuItem value="free">Free</MenuItem><MenuItem value="paid">Subscription</MenuItem><MenuItem value="pay-per-view">Pay per view</MenuItem></Field.Select></Grid>
                <Grid item xs={12} sm={6}><Field.Select name="review_status" size="small" label="Review status"><MenuItem value="">Any review state</MenuItem><MenuItem value="not_submitted">Not submitted</MenuItem><MenuItem value="in_review">In review</MenuItem><MenuItem value="approved">Approved</MenuItem><MenuItem value="rejected">Rejected</MenuItem></Field.Select></Grid>
                <Grid item xs={12} sm={6}><Field.Select name="media_source" size="small" label="Media source"><MenuItem value="">Any source</MenuItem><MenuItem value="linked">Linked asset</MenuItem><MenuItem value="missing">No asset linked</MenuItem></Field.Select></Grid>
                <Grid item xs={12} sm={6}><Field.Select name="artwork" size="small" label="Artwork"><MenuItem value="">Any artwork</MenuItem><MenuItem value="complete">Has artwork</MenuItem><MenuItem value="missing">Missing artwork</MenuItem></Field.Select></Grid>
                <Grid item xs={12} sm={6}><Field.Select name="sort_by" size="small" label="Sort by"><MenuItem value="">Recently updated</MenuItem><MenuItem value="oldest_updated">Oldest updated</MenuItem><MenuItem value="title_asc">Title: A to Z</MenuItem><MenuItem value="title_desc">Title: Z to A</MenuItem><MenuItem value="release_newest">Release date: newest</MenuItem><MenuItem value="release_oldest">Release date: oldest</MenuItem></Field.Select></Grid>
              </Grid>
            </DialogContent>
            <DialogActions sx={{ px: 3, pb: 2.5 }}>
              <Button onClick={clearAllFilters}>Clear filters</Button>
              <Box sx={{ flex: 1 }} />
              <Button onClick={discardFilterChanges}>Cancel</Button>
              <Button type="submit" variant="contained">Apply filters</Button>
            </DialogActions>
          </Form>
        </Dialog>

        <Card>
          <TableContainer>
            <Table aria-label="Video catalog">
              <TableHead><TableRow><TableCell>Video</TableCell><TableCell>Access</TableCell><TableCell>Release</TableCell><TableCell>Media source</TableCell><TableCell>Status</TableCell><TableCell align="right">Actions</TableCell></TableRow></TableHead>
              <TableBody>
                {loading ? (
                  <TableSkeletonRows columns={6} rows={5} hasAvatar hasAction statusCol={4} />
                ) : (
                  <>
                    {videos.map((video) => (
                      <TableRow key={video.id} hover>
                        <TableCell><Stack direction="row" spacing={1.25} alignItems="center"><Avatar variant="rounded" src={video.poster_url || video.thumbnail_url || undefined} alt="" sx={{ width: 52, height: 64, bgcolor: 'action.hover' }}><Iconify icon="solar:videocamera-record-bold" /></Avatar><Box sx={{ minWidth: 0 }}><Typography variant="subtitle2" noWrap>{video.name || 'Untitled video'}</Typography>{video.name_bn && <Typography variant="caption" color="text.secondary" display="block" noWrap>{video.name_bn}</Typography>}<Typography variant="caption" color="text.secondary">ID {video.id} · {video.duration || 'Duration not set'}</Typography></Box></Stack></TableCell>
                        <TableCell><Typography variant="body2">{humanize(video.access)}</Typography>{video.access === 'paid' && <Typography variant="caption" color="text.secondary">{video.plan?.name || 'Plan not assigned'}</Typography>}{video.access === 'pay-per-view' && <Typography variant="caption" color="text.secondary">{video.price ? `${video.price} · ${humanize(video.purchase_type)} · ${video.purchase_type === 'rental' ? `${video.access_duration || '—'} rental days` : `${video.available_for || '—'} days available`}` : 'Price not set'}</Typography>}</TableCell>
                        <TableCell>{video.release_date || 'Unscheduled'}</TableCell>
                        <TableCell>{video.media_asset_id ? <ActionButton action="open" component={Link} href={`/dashboard/media/assets/${video.media_asset_id}`}>Asset #{video.media_asset_id}</ActionButton> : <Typography variant="caption" color="text.secondary">No asset linked</Typography>}</TableCell>
                        <TableCell><Stack direction="row" spacing={0.5} flexWrap="wrap" useFlexGap><StatusChip status={video.status} label={humanize(video.status)} />{video.review_status && <StatusChip status={video.review_status} label={humanize(video.review_status)} />}</Stack></TableCell>
                        <TableCell align="right"><Stack direction="row" justifyContent="flex-end" spacing={0.5}>
                          <ActionButton action="analytics" onClick={() => setAnalyticsVideo(video)}>Analytics</ActionButton>
                          {video.status === 'draft' && !['in_review', 'approved'].includes(video.review_status) && canUpdate && <ActionButton action="edit" onClick={() => openEdit(video)}>Edit</ActionButton>}
                          {video.status === 'draft' && !['in_review', 'approved'].includes(video.review_status) && canSubmit && <ActionButton action="submit" onClick={() => submitForReview(video)}>Submit for review</ActionButton>}
                          {video.status === 'draft' && !['in_review', 'approved'].includes(video.review_status) && canDelete && <ActionButton action="delete" onClick={() => setDeleteTarget(video)}>Delete</ActionButton>}
                        </Stack></TableCell>
                      </TableRow>
                    ))}
                    {!videos.length && <TableRow><TableCell colSpan={6}><Stack alignItems="center" spacing={1} sx={{ py: 5 }}><Iconify icon="solar:videocamera-record-bold-duotone" width={40} /><Typography variant="subtitle1">No videos found</Typography><Typography variant="body2" color="text.secondary">Try clearing filters or create a new video draft.</Typography>{canCreate && <Button onClick={openCreate}>Create video draft</Button>}</Stack></TableCell></TableRow>}
                  </>
                )}
              </TableBody>
            </Table>
          </TableContainer>
          <TablePagination component="div" count={meta.total || 0} page={page} rowsPerPage={pageSize} rowsPerPageOptions={[10, 25, 50, 100]} onPageChange={(_, value) => setPage(value)} onRowsPerPageChange={(event) => { setPageSize(Number(event.target.value)); setPage(0); }} />
        </Card>
      </Stack>

      <Dialog open={editorOpen} onClose={() => !saving && !artworkBusy && setEditorOpen(false)} fullWidth maxWidth="md">
        <Form methods={editorMethods} onSubmit={save}>
          <DialogTitle>{editing ? 'Edit video draft' : 'Create video draft'}</DialogTitle>
          <DialogContent>
            <Stack spacing={2} sx={{ pt: 1 }}>
              <Alert severity="info">This editor saves drafts only. Reviewers approve submissions and publishers control release; the form cannot publish a video directly.</Alert>
              <Grid container spacing={1.5}>
                <Grid item xs={12} md={6}><Field.Text name="name" label="Title *" inputProps={{ maxLength: 255 }} /></Grid>
                <Grid item xs={12} md={6}><Field.Text name="name_bn" label="Title in Bangla" inputProps={{ maxLength: 255 }} /></Grid>
                {duplicateCheckError && <Grid item xs={12}><Alert severity="info">{duplicateCheckError}</Alert></Grid>}
                {duplicateMatches.length > 0 && <Grid item xs={12}><Alert severity="warning"><Stack spacing={0.5}><Typography variant="subtitle2">Possible matching catalog titles</Typography>{duplicateMatches.map((match) => <Typography key={`${match.content_type}:${match.id}`} variant="body2">{match.name}{match.name_bn ? ` · ${match.name_bn}` : ''} — {humanize(match.type || match.content_type)} · {match.status ? 'Published' : 'Draft'} · {match.content_type} #{match.id}</Typography>)}<Typography variant="caption">Review these matches before saving. Similar titles are advisory and do not block distinct content.</Typography></Stack></Alert></Grid>}
                <Grid item xs={12}><Field.Text name="short_desc" label="Short description" multiline minRows={2} inputProps={{ maxLength: 1000 }} /></Grid>
                <Grid item xs={12} md={6}><Field.Text name="description" label="Description" multiline minRows={4} /></Grid>
                <Grid item xs={12} md={6}><Field.Text name="description_bn" label="Description in Bangla" multiline minRows={4} /></Grid>
                {canAttachMedia && <Grid item xs={12}><Field.Select name="media_asset_id" label="Ready source asset"><MenuItem value="">No source asset linked</MenuItem>{watchedMediaAssetId && !mediaAssets.some((asset) => String(asset.id) === String(watchedMediaAssetId)) && <MenuItem value={String(watchedMediaAssetId)}>Currently linked asset #{watchedMediaAssetId}</MenuItem>}{mediaAssets.map((asset) => <MenuItem key={asset.id} value={String(asset.id)}>{asset.display_name || asset.original_name} · {asset.processing_provider || 'local'} · {asset.id}</MenuItem>)}</Field.Select><Typography variant="caption" color="text.secondary">Only ready video source assets are available. Linking a source does not publish the catalog draft.</Typography></Grid>}
                <ArtworkField label="Poster" value={watchedPosterUrl} onChange={(event) => editorMethods.setValue('poster_url', event.target.value, { shouldDirty: true })} onUpload={(file) => uploadArtwork('poster_url', file)} uploading={artworkUploading.poster_url} disabled={editing ? !canUpdate : !canCreate} />
                <ArtworkField label="Thumbnail" value={watchedThumbnailUrl} onChange={(event) => editorMethods.setValue('thumbnail_url', event.target.value, { shouldDirty: true })} onUpload={(file) => uploadArtwork('thumbnail_url', file)} uploading={artworkUploading.thumbnail_url} disabled={editing ? !canUpdate : !canCreate} />
                <ArtworkField label="TV poster" value={watchedPosterTvUrl} onChange={(event) => editorMethods.setValue('poster_tv_url', event.target.value, { shouldDirty: true })} onUpload={(file) => uploadArtwork('poster_tv_url', file)} uploading={artworkUploading.poster_tv_url} disabled={editing ? !canUpdate : !canCreate} />
                <Grid item xs={6} md={3}><Field.Text name="duration" label="Duration" placeholder="00:42:00" /></Grid>
                <Grid item xs={6} md={3}><Field.DatePicker name="release_date" label="Release date" valueFormat="YYYY-MM-DD" /></Grid>
                <Grid item xs={12} md={4}><Field.Select name="access" label="Access"><MenuItem value="free">Free</MenuItem><MenuItem value="paid">Subscription plan</MenuItem><MenuItem value="pay-per-view">Pay per view</MenuItem></Field.Select></Grid>
                {watchedAccess === 'paid' && <Grid item xs={12} md={4}><Field.Select name="plan_id" label="Subscription plan *"><MenuItem value="">Choose plan</MenuItem>{plans.map((plan) => <MenuItem key={plan.id} value={plan.id}>{plan.name} · Level {plan.level}</MenuItem>)}</Field.Select></Grid>}
                {watchedAccess === 'pay-per-view' && <>
                  <Grid item xs={12} md={4}><Field.Select name="purchase_type" label="Purchase type *"><MenuItem value="rental">Rental</MenuItem><MenuItem value="onetime">One-time purchase</MenuItem></Field.Select></Grid>
                  <Grid item xs={6} md={4}><Field.Text name="price" type="number" label="Price *" inputProps={{ min: 0, step: '0.01' }} /></Grid>
                  <Grid item xs={6} md={4}><Field.Text name="available_for" type="number" label="Availability window (days) *" inputProps={{ min: 1, max: 3650 }} /></Grid>
                  {watchedPurchaseType === 'rental' && <Grid item xs={6} md={4}><Field.Text name="access_duration" type="number" label="Rental access (days) *" inputProps={{ min: 1, max: 3650 }} /></Grid>}
                  <Grid item xs={6} md={4}><Field.Text name="discount" type="number" label="Discount (%)" inputProps={{ min: 0, max: 99, step: '0.01' }} /></Grid>
                </>}
                <Grid item xs={6} md={3}><Field.Text name="IMDb_rating" type="number" label="IMDb rating" inputProps={{ min: 0, max: 10, step: '0.1' }} /></Grid>
                <Grid item xs={6} md={3}><Field.Text name="content_rating" label="Content rating" /></Grid>
                <Grid item xs={12}><Field.Switch name="is_restricted" label="Restrict this video from child profiles" /></Grid>
              </Grid>
              {watchedAccess === 'paid' && <Typography variant="caption" color="text.secondary">If you need the plan ID, open Subscriptions in another tab and use the plan level shown there.</Typography>}
            </Stack>
          </DialogContent>
          <DialogActions sx={{ px: 3, pb: 2.5 }}><Button onClick={() => setEditorOpen(false)} disabled={saving || artworkBusy}>Cancel</Button><Button type="submit" variant="contained" disabled={saving || artworkBusy || (!canCreate && !editing)}>{saving ? 'Saving…' : editing ? 'Save draft' : 'Create draft'}</Button></DialogActions>
        </Form>
      </Dialog>

      <Dialog open={Boolean(deleteTarget)} onClose={() => !deleting && setDeleteTarget(null)} fullWidth maxWidth="xs">
        <DialogTitle>Delete video draft?</DialogTitle>
        <DialogContent>
          <Typography variant="body2" color="text.secondary">
            This will remove <strong>{deleteTarget?.name || 'this video'}</strong> from the catalog. The video record is archived for recovery, and its linked media asset is retained.
          </Typography>
        </DialogContent>
        <DialogActions sx={{ p: 2 }}>
          <Button onClick={() => setDeleteTarget(null)} disabled={deleting}>Cancel</Button>
          <Button color="error" variant="contained" onClick={deleteVideo} disabled={deleting}>{deleting ? 'Deleting…' : 'Delete draft'}</Button>
        </DialogActions>
      </Dialog>

      <EntityAnalyticsDrawer
        open={Boolean(analyticsVideo)}
        onClose={() => setAnalyticsVideo(null)}
        entityType="video"
        entityId={analyticsVideo?.id}
        title={analyticsVideo?.name}
      />
    </DashboardContent>
  );
}
