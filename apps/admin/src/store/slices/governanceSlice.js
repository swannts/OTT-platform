import { createAsyncThunk, createSlice } from '@reduxjs/toolkit';
import { privacyApi } from 'src/features/governance/privacy.api';
import { securityGovernanceApi } from 'src/features/governance/securityGovernance.api';
import { attachAsyncCases, createResourceState, extractApiError } from '../utils';

export const fetchSecurityGovernanceOverview = createAsyncThunk(
  'governance/fetchSecurityGovernanceOverview',
  async (_, { rejectWithValue }) => {
    try {
      return await securityGovernanceApi.overview();
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load security governance overview.'));
    }
  }
);

export const fetchPrivacyRequests = createAsyncThunk(
  'governance/fetchPrivacyRequests',
  async (params, { rejectWithValue }) => {
    try {
      return await privacyApi.list(params);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load privacy requests.'));
    }
  }
);

const initialState = {
  securityGovernanceOverview: createResourceState(null),
  privacyRequests: createResourceState(null),
};

const governanceSlice = createSlice({
  name: 'governance',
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
    attachAsyncCases(builder, fetchSecurityGovernanceOverview, 'securityGovernanceOverview');
    attachAsyncCases(builder, fetchPrivacyRequests, 'privacyRequests');
  },
});

export const { clearSliceErrors, resetSlice } = governanceSlice.actions;
export const selectGovernance = (state) => state.governance;

export default governanceSlice.reducer;
