import { createAsyncThunk, createSlice } from '@reduxjs/toolkit';
import { marketingApi } from 'src/features/marketing/marketing.api';
import { advertisingApi } from 'src/features/advertising/advertising.api';
import { advertisingOpsApi } from 'src/features/advertising/advertisingOps.api';
import { attachAsyncCases, createResourceState, extractApiError } from '../utils';

export const fetchMarketingOverview = createAsyncThunk(
  'marketing/fetchOverview',
  async (_, { rejectWithValue }) => {
    try {
      return await marketingApi.dashboard();
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load marketing overview.'));
    }
  }
);

export const fetchMarketingCampaigns = createAsyncThunk(
  'marketing/fetchCampaigns',
  async (_, { rejectWithValue }) => {
    try {
      return await marketingApi.campaigns();
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load marketing campaigns.'));
    }
  }
);

export const fetchMarketingBanners = createAsyncThunk(
  'marketing/fetchBanners',
  async (_, { rejectWithValue }) => {
    try {
      return await marketingApi.banners();
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load marketing banners.'));
    }
  }
);

export const fetchAdCampaigns = createAsyncThunk(
  'marketing/fetchAdCampaigns',
  async (params, { rejectWithValue }) => {
    try {
      return await advertisingApi.campaigns(params);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load ad campaigns.'));
    }
  }
);

export const fetchAdRevisions = createAsyncThunk(
  'marketing/fetchAdRevisions',
  async (params, { rejectWithValue }) => {
    try {
      return await advertisingApi.revisions(params);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load ad revisions.'));
    }
  }
);

export const fetchAdCommercialsOverview = createAsyncThunk(
  'marketing/fetchAdCommercialsOverview',
  async (_, { rejectWithValue }) => {
    try {
      return await advertisingOpsApi.overview();
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load ad commercials overview.'));
    }
  }
);

