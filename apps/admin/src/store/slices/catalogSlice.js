import { createAsyncThunk, createSlice } from '@reduxjs/toolkit';
import { catalogApi } from 'src/features/catalog/catalog.api';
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
