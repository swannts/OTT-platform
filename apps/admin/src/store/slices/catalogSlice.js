import { createAsyncThunk, createSlice } from '@reduxjs/toolkit';
import { catalogApi } from 'src/features/catalog/catalog.api';
import { mediaApi } from 'src/features/media/media.api';
import { rbacApi } from 'src/features/rbac/api/rbac.api';
import { videoCatalogApi } from 'src/features/videos/videoCatalog.api';
import { attachAsyncCases, createResourceState, extractApiError } from '../utils';

export const fetchEntertainments = createAsyncThunk(
  'catalog/fetchEntertainments',
  async (params, { rejectWithValue }) => {
    try {
      return await catalogApi.listEntertainments(params);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load entertainments.'));
    }
  }
);

export const fetchSeasons = createAsyncThunk(
  'catalog/fetchSeasons',
  async (params, { rejectWithValue }) => {
    try {
      return await catalogApi.listSeasons(params);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load seasons.'));
    }
  }
);

export const fetchEpisodes = createAsyncThunk(
  'catalog/fetchEpisodes',
  async (params, { rejectWithValue }) => {
    try {
      return await catalogApi.listEpisodes(params);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load episodes.'));
    }
  }
);

export const fetchGenres = createAsyncThunk(
  'catalog/fetchGenres',
  async (params, { rejectWithValue }) => {
    try {
      return await catalogApi.listGenres(params);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load genres.'));
    }
  }
);

export const fetchCastCrew = createAsyncThunk(
  'catalog/fetchCastCrew',
  async (params, { rejectWithValue }) => {
    try {
      return await catalogApi.listCastCrew(params);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load cast and crew.'));
    }
  }
);

export const fetchImportRuns = createAsyncThunk(
  'catalog/fetchImportRuns',
  async (params, { rejectWithValue }) => {
    try {
      return await catalogApi.listImports(params);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load catalog import runs.'));
    }
  }
);

export const fetchVideos = createAsyncThunk(
  'catalog/fetchVideos',
  async (params, { rejectWithValue }) => {
    try {
      return await videoCatalogApi.list(params);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load videos.'));
    }
  }
);

export const fetchReleaseCalendar = createAsyncThunk(
  'catalog/fetchReleaseCalendar',
  async (params, { rejectWithValue }) => {
    try {
      return await rbacApi.contentReleaseCalendar(params);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'The release calendar could not be loaded.'));
    }
  }
);

export const fetchCatalogMediaPreview = createAsyncThunk(
  'catalog/fetchMediaPreview',
  async (assetId, { rejectWithValue }) => {
    try {
      return await mediaApi.preview(assetId);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'A protected preview could not be loaded.'));
    }
  }
);

export const fetchCatalogSubscriptionPlans = createAsyncThunk(
  'catalog/fetchSubscriptionPlans',
  async (_, { rejectWithValue }) => {
    try {
      return await rbacApi.subscriptionsOverview();
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load subscription plans.'));
    }
  }
);

export const fetchCatalogShowOptions = createAsyncThunk(
  'catalog/fetchShowOptions',
  async (params, { rejectWithValue }) => {
    try {
      return await catalogApi.listEntertainments(params);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load show options.'));
    }
  }
);

export const fetchCatalogGenreOptions = createAsyncThunk(
  'catalog/fetchGenreOptions',
  async (params, { rejectWithValue }) => {
    try {
      return await catalogApi.listGenres(params);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load genre options.'));
    }
  }
);

export const fetchCatalogCastCrewOptions = createAsyncThunk(
  'catalog/fetchCastCrewOptions',
  async (params, { rejectWithValue }) => {
    try {
      return await catalogApi.listCastCrew(params);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load cast and crew options.'));
    }
  }
);

export const fetchCatalogMediaAssets = createAsyncThunk(
  'catalog/fetchMediaAssets',
  async (params, { rejectWithValue }) => {
    try {
      return await catalogApi.listMediaAssets(params);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load media assets.'));
    }
  }
);

