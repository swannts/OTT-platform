import { createAsyncThunk, createSlice } from '@reduxjs/toolkit';
import { rbacApi } from 'src/features/rbac/api/rbac.api';
import { attachAsyncCases, createResourceState, extractApiError } from '../utils';

export const fetchStaff = createAsyncThunk(
  'rbac/fetchStaff',
  async (params, { rejectWithValue }) => {
    try {
      return await rbacApi.listStaff(params);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load staff list.'));
    }
  }
);

export const fetchRoles = createAsyncThunk(
  'rbac/fetchRoles',
  async (params, { rejectWithValue }) => {
    try {
      return await rbacApi.listRoles(params);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load roles.'));
    }
  }
);

export const fetchPermissions = createAsyncThunk(
  'rbac/fetchPermissions',
  async (params, { rejectWithValue }) => {
    try {
      return await rbacApi.listPermissions(params);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load permissions.'));
    }
  }
);

export const fetchDepartments = createAsyncThunk(
  'rbac/fetchDepartments',
  async (params, { rejectWithValue }) => {
    try {
      return await rbacApi.listDepartments(params);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load departments.'));
    }
  }
);

export const fetchAuditLogs = createAsyncThunk(
  'rbac/fetchAuditLogs',
  async (params, { rejectWithValue }) => {
    try {
      return await rbacApi.listAuditLogs(params);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load audit logs.'));
    }
  }
);

export const fetchApprovalInbox = createAsyncThunk(
  'rbac/fetchApprovalInbox',
  async (params, { rejectWithValue }) => {
    try {
      return await rbacApi.approvalInbox(params);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load approval inbox.'));
    }
  }
);

export const fetchPartners = createAsyncThunk(
  'rbac/fetchPartners',
  async (params, { rejectWithValue }) => {
    try {
      return await rbacApi.listPartners(params);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load partners.'));
    }
  }
);

export const fetchContentReviewQueue = createAsyncThunk(
  'rbac/fetchContentReviewQueue',
  async (params, { rejectWithValue }) => {
    try {
      return await rbacApi.contentReviewQueue(params);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load content review queue.'));
    }
  }
);

export const fetchSuitabilityCriteria = createAsyncThunk(
  'rbac/fetchSuitabilityCriteria',
  async (params, { rejectWithValue }) => {
    try {
      return await rbacApi.contentSuitabilityCriteria(params);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load suitability criteria.'));
    }
  }
);

export const fetchContentArchives = createAsyncThunk(
  'rbac/fetchContentArchives',
  async (params, { rejectWithValue }) => {
    try {
      return await rbacApi.listContentArchives(params);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load content archives.'));
    }
  }
);

export const fetchContentLicenses = createAsyncThunk(
  'rbac/fetchContentLicenses',
  async (params, { rejectWithValue }) => {
    try {
      return await rbacApi.contentRightsContracts(params);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load content licenses.'));
    }
  }
);

export const fetchContentAcquisitions = createAsyncThunk(
  'rbac/fetchContentAcquisitions',
  async (params, { rejectWithValue }) => {
    try {
      return await rbacApi.contentAcquisitionOpportunities(params);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load content acquisitions.'));
    }
  }
);

const initialState = {
  staff: createResourceState(null),
  roles: createResourceState(null),
  permissions: createResourceState(null),
  departments: createResourceState(null),
  auditLogs: createResourceState(null),
  approvalInbox: createResourceState(null),
  partners: createResourceState(null),
  contentReviewQueue: createResourceState(null),
  suitabilityCriteria: createResourceState(null),
  contentArchives: createResourceState(null),
  contentLicenses: createResourceState(null),
  contentAcquisitions: createResourceState(null),
};

const rbacSlice = createSlice({
  name: 'rbac',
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
    attachAsyncCases(builder, fetchStaff, 'staff');
    attachAsyncCases(builder, fetchRoles, 'roles');
    attachAsyncCases(builder, fetchPermissions, 'permissions');
    attachAsyncCases(builder, fetchDepartments, 'departments');
    attachAsyncCases(builder, fetchAuditLogs, 'auditLogs');
    attachAsyncCases(builder, fetchApprovalInbox, 'approvalInbox');
    attachAsyncCases(builder, fetchPartners, 'partners');
    attachAsyncCases(builder, fetchContentReviewQueue, 'contentReviewQueue');
    attachAsyncCases(builder, fetchSuitabilityCriteria, 'suitabilityCriteria');
    attachAsyncCases(builder, fetchContentArchives, 'contentArchives');
    attachAsyncCases(builder, fetchContentLicenses, 'contentLicenses');
    attachAsyncCases(builder, fetchContentAcquisitions, 'contentAcquisitions');
  },
});

export const { clearSliceErrors, resetSlice } = rbacSlice.actions;
export const selectRbac = (state) => state.rbac;

export default rbacSlice.reducer;
