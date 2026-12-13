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

export const fetchPrivacyRequestDetail = createAsyncThunk(
  'governance/fetchPrivacyRequestDetail',
  async (id, { rejectWithValue }) => {
    try {
      return await privacyApi.show(id);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load privacy request details.'));
    }
  }
);

export const startPrivacyRequestReview = createAsyncThunk(
  'governance/startPrivacyRequestReview',
  async (id, { rejectWithValue }) => {
    try {
      return await privacyApi.startReview(id);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to start privacy request review.'));
    }
  }
);

export const decidePrivacyRequest = createAsyncThunk(
  'governance/decidePrivacyRequest',
  async ({ id, payload }, { rejectWithValue }) => {
    try {
      return await privacyApi.decide(id, payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to record privacy request decision.'));
    }
  }
);

export const resolvePrivacyRequest = createAsyncThunk(
  'governance/resolvePrivacyRequest',
  async ({ id, payload }, { rejectWithValue }) => {
    try {
      return await privacyApi.resolve(id, payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to resolve privacy request.'));
    }
  }
);

export const retryPrivacyRequestExecution = createAsyncThunk(
  'governance/retryPrivacyRequestExecution',
  async (id, { rejectWithValue }) => {
    try {
      return await privacyApi.retryExecution(id);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to retry privacy request execution.'));
    }
  }
);

export const downloadPrivacyRequestExport = createAsyncThunk(
  'governance/downloadPrivacyRequestExport',
  async (id, { rejectWithValue }) => {
    try {
      return await privacyApi.downloadExport(id);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to download privacy export.'));
    }
  }
);

export const fetchAccessReviewSubjects = createAsyncThunk(
  'governance/fetchAccessReviewSubjects',
  async (params, { rejectWithValue }) => {
    try {
      return await securityGovernanceApi.accessReviewSubjects(params);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load staff access for review.'));
    }
  }
);

export const fetchAccessReviewCampaigns = createAsyncThunk(
  'governance/fetchAccessReviewCampaigns',
  async (_, { rejectWithValue }) => {
    try {
      return await securityGovernanceApi.accessReviewCampaigns();
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load access review campaigns.'));
    }
  }
);

export const fetchAccessReviewAssignments = createAsyncThunk(
  'governance/fetchAccessReviewAssignments',
  async (_, { rejectWithValue }) => {
    try {
      return await securityGovernanceApi.accessReviewAssignments();
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load access review assignments.'));
    }
  }
);

export const fetchSecurityCases = createAsyncThunk(
  'governance/fetchSecurityCases',
  async (params, { rejectWithValue }) => {
    try {
      return await securityGovernanceApi.cases(params);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load security cases.'));
    }
  }
);

export const storeSecurityCase = createAsyncThunk(
  'governance/storeSecurityCase',
  async (payload, { rejectWithValue }) => {
    try {
      return await securityGovernanceApi.storeCase(payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to open security case.'));
    }
  }
);

export const recordAccessReview = createAsyncThunk(
  'governance/recordAccessReview',
  async (payload, { rejectWithValue }) => {
    try {
      return await securityGovernanceApi.recordAccessReview(payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to record this access review.'));
    }
  }
);

export const createAccessReviewCampaign = createAsyncThunk(
  'governance/createAccessReviewCampaign',
  async (payload, { rejectWithValue }) => {
    try {
      return await securityGovernanceApi.createAccessReviewCampaign(payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to create this access review campaign.'));
    }
  }
);

export const fetchAccessReviewCampaignItems = createAsyncThunk(
  'governance/fetchAccessReviewCampaignItems',
  async (campaignId, { rejectWithValue }) => {
    try {
      return await securityGovernanceApi.accessReviewCampaignItems(campaignId);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load campaign assignments.'));
    }
  }
);

export const reassignAccessReviewCampaignItem = createAsyncThunk(
  'governance/reassignAccessReviewCampaignItem',
  async ({ campaignId, itemId, payload }, { rejectWithValue }) => {
    try {
      return await securityGovernanceApi.reassignAccessReviewCampaignItem(campaignId, itemId, payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to reassign campaign assignment.'));
    }
  }
);

export const waiveAccessReviewCampaignItem = createAsyncThunk(
  'governance/waiveAccessReviewCampaignItem',
  async ({ campaignId, itemId, payload }, { rejectWithValue }) => {
    try {
      return await securityGovernanceApi.waiveAccessReviewCampaignItem(campaignId, itemId, payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to waive campaign assignment.'));
    }
  }
);

export const approveAccessReviewCampaignItemWaiver = createAsyncThunk(
  'governance/approveAccessReviewCampaignItemWaiver',
  async ({ campaignId, itemId, payload }, { rejectWithValue }) => {
    try {
      return await securityGovernanceApi.approveAccessReviewCampaignItemWaiver(campaignId, itemId, payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to process campaign item waiver.'));
    }
  }
);

export const fetchSecurityCaseEvents = createAsyncThunk(
  'governance/fetchSecurityCaseEvents',
  async (caseId, { rejectWithValue }) => {
    try {
      return await securityGovernanceApi.caseEvents(caseId);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load the investigation history.'));
    }
  }
);

export const addSecurityCaseNote = createAsyncThunk(
  'governance/addSecurityCaseNote',
  async ({ caseId, note }, { rejectWithValue }) => {
    try {
      return await securityGovernanceApi.addCaseNote(caseId, note);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to add the investigation note.'));
    }
  }
);

export const resolveSecurityCase = createAsyncThunk(
  'governance/resolveSecurityCase',
  async ({ caseId, payload }, { rejectWithValue }) => {
    try {
      return await securityGovernanceApi.resolveCase(caseId, payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to update the security case.'));
    }
  }
);

export const updateMfaPolicy = createAsyncThunk(
  'governance/updateMfaPolicy',
  async (enforced, { rejectWithValue }) => {
    try {
      return await securityGovernanceApi.updateMfaPolicy(enforced);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to update MFA policy.'));
    }
  }
);

export const approveTempPermission = createAsyncThunk(
  'governance/approveTempPermission',
  async (id, { rejectWithValue }) => {
    try {
      return await securityGovernanceApi.approveTempPermission(id);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to approve temporary permission.'));
    }
  }
);

export const revokeSecuritySession = createAsyncThunk(
  'governance/revokeSecuritySession',
  async (id, { rejectWithValue }) => {
    try {
      return await securityGovernanceApi.revokeSession(id);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to revoke session.'));
    }
  }
);

export const verifyAccessReviewRemediation = createAsyncThunk(
  'governance/verifyAccessReviewRemediation',
  async ({ id, notes }, { rejectWithValue }) => {
    try {
      return await securityGovernanceApi.verifyAccessReviewRemediation(id, notes);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to verify access review remediation.'));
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
