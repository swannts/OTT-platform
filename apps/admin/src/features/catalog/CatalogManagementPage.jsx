'use client';

import NextLink from 'next/link';

import { z as zod } from 'zod';
import { useCallback, useEffect, useState } from 'react';
import { useForm } from 'react-hook-form';
import { zodResolver } from '@hookform/resolvers/zod';
import { useUrlTabs } from 'src/hooks/use-url-tabs';

import Alert from '@mui/material/Alert';
import Avatar from '@mui/material/Avatar';
import Box from '@mui/material/Box';
import Button from '@mui/material/Button';
import Card from '@mui/material/Card';
import CardContent from '@mui/material/CardContent';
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
import TableContainer from '@mui/material/TableContainer';
import TableHead from '@mui/material/TableHead';
import TablePagination from '@mui/material/TablePagination';
import TableRow from '@mui/material/TableRow';
import Typography from '@mui/material/Typography';

import { Form, Field } from 'src/components/hook-form';
import { DashboardContent } from 'src/layouts/dashboard';
import { SectionAnalyticsSummary } from 'src/features/analytics/components/SectionAnalyticsSummary';
import { Iconify } from 'src/components/iconify';
import { RowActionsMenu } from 'src/components/row-actions-menu';
import { useAuthContext } from 'src/auth/hooks';
import { PERMISSIONS, hasPermission } from 'src/features/rbac/permissions';
import { RbacPageHeader } from 'src/features/rbac/components/RbacPageHeader';
import { EntityAnalyticsDrawer } from 'src/features/analytics/components/EntityAnalyticsDrawer';
import { CatalogVideoPreviewDialog } from './components/CatalogVideoPreviewDialog';
import { ArtworkField } from 'src/components/upload/artwork-field';
import { StatusChip, ActionButton } from 'src/components/status';
import { TableSkeletonRows } from 'src/components/skeletons';
import { useAppDispatch, useAppSelector } from 'src/store/hooks';
import {
  bulkImportCatalog,
  checkContentDuplicates,
  clearCatalogErrors,
  createCastCrew,
  createEntertainment,
  createEpisode,
  createGenre,
  createSeason,
  deleteCastCrew,
  deleteEntertainment,
  deleteEpisode,
  deleteGenre,
  deleteSeason,
  fetchCastCrew,
  fetchCatalogCastCrewOptions,
  fetchCatalogGenreOptions,
  fetchCatalogMediaAssets,
  fetchCatalogSeasonOptions,
  fetchCatalogShowOptions,
  fetchCatalogSubscriptionPlans,
  fetchEntertainmentDetail,
  fetchEntertainments,
  fetchEpisodes,
  fetchGenres,
  fetchImportRuns,
  fetchSeasons,
  retryCatalogImport,
  selectCatalog,
  submitCatalogContent,
  updateCastCrew,
  updateEntertainment,
  updateEpisode,
  updateGenre,
  updateSeason,
  uploadCatalogArtwork,
} from 'src/store/slices/catalogSlice';

const humanize = (value) => String(value || '—').replaceAll('_', ' ').replace(/\b\w/g, (letter) => letter.toUpperCase());
const isPublishedStatus = (status) => status === true || status === 1 || status === '1' || String(status).toLowerCase() === 'published';
const isDraftStatus = (status) => status === 'draft' || status === false || status === 0 || status === '0';

const firstError = (error, fallback) => {
  if (typeof error === 'string') return error;
  const errors = error?.response?.data?.errors;
  return (errors && Object.values(errors).flat()[0]) || error?.response?.data?.message || error?.message || fallback;
};

const emptyEntertainmentForm = {
  name: '',
  name_bn: '',
  type: 'movie',
  short_description: '',
  description: '',
  description_bn: '',
  poster_url: '',
  thumbnail_url: '',
  media_asset_id: '',
  trailer_url: '',
  duration: '',
  release_date: '',
  language: '',
  movie_access: 'free',
  plan_id: '',
  price: '',
  purchase_type: 'rental',
  available_for: '',
  access_duration: '',
  discount: '',
  IMDb_rating: '',
  content_rating: '',
  is_restricted: false,
  genres: [],
  talents: [],
};

const EntertainmentSchema = zod.object({
  name: zod.string().trim().min(1, 'Title is required.'),
  name_bn: zod.string().optional().default(''),
  type: zod.enum(['movie', 'tvshow']).default('movie'),
  short_description: zod.string().optional().default(''),
  description: zod.string().optional().default(''),
  description_bn: zod.string().optional().default(''),
  poster_url: zod.string().optional().default(''),
  thumbnail_url: zod.string().optional().default(''),
  media_asset_id: zod.union([zod.string(), zod.number()]).optional().default(''),
  trailer_url: zod.string().optional().default(''),
  duration: zod.string().optional().default(''),
  release_date: zod.string().optional().default(''),
  language: zod.string().optional().default(''),
  movie_access: zod.enum(['free', 'paid', 'pay-per-view']).default('free'),
  plan_id: zod.union([zod.string(), zod.number()]).optional().default(''),
  price: zod.union([zod.string(), zod.number()]).optional().default(''),
  purchase_type: zod.enum(['rental', 'onetime']).optional().default('rental'),
  available_for: zod.union([zod.string(), zod.number()]).optional().default(''),
  access_duration: zod.union([zod.string(), zod.number()]).optional().default(''),
  discount: zod.union([zod.string(), zod.number()]).optional().default(''),
  IMDb_rating: zod.union([zod.string(), zod.number()]).optional().default(''),
  content_rating: zod.string().optional().default(''),
  is_restricted: zod.boolean().default(false),
  genres: zod.array(zod.any()).default([]),
  talents: zod.array(zod.any()).default([]),
}).superRefine((data, ctx) => {
  if (data.movie_access === 'paid' && !data.plan_id) {
    ctx.addIssue({ code: zod.ZodIssueCode.custom, path: ['plan_id'], message: 'Subscription plan is required.' });
  }
  if (data.movie_access === 'pay-per-view') {
    if (data.price === '' || data.price === null || data.price === undefined) {
      ctx.addIssue({ code: zod.ZodIssueCode.custom, path: ['price'], message: 'Price is required.' });
    }
    if (data.available_for === '' || data.available_for === null || data.available_for === undefined) {
      ctx.addIssue({ code: zod.ZodIssueCode.custom, path: ['available_for'], message: 'Available for (days) is required.' });
    }
    if (data.purchase_type === 'rental' && (data.access_duration === '' || data.access_duration === null || data.access_duration === undefined)) {
      ctx.addIssue({ code: zod.ZodIssueCode.custom, path: ['access_duration'], message: 'Rental access (days) is required.' });
    }
  }
});

const SeasonSchema = zod.object({
  name: zod.string().trim().min(1, 'Season name is required.'),
  entertainment_id: zod.union([zod.string(), zod.number()]).refine((val) => val !== '' && val !== null && val !== undefined, 'TV Show is required.'),
  season_number: zod.union([zod.string(), zod.number()]).optional().default(''),
  short_desc: zod.string().optional().default(''),
  description: zod.string().optional().default(''),
  poster_url: zod.string().optional().default(''),
  status: zod.boolean().default(false),
});

const EpisodeSchema = zod.object({
  name: zod.string().trim().min(1, 'Episode title is required.'),
  name_bn: zod.string().optional().default(''),
  entertainment_id: zod.union([zod.string(), zod.number()]).refine((val) => val !== '' && val !== null && val !== undefined, 'TV Show is required.'),
  season_id: zod.union([zod.string(), zod.number()]).refine((val) => val !== '' && val !== null && val !== undefined, 'Season is required.'),
  episode_number: zod.union([zod.string(), zod.number()]).optional().default(''),
  short_desc: zod.string().optional().default(''),
  description: zod.string().optional().default(''),
  poster_url: zod.string().optional().default(''),
  media_asset_id: zod.union([zod.string(), zod.number()]).optional().default(''),
  duration: zod.string().optional().default(''),
  release_date: zod.string().optional().default(''),
  access: zod.enum(['free', 'paid', 'pay-per-view']).default('free'),
  plan_id: zod.union([zod.string(), zod.number()]).optional().default(''),
  price: zod.union([zod.string(), zod.number()]).optional().default(''),
  purchase_type: zod.enum(['rental', 'onetime']).optional().default('rental'),
  available_for: zod.union([zod.string(), zod.number()]).optional().default(''),
  access_duration: zod.union([zod.string(), zod.number()]).optional().default(''),
  discount: zod.union([zod.string(), zod.number()]).optional().default(''),
  IMDb_rating: zod.union([zod.string(), zod.number()]).optional().default(''),
  content_rating: zod.string().optional().default(''),
  is_restricted: zod.boolean().default(false),
}).superRefine((data, ctx) => {
  if (data.access === 'paid' && !data.plan_id) {
    ctx.addIssue({ code: zod.ZodIssueCode.custom, path: ['plan_id'], message: 'Subscription plan is required.' });
  }
  if (data.access === 'pay-per-view') {
    if (data.price === '' || data.price === null || data.price === undefined) {
      ctx.addIssue({ code: zod.ZodIssueCode.custom, path: ['price'], message: 'Price is required.' });
    }
    if (data.available_for === '' || data.available_for === null || data.available_for === undefined) {
      ctx.addIssue({ code: zod.ZodIssueCode.custom, path: ['available_for'], message: 'Available for (days) is required.' });
    }
    if (data.purchase_type === 'rental' && (data.access_duration === '' || data.access_duration === null || data.access_duration === undefined)) {
      ctx.addIssue({ code: zod.ZodIssueCode.custom, path: ['access_duration'], message: 'Rental access (days) is required.' });
    }
  }
});

const GenreSchema = zod.object({
  name: zod.string().trim().min(1, 'Name is required.'),
  name_bn: zod.string().optional().default(''),
  slug: zod.string().optional().default(''),
  file_url: zod.string().optional().default(''),
  description: zod.string().optional().default(''),
  status: zod.boolean().default(true),
});

const CastCrewSchema = zod.object({
  name: zod.string().trim().min(1, 'Name is required.'),
  type: zod.enum(['actor', 'director']).default('actor'),
  designation: zod.string().optional().default(''),
  place_of_birth: zod.string().optional().default(''),
  dob: zod.string().optional().default(''),
  tmdb_id: zod.string().optional().default(''),
  file_url: zod.string().optional().default(''),
  bio: zod.string().optional().default(''),
  status: zod.boolean().default(true),
});

const RetryImportSchema = zod.object({
  reason: zod.string().trim().min(10, 'Reason must be at least 10 characters.').max(500),
});

