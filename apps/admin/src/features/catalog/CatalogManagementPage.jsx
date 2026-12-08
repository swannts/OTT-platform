'use client';

import { useCallback, useEffect, useState } from 'react';
import { useUrlTabs } from 'src/hooks/use-url-tabs';

import Alert from '@mui/material/Alert';
import Autocomplete from '@mui/material/Autocomplete';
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
import FormControl from '@mui/material/FormControl';
import FormControlLabel from '@mui/material/FormControlLabel';
import Grid from '@mui/material/Grid';
import InputLabel from '@mui/material/InputLabel';
import MenuItem from '@mui/material/MenuItem';
import Select from '@mui/material/Select';
import Skeleton from '@mui/material/Skeleton';
import Stack from '@mui/material/Stack';
import Switch from '@mui/material/Switch';
import Tab from '@mui/material/Tab';
import Tabs from '@mui/material/Tabs';
import Table from '@mui/material/Table';
import TableBody from '@mui/material/TableBody';
import TableCell from '@mui/material/TableCell';
import TableContainer from '@mui/material/TableContainer';
import TableHead from '@mui/material/TableHead';
import TablePagination from '@mui/material/TablePagination';
import TableRow from '@mui/material/TableRow';
import TextField from '@mui/material/TextField';
import Typography from '@mui/material/Typography';

import { DashboardContent } from 'src/layouts/dashboard';
import { Iconify } from 'src/components/iconify';
import { useAuthContext } from 'src/auth/hooks';
import { hasPermission } from 'src/features/rbac/permissions';
import { rbacApi } from 'src/features/rbac/api/rbac.api';
import { RbacPageHeader } from 'src/features/rbac/components/RbacPageHeader';
import { catalogApi } from './catalog.api';

const humanize = (value) => String(value || '—').replaceAll('_', ' ').replace(/\b\w/g, (letter) => letter.toUpperCase());

const firstError = (error, fallback) => {
  const errors = error?.response?.data?.errors;
  return (errors && Object.values(errors).flat()[0]) || error?.response?.data?.message || fallback;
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
  genre_ids: [],
  talent_ids: [],
};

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
  { value: 'genres', label: 'Genres' },
];

