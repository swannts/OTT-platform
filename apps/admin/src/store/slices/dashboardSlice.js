import { createAsyncThunk, createSlice } from '@reduxjs/toolkit';
import { analyticsHubApi } from 'src/features/analytics/analyticsHub.api';
import { executiveApi } from 'src/features/analytics/executive.api';
import { extractApiError } from '../utils';

export const fetchDashboardBundle = createAsyncThunk(
  'dashboard/fetchBundle',
  async (
    { from, to, granularity, period, permissions = {} },
    { rejectWithValue }
  ) => {
    try {
      const skipped = Promise.resolve({ __skipped: true });
      const [coreRes, revRes, contRes, subRes, audRes, streamRes, execRes] = await Promise.allSettled([
        fetch('/api/admin/dashboard', { cache: 'no-store' }).then(async (r) => {
          const b = await r.json();
          if (!r.ok) throw new Error(b.message || 'Could not load OTT metrics.');
          return b;
        }),
        permissions.canRevenue ? analyticsHubApi.revenue({ from, to, granularity }) : skipped,
        permissions.canContent ? analyticsHubApi.content({ from, to }) : skipped,
        permissions.canSubscribers ? analyticsHubApi.subscribers({ from, to }) : skipped,
        permissions.canAudience ? analyticsHubApi.audience({ from, to }) : skipped,
        permissions.canStreaming ? analyticsHubApi.streaming({ from, to, hours: 168 }) : skipped,
        permissions.canExecutive ? executiveApi.overview({ period }) : skipped,
      ]);

      const hubFailures = [
        ['Revenue', revRes],
        ['Content', contRes],
        ['Subscribers', subRes],
        ['Audience', audRes],
        ['Streaming', streamRes],
        ['Executive', execRes],
      ]
        .filter(([, r]) => r.status === 'rejected' && r.reason?.response?.status !== 403)
        .map(([label, r]) => `${label}: ${r.reason?.response?.data?.message || r.reason?.message || 'request failed'}`);

      const pickVal = (res) => (res.status === 'fulfilled' && !res.value?.__skipped ? res.value : null);

      return {
        coreData: coreRes.status === 'fulfilled' ? coreRes.value : null,
        revenueData: pickVal(revRes),
        contentData: pickVal(contRes),
        subscriberData: pickVal(subRes),
        audienceData: pickVal(audRes),
        streamingData: pickVal(streamRes),
        execData: pickVal(execRes),
        warning:
          coreRes.status === 'rejected'
            ? coreRes.reason?.message || 'Unable to load core platform metrics.'
            : hubFailures.join(' | '),
        refreshedAt: new Date().toLocaleTimeString(),
      };
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load dashboard data.'));
    }
  }
);

const initialState = {
  coreData: null,
  revenueData: null,
  contentData: null,
  subscriberData: null,
  audienceData: null,
  streamingData: null,
  execData: null,
  loading: false,
  error: '',
  refreshedAt: '',
  lastFetchedAt: null,
};

const dashboardSlice = createSlice({
  name: 'dashboard',
  initialState,
  reducers: {
    clearDashboardError(state) {
      state.error = '';
    },
    resetDashboard() {
      return initialState;
    },
  },
  extraReducers: (builder) => {
    builder
      .addCase(fetchDashboardBundle.pending, (state) => {
        state.loading = true;
        state.error = '';
      })
      .addCase(fetchDashboardBundle.fulfilled, (state, action) => {
        state.loading = false;
        state.coreData = action.payload.coreData;
        state.revenueData = action.payload.revenueData;
        state.contentData = action.payload.contentData;
        state.subscriberData = action.payload.subscriberData;
        state.audienceData = action.payload.audienceData;
        state.streamingData = action.payload.streamingData;
        state.execData = action.payload.execData;
        state.error = action.payload.warning || '';
        state.refreshedAt = action.payload.refreshedAt;
        state.lastFetchedAt = Date.now();
      })
      .addCase(fetchDashboardBundle.rejected, (state, action) => {
        state.loading = false;
        state.error = action.payload || action.error?.message || 'Unable to load dashboard.';
      });
  },
});

export const { clearDashboardError, resetDashboard } = dashboardSlice.actions;
export const selectDashboard = (state) => state.dashboard;

export default dashboardSlice.reducer;
