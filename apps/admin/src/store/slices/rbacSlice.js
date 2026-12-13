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

export const getAuditExportUrl = (params) => rbacApi.auditExportUrl(params);

export const fetchApprovalReviewers = createAsyncThunk(
  'rbac/fetchApprovalReviewers',
  async (params, { rejectWithValue }) => {
    try {
      return await rbacApi.approvalReviewers(params);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load approval reviewers.'));
    }
  }
);

export const fetchApprovalAssignmentHistory = createAsyncThunk(
  'rbac/fetchApprovalAssignmentHistory',
  async ({ domain, subjectId }, { rejectWithValue }) => {
    try {
      return await rbacApi.approvalAssignmentHistory(domain, subjectId);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load assignment history.'));
    }
  }
);

export const assignApproval = createAsyncThunk(
  'rbac/assignApproval',
  async ({ domain, subjectId, data }, { rejectWithValue }) => {
    try {
      return await rbacApi.assignApproval(domain, subjectId, data);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to assign approval.'));
    }
  }
);

export const fetchContentAcquisitionLicensors = createAsyncThunk(
  'rbac/fetchContentAcquisitionLicensors',
  async (params, { rejectWithValue }) => {
    try {
      return await rbacApi.contentAcquisitionLicensors(params);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load acquisition licensors.'));
    }
  }
);

export const createContentAcquisitionLicensor = createAsyncThunk(
  'rbac/createContentAcquisitionLicensor',
  async (data, { rejectWithValue }) => {
    try {
      return await rbacApi.createContentAcquisitionLicensor(data);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to create licensor.'));
    }
  }
);

export const updateContentAcquisitionLicensor = createAsyncThunk(
  'rbac/updateContentAcquisitionLicensor',
  async ({ id, data }, { rejectWithValue }) => {
    try {
      return await rbacApi.updateContentAcquisitionLicensor(id, data);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to update licensor.'));
    }
  }
);

export const createContentAcquisitionOpportunity = createAsyncThunk(
  'rbac/createContentAcquisitionOpportunity',
  async (data, { rejectWithValue }) => {
    try {
      return await rbacApi.createContentAcquisitionOpportunity(data);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to create acquisition opportunity.'));
    }
  }
);

export const updateContentAcquisitionOpportunity = createAsyncThunk(
  'rbac/updateContentAcquisitionOpportunity',
  async ({ id, data }, { rejectWithValue }) => {
    try {
      return await rbacApi.updateContentAcquisitionOpportunity(id, data);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to update acquisition opportunity.'));
    }
  }
);

export const submitContentAcquisitionOpportunity = createAsyncThunk(
  'rbac/submitContentAcquisitionOpportunity',
  async (id, { rejectWithValue }) => {
    try {
      return await rbacApi.submitContentAcquisitionOpportunity(id);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to submit acquisition opportunity.'));
    }
  }
);

export const decideContentAcquisitionOpportunity = createAsyncThunk(
  'rbac/decideContentAcquisitionOpportunity',
  async ({ id, data }, { rejectWithValue }) => {
    try {
      return await rbacApi.decideContentAcquisitionOpportunity(id, data);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to record acquisition decision.'));
    }
  }
);

export const fetchContentAcquisitionNegotiations = createAsyncThunk(
  'rbac/fetchContentAcquisitionNegotiations',
  async (id, { rejectWithValue }) => {
    try {
      return await rbacApi.contentAcquisitionNegotiations(id);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load negotiations.'));
    }
  }
);

export const recordContentAcquisitionNegotiation = createAsyncThunk(
  'rbac/recordContentAcquisitionNegotiation',
  async ({ id, data }, { rejectWithValue }) => {
    try {
      return await rbacApi.recordContentAcquisitionNegotiation(id, data);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to record negotiation.'));
    }
  }
);

export const searchArchiveableContent = createAsyncThunk(
  'rbac/searchArchiveableContent',
  async (params, { rejectWithValue }) => {
    try {
      return await rbacApi.searchArchiveableContent(params);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to search archiveable content.'));
    }
  }
);

