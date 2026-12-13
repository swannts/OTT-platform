'use client';

import { z as zod } from 'zod';
import { useCallback, useEffect, useMemo, useState } from 'react';
import { useForm } from 'react-hook-form';
import { zodResolver } from '@hookform/resolvers/zod';
import { useUrlTabs } from 'src/hooks/use-url-tabs';
import Alert from '@mui/material/Alert';
import Accordion from '@mui/material/Accordion';
import AccordionDetails from '@mui/material/AccordionDetails';
import AccordionSummary from '@mui/material/AccordionSummary';
import Button from '@mui/material/Button';
import Card from '@mui/material/Card';
import CardContent from '@mui/material/CardContent';
import Box from '@mui/material/Box';
import Chip from '@mui/material/Chip';
import Dialog from '@mui/material/Dialog';
import DialogActions from '@mui/material/DialogActions';
import DialogContent from '@mui/material/DialogContent';
import DialogTitle from '@mui/material/DialogTitle';
import Grid from '@mui/material/Grid';
import MenuItem from '@mui/material/MenuItem';
import Stack from '@mui/material/Stack';
import Tab from '@mui/material/Tab';
import Tabs from '@mui/material/Tabs';
import Table from '@mui/material/Table';
import TableBody from '@mui/material/TableBody';
import TableCell from '@mui/material/TableCell';
import TableHead from '@mui/material/TableHead';
import TableRow from '@mui/material/TableRow';
import TableContainer from '@mui/material/TableContainer';
import Typography from '@mui/material/Typography';
import Slider from '@mui/material/Slider';

import { Form, Field } from 'src/components/hook-form';
import { StatusChip, ActionButton } from 'src/components/status';

import { DashboardContent } from 'src/layouts/dashboard';
import { useAuthContext } from 'src/auth/hooks';
import { PERMISSIONS, hasPermission } from 'src/features/rbac/permissions';
import { RbacPageHeader } from 'src/features/rbac/components/RbacPageHeader';
import { SectionAnalyticsSummary } from 'src/features/analytics/components/SectionAnalyticsSummary';
import { EntityAnalyticsDrawer } from 'src/features/analytics/components/EntityAnalyticsDrawer';
import { useAppDispatch, useAppSelector } from 'src/store/hooks';
import {
  approveMarketingCampaign,
  createMarketingBanner,
  createMarketingCampaign,
  deleteMarketingBanner,
  fetchMarketingBannerContentTypes,
  fetchMarketingBanners,
  fetchMarketingCampaignAnalytics,
  fetchMarketingCampaigns,
  fetchMarketingHomepage,
  fetchMarketingHomepageCatalog,
  fetchMarketingHomepageRevisions,
  fetchMarketingOverview,
  fetchMarketingSegments,
  pauseMarketingCampaign,
  previewMarketingHomepageDraft,
  rejectMarketingCampaign,
  rollbackMarketingHomepageRevision,
  saveMarketingHomepageDraft,
  scheduleMarketingCampaign,
  scheduleMarketingHomepage,
  selectMarketing,
  submitMarketingCampaign,
  updateMarketingBanner,
  updateMarketingCampaign,
  updateMarketingHomepage,
  uploadMarketingBannerArtwork,
} from 'src/store/slices/marketingSlice';
import { toast } from 'src/components/snackbar';
import { AddFilesDialog } from 'src/components/upload/add-files-dialog';
import { getCropCanvasSource, ImageCropViewport } from 'src/components/upload/image-crop-viewport';
import { RowActionsMenu } from 'src/components/row-actions-menu';

const message = (error) => error?.response?.data?.message || 'The marketing request could not be completed.';
const isBannerEnabled = (banner) => banner?.status === true || banner?.status === 1 || banner?.status === '1';
const DEFAULT_HOMEPAGE = {
  sections: [],
  premium_card: { enabled: false, title: '', description: '', image_url: '', cta: '', url: '' },
  latest_movies: [],
};
const CURATED_HOMEPAGE_SECTIONS = {
  'latest-movies': { label: 'Trending Now', contentType: 'movie' },
  'live-now': { label: 'Live Now', contentType: 'live_tv' },
  'top-10': { label: 'Top 10 Today', contentType: 'movie' },
  'popular-tvshows': { label: 'Popular TV Shows & Series', contentType: 'tvshow' },
  'popular-movies': { label: 'Popular Movies', contentType: 'movie' },
  'pay-per-view': { label: 'Pay-Per-View Exclusives', contentType: 'pay_per_view' },
};

const bannerCropPresets = {
  poster: { label: 'Poster artwork · 2:3', ratio: 2 / 3, width: 1000 },
  background: { label: 'Homepage hero · 16:9', ratio: 16 / 9, width: 1920 },
};

const defaultCampaignForm = {
  name: '',
  kind: 'notification',
  channel: 'email',
  audience_segment: 'email_consented',
  subject: '',
  body: '',
  call_to_action: '',
  destination_url: '',
  coupon_id: '',
  featured_content: '',
  headline: '',
  description: '',
  hero_image: '',
  variant_b_percent: 0,
  variant_b_subject: '',
  variant_b_body: '',
  variant_b_url: '',
};

const CampaignBuilderSchema = zod.object({
  name: zod.string().trim().min(1, 'Campaign name is required.'),
  kind: zod.string().default('notification'),
  channel: zod.string().default('email'),
  audience_segment: zod.string().default('email_consented'),
  subject: zod.string().optional().default(''),
  body: zod.string().trim().min(1, 'Message / campaign description is required.'),
  call_to_action: zod.string().optional().default(''),
  destination_url: zod.string().optional().default(''),
  coupon_id: zod.union([zod.string(), zod.number()]).optional().default(''),
  featured_content: zod.string().optional().default(''),
  headline: zod.string().optional().default(''),
  description: zod.string().optional().default(''),
  hero_image: zod.string().optional().default(''),
  variant_b_percent: zod.coerce.number().min(0).max(50).default(0),
  variant_b_subject: zod.string().optional().default(''),
  variant_b_body: zod.string().optional().default(''),
  variant_b_url: zod.string().optional().default(''),
});

const defaultBannerForm = {
  title: '',
  banner_for: 'home',
  type: '',
  type_name: '',
  type_name_bn: '',
  click_url: '',
  description: '',
  description_bn: '',
  starts_at: '',
  ends_at: '',
  status: 'true',
};

const BannerSchema = zod.object({
  title: zod.string().trim().min(1, 'Internal banner name is required.').max(120),
  banner_for: zod.string().default('home'),
  type: zod.string().optional().default(''),
  type_name: zod.string().max(191).optional().default(''),
  type_name_bn: zod.string().max(191).optional().default(''),
  click_url: zod.string().optional().default(''),
  description: zod.string().max(5000).optional().default(''),
  description_bn: zod.string().max(5000).optional().default(''),
  starts_at: zod.string().optional().default(''),
  ends_at: zod.string().optional().default(''),
  status: zod.string().default('true'),
});

const HomepageScheduleSchema = zod.object({
  scheduled_at: zod.string().min(1, 'Publish time is required.'),
});

const ScheduleCampaignSchema = zod.object({
  scheduled_at: zod.string().min(1, 'Schedule time is required.'),
  expires_at: zod.string().optional().default(''),
});

const RejectCampaignSchema = zod.object({
  note: zod.string().trim().min(1, 'Revision note is required.'),
});

