import { createAsyncThunk, createSlice } from '@reduxjs/toolkit';
import { analyticsApi } from 'src/features/analytics/analytics.api';
import { analyticsHubApi } from 'src/features/analytics/analyticsHub.api';
import { executiveApi } from 'src/features/analytics/executive.api';
import { attachAsyncCases, createResourceState, extractApiError } from '../utils';

const SNAPSHOT_TTL_MS = 5 * 60 * 1000;

export const fetchAnalyticsOverview = createAsyncThunk(
  'analytics/fetchOverview',
  async (params, { rejectWithValue }) => {
    try {
      return await analyticsApi.dashboard(params);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load analytics overview.'));
    }
  }
);

export const fetchAnalyticsReports = createAsyncThunk(
  'analytics/fetchReports',
  async (_, { rejectWithValue }) => {
    try {
      return await analyticsApi.reports();
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load scheduled reports.'));
    }
  }
);

export const fetchExecutiveOverview = createAsyncThunk(
  'analytics/fetchExecutive',
  async (params, { rejectWithValue }) => {
    try {
      return await executiveApi.overview(params);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load executive BI.'));
    }
  }
);

export const saveExecutiveTarget = createAsyncThunk(
  'analytics/saveExecutiveTarget',
  async (payload, { rejectWithValue }) => {
    try {
      return await executiveApi.saveTarget(payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to save business target.'));
    }
  }
);

export const fetchRevenueIntelligence = createAsyncThunk(
  'analytics/fetchRevenue',
  async (params, { rejectWithValue }) => {
    try {
      return await analyticsHubApi.revenue(params);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load revenue intelligence.'));
    }
  }
);

export const fetchContentIntelligence = createAsyncThunk(
  'analytics/fetchContent',
  async (params, { rejectWithValue }) => {
    try {
      return await analyticsHubApi.content(params);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load content intelligence.'));
    }
  }
);

export const fetchSubscriberIntelligence = createAsyncThunk(
  'analytics/fetchSubscribers',
  async (params, { rejectWithValue }) => {
    try {
      return await analyticsHubApi.subscribers(params);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load subscriber intelligence.'));
    }
  }
);

export const fetchAudienceIntelligence = createAsyncThunk(
  'analytics/fetchAudience',
  async (params, { rejectWithValue }) => {
    try {
      return await analyticsHubApi.audience(params);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load audience intelligence.'));
    }
  }
);

export const fetchStreamingIntelligence = createAsyncThunk(
  'analytics/fetchStreaming',
  async (params, { rejectWithValue }) => {
    try {
      return await analyticsHubApi.streaming(params);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load streaming intelligence.'));
    }
  }
);

export const fetchCommercialIntelligence = createAsyncThunk(
  'analytics/fetchCommercial',
  async (params, { rejectWithValue }) => {
    try {
      return await analyticsHubApi.commercial(params);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load commercial intelligence.'));
    }
  }
);

export const fetchCustomDashboards = createAsyncThunk(
  'analytics/fetchCustomDashboards',
  async (_, { rejectWithValue }) => {
    try {
      return await analyticsHubApi.dashboards();
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load custom dashboards.'));
    }
  }
);

export const fetchMetricDefinitions = createAsyncThunk(
  'analytics/fetchMetricDefinitions',
  async (_, { rejectWithValue }) => {
    try {
      return await analyticsHubApi.metricDefinitions();
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load metric definitions.'));
    }
  }
);

export const fetchAnalyticsAlerts = createAsyncThunk(
  'analytics/fetchAlerts',
  async (_, { rejectWithValue }) => {
    try {
      return await analyticsHubApi.alerts();
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load analytics alerts.'));
    }
  }
);

export const fetchDomainSummary = createAsyncThunk(
  'analytics/fetchDomainSummary',
  async ({ domain, params }, { rejectWithValue }) => {
    try {
      const data = await analyticsHubApi.domainSummary(domain, params);
      return { domain, data };
    } catch (error) {
      const status = error?.response?.status;
      return rejectWithValue({
        domain,
        message:
          status === 403
            ? 'You do not have permission to view this domain analytics snapshot.'
            : extractApiError(error, 'Analytics unavailable.'),
      });
    }
  },
  {
    condition: ({ domain, force = false }, { getState }) => {
      if (force) return true;
      const entry = getState().analytics?.domainSummaries?.[domain];
      if (!entry) return true;
      if (entry.loading) return false;
      if (entry.data && entry.lastFetchedAt && Date.now() - entry.lastFetchedAt < SNAPSHOT_TTL_MS) {
        return false;
      }
      return true;
    },
  }
);

export const fetchEntityAnalytics = createAsyncThunk(
  'analytics/fetchEntityAnalytics',
  async ({ entityType, entityId, params }, { rejectWithValue }) => {
    try {
      return await analyticsHubApi.entityAnalytics(entityType, entityId, params);
    } catch (error) {
      const status = error?.response?.status;
      return rejectWithValue(
        status === 403
          ? 'You do not have permission to view analytics for this item.'
          : extractApiError(error, 'Unable to load entity analytics.')
      );
    }
  }
);

export const storeAnalyticsAlertRule = createAsyncThunk(
  'analytics/storeAlertRule',
  async (payload, { rejectWithValue }) => {
    try {
      return await analyticsHubApi.storeAlertRule(payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to save alert rule.'));
    }
  }
);

export const decideAnalyticsAlertEvent = createAsyncThunk(
  'analytics/decideAlertEvent',
  async ({ id, decision }, { rejectWithValue }) => {
    try {
      return await analyticsHubApi.decideAlertEvent(id, decision);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to update alert event.'));
    }
  }
);

export const fetchAnalyticsRealtime = createAsyncThunk(
  'analytics/fetchRealtime',
  async (_, { rejectWithValue }) => {
    try {
      return await analyticsApi.realtime();
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load realtime analytics.'));
    }
  }
);

export const exportAnalyticsCsv = createAsyncThunk(
  'analytics/exportCsv',
  async (params, { rejectWithValue }) => {
    try {
      return await analyticsApi.export(params);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'The analytics request could not be completed.'));
    }
  }
);

