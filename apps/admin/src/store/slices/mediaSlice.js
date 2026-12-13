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

export const fetchMediaSavedSearches = createAsyncThunk(
  'media/fetchSavedSearches',
  async (_, { rejectWithValue }) => {
    try {
      return await mediaApi.savedSearches();
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load saved searches.'));
    }
  }
);

export const createMediaSavedSearch = createAsyncThunk(
  'media/createSavedSearch',
  async (payload, { rejectWithValue }) => {
    try {
      return await mediaApi.createSavedSearch(payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to save search.'));
    }
  }
);

export const setMediaSavedSearchSharing = createAsyncThunk(
  'media/setSavedSearchSharing',
  async ({ id, isShared }, { rejectWithValue }) => {
    try {
      return await mediaApi.setSavedSearchSharing(id, isShared);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to update saved search sharing.'));
    }
  }
);

export const deleteMediaSavedSearch = createAsyncThunk(
  'media/deleteSavedSearch',
  async (id, { rejectWithValue }) => {
    try {
      return await mediaApi.deleteSavedSearch(id);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to delete saved search.'));
    }
  }
);

export const archiveMediaAsset = createAsyncThunk(
  'media/archiveAsset',
  async ({ id, reason = '' }, { rejectWithValue }) => {
    try {
      return await mediaApi.archive(id, reason);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to archive media asset.'));
    }
  }
);

export const retryMediaAsset = createAsyncThunk(
  'media/retryAsset',
  async (id, { rejectWithValue }) => {
    try {
      return await mediaApi.retry(id);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to retry media processing.'));
    }
  }
);

export const cancelMediaJob = createAsyncThunk(
  'media/cancelJob',
  async (id, { rejectWithValue }) => {
    try {
      return await mediaApi.cancelJob(id);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to cancel processing job.'));
    }
  }
);

export const updateMediaJobPriority = createAsyncThunk(
  'media/updateJobPriority',
  async ({ id, priority }, { rejectWithValue }) => {
    try {
      return await mediaApi.updateJobPriority(id, priority);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to update job priority.'));
    }
  }
);

export const fetchMediaQuality = createAsyncThunk(
  'media/fetchQuality',
  async (id, { rejectWithValue }) => {
    try {
      return await mediaApi.quality(id);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load media quality report.'));
    }
  }
);

export const fetchMediaPreview = createAsyncThunk(
  'media/fetchPreview',
  async (id, { rejectWithValue }) => {
    try {
      return await mediaApi.preview(id);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load media preview.'));
    }
  }
);

export const reviewMediaQuality = createAsyncThunk(
  'media/reviewQuality',
  async ({ id, payload }, { rejectWithValue }) => {
    try {
      return await mediaApi.reviewQuality(id, payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to submit quality review.'));
    }
  }
);

export const restoreMediaAsset = createAsyncThunk(
  'media/restoreAsset',
  async (id, { rejectWithValue }) => {
    try {
      return await mediaApi.restore(id);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to restore media asset.'));
    }
  }
);

export const approveMediaReplacement = createAsyncThunk(
  'media/approveReplacement',
  async (id, { rejectWithValue }) => {
    try {
      return await mediaApi.approveReplacement(id);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to approve replacement request.'));
    }
  }
);

export const rejectMediaReplacement = createAsyncThunk(
  'media/rejectReplacement',
  async ({ id, reason }, { rejectWithValue }) => {
    try {
      return await mediaApi.rejectReplacement(id, reason);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to reject replacement request.'));
    }
  }
);

export const fetchMediaArtwork = createAsyncThunk(
  'media/fetchArtwork',
  async (params, { rejectWithValue }) => {
    try {
      return await mediaApi.fetchArtwork(params);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load media artwork.'));
    }
  }
);

export const uploadMediaArtwork = createAsyncThunk(
  'media/uploadArtwork',
  async (body, { rejectWithValue }) => {
    try {
      return await mediaApi.uploadArtwork(body);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to upload artwork.'));
    }
  }
);

export const fetchMediaOrphans = createAsyncThunk(
  'media/fetchOrphans',
  async (_, { rejectWithValue }) => {
    try {
      return await mediaApi.fetchOrphans();
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to scan for orphan files.'));
    }
  }
);

export const cleanMediaOrphans = createAsyncThunk(
  'media/cleanOrphans',
  async (dryRun, { rejectWithValue }) => {
    try {
      return await mediaApi.cleanOrphans(dryRun);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to clean orphan files.'));
    }
  }
);

export const probeMediaProvider = createAsyncThunk(
  'media/probeProvider',
  async (provider, { rejectWithValue }) => {
    try {
      return await mediaApi.probeProvider(provider);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to probe media provider.'));
    }
  }
);

export const fetchMediaUploadBatches = createAsyncThunk(
  'media/fetchUploadBatches',
  async (params, { rejectWithValue }) => {
    try {
      return await mediaApi.uploadBatches(params);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load upload batches.'));
    }
  }
);

export const beginMediaUpload = createAsyncThunk(
  'media/beginUpload',
  async (payload, { rejectWithValue }) => {
    try {
      return await mediaApi.beginUpload(payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to start upload session.'));
    }
  }
);

export const cancelMediaUpload = createAsyncThunk(
  'media/cancelUpload',
  async (sessionId, { rejectWithValue }) => {
    try {
      return await mediaApi.cancelUpload(sessionId);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to cancel upload session.'));
    }
  }
);

export const completeMediaUpload = createAsyncThunk(
  'media/completeUpload',
  async (sessionId, { rejectWithValue }) => {
    try {
      return await mediaApi.completeUpload(sessionId);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to complete upload session.'));
    }
  }
);

export const uploadMediaChunk = createAsyncThunk(
  'media/uploadChunk',
  async ({ sessionId, index, body }, { rejectWithValue }) => {
    try {
      return await mediaApi.uploadChunk(sessionId, index, body);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to upload chunk.'));
    }
  }
);

export const failMediaUploadBatchItem = createAsyncThunk(
  'media/failUploadBatchItem',
  async ({ batchId, itemId }, { rejectWithValue }) => {
    try {
      return await mediaApi.failUploadBatchItem(batchId, itemId);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to mark upload batch item failed.'));
    }
  }
);

export const createMediaUploadBatch = createAsyncThunk(
  'media/createUploadBatch',
  async (items, { rejectWithValue }) => {
    try {
      return await mediaApi.createUploadBatch(items);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to create upload batch.'));
    }
  }
);

export const cancelMediaUploadBatchItem = createAsyncThunk(
  'media/cancelUploadBatchItem',
  async ({ batchId, itemId }, { rejectWithValue }) => {
    try {
      return await mediaApi.cancelUploadBatchItem(batchId, itemId);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to cancel upload batch item.'));
    }
  }
);

export const fetchMediaVersions = createAsyncThunk(
  'media/fetchVersions',
  async (assetId, { rejectWithValue }) => {
    try {
      return await mediaApi.versions(assetId);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load media versions.'));
    }
  }
);

export const fetchMediaRenditions = createAsyncThunk(
  'media/fetchRenditions',
  async (assetId, { rejectWithValue }) => {
    try {
      return await mediaApi.fetchRenditions(assetId);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load media renditions.'));
    }
  }
);

export const fetchMediaAssetHistory = createAsyncThunk(
  'media/fetchAssetHistory',
  async (assetId, { rejectWithValue }) => {
    try {
      return await mediaApi.fetchAssetHistory(assetId);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load media asset history.'));
    }
  }
);

export const fetchMediaContentOptions = createAsyncThunk(
  'media/fetchContentOptions',
  async (search, { rejectWithValue }) => {
    try {
      return await mediaApi.contentOptions(search);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load content options.'));
    }
  }
);

export const attachMediaToContent = createAsyncThunk(
  'media/attachToContent',
  async ({ assetId, contentId, contentType }, { rejectWithValue }) => {
    try {
      return await mediaApi.attachToContent(assetId, contentId, contentType);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to attach media to content.'));
    }
  }
);

export const updateMediaAsset = createAsyncThunk(
  'media/updateAsset',
  async ({ assetId, payload }, { rejectWithValue }) => {
    try {
      return await mediaApi.update(assetId, payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to update media asset.'));
    }
  }
);

export const addMediaTrack = createAsyncThunk(
  'media/addTrack',
  async ({ assetId, body }, { rejectWithValue }) => {
    try {
      return await mediaApi.addTrack(assetId, body);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to upload track.'));
    }
  }
);

export const deleteMediaTrack = createAsyncThunk(
  'media/deleteTrack',
  async ({ assetId, trackAssetId }, { rejectWithValue }) => {
    try {
      return await mediaApi.deleteTrack(assetId, trackAssetId);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to delete track.'));
    }
  }
);

export const proposeMediaReplacement = createAsyncThunk(
  'media/proposeReplacement',
  async ({ assetId, payload }, { rejectWithValue }) => {
    try {
      return await mediaApi.proposeReplacement(assetId, payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to propose replacement.'));
    }
  }
);

export const refreshMediaProvider = createAsyncThunk(
  'media/refreshProvider',
  async (assetId, { rejectWithValue }) => {
    try {
      return await mediaApi.refreshProvider(assetId);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to refresh provider status.'));
    }
  }
);

export const activateMediaVersion = createAsyncThunk(
  'media/activateVersion',
  async (assetId, { rejectWithValue }) => {
    try {
      return await mediaApi.activateVersion(assetId);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to activate version.'));
    }
  }
);

export const rollbackMediaVersion = createAsyncThunk(
  'media/rollbackVersion',
  async ({ assetId, versionId }, { rejectWithValue }) => {
    try {
      return await mediaApi.rollbackVersion(assetId, versionId);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to rollback version.'));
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