function BannerArtworkField({ kind, value, onChange, onUpload, onError, disabled }) {
  const [source, setSource] = useState('');
  const [preview, setPreview] = useState('');
  const [cropOpen, setCropOpen] = useState(false);
  const [zoom, setZoom] = useState(1);
  const [focus, setFocus] = useState([50, 50]);
  const [working, setWorking] = useState(false);
  const [filePickerOpen, setFilePickerOpen] = useState(false);
  const preset = bannerCropPresets[kind];

  useEffect(() => () => {
    if (source.startsWith('blob:')) URL.revokeObjectURL(source);
  }, [source]);

  const selectFile = (file) => {
    if (!file) return;
    if (!['image/jpeg', 'image/png', 'image/webp'].includes(file.type) || file.size > 10 * 1024 * 1024) {
      onError(new Error('Choose a JPG, PNG, or WebP image smaller than 10 MB.'));
      return;
    }
    setSource(URL.createObjectURL(file));
    setZoom(1);
    setFocus([50, 50]);
    setCropOpen(true);
  };

  const applyCrop = async () => {
    setWorking(true);
    try {
      const image = new Image();
      await new Promise((resolve, reject) => {
        image.onload = resolve;
        image.onerror = () => reject(new Error('This image cannot be cropped. Upload the image if its host blocks browser access.'));
        image.src = getCropCanvasSource(source || value);
      });
      const sourceRatio = image.naturalWidth / image.naturalHeight;
      const cropWidthBase = sourceRatio > preset.ratio ? image.naturalHeight * preset.ratio : image.naturalWidth;
      const cropHeightBase = sourceRatio > preset.ratio ? image.naturalHeight : image.naturalWidth / preset.ratio;
      const cropWidth = cropWidthBase / zoom;
      const cropHeight = cropHeightBase / zoom;
      const x = (image.naturalWidth - cropWidth) * focus[0] / 100;
      const y = (image.naturalHeight - cropHeight) * focus[1] / 100;
      const canvas = document.createElement('canvas');
      canvas.width = preset.width;
      canvas.height = Math.round(preset.width / preset.ratio);
      const context = canvas.getContext('2d');
      if (!context) throw new Error('Image cropping is not supported by this browser.');
      context.drawImage(image, x, y, cropWidth, cropHeight, 0, 0, canvas.width, canvas.height);
      const blob = await new Promise((resolve) => canvas.toBlob(resolve, 'image/jpeg', 0.92));
      if (!blob) throw new Error('The cropped image could not be created.');
      const result = await onUpload(new File([blob], `banner-${kind}.jpg`, { type: 'image/jpeg' }), kind);
      if (result) {
        onChange(result);
        setPreview(result);
        setCropOpen(false);
        setSource('');
      }
    } catch (error) {
      onError(error);
    } finally {
      setWorking(false);
    }
  };

  const image = source || preview || value;
  const fieldName = kind === 'poster' ? 'poster_url' : 'file_url';
  const isPoster = kind === 'poster';
  return <>
    <Stack spacing={1.25}>
      <input type="hidden" name={fieldName} value={value || ''} />
      <Stack direction="row" spacing={1} alignItems="center" flexWrap="wrap" useFlexGap>
        <Button size="small" variant="outlined" disabled={disabled} onClick={() => setFilePickerOpen(true)}>{isPoster ? 'Upload poster' : 'Upload hero image'}</Button>
        <Button size="small" disabled={!value || disabled} onClick={() => { setSource(''); setZoom(1); setFocus([50, 50]); setCropOpen(true); }}>Crop existing image</Button>
        <Typography variant="caption" color="text.secondary">{preset.label} · crop to fit · up to 10 MB</Typography>
      </Stack>
      {image && <>
        <Box sx={{ aspectRatio: `${preset.ratio}`, alignSelf: isPoster ? 'flex-start' : 'stretch', width: isPoster ? 112 : '100%', height: isPoster ? 168 : 'auto', maxWidth: '100%', overflow: 'hidden', borderRadius: 1.5, bgcolor: 'grey.900', border: '1px solid', borderColor: 'divider' }}><Box component="img" src={image} alt={`${isPoster ? 'Poster' : 'Homepage hero'} artwork preview`} sx={{ display: 'block', width: '100%', height: '100%', objectFit: 'cover' }} /></Box>
        <Button size="small" color="error" disabled={disabled} onClick={() => { setSource(''); setPreview(''); setZoom(1); setFocus([50, 50]); onChange(''); }}>Remove photo</Button>
      </>}
    </Stack>
    <Dialog open={cropOpen} onClose={() => !working && setCropOpen(false)} fullWidth maxWidth="sm">
      <DialogTitle>Crop {kind === 'poster' ? 'website card artwork' : 'hero background'}</DialogTitle>
      <DialogContent><Stack spacing={2} sx={{ pt: 1 }}>
        <Typography variant="body2" color="text.secondary">Crop this image to {preset.label} ({preset.width} × {Math.round(preset.width / preset.ratio)} pixels).</Typography>
        <ImageCropViewport source={source || value} aspectRatio={preset.ratio} zoom={zoom} focus={focus} onFocusChange={setFocus} disabled={working} />
        <Box>
          <Stack direction="row" justifyContent="space-between" alignItems="center"><Typography variant="caption">Zoom · {zoom.toFixed(1)}×</Typography><Button size="small" onClick={() => { setZoom(1); setFocus([50, 50]); }} disabled={working}>Reset</Button></Stack>
          <Slider size="small" min={1} max={3} step={0.1} value={zoom} onChange={(_, next) => setZoom(next)} aria-label="Crop zoom" />
        </Box>
      </Stack></DialogContent>
      <DialogActions><Button onClick={() => setCropOpen(false)} disabled={working}>Cancel</Button><Button variant="contained" onClick={applyCrop} disabled={working || disabled}>{working ? 'Cropping and uploading…' : 'Apply crop and upload'}</Button></DialogActions>
    </Dialog>
    <AddFilesDialog open={filePickerOpen} onClose={() => setFilePickerOpen(false)} onUpload={(files) => selectFile(files[0])} accept={{ 'image/jpeg': ['.jpg', '.jpeg'], 'image/png': ['.png'], 'image/webp': ['.webp'] }} maxSize={10 * 1024 * 1024} title={`Add ${isPoster ? 'poster' : 'hero'} image`} description="JPG, PNG, or WebP · up to 10 MB · crop to fit after selection" uploadLabel="Continue to crop" />
  </>;
}

function Metric({ label, value }) {
  return <Card><CardContent><Typography variant="body2" color="text.secondary">{label}</Typography><Typography variant="h4">{value ?? '—'}</Typography></CardContent></Card>;
}