export const cancelAnalyticsReport = createAsyncThunk(
  'analytics/cancelReport',
  async (id, { rejectWithValue }) => {
    try {
      return await analyticsApi.cancelReport(id);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'The analytics request could not be completed.'));
    }
  }
);

export const scheduleAnalyticsReport = createAsyncThunk(
  'analytics/scheduleReport',
  async (payload, { rejectWithValue }) => {
    try {
      return await analyticsApi.scheduleReport(payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'The analytics request could not be completed.'));
    }
  }
);

export const downloadAnalyticsReportCsv = createAsyncThunk(
  'analytics/downloadReportCsv',
  async (id, { rejectWithValue }) => {
    try {
      return await analyticsApi.downloadReportCsv(id);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'The analytics request could not be completed.'));
    }
  }
);

export const fetchAnalyticsReport = createAsyncThunk(
  'analytics/fetchReport',
  async (id, { rejectWithValue }) => {
    try {
      return await analyticsApi.report(id);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'The analytics request could not be completed.'));
    }
  }
);

export const searchAnalyticsContent = createAsyncThunk(
  'analytics/searchContent',
  async (params, { rejectWithValue }) => {
    try {
      return await analyticsHubApi.contentSearch(params);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to search content.'));
    }
  }
);

export const fetchSeriesProgression = createAsyncThunk(
  'analytics/fetchSeriesProgression',
  async ({ seriesId, params }, { rejectWithValue }) => {
    try {
      return await analyticsHubApi.seriesProgression(seriesId, params);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load series progression.'));
    }
  }
);

export const fetchContentRetention = createAsyncThunk(
  'analytics/fetchContentRetention',
  async (params, { rejectWithValue }) => {
    try {
      return await analyticsHubApi.retention(params);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load video retention.'));
    }
  }
);

export const fetchContentProfitability = createAsyncThunk(
  'analytics/fetchContentProfitability',
  async (params, { rejectWithValue }) => {
    try {
      return await analyticsHubApi.profitability(params);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load content profitability.'));
    }
  }
);

export const fetchContentPreviewPosition = createAsyncThunk(
  'analytics/fetchContentPreviewPosition',
  async (params, { rejectWithValue }) => {
    try {
      return await analyticsHubApi.previewPosition(params);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load preview position.'));
    }
  }
);

export const fetchAnalyticsMetricWidget = createAsyncThunk(
  'analytics/fetchMetricWidget',
  async (params, { rejectWithValue }) => {
    try {
      return await analyticsHubApi.metricWidget(params);
    } catch (error) {
      return rejectWithValue({
        status: error?.response?.status,
        message: extractApiError(error, 'Unable to load metric widget.'),
      });
    }
  }
);