export const storeAdAgency = createAsyncThunk(
  'marketing/storeAdAgency',
  async (payload, { rejectWithValue }) => {
    try {
      return await advertisingOpsApi.storeAgency(payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to add agency.'));
    }
  }
);

export const storeAdAdvertiser = createAsyncThunk(
  'marketing/storeAdAdvertiser',
  async (payload, { rejectWithValue }) => {
    try {
      return await advertisingOpsApi.storeAdvertiser(payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to add advertiser.'));
    }
  }
);

export const approveAdDisplayCampaign = createAsyncThunk(
  'marketing/approveAdDisplayCampaign',
  async (id, { rejectWithValue }) => {
    try {
      return await advertisingOpsApi.approveDisplayCampaign(id);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to approve display campaign.'));
    }
  }
);

export const fetchAdCampaignMetrics = createAsyncThunk(
  'marketing/fetchAdCampaignMetrics',
  async (id, { rejectWithValue }) => {
    try {
      return await advertisingOpsApi.campaignMetrics(id);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Failed to load campaign metrics.'));
    }
  }
);

export const markAdInvoicePaid = createAsyncThunk(
  'marketing/markAdInvoicePaid',
  async ({ id, paymentReference }, { rejectWithValue }) => {
    try {
      return await advertisingOpsApi.markInvoicePaid(id, paymentReference);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Failed to mark invoice paid.'));
    }
  }
);

export const approveAdExperiment = createAsyncThunk(
  'marketing/approveAdExperiment',
  async (id, { rejectWithValue }) => {
    try {
      return await advertisingOpsApi.approveExperiment(id);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Failed to approve experiment.'));
    }
  }
);

export const fetchAdTargets = createAsyncThunk(
  'marketing/fetchAdTargets',
  async (params, { rejectWithValue }) => {
    try {
      return await advertisingApi.targets(params);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load ad targets.'));
    }
  }
);

export const createAdRevision = createAsyncThunk(
  'marketing/createAdRevision',
  async (payload, { rejectWithValue }) => {
    try {
      return await advertisingApi.createRevision(payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to create campaign revision.'));
    }
  }
);

export const updateAdRevision = createAsyncThunk(
  'marketing/updateAdRevision',
  async ({ id, payload }, { rejectWithValue }) => {
    try {
      return await advertisingApi.updateRevision(id, payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to update campaign revision.'));
    }
  }
);

export const submitAdRevision = createAsyncThunk(
  'marketing/submitAdRevision',
  async (id, { rejectWithValue }) => {
    try {
      return await advertisingApi.submit(id);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to submit campaign revision.'));
    }
  }
);

export const approveAdRevision = createAsyncThunk(
  'marketing/approveAdRevision',
  async ({ id, payload }, { rejectWithValue }) => {
    try {
      return await advertisingApi.approve(id, payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to approve campaign revision.'));
    }
  }
);

export const rejectAdRevision = createAsyncThunk(
  'marketing/rejectAdRevision',
  async ({ id, payload }, { rejectWithValue }) => {
    try {
      return await advertisingApi.reject(id, payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to reject campaign revision.'));
    }
  }
);

export const pauseAdCampaign = createAsyncThunk(
  'marketing/pauseAdCampaign',
  async ({ publicId, payload }, { rejectWithValue }) => {
    try {
      return await advertisingApi.pause(publicId, payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to pause campaign.'));
    }
  }
);

export const fetchMarketingSegments = createAsyncThunk(
  'marketing/fetchSegments',
  async (_, { rejectWithValue }) => {
    try {
      return await marketingApi.segments();
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load marketing segments.'));
    }
  }
);

export const fetchMarketingHomepage = createAsyncThunk(
  'marketing/fetchHomepage',
  async (_, { rejectWithValue }) => {
    try {
      return await marketingApi.homepage();
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load homepage configuration.'));
    }
  }
);

export const fetchMarketingBannerContentTypes = createAsyncThunk(
  'marketing/fetchBannerContentTypes',
  async (_, { rejectWithValue }) => {
    try {
      return await marketingApi.bannerContentTypes();
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load banner content types.'));
    }
  }
);

export const fetchMarketingHomepageCatalog = createAsyncThunk(
  'marketing/fetchHomepageCatalog',
  async ({ search, contentType }, { rejectWithValue }) => {
    try {
      return await marketingApi.homepageCatalog(search, contentType);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to search catalog.'));
    }
  }
);

export const fetchMarketingHomepageRevisions = createAsyncThunk(
  'marketing/fetchHomepageRevisions',
  async (_, { rejectWithValue }) => {
    try {
      return await marketingApi.homepageRevisions();
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load homepage revisions.'));
    }
  }
);

export const createMarketingCampaign = createAsyncThunk(
  'marketing/createCampaign',
  async (payload, { rejectWithValue }) => {
    try {
      return await marketingApi.createCampaign(payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to create campaign.'));
    }
  }
);

export const updateMarketingCampaign = createAsyncThunk(
  'marketing/updateCampaign',
  async ({ id, payload }, { rejectWithValue }) => {
    try {
      return await marketingApi.updateCampaign(id, payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to update campaign.'));
    }
  }
);

export const createMarketingBanner = createAsyncThunk(
  'marketing/createBanner',
  async (payload, { rejectWithValue }) => {
    try {
      return await marketingApi.createBanner(payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to create banner.'));
    }
  }
);

export const updateMarketingBanner = createAsyncThunk(
  'marketing/updateBanner',
  async ({ id, payload }, { rejectWithValue }) => {
    try {
      return await marketingApi.updateBanner(id, payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to update banner.'));
    }
  }
);

export const uploadMarketingBannerArtwork = createAsyncThunk(
  'marketing/uploadBannerArtwork',
  async (file, { rejectWithValue }) => {
    try {
      return await marketingApi.uploadBannerArtwork(file);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to upload banner artwork.'));
    }
  }
);

export const deleteMarketingBanner = createAsyncThunk(
  'marketing/deleteBanner',
  async (id, { rejectWithValue }) => {
    try {
      return await marketingApi.deleteBanner(id);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to delete banner.'));
    }
  }
);

export const updateMarketingHomepage = createAsyncThunk(
  'marketing/updateHomepage',
  async (payload, { rejectWithValue }) => {
    try {
      return await marketingApi.updateHomepage(payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to update homepage.'));
    }
  }
);

export const saveMarketingHomepageDraft = createAsyncThunk(
  'marketing/saveHomepageDraft',
  async (payload, { rejectWithValue }) => {
    try {
      return await marketingApi.saveHomepageDraft(payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to save homepage draft.'));
    }
  }
);

export const previewMarketingHomepageDraft = createAsyncThunk(
  'marketing/previewHomepageDraft',
  async (payload, { rejectWithValue }) => {
    try {
      return await marketingApi.previewHomepageDraft(payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to preview homepage draft.'));
    }
  }
);

export const scheduleMarketingHomepage = createAsyncThunk(
  'marketing/scheduleHomepage',
  async (payload, { rejectWithValue }) => {
    try {
      return await marketingApi.scheduleHomepage(payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to schedule homepage.'));
    }
  }
);

export const rollbackMarketingHomepageRevision = createAsyncThunk(
  'marketing/rollbackHomepageRevision',
  async (id, { rejectWithValue }) => {
    try {
      return await marketingApi.rollbackHomepageRevision(id);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to rollback homepage revision.'));
    }
  }
);

export const submitMarketingCampaign = createAsyncThunk(
  'marketing/submitCampaign',
  async (id, { rejectWithValue }) => {
    try {
      return await marketingApi.submit(id);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to submit campaign.'));
    }
  }
);

export const approveMarketingCampaign = createAsyncThunk(
  'marketing/approveCampaign',
  async (id, { rejectWithValue }) => {
    try {
      return await marketingApi.approve(id);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to approve campaign.'));
    }
  }
);

export const rejectMarketingCampaign = createAsyncThunk(
  'marketing/rejectCampaign',
  async ({ id, payload }, { rejectWithValue }) => {
    try {
      return await marketingApi.reject(id, payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to reject campaign.'));
    }
  }
);

export const scheduleMarketingCampaign = createAsyncThunk(
  'marketing/scheduleCampaign',
  async ({ id, payload }, { rejectWithValue }) => {
    try {
      return await marketingApi.schedule(id, payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to schedule campaign.'));
    }
  }
);

export const pauseMarketingCampaign = createAsyncThunk(
  'marketing/pauseCampaign',
  async (id, { rejectWithValue }) => {
    try {
      return await marketingApi.pause(id);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to pause campaign.'));
    }
  }
);

export const fetchMarketingCampaignAnalytics = createAsyncThunk(
  'marketing/fetchCampaignAnalytics',
  async (id, { rejectWithValue }) => {
    try {
      return await marketingApi.analytics(id);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load campaign analytics.'));
    }
  }
);

const initialState = {
  overview: createResourceState(null),
  campaigns: createResourceState([]),
  banners: createResourceState([]),
  adCampaigns: createResourceState(null),
  adRevisions: createResourceState(null),
  adCommercials: createResourceState(null),
};

const marketingSlice = createSlice({
  name: 'marketing',
  initialState,
  reducers: {
    clearMarketingErrors(state) {
      Object.values(state).forEach((resource) => {
        if (resource && typeof resource === 'object' && 'error' in resource) {
          resource.error = '';
        }
      });
    },
    resetMarketing() {
      return initialState;
    },
  },
  extraReducers: (builder) => {
    attachAsyncCases(builder, fetchMarketingOverview, 'overview');
    attachAsyncCases(builder, fetchMarketingCampaigns, 'campaigns');
    attachAsyncCases(builder, fetchMarketingBanners, 'banners');
    attachAsyncCases(builder, fetchAdCampaigns, 'adCampaigns');
    attachAsyncCases(builder, fetchAdRevisions, 'adRevisions');
    attachAsyncCases(builder, fetchAdCommercialsOverview, 'adCommercials');
  },
});

export const { clearMarketingErrors, resetMarketing } = marketingSlice.actions;
export const selectMarketing = (state) => state.marketing;

export default marketingSlice.reducer;
