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
