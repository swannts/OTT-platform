import { createAsyncThunk, createSlice } from '@reduxjs/toolkit';
import { mediaApi } from 'src/features/media/media.api';
import { attachAsyncCases, createResourceState, extractApiError } from '../utils';

export const fetchMediaOverview = createAsyncThunk(
  'media/fetchOverview',
  async (_, { rejectWithValue }) => {
    try {
      return await mediaApi.overview();
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load media overview.'));
    }
  }
);

export const fetchMediaAssets = createAsyncThunk(
  'media/fetchAssets',
  async (params, { rejectWithValue }) => {
    try {
      return await mediaApi.list(params);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load media assets.'));
    }
  }
);

export const fetchMediaAssetDetail = createAsyncThunk(
  'media/fetchAssetDetail',
  async (assetId, { rejectWithValue }) => {
    try {
      return await mediaApi.show(assetId);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load media asset details.'));
    }
  }
);

export const fetchMediaProcessingJobs = createAsyncThunk(
  'media/fetchProcessingJobs',
  async (params, { rejectWithValue }) => {
    try {
      return await mediaApi.processingJobs(params);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load media processing jobs.'));
    }
  }
);

export const fetchMediaQualityQueue = createAsyncThunk(
  'media/fetchQualityQueue',
  async (params = {}, { rejectWithValue }) => {
    try {
      return await mediaApi.list({
        quality_status: 'awaiting_manual_review',
        sort: 'created_at',
        sort_dir: 'asc',
        ...params,
      });
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load media quality queue.'));
    }
  }
);

export const fetchMediaStorage = createAsyncThunk(
  'media/fetchStorage',
  async (_, { rejectWithValue }) => {
    try {
      return await mediaApi.storage();
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load media storage metrics.'));
    }
  }
);

export const fetchMediaProviders = createAsyncThunk(
  'media/fetchProviders',
  async (_, { rejectWithValue }) => {
    try {
      return await mediaApi.providerStatus();
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load media provider status.'));
    }
  }
);

export const fetchMediaArchive = createAsyncThunk(
  'media/fetchArchive',
  async (params, { rejectWithValue }) => {
    try {
      return await mediaApi.archived(params);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load archived media assets.'));
    }
  }
);

export const fetchMediaReplacements = createAsyncThunk(
  'media/fetchReplacements',
  async (params, { rejectWithValue }) => {
    try {
      return await mediaApi.fetchReplacementRequests(params);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load media replacement requests.'));
    }
  }
);

export const fetchMediaAnalytics = createAsyncThunk(
  'media/fetchAnalytics',
  async (_, { rejectWithValue }) => {
    try {
      return await mediaApi.fetchMediaAnalytics();
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load media analytics.'));
    }
  }
);

const initialState = {
  overview: createResourceState(null),
  assets: createResourceState(null),
  assetDetail: createResourceState(null),
  processingJobs: createResourceState(null),
  qualityQueue: createResourceState(null),
  storage: createResourceState(null),
  providers: createResourceState(null),
  archive: createResourceState(null),
  replacements: createResourceState(null),
  analytics: createResourceState(null),
};

const mediaSlice = createSlice({
  name: 'media',
  initialState,
  reducers: {
    clearMediaErrors(state) {
      Object.keys(initialState).forEach((key) => {
        state[key].error = '';
      });
    },
    resetMedia() {
      return initialState;
    },
  },
  extraReducers: (builder) => {
    attachAsyncCases(builder, fetchMediaOverview, 'overview');
    attachAsyncCases(builder, fetchMediaAssets, 'assets');
    attachAsyncCases(builder, fetchMediaAssetDetail, 'assetDetail');
    attachAsyncCases(builder, fetchMediaProcessingJobs, 'processingJobs');
    attachAsyncCases(builder, fetchMediaQualityQueue, 'qualityQueue');
    attachAsyncCases(builder, fetchMediaStorage, 'storage');
    attachAsyncCases(builder, fetchMediaProviders, 'providers');
    attachAsyncCases(builder, fetchMediaArchive, 'archive');
    attachAsyncCases(builder, fetchMediaReplacements, 'replacements');
    attachAsyncCases(builder, fetchMediaAnalytics, 'analytics');
  },
});

export const { clearMediaErrors, resetMedia } = mediaSlice.actions;
export const selectMedia = (state) => state.media;

export default mediaSlice.reducer;