export const archiveContent = createAsyncThunk(
  'rbac/archiveContent',
  async ({ contentType, contentId, data }, { rejectWithValue }) => {
    try {
      return await rbacApi.archiveContent(contentType, contentId, data);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to archive content.'));
    }
  }
);

export const archiveContentMany = createAsyncThunk(
  'rbac/archiveContentMany',
  async ({ contentType, data }, { rejectWithValue }) => {
    try {
      return await rbacApi.archiveContentMany(contentType, data);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to archive content items.'));
    }
  }
);

export const restoreArchivedContent = createAsyncThunk(
  'rbac/restoreArchivedContent',
  async ({ archiveId, data }, { rejectWithValue }) => {
    try {
      return await rbacApi.restoreArchivedContent(archiveId, data);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to restore archived content.'));
    }
  }
);

export const fetchItemContentRightsContracts = createAsyncThunk(
  'rbac/fetchItemContentRightsContracts',
  async (params, { rejectWithValue }) => {
    try {
      return await rbacApi.contentRightsContracts(params);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load content rights contracts.'));
    }
  }
);

export const fetchContentLicenseWindow = createAsyncThunk(
  'rbac/fetchContentLicenseWindow',
  async ({ type, id }, { rejectWithValue }) => {
    try {
      return await rbacApi.contentLicenseWindow(type, id);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load content license window.'));
    }
  }
);

export const updateContentLicenseWindow = createAsyncThunk(
  'rbac/updateContentLicenseWindow',
  async ({ type, id, data }, { rejectWithValue }) => {
    try {
      return await rbacApi.updateContentLicenseWindow(type, id, data);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to update content license window.'));
    }
  }
);

export const createContentRightsContract = createAsyncThunk(
  'rbac/createContentRightsContract',
  async (data, { rejectWithValue }) => {
    try {
      return await rbacApi.createContentRightsContract(data);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to create rights contract.'));
    }
  }
);

export const uploadContentRightsDocument = createAsyncThunk(
  'rbac/uploadContentRightsDocument',
  async ({ id, file }, { rejectWithValue }) => {
    try {
      return await rbacApi.uploadContentRightsDocument(id, file);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to upload rights document.'));
    }
  }
);

export const deactivateContentRightsContract = createAsyncThunk(
  'rbac/deactivateContentRightsContract',
  async ({ id, data }, { rejectWithValue }) => {
    try {
      return await rbacApi.deactivateContentRightsContract(id, data);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to deactivate rights contract.'));
    }
  }
);

export const replaceContentRightsContract = createAsyncThunk(
  'rbac/replaceContentRightsContract',
  async ({ id, data }, { rejectWithValue }) => {
    try {
      return await rbacApi.replaceContentRightsContract(id, data);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to replace rights contract.'));
    }
  }
);

export const searchPublishedContent = createAsyncThunk(
  'rbac/searchPublishedContent',
  async (params, { rejectWithValue }) => {
    try {
      return await rbacApi.searchPublishedContent(params);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to search published content.'));
    }
  }
);

export const approveContent = createAsyncThunk(
  'rbac/approveContent',
  async ({ id, data }, { rejectWithValue }) => {
    try {
      return await rbacApi.approveContent(id, data);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to approve content.'));
    }
  }
);

export const fetchContentSuitabilityAssessment = createAsyncThunk(
  'rbac/fetchContentSuitabilityAssessment',
  async (id, { rejectWithValue }) => {
    try {
      return await rbacApi.getContentSuitabilityAssessment(id);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load suitability assessment.'));
    }
  }
);

export const saveContentSuitabilityAssessment = createAsyncThunk(
  'rbac/saveContentSuitabilityAssessment',
  async ({ id, data }, { rejectWithValue }) => {
    try {
      return await rbacApi.saveContentSuitabilityAssessment(id, data);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to save suitability assessment.'));
    }
  }
);