export const fetchCatalogSeasonOptions = createAsyncThunk(
  'catalog/fetchSeasonOptions',
  async (params, { rejectWithValue }) => {
    try {
      return await catalogApi.listSeasons(params);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load season options.'));
    }
  }
);

export const checkContentDuplicates = createAsyncThunk(
  'catalog/checkContentDuplicates',
  async (params, { rejectWithValue }) => {
    try {
      return await rbacApi.contentDuplicates(params);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Possible duplicate titles could not be checked.'));
    }
  }
);

export const fetchEntertainmentDetail = createAsyncThunk(
  'catalog/fetchEntertainmentDetail',
  async (id, { rejectWithValue }) => {
    try {
      return await catalogApi.getEntertainment(id);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Could not load catalog metadata for editing.'));
    }
  }
);

export const uploadCatalogArtwork = createAsyncThunk(
  'catalog/uploadArtwork',
  async (file, { rejectWithValue }) => {
    try {
      return await videoCatalogApi.uploadArtwork(file);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'The artwork image could not be uploaded.'));
    }
  }
);

export const createEntertainment = createAsyncThunk(
  'catalog/createEntertainment',
  async (payload, { rejectWithValue }) => {
    try {
      return await catalogApi.createEntertainment(payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Could not save catalog item.'));
    }
  }
);

export const updateEntertainment = createAsyncThunk(
  'catalog/updateEntertainment',
  async ({ id, payload }, { rejectWithValue }) => {
    try {
      return await catalogApi.updateEntertainment(id, payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Could not save catalog item.'));
    }
  }
);

export const deleteEntertainment = createAsyncThunk(
  'catalog/deleteEntertainment',
  async (id, { rejectWithValue }) => {
    try {
      return await catalogApi.deleteEntertainment(id);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Could not delete item.'));
    }
  }
);

export const submitCatalogContent = createAsyncThunk(
  'catalog/submitContent',
  async ({ id, payload }, { rejectWithValue }) => {
    try {
      return await rbacApi.submitContent(id, payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Could not submit item for review.'));
    }
  }
);

export const createSeason = createAsyncThunk(
  'catalog/createSeason',
  async (payload, { rejectWithValue }) => {
    try {
      return await catalogApi.createSeason(payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Could not save season.'));
    }
  }
);

export const updateSeason = createAsyncThunk(
  'catalog/updateSeason',
  async ({ id, payload }, { rejectWithValue }) => {
    try {
      return await catalogApi.updateSeason(id, payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Could not save season.'));
    }
  }
);

export const deleteSeason = createAsyncThunk(
  'catalog/deleteSeason',
  async (id, { rejectWithValue }) => {
    try {
      return await catalogApi.deleteSeason(id);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Could not delete item.'));
    }
  }
);

export const createEpisode = createAsyncThunk(
  'catalog/createEpisode',
  async (payload, { rejectWithValue }) => {
    try {
      return await catalogApi.createEpisode(payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Could not save episode.'));
    }
  }
);

export const updateEpisode = createAsyncThunk(
  'catalog/updateEpisode',
  async ({ id, payload }, { rejectWithValue }) => {
    try {
      return await catalogApi.updateEpisode(id, payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Could not save episode.'));
    }
  }
);

export const deleteEpisode = createAsyncThunk(
  'catalog/deleteEpisode',
  async (id, { rejectWithValue }) => {
    try {
      return await catalogApi.deleteEpisode(id);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Could not delete item.'));
    }
  }
);

export const createGenre = createAsyncThunk(
  'catalog/createGenre',
  async (payload, { rejectWithValue }) => {
    try {
      return await catalogApi.createGenre(payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Could not save genre.'));
    }
  }
);

export const updateGenre = createAsyncThunk(
  'catalog/updateGenre',
  async ({ id, payload }, { rejectWithValue }) => {
    try {
      return await catalogApi.updateGenre(id, payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Could not save genre.'));
    }
  }
);

export const deleteGenre = createAsyncThunk(
  'catalog/deleteGenre',
  async (id, { rejectWithValue }) => {
    try {
      return await catalogApi.deleteGenre(id);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Could not delete item.'));
    }
  }
);

export const createCastCrew = createAsyncThunk(
  'catalog/createCastCrew',
  async (payload, { rejectWithValue }) => {
    try {
      return await catalogApi.createCastCrew(payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Could not save cast/crew member.'));
    }
  }
);

export const updateCastCrew = createAsyncThunk(
  'catalog/updateCastCrew',
  async ({ id, payload }, { rejectWithValue }) => {
    try {
      return await catalogApi.updateCastCrew(id, payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Could not save cast/crew member.'));
    }
  }
);

export const deleteCastCrew = createAsyncThunk(
  'catalog/deleteCastCrew',
  async (id, { rejectWithValue }) => {
    try {
      return await catalogApi.deleteCastCrew(id);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Could not delete item.'));
    }
  }
);

export const bulkImportCatalog = createAsyncThunk(
  'catalog/bulkImport',
  async ({ entity, file, castType }, { rejectWithValue }) => {
    try {
      return await catalogApi.bulkImport(entity, file, castType);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Bulk import upload failed.'));
    }
  }
);

export const retryCatalogImport = createAsyncThunk(
  'catalog/retryImport',
  async ({ id, reason }, { rejectWithValue }) => {
    try {
      return await catalogApi.retryImport(id, reason);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Could not retry the catalog import.'));
    }
  }
);

export const fetchVideoGenres = createAsyncThunk(
  'catalog/fetchVideoGenres',
  async (params, { rejectWithValue }) => {
    try {
      return await videoCatalogApi.listGenres(params);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load video genres.'));
    }
  }
);

export const fetchVideoMediaAssets = createAsyncThunk(
  'catalog/fetchVideoMediaAssets',
  async (params, { rejectWithValue }) => {
    try {
      return await videoCatalogApi.listMediaAssets(params);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load video media assets.'));
    }
  }
);

export const createVideo = createAsyncThunk(
  'catalog/createVideo',
  async (payload, { rejectWithValue }) => {
    try {
      return await videoCatalogApi.create(payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'The video draft could not be saved.'));
    }
  }
);

export const updateVideo = createAsyncThunk(
  'catalog/updateVideo',
  async ({ id, payload }, { rejectWithValue }) => {
    try {
      return await videoCatalogApi.update(id, payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'The video draft could not be saved.'));
    }
  }
);

export const deleteVideo = createAsyncThunk(
  'catalog/deleteVideo',
  async (id, { rejectWithValue }) => {
    try {
      return await videoCatalogApi.delete(id);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'This video could not be deleted. It may be published or awaiting review.'));
    }
  }
);

const initialState = {
  entertainments: createResourceState(null),
  seasons: createResourceState(null),
  episodes: createResourceState(null),
  genres: createResourceState(null),
  castCrew: createResourceState(null),
  importRuns: createResourceState(null),
  videos: createResourceState(null),
  releaseCalendar: createResourceState(null),
};

const catalogSlice = createSlice({
  name: 'catalog',
  initialState,
  reducers: {
    clearCatalogErrors(state) {
      Object.keys(initialState).forEach((key) => {
        state[key].error = '';
      });
    },
    resetCatalog() {
      return initialState;
    },
  },
  extraReducers: (builder) => {
    attachAsyncCases(builder, fetchEntertainments, 'entertainments');
    attachAsyncCases(builder, fetchSeasons, 'seasons');
    attachAsyncCases(builder, fetchEpisodes, 'episodes');
    attachAsyncCases(builder, fetchGenres, 'genres');
    attachAsyncCases(builder, fetchCastCrew, 'castCrew');
    attachAsyncCases(builder, fetchImportRuns, 'importRuns');
    attachAsyncCases(builder, fetchVideos, 'videos');
    attachAsyncCases(builder, fetchReleaseCalendar, 'releaseCalendar');
  },
});

export const { clearCatalogErrors, resetCatalog } = catalogSlice.actions;
export const selectCatalog = (state) => state.catalog;

export default catalogSlice.reducer;