const emptySeasonForm = {
  name: '',
  entertainment_id: '',
  season_number: '',
  short_desc: '',
  description: '',
  poster_url: '',
  status: false,
};

const emptyEpisodeForm = {
  name: '',
  name_bn: '',
  entertainment_id: '',
  season_id: '',
  episode_number: '',
  short_desc: '',
  description: '',
  poster_url: '',
  media_asset_id: '',
  duration: '',
  release_date: '',
  access: 'free',
  plan_id: '',
  price: '',
  purchase_type: 'rental',
  available_for: '',
  access_duration: '',
  discount: '',
  IMDb_rating: '',
  content_rating: '',
  is_restricted: false,
};

const emptyGenreForm = {
  name: '',
  name_bn: '',
  slug: '',
  file_url: '',
  description: '',
  status: true,
};

const emptyCastCrewForm = {
  name: '',
  type: 'actor',
  designation: '',
  place_of_birth: '',
  dob: '',
  tmdb_id: '',
  file_url: '',
  bio: '',
  status: true,
};

const IMPORT_ENTITIES = [
  { value: 'movies', label: 'Movies' },
  { value: 'tvshows', label: 'TV Shows' },
  { value: 'seasons', label: 'Seasons' },
  { value: 'episodes', label: 'Episodes' },
  { value: 'videos', label: 'Standalone Videos' },
  { value: 'cast_crew', label: 'Cast & Crew' },
  { value: 'genres', label: 'Islamic categories' },
];