export const submitContent = createAsyncThunk(
  'rbac/submitContent',
  async ({ id, data }, { rejectWithValue }) => {
    try {
      return await rbacApi.submitContent(id, data);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to submit content.'));
    }
  }
);

export const submitContentRevision = createAsyncThunk(
  'rbac/submitContentRevision',
  async ({ type, id, data }, { rejectWithValue }) => {
    try {
      return await rbacApi.submitContentRevision(type, id, data);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to submit content revision.'));
    }
  }
);

export const rejectContent = createAsyncThunk(
  'rbac/rejectContent',
  async ({ id, data }, { rejectWithValue }) => {
    try {
      return await rbacApi.rejectContent(id, data);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to reject content.'));
    }
  }
);

export const fetchContentPublicationReadiness = createAsyncThunk(
  'rbac/fetchContentPublicationReadiness',
  async (id, { rejectWithValue }) => {
    try {
      return await rbacApi.contentPublicationReadiness(id);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to check publication readiness.'));
    }
  }
);

export const publishContent = createAsyncThunk(
  'rbac/publishContent',
  async (id, { rejectWithValue }) => {
    try {
      return await rbacApi.publishContent(id);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to publish content.'));
    }
  }
);

export const createContentSuitabilityCriterion = createAsyncThunk(
  'rbac/createContentSuitabilityCriterion',
  async (data, { rejectWithValue }) => {
    try {
      return await rbacApi.createContentSuitabilityCriterion(data);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to create suitability criterion.'));
    }
  }
);

export const updateContentSuitabilityCriterion = createAsyncThunk(
  'rbac/updateContentSuitabilityCriterion',
  async ({ id, data }, { rejectWithValue }) => {
    try {
      return await rbacApi.updateContentSuitabilityCriterion(id, data);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to update suitability criterion.'));
    }
  }
);

export const fetchDepartmentOptions = createAsyncThunk(
  'rbac/fetchDepartmentOptions',
  async (params, { rejectWithValue }) => {
    try {
      return await rbacApi.listDepartments(params);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load department options.'));
    }
  }
);

export const fetchDepartmentStaffOptions = createAsyncThunk(
  'rbac/fetchDepartmentStaffOptions',
  async (params, { rejectWithValue }) => {
    try {
      return await rbacApi.departmentStaffOptions(params);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load department staff options.'));
    }
  }
);

export const fetchDepartment = createAsyncThunk(
  'rbac/fetchDepartment',
  async (id, { rejectWithValue }) => {
    try {
      return await rbacApi.getDepartment(id);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load department details.'));
    }
  }
);

export const createDepartment = createAsyncThunk(
  'rbac/createDepartment',
  async (data, { rejectWithValue }) => {
    try {
      return await rbacApi.createDepartment(data);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to create department.'));
    }
  }
);

export const updateDepartment = createAsyncThunk(
  'rbac/updateDepartment',
  async ({ id, data }, { rejectWithValue }) => {
    try {
      return await rbacApi.updateDepartment(id, data);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to update department.'));
    }
  }
);

export const acceptInvitation = createAsyncThunk(
  'rbac/acceptInvitation',
  async (data, { rejectWithValue }) => {
    try {
      return await rbacApi.acceptInvitation(data);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to accept invitation.'));
    }
  }
);

export const fetchMediaOverview = createAsyncThunk(
  'rbac/fetchMediaOverview',
  async (_, { rejectWithValue }) => {
    try {
      return await rbacApi.mediaOverview();
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load media overview.'));
    }
  }
);

export const fetchSubscriptionsOverview = createAsyncThunk(
  'rbac/fetchSubscriptionsOverview',
  async (_, { rejectWithValue }) => {
    try {
      return await rbacApi.subscriptionsOverview();
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load subscriptions overview.'));
    }
  }
);