export function CatalogManagementPage() {
  const { user } = useAuthContext();
  const canView = hasPermission(user, 'content.view');
  const canCreate = hasPermission(user, 'content.create');
  const canUpdate = hasPermission(user, 'content.update');
  const canDelete = hasPermission(user, 'content.delete');
  const canSubmit = hasPermission(user, 'content.submit');
  const canAttachMedia = hasPermission(user, 'media.view') && hasPermission(user, 'media.update');

  const CATALOG_TABS = ['movies-shows', 'seasons-episodes', 'genres', 'cast-crew', 'bulk-import'];
  const { value: tab, onChange: handleTabChange } = useUrlTabs(CATALOG_TABS, 'movies-shows');
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');
  const [plans, setPlans] = useState([]);
  const [mediaAssets, setMediaAssets] = useState([]);
  const [genreAssignmentOptions, setGenreAssignmentOptions] = useState([]);
  const [talentAssignmentOptions, setTalentAssignmentOptions] = useState([]);

  // Movies & TV Shows state
  const [entFilters, setEntFilters] = useState({ search: '', type: '', status: '' });
  const [entApplied, setEntApplied] = useState({});
  const [entRows, setEntRows] = useState([]);
  const [entMeta, setEntMeta] = useState({ total: 0 });
  const [entPage, setEntPage] = useState(0);
  const [entPageSize, setEntPageSize] = useState(25);
  const [entLoading, setEntLoading] = useState(false);
  const [entDialogOpen, setEntDialogOpen] = useState(false);
  const [editingEnt, setEditingEnt] = useState(null);
  const [entForm, setEntForm] = useState(emptyEntertainmentForm);
  const [entSaving, setEntSaving] = useState(false);
  const [entDuplicates, setEntDuplicates] = useState([]);
  const [entDuplicateError, setEntDuplicateError] = useState('');

  // Seasons & Episodes state
  const [showOptions, setShowOptions] = useState([]);
  const [seasonFilterShow, setSeasonFilterShow] = useState('');
  const [seasonRows, setSeasonRows] = useState([]);
  const [seasonLoading, setSeasonLoading] = useState(false);
  const [seasonDialogOpen, setSeasonDialogOpen] = useState(false);
  const [editingSeason, setEditingSeason] = useState(null);
  const [seasonForm, setSeasonForm] = useState(emptySeasonForm);
  const [seasonSaving, setSeasonSaving] = useState(false);

  const [episodeFilterShow, setEpisodeFilterShow] = useState('');
  const [episodeFilterSeason, setEpisodeFilterSeason] = useState('');
  const [episodeRows, setEpisodeRows] = useState([]);
  const [episodeMeta, setEpisodeMeta] = useState({ total: 0 });
  const [episodePage, setEpisodePage] = useState(0);
  const [episodeLoading, setEpisodeLoading] = useState(false);
  const [episodeDialogOpen, setEpisodeDialogOpen] = useState(false);
  const [editingEpisode, setEditingEpisode] = useState(null);
  const [episodeForm, setEpisodeForm] = useState(emptyEpisodeForm);
  const [episodeSaving, setEpisodeSaving] = useState(false);

  // Genres state
  const [genreSearch, setGenreSearch] = useState('');
  const [genreAppliedSearch, setGenreAppliedSearch] = useState('');
  const [genreRows, setGenreRows] = useState([]);
  const [genreMeta, setGenreMeta] = useState({ total: 0 });
  const [genrePage, setGenrePage] = useState(0);
  const [genreLoading, setGenreLoading] = useState(false);
  const [genreDialogOpen, setGenreDialogOpen] = useState(false);
  const [editingGenre, setEditingGenre] = useState(null);
  const [genreForm, setGenreForm] = useState(emptyGenreForm);
  const [genreSaving, setGenreSaving] = useState(false);

  // Cast & Crew state
  const [castFilters, setCastFilters] = useState({ search: '', type: '' });
  const [castApplied, setCastApplied] = useState({});
  const [castRows, setCastRows] = useState([]);
  const [castMeta, setCastMeta] = useState({ total: 0 });
  const [castPage, setCastPage] = useState(0);
  const [castLoading, setCastLoading] = useState(false);
  const [castDialogOpen, setCastDialogOpen] = useState(false);
  const [editingCast, setEditingCast] = useState(null);
  const [castForm, setCastForm] = useState(emptyCastCrewForm);
  const [castSaving, setCastSaving] = useState(false);

  // Shared delete confirmation state
  const [deleteState, setDeleteState] = useState(null);
  const [deleting, setDeleting] = useState(false);

  // Bulk import state
  const [importEntity, setImportEntity] = useState('movies');
  const [importCastType, setImportCastType] = useState('actor');
  const [importFile, setImportFile] = useState(null);
  const [importing, setImporting] = useState(false);
  const [importResult, setImportResult] = useState(null);
  const [importRuns, setImportRuns] = useState([]);
  const [importPage, setImportPage] = useState(0);
  const [importMeta, setImportMeta] = useState({ total: 0 });
  const [retryImportRun, setRetryImportRun] = useState(null);
  const [retryImportReason, setRetryImportReason] = useState('');
  const [retryingImport, setRetryingImport] = useState(false);

  useEffect(() => {
    if (!canView) return;
    rbacApi.subscriptionsOverview()
      .then((res) => setPlans(res?.data?.plans || []))
      .catch(() => setPlans([]));
    catalogApi.listEntertainments({ type: 'tvshow', per_page: 100 })
      .then((res) => setShowOptions(res?.data || []))
      .catch(() => setShowOptions([]));
    Promise.all([
      catalogApi.listGenres({ per_page: 100 }),
      catalogApi.listCastCrew({ per_page: 100 }),
    ]).then(([genres, talent]) => {
      setGenreAssignmentOptions(genres?.data || []);
      setTalentAssignmentOptions(talent?.data || []);
    }).catch(() => { setGenreAssignmentOptions([]); setTalentAssignmentOptions([]); });
    if (canAttachMedia) catalogApi.listMediaAssets({ status: 'ready', per_page: 100, sort: 'created_at', sort_dir: 'desc' })
      .then((res) => setMediaAssets((res?.data || []).filter((asset) => ['movie', 'episode', 'video', 'standalone_video'].includes(asset.category))))
      .catch(() => setMediaAssets([]));
  }, [canAttachMedia, canView]);

  const loadImportRuns = useCallback(async (page = importPage) => {
    const response = await catalogApi.listImports({ page: page + 1, per_page: 20 });
    setImportMeta(response.meta || { total: 0 });
    return response.data || [];
  }, [importPage]);

  useEffect(() => {
    if (tab !== 4) return undefined;

    let active = true;
    let timer;
    const refresh = async () => {
      try {
        const runs = await loadImportRuns();
        if (!active) return;
        setImportRuns(runs);
        if (runs.some((run) => ['queued', 'processing', 'retrying'].includes(run.status))) {
          timer = setTimeout(refresh, 5000);
        }
      } catch (cause) {
        if (active) setError(firstError(cause, 'Could not load import history.'));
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
    const title = entForm.name.trim();
    const titleBn = entForm.name_bn.trim();
    if (title.length < 3 && titleBn.length < 3) {
      setEntDuplicates([]);
      setEntDuplicateError('');
      return undefined;
    }

    setEntDuplicates([]);
    setEntDuplicateError('');
    let active = true;
    const timer = setTimeout(() => {
      rbacApi.contentDuplicates({
        content_type: 'entertainment',
        title: title.length >= 3 ? title : undefined,
        title_bn: titleBn.length >= 3 ? titleBn : undefined,
        exclude_id: editingEnt?.id,
      }).then((response) => {
        if (active) { setEntDuplicates(response.data || []); setEntDuplicateError(''); }
      }).catch((cause) => {
        if (active) { setEntDuplicates([]); setEntDuplicateError(firstError(cause, 'Possible duplicate titles could not be checked.')); }
      });
    }, 300);

    return () => { active = false; clearTimeout(timer); };
  }, [entDialogOpen, entForm.name, entForm.name_bn, editingEnt]);

  const loadEntertainments = useCallback(async () => {
    if (!canView) return;
    setEntLoading(true);
    try {
      const params = { ...entApplied, page: entPage + 1, per_page: entPageSize };
      const res = await catalogApi.listEntertainments(params);
      setEntRows(res.data || []);
      setEntMeta(res.meta || { total: 0 });
      setError('');
    } catch (cause) {
      setError(firstError(cause, 'Could not load movies and TV shows.'));
    } finally {
      setEntLoading(false);
    }
  }, [canView, entApplied, entPage, entPageSize]);

  const loadSeasons = useCallback(async () => {
    if (!canView) return;
    setSeasonLoading(true);
    try {
      const params = { per_page: 100, ...(seasonFilterShow ? { entertainment_id: seasonFilterShow } : {}) };
      const res = await catalogApi.listSeasons(params);
      setSeasonRows(res.data || []);
      setError('');
    } catch (cause) {
      setError(firstError(cause, 'Could not load seasons.'));
    } finally {
      setSeasonLoading(false);
    }
  }, [canView, seasonFilterShow]);

  const loadEpisodes = useCallback(async () => {
    if (!canView) return;
    setEpisodeLoading(true);
    try {
      const params = {
        page: episodePage + 1,
        per_page: 25,
        ...(episodeFilterShow ? { entertainment_id: episodeFilterShow } : {}),
        ...(episodeFilterSeason ? { season_id: episodeFilterSeason } : {}),
      };
      const res = await catalogApi.listEpisodes(params);
      setEpisodeRows(res.data || []);
      setEpisodeMeta(res.meta || { total: 0 });
      setError('');
    } catch (cause) {
      setError(firstError(cause, 'Could not load episodes.'));
    } finally {
      setEpisodeLoading(false);
    }
  }, [canView, episodeFilterSeason, episodeFilterShow, episodePage]);

  const loadGenres = useCallback(async () => {
    if (!canView) return;
    setGenreLoading(true);
    try {
      const params = { page: genrePage + 1, per_page: 25, ...(genreAppliedSearch ? { search: genreAppliedSearch } : {}) };
      const res = await catalogApi.listGenres(params);
      setGenreRows(res.data || []);
      setGenreMeta(res.meta || { total: 0 });
      setError('');
    } catch (cause) {
      setError(firstError(cause, 'Could not load genres.'));
    } finally {
      setGenreLoading(false);
    }
  }, [canView, genreAppliedSearch, genrePage]);

  const loadCastCrew = useCallback(async () => {
    if (!canView) return;
    setCastLoading(true);
    try {
      const params = { page: castPage + 1, per_page: 25, ...castApplied };
      const res = await catalogApi.listCastCrew(params);
      setCastRows(res.data || []);
      setCastMeta(res.meta || { total: 0 });
      setError('');
    } catch (cause) {
      setError(firstError(cause, 'Could not load cast and crew.'));
    } finally {
      setCastLoading(false);
    }
  }, [canView, castApplied, castPage]);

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
    setEntForm(emptyEntertainmentForm);
    setEntDialogOpen(true);
  };

  const openEditEnt = async (item) => {
    try {
      const detail = await catalogApi.getEntertainment(item.id);
      setGenreAssignmentOptions((current) => [...new Map([...current, ...(detail.genres || [])].map((option) => [option.id, option])).values()]);
      setTalentAssignmentOptions((current) => [...new Map([...current, ...(detail.talents || [])].map((option) => [option.id, option])).values()]);
      setEditingEnt(item);
      setEntForm({
        name: detail.name || '', name_bn: detail.name_bn || '', type: detail.type || 'movie',
        short_description: detail.short_description || '', description: detail.description || '', description_bn: detail.description_bn || '',
        poster_url: detail.poster_url || '', thumbnail_url: detail.thumbnail_url || '', media_asset_id: detail.media_asset_id || '',
        trailer_url: detail.trailer_url || '', duration: detail.duration || '', release_date: detail.release_date ? String(detail.release_date).slice(0, 10) : '',
        language: detail.language || '', movie_access: detail.movie_access || 'free', plan_id: detail.plan_id ?? '', price: detail.price ?? '',
        purchase_type: detail.purchase_type || 'rental', available_for: detail.available_for ?? '', access_duration: detail.access_duration ?? '',
        discount: detail.discount ?? '', IMDb_rating: detail.IMDb_rating ?? '', content_rating: detail.content_rating || '',
        is_restricted: Boolean(detail.is_restricted), genre_ids: detail.genre_ids || [], talent_ids: detail.talent_ids || [],
      });
      setEntDialogOpen(true);
    } catch (cause) { setError(firstError(cause, 'Could not load catalog metadata for editing.')); }
  };

  const saveEntertainment = async (event) => {
    event.preventDefault();
    setEntSaving(true);
    setError('');
    setNotice('');
    try {
      const { media_asset_id: selectedMediaAssetId, ...editableFields } = entForm;
      const payload = {
        ...editableFields,
        ...(canAttachMedia ? { media_asset_id: selectedMediaAssetId ? Number(selectedMediaAssetId) : null } : {}),
        genre_ids: entForm.genre_ids,
        talent_ids: entForm.talent_ids,
        plan_id: entForm.movie_access === 'paid' && entForm.plan_id ? Number(entForm.plan_id) : null,
        price: entForm.movie_access === 'pay-per-view' && entForm.price !== '' ? Number(entForm.price) : null,
        purchase_type: entForm.movie_access === 'pay-per-view' ? entForm.purchase_type : null,
        available_for: entForm.movie_access === 'pay-per-view' && entForm.available_for !== '' ? Number(entForm.available_for) : null,
        access_duration: entForm.movie_access === 'pay-per-view' && entForm.purchase_type === 'rental' && entForm.access_duration !== '' ? Number(entForm.access_duration) : null,
        discount: entForm.movie_access === 'pay-per-view' && entForm.discount !== '' ? Number(entForm.discount) : null,
        IMDb_rating: entForm.IMDb_rating !== '' ? Number(entForm.IMDb_rating) : null,
        release_date: entForm.release_date || null,
      };
      if (editingEnt) {
        await catalogApi.updateEntertainment(editingEnt.id, payload);
        setNotice('Catalog draft updated.');
      } else {
        await catalogApi.createEntertainment(payload);
        setNotice('Catalog draft created.');
      }
      setEntDialogOpen(false);
      await loadEntertainments();
      catalogApi.listEntertainments({ type: 'tvshow', per_page: 100 }).then((r) => setShowOptions(r?.data || [])).catch(() => {});
    } catch (cause) {
      setError(firstError(cause, 'Could not save catalog item.'));
    } finally {
      setEntSaving(false);
    }
  };

  const submitForReview = async (contentType, item) => {
    setError('');
    setNotice('');
    try {
      await rbacApi.submitContent(item.id, { content_type: contentType });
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
    setSeasonForm({ ...emptySeasonForm, entertainment_id: seasonFilterShow || showOptions[0]?.id || '' });
    setSeasonDialogOpen(true);
  };

  const openEditSeason = (season) => {
    setEditingSeason(season);
    setSeasonForm({
      name: season.name || '',
      entertainment_id: season.entertainment_id || '',
      season_number: season.season_number ?? '',
      short_desc: season.short_desc || '',
      description: season.description || '',
      poster_url: season.poster_url || '',
      status: Boolean(season.status),
    });
    setSeasonDialogOpen(true);
  };

  const saveSeason = async (event) => {
    event.preventDefault();
    setSeasonSaving(true);
    setError('');
    setNotice('');
    try {
      const payload = {
        ...seasonForm,
        season_number: seasonForm.season_number !== '' ? Number(seasonForm.season_number) : null,
      };
      if (editingSeason) {
        await catalogApi.updateSeason(editingSeason.id, payload);
        setNotice('Season updated.');
      } else {
        await catalogApi.createSeason(payload);
        setNotice('Season created.');
      }
      setSeasonDialogOpen(false);
      await loadSeasons();
    } catch (cause) {
      setError(firstError(cause, 'Could not save season.'));
    } finally {
      setSeasonSaving(false);
    }
  };

  // Episode handlers
  const openCreateEpisode = () => {
    setEditingEpisode(null);
    setEpisodeForm({
      ...emptyEpisodeForm,
      entertainment_id: episodeFilterShow || showOptions[0]?.id || '',
      season_id: episodeFilterSeason || seasonRows[0]?.id || '',
    });
    setEpisodeDialogOpen(true);
  };

  const openEditEpisode = (ep) => {
    setEditingEpisode(ep);
    setEpisodeForm({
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

  const saveEpisode = async (event) => {
    event.preventDefault();
    setEpisodeSaving(true);
    setError('');
    setNotice('');
    try {
      const { media_asset_id: selectedMediaAssetId, ...editableFields } = episodeForm;
      const payload = {
        ...editableFields,
        ...(canAttachMedia ? { media_asset_id: selectedMediaAssetId ? Number(selectedMediaAssetId) : null } : {}),
        episode_number: episodeForm.episode_number !== '' ? Number(episodeForm.episode_number) : null,
        plan_id: episodeForm.access === 'paid' && episodeForm.plan_id ? Number(episodeForm.plan_id) : null,
        price: episodeForm.access === 'pay-per-view' && episodeForm.price !== '' ? Number(episodeForm.price) : null,
        purchase_type: episodeForm.access === 'pay-per-view' ? episodeForm.purchase_type : null,
        available_for: episodeForm.access === 'pay-per-view' && episodeForm.available_for !== '' ? Number(episodeForm.available_for) : null,
        access_duration: episodeForm.access === 'pay-per-view' && episodeForm.purchase_type === 'rental' && episodeForm.access_duration !== '' ? Number(episodeForm.access_duration) : null,
        discount: episodeForm.access === 'pay-per-view' && episodeForm.discount !== '' ? Number(episodeForm.discount) : null,
        IMDb_rating: episodeForm.IMDb_rating !== '' ? Number(episodeForm.IMDb_rating) : null,
        release_date: episodeForm.release_date || null,
      };
      if (editingEpisode) {
        await catalogApi.updateEpisode(editingEpisode.id, payload);
        setNotice('Episode draft updated.');
      } else {
        await catalogApi.createEpisode(payload);
        setNotice('Episode draft created.');
      }
      setEpisodeDialogOpen(false);
      await loadEpisodes();
    } catch (cause) {
      setError(firstError(cause, 'Could not save episode.'));
    } finally {
      setEpisodeSaving(false);
    }
  };

  // Genre handlers
  const openCreateGenre = () => {
    setEditingGenre(null);
    setGenreForm(emptyGenreForm);
    setGenreDialogOpen(true);
  };

  const openEditGenre = (genre) => {
    setEditingGenre(genre);
    setGenreForm({
      name: genre.name || '',
      name_bn: genre.name_bn || '',
      slug: genre.slug || '',
      file_url: genre.file_url || '',
      description: genre.description || '',
      status: Boolean(genre.status),
    });
    setGenreDialogOpen(true);
  };

  const saveGenre = async (event) => {
    event.preventDefault();
    setGenreSaving(true);
    setError('');
    setNotice('');
    try {
      const payload = { ...genreForm, slug: genreForm.slug.trim() || undefined };
      if (editingGenre) {
        await catalogApi.updateGenre(editingGenre.id, payload);
        setNotice('Genre updated.');
      } else {
        await catalogApi.createGenre(payload);
        setNotice('Genre created.');
      }
      setGenreDialogOpen(false);
      await loadGenres();
    } catch (cause) {
      setError(firstError(cause, 'Could not save genre.'));
    } finally {
      setGenreSaving(false);
    }
  };

  // Cast & Crew handlers
  const openCreateCast = () => {
    setEditingCast(null);
    setCastForm(emptyCastCrewForm);
    setCastDialogOpen(true);
  };

  const openEditCast = (member) => {
    setEditingCast(member);
    setCastForm({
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

  const saveCastCrew = async (event) => {
    event.preventDefault();
    setCastSaving(true);
    setError('');
    setNotice('');
    try {
      const payload = { ...castForm, dob: castForm.dob || null };
      if (editingCast) {
        await catalogApi.updateCastCrew(editingCast.id, payload);
        setNotice('Cast/crew member updated.');
      } else {
        await catalogApi.createCastCrew(payload);
        setNotice('Cast/crew member created.');
      }
      setCastDialogOpen(false);
      await loadCastCrew();
    } catch (cause) {
      setError(firstError(cause, 'Could not save cast/crew member.'));
    } finally {
      setCastSaving(false);
    }
  };

  // Delete handler
  const confirmDelete = async () => {
    if (!deleteState) return;
    setDeleting(true);
    setError('');
    setNotice('');
    try {
      const { kind, item } = deleteState;
      if (kind === 'entertainment') {
        await catalogApi.deleteEntertainment(item.id);
        await loadEntertainments();
      } else if (kind === 'season') {
        await catalogApi.deleteSeason(item.id);
        await loadSeasons();
      } else if (kind === 'episode') {
        await catalogApi.deleteEpisode(item.id);
        await loadEpisodes();
      } else if (kind === 'genre') {
        await catalogApi.deleteGenre(item.id);
        await loadGenres();
      } else if (kind === 'cast_crew') {
        await catalogApi.deleteCastCrew(item.id);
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
  const handleBulkImport = async (event) => {
    event.preventDefault();
    if (!importFile) return;
    setImporting(true);
    setError('');
    setNotice('');
    setImportResult(null);
    try {
      const res = await catalogApi.bulkImport(importEntity, importFile, importCastType);
      const result = res.data || res;
      setImportResult(result);
      setImportPage(0);
      setImportRuns(await loadImportRuns(0));
      setImportFile(null);
      setNotice(`Bulk import ${humanize(result.status)} for ${humanize(importEntity)}.`);
    } catch (cause) {
      setError(firstError(cause, 'Bulk import upload failed.'));
    } finally {
      setImporting(false);
    }
  };

  const submitImportRetry = async () => {
    if (!retryImportRun || retryImportReason.trim().length < 10) return;
    setRetryingImport(true);
    setError('');
    try {
      const result = await catalogApi.retryImport(retryImportRun.id, retryImportReason.trim());
      setNotice(result.status === 'dispatch_unknown'
        ? 'Queue delivery is still uncertain. Check the run history before retrying again.'
        : 'Import retry was queued.');
      setRetryImportRun(null);
      setRetryImportReason('');
      setImportRuns(await loadImportRuns(importPage));
    } catch (cause) {
      setError(firstError(cause, 'Could not retry the catalog import.'));
    } finally {
      setRetryingImport(false);
    }
  };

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

      <Stack spacing={2.5}>
        {error && <Alert severity="error" onClose={() => setError('')}>{error}</Alert>}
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
            <Card component="form" onSubmit={(e) => { e.preventDefault(); setEntPage(0); setEntApplied(Object.fromEntries(Object.entries(entFilters).filter(([, v]) => v !== ''))); }}>
              <CardContent>
                <Stack direction={{ xs: 'column', md: 'row' }} spacing={1.5} alignItems={{ md: 'center' }}>
                  <TextField
                    size="small"
                    label="Search title or slug"
                    value={entFilters.search}
                    onChange={(e) => setEntFilters({ ...entFilters, search: e.target.value })}
                    sx={{ flex: 1 }}
                  />
                  <FormControl size="small" sx={{ minWidth: 140 }}>
                    <InputLabel>Type</InputLabel>
                    <Select label="Type" value={entFilters.type} onChange={(e) => setEntFilters({ ...entFilters, type: e.target.value })}>
                      <MenuItem value="">All types</MenuItem>
                      <MenuItem value="movie">Movie</MenuItem>
                      <MenuItem value="tvshow">TV Show</MenuItem>
                    </Select>
                  </FormControl>
                  <FormControl size="small" sx={{ minWidth: 140 }}>
                    <InputLabel>Status</InputLabel>
                    <Select label="Status" value={entFilters.status} onChange={(e) => setEntFilters({ ...entFilters, status: e.target.value })}>
                      <MenuItem value="">All statuses</MenuItem>
                      <MenuItem value="draft">Draft</MenuItem>
                      <MenuItem value="published">Published</MenuItem>
                    </Select>
                  </FormControl>
                  <Button type="submit" variant="outlined">Search</Button>
                  {canCreate && <Button variant="contained" onClick={openCreateEnt}>New movie / show</Button>}
                </Stack>
              </CardContent>
            </Card>

            {entLoading ? <Skeleton height={240} variant="rounded" /> : (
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
                      {entRows.map((item, index) => {
                        const isDraft = item.status === 'draft' || item.status === false || item.status === 0;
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
                                <Chip size="small" color={!isDraft ? 'success' : 'default'} label={isDraft ? 'Draft' : 'Published'} />
                                {item.review_status && <Chip size="small" variant="outlined" label={humanize(item.review_status)} />}
                              </Stack>
                            </TableCell>
                            <TableCell align="right">
                              <Stack direction="row" justifyContent="flex-end" spacing={0.5}>
                                {isDraft && !locked && canUpdate && <Button size="small" onClick={() => openEditEnt(item)}>Edit</Button>}
                                {isDraft && !locked && canSubmit && <Button size="small" variant="outlined" onClick={() => submitForReview('entertainment', item)}>Submit</Button>}
                                {isDraft && !locked && canDelete && <Button size="small" color="error" onClick={() => setDeleteState({ kind: 'entertainment', item })}>Delete</Button>}
                              </Stack>
                            </TableCell>
                          </TableRow>
                        );
                      })}
                      {!entRows.length && <TableRow><TableCell colSpan={6} align="center">No movies or TV shows found.</TableCell></TableRow>}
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
            )}
          </Stack>
        )}

        {tab === 'seasons-episodes' && (
          <Stack spacing={3}>
            <Card>
              <CardContent>
                <Stack direction={{ xs: 'column', sm: 'row' }} justifyContent="space-between" alignItems={{ sm: 'center' }} spacing={1.5} sx={{ mb: 2 }}>
                  <Typography variant="h6">Seasons</Typography>
                  <Stack direction="row" spacing={1}>
                    <FormControl size="small" sx={{ minWidth: 200 }}>
                      <InputLabel>Filter by TV show</InputLabel>
                      <Select label="Filter by TV show" value={seasonFilterShow} onChange={(e) => setSeasonFilterShow(e.target.value)}>
                        <MenuItem value="">All TV shows</MenuItem>
                        {showOptions.map((show) => <MenuItem key={show.id} value={show.id}>{show.name}</MenuItem>)}
                      </Select>
                    </FormControl>
                    {canCreate && <Button variant="contained" onClick={openCreateSeason}>New season</Button>}
                  </Stack>
                </Stack>
                {seasonLoading ? <Skeleton height={160} variant="rounded" /> : (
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
                        {seasonRows.map((season, index) => (
                          <TableRow key={season.public_id || `season-${season.id}-${index}`} hover>
                            <TableCell><Typography variant="subtitle2">{season.name}</Typography><Typography variant="caption" color="text.secondary">ID {season.id}</Typography></TableCell>
                            <TableCell>{season.entertainment?.name || season.entertainment_id}</TableCell>
                            <TableCell>{season.season_number ?? '—'}</TableCell>
                            <TableCell><Chip size="small" color={season.status ? 'success' : 'default'} label={season.status ? 'Published' : 'Draft'} /></TableCell>
                            <TableCell align="right">
                              <Stack direction="row" justifyContent="flex-end" spacing={0.5}>
                                {canUpdate && <Button size="small" onClick={() => openEditSeason(season)}>Edit</Button>}
                                {canDelete && <Button size="small" color="error" onClick={() => setDeleteState({ kind: 'season', item: season })}>Delete</Button>}
                              </Stack>
                            </TableCell>
                          </TableRow>
                        ))}
                        {!seasonRows.length && <TableRow><TableCell colSpan={5} align="center">No seasons found.</TableCell></TableRow>}
                      </TableBody>
                    </Table>
                  </TableContainer>
                )}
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
                  <Stack direction="row" spacing={1} flexWrap="wrap" useFlexGap>
                    <FormControl size="small" sx={{ minWidth: 180 }}>
                      <InputLabel>TV Show</InputLabel>
                      <Select label="TV Show" value={episodeFilterShow} onChange={(e) => { setEpisodeFilterShow(e.target.value); setEpisodePage(0); }}>
                        <MenuItem value="">All TV shows</MenuItem>
                        {showOptions.map((show) => <MenuItem key={show.id} value={show.id}>{show.name}</MenuItem>)}
                      </Select>
                    </FormControl>
                    <FormControl size="small" sx={{ minWidth: 160 }}>
                      <InputLabel>Season</InputLabel>
                      <Select label="Season" value={episodeFilterSeason} onChange={(e) => { setEpisodeFilterSeason(e.target.value); setEpisodePage(0); }}>
                        <MenuItem value="">All seasons</MenuItem>
                        {seasonRows.map((s) => <MenuItem key={s.id} value={s.id}>{s.name}</MenuItem>)}
                      </Select>
                    </FormControl>
                    {canCreate && <Button variant="contained" onClick={openCreateEpisode}>New episode</Button>}
                  </Stack>
                </Stack>
                {episodeLoading ? <Skeleton height={180} variant="rounded" /> : (
                  <>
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
                                    <Chip size="small" color={!isDraft ? 'success' : 'default'} label={isDraft ? 'Draft' : 'Published'} />
                                    {ep.review_status && <Chip size="small" variant="outlined" label={humanize(ep.review_status)} />}
                                  </Stack>
                                </TableCell>
                                <TableCell align="right">
                                  <Stack direction="row" justifyContent="flex-end" spacing={0.5}>
                                    {isDraft && !locked && canUpdate && <Button size="small" onClick={() => openEditEpisode(ep)}>Edit</Button>}
                                    {isDraft && !locked && canSubmit && <Button size="small" variant="outlined" onClick={() => submitForReview('episode', ep)}>Submit</Button>}
                                    {isDraft && !locked && canDelete && <Button size="small" color="error" onClick={() => setDeleteState({ kind: 'episode', item: ep })}>Delete</Button>}
                                  </Stack>
                                </TableCell>
                              </TableRow>
                            );
                          })}
                          {!episodeRows.length && <TableRow><TableCell colSpan={5} align="center">No episodes found.</TableCell></TableRow>}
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
                  </>
                )}
              </CardContent>
            </Card>
          </Stack>
        )}

        {tab === 'genres' && (
          <Stack spacing={2}>
            <Card component="form" onSubmit={(e) => { e.preventDefault(); setGenrePage(0); setGenreAppliedSearch(genreSearch.trim()); }}>
              <CardContent>
                <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1.5} alignItems={{ sm: 'center' }}>
                  <TextField size="small" label="Search genres" value={genreSearch} onChange={(e) => setGenreSearch(e.target.value)} sx={{ flex: 1 }} />
                  <Button type="submit" variant="outlined">Search</Button>
                  {canCreate && <Button variant="contained" onClick={openCreateGenre}>New genre</Button>}
                </Stack>
              </CardContent>
            </Card>

            {genreLoading ? <Skeleton height={200} variant="rounded" /> : (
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
                      {genreRows.map((genre) => (
                        <TableRow key={genre.id} hover>
                          <TableCell><Typography variant="subtitle2">{genre.name}</Typography>{genre.name_bn && <Typography variant="caption" color="text.secondary">{genre.name_bn}</Typography>}</TableCell>
                          <TableCell>{genre.slug}</TableCell>
                          <TableCell><Chip size="small" color={genre.status ? 'success' : 'default'} label={genre.status ? 'Active' : 'Inactive'} /></TableCell>
                          <TableCell align="right">
                            <Stack direction="row" justifyContent="flex-end" spacing={0.5}>
                              {canUpdate && <Button size="small" onClick={() => openEditGenre(genre)}>Edit</Button>}
                              {canDelete && <Button size="small" color="error" onClick={() => setDeleteState({ kind: 'genre', item: genre })}>Delete</Button>}
                            </Stack>
                          </TableCell>
                        </TableRow>
                      ))}
                      {!genreRows.length && <TableRow><TableCell colSpan={4} align="center">No genres found.</TableCell></TableRow>}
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
            )}
          </Stack>
        )}

        {tab === 'cast-crew' && (
          <Stack spacing={2}>
            <Card component="form" onSubmit={(e) => { e.preventDefault(); setCastPage(0); setCastApplied(Object.fromEntries(Object.entries(castFilters).filter(([, v]) => v !== ''))); }}>
              <CardContent>
                <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1.5} alignItems={{ sm: 'center' }}>
                  <TextField size="small" label="Search cast & crew" value={castFilters.search} onChange={(e) => setCastFilters({ ...castFilters, search: e.target.value })} sx={{ flex: 1 }} />
                  <FormControl size="small" sx={{ minWidth: 140 }}>
                    <InputLabel>Role</InputLabel>
                    <Select label="Role" value={castFilters.type} onChange={(e) => setCastFilters({ ...castFilters, type: e.target.value })}>
                      <MenuItem value="">All roles</MenuItem>
                      <MenuItem value="actor">Actor</MenuItem>
                      <MenuItem value="director">Director</MenuItem>
                    </Select>
                  </FormControl>
                  <Button type="submit" variant="outlined">Search</Button>
                  {canCreate && <Button variant="contained" onClick={openCreateCast}>New person</Button>}
                </Stack>
              </CardContent>
            </Card>

            {castLoading ? <Skeleton height={200} variant="rounded" /> : (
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
                          <TableCell><Chip size="small" color={member.status ? 'success' : 'default'} label={member.status ? 'Active' : 'Inactive'} /></TableCell>
                          <TableCell align="right">
                            <Stack direction="row" justifyContent="flex-end" spacing={0.5}>
                              {canUpdate && <Button size="small" onClick={() => openEditCast(member)}>Edit</Button>}
                              {canDelete && <Button size="small" color="error" onClick={() => setDeleteState({ kind: 'cast_crew', item: member })}>Delete</Button>}
                            </Stack>
                          </TableCell>
                        </TableRow>
                      ))}
                      {!castRows.length && <TableRow><TableCell colSpan={5} align="center">No cast or crew members found.</TableCell></TableRow>}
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
            )}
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
              <Box component="form" onSubmit={handleBulkImport}>
                <Stack spacing={2} maxWidth={520}>
                  <FormControl fullWidth size="small">
                    <InputLabel>Entity type</InputLabel>
                    <Select label="Entity type" value={importEntity} onChange={(e) => setImportEntity(e.target.value)}>
                      {IMPORT_ENTITIES.map((opt) => <MenuItem key={opt.value} value={opt.value}>{opt.label}</MenuItem>)}
                    </Select>
                  </FormControl>
                  {importEntity === 'cast_crew' && (
                    <FormControl fullWidth size="small">
                      <InputLabel>Cast & crew role</InputLabel>
                      <Select label="Cast & crew role" value={importCastType} onChange={(e) => setImportCastType(e.target.value)}>
                        <MenuItem value="actor">Actor</MenuItem>
                        <MenuItem value="director">Director</MenuItem>
                      </Select>
                    </FormControl>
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
              </Box>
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
                          <TableCell><Chip size="small" label={humanize(run.status)} color={run.status === 'finished' ? 'success' : run.status === 'failed' ? 'error' : ['retrying', 'dispatch_unknown'].includes(run.status) ? 'warning' : 'default'} /></TableCell>
                          <TableCell>{run.attempts} / 3</TableCell>
                          <TableCell>{run.manual_retry_count || 0}</TableCell>
                          <TableCell>{run.total_rows == null ? '—' : `${run.successful_rows ?? 0} / ${run.total_rows} succeeded · ${run.failed_rows ?? 0} failed`}</TableCell>
                          <TableCell>{run.queued_at ? new Date(run.queued_at).toLocaleString() : '—'}</TableCell>
                          <TableCell>{run.started_at ? new Date(run.started_at).toLocaleString() : '—'}</TableCell>
                          <TableCell>{run.finished_at ? new Date(run.finished_at).toLocaleString() : '—'}</TableCell>
                          <TableCell>{run.error_code || '—'}</TableCell>
                          <TableCell>{canCreate && ['failed', 'dispatch_unknown'].includes(run.status) && <Button size="small" disabled={retryingImport} onClick={() => { setRetryImportRun(run); setRetryImportReason(''); }}>{run.status === 'failed' ? 'Retry import' : 'Retry dispatch'}</Button>}</TableCell>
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
      <Dialog open={entDialogOpen} onClose={() => !entSaving && setEntDialogOpen(false)} fullWidth maxWidth="md">
        <Box component="form" onSubmit={saveEntertainment}>
          <DialogTitle>{editingEnt ? 'Edit catalog draft' : 'New movie or TV show draft'}</DialogTitle>
          <DialogContent>
            <Grid container spacing={1.5} sx={{ pt: 1 }}>
              <Grid item xs={12} md={6}><TextField required fullWidth label="Title" value={entForm.name} onChange={(e) => setEntForm({ ...entForm, name: e.target.value })} /></Grid>
              <Grid item xs={12} md={6}><TextField fullWidth label="Title in Bangla" value={entForm.name_bn} onChange={(e) => setEntForm({ ...entForm, name_bn: e.target.value })} /></Grid>
              {entDuplicateError && <Grid item xs={12}><Alert severity="info">{entDuplicateError}</Alert></Grid>}
              {entDuplicates.length > 0 && <Grid item xs={12}><Alert severity="warning"><Stack spacing={0.5}><Typography variant="subtitle2">Possible matching catalog titles</Typography>{entDuplicates.map((match) => <Typography key={`${match.content_type}:${match.id}`} variant="body2">{match.name}{match.name_bn ? ` · ${match.name_bn}` : ''} — {humanize(match.type || match.content_type)} · {match.status ? 'Published' : 'Draft'} · {match.content_type} #{match.id}</Typography>)}<Typography variant="caption">Check these records before saving. This advisory does not block legitimate titles or replace editorial review.</Typography></Stack></Alert></Grid>}
              <Grid item xs={12} md={4}>
                <FormControl fullWidth required>
                  <InputLabel>Type</InputLabel>
                  <Select label="Type" value={entForm.type} onChange={(e) => setEntForm({ ...entForm, type: e.target.value })}>
                    <MenuItem value="movie">Movie</MenuItem>
                    <MenuItem value="tvshow">TV Show</MenuItem>
                  </Select>
                </FormControl>
              </Grid>
              <Grid item xs={6} md={4}><TextField fullWidth label="Language" value={entForm.language} onChange={(e) => setEntForm({ ...entForm, language: e.target.value })} /></Grid>
              <Grid item xs={6} md={4}><TextField fullWidth type="date" label="Release date" InputLabelProps={{ shrink: true }} value={entForm.release_date} onChange={(e) => setEntForm({ ...entForm, release_date: e.target.value })} /></Grid>
              <Grid item xs={12}><TextField fullWidth label="Short description" multiline minRows={2} value={entForm.short_description} onChange={(e) => setEntForm({ ...entForm, short_description: e.target.value })} /></Grid>
              <Grid item xs={12} md={6}><TextField fullWidth label="Description" multiline minRows={3} value={entForm.description} onChange={(e) => setEntForm({ ...entForm, description: e.target.value })} /></Grid>
              <Grid item xs={12} md={6}><TextField fullWidth label="Description in Bangla" multiline minRows={3} value={entForm.description_bn} onChange={(e) => setEntForm({ ...entForm, description_bn: e.target.value })} /></Grid>
              <Grid item xs={12} md={6}><Autocomplete multiple options={genreAssignmentOptions} getOptionDisabled={(option) => !option.status} getOptionLabel={(option) => option.name_bn ? `${option.name} / ${option.name_bn}` : option.name} value={genreAssignmentOptions.filter((option) => entForm.genre_ids.includes(option.id))} onChange={(_event, values) => setEntForm({ ...entForm, genre_ids: values.map((value) => value.id) })} renderInput={(params) => <TextField {...params} label="Genres" placeholder="Select genres" />} /></Grid>
              <Grid item xs={12} md={6}><Autocomplete multiple options={talentAssignmentOptions} getOptionDisabled={(option) => !option.status} getOptionLabel={(option) => `${option.name}${option.type ? ` · ${humanize(option.type)}` : ''}`} value={talentAssignmentOptions.filter((option) => entForm.talent_ids.includes(option.id))} onChange={(_event, values) => setEntForm({ ...entForm, talent_ids: values.map((value) => value.id) })} renderInput={(params) => <TextField {...params} label="Cast and crew" placeholder="Select people" />} /></Grid>
              <Grid item xs={12} md={4}><TextField fullWidth label="Poster URL" value={entForm.poster_url} onChange={(e) => setEntForm({ ...entForm, poster_url: e.target.value })} /></Grid>
              <Grid item xs={12} md={4}><TextField fullWidth label="Thumbnail URL" value={entForm.thumbnail_url} onChange={(e) => setEntForm({ ...entForm, thumbnail_url: e.target.value })} /></Grid>
              {canAttachMedia && <Grid item xs={12} md={4}><FormControl fullWidth><InputLabel>Source media asset</InputLabel><Select label="Source media asset" value={entForm.media_asset_id} onChange={(e) => setEntForm({ ...entForm, media_asset_id: e.target.value })}><MenuItem value="">No source asset</MenuItem>{entForm.media_asset_id && !mediaAssets.some((asset) => String(asset.id) === String(entForm.media_asset_id)) && <MenuItem value={String(entForm.media_asset_id)}>Currently linked asset #{entForm.media_asset_id}</MenuItem>}{mediaAssets.map((asset) => <MenuItem key={asset.id} value={String(asset.id)}>{asset.display_name || asset.original_name} · #{asset.id}</MenuItem>)}</Select></FormControl></Grid>}
              <Grid item xs={12} md={4}><TextField fullWidth label="Trailer URL" value={entForm.trailer_url} onChange={(e) => setEntForm({ ...entForm, trailer_url: e.target.value })} /></Grid>
              <Grid item xs={6} md={4}><TextField fullWidth label="Duration" placeholder="01:45:00" value={entForm.duration} onChange={(e) => setEntForm({ ...entForm, duration: e.target.value })} /></Grid>
              <Grid item xs={6} md={4}><TextField fullWidth type="number" label="IMDb rating" inputProps={{ min: 0, max: 10, step: '0.1' }} value={entForm.IMDb_rating} onChange={(e) => setEntForm({ ...entForm, IMDb_rating: e.target.value })} /></Grid>
              <Grid item xs={12} md={4}><TextField fullWidth label="Content rating" value={entForm.content_rating} onChange={(e) => setEntForm({ ...entForm, content_rating: e.target.value })} /></Grid>
              <Grid item xs={12} md={4}>
                <FormControl fullWidth required>
                  <InputLabel>Access</InputLabel>
                  <Select label="Access" value={entForm.movie_access} onChange={(e) => setEntForm({ ...entForm, movie_access: e.target.value })}>
                    <MenuItem value="free">Free</MenuItem>
                    <MenuItem value="paid">Subscription plan</MenuItem>
                    <MenuItem value="pay-per-view">Pay per view</MenuItem>
                  </Select>
                </FormControl>
              </Grid>
              {entForm.movie_access === 'paid' && (
                <Grid item xs={12} md={4}>
                  <FormControl fullWidth required>
                    <InputLabel>Subscription plan</InputLabel>
                    <Select label="Subscription plan" value={entForm.plan_id} onChange={(e) => setEntForm({ ...entForm, plan_id: e.target.value })}>
                      <MenuItem value="">Choose plan</MenuItem>
                      {plans.map((p) => <MenuItem key={p.id} value={p.id}>{p.name} · Level {p.level}</MenuItem>)}
                    </Select>
                  </FormControl>
                </Grid>
              )}
              {entForm.movie_access === 'pay-per-view' && (
                <>
                  <Grid item xs={6} md={4}>
                    <FormControl fullWidth required>
                      <InputLabel>Purchase type</InputLabel>
                      <Select label="Purchase type" value={entForm.purchase_type} onChange={(e) => setEntForm({ ...entForm, purchase_type: e.target.value })}>
                        <MenuItem value="rental">Rental</MenuItem>
                        <MenuItem value="onetime">One-time</MenuItem>
                      </Select>
                    </FormControl>
                  </Grid>
                  <Grid item xs={6} md={4}><TextField fullWidth required type="number" label="Price" inputProps={{ min: 0, step: '0.01' }} value={entForm.price} onChange={(e) => setEntForm({ ...entForm, price: e.target.value })} /></Grid>
                  <Grid item xs={6} md={4}><TextField fullWidth required type="number" label="Available for (days)" inputProps={{ min: 1, max: 3650 }} value={entForm.available_for} onChange={(e) => setEntForm({ ...entForm, available_for: e.target.value })} /></Grid>
                  {entForm.purchase_type === 'rental' && (
                    <Grid item xs={6} md={4}><TextField fullWidth required type="number" label="Rental access (days)" inputProps={{ min: 1, max: 3650 }} value={entForm.access_duration} onChange={(e) => setEntForm({ ...entForm, access_duration: e.target.value })} /></Grid>
                  )}
                  <Grid item xs={6} md={4}><TextField fullWidth type="number" label="Discount (%)" inputProps={{ min: 0, max: 99, step: '0.01' }} value={entForm.discount} onChange={(e) => setEntForm({ ...entForm, discount: e.target.value })} /></Grid>
                </>
              )}
              <Grid item xs={12}>
                <FormControlLabel
                  control={<Switch checked={Boolean(entForm.is_restricted)} onChange={(e) => setEntForm({ ...entForm, is_restricted: e.target.checked })} />}
                  label="Restrict from child profiles"
                />
              </Grid>
            </Grid>
          </DialogContent>
          <DialogActions sx={{ px: 3, pb: 2.5 }}>
            <Button onClick={() => setEntDialogOpen(false)} disabled={entSaving}>Cancel</Button>
            <Button type="submit" variant="contained" disabled={entSaving}>{entSaving ? 'Saving…' : 'Save'}</Button>
          </DialogActions>
        </Box>
      </Dialog>

      {/* Season Create/Edit Dialog */}
      <Dialog open={seasonDialogOpen} onClose={() => !seasonSaving && setSeasonDialogOpen(false)} fullWidth maxWidth="sm">
        <Box component="form" onSubmit={saveSeason}>
          <DialogTitle>{editingSeason ? 'Edit season' : 'New season'}</DialogTitle>
          <DialogContent>
            <Stack spacing={2} sx={{ pt: 1 }}>
              <FormControl fullWidth required>
                <InputLabel>TV Show</InputLabel>
                <Select label="TV Show" value={seasonForm.entertainment_id} onChange={(e) => setSeasonForm({ ...seasonForm, entertainment_id: e.target.value })}>
                  {showOptions.map((show) => <MenuItem key={show.id} value={show.id}>{show.name}</MenuItem>)}
                </Select>
              </FormControl>
              <TextField required fullWidth label="Season name" value={seasonForm.name} onChange={(e) => setSeasonForm({ ...seasonForm, name: e.target.value })} />
              <TextField type="number" fullWidth label="Season number" inputProps={{ min: 1 }} value={seasonForm.season_number} onChange={(e) => setSeasonForm({ ...seasonForm, season_number: e.target.value })} />
              <TextField fullWidth label="Poster URL" value={seasonForm.poster_url} onChange={(e) => setSeasonForm({ ...seasonForm, poster_url: e.target.value })} />
              <TextField fullWidth label="Short description" multiline minRows={2} value={seasonForm.short_desc} onChange={(e) => setSeasonForm({ ...seasonForm, short_desc: e.target.value })} />
              <TextField fullWidth label="Description" multiline minRows={3} value={seasonForm.description} onChange={(e) => setSeasonForm({ ...seasonForm, description: e.target.value })} />
              <FormControlLabel control={<Switch checked={Boolean(seasonForm.status)} onChange={(e) => setSeasonForm({ ...seasonForm, status: e.target.checked })} />} label="Published" />
            </Stack>
          </DialogContent>
          <DialogActions sx={{ px: 3, pb: 2.5 }}>
            <Button onClick={() => setSeasonDialogOpen(false)} disabled={seasonSaving}>Cancel</Button>
            <Button type="submit" variant="contained" disabled={seasonSaving}>{seasonSaving ? 'Saving…' : 'Save'}</Button>
          </DialogActions>
        </Box>
      </Dialog>

      {/* Episode Create/Edit Dialog */}
      <Dialog open={episodeDialogOpen} onClose={() => !episodeSaving && setEpisodeDialogOpen(false)} fullWidth maxWidth="md">
        <Box component="form" onSubmit={saveEpisode}>
          <DialogTitle>{editingEpisode ? 'Edit episode draft' : 'New episode draft'}</DialogTitle>
          <DialogContent>
            <Grid container spacing={1.5} sx={{ pt: 1 }}>
              <Grid item xs={12} md={6}>
                <FormControl fullWidth required>
                  <InputLabel>TV Show</InputLabel>
                  <Select label="TV Show" value={episodeForm.entertainment_id} onChange={(e) => setEpisodeForm({ ...episodeForm, entertainment_id: e.target.value })}>
                    {showOptions.map((show) => <MenuItem key={show.id} value={show.id}>{show.name}</MenuItem>)}
                  </Select>
                </FormControl>
              </Grid>
              <Grid item xs={12} md={6}>
                <FormControl fullWidth required>
                  <InputLabel>Season</InputLabel>
                  <Select label="Season" value={episodeForm.season_id} onChange={(e) => setEpisodeForm({ ...episodeForm, season_id: e.target.value })}>
                    {seasonRows.map((s) => <MenuItem key={s.id} value={s.id}>{s.name}</MenuItem>)}
                  </Select>
                </FormControl>
              </Grid>
              <Grid item xs={12} md={6}><TextField required fullWidth label="Episode title" value={episodeForm.name} onChange={(e) => setEpisodeForm({ ...episodeForm, name: e.target.value })} /></Grid>
              <Grid item xs={12} md={6}><TextField fullWidth label="Title in Bangla" value={episodeForm.name_bn} onChange={(e) => setEpisodeForm({ ...episodeForm, name_bn: e.target.value })} /></Grid>
              <Grid item xs={6} md={4}><TextField fullWidth type="number" label="Episode number" inputProps={{ min: 1 }} value={episodeForm.episode_number} onChange={(e) => setEpisodeForm({ ...episodeForm, episode_number: e.target.value })} /></Grid>
              <Grid item xs={6} md={4}><TextField fullWidth label="Duration" placeholder="00:45:00" value={episodeForm.duration} onChange={(e) => setEpisodeForm({ ...episodeForm, duration: e.target.value })} /></Grid>
              <Grid item xs={12} md={4}><TextField fullWidth type="date" label="Release date" InputLabelProps={{ shrink: true }} value={episodeForm.release_date} onChange={(e) => setEpisodeForm({ ...episodeForm, release_date: e.target.value })} /></Grid>
              <Grid item xs={12}><TextField fullWidth label="Poster URL" value={episodeForm.poster_url} onChange={(e) => setEpisodeForm({ ...episodeForm, poster_url: e.target.value })} /></Grid>
              {canAttachMedia && <Grid item xs={12}><FormControl fullWidth><InputLabel>Source media asset</InputLabel><Select label="Source media asset" value={episodeForm.media_asset_id} onChange={(e) => setEpisodeForm({ ...episodeForm, media_asset_id: e.target.value })}><MenuItem value="">No source asset</MenuItem>{episodeForm.media_asset_id && !mediaAssets.some((asset) => String(asset.id) === String(episodeForm.media_asset_id)) && <MenuItem value={String(episodeForm.media_asset_id)}>Currently linked asset #{episodeForm.media_asset_id}</MenuItem>}{mediaAssets.map((asset) => <MenuItem key={asset.id} value={String(asset.id)}>{asset.display_name || asset.original_name} · #{asset.id}</MenuItem>)}</Select></FormControl></Grid>}
              <Grid item xs={12}><TextField fullWidth label="Short description" multiline minRows={2} value={episodeForm.short_desc} onChange={(e) => setEpisodeForm({ ...episodeForm, short_desc: e.target.value })} /></Grid>
              <Grid item xs={12}><TextField fullWidth label="Description" multiline minRows={3} value={episodeForm.description} onChange={(e) => setEpisodeForm({ ...episodeForm, description: e.target.value })} /></Grid>
              <Grid item xs={12} md={4}>
                <FormControl fullWidth required>
                  <InputLabel>Access</InputLabel>
                  <Select label="Access" value={episodeForm.access} onChange={(e) => setEpisodeForm({ ...episodeForm, access: e.target.value })}>
                    <MenuItem value="free">Free</MenuItem>
                    <MenuItem value="paid">Subscription plan</MenuItem>
                    <MenuItem value="pay-per-view">Pay per view</MenuItem>
                  </Select>
                </FormControl>
              </Grid>
              {episodeForm.access === 'paid' && (
                <Grid item xs={12} md={4}>
                  <FormControl fullWidth required>
                    <InputLabel>Subscription plan</InputLabel>
                    <Select label="Subscription plan" value={episodeForm.plan_id} onChange={(e) => setEpisodeForm({ ...episodeForm, plan_id: e.target.value })}>
                      <MenuItem value="">Choose plan</MenuItem>
                      {plans.map((p) => <MenuItem key={p.id} value={p.id}>{p.name} · Level {p.level}</MenuItem>)}
                    </Select>
                  </FormControl>
                </Grid>
              )}
              {episodeForm.access === 'pay-per-view' && (
                <>
                  <Grid item xs={6} md={4}>
                    <FormControl fullWidth required>
                      <InputLabel>Purchase type</InputLabel>
                      <Select label="Purchase type" value={episodeForm.purchase_type} onChange={(e) => setEpisodeForm({ ...episodeForm, purchase_type: e.target.value })}>
                        <MenuItem value="rental">Rental</MenuItem>
                        <MenuItem value="onetime">One-time</MenuItem>
                      </Select>
                    </FormControl>
                  </Grid>
                  <Grid item xs={6} md={4}><TextField fullWidth required type="number" label="Price" inputProps={{ min: 0, step: '0.01' }} value={episodeForm.price} onChange={(e) => setEpisodeForm({ ...episodeForm, price: e.target.value })} /></Grid>
                  <Grid item xs={6} md={4}><TextField fullWidth required type="number" label="Available for (days)" inputProps={{ min: 1, max: 3650 }} value={episodeForm.available_for} onChange={(e) => setEpisodeForm({ ...episodeForm, available_for: e.target.value })} /></Grid>
                  {episodeForm.purchase_type === 'rental' && (
                    <Grid item xs={6} md={4}><TextField fullWidth required type="number" label="Rental access (days)" inputProps={{ min: 1, max: 3650 }} value={episodeForm.access_duration} onChange={(e) => setEpisodeForm({ ...episodeForm, access_duration: e.target.value })} /></Grid>
                  )}
                </>
              )}
            </Grid>
          </DialogContent>
          <DialogActions sx={{ px: 3, pb: 2.5 }}>
            <Button onClick={() => setEpisodeDialogOpen(false)} disabled={episodeSaving}>Cancel</Button>
            <Button type="submit" variant="contained" disabled={episodeSaving}>{episodeSaving ? 'Saving…' : 'Save'}</Button>
          </DialogActions>
        </Box>
      </Dialog>

      {/* Genre Create/Edit Dialog */}
      <Dialog open={genreDialogOpen} onClose={() => !genreSaving && setGenreDialogOpen(false)} fullWidth maxWidth="sm">
        <Box component="form" onSubmit={saveGenre}>
          <DialogTitle>{editingGenre ? 'Edit genre' : 'New genre'}</DialogTitle>
          <DialogContent>
            <Stack spacing={2} sx={{ pt: 1 }}>
              <TextField required fullWidth label="Name" value={genreForm.name} onChange={(e) => setGenreForm({ ...genreForm, name: e.target.value })} />
              <TextField fullWidth label="Name in Bangla" value={genreForm.name_bn} onChange={(e) => setGenreForm({ ...genreForm, name_bn: e.target.value })} />
              <TextField fullWidth label="Slug (optional)" value={genreForm.slug} onChange={(e) => setGenreForm({ ...genreForm, slug: e.target.value })} />
              <TextField fullWidth label="Image URL" value={genreForm.file_url} onChange={(e) => setGenreForm({ ...genreForm, file_url: e.target.value })} />
              <TextField fullWidth label="Description" multiline minRows={2} value={genreForm.description} onChange={(e) => setGenreForm({ ...genreForm, description: e.target.value })} />
              <FormControlLabel control={<Switch checked={Boolean(genreForm.status)} onChange={(e) => setGenreForm({ ...genreForm, status: e.target.checked })} />} label="Active" />
            </Stack>
          </DialogContent>
          <DialogActions sx={{ px: 3, pb: 2.5 }}>
            <Button onClick={() => setGenreDialogOpen(false)} disabled={genreSaving}>Cancel</Button>
            <Button type="submit" variant="contained" disabled={genreSaving}>{genreSaving ? 'Saving…' : 'Save'}</Button>
          </DialogActions>
        </Box>
      </Dialog>

      {/* Cast & Crew Create/Edit Dialog */}
      <Dialog open={castDialogOpen} onClose={() => !castSaving && setCastDialogOpen(false)} fullWidth maxWidth="sm">
        <Box component="form" onSubmit={saveCastCrew}>
          <DialogTitle>{editingCast ? 'Edit cast / crew member' : 'New cast / crew member'}</DialogTitle>
          <DialogContent>
            <Stack spacing={2} sx={{ pt: 1 }}>
              <TextField required fullWidth label="Name" value={castForm.name} onChange={(e) => setCastForm({ ...castForm, name: e.target.value })} />
              <FormControl fullWidth required>
                <InputLabel>Role</InputLabel>
                <Select label="Role" value={castForm.type} onChange={(e) => setCastForm({ ...castForm, type: e.target.value })}>
                  <MenuItem value="actor">Actor</MenuItem>
                  <MenuItem value="director">Director</MenuItem>
                </Select>
              </FormControl>
              <TextField fullWidth label="Designation" value={castForm.designation} onChange={(e) => setCastForm({ ...castForm, designation: e.target.value })} />
              <TextField fullWidth label="Place of birth" value={castForm.place_of_birth} onChange={(e) => setCastForm({ ...castForm, place_of_birth: e.target.value })} />
              <TextField fullWidth type="date" label="Date of birth" InputLabelProps={{ shrink: true }} value={castForm.dob} onChange={(e) => setCastForm({ ...castForm, dob: e.target.value })} />
              <TextField fullWidth label="TMDB ID" value={castForm.tmdb_id} onChange={(e) => setCastForm({ ...castForm, tmdb_id: e.target.value })} />
              <TextField fullWidth label="Photo URL" value={castForm.file_url} onChange={(e) => setCastForm({ ...castForm, file_url: e.target.value })} />
              <TextField fullWidth label="Bio" multiline minRows={3} value={castForm.bio} onChange={(e) => setCastForm({ ...castForm, bio: e.target.value })} />
              <FormControlLabel control={<Switch checked={Boolean(castForm.status)} onChange={(e) => setCastForm({ ...castForm, status: e.target.checked })} />} label="Active" />
            </Stack>
          </DialogContent>
          <DialogActions sx={{ px: 3, pb: 2.5 }}>
            <Button onClick={() => setCastDialogOpen(false)} disabled={castSaving}>Cancel</Button>
            <Button type="submit" variant="contained" disabled={castSaving}>{castSaving ? 'Saving…' : 'Save'}</Button>
          </DialogActions>
        </Box>
      </Dialog>

      {/* Audited catalog import retry dialog */}
      <Dialog open={Boolean(retryImportRun)} onClose={() => !retryingImport && setRetryImportRun(null)} fullWidth maxWidth="sm">
        <DialogTitle>{retryImportRun?.status === 'failed' ? 'Retry failed import' : 'Reconcile queue delivery'}</DialogTitle>
        <DialogContent>
          <Stack spacing={2} sx={{ pt: 1 }}>
            <Alert severity="warning">
              {retryImportRun?.status === 'failed'
                ? 'This retries the entire source file. The importer may already have written some catalog rows; review the catalog first. The retry and reason will be audited.'
                : 'The original queue request may have been accepted. Retrying uses the same run record and its claim lock, preventing two queue deliveries from owning the same run.'}
            </Alert>
            <TextField
              required
              fullWidth
              multiline
              minRows={2}
              label="Reason for retry"
              value={retryImportReason}
              onChange={(event) => setRetryImportReason(event.target.value)}
              inputProps={{ maxLength: 500 }}
              helperText={`${retryImportReason.trim().length}/500 · enter at least 10 characters`}
            />
          </Stack>
        </DialogContent>
        <DialogActions sx={{ px: 3, pb: 2.5 }}>
          <Button onClick={() => setRetryImportRun(null)} disabled={retryingImport}>Cancel</Button>
          <Button variant="contained" onClick={submitImportRetry} disabled={retryingImport || retryImportReason.trim().length < 10}>
            {retryingImport ? 'Submitting…' : 'Confirm retry'}
          </Button>
        </DialogActions>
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
    </DashboardContent>
  );
}
