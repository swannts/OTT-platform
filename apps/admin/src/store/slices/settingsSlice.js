import { createAsyncThunk, createSlice } from '@reduxjs/toolkit';
import { generalSettingsApi } from 'src/features/settings/generalSettings.api';
import { platformConfigApi } from 'src/features/settings/platformConfig.api';
import { notificationsApi } from 'src/layouts/components/notifications-drawer/notifications.api';
import { attachAsyncCases, createResourceState, extractApiError } from '../utils';

export const fetchGeneralSettings = createAsyncThunk(
  'settings/fetchGeneralSettings',
  async (_, { rejectWithValue }) => {
    try {
      return await generalSettingsApi.get();
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load general settings.'));
    }
  }
);

export const fetchPlatformConfigOverview = createAsyncThunk(
  'settings/fetchPlatformConfigOverview',
  async (_, { rejectWithValue }) => {
    try {
      return await platformConfigApi.overview();
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load platform configuration overview.'));
    }
  }
);

export const fetchAdminNotifications = createAsyncThunk(
  'settings/fetchAdminNotifications',
  async (params, { rejectWithValue }) => {
    try {
      return await notificationsApi.list(params);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load admin notifications.'));
    }
  }
);

export const fetchNotificationCounts = createAsyncThunk(
  'settings/fetchNotificationCounts',
  async (_, { rejectWithValue }) => {
    try {
      return await notificationsApi.counts();
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load notification counts.'));
    }
  }
);

const initialState = {
  generalSettings: createResourceState(null),
  platformConfigOverview: createResourceState(null),
  adminNotifications: createResourceState(null),
  notificationCounts: createResourceState(null),
};

const settingsSlice = createSlice({
  name: 'settings',
  initialState,
  reducers: {
    clearSliceErrors(state) {
      Object.values(state).forEach((resource) => {
        if (resource && typeof resource === 'object' && 'error' in resource) {
          resource.error = '';
        }
      });
    },
    resetSlice() {
      return initialState;
    },
  },
  extraReducers: (builder) => {
    attachAsyncCases(builder, fetchGeneralSettings, 'generalSettings');
    attachAsyncCases(builder, fetchPlatformConfigOverview, 'platformConfigOverview');
    attachAsyncCases(builder, fetchAdminNotifications, 'adminNotifications');
    attachAsyncCases(builder, fetchNotificationCounts, 'notificationCounts');
  },
});

export const { clearSliceErrors, resetSlice } = settingsSlice.actions;
export const selectSettings = (state) => state.settings;

export default settingsSlice.reducer;