export function MarketingOperationsPage() {
  const dispatch = useAppDispatch();
  const { user } = useAuthContext();
  const {
    overview: overviewState,
    campaigns: campaignsState,
    banners: bannersState,
  } = useAppSelector(selectMarketing);
  const canManageBannersForTabs = hasPermission(user, PERMISSIONS.MARKETING_BANNERS_MANAGE);
  const visibleMarketingTabs = useMemo(
    () => ['calendar', 'builder', 'segments', ...(canManageBannersForTabs ? ['banners', 'layout'] : [])],
    [canManageBannersForTabs],
  );
  const { value: tab, setValue: setTab, onChange: handleTabChange } = useUrlTabs('/dashboard/marketing', visibleMarketingTabs, 'calendar');
  const [segments, setSegments] = useState(null);
  const [bannerContentTypes, setBannerContentTypes] = useState([]);
  const [homepage, setHomepage] = useState(DEFAULT_HOMEPAGE);
  const [homepageRevisions, setHomepageRevisions] = useState([]);
  const [homepageScheduleOpen, setHomepageScheduleOpen] = useState(false);
  const [homepageDraftPreview, setHomepageDraftPreview] = useState(null);
  const [homepageSelections, setHomepageSelections] = useState({});
  const [homepageSelectionModes, setHomepageSelectionModes] = useState({});
  const [contentEditingSection, setContentEditingSection] = useState('latest-movies');
  const [catalogSearch, setCatalogSearch] = useState('');
  const [catalogItems, setCatalogItems] = useState([]);
  const [selected, setSelected] = useState(null);
  const [analytics, setAnalytics] = useState(null);
  const [bannerEdit, setBannerEdit] = useState(null);
  const [bannerDelete, setBannerDelete] = useState(null);
  const [bannerDialogOpen, setBannerDialogOpen] = useState(false);
  const [bannerSearch, setBannerSearch] = useState('');
  const [bannerPlacement, setBannerPlacement] = useState('all');
  const [bannerStatus, setBannerStatus] = useState('all');
  const [posterPreview, setPosterPreview] = useState('');
  const [backgroundPreview, setBackgroundPreview] = useState('');
  const [uploadingArtwork, setUploadingArtwork] = useState('');
  const [busy, setBusy] = useState(false);
  const [localError, setLocalError] = useState('');
  const [notice, setNotice] = useState('');
  const [scheduleTarget, setScheduleTarget] = useState(null);
  const [rejectTarget, setRejectTarget] = useState(null);
  const [drawerEntity, setDrawerEntity] = useState(null);

  const campaignMethods = useForm({ resolver: zodResolver(CampaignBuilderSchema), defaultValues: defaultCampaignForm });
  const bannerMethods = useForm({ resolver: zodResolver(BannerSchema), defaultValues: defaultBannerForm });
  const bannerFilterMethods = useForm({ defaultValues: { search: '', placement: 'all', status: 'all' } });
  const homepageMethods = useForm({
    defaultValues: {
      ...DEFAULT_HOMEPAGE,
      content_editing_section: 'latest-movies',
      selection_modes: {},
      catalog_search: '',
    },
  });
  const homepageScheduleMethods = useForm({
    resolver: zodResolver(HomepageScheduleSchema),
    defaultValues: { scheduled_at: '' },
  });
  const scheduleCampaignMethods = useForm({
    resolver: zodResolver(ScheduleCampaignSchema),
    defaultValues: { scheduled_at: '', expires_at: '' },
  });
  const rejectMethods = useForm({
    resolver: zodResolver(RejectCampaignSchema),
    defaultValues: { note: '' },
  });

  const watchedBannerType = bannerMethods.watch('type');
  const watchedHomepage = homepageMethods.watch();
  const watchedHomepageScheduleAt = homepageScheduleMethods.watch('scheduled_at');
  const watchedScheduleAt = scheduleCampaignMethods.watch('scheduled_at');
  const watchedRejectNote = rejectMethods.watch('note');

  const canManage = hasPermission(user, PERMISSIONS.MARKETING_CAMPAIGNS_MANAGE);
  const canApprove = hasPermission(user, PERMISSIONS.MARKETING_CAMPAIGNS_APPROVE);
  const canManageBanners = hasPermission(user, PERMISSIONS.MARKETING_BANNERS_MANAGE);
  const dashboard = overviewState.data;
  const campaigns = Array.isArray(campaignsState.data) ? campaignsState.data : campaignsState.data?.data || [];
  const banners = canManageBanners
    ? (Array.isArray(bannersState.data) ? bannersState.data : bannersState.data?.data || [])
    : [];
  const error = localError || overviewState.error || campaignsState.error || (canManageBanners ? bannersState.error : '');
  const filteredBanners = banners.filter((banner) => {
    const query = bannerSearch.trim().toLowerCase();
    return (!query || `${banner.title || ''} ${banner.type_name || ''} ${banner.type_name_bn || ''}`.toLowerCase().includes(query))
      && (bannerPlacement === 'all' || banner.banner_for === bannerPlacement)
      && (bannerStatus === 'all' || isBannerEnabled(banner) === (bannerStatus === 'active'));
  });
  const currentContentSelection = homepageSelections[contentEditingSection] || [];
  const currentContentSection = CURATED_HOMEPAGE_SECTIONS[contentEditingSection];
  const updateCurrentContentSelection = (update) => setHomepageSelections((current) => {
    const selectedItems = current[contentEditingSection] || [];
    return {
      ...current,
      [contentEditingSection]: typeof update === 'function' ? update(selectedItems) : update,
    };
  });

  const loadMarketing = useCallback(async () => {
    const requests = [
      dispatch(fetchMarketingOverview()).unwrap(),
      dispatch(fetchMarketingCampaigns()).unwrap(),
      dispatch(fetchMarketingSegments()).unwrap(),
    ];
    if (canManageBanners) {
      requests.push(
        dispatch(fetchMarketingBanners()).unwrap(),
        dispatch(fetchMarketingHomepage()).unwrap(),
        dispatch(fetchMarketingBannerContentTypes()).unwrap(),
      );
    }
    const [, , nextSegments, , nextHomepage, nextBannerContentTypes] = await Promise.all(requests);
    return { nextSegments, nextHomepage, nextBannerContentTypes };
  }, [canManageBanners, dispatch]);

  const applyMarketing = useCallback(({ nextSegments, nextHomepage, nextBannerContentTypes }) => {
    setSegments(nextSegments);
    setBannerContentTypes(Array.isArray(nextBannerContentTypes) ? nextBannerContentTypes : []);
    if (nextHomepage) {
      const editableHomepage = nextHomepage.draft_config || nextHomepage;
      setHomepage(editableHomepage);
      const selectionSource = nextHomepage.draft_config ? nextHomepage.draft_selected_items : nextHomepage.selected_items;
      const selectedItems = {};
      Object.keys(CURATED_HOMEPAGE_SECTIONS).forEach((key) => {
        selectedItems[key] = selectionSource?.[key]
          || (key === 'latest-movies' ? (nextHomepage.draft_config ? nextHomepage.draft_latest_movies : nextHomepage.latest_movies) || [] : []);
      });
      setHomepageSelections(selectedItems);
      const modes = Object.fromEntries(editableHomepage.sections
        .filter((section) => CURATED_HOMEPAGE_SECTIONS[section.key])
        .map((section) => [section.key, Array.isArray(section.content_ids) ? 'curated' : 'automatic']));
      setHomepageSelectionModes(modes);
      homepageMethods.reset({
        ...editableHomepage,
        sections: editableHomepage.sections.map((section) => ({
          ...section,
          target_languages: Array.isArray(section.target_languages) ? section.target_languages : [],
        })),
        content_editing_section: contentEditingSection,
        selection_modes: modes,
        catalog_search: catalogSearch,
      });
    }
  }, [catalogSearch, contentEditingSection, homepageMethods]);

  const refresh = useCallback(async () => {
    setLocalError('');
    try {
      applyMarketing(await loadMarketing());
    } catch (cause) {
      setLocalError(typeof cause === 'string' ? cause : message(cause));
    }
  }, [applyMarketing, loadMarketing]);

  useEffect(() => {
    if (!canManage) return undefined;

    let active = true;
    loadMarketing()
      .then((result) => {
        if (active) {
          applyMarketing(result);
          setLocalError('');
        }
      })
      .catch((cause) => {
        if (active) setLocalError(typeof cause === 'string' ? cause : message(cause));
      });
    return () => {
      active = false;
    };
  }, [applyMarketing, canManage, loadMarketing]);

  useEffect(() => {
    if (!canManageBanners || tab !== 'layout') return undefined;
    let active = true;
    const timer = window.setTimeout(() => {
      dispatch(fetchMarketingHomepageCatalog({ search: catalogSearch, contentType: currentContentSection?.contentType || 'movie' }))
        .unwrap()
        .then((result) => { if (active) setCatalogItems(result?.data || []); })
        .catch((cause) => { if (active) setLocalError(typeof cause === 'string' ? cause : message(cause)); });
    }, 250);
    return () => { active = false; window.clearTimeout(timer); };
  }, [canManageBanners, catalogSearch, contentEditingSection, currentContentSection?.contentType, dispatch, tab]);

  useEffect(() => {
    if (!canManageBanners || tab !== 'layout') return undefined;
    let active = true;
    dispatch(fetchMarketingHomepageRevisions()).unwrap().then((result) => {
      if (active) setHomepageRevisions(result?.data || []);
    }).catch((cause) => { if (active) setLocalError(typeof cause === 'string' ? cause : message(cause)); });
    return () => { active = false; };
  }, [canManageBanners, dispatch, tab]);

  const perform = async (action, success, refreshAfter = true) => {
    setBusy(true); setLocalError(''); setNotice('');
    try { await action(); setNotice(success); if (refreshAfter) await refresh(); return true; }
    catch (cause) { setLocalError(message(cause)); return false; }
    finally { setBusy(false); }
  };

  const submitCampaign = campaignMethods.handleSubmit(async (formValues) => {
    const channelValue = String(formValues.channel || '');
    const data = {
      name: String(formValues.name || '').trim(),
      kind: String(formValues.kind || 'notification'),
      channel: channelValue || null,
      audience_segment: String(formValues.audience_segment || 'email_consented'),
      subject: String(formValues.subject || '').trim() || null,
      body: String(formValues.body || '').trim(),
      call_to_action: String(formValues.call_to_action || '').trim() || null,
      destination_url: String(formValues.destination_url || '').trim() || null,
      coupon_id: formValues.coupon_id ? Number(formValues.coupon_id) : null,
      featured_content: String(formValues.featured_content || '').split(',').map((id) => Number(id.trim())).filter(Number.isInteger).filter((id) => id > 0),
      landing_page: {
        headline: String(formValues.headline || '').trim(),
        description: String(formValues.description || '').trim(),
        hero_image: String(formValues.hero_image || '').trim() || null,
      },
      variant_b: String(formValues.variant_b_body || '').trim()
        ? {
          subject: String(formValues.variant_b_subject || '').trim(),
          body: String(formValues.variant_b_body).trim(),
          destination_url: String(formValues.variant_b_url || '').trim() || null,
        }
        : null,
      variant_b_percent: Number(formValues.variant_b_percent || 0),
    };
    setBusy(true); setLocalError(''); setNotice('');
    try {
      const campaign = selected
        ? await dispatch(updateMarketingCampaign({ id: selected.id, payload: data })).unwrap()
        : await dispatch(createMarketingCampaign(data)).unwrap();
      setSelected(null); campaignMethods.reset(defaultCampaignForm); setNotice(selected ? 'Draft updated.' : `Draft created (#${campaign.id}).`); await refresh();
    } catch (cause) { setLocalError(typeof cause === 'string' ? cause : message(cause)); }
    finally { setBusy(false); }
  });

  const submitBanner = bannerMethods.handleSubmit(async (formValues) => {
    const data = {
      ...formValues,
      type_id: watchedBannerType && watchedBannerType === bannerEdit?.type ? bannerEdit?.type_id || '' : '',
      poster_url: posterPreview || '',
      file_url: backgroundPreview || '',
    };
    data.status = data.status === 'true';
    for (const field of ['title', 'type_id', 'type_name', 'type_name_bn', 'poster_url', 'file_url', 'click_url', 'description', 'description_bn']) {
      data[field] = String(data[field] || '').trim() || null;
    }
    data.type = data.type || null;
    data.starts_at = data.starts_at || null;
    data.ends_at = data.ends_at || null;
    if (data.starts_at && data.ends_at && new Date(data.ends_at) <= new Date(data.starts_at)) {
      const validationMessage = 'The end time must be later than the start time.';
      setLocalError(validationMessage);
      toast.error(validationMessage);
      return;
    }
    const isEditing = Boolean(bannerEdit?.id);
    setBusy(true);
    setLocalError('');
    setNotice('');
    try {
      if (isEditing) await dispatch(updateMarketingBanner({ id: bannerEdit.id, payload: data })).unwrap();
      else await dispatch(createMarketingBanner(data)).unwrap();

      setBannerEdit(null);
      setBannerDialogOpen(false);
      setPosterPreview('');
      setBackgroundPreview('');
      bannerMethods.reset(defaultBannerForm);
      toast.success(isEditing ? 'Banner updated successfully.' : 'Banner created successfully.');
      void refresh();
    } catch (cause) {
      const saveError = message(cause);
      setLocalError(saveError);
      toast.error(saveError);
    } finally {
      setBusy(false);
    }
  });

  const startNewBanner = () => {
    setBannerEdit(null);
    bannerMethods.reset(defaultBannerForm);
    setPosterPreview('');
    setBackgroundPreview('');
    setLocalError('');
    setBannerDialogOpen(true);
  };

  const closeBannerDialog = () => {
    if (busy || uploadingArtwork) return;
    setBannerDialogOpen(false);
    setBannerEdit(null);
    bannerMethods.reset(defaultBannerForm);
    setPosterPreview('');
    setBackgroundPreview('');
    setLocalError('');
  };

  const uploadBannerImage = async (file, target) => {
    if (!file) return null;
    if (!['image/jpeg', 'image/png', 'image/webp'].includes(file.type) || file.size > 10 * 1024 * 1024) {
      setLocalError('Choose a JPG, PNG, or WebP image smaller than 10 MB.');
      return null;
    }

    setUploadingArtwork(target);
    setLocalError('');
    try {
      const uploaded = await dispatch(uploadMarketingBannerArtwork(file)).unwrap();
      setNotice('Cropped artwork uploaded. Save the banner to publish this image.');
      return uploaded.url;
    } catch (cause) {
      setLocalError(typeof cause === 'string' ? cause : message(cause));
      return null;
    } finally {
      setUploadingArtwork('');
    }
  };

  const editBanner = (banner) => {
    setBannerEdit(banner);
    bannerMethods.reset({
      title: banner?.title || '',
      banner_for: banner?.banner_for || 'home',
      type: banner?.type || '',
      type_name: banner?.type_name || '',
      type_name_bn: banner?.type_name_bn || '',
      click_url: banner?.click_url || '',
      description: banner?.description_en || banner?.description || '',
      description_bn: banner?.description_bn || '',
      starts_at: banner?.starts_at?.slice(0, 16) || '',
      ends_at: banner?.ends_at?.slice(0, 16) || '',
      status: banner ? String(isBannerEnabled(banner)) : 'true',
    });
    setBannerDialogOpen(true);
    setPosterPreview(banner.poster_url || '');
    setBackgroundPreview(banner.file_url || '');
    setLocalError('');
  };

  const confirmBannerDelete = async () => {
    if (!bannerDelete) return;
    const banner = bannerDelete;
    const saved = await perform(() => dispatch(deleteMarketingBanner(banner.id)).unwrap(), 'Banner deleted.');
    if (saved) {
      if (bannerEdit?.id === banner.id) closeBannerDialog();
      setBannerDelete(null);
    }
  };

  const bannerForm = (
    <Form methods={bannerMethods} onSubmit={submitBanner}>
      <Stack spacing={1.5}>
        <Box sx={{ p: 2, border: '1px solid', borderColor: 'divider', borderRadius: 2, bgcolor: 'background.neutral' }}>
          <Typography variant="subtitle2" sx={{ mb: 0.5 }}>Banner details</Typography>
          <Typography variant="caption" color="text.secondary">The internal name is only used to find this banner in the admin.</Typography>
          <Field.Text name="title" label="Internal banner name *" inputProps={{ maxLength: 120 }} sx={{ mt: 1.5 }} />
        </Box>
        <Grid container spacing={1.5}>
          <Grid item xs={12} sm={6}><Field.Select name="banner_for" label="Placement">{['home', 'movie', 'tv_show', 'livetv', 'video', 'promotional'].map((value) => <MenuItem key={value} value={value}>{value.replace('_', ' ')}</MenuItem>)}</Field.Select></Grid>
          <Grid item xs={12} sm={6}><Field.Select name="type" label="Content type"><MenuItem value="">Promotional / custom</MenuItem>{bannerContentTypes.filter((option) => option.value).map((option) => <MenuItem key={option.value} value={option.value}>{option.label}</MenuItem>)}{bannerEdit?.type && !bannerContentTypes.some((option) => option.value === bannerEdit.type) && <MenuItem value={bannerEdit.type}>{bannerEdit.type}</MenuItem>}</Field.Select></Grid>
        </Grid>
        <Box sx={{ p: 2, border: '1px solid', borderColor: 'divider', borderRadius: 2 }}>
          <Typography variant="subtitle2" sx={{ mb: 0.5 }}>Website content</Typography>
          <Typography variant="caption" color="text.secondary">Set the title visitors see. Existing catalog links remain attached when editing; use the click destination below for promotional banners.</Typography>
          <Grid container spacing={1.5} sx={{ mt: 0.25 }}>
            <Grid item xs={12}><Field.Text name="type_name" label="Display title · English" inputProps={{ maxLength: 191 }} /></Grid>
            <Grid item xs={12}><Field.Text name="type_name_bn" label="Display title · Bangla" inputProps={{ maxLength: 191 }} /></Grid>
          </Grid>
        </Box>
        <Box sx={{ p: 2, border: '1px solid', borderColor: 'divider', borderRadius: 2 }}>
          <Typography variant="subtitle2" sx={{ mb: 0.5 }}>Homepage hero artwork</Typography>
          <Typography variant="caption" color="text.secondary" sx={{ display: 'block', mb: 1.5 }}>This is the wide image displayed behind the banner title on the website. One image is enough.</Typography>
          <BannerArtworkField kind="background" value={backgroundPreview} onChange={setBackgroundPreview} onUpload={uploadBannerImage} onError={(cause) => setLocalError(cause.message)} disabled={Boolean(uploadingArtwork) || busy} />
        </Box>
        <Accordion key={bannerEdit?.id || 'new'} disableGutters variant="outlined" defaultExpanded={Boolean(bannerEdit?.poster_url)} sx={{ borderRadius: '12px !important', '&:before': { display: 'none' } }}>
          <AccordionSummary expandIcon={<Box component="span" aria-hidden="true" sx={{ fontSize: 22, lineHeight: 1 }}>⌄</Box>}><Box><Typography variant="subtitle2">Optional poster artwork</Typography><Typography variant="caption" color="text.secondary">The homepage hero uses the wide image above. Add this portrait image only when another banner surface needs a poster; it is optional.</Typography></Box></AccordionSummary>
          <AccordionDetails><BannerArtworkField kind="poster" value={posterPreview} onChange={setPosterPreview} onUpload={uploadBannerImage} onError={(cause) => setLocalError(cause.message)} disabled={Boolean(uploadingArtwork) || busy} /></AccordionDetails>
        </Accordion>
        <Field.Text name="click_url" label="Click destination (https://... or /path)" helperText="Leave blank to use the linked content destination." />
        <Grid container spacing={1.5}>
          <Grid item xs={12} md={6}><Field.Text name="description" label="Description (English)" multiline minRows={3} inputProps={{ maxLength: 5000 }} /></Grid>
          <Grid item xs={12} md={6}><Field.Text name="description_bn" label="Description (Bangla)" multiline minRows={3} inputProps={{ maxLength: 5000 }} /></Grid>
        </Grid>
        <Typography variant="subtitle2" sx={{ pt: 0.5 }}>Publish window</Typography>
        <Grid container spacing={1.5}>
          <Grid item xs={12} sm={6}><Field.DateTimePicker name="starts_at" label="Starts at" valueFormat="YYYY-MM-DDTHH:mm" slotProps={{ textField: { helperText: 'Blank means available immediately.' } }} /></Grid>
          <Grid item xs={12} sm={6}><Field.DateTimePicker name="ends_at" label="Ends at" valueFormat="YYYY-MM-DDTHH:mm" slotProps={{ textField: { helperText: 'Optional end time.' } }} /></Grid>
        </Grid>
        <Field.Select name="status" label="Publication status"><MenuItem value="true">Enabled</MenuItem><MenuItem value="false">Disabled</MenuItem></Field.Select>
        <Stack direction="row" spacing={1} justifyContent="flex-end">
          <Button type="button" onClick={closeBannerDialog} disabled={busy || Boolean(uploadingArtwork)}>Cancel</Button>
          <Button type="submit" variant="contained" disabled={busy || Boolean(uploadingArtwork)}>{uploadingArtwork ? 'Uploading artwork…' : busy ? 'Saving…' : bannerEdit ? 'Save changes' : 'Create banner'}</Button>
        </Stack>
      </Stack>
    </Form>
  );

  const buildHomepagePayload = () => {
    const values = homepageMethods.getValues();
    const sections = values.sections || homepage.sections;
    const premiumCard = values.premium_card || homepage.premium_card;
    return {
      sections: sections.map((section) => (CURATED_HOMEPAGE_SECTIONS[section.key]
        ? { ...section, content_ids: homepageSelectionModes[section.key] === 'curated' ? (homepageSelections[section.key] || []).map((item) => item.id) : null }
        : { ...section, content_ids: null })),
      premium_card: premiumCard,
      latest_movies: homepage.latest_movies || [],
    };
  };

  const saveHomepage = homepageMethods.handleSubmit(() => {
    const payload = buildHomepagePayload();
    void perform(async () => {
      await dispatch(updateMarketingHomepage(payload)).unwrap();
      const revisions = await dispatch(fetchMarketingHomepageRevisions()).unwrap();
      setHomepageRevisions(revisions?.data || []);
    }, 'Homepage layout published. Changes will appear on the customer website shortly.');
  });

  const saveHomepageDraft = () => {
    const payload = buildHomepagePayload();
    void perform(async () => {
      await dispatch(saveMarketingHomepageDraft(payload)).unwrap();
      const revisions = await dispatch(fetchMarketingHomepageRevisions()).unwrap();
      setHomepageRevisions(revisions?.data || []);
    }, 'Homepage draft saved without publishing.', false);
  };

  const previewHomepageDraft = () => {
    const payload = buildHomepagePayload();
    void perform(async () => {
      const preview = await dispatch(previewMarketingHomepageDraft(payload)).unwrap();
      setHomepageDraftPreview(preview || payload);
    }, 'Draft preview generated.');
  };

  const confirmScheduleHomepage = homepageScheduleMethods.handleSubmit((data) => {
    if (!data.scheduled_at) return;
    const payload = {
      ...buildHomepagePayload(),
      scheduled_at: new Date(data.scheduled_at).toISOString(),
    };
    void perform(async () => {
      await dispatch(scheduleMarketingHomepage(payload)).unwrap();
      const revisions = await dispatch(fetchMarketingHomepageRevisions()).unwrap();
      setHomepageRevisions(revisions?.data || []);
      setHomepageScheduleOpen(false);
      homepageScheduleMethods.reset({ scheduled_at: '' });
    }, 'Homepage publication scheduled.');
  });

  const rollbackHomepage = (revision) => {
    if (!window.confirm(`Restore homepage layout from ${new Date(revision.created_at).toLocaleString()}? The current published layout will also be saved for rollback.`)) return;
    void perform(async () => {
      await dispatch(rollbackMarketingHomepageRevision(revision.id)).unwrap();
      const revisions = await dispatch(fetchMarketingHomepageRevisions()).unwrap();
      setHomepageRevisions(revisions?.data || []);
    }, 'Homepage layout restored.');
  };

  const moveSection = (index, direction) => {
    const currentSections = homepageMethods.getValues('sections') || [];
    const sections = [...currentSections];
    const target = index + direction;
    if (target < 0 || target >= sections.length) return;
    [sections[index], sections[target]] = [sections[target], sections[index]];
    homepageMethods.setValue('sections', sections);
  };

  const scheduleCampaign = (campaign) => {
    setScheduleTarget(campaign);
    scheduleCampaignMethods.reset({
      scheduled_at: campaign.scheduled_at ? new Date(campaign.scheduled_at).toISOString().slice(0, 16) : '',
      expires_at: campaign.expires_at ? new Date(campaign.expires_at).toISOString().slice(0, 16) : '',
    });
  };

  const rejectCampaign = (campaign) => {
    setRejectTarget(campaign);
    rejectMethods.reset({ note: '' });
  };

  const confirmScheduleCampaign = scheduleCampaignMethods.handleSubmit(async (data) => {
    if (!scheduleTarget || !data.scheduled_at) return;
    const target = scheduleTarget;
    const scheduledAtIso = new Date(`${data.scheduled_at}:00Z`).toISOString();
    const expiresAtIso = data.expires_at ? new Date(`${data.expires_at}:00Z`).toISOString() : null;
    setScheduleTarget(null);
    await perform(
      () => dispatch(scheduleMarketingCampaign({ id: target.id, payload: { scheduled_at: scheduledAtIso, expires_at: expiresAtIso } })).unwrap(),
      'Campaign scheduled.'
    );
  });

  const confirmRejectCampaign = rejectMethods.handleSubmit(async (data) => {
    if (!rejectTarget || !data.note.trim()) return;
    const target = rejectTarget;
    const review_note = data.note.trim();
    setRejectTarget(null);
    rejectMethods.reset({ note: '' });
    await perform(() => dispatch(rejectMarketingCampaign({ id: target.id, payload: { review_note } })).unwrap(), 'Campaign returned for revision.');
  });

  if (!canManage) return <DashboardContent><Alert severity="error">You do not have permission to access marketing operations.</Alert></DashboardContent>;

  return (
    <DashboardContent>
      <RbacPageHeader title="Marketing operations" description="Manage homepage banners, approved campaigns, consent-based notifications, and campaign performance." />
      <Stack spacing={2}>
        <SectionAnalyticsSummary domain="marketing" defaultOpen={false} />
        {error && <Alert severity="error">{error}</Alert>}{notice && <Alert severity="success">{notice}</Alert>}
        <Grid container spacing={2}>
          <Grid item xs={6} md={2}><Metric label="Campaigns" value={dashboard?.campaigns} /></Grid>
          <Grid item xs={6} md={2}><Metric label="Scheduled" value={dashboard?.scheduled} /></Grid>
          <Grid item xs={6} md={2}><Metric label="Published" value={dashboard?.active} /></Grid>
          <Grid item xs={6} md={2}><Metric label="Home banners" value={dashboard?.banners} /></Grid>
          <Grid item xs={6} md={2}><Metric label="Email consent" value={dashboard?.email_consents} /></Grid>
          <Grid item xs={6} md={2}><Metric label="Push consent" value={dashboard?.push_consents} /></Grid>
        </Grid>
        <Card>
          <Tabs
            value={tab}
            onChange={handleTabChange}
            variant="standard"
            sx={{
              '& .MuiTabs-scroller': { overflowX: 'auto !important' },
              '& .MuiTabs-flexContainer': { width: 'max-content' },
              '& .MuiTab-root': { flexShrink: 0 },
            }}
          >
            <Tab value="calendar" label="Campaign calendar" />
            <Tab value="builder" label="Campaign builder" />
            <Tab value="segments" label="Audience segments" />
            {canManageBanners && <Tab value="banners" label="Homepage banners" />}
            {canManageBanners && <Tab value="layout" label="Homepage layout" />}
          </Tabs>
        </Card>

        {tab === 'calendar' && <Card><CardContent><Typography variant="h6" sx={{ mb: 2 }}>Campaign calendar and approvals</Typography>
          {campaigns.length === 0 ? <Typography color="text.secondary">No campaigns have been created.</Typography> : <Table size="small"><TableHead><TableRow><TableCell>Name</TableCell><TableCell>Type / channel</TableCell><TableCell>Segment</TableCell><TableCell>Status</TableCell><TableCell>Schedule</TableCell><TableCell>Delivery</TableCell><TableCell align="right">Actions</TableCell></TableRow></TableHead><TableBody>{campaigns.map((campaign) => <TableRow key={campaign.id}><TableCell>{campaign.name}</TableCell><TableCell>{campaign.kind}{campaign.channel ? ` · ${campaign.channel}` : ''}</TableCell><TableCell>{campaign.audience_segment}</TableCell><TableCell>{campaign.status}</TableCell><TableCell>{campaign.scheduled_at ? new Date(campaign.scheduled_at).toLocaleString() : '—'}{campaign.expires_at ? ` – ${new Date(campaign.expires_at).toLocaleString()}` : ''}</TableCell><TableCell>{campaign.sent_count ?? 0} / {campaign.recipients_count ?? 0} sent · {campaign.failed_count ?? 0} failed</TableCell><TableCell align="right"><RowActionsMenu><Stack direction="row" justifyContent="flex-end" spacing={0.5}>{['draft', 'rejected'].includes(campaign.status) && <ActionButton action="edit" disabled={busy} onClick={() => { setSelected(campaign); campaignMethods.reset({ name: campaign.name || '', kind: campaign.kind || 'notification', channel: campaign.channel || 'email', audience_segment: campaign.audience_segment || 'email_consented', subject: campaign.subject || '', body: campaign.body || '', call_to_action: campaign.call_to_action || '', destination_url: campaign.destination_url || '', coupon_id: campaign.coupon_id || '', featured_content: campaign.featured_content?.join(', ') || '', headline: campaign.landing_page?.headline || '', description: campaign.landing_page?.description || '', hero_image: campaign.landing_page?.hero_image || '', variant_b_percent: campaign.variant_b_percent || 0, variant_b_subject: campaign.variant_b?.subject || '', variant_b_body: campaign.variant_b?.body || '', variant_b_url: campaign.variant_b?.destination_url || '' }); setTab('builder'); }}>Edit</ActionButton>}{campaign.status === 'draft' && <ActionButton action="submit" disabled={busy} onClick={() => perform(() => dispatch(submitMarketingCampaign(campaign.id)).unwrap(), 'Submitted for independent approval.')}>Submit</ActionButton>}{canApprove && campaign.status === 'pending_approval' && <><ActionButton action="reject" disabled={busy} onClick={() => rejectCampaign(campaign)}>Reject</ActionButton><ActionButton action="approve" disabled={busy} onClick={() => perform(() => dispatch(approveMarketingCampaign(campaign.id)).unwrap(), 'Campaign approved.')}>Approve</ActionButton></>}{campaign.status === 'approved' && <ActionButton action="schedule" disabled={busy} onClick={() => scheduleCampaign(campaign)}>Schedule</ActionButton>}{['scheduled', 'published'].includes(campaign.status) && <ActionButton action="disable" disabled={busy} onClick={() => perform(() => dispatch(pauseMarketingCampaign(campaign.id)).unwrap(), 'Campaign deactivated.')}>Deactivate</ActionButton>}{campaign.published_at && <ActionButton action="analytics" onClick={async () => { try { setAnalytics(await dispatch(fetchMarketingCampaignAnalytics(campaign.id)).unwrap()); setDrawerEntity({ id: campaign.id, title: campaign.name }); } catch (cause) { setLocalError(typeof cause === 'string' ? cause : message(cause)); } }}>Analytics</ActionButton>}</Stack></RowActionsMenu></TableCell></TableRow>)}</TableBody></Table>}
          {analytics && <Stack sx={{ mt: 2 }} spacing={1}><Typography variant="subtitle1">Performance — {analytics.campaign.name}</Typography>{analytics.performance.map((row) => <Typography key={`${row.channel}-${row.variant}-${row.status}`} variant="body2">{row.channel} · variant {row.variant} · {row.status}: {row.count}, opens {row.opens}, clicks {row.clicks}</Typography>)}</Stack>}
        </CardContent></Card>}

        {tab === 'builder' && <Card><CardContent><Typography variant="h6" sx={{ mb: 2 }}>{selected ? `Edit draft: ${selected.name}` : 'Campaign builder and notification composer'}</Typography>
          <Form methods={campaignMethods} onSubmit={submitCampaign}><Stack spacing={2}>
            <Grid container spacing={2}><Grid item xs={12} md={6}><Field.Text name="name" label="Campaign name *" /></Grid><Grid item xs={12} md={3}><Field.Select name="kind" label="Campaign type">{['campaign', 'promotion', 'landing_page', 'featured_collection', 'notification'].map((value) => <MenuItem key={value} value={value}>{value.replaceAll('_', ' ')}</MenuItem>)}</Field.Select></Grid><Grid item xs={12} md={3}><Field.Select name="channel" label="Channel" onChange={(event) => { const nextChannel = event.target.value; campaignMethods.setValue('channel', nextChannel); const currentAudience = campaignMethods.getValues('audience_segment'); if (currentAudience === 'email_consented' || currentAudience === 'push_consented') { campaignMethods.setValue('audience_segment', `${nextChannel}_consented`); } }}>{['email', 'push'].map((value) => <MenuItem key={value} value={value}>{value}</MenuItem>)}</Field.Select></Grid></Grid>
            <Grid container spacing={2}><Grid item xs={12} md={4}><Field.Select name="audience_segment" label="Consent-based audience">{['all_consented', 'subscribers', 'registered', 'email_consented', 'push_consented'].map((value) => <MenuItem key={value} value={value}>{value.replaceAll('_', ' ')}</MenuItem>)}</Field.Select></Grid><Grid item xs={12} md={8}><Field.Text name="subject" label="Email / push subject" /></Grid></Grid>
            <Field.Text name="body" label="Message / campaign description *" multiline minRows={4} />
            <Grid container spacing={2}><Grid item xs={12} md={4}><Field.Text name="call_to_action" label="Call to action" /></Grid><Grid item xs={12} md={8}><Field.Text name="destination_url" label="Destination URL" /></Grid></Grid>
            <Grid container spacing={2}><Grid item xs={12} md={3}><Field.Text name="coupon_id" label="Linked coupon ID (promotion)" type="number" /></Grid><Grid item xs={12} md={9}><Field.Text name="featured_content" label="Featured content IDs (comma separated)" /></Grid></Grid>
            <Typography variant="subtitle2">Promotional landing page</Typography><Grid container spacing={2}><Grid item xs={12} md={4}><Field.Text name="headline" label="Headline" /></Grid><Grid item xs={12} md={4}><Field.Text name="description" label="Description" /></Grid><Grid item xs={12} md={4}><Field.Text name="hero_image" label="Hero image URL" /></Grid></Grid>
            <Typography variant="subtitle2">A/B variant (optional)</Typography><Grid container spacing={2}><Grid item xs={12} md={3}><Field.Text name="variant_b_percent" label="Variant B traffic % (max 50)" type="number" inputProps={{ min: 0, max: 50 }} /></Grid><Grid item xs={12} md={3}><Field.Text name="variant_b_subject" label="B subject" /></Grid><Grid item xs={12} md={3}><Field.Text name="variant_b_body" label="B body" /></Grid><Grid item xs={12} md={3}><Field.Text name="variant_b_url" label="B destination URL" /></Grid></Grid>
            <Stack direction="row" spacing={1}><Button type="submit" variant="contained" disabled={busy}>{busy ? 'Saving…' : selected ? 'Update draft' : 'Save draft'}</Button>{selected && <Button onClick={() => { setSelected(null); campaignMethods.reset(defaultCampaignForm); }}>Cancel edit</Button>}</Stack>
          </Stack></Form>
        </CardContent></Card>}

        {tab === 'segments' && <Card><CardContent><Typography variant="h6" sx={{ mb: 2 }}>Audience segments</Typography><Alert severity="info" sx={{ mb: 2 }}>Only aggregate counts are shown. Campaign dispatch selects active users who explicitly consented to the selected channel; verified email is required for email delivery.</Alert><Table size="small"><TableHead><TableRow><TableCell>Segment</TableCell><TableCell>Email eligible</TableCell><TableCell>Push eligible</TableCell></TableRow></TableHead><TableBody>{['all_consented', 'subscribers', 'registered'].map((key) => <TableRow key={key}><TableCell>{key.replaceAll('_', ' ')}</TableCell><TableCell>{segments?.[key]?.email ?? segments?.[key] ?? 0}</TableCell><TableCell>{segments?.[key]?.push ?? 0}</TableCell></TableRow>)}</TableBody></Table></CardContent></Card>}

        {tab === 'banners' && canManageBanners && <Grid container spacing={2} alignItems="flex-start">
          <Grid item xs={12}>
            <Card>
              <CardContent>
                <Stack direction={{ xs: 'column', sm: 'row' }} alignItems={{ sm: 'center' }} justifyContent="space-between" spacing={1.5} sx={{ mb: 2 }}>
                  <Box><Typography variant="h6">Homepage banners</Typography><Typography variant="body2" color="text.secondary">Manage the artwork and schedule shown across the customer website.</Typography></Box>
                  <Button variant="contained" onClick={startNewBanner}>Create banner</Button>
                </Stack>
                <Stack direction="row" spacing={1} useFlexGap flexWrap="wrap" sx={{ mb: 2 }}>
                  <Chip size="small" variant="outlined" label={`${banners.length} total`} />
                  <Chip size="small" color="success" variant="outlined" label={`${banners.filter(isBannerEnabled).length} active`} />
                  <Chip size="small" variant="outlined" label={`${banners.filter((banner) => !isBannerEnabled(banner)).length} inactive`} />
                  {(bannerSearch || bannerPlacement !== 'all' || bannerStatus !== 'all') && <Button size="small" onClick={() => { setBannerSearch(''); setBannerPlacement('all'); setBannerStatus('all'); bannerFilterMethods.reset({ search: '', placement: 'all', status: 'all' }); }}>Clear filters</Button>}
                </Stack>
                <Form methods={bannerFilterMethods}>
                  <Grid container spacing={1.5} sx={{ mb: 2 }}>
                    <Grid item xs={12} md={6}><Field.Text name="search" size="small" label="Search banners" placeholder="Title or linked content" onChange={(event) => { bannerFilterMethods.setValue('search', event.target.value); setBannerSearch(event.target.value); }} /></Grid>
                    <Grid item xs={6} md={3}><Field.Select name="placement" size="small" label="Placement" onChange={(event) => { bannerFilterMethods.setValue('placement', event.target.value); setBannerPlacement(event.target.value); }}><MenuItem value="all">All placements</MenuItem>{['home', 'movie', 'tv_show', 'livetv', 'video', 'promotional'].map((value) => <MenuItem key={value} value={value}>{value.replace('_', ' ')}</MenuItem>)}</Field.Select></Grid>
                    <Grid item xs={6} md={3}><Field.Select name="status" size="small" label="Status" onChange={(event) => { bannerFilterMethods.setValue('status', event.target.value); setBannerStatus(event.target.value); }}><MenuItem value="all">All statuses</MenuItem><MenuItem value="active">Active</MenuItem><MenuItem value="inactive">Inactive</MenuItem></Field.Select></Grid>
                  </Grid>
                </Form>
                {banners.length === 0 ? <Alert severity="info">No banners yet. Create one to configure homepage or placement-specific artwork.</Alert> : <TableContainer sx={{ overflowX: 'auto' }}><Table size="small" sx={{ minWidth: 720 }}><TableHead><TableRow><TableCell sx={{ width: '40%' }}>Banner</TableCell><TableCell sx={{ width: '14%' }}>Placement</TableCell><TableCell sx={{ width: '12%' }}>Status</TableCell><TableCell sx={{ width: '26%' }}>Schedule</TableCell><TableCell align="right" sx={{ width: 90 }}>Action</TableCell></TableRow></TableHead><TableBody>
                  {filteredBanners.map((banner) => <TableRow key={banner.id} hover selected={bannerEdit?.id === banner.id}>
                    <TableCell sx={{ minWidth: 190 }}><Stack direction="row" spacing={1.25} alignItems="center"><Box sx={{ width: 64, height: 42, flexShrink: 0, borderRadius: 1, bgcolor: 'action.hover', backgroundImage: `linear-gradient(0deg, rgba(0,0,0,.5), transparent), url("${banner.file_url || banner.poster_url || ''}")`, backgroundSize: 'cover', backgroundPosition: 'center' }} /><Box sx={{ minWidth: 0 }}><Typography variant="body2" fontWeight={600} noWrap>{banner.title}</Typography><Typography variant="caption" color="text.secondary" noWrap>{banner.type_name || 'Custom promotion'}</Typography></Box></Stack></TableCell>
                    <TableCell>{(banner.banner_for || '—').replace('_', ' ')}</TableCell><TableCell><StatusChip status={isBannerEnabled(banner) ? 'active' : 'inactive'} /></TableCell>
                    <TableCell><Stack spacing={0.25}><Typography variant="caption" color="text.primary">{banner.starts_at ? new Date(banner.starts_at).toLocaleString() : 'Starts immediately'}</Typography><Typography variant="caption" color="text.secondary">{banner.ends_at ? `Ends ${new Date(banner.ends_at).toLocaleString()}` : 'No end date'}</Typography></Stack></TableCell>
                    <TableCell align="right"><RowActionsMenu><Stack direction="row" spacing={0.5} justifyContent="flex-end"><ActionButton action="edit" onClick={() => editBanner(banner)}>Edit</ActionButton><ActionButton action="delete" onClick={() => setBannerDelete(banner)}>Delete</ActionButton></Stack></RowActionsMenu></TableCell>
                  </TableRow>)}
                  {filteredBanners.length === 0 && <TableRow><TableCell colSpan={5} align="center" sx={{ py: 5, color: 'text.secondary' }}>No banners match these filters.</TableCell></TableRow>}
                </TableBody></Table></TableContainer>}
              </CardContent>
            </Card>
          </Grid>
        </Grid>}
        <Dialog open={bannerDialogOpen} onClose={closeBannerDialog} fullWidth maxWidth="md" aria-labelledby="banner-dialog-title">
          <DialogTitle id="banner-dialog-title">{bannerEdit ? 'Edit homepage banner' : 'Create homepage banner'}</DialogTitle>
          <DialogContent dividers>{error && <Alert severity="error" sx={{ mb: 2 }}>{error}</Alert>}{bannerForm}</DialogContent>
        </Dialog>
        <Dialog open={Boolean(bannerDelete)} onClose={() => !busy && setBannerDelete(null)} maxWidth="xs" fullWidth aria-labelledby="delete-banner-title">
          <DialogTitle id="delete-banner-title">Delete banner?</DialogTitle>
          <DialogContent><Typography>“{bannerDelete?.title}” will be removed from the banner list and customer website. The banner record is retained for recovery.</Typography></DialogContent>
          <DialogActions><Button onClick={() => setBannerDelete(null)} disabled={busy}>Cancel</Button><Button color="error" variant="contained" onClick={confirmBannerDelete} disabled={busy}>{busy ? 'Deleting…' : 'Delete banner'}</Button></DialogActions>
        </Dialog>
        {tab === 'layout' && canManageBanners && <Stack spacing={2}>
          <Card><CardContent><Typography variant="h6">Saved homepage versions</Typography><Typography color="text.secondary" variant="body2" sx={{ mb: 1.5 }}>Each publish saves the previous layout. Restoring a version is audited and preserves the current layout for another rollback.</Typography>
            <Table size="small"><TableHead><TableRow><TableCell>Saved at</TableCell><TableCell>Change</TableCell><TableCell>Editor</TableCell><TableCell align="right">Action</TableCell></TableRow></TableHead><TableBody>
              {homepageRevisions.map((revision) => <TableRow key={revision.id}><TableCell>{new Date(revision.created_at).toLocaleString()}</TableCell><TableCell><Chip size="small" label={revision.change_type.replaceAll('_', ' ')} /></TableCell><TableCell>{[revision.first_name, revision.last_name].filter(Boolean).join(' ') || 'System'}</TableCell><TableCell align="right"><RowActionsMenu><ActionButton action="restore" disabled={busy} onClick={() => rollbackHomepage(revision)}>Restore</ActionButton></RowActionsMenu></TableCell></TableRow>)}
              {homepageRevisions.length === 0 && <TableRow><TableCell colSpan={4} align="center">No earlier published versions yet.</TableCell></TableRow>}
            </TableBody></Table>
          </CardContent></Card>
          <Card><CardContent><Typography variant="h6">Homepage sections</Typography><Typography color="text.secondary" variant="body2" sx={{ mb: 2 }}>Choose which catalog rows appear and set their order and bilingual headings.</Typography>
            <Form methods={homepageMethods} onSubmit={saveHomepage}><Stack spacing={1.5}>{(watchedHomepage.sections || []).map((section, index) => <Card variant="outlined" key={section.key}><CardContent><Grid container spacing={1.5} alignItems="center">
              <Grid item xs={12} md={2}><Typography fontWeight={600}>{section.key}</Typography><Stack direction="row"><Button type="button" size="small" disabled={index === 0} onClick={() => moveSection(index, -1)}>Move up</Button><Button type="button" size="small" disabled={index === (watchedHomepage.sections || []).length - 1} onClick={() => moveSection(index, 1)}>Move down</Button></Stack></Grid>
              <Grid item xs={12} md={4}><Field.Text name={`sections.${index}.title`} size="small" label="Heading (English)" /></Grid>
              <Grid item xs={12} md={4}><Field.Text name={`sections.${index}.title_bn`} size="small" label="Heading (Bangla)" /></Grid>
              <Grid item xs={12} md={2}><Field.Switch name={`sections.${index}.enabled`} label="Visible" /></Grid>
              <Grid item xs={12} md={6}><Field.MultiSelect name={`sections.${index}.target_languages`} label="Visitor languages" size="small" fullWidth checkbox placeholder="All languages" options={[{ value: 'en', label: 'English' }, { value: 'bn', label: 'Bangla' }]} /><Typography variant="caption" color="text.secondary">Empty selection shows this row in every language.</Typography></Grid>
            </Grid></CardContent></Card>)}
            <Typography variant="h6" sx={{ mt: 2 }}>Premium promotion card</Typography><Grid container spacing={2}>
              <Grid item xs={12} md={4}><Field.Text name="premium_card.title" label="Title" /></Grid>
              <Grid item xs={12} md={8}><Field.Text name="premium_card.description" label="Description" /></Grid>
              <Grid item xs={12} md={4}><Field.Text name="premium_card.image_url" label="Artwork URL" /></Grid>
              <Grid item xs={12} md={3}><Field.Text name="premium_card.cta" label="Button label" /></Grid>
              <Grid item xs={12} md={3}><Field.Text name="premium_card.url" label="Destination" /></Grid>
              <Grid item xs={12} md={2}><Field.Switch name="premium_card.enabled" label="Visible" /></Grid>
            </Grid>
            <Typography variant="h6" sx={{ mt: 2 }}>Curated row content</Typography>
            <Typography variant="body2" color="text.secondary">Choose automatic content or curate released titles, live channels, and Pay-Per-View items. An empty curated selection hides that row&apos;s items.</Typography>
            <Field.Select name="content_editing_section" label="Homepage row" onChange={(event) => { homepageMethods.setValue('content_editing_section', event.target.value); setContentEditingSection(event.target.value); setCatalogSearch(''); homepageMethods.setValue('catalog_search', ''); }}>
              {Object.entries(CURATED_HOMEPAGE_SECTIONS).map(([key, section]) => <MenuItem key={key} value={key}>{section.label}</MenuItem>)}
            </Field.Select>
            <Field.Select name={`selection_modes.${contentEditingSection}`} label="Content selection" onChange={(event) => { homepageMethods.setValue(`selection_modes.${contentEditingSection}`, event.target.value); setHomepageSelectionModes((current) => ({ ...current, [contentEditingSection]: event.target.value })); }}>
              <MenuItem value="automatic">Automatic catalog selection</MenuItem>
              <MenuItem value="curated">Curated selection</MenuItem>
            </Field.Select>
            {homepageSelectionModes[contentEditingSection] === 'curated' ? <>
            <Field.Text name="catalog_search" label={`Search ${currentContentSection?.contentType === 'tvshow' ? 'series' : currentContentSection?.contentType === 'live_tv' ? 'channels' : currentContentSection?.contentType === 'pay_per_view' ? 'Pay-Per-View content' : 'movies'}`} onChange={(event) => { homepageMethods.setValue('catalog_search', event.target.value); setCatalogSearch(event.target.value); }} />
            <Grid container spacing={2}>
              <Grid item xs={12} md={6}><Typography variant="subtitle2" sx={{ mb: 1 }}>Search results</Typography><Stack spacing={1}>{catalogItems.filter((item) => !currentContentSelection.some((selectedItem) => String(selectedItem.id) === String(item.id))).map((item) => <Card variant="outlined" key={`${item.type || currentContentSection?.contentType}-${item.id}`}><CardContent sx={{ display: 'flex', alignItems: 'center', justifyContent: 'space-between', gap: 2, py: '10px !important' }}><Box sx={{ minWidth: 0 }}><Typography variant="body2">{item.name}{item.name_bn ? ` · ${item.name_bn}` : ''}</Typography>{currentContentSection?.contentType === 'pay_per_view' && <Typography variant="caption" color="text.secondary">{item.type || 'Pay-Per-View'}</Typography>}</Box><Button type="button" size="small" disabled={currentContentSelection.length >= 30} onClick={() => updateCurrentContentSelection((current) => [...current, item])}>Add</Button></CardContent></Card>)}{catalogItems.length === 0 && <Typography variant="body2" color="text.secondary">No matching {currentContentSection?.contentType === 'tvshow' ? 'series' : currentContentSection?.contentType === 'live_tv' ? 'channels' : currentContentSection?.contentType === 'pay_per_view' ? 'active Pay-Per-View content' : 'movies'}.</Typography>}</Stack></Grid>
              <Grid item xs={12} md={6}><Typography variant="subtitle2" sx={{ mb: 1 }}>Selected {currentContentSection?.label} titles ({currentContentSelection.length}/30)</Typography><Stack spacing={1}>{currentContentSelection.map((item, index) => <Card variant="outlined" key={item.id}><CardContent sx={{ display: 'flex', alignItems: 'center', justifyContent: 'space-between', gap: 1, py: '8px !important' }}><Typography variant="body2" sx={{ minWidth: 0, overflow: 'hidden', textOverflow: 'ellipsis' }}>{index + 1}. {item.name}{item.name_bn ? ` · ${item.name_bn}` : ''}</Typography><Stack direction="row" flexShrink={0}><Button type="button" size="small" disabled={index === 0} onClick={() => updateCurrentContentSelection((current) => { const next = [...current]; [next[index - 1], next[index]] = [next[index], next[index - 1]]; return next; })}>↑</Button><Button type="button" size="small" disabled={index === currentContentSelection.length - 1} onClick={() => updateCurrentContentSelection((current) => { const next = [...current]; [next[index + 1], next[index]] = [next[index], next[index + 1]]; return next; })}>↓</Button><Button type="button" size="small" color="error" onClick={() => updateCurrentContentSelection((current) => current.filter((selectedItem) => String(selectedItem.id) !== String(item.id)))}>Remove</Button></Stack></CardContent></Card>)}{currentContentSelection.length === 0 && <Typography variant="body2" color="text.secondary">No titles selected for this row.</Typography>}</Stack></Grid>
            </Grid>
            </> : <Alert severity="info">This row will use its automatic catalog selection. Choose “Curated selection” to control the titles and their order.</Alert>}
            <Typography variant="h6" sx={{ mt: 2 }}>Visitor preview</Typography><Card variant="outlined"><CardContent><Grid container spacing={2}>{[['en', 'English'], ['bn', 'Bangla']].map(([locale, label]) => <Grid item xs={12} md={6} key={locale}><Typography variant="subtitle2">{label} rows</Typography><Stack direction="row" spacing={1} useFlexGap flexWrap="wrap" sx={{ mt: 1 }}>{(watchedHomepage.sections || []).filter((section) => section.enabled && (!(section.target_languages || []).length || section.target_languages.includes(locale))).map((section) => <Chip key={section.key} color="primary" variant="outlined" label={locale === 'bn' ? section.title_bn || section.title || section.key : section.title || section.key} />)}{(watchedHomepage.sections || []).filter((section) => section.enabled && (!(section.target_languages || []).length || section.target_languages.includes(locale))).length === 0 && <Typography variant="body2" color="text.secondary">No rows target this language.</Typography>}</Stack></Grid>)}</Grid><Typography variant="subtitle2" sx={{ mt: 2 }}>{watchedHomepage.premium_card?.title} · {watchedHomepage.premium_card?.cta} → {watchedHomepage.premium_card?.url}</Typography><Typography variant="body2" color="text.secondary">{watchedHomepage.premium_card?.description}</Typography><Typography variant="caption" color="text.secondary">Preview reflects the current editor values; save or publish to update the visitor site.</Typography></CardContent></Card>
            <Stack direction="row" spacing={1.5} flexWrap="wrap" useFlexGap sx={{ mt: 2 }}>
              <Button type="button" variant="outlined" disabled={busy} onClick={saveHomepageDraft}>Save draft</Button>
              <Button type="button" variant="outlined" disabled={busy} onClick={previewHomepageDraft}>Preview draft</Button>
              <Button type="button" variant="outlined" color="warning" disabled={busy} onClick={() => { homepageScheduleMethods.reset({ scheduled_at: '' }); setHomepageScheduleOpen(true); }}>Schedule publication</Button>
              <Button type="submit" variant="contained" disabled={busy}>Publish now</Button>
            </Stack></Stack></Form>
          </CardContent></Card>
        </Stack>}
      </Stack>

      <Dialog open={homepageScheduleOpen} onClose={() => !busy && setHomepageScheduleOpen(false)} fullWidth maxWidth="xs">
        <Form methods={homepageScheduleMethods} onSubmit={confirmScheduleHomepage}>
          <DialogTitle>Schedule homepage publication</DialogTitle>
          <DialogContent>
            <Stack spacing={2} sx={{ pt: 1 }}>
              <Typography variant="body2" color="text.secondary">Choose the date and time when this homepage layout should be published.</Typography>
              <Field.DateTimePicker
                name="scheduled_at"
                label="Publish at *"
                valueFormat="YYYY-MM-DDTHH:mm"
              />
            </Stack>
          </DialogContent>
          <DialogActions>
            <Button onClick={() => setHomepageScheduleOpen(false)} disabled={busy}>Cancel</Button>
            <Button type="submit" variant="contained" disabled={busy || !watchedHomepageScheduleAt}>Schedule</Button>
          </DialogActions>
        </Form>
      </Dialog>

      <Dialog open={Boolean(homepageDraftPreview)} onClose={() => setHomepageDraftPreview(null)} fullWidth maxWidth="lg">
        <DialogTitle>Homepage content preview</DialogTitle>
        <DialogContent dividers>
          {homepageDraftPreview && <Stack spacing={2} sx={{ py: 1 }}>
            <Alert severity="info">Preview uses the currently published catalog and channel data with this unsaved homepage layout. It does not publish changes.</Alert>
            {homepageDraftPreview.sections.filter((section) => section.enabled).map((section) => (
              <Box key={section.key}>
                <Stack direction="row" justifyContent="space-between" alignItems="center" sx={{ mb: 1 }}>
                  <Typography variant="h6">{section.title || section.key}</Typography>
                  <Chip size="small" label={`${section.items?.length || 0} titles`} />
                </Stack>
                {section.items?.length ? <Grid container spacing={1.5}>{section.items.slice(0, 8).map((item) => {
                  const image = item.poster_image || item.thumbnail_image || item.poster_url || item.thumbnail_url || item.poster_tv_image;
                  return <Grid item xs={6} sm={3} md={3} key={item.id}>
                    <Card variant="outlined" sx={{ height: '100%' }}>
                      {image && <Box component="img" src={image} alt="" sx={{ display: 'block', width: '100%', aspectRatio: '16 / 9', objectFit: 'cover', bgcolor: 'grey.900' }} />}
                      <CardContent sx={{ p: 1 }}><Typography variant="caption" sx={{ display: '-webkit-box', WebkitLineClamp: 2, WebkitBoxOrient: 'vertical', overflow: 'hidden' }}>{item.name || item.title || item.details?.name || 'Untitled content'}</Typography></CardContent>
                    </Card>
                  </Grid>;
                })}</Grid> : <Typography variant="body2" color="text.secondary">No titles are available in this row.</Typography>}
              </Box>
            ))}
            {homepageDraftPreview.premium_card?.enabled && <Card variant="outlined"><CardContent>
              <Typography variant="subtitle1">{homepageDraftPreview.premium_card.title}</Typography>
              <Typography variant="body2" color="text.secondary">{homepageDraftPreview.premium_card.description}</Typography>
              <Typography variant="caption">{homepageDraftPreview.premium_card.cta} → {homepageDraftPreview.premium_card.url}</Typography>
            </CardContent></Card>}
          </Stack>}
        </DialogContent>
        <DialogActions><Button onClick={() => setHomepageDraftPreview(null)}>Close</Button></DialogActions>
      </Dialog>

      <Dialog open={Boolean(scheduleTarget)} onClose={() => !busy && setScheduleTarget(null)} fullWidth maxWidth="xs">
        <Form methods={scheduleCampaignMethods} onSubmit={confirmScheduleCampaign}>
          <DialogTitle>Schedule campaign</DialogTitle>
          <DialogContent>
            <Stack spacing={2} sx={{ pt: 1 }}>
              <Typography variant="body2" color="text.secondary">
                Choose the UTC publish window for <strong>{scheduleTarget?.name}</strong>.
              </Typography>
              <Field.DateTimePicker
                name="scheduled_at"
                label="Schedule time (UTC) *"
                valueFormat="YYYY-MM-DDTHH:mm"
              />
              <Field.DateTimePicker
                name="expires_at"
                label="Expiry time (UTC, optional)"
                valueFormat="YYYY-MM-DDTHH:mm"
              />
            </Stack>
          </DialogContent>
          <DialogActions sx={{ px: 3, pb: 2.5 }}>
            <Button onClick={() => setScheduleTarget(null)} disabled={busy}>Cancel</Button>
            <Button type="submit" variant="contained" disabled={busy || !watchedScheduleAt}>
              {busy ? 'Scheduling…' : 'Schedule campaign'}
            </Button>
          </DialogActions>
        </Form>
      </Dialog>

      <Dialog open={Boolean(rejectTarget)} onClose={() => !busy && setRejectTarget(null)} fullWidth maxWidth="xs">
        <Form methods={rejectMethods} onSubmit={confirmRejectCampaign}>
          <DialogTitle>Request campaign revision</DialogTitle>
          <DialogContent>
            <Stack spacing={2} sx={{ pt: 1 }}>
              <Typography variant="body2" color="text.secondary">
                Explain why <strong>{rejectTarget?.name}</strong> should be revised.
              </Typography>
              <Field.Text
                name="note"
                autoFocus
                multiline
                minRows={3}
                label="Revision note *"
              />
            </Stack>
          </DialogContent>
          <DialogActions sx={{ px: 3, pb: 2.5 }}>
            <Button onClick={() => setRejectTarget(null)} disabled={busy}>Cancel</Button>
            <Button type="submit" color="error" variant="contained" disabled={busy || !watchedRejectNote?.trim()}>
              Return for revision
            </Button>
          </DialogActions>
        </Form>
      </Dialog>

      <EntityAnalyticsDrawer
        open={Boolean(drawerEntity)}
        onClose={() => setDrawerEntity(null)}
        entityType="marketing_campaign"
        entityId={drawerEntity?.id}
        title={drawerEntity?.title}
      />
    </DashboardContent>
  );
}