export const fetchFinanceOverview = createAsyncThunk(
  'rbac/fetchFinanceOverview',
  async (_, { rejectWithValue }) => {
    try {
      return await rbacApi.financeOverview();
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load finance overview.'));
    }
  }
);

export const fetchMarketingOverview = createAsyncThunk(
  'rbac/fetchMarketingOverview',
  async (_, { rejectWithValue }) => {
    try {
      return await rbacApi.marketingOverview();
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load marketing overview.'));
    }
  }
);

export const fetchAnalyticsOverview = createAsyncThunk(
  'rbac/fetchAnalyticsOverview',
  async (_, { rejectWithValue }) => {
    try {
      return await rbacApi.analyticsOverview();
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load analytics overview.'));
    }
  }
);

export const fetchPartner = createAsyncThunk(
  'rbac/fetchPartner',
  async (id, { rejectWithValue }) => {
    try {
      return await rbacApi.getPartner(id);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load partner details.'));
    }
  }
);

export const createPartner = createAsyncThunk(
  'rbac/createPartner',
  async (data, { rejectWithValue }) => {
    try {
      return await rbacApi.createPartner(data);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to create partner.'));
    }
  }
);

export const updatePartner = createAsyncThunk(
  'rbac/updatePartner',
  async ({ id, data }, { rejectWithValue }) => {
    try {
      return await rbacApi.updatePartner(id, data);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to update partner.'));
    }
  }
);

export const submitPartner = createAsyncThunk(
  'rbac/submitPartner',
  async ({ id, data }, { rejectWithValue }) => {
    try {
      return await rbacApi.submitPartner(id, data);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to submit partner.'));
    }
  }
);

export const decidePartner = createAsyncThunk(
  'rbac/decidePartner',
  async ({ id, data }, { rejectWithValue }) => {
    try {
      return await rbacApi.decidePartner(id, data);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to record partner decision.'));
    }
  }
);

export const fetchRole = createAsyncThunk(
  'rbac/fetchRole',
  async (id, { rejectWithValue }) => {
    try {
      return await rbacApi.getRole(id);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load role details.'));
    }
  }
);

export const createRole = createAsyncThunk(
  'rbac/createRole',
  async (data, { rejectWithValue }) => {
    try {
      return await rbacApi.createRole(data);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to create role.'));
    }
  }
);

export const updateRole = createAsyncThunk(
  'rbac/updateRole',
  async ({ id, data }, { rejectWithValue }) => {
    try {
      return await rbacApi.updateRole(id, data);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to update role.'));
    }
  }
);

export const deleteRole = createAsyncThunk(
  'rbac/deleteRole',
  async (id, { rejectWithValue }) => {
    try {
      return await rbacApi.deleteRole(id);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to delete role.'));
    }
  }
);

export const inviteStaff = createAsyncThunk(
  'rbac/inviteStaff',
  async (data, { rejectWithValue }) => {
    try {
      return await rbacApi.inviteStaff(data);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to invite staff member.'));
    }
  }
);

export const updateStaffRoles = createAsyncThunk(
  'rbac/updateStaffRoles',
  async ({ id, data }, { rejectWithValue }) => {
    try {
      return await rbacApi.updateStaffRoles(id, data);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to update staff roles.'));
    }
  }
);

export const updateStaffStatus = createAsyncThunk(
  'rbac/updateStaffStatus',
  async ({ id, data }, { rejectWithValue }) => {
    try {
      return await rbacApi.updateStaffStatus(id, data);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to update staff status.'));
    }
  }
);

export const revokeStaffSessions = createAsyncThunk(
  'rbac/revokeStaffSessions',
  async (id, { rejectWithValue }) => {
    try {
      return await rbacApi.revokeStaffSessions(id);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to revoke staff sessions.'));
    }
  }
);

export const fetchStaffPermissions = createAsyncThunk(
  'rbac/fetchStaffPermissions',
  async (id, { rejectWithValue }) => {
    try {
      return await rbacApi.getStaffPermissions(id);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load staff permissions.'));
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