export function CatalogManagementPage() {
  const dispatch = useAppDispatch();
  const {
    entertainments: entState,
    seasons: seasonState,
    episodes: episodeState,
    genres: genreState,
    castCrew: castState,
    importRuns: importState,
  } = useAppSelector(selectCatalog);
  const { user } = useAuthContext();
  const canView = hasPermission(user, PERMISSIONS.CONTENT_VIEW);
  const canCreate = hasPermission(user, PERMISSIONS.CONTENT_CREATE);
  const canUpdate = hasPermission(user, PERMISSIONS.CONTENT_UPDATE);
  const canDelete = hasPermission(user, PERMISSIONS.CONTENT_DELETE);
  const canPreview = hasPermission(user, PERMISSIONS.MEDIA_PREVIEW);
  const canSubmit = hasPermission(user, PERMISSIONS.CONTENT_SUBMIT);
  const canAttachMedia = hasPermission(user, PERMISSIONS.MEDIA_VIEW) && hasPermission(user, PERMISSIONS.MEDIA_UPDATE);

  const CATALOG_TABS = ['movies-shows', 'seasons-episodes', 'genres', 'cast-crew', 'bulk-import'];
  const { value: tab, onChange: handleTabChange } = useUrlTabs('/dashboard/catalog', CATALOG_TABS, 'movies-shows');
  const [actionError, setError] = useState('');
  const [notice, setNotice] = useState('');
  const [plans, setPlans] = useState([]);
  const [mediaAssets, setMediaAssets] = useState([]);
  const [genreAssignmentOptions, setGenreAssignmentOptions] = useState([]);
  const [talentAssignmentOptions, setTalentAssignmentOptions] = useState([]);

  // Movies & TV Shows state
  const [entApplied, setEntApplied] = useState({});
  const [entPage, setEntPage] = useState(0);
  const [entPageSize, setEntPageSize] = useState(25);
  const [entDialogOpen, setEntDialogOpen] = useState(false);
  const [editingEnt, setEditingEnt] = useState(null);
  const [entSaving, setEntSaving] = useState(false);
  const [entArtworkUploading, setEntArtworkUploading] = useState({});
  const [entDuplicates, setEntDuplicates] = useState([]);
  const [entDuplicateError, setEntDuplicateError] = useState('');
  const entRows = entState.data?.data || [];
  const entMeta = entState.data?.meta || { total: 0 };
  const entLoading = entState.loading;
  const entArtworkBusy = Object.values(entArtworkUploading).some(Boolean);

  // Seasons & Episodes state
  const [showOptions, setShowOptions] = useState([]);
  const [seasonFilterShow, setSeasonFilterShow] = useState('');
  const [seasonDialogOpen, setSeasonDialogOpen] = useState(false);
  const [editingSeason, setEditingSeason] = useState(null);
  const [seasonSaving, setSeasonSaving] = useState(false);
  const seasonRows = seasonState.data?.data || [];
  const seasonLoading = seasonState.loading;
  const [episodeSeasonOptions, setEpisodeSeasonOptions] = useState([]);
  const [episodeFormSeasonOptions, setEpisodeFormSeasonOptions] = useState([]);

  const [episodeFilterShow, setEpisodeFilterShow] = useState('');
  const [episodeFilterSeason, setEpisodeFilterSeason] = useState('');
  const [episodePage, setEpisodePage] = useState(0);
  const [episodeDialogOpen, setEpisodeDialogOpen] = useState(false);
  const [editingEpisode, setEditingEpisode] = useState(null);
  const [episodeSaving, setEpisodeSaving] = useState(false);
  const [analyticsEntity, setAnalyticsEntity] = useState(null);
  const [previewItem, setPreviewItem] = useState(null);
  const episodeRows = episodeState.data?.data || [];
  const episodeMeta = episodeState.data?.meta || { total: 0 };
  const episodeLoading = episodeState.loading;

  // Genres state
  const [genreAppliedSearch, setGenreAppliedSearch] = useState('');
  const [genrePage, setGenrePage] = useState(0);
  const [genreDialogOpen, setGenreDialogOpen] = useState(false);
  const [editingGenre, setEditingGenre] = useState(null);
  const [genreSaving, setGenreSaving] = useState(false);
  const genreRows = genreState.data?.data || [];
  const genreMeta = genreState.data?.meta || { total: 0 };
  const genreLoading = genreState.loading;

  // Cast & Crew state
  const [castApplied, setCastApplied] = useState({});
  const [castPage, setCastPage] = useState(0);
  const [castDialogOpen, setCastDialogOpen] = useState(false);
  const [editingCast, setEditingCast] = useState(null);
  const [castSaving, setCastSaving] = useState(false);
  const castRows = castState.data?.data || [];
  const castMeta = castState.data?.meta || { total: 0 };
  const castLoading = castState.loading;

  // Shared delete confirmation state
  const [deleteState, setDeleteState] = useState(null);
  const [deleting, setDeleting] = useState(false);

  // Bulk import state
  const [importFile, setImportFile] = useState(null);
  const [importing, setImporting] = useState(false);
  const [importResult, setImportResult] = useState(null);
  const [importPage, setImportPage] = useState(0);
  const [retryImportRun, setRetryImportRun] = useState(null);
  const [retryingImport, setRetryingImport] = useState(false);
  const importRuns = importState.data?.data || [];
  const importMeta = importState.data?.meta || { total: 0 };

  const fetchError =
    entState.error ||
    seasonState.error ||
    episodeState.error ||
    genreState.error ||
    castState.error ||
    importState.error;
  const error = actionError || fetchError;

  const entFilterMethods = useForm({ defaultValues: { search: '', type: '', status: '' } });
  const seasonFilterMethods = useForm({ defaultValues: { entertainment_id: '' } });
  const episodeFilterMethods = useForm({ defaultValues: { entertainment_id: '', season_id: '' } });
  const genreSearchMethods = useForm({ defaultValues: { search: '' } });
  const castFilterMethods = useForm({ defaultValues: { search: '', type: '' } });
  const bulkImportMethods = useForm({ defaultValues: { entity: 'movies', cast_type: 'actor' } });

  const entMethods = useForm({ resolver: zodResolver(EntertainmentSchema), defaultValues: emptyEntertainmentForm });
  const seasonMethods = useForm({ resolver: zodResolver(SeasonSchema), defaultValues: emptySeasonForm });
  const episodeMethods = useForm({ resolver: zodResolver(EpisodeSchema), defaultValues: emptyEpisodeForm });
  const genreMethods = useForm({ resolver: zodResolver(GenreSchema), defaultValues: emptyGenreForm });
  const castMethods = useForm({ resolver: zodResolver(CastCrewSchema), defaultValues: emptyCastCrewForm });
  const retryImportMethods = useForm({ resolver: zodResolver(RetryImportSchema), defaultValues: { reason: '' } });

  const watchedEntName = entMethods.watch('name');
  const watchedEntNameBn = entMethods.watch('name_bn');
  const watchedEntPoster = entMethods.watch('poster_url');
  const watchedEntThumbnail = entMethods.watch('thumbnail_url');
  const watchedEntMediaAssetId = entMethods.watch('media_asset_id');
  const watchedEntAccess = entMethods.watch('movie_access');
  const watchedEntPurchaseType = entMethods.watch('purchase_type');

  const watchedEpMediaAssetId = episodeMethods.watch('media_asset_id');
  const watchedEpAccess = episodeMethods.watch('access');
  const watchedEpPurchaseType = episodeMethods.watch('purchase_type');
  const watchedEpisodeFormShow = episodeMethods.watch('entertainment_id');

  const watchedImportEntity = bulkImportMethods.watch('entity');
  const watchedRetryReason = retryImportMethods.watch('reason') || '';

  const watchedSeasonFilterShow = seasonFilterMethods.watch('entertainment_id');
  const watchedEpisodeFilterShow = episodeFilterMethods.watch('entertainment_id');
  const watchedEpisodeFilterSeason = episodeFilterMethods.watch('season_id');
  const setEpisodeFilterValue = episodeFilterMethods.setValue;

  useEffect(() => {
    setSeasonFilterShow(watchedSeasonFilterShow);
  }, [watchedSeasonFilterShow]);

  useEffect(() => {
    setEpisodeFilterShow(watchedEpisodeFilterShow);
    setEpisodePage(0);
    setEpisodeFilterValue('season_id', '');
  }, [watchedEpisodeFilterShow, setEpisodeFilterValue]);

  useEffect(() => {
    setEpisodeFilterSeason(watchedEpisodeFilterSeason);
    setEpisodePage(0);
  }, [watchedEpisodeFilterSeason]);

  useEffect(() => {
    if (!canView) return;
    dispatch(fetchCatalogSubscriptionPlans()).unwrap()
      .then((res) => setPlans(res?.data?.plans || []))
      .catch(() => setPlans([]));
    dispatch(fetchCatalogShowOptions({ type: 'tvshow', per_page: 100 })).unwrap()
      .then((res) => setShowOptions(res?.data || []))
      .catch(() => setShowOptions([]));
    Promise.all([
      dispatch(fetchCatalogGenreOptions({ per_page: 100 })).unwrap(),
      dispatch(fetchCatalogCastCrewOptions({ per_page: 100 })).unwrap(),
    ]).then(([genres, talent]) => {
      setGenreAssignmentOptions(genres?.data || []);
      setTalentAssignmentOptions(talent?.data || []);
    }).catch(() => { setGenreAssignmentOptions([]); setTalentAssignmentOptions([]); });
    if (canAttachMedia) dispatch(fetchCatalogMediaAssets({ status: 'ready', per_page: 100, sort: 'created_at', sort_dir: 'desc' })).unwrap()
      .then((res) => setMediaAssets((res?.data || []).filter((asset) => ['movie', 'episode', 'video', 'standalone_video'].includes(asset.category))))
      .catch(() => setMediaAssets([]));
  }, [canAttachMedia, canView, dispatch]);

  useEffect(() => {
    if (!canView) return undefined;
    let active = true;
    setEpisodeSeasonOptions([]);
    dispatch(fetchCatalogSeasonOptions({ per_page: 100, ...(episodeFilterShow ? { entertainment_id: episodeFilterShow } : {}) })).unwrap()
      .then((response) => { if (active) setEpisodeSeasonOptions(response?.data || []); })
      .catch(() => { if (active) setEpisodeSeasonOptions([]); });
    return () => { active = false; };
  }, [canView, dispatch, episodeFilterShow]);

  useEffect(() => {
    if (!canView) return undefined;
    let active = true;
    setEpisodeFormSeasonOptions([]);
    dispatch(fetchCatalogSeasonOptions({ per_page: 100, ...(watchedEpisodeFormShow ? { entertainment_id: watchedEpisodeFormShow } : {}) })).unwrap()
      .then((response) => { if (active) setEpisodeFormSeasonOptions(response?.data || []); })
      .catch(() => { if (active) setEpisodeFormSeasonOptions([]); });
    return () => { active = false; };
  }, [canView, dispatch, watchedEpisodeFormShow]);

  const loadImportRuns = useCallback(async (page = importPage) => {
    const response = await dispatch(fetchImportRuns({ page: page + 1, per_page: 20 })).unwrap();
    return response?.data || [];
  }, [dispatch, importPage]);

  useEffect(() => {
    if (tab !== 'bulk-import') return undefined;

    let active = true;
    let timer;
    const refresh = async () => {
      try {
        const runs = await loadImportRuns();
        if (!active) return;
        if (runs.some((run) => ['queued', 'processing', 'retrying'].includes(run.status))) {
          timer = setTimeout(refresh, 5000);
        }
      } catch {
        // Error state is stored in catalogSlice.importRuns.error
      }
    };

    refresh();
    return () => {
      active = false;
      if (timer) clearTimeout(timer);
    };
  }, [loadImportRuns, tab]);

  useEffect(() => {
    if (!entDialogOpen) return undefined;
    const title = (watchedEntName || '').trim();
    const titleBn = (watchedEntNameBn || '').trim();
    if (title.length < 3 && titleBn.length < 3) {
      setEntDuplicates([]);
      setEntDuplicateError('');
      return undefined;
    }

    setEntDuplicates([]);
    setEntDuplicateError('');
    let active = true;
    const timer = setTimeout(() => {
      dispatch(checkContentDuplicates({
        content_type: 'entertainment',
        title: title.length >= 3 ? title : undefined,
        title_bn: titleBn.length >= 3 ? titleBn : undefined,
        exclude_id: editingEnt?.id,
      })).unwrap().then((response) => {
        if (active) { setEntDuplicates(response.data || []); setEntDuplicateError(''); }
      }).catch((cause) => {
        if (active) { setEntDuplicates([]); setEntDuplicateError(firstError(cause, 'Possible duplicate titles could not be checked.')); }
      });
    }, 300);

    return () => { active = false; clearTimeout(timer); };
  }, [dispatch, entDialogOpen, watchedEntName, watchedEntNameBn, editingEnt]);

  const loadEntertainments = useCallback(() => {
    if (!canView) return undefined;
    const params = { ...entApplied, page: entPage + 1, per_page: entPageSize };
    return dispatch(fetchEntertainments(params));
  }, [canView, dispatch, entApplied, entPage, entPageSize]);

  const loadSeasons = useCallback(() => {
    if (!canView) return undefined;
    const params = { per_page: 100, ...(seasonFilterShow ? { entertainment_id: seasonFilterShow } : {}) };
    return dispatch(fetchSeasons(params));
  }, [canView, dispatch, seasonFilterShow]);

  const loadEpisodes = useCallback(() => {
    if (!canView) return undefined;
    const params = {
      page: episodePage + 1,
      per_page: 25,
      ...(episodeFilterShow ? { entertainment_id: episodeFilterShow } : {}),
      ...(episodeFilterSeason ? { season_id: episodeFilterSeason } : {}),
    };
    return dispatch(fetchEpisodes(params));
  }, [canView, dispatch, episodeFilterSeason, episodeFilterShow, episodePage]);

  const loadGenres = useCallback(() => {
    if (!canView) return undefined;
    const params = { page: genrePage + 1, per_page: 25, ...(genreAppliedSearch ? { search: genreAppliedSearch } : {}) };
    return dispatch(fetchGenres(params));
  }, [canView, dispatch, genreAppliedSearch, genrePage]);

  const loadCastCrew = useCallback(() => {
    if (!canView) return undefined;
    const params = { page: castPage + 1, per_page: 25, ...castApplied };
    return dispatch(fetchCastCrew(params));
  }, [canView, castApplied, castPage, dispatch]);

  useEffect(() => {
    if (tab === 'movies-shows') loadEntertainments();
    else if (tab === 'seasons-episodes') {
      loadSeasons();
      loadEpisodes();
    } else if (tab === 'genres') loadGenres();
    else if (tab === 'cast-crew') loadCastCrew();
  }, [tab, loadEntertainments, loadSeasons, loadEpisodes, loadGenres, loadCastCrew]);

  // Entertainment handlers
  const openCreateEnt = () => {
    setEditingEnt(null);
    entMethods.reset(emptyEntertainmentForm);
    setEntDialogOpen(true);
  };

  const openEditEnt = async (item) => {
    try {
      const detail = await dispatch(fetchEntertainmentDetail(item.id)).unwrap();
      const nextGenres = [...new Map([...genreAssignmentOptions, ...(detail.genres || [])].map((option) => [option.id, option])).values()];
      const nextTalents = [...new Map([...talentAssignmentOptions, ...(detail.talents || [])].map((option) => [option.id, option])).values()];
      setGenreAssignmentOptions(nextGenres);
      setTalentAssignmentOptions(nextTalents);
      setEditingEnt(item);
      entMethods.reset({
        name: detail.name || '', name_bn: detail.name_bn || '', type: detail.type || 'movie',
        short_description: detail.short_description || '', description: detail.description || '', description_bn: detail.description_bn || '',
        poster_url: detail.poster_url || '', thumbnail_url: detail.thumbnail_url || '', media_asset_id: detail.media_asset_id || '',
        trailer_url: detail.trailer_url || '', duration: detail.duration || '', release_date: detail.release_date ? String(detail.release_date).slice(0, 10) : '',
        language: detail.language || '', movie_access: detail.movie_access || 'free', plan_id: detail.plan_id ?? '', price: detail.price ?? '',
        purchase_type: detail.purchase_type || 'rental', available_for: detail.available_for ?? '', access_duration: detail.access_duration ?? '',
        discount: detail.discount ?? '', IMDb_rating: detail.IMDb_rating ?? '', content_rating: detail.content_rating || '',
        is_restricted: Boolean(detail.is_restricted),
        genres: nextGenres.filter((option) => (detail.genre_ids || []).includes(option.id)),
        talents: nextTalents.filter((option) => (detail.talent_ids || []).includes(option.id)),
      });
      setEntDialogOpen(true);
    } catch (cause) { setError(firstError(cause, 'Could not load catalog metadata for editing.')); }
  };

  const uploadEntertainmentArtwork = async (field, file) => {
    setError('');
    setNotice('');
    setEntArtworkUploading((current) => ({ ...current, [field]: true }));
    try {
      const response = await dispatch(uploadCatalogArtwork(file)).unwrap();
      const url = response?.data?.url;
      if (!url) throw new Error('The artwork upload did not return an image URL.');
      entMethods.setValue(field, url, { shouldDirty: true, shouldTouch: true, shouldValidate: true });
      setNotice(`${humanize(field)} uploaded. Save the catalog draft to keep this image.`);
      return true;
    } catch (cause) {
      setError(firstError(cause, 'The artwork image could not be uploaded.'));
      return false;
    } finally {
      setEntArtworkUploading((current) => ({ ...current, [field]: false }));
    }
  };

  const saveEntertainment = entMethods.handleSubmit(async (data) => {
    setEntSaving(true);
    setError('');
    setNotice('');
    try {
      const { media_asset_id: selectedMediaAssetId, genres: selectedGenres, talents: selectedTalents, ...editableFields } = data;
      const payload = {
        ...editableFields,
        ...(canAttachMedia ? { media_asset_id: selectedMediaAssetId ? Number(selectedMediaAssetId) : null } : {}),
        genre_ids: (selectedGenres || []).map((option) => option.id),
        talent_ids: (selectedTalents || []).map((option) => option.id),
        plan_id: data.movie_access === 'paid' && data.plan_id ? Number(data.plan_id) : null,
        price: data.movie_access === 'pay-per-view' && data.price !== '' ? Number(data.price) : null,
        purchase_type: data.movie_access === 'pay-per-view' ? data.purchase_type : null,
        available_for: data.movie_access === 'pay-per-view' && data.available_for !== '' ? Number(data.available_for) : null,
        access_duration: data.movie_access === 'pay-per-view' && data.purchase_type === 'rental' && data.access_duration !== '' ? Number(data.access_duration) : null,
        discount: data.movie_access === 'pay-per-view' && data.discount !== '' ? Number(data.discount) : null,
        IMDb_rating: data.IMDb_rating !== '' ? Number(data.IMDb_rating) : null,
        release_date: data.release_date || null,
      };
      if (editingEnt) {
        await dispatch(updateEntertainment({ id: editingEnt.id, payload })).unwrap();
        setNotice('Catalog draft updated.');
      } else {
        await dispatch(createEntertainment(payload)).unwrap();
        setNotice('Catalog draft created.');
      }
      setEntDialogOpen(false);
      await loadEntertainments();
      dispatch(fetchCatalogShowOptions({ type: 'tvshow', per_page: 100 })).unwrap().then((r) => setShowOptions(r?.data || [])).catch(() => {});
    } catch (cause) {
      setError(firstError(cause, 'Could not save catalog item.'));
    } finally {
      setEntSaving(false);
    }
  });

  const submitForReview = async (contentType, item) => {
    setError('');
    setNotice('');
    try {
      await dispatch(submitCatalogContent({ id: item.id, payload: { content_type: contentType } })).unwrap();
      setNotice(`"${item.name}" submitted for editorial review.`);
      if (contentType === 'entertainment') await loadEntertainments();
      else await loadEpisodes();
    } catch (cause) {
      setError(firstError(cause, 'Could not submit item for review.'));
    }
  };

  // Season handlers
  const openCreateSeason = () => {
    setEditingSeason(null);
    seasonMethods.reset({ ...emptySeasonForm, entertainment_id: seasonFilterShow || showOptions[0]?.id || '' });
    setSeasonDialogOpen(true);
  };

  const openEditSeason = (season) => {
    setEditingSeason(season);
    seasonMethods.reset({
      name: season.name || '',
      entertainment_id: season.entertainment_id || '',
      season_number: season.season_number ?? '',
      short_desc: season.short_desc || '',
      description: season.description || '',
      poster_url: season.poster_url || '',
      status: isPublishedStatus(season.status),
    });
    setSeasonDialogOpen(true);
  };

  const saveSeason = seasonMethods.handleSubmit(async (data) => {
    setSeasonSaving(true);
    setError('');
    setNotice('');
    try {
      const payload = {
        ...data,
        season_number: data.season_number !== '' ? Number(data.season_number) : null,
      };
      if (editingSeason) {
        await dispatch(updateSeason({ id: editingSeason.id, payload })).unwrap();
        setNotice('Season updated.');
      } else {
        await dispatch(createSeason(payload)).unwrap();
        setNotice('Season created.');
      }
      setSeasonDialogOpen(false);
      await loadSeasons();
    } catch (cause) {
      setError(firstError(cause, 'Could not save season.'));
    } finally {
      setSeasonSaving(false);
    }
  });

  // Episode handlers
  const openCreateEpisode = () => {
    setEditingEpisode(null);
    episodeMethods.reset({
      ...emptyEpisodeForm,
      entertainment_id: episodeFilterShow || showOptions[0]?.id || '',
      season_id: episodeFilterSeason || episodeFormSeasonOptions[0]?.id || '',
    });
    setEpisodeDialogOpen(true);
  };

  const openEditEpisode = (ep) => {
    setEditingEpisode(ep);
    episodeMethods.reset({
      name: ep.name || '',
      name_bn: ep.name_bn || '',
      entertainment_id: ep.entertainment_id || '',
      season_id: ep.season_id || '',
      episode_number: ep.episode_number ?? '',
      short_desc: ep.short_desc || '',
      description: ep.description || '',
      poster_url: ep.poster_url || '',
      media_asset_id: ep.media_asset_id || '',
      duration: ep.duration || '',
      release_date: ep.release_date ? String(ep.release_date).slice(0, 10) : '',
      access: ep.access || 'free',
      plan_id: ep.plan_id ?? '',
      price: ep.price ?? '',
      purchase_type: ep.purchase_type || 'rental',
      available_for: ep.available_for ?? '',
      access_duration: ep.access_duration ?? '',
      discount: ep.discount ?? '',
      IMDb_rating: ep.IMDb_rating ?? '',
      content_rating: ep.content_rating || '',
      is_restricted: Boolean(ep.is_restricted),
    });
    setEpisodeDialogOpen(true);
  };

  const saveEpisode = episodeMethods.handleSubmit(async (data) => {
    setEpisodeSaving(true);
    setError('');
    setNotice('');
    try {
      const { media_asset_id: selectedMediaAssetId, ...editableFields } = data;
      const payload = {
        ...editableFields,
        ...(canAttachMedia ? { media_asset_id: selectedMediaAssetId ? Number(selectedMediaAssetId) : null } : {}),
        episode_number: data.episode_number !== '' ? Number(data.episode_number) : null,
        plan_id: data.access === 'paid' && data.plan_id ? Number(data.plan_id) : null,
        price: data.access === 'pay-per-view' && data.price !== '' ? Number(data.price) : null,
        purchase_type: data.access === 'pay-per-view' ? data.purchase_type : null,
        available_for: data.access === 'pay-per-view' && data.available_for !== '' ? Number(data.available_for) : null,
        access_duration: data.access === 'pay-per-view' && data.purchase_type === 'rental' && data.access_duration !== '' ? Number(data.access_duration) : null,
        discount: data.access === 'pay-per-view' && data.discount !== '' ? Number(data.discount) : null,
        IMDb_rating: data.IMDb_rating !== '' ? Number(data.IMDb_rating) : null,
        release_date: data.release_date || null,
      };
      if (editingEpisode) {
        await dispatch(updateEpisode({ id: editingEpisode.id, payload })).unwrap();
        setNotice('Episode draft updated.');
      } else {
        await dispatch(createEpisode(payload)).unwrap();
        setNotice('Episode draft created.');
      }
      setEpisodeDialogOpen(false);
      await loadEpisodes();
    } catch (cause) {
      setError(firstError(cause, 'Could not save episode.'));
    } finally {
      setEpisodeSaving(false);
    }
  });

  // Genre handlers
  const openCreateGenre = () => {
    setEditingGenre(null);
    genreMethods.reset(emptyGenreForm);
    setGenreDialogOpen(true);
  };

  const openEditGenre = (genre) => {
    setEditingGenre(genre);
    genreMethods.reset({
      name: genre.name || '',
      name_bn: genre.name_bn || '',
      slug: genre.slug || '',
      file_url: genre.file_url || '',
      description: genre.description || '',
      status: Boolean(genre.status),
    });
    setGenreDialogOpen(true);
  };

  const saveGenre = genreMethods.handleSubmit(async (data) => {
    setGenreSaving(true);
    setError('');
    setNotice('');
    try {
      const payload = { ...data, slug: data.slug.trim() || undefined };
      if (editingGenre) {
        await dispatch(updateGenre({ id: editingGenre.id, payload })).unwrap();
        setNotice('Genre updated.');
      } else {
        await dispatch(createGenre(payload)).unwrap();
        setNotice('Genre created.');
      }
      setGenreDialogOpen(false);
      await loadGenres();
    } catch (cause) {
      setError(firstError(cause, 'Could not save genre.'));
    } finally {
      setGenreSaving(false);
    }
  });

  // Cast & Crew handlers
  const openCreateCast = () => {
    setEditingCast(null);
    castMethods.reset(emptyCastCrewForm);
    setCastDialogOpen(true);
  };

  const openEditCast = (member) => {
    setEditingCast(member);
    castMethods.reset({
      name: member.name || '',
      type: member.type || 'actor',
      designation: member.designation || '',
      place_of_birth: member.place_of_birth || '',
      dob: member.dob ? String(member.dob).slice(0, 10) : '',
      tmdb_id: member.tmdb_id || '',
      file_url: member.file_url || '',
      bio: member.bio || '',
      status: Boolean(member.status),
    });
    setCastDialogOpen(true);
  };

  const saveCastCrew = castMethods.handleSubmit(async (data) => {
    setCastSaving(true);
    setError('');
    setNotice('');
    try {
      const payload = { ...data, dob: data.dob || null };
      if (editingCast) {
        await dispatch(updateCastCrew({ id: editingCast.id, payload })).unwrap();
        setNotice('Cast/crew member updated.');
      } else {
        await dispatch(createCastCrew(payload)).unwrap();
        setNotice('Cast/crew member created.');
      }
      setCastDialogOpen(false);
      await loadCastCrew();
    } catch (cause) {
      setError(firstError(cause, 'Could not save cast/crew member.'));
    } finally {
      setCastSaving(false);
    }
  });

  // Delete handler
  const confirmDelete = async () => {
    if (!deleteState) return;
    setDeleting(true);
    setError('');
    setNotice('');
    try {
      const { kind, item } = deleteState;
      if (kind === 'entertainment') {
        await dispatch(deleteEntertainment(item.id)).unwrap();
        await loadEntertainments();
      } else if (kind === 'season') {
        await dispatch(deleteSeason(item.id)).unwrap();
        await loadSeasons();
      } else if (kind === 'episode') {
        await dispatch(deleteEpisode(item.id)).unwrap();
        await loadEpisodes();
      } else if (kind === 'genre') {
        await dispatch(deleteGenre(item.id)).unwrap();
        await loadGenres();
      } else if (kind === 'cast_crew') {
        await dispatch(deleteCastCrew(item.id)).unwrap();
        await loadCastCrew();
      }
      setNotice(`Deleted "${item.name}".`);
      setDeleteState(null);
    } catch (cause) {
      setError(firstError(cause, 'Could not delete item.'));
    } finally {
      setDeleting(false);
    }
  };

  // Bulk import handler
  const handleBulkImport = bulkImportMethods.handleSubmit(async (data) => {
    if (!importFile) return;
    setImporting(true);
    setError('');
    setNotice('');
    setImportResult(null);
    try {
      const res = await dispatch(bulkImportCatalog({ entity: data.entity, file: importFile, castType: data.cast_type })).unwrap();
      const result = res.data || res;
      setImportResult(result);
      setImportPage(0);
      await loadImportRuns(0);
      setImportFile(null);
      setNotice(`Bulk import ${humanize(result.status)} for ${humanize(data.entity)}.`);
    } catch (cause) {
      setError(firstError(cause, 'Bulk import upload failed.'));
    } finally {
      setImporting(false);
    }
  });

  const submitImportRetry = retryImportMethods.handleSubmit(async (data) => {
    if (!retryImportRun) return;
    setRetryingImport(true);
    setError('');
    try {
      const result = await dispatch(retryCatalogImport({ id: retryImportRun.id, reason: data.reason.trim() })).unwrap();
      setNotice(result.status === 'dispatch_unknown'
        ? 'Queue delivery is still uncertain. Check the run history before retrying again.'
        : 'Import retry was queued.');
      setRetryImportRun(null);
      retryImportMethods.reset({ reason: '' });
      await loadImportRuns(importPage);
    } catch (cause) {
      setError(firstError(cause, 'Could not retry the catalog import.'));
    } finally {
      setRetryingImport(false);
    }
  });

  if (!canView) {
    return (
      <DashboardContent>
        <Alert severity="error">You do not have permission to view the content catalog.</Alert>
      </DashboardContent>
    );
  }

  return (
    <DashboardContent>
      <RbacPageHeader
        title="Content catalog"
        description="Manage movies, TV shows, seasons, episodes, genres, cast & crew, and bulk catalog imports."
      />
      <Box sx={{ mb: 3 }}><SectionAnalyticsSummary domain="catalog" /></Box>

      <Stack spacing={2.5}>
        {error && <Alert severity="error" onClose={() => { setError(''); dispatch(clearCatalogErrors()); }}>{error}</Alert>}
        {notice && <Alert severity="success" onClose={() => setNotice('')}>{notice}</Alert>}

        <Card>
          <Tabs
            value={tab}
            onChange={handleTabChange}
            variant="scrollable"
            scrollButtons="auto"
            sx={{ px: 2 }}
          >
            <Tab value="movies-shows" label="Movies & TV Shows" />
            <Tab value="seasons-episodes" label="Seasons & Episodes" />
            <Tab value="genres" label="Genres" />
            <Tab value="cast-crew" label="Cast & Crew" />
            <Tab value="bulk-import" label="Bulk Import" />
          </Tabs>
        </Card>

        {tab === 'movies-shows' && (
          <Stack spacing={2}>
            <Card>
              <CardContent>
                <Form methods={entFilterMethods} onSubmit={entFilterMethods.handleSubmit((data) => { setEntPage(0); setEntApplied(Object.fromEntries(Object.entries(data).filter(([, v]) => v !== ''))); })}>
                  <Stack direction={{ xs: 'column', md: 'row' }} spacing={1.5} alignItems={{ md: 'center' }}>
                    <Field.Text
                      name="search"
                      size="small"
                      label="Search title or slug"
                      fullWidth={false}
                      sx={{ flex: 1 }}
                    />
                    <Field.Select name="type" size="small" label="Type" fullWidth={false} sx={{ minWidth: 140 }}>
                      <MenuItem value="">All types</MenuItem>
                      <MenuItem value="movie">Movie</MenuItem>
                      <MenuItem value="tvshow">TV Show</MenuItem>
                    </Field.Select>
                    <Field.Select name="status" size="small" label="Status" fullWidth={false} sx={{ minWidth: 140 }}>
                      <MenuItem value="">All statuses</MenuItem>
                      <MenuItem value="draft">Draft</MenuItem>
                      <MenuItem value="published">Published</MenuItem>
                    </Field.Select>
                    <Button type="submit" variant="outlined">Search</Button>
                    {canCreate && <Button variant="contained" onClick={openCreateEnt}>New movie / show</Button>}
                  </Stack>
                </Form>
              </CardContent>
            </Card>

            <Card>
              <TableContainer>
                <Table size="small">
                  <TableHead>
                    <TableRow>
                      <TableCell>Title</TableCell>
                      <TableCell>Type</TableCell>
                      <TableCell>Access</TableCell>
                      <TableCell>Release</TableCell>
                      <TableCell>Status</TableCell>
                      <TableCell align="right">Actions</TableCell>
                    </TableRow>
                  </TableHead>
                  <TableBody>
                    {entLoading ? (
                      <TableSkeletonRows columns={6} rows={5} hasAvatar hasAction statusCol={4} />
                    ) : (
                      <>
                        {entRows.map((item, index) => {
                          const isDraft = isDraftStatus(item.status);
                          const locked = ['in_review', 'approved'].includes(item.review_status);
                          return (
                            <TableRow key={item.public_id || `${item.type || 'item'}-${item.id}-${index}`} hover>
                              <TableCell>
                                <Stack direction="row" spacing={1.25} alignItems="center">
                                  <Avatar variant="rounded" src={item.poster_url || item.thumbnail_url || undefined} sx={{ width: 40, height: 52 }} />
                                  <Box>
                                    <Typography variant="subtitle2">{item.name}</Typography>
                                    <Typography variant="caption" color="text.secondary">ID {item.id}{item.language ? ` · ${item.language}` : ''}</Typography>
                                  </Box>
                                </Stack>
                              </TableCell>
                              <TableCell>{humanize(item.type)}</TableCell>
                              <TableCell>{humanize(item.movie_access)}</TableCell>
                              <TableCell>{item.release_date ? String(item.release_date).slice(0, 10) : '—'}</TableCell>
                              <TableCell>
                                <Stack direction="row" spacing={0.5} flexWrap="wrap" useFlexGap>
                                  <StatusChip status={isDraft ? 'draft' : 'published'} />
                                  {item.review_status && <StatusChip status={item.review_status} label={humanize(item.review_status)} />}
                                </Stack>
                              </TableCell>
                              <TableCell align="right">
                                <RowActionsMenu
                                  label={`Actions for ${item.name}`}
                                  actions={[
                                    canPreview && { label: 'Watch preview', disabled: !item.media_asset_id, onClick: () => setPreviewItem(item) },
                                    { label: 'Analytics', onClick: () => setAnalyticsEntity({ type: item.type === 'tvshow' ? 'tvshow' : 'movie', id: item.id, title: item.name }) },
                                    isDraft && !locked && canUpdate && { label: 'Edit', onClick: () => openEditEnt(item) },
                                    isDraft && !locked && canSubmit && { label: 'Submit for review', onClick: () => submitForReview('entertainment', item) },
                                    isDraft && !locked && canDelete && { label: 'Delete', danger: true, onClick: () => setDeleteState({ kind: 'entertainment', item }) },
                                  ]}
                                />
                              </TableCell>
                            </TableRow>
                          );
                        })}
                        {!entRows.length && <TableRow><TableCell colSpan={6} align="center">No movies or TV shows found.</TableCell></TableRow>}
                      </>
                    )}
                  </TableBody>
                </Table>
              </TableContainer>
              <TablePagination
                component="div"
                count={entMeta.total || 0}
                page={entPage}
                rowsPerPage={entPageSize}
                rowsPerPageOptions={[10, 25, 50]}
                onPageChange={(_, value) => setEntPage(value)}
                onRowsPerPageChange={(e) => { setEntPageSize(Number(e.target.value)); setEntPage(0); }}
              />
            </Card>
          </Stack>
        )}

        {tab === 'seasons-episodes' && (
          <Stack spacing={3}>
            <Card>
              <CardContent>
                <Stack direction={{ xs: 'column', sm: 'row' }} justifyContent="space-between" alignItems={{ sm: 'center' }} spacing={1.5} sx={{ mb: 2 }}>
                  <Typography variant="h6">Seasons</Typography>
                  <Form methods={seasonFilterMethods} onSubmit={(e) => e.preventDefault()}>
                    <Stack direction="row" spacing={1}>
                      <Field.Select name="entertainment_id" size="small" label="Filter by TV show" fullWidth={false} sx={{ minWidth: 200 }}>
                        <MenuItem value="">All TV shows</MenuItem>
                        {showOptions.map((show) => <MenuItem key={show.id} value={show.id}>{show.name}</MenuItem>)}
                      </Field.Select>
                      {canCreate && <Button variant="contained" onClick={openCreateSeason}>New season</Button>}
                    </Stack>
                  </Form>
                </Stack>
                <TableContainer>
                  <Table size="small">
                    <TableHead>
                      <TableRow>
                        <TableCell>Season</TableCell>
                        <TableCell>TV Show</TableCell>
                        <TableCell>Number</TableCell>
                        <TableCell>Status</TableCell>
                        <TableCell align="right">Actions</TableCell>
                      </TableRow>
                    </TableHead>
                    <TableBody>
                      {seasonLoading ? (
                        <TableSkeletonRows columns={5} rows={5} hasAvatar={false} hasAction statusCol={3} />
                      ) : (
                        <>
                          {seasonRows.map((season, index) => (
                            <TableRow key={season.public_id || `season-${season.id}-${index}`} hover>
                              <TableCell><Typography variant="subtitle2">{season.name}</Typography><Typography variant="caption" color="text.secondary">ID {season.id}</Typography></TableCell>
                              <TableCell>{season.entertainment?.name || season.entertainment_id}</TableCell>
                              <TableCell>{season.season_number ?? '—'}</TableCell>
                              <TableCell><StatusChip status={isPublishedStatus(season.status) ? 'published' : 'draft'} /></TableCell>
                              <TableCell align="right"><RowActionsMenu label={`Actions for ${season.name}`} actions={[
                                { label: 'Analytics', onClick: () => setAnalyticsEntity({ type: 'season', id: season.id, title: season.name }) },
                                canUpdate && { label: 'Edit', onClick: () => openEditSeason(season) },
                                canDelete && { label: 'Delete', danger: true, onClick: () => setDeleteState({ kind: 'season', item: season }) },
                              ]} /></TableCell>
                            </TableRow>
                          ))}
                          {!seasonRows.length && <TableRow><TableCell colSpan={5} align="center">No seasons found.</TableCell></TableRow>}
                        </>
                      )}
                    </TableBody>
                  </Table>
                </TableContainer>
                <TablePagination
                  component="div"
                  count={importMeta.total || 0}
                  page={importPage}
                  rowsPerPage={20}
                  rowsPerPageOptions={[20]}
                  onPageChange={(_, value) => setImportPage(value)}
                />
              </CardContent>
            </Card>

            <Card>
              <CardContent>
                <Stack direction={{ xs: 'column', sm: 'row' }} justifyContent="space-between" alignItems={{ sm: 'center' }} spacing={1.5} sx={{ mb: 2 }}>
                  <Typography variant="h6">Episodes</Typography>
                  <Form methods={episodeFilterMethods} onSubmit={(e) => e.preventDefault()}>
                    <Stack direction="row" spacing={1} flexWrap="wrap" useFlexGap>
                      <Field.Select name="entertainment_id" size="small" label="TV Show" fullWidth={false} sx={{ minWidth: 180 }}>
                        <MenuItem value="">All TV shows</MenuItem>
                        {showOptions.map((show) => <MenuItem key={show.id} value={show.id}>{show.name}</MenuItem>)}
                      </Field.Select>
                      <Field.Select name="season_id" size="small" label="Season" fullWidth={false} sx={{ minWidth: 160 }}>
                        <MenuItem value="">All seasons</MenuItem>
                        {episodeSeasonOptions.map((s) => <MenuItem key={s.id} value={s.id}>{s.name}</MenuItem>)}
                      </Field.Select>
                      {canCreate && <Button variant="contained" onClick={openCreateEpisode}>New episode</Button>}
                    </Stack>
                  </Form>
                </Stack>
                <TableContainer>
                  <Table size="small">
                    <TableHead>
                      <TableRow>
                        <TableCell>Episode</TableCell>
                        <TableCell>Season</TableCell>
                        <TableCell>Access</TableCell>
                        <TableCell>Status</TableCell>
                        <TableCell align="right">Actions</TableCell>
                      </TableRow>
                    </TableHead>
                    <TableBody>
                      {episodeLoading ? (
                        <TableSkeletonRows columns={5} rows={5} hasAvatar={false} hasAction statusCol={3} />
                      ) : (
                        <>
                          {episodeRows.map((ep, index) => {
                            const isDraft = ep.status === 'draft' || ep.status === false || ep.status === 0;
                            const locked = ['in_review', 'approved'].includes(ep.review_status);
                            return (
                              <TableRow key={ep.public_id || `episode-${ep.id}-${index}`} hover>
                                <TableCell>
                                  <Typography variant="subtitle2">{ep.name}</Typography>
                                  <Typography variant="caption" color="text.secondary">ID {ep.id}{ep.episode_number ? ` · Ep #${ep.episode_number}` : ''}</Typography>
                                </TableCell>
                                <TableCell>{ep.season?.name || ep.season_id}</TableCell>
                                <TableCell>{humanize(ep.access)}</TableCell>
                                <TableCell>
                                  <Stack direction="row" spacing={0.5}>
                                    <StatusChip status={isDraft ? 'draft' : 'published'} />
                                    {ep.review_status && <StatusChip status={ep.review_status} label={humanize(ep.review_status)} />}
                                  </Stack>
                                </TableCell>
                                <TableCell align="right"><RowActionsMenu label={`Actions for ${ep.name}`} actions={[
                                  { label: 'Analytics', onClick: () => setAnalyticsEntity({ type: 'episode', id: ep.id, title: ep.name }) },
                                  isDraft && !locked && canUpdate && { label: 'Edit', onClick: () => openEditEpisode(ep) },
                                  isDraft && !locked && canSubmit && { label: 'Submit for review', onClick: () => submitForReview('episode', ep) },
                                  isDraft && !locked && canDelete && { label: 'Delete', danger: true, onClick: () => setDeleteState({ kind: 'episode', item: ep }) },
                                ]} /></TableCell>
                              </TableRow>
                            );
                          })}
                          {!episodeRows.length && <TableRow><TableCell colSpan={5} align="center">No episodes found.</TableCell></TableRow>}
                        </>
                      )}
                    </TableBody>
                  </Table>
                </TableContainer>
                <TablePagination
                  component="div"
                  count={episodeMeta.total || 0}
                  page={episodePage}
                  rowsPerPage={25}
                  rowsPerPageOptions={[25]}
                  onPageChange={(_, value) => setEpisodePage(value)}
                />
              </CardContent>
            </Card>
          </Stack>
        )}

        {tab === 'genres' && (
          <Stack spacing={2}>
            <Card>
              <CardContent>
                <Form methods={genreSearchMethods} onSubmit={genreSearchMethods.handleSubmit((data) => { setGenrePage(0); setGenreAppliedSearch((data.search || '').trim()); })}>
                  <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1.5} alignItems={{ sm: 'center' }}>
                    <Field.Text name="search" size="small" label="Search genres" fullWidth={false} sx={{ flex: 1 }} />
                    <Button type="submit" variant="outlined">Search</Button>
                    {canCreate && <Button variant="contained" onClick={openCreateGenre}>New genre</Button>}
                  </Stack>
                </Form>
              </CardContent>
            </Card>

            <Card>
              <TableContainer>
                <Table size="small">
                  <TableHead>
                    <TableRow>
                      <TableCell>Name</TableCell>
                      <TableCell>Slug</TableCell>
                      <TableCell>Status</TableCell>
                      <TableCell align="right">Actions</TableCell>
                    </TableRow>
                  </TableHead>
                  <TableBody>
                    {genreLoading ? (
                      <TableSkeletonRows columns={4} rows={5} hasAvatar={false} hasAction statusCol={2} />
                    ) : (
                      <>
                        {genreRows.map((genre) => (
                          <TableRow key={genre.id} hover>
                            <TableCell><Typography variant="subtitle2">{genre.name}</Typography>{genre.name_bn && <Typography variant="caption" color="text.secondary">{genre.name_bn}</Typography>}</TableCell>
                            <TableCell>{genre.slug}</TableCell>
                            <TableCell><StatusChip status={genre.status ? 'active' : 'inactive'} /></TableCell>
                            <TableCell align="right"><RowActionsMenu label={`Actions for ${genre.name}`} actions={[
                              canUpdate && { label: 'Edit', onClick: () => openEditGenre(genre) },
                              canDelete && { label: 'Delete', danger: true, onClick: () => setDeleteState({ kind: 'genre', item: genre }) },
                            ]} /></TableCell>
                          </TableRow>
                        ))}
                        {!genreRows.length && <TableRow><TableCell colSpan={4} align="center">No genres found.</TableCell></TableRow>}
                      </>
                    )}
                  </TableBody>
                </Table>
              </TableContainer>
              <TablePagination
                component="div"
                count={genreMeta.total || 0}
                page={genrePage}
                rowsPerPage={25}
                rowsPerPageOptions={[25]}
                onPageChange={(_, value) => setGenrePage(value)}
              />
            </Card>
          </Stack>
        )}

        {tab === 'cast-crew' && (
          <Stack spacing={2}>
            <Card>
              <CardContent>
                <Form methods={castFilterMethods} onSubmit={castFilterMethods.handleSubmit((data) => { setCastPage(0); setCastApplied(Object.fromEntries(Object.entries(data).filter(([, v]) => v !== ''))); })}>
                  <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1.5} alignItems={{ sm: 'center' }}>
                    <Field.Text name="search" size="small" label="Search cast & crew" fullWidth={false} sx={{ flex: 1 }} />
                    <Field.Select name="type" size="small" label="Role" fullWidth={false} sx={{ minWidth: 140 }}>
                      <MenuItem value="">All roles</MenuItem>
                      <MenuItem value="actor">Actor</MenuItem>
                      <MenuItem value="director">Director</MenuItem>
                    </Field.Select>
                    <Button type="submit" variant="outlined">Search</Button>
                    {canCreate && <Button variant="contained" onClick={openCreateCast}>New person</Button>}
                  </Stack>
                </Form>
              </CardContent>
            </Card>

            <Card>
              <TableContainer>
                <Table size="small">
                  <TableHead>
                    <TableRow>
                      <TableCell>Name</TableCell>
                      <TableCell>Role</TableCell>
                      <TableCell>Designation</TableCell>
                      <TableCell>Status</TableCell>
                      <TableCell align="right">Actions</TableCell>
                    </TableRow>
                  </TableHead>
                  <TableBody>
                    {castLoading ? (
                      <TableSkeletonRows columns={5} rows={5} hasAvatar hasAction statusCol={3} />
                    ) : (
                      <>
                        {castRows.map((member) => (
                          <TableRow key={member.id} hover>
                            <TableCell>
                              <Stack direction="row" spacing={1.25} alignItems="center">
                                <Avatar src={member.file_url || undefined} sx={{ width: 34, height: 34 }} />
                                <Box>
                                  <Typography variant="subtitle2">{member.name}</Typography>
                                  {member.place_of_birth && <Typography variant="caption" color="text.secondary">{member.place_of_birth}</Typography>}
                                </Box>
                              </Stack>
                            </TableCell>
                            <TableCell>{humanize(member.type)}</TableCell>
                            <TableCell>{member.designation || '—'}</TableCell>
                            <TableCell><StatusChip status={member.status ? 'active' : 'inactive'} /></TableCell>
                            <TableCell align="right"><RowActionsMenu label={`Actions for ${member.name}`} actions={[
                              canUpdate && { label: 'Edit', onClick: () => openEditCast(member) },
                              canDelete && { label: 'Delete', danger: true, onClick: () => setDeleteState({ kind: 'cast_crew', item: member }) },
                            ]} /></TableCell>
                          </TableRow>
                        ))}
                        {!castRows.length && <TableRow><TableCell colSpan={5} align="center">No cast or crew members found.</TableCell></TableRow>}
                      </>
                    )}
                  </TableBody>
                </Table>
              </TableContainer>
              <TablePagination
                component="div"
                count={castMeta.total || 0}
                page={castPage}
                rowsPerPage={25}
                rowsPerPageOptions={[25]}
                onPageChange={(_, value) => setCastPage(value)}
              />
            </Card>
          </Stack>
        )}

        {tab === 'bulk-import' && (
          <Stack spacing={2}>
            <Card>
              <CardContent>
              <Typography variant="h6" sx={{ mb: 1 }}>Bulk catalog import</Typography>
              <Typography variant="body2" color="text.secondary" sx={{ mb: 2 }}>
                Upload a CSV or Excel spreadsheet (.csv, .xlsx, .xls, max 10 MB) to queue a background import job.
              </Typography>
              <Form methods={bulkImportMethods} onSubmit={handleBulkImport}>
                <Stack spacing={2} maxWidth={520}>
                  <Field.Select name="entity" size="small" label="Entity type">
                    {IMPORT_ENTITIES.map((opt) => <MenuItem key={opt.value} value={opt.value}>{opt.label}</MenuItem>)}
                  </Field.Select>
                  {watchedImportEntity === 'cast_crew' && (
                    <Field.Select name="cast_type" size="small" label="Cast & crew role">
                      <MenuItem value="actor">Actor</MenuItem>
                      <MenuItem value="director">Director</MenuItem>
                    </Field.Select>
                  )}
                  <Button component="label" variant="outlined" startIcon={<Iconify icon="solar:upload-bold" />}>
                    {importFile ? importFile.name : 'Choose CSV / XLSX file'}
                    <input hidden type="file" accept=".csv,.xlsx,.xls" onChange={(e) => setImportFile(e.target.files?.[0] || null)} />
                  </Button>
                  <Button type="submit" variant="contained" disabled={importing || !importFile || !canCreate}>
                    {importing ? 'Uploading…' : 'Start bulk import'}
                  </Button>
                  {importResult && (
                    <Alert severity="info">
                      Queued <strong>{humanize(importResult.entity_type)}</strong> import ({importResult.status}) · {importResult.file_name || importFile?.name}
                    </Alert>
                  )}
                </Stack>
              </Form>
                <Typography variant="caption" color="text.secondary" sx={{ display: 'block', mt: 2 }}>
                  Completed imports report the source rows processed, successful rows, and rows rejected by validation or creation errors.
                </Typography>
              </CardContent>
            </Card>
            <Card>
              <CardContent>
                <Typography variant="h6" sx={{ mb: 1 }}>Recent import runs</Typography>
                {importRuns.length === 0 ? (
                  <Typography variant="body2" color="text.secondary">No catalog imports have been submitted by your account.</Typography>
                ) : (
                  <TableContainer>
                    <Table size="small">
                      <TableHead><TableRow>
                        <TableCell>File</TableCell><TableCell>Entity</TableCell><TableCell>Status</TableCell><TableCell>Attempts</TableCell>
                        <TableCell>Manual retries</TableCell><TableCell>Results</TableCell><TableCell>Queued</TableCell><TableCell>Started</TableCell><TableCell>Finished</TableCell><TableCell>Issue</TableCell><TableCell>Action</TableCell>
                      </TableRow></TableHead>
                      <TableBody>{importRuns.map((run) => (
                        <TableRow key={run.id}>
                          <TableCell>{run.file_name}</TableCell>
                          <TableCell>{humanize(run.entity_type)}</TableCell>
                          <TableCell><StatusChip status={run.status === 'finished' ? 'completed' : run.status === 'dispatch_unknown' ? 'warning' : run.status} label={humanize(run.status)} /></TableCell>
                          <TableCell>{run.attempts} / 3</TableCell>
                          <TableCell>{run.manual_retry_count || 0}</TableCell>
                          <TableCell>{run.total_rows == null ? '—' : `${run.successful_rows ?? 0} / ${run.total_rows} succeeded · ${run.failed_rows ?? 0} failed`}</TableCell>
                          <TableCell>{run.queued_at ? new Date(run.queued_at).toLocaleString() : '—'}</TableCell>
                          <TableCell>{run.started_at ? new Date(run.started_at).toLocaleString() : '—'}</TableCell>
                          <TableCell>{run.finished_at ? new Date(run.finished_at).toLocaleString() : '—'}</TableCell>
                          <TableCell>{run.error_code || '—'}</TableCell>
                          <TableCell><RowActionsMenu label={`Actions for import ${run.id}`} actions={[
                            canCreate && ['failed', 'dispatch_unknown'].includes(run.status) && { label: run.status === 'failed' ? 'Retry import' : 'Retry dispatch', disabled: retryingImport, onClick: () => { setRetryImportRun(run); retryImportMethods.reset({ reason: '' }); } },
                          ]} /></TableCell>
                        </TableRow>
                      ))}</TableBody>
                    </Table>
                  </TableContainer>
                )}
              </CardContent>
            </Card>
          </Stack>
        )}
      </Stack>

      {/* Entertainment Create/Edit Dialog */}
      <Dialog open={entDialogOpen} onClose={() => !entSaving && !entArtworkBusy && setEntDialogOpen(false)} fullWidth maxWidth="md">
        <Form methods={entMethods} onSubmit={saveEntertainment}>
          <DialogTitle>{editingEnt ? 'Edit catalog draft' : 'New movie or TV show draft'}</DialogTitle>
          <DialogContent>
            <Grid container spacing={1.5} sx={{ pt: 1 }}>
              <Grid item xs={12} md={6}><Field.Text name="name" label="Title *" /></Grid>
              <Grid item xs={12} md={6}><Field.Text name="name_bn" label="Title in Bangla" /></Grid>
              {entDuplicateError && <Grid item xs={12}><Alert severity="info">{entDuplicateError}</Alert></Grid>}
              {entDuplicates.length > 0 && <Grid item xs={12}><Alert severity="warning"><Stack spacing={0.5}><Typography variant="subtitle2">Possible matching catalog titles</Typography>{entDuplicates.map((match) => <Typography key={`${match.content_type}:${match.id}`} variant="body2">{match.name}{match.name_bn ? ` · ${match.name_bn}` : ''} — {humanize(match.type || match.content_type)} · {match.status ? 'Published' : 'Draft'} · {match.content_type} #{match.id}</Typography>)}<Typography variant="caption">Check these records before saving. This advisory does not block legitimate titles or replace editorial review.</Typography></Stack></Alert></Grid>}
              <Grid item xs={12} md={4}>
                <Field.Select name="type" label="Type *">
                  <MenuItem value="movie">Movie</MenuItem>
                  <MenuItem value="tvshow">TV Show</MenuItem>
                </Field.Select>
              </Grid>
              <Grid item xs={6} md={4}><Field.Text name="language" label="Language" /></Grid>
              <Grid item xs={6} md={4}><Field.DatePicker name="release_date" label="Release date" valueFormat="YYYY-MM-DD" /></Grid>
              <Grid item xs={12}><Field.Text name="short_description" label="Short description" multiline minRows={2} /></Grid>
              <Grid item xs={12} md={6}><Field.Text name="description" label="Description" multiline minRows={3} /></Grid>
              <Grid item xs={12} md={6}><Field.Text name="description_bn" label="Description in Bangla" multiline minRows={3} /></Grid>
              <Grid item xs={12} md={6}><Field.Autocomplete name="genres" label="Islamic categories" placeholder="Select one or more topics" multiple options={genreAssignmentOptions} getOptionDisabled={(option) => !option.status} getOptionLabel={(option) => option.name_bn ? `${option.name} / ${option.name_bn}` : option.name} isOptionEqualToValue={(option, value) => option.id === value.id} /><Typography variant="caption" color="text.secondary">Use these topics to organize and help viewers discover Islamic content.</Typography></Grid>
              <Grid item xs={12} md={6}><Field.Autocomplete name="talents" label="Cast and crew" placeholder="Select people" multiple options={talentAssignmentOptions} getOptionDisabled={(option) => !option.status} getOptionLabel={(option) => `${option.name}${option.type ? ` · ${humanize(option.type)}` : ''}`} isOptionEqualToValue={(option, value) => option.id === value.id} /></Grid>
              <ArtworkField label="Poster" value={watchedEntPoster} onChange={(value) => entMethods.setValue('poster_url', value, { shouldDirty: true, shouldTouch: true })} onUpload={(file) => uploadEntertainmentArtwork('poster_url', file)} uploading={entArtworkUploading.poster_url} disabled={editingEnt ? !canUpdate : !canCreate} urlInput={<Field.Text name="poster_url" label="Poster URL" />} />
              <ArtworkField label="Thumbnail" value={watchedEntThumbnail} onChange={(value) => entMethods.setValue('thumbnail_url', value, { shouldDirty: true, shouldTouch: true })} onUpload={(file) => uploadEntertainmentArtwork('thumbnail_url', file)} uploading={entArtworkUploading.thumbnail_url} disabled={editingEnt ? !canUpdate : !canCreate} urlInput={<Field.Text name="thumbnail_url" label="Thumbnail URL" />} />
              {canAttachMedia && <Grid item xs={12} md={6}><Field.Select name="media_asset_id" label="Source media asset"><MenuItem value="">No source asset</MenuItem>{watchedEntMediaAssetId && !mediaAssets.some((asset) => String(asset.id) === String(watchedEntMediaAssetId)) && <MenuItem value={String(watchedEntMediaAssetId)}>Currently linked asset #{watchedEntMediaAssetId}</MenuItem>}{mediaAssets.map((asset) => <MenuItem key={asset.id} value={String(asset.id)}>{asset.display_name || asset.original_name} · #{asset.id}</MenuItem>)}</Field.Select></Grid>}
              <Grid item xs={12} md={4}><Field.Text name="trailer_url" label="Trailer URL" /></Grid>
              <Grid item xs={6} md={4}><Field.Text name="duration" label="Duration" placeholder="01:45:00" /></Grid>
              <Grid item xs={6} md={4}><Field.Text name="IMDb_rating" type="number" label="IMDb rating" inputProps={{ min: 0, max: 10, step: '0.1' }} /></Grid>
              <Grid item xs={12} md={4}><Field.Text name="content_rating" label="Content rating" /></Grid>
              <Grid item xs={12} md={4}>
                <Field.Select name="movie_access" label="Access *">
                  <MenuItem value="free">Free</MenuItem>
                  <MenuItem value="paid">Subscription plan</MenuItem>
                  <MenuItem value="pay-per-view">Pay per view</MenuItem>
                </Field.Select>
              </Grid>
              {watchedEntAccess === 'paid' && (
                <Grid item xs={12} md={4}>
                  <Field.Select name="plan_id" label="Subscription plan *">
                    <MenuItem value="">Choose plan</MenuItem>
                    {plans.map((p) => <MenuItem key={p.id} value={p.id}>{p.name} · Level {p.level}</MenuItem>)}
                  </Field.Select>
                </Grid>
              )}
              {watchedEntAccess === 'pay-per-view' && (
                <>
                  <Grid item xs={6} md={4}>
                    <Field.Select name="purchase_type" label="Purchase type *">
                      <MenuItem value="rental">Rental</MenuItem>
                      <MenuItem value="onetime">One-time</MenuItem>
                    </Field.Select>
                  </Grid>
                  <Grid item xs={6} md={4}><Field.Text name="price" type="number" label="Price *" inputProps={{ min: 0, step: '0.01' }} /></Grid>
                  <Grid item xs={6} md={4}><Field.Text name="available_for" type="number" label="Available for (days) *" inputProps={{ min: 1, max: 3650 }} /></Grid>
                  {watchedEntPurchaseType === 'rental' && (
                    <Grid item xs={6} md={4}><Field.Text name="access_duration" type="number" label="Rental access (days) *" inputProps={{ min: 1, max: 3650 }} /></Grid>
                  )}
                  <Grid item xs={6} md={4}><Field.Text name="discount" type="number" label="Discount (%)" inputProps={{ min: 0, max: 99, step: '0.01' }} /></Grid>
                </>
              )}
              <Grid item xs={12}>
                <Field.Switch name="is_restricted" label="Restrict from child profiles" />
              </Grid>
            </Grid>
          </DialogContent>
          <DialogActions sx={{ px: 3, pb: 2.5 }}>
            <Button onClick={() => setEntDialogOpen(false)} disabled={entSaving || entArtworkBusy}>Cancel</Button>
            <Button type="submit" variant="contained" disabled={entSaving || entArtworkBusy}>{entArtworkBusy ? 'Uploading image…' : entSaving ? 'Saving…' : 'Save'}</Button>
          </DialogActions>
        </Form>
      </Dialog>

      {/* Season Create/Edit Dialog */}
      <Dialog open={seasonDialogOpen} onClose={() => !seasonSaving && setSeasonDialogOpen(false)} fullWidth maxWidth="sm">
        <Form methods={seasonMethods} onSubmit={saveSeason}>
          <DialogTitle>{editingSeason ? 'Edit season' : 'New season'}</DialogTitle>
          <DialogContent>
            <Stack spacing={2} sx={{ pt: 1 }}>
              <Field.Select name="entertainment_id" label="TV Show *">
                {showOptions.map((show) => <MenuItem key={show.id} value={show.id}>{show.name}</MenuItem>)}
              </Field.Select>
              <Field.Text name="name" label="Season name *" />
              <Field.Text name="season_number" type="number" label="Season number" inputProps={{ min: 1 }} />
              <Field.Text name="poster_url" label="Poster URL" />
              <Field.Text name="short_desc" label="Short description" multiline minRows={2} />
              <Field.Text name="description" label="Description" multiline minRows={3} />
              <Field.Switch name="status" label="Published" />
            </Stack>
          </DialogContent>
          <DialogActions sx={{ px: 3, pb: 2.5 }}>
            <Button onClick={() => setSeasonDialogOpen(false)} disabled={seasonSaving}>Cancel</Button>
            <Button type="submit" variant="contained" disabled={seasonSaving}>{seasonSaving ? 'Saving…' : 'Save'}</Button>
          </DialogActions>
        </Form>
      </Dialog>

      {/* Episode Create/Edit Dialog */}
      <Dialog open={episodeDialogOpen} onClose={() => !episodeSaving && setEpisodeDialogOpen(false)} fullWidth maxWidth="md">
        <Form methods={episodeMethods} onSubmit={saveEpisode}>
          <DialogTitle>{editingEpisode ? 'Edit episode draft' : 'New episode draft'}</DialogTitle>
          <DialogContent>
            <Grid container spacing={1.5} sx={{ pt: 1 }}>
              <Grid item xs={12} md={6}>
                <Field.Select name="entertainment_id" label="TV Show *">
                  {showOptions.map((show) => <MenuItem key={show.id} value={show.id}>{show.name}</MenuItem>)}
                </Field.Select>
              </Grid>
              <Grid item xs={12} md={6}>
                <Field.Select name="season_id" label="Season *">
                  {episodeFormSeasonOptions.map((s) => <MenuItem key={s.id} value={s.id}>{s.name}</MenuItem>)}
                </Field.Select>
              </Grid>
              <Grid item xs={12} md={6}><Field.Text name="name" label="Episode title *" /></Grid>
              <Grid item xs={12} md={6}><Field.Text name="name_bn" label="Title in Bangla" /></Grid>
              <Grid item xs={6} md={4}><Field.Text name="episode_number" type="number" label="Episode number" inputProps={{ min: 1 }} /></Grid>
              <Grid item xs={6} md={4}><Field.Text name="duration" label="Duration" placeholder="00:45:00" /></Grid>
              <Grid item xs={12} md={4}><Field.DatePicker name="release_date" label="Release date" valueFormat="YYYY-MM-DD" /></Grid>
              <Grid item xs={12}><Field.Text name="poster_url" label="Poster URL" /></Grid>
              {canAttachMedia && <Grid item xs={12}><Field.Select name="media_asset_id" label="Source media asset"><MenuItem value="">No source asset</MenuItem>{watchedEpMediaAssetId && !mediaAssets.some((asset) => String(asset.id) === String(watchedEpMediaAssetId)) && <MenuItem value={String(watchedEpMediaAssetId)}>Currently linked asset #{watchedEpMediaAssetId}</MenuItem>}{mediaAssets.map((asset) => <MenuItem key={asset.id} value={String(asset.id)}>{asset.display_name || asset.original_name} · #{asset.id}</MenuItem>)}</Field.Select></Grid>}
              <Grid item xs={12}><Field.Text name="short_desc" label="Short description" multiline minRows={2} /></Grid>
              <Grid item xs={12}><Field.Text name="description" label="Description" multiline minRows={3} /></Grid>
              <Grid item xs={12} md={4}>
                <Field.Select name="access" label="Access *">
                  <MenuItem value="free">Free</MenuItem>
                  <MenuItem value="paid">Subscription plan</MenuItem>
                  <MenuItem value="pay-per-view">Pay per view</MenuItem>
                </Field.Select>
              </Grid>
              {watchedEpAccess === 'paid' && (
                <Grid item xs={12} md={4}>
                  <Field.Select name="plan_id" label="Subscription plan *">
                    <MenuItem value="">Choose plan</MenuItem>
                    {plans.map((p) => <MenuItem key={p.id} value={p.id}>{p.name} · Level {p.level}</MenuItem>)}
                  </Field.Select>
                </Grid>
              )}
              {watchedEpAccess === 'pay-per-view' && (
                <>
                  <Grid item xs={6} md={4}>
                    <Field.Select name="purchase_type" label="Purchase type *">
                      <MenuItem value="rental">Rental</MenuItem>
                      <MenuItem value="onetime">One-time</MenuItem>
                    </Field.Select>
                  </Grid>
                  <Grid item xs={6} md={4}><Field.Text name="price" type="number" label="Price *" inputProps={{ min: 0, step: '0.01' }} /></Grid>
                  <Grid item xs={6} md={4}><Field.Text name="available_for" type="number" label="Available for (days) *" inputProps={{ min: 1, max: 3650 }} /></Grid>
                  {watchedEpPurchaseType === 'rental' && (
                    <Grid item xs={6} md={4}><Field.Text name="access_duration" type="number" label="Rental access (days) *" inputProps={{ min: 1, max: 3650 }} /></Grid>
                  )}
                </>
              )}
            </Grid>
          </DialogContent>
          <DialogActions sx={{ px: 3, pb: 2.5 }}>
            <Button onClick={() => setEpisodeDialogOpen(false)} disabled={episodeSaving}>Cancel</Button>
            <Button type="submit" variant="contained" disabled={episodeSaving}>{episodeSaving ? 'Saving…' : 'Save'}</Button>
          </DialogActions>
        </Form>
      </Dialog>

      {/* Genre Create/Edit Dialog */}
      <Dialog open={genreDialogOpen} onClose={() => !genreSaving && setGenreDialogOpen(false)} fullWidth maxWidth="sm">
        <Form methods={genreMethods} onSubmit={saveGenre}>
          <DialogTitle>{editingGenre ? 'Edit genre' : 'New genre'}</DialogTitle>
          <DialogContent>
            <Stack spacing={2} sx={{ pt: 1 }}>
              <Field.Text name="name" label="Name *" />
              <Field.Text name="name_bn" label="Name in Bangla" />
              <Field.Text name="slug" label="Slug (optional)" />
              <Field.Text name="file_url" label="Image URL" />
              <Field.Text name="description" label="Description" multiline minRows={2} />
              <Field.Switch name="status" label="Active" />
            </Stack>
          </DialogContent>
          <DialogActions sx={{ px: 3, pb: 2.5 }}>
            <Button onClick={() => setGenreDialogOpen(false)} disabled={genreSaving}>Cancel</Button>
            <Button type="submit" variant="contained" disabled={genreSaving}>{genreSaving ? 'Saving…' : 'Save'}</Button>
          </DialogActions>
        </Form>
      </Dialog>

      {/* Cast & Crew Create/Edit Dialog */}
      <Dialog open={castDialogOpen} onClose={() => !castSaving && setCastDialogOpen(false)} fullWidth maxWidth="sm">
        <Form methods={castMethods} onSubmit={saveCastCrew}>
          <DialogTitle>{editingCast ? 'Edit cast / crew member' : 'New cast / crew member'}</DialogTitle>
          <DialogContent>
            <Stack spacing={2} sx={{ pt: 1 }}>
              <Field.Text name="name" label="Name *" />
              <Field.Select name="type" label="Role *">
                <MenuItem value="actor">Actor</MenuItem>
                <MenuItem value="director">Director</MenuItem>
              </Field.Select>
              <Field.Text name="designation" label="Designation" />
              <Field.Text name="place_of_birth" label="Place of birth" />
              <Field.DatePicker name="dob" label="Date of birth" valueFormat="YYYY-MM-DD" />
              <Field.Text name="tmdb_id" label="TMDB ID" />
              <Field.Text name="file_url" label="Photo URL" />
              <Field.Text name="bio" label="Bio" multiline minRows={3} />
              <Field.Switch name="status" label="Active" />
            </Stack>
          </DialogContent>
          <DialogActions sx={{ px: 3, pb: 2.5 }}>
            <Button onClick={() => setCastDialogOpen(false)} disabled={castSaving}>Cancel</Button>
            <Button type="submit" variant="contained" disabled={castSaving}>{castSaving ? 'Saving…' : 'Save'}</Button>
          </DialogActions>
        </Form>
      </Dialog>

      {/* Audited catalog import retry dialog */}
      <Dialog open={Boolean(retryImportRun)} onClose={() => !retryingImport && setRetryImportRun(null)} fullWidth maxWidth="sm">
        <Form methods={retryImportMethods} onSubmit={submitImportRetry}>
          <DialogTitle>{retryImportRun?.status === 'failed' ? 'Retry failed import' : 'Reconcile queue delivery'}</DialogTitle>
          <DialogContent>
            <Stack spacing={2} sx={{ pt: 1 }}>
              <Alert severity="warning">
                {retryImportRun?.status === 'failed'
                  ? 'This retries the entire source file. The importer may already have written some catalog rows; review the catalog first. The retry and reason will be audited.'
                  : 'The original queue request may have been accepted. Retrying uses the same run record and its claim lock, preventing two queue deliveries from owning the same run.'}
              </Alert>
              <Field.Text
                name="reason"
                multiline
                minRows={2}
                label="Reason for retry *"
                inputProps={{ maxLength: 500 }}
                helperText={`${watchedRetryReason.trim().length}/500 · enter at least 10 characters`}
              />
            </Stack>
          </DialogContent>
          <DialogActions sx={{ px: 3, pb: 2.5 }}>
            <Button onClick={() => setRetryImportRun(null)} disabled={retryingImport}>Cancel</Button>
            <Button type="submit" variant="contained" disabled={retryingImport}>
              {retryingImport ? 'Submitting…' : 'Confirm retry'}
            </Button>
          </DialogActions>
        </Form>
      </Dialog>

      {/* Delete Confirmation Dialog */}
      <Dialog open={Boolean(deleteState)} onClose={() => !deleting && setDeleteState(null)} fullWidth maxWidth="xs">
        <DialogTitle>Confirm deletion</DialogTitle>
        <DialogContent>
          <Typography variant="body2" color="text.secondary">
            Delete <strong>{deleteState?.item?.name}</strong>? This action cannot be undone.
          </Typography>
        </DialogContent>
        <DialogActions sx={{ px: 3, pb: 2.5 }}>
          <Button onClick={() => setDeleteState(null)} disabled={deleting}>Cancel</Button>
          <Button color="error" variant="contained" onClick={confirmDelete} disabled={deleting}>{deleting ? 'Deleting…' : 'Delete'}</Button>
        </DialogActions>
      </Dialog>

      <EntityAnalyticsDrawer
        open={Boolean(analyticsEntity)}
        onClose={() => setAnalyticsEntity(null)}
        entityType={analyticsEntity?.type}
        entityId={analyticsEntity?.id}
        title={analyticsEntity?.title}
      />
      <CatalogVideoPreviewDialog
        open={Boolean(previewItem)}
        item={previewItem}
        onClose={() => setPreviewItem(null)}
      />
    </DashboardContent>
  );
}