export const storeCustomDashboard = createAsyncThunk(
  'analytics/storeCustomDashboard',
  async (payload, { rejectWithValue }) => {
    try {
      return await analyticsHubApi.storeDashboard(payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to save dashboard.'));
    }
  }
);

export const updateCustomDashboard = createAsyncThunk(
  'analytics/updateCustomDashboard',
  async ({ id, payload }, { rejectWithValue }) => {
    try {
      return await analyticsHubApi.updateDashboard(id, payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to save dashboard.'));
    }
  }
);

export const deleteCustomDashboard = createAsyncThunk(
  'analytics/deleteCustomDashboard',
  async (id, { rejectWithValue }) => {
    try {
      return await analyticsHubApi.deleteDashboard(id);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to delete dashboard.'));
    }
  }
);

const initialState = {
  overview: createResourceState(null),
  reports: createResourceState([]),
  executive: createResourceState(null),
  revenue: createResourceState(null),
  content: createResourceState(null),
  subscribers: createResourceState(null),
  audience: createResourceState(null),
  streaming: createResourceState(null),
  commercial: createResourceState(null),
  customDashboards: createResourceState([]),
  metricDefinitions: createResourceState([]),
  alerts: createResourceState(null),
  entityAnalytics: createResourceState(null),
  domainSummaries: {},
  domainSummaryOpen: {},
};

const analyticsSlice = createSlice({
  name: 'analytics',
  initialState,
  reducers: {
    setDomainSummaryOpen(state, action) {
      const { domain, open } = action.payload;
      state.domainSummaryOpen[domain] = open;
    },
    clearDomainSummaryCache(state, action) {
      if (action.payload) {
        delete state.domainSummaries[action.payload];
      } else {
        state.domainSummaries = {};
      }
    },
  },
  extraReducers: (builder) => {
    attachAsyncCases(builder, fetchAnalyticsOverview, 'overview');
    attachAsyncCases(builder, fetchAnalyticsReports, 'reports');
    attachAsyncCases(builder, fetchExecutiveOverview, 'executive');
    attachAsyncCases(builder, fetchRevenueIntelligence, 'revenue');
    attachAsyncCases(builder, fetchContentIntelligence, 'content');
    attachAsyncCases(builder, fetchSubscriberIntelligence, 'subscribers');
    attachAsyncCases(builder, fetchAudienceIntelligence, 'audience');
    attachAsyncCases(builder, fetchStreamingIntelligence, 'streaming');
    attachAsyncCases(builder, fetchCommercialIntelligence, 'commercial');
    attachAsyncCases(builder, fetchCustomDashboards, 'customDashboards');
    attachAsyncCases(builder, fetchMetricDefinitions, 'metricDefinitions');
    attachAsyncCases(builder, fetchAnalyticsAlerts, 'alerts');
    attachAsyncCases(builder, fetchEntityAnalytics, 'entityAnalytics');

    builder
      .addCase(fetchDomainSummary.pending, (state, action) => {
        const { domain } = action.meta.arg;
        const current = state.domainSummaries[domain] || createResourceState(null);
        state.domainSummaries[domain] = { ...current, loading: true, error: '' };
      })
      .addCase(fetchDomainSummary.fulfilled, (state, action) => {
        const { domain, data } = action.payload;
        state.domainSummaries[domain] = {
          data,
          loading: false,
          error: '',
          lastFetchedAt: Date.now(),
        };
      })
      .addCase(fetchDomainSummary.rejected, (state, action) => {
        const domain = action.payload?.domain || action.meta.arg?.domain;
        if (!domain) return;
        const current = state.domainSummaries[domain] || createResourceState(null);
        state.domainSummaries[domain] = {
          ...current,
          loading: false,
          error: action.payload?.message || action.error?.message || 'Analytics unavailable.',
        };
      });
  },
});

export const { setDomainSummaryOpen, clearDomainSummaryCache } = analyticsSlice.actions;
export const selectAnalytics = (state) => state.analytics;
export const selectDomainSummary = (domain) => (state) => state.analytics.domainSummaries[domain] || null;
export const selectDomainSummaryOpen = (domain, defaultOpen) => (state) =>
  domain in state.analytics.domainSummaryOpen ? state.analytics.domainSummaryOpen[domain] : defaultOpen;

export default analyticsSlice.reducer;
