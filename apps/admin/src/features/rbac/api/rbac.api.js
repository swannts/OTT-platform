import axios from 'src/utils/axios';

const base = '/api/admin';

export const rbacApi = {
  approvalInbox: (params) => axios.get(`${base}/approvals/inbox`, { params }).then((response) => response.data),
  approvalReviewers: (params) => axios.get(`${base}/approvals/reviewers`, { params }).then((response) => response.data),
  assignApproval: (domain, subjectId, data) => axios.put(`${base}/approvals/${domain}/${encodeURIComponent(subjectId)}/assignment`, data).then((response) => response.data),
  approvalAssignmentHistory: (domain, subjectId) => axios.get(`${base}/approvals/${domain}/${encodeURIComponent(subjectId)}/assignment-history`).then((response) => response.data),
  listRoles: (params) => axios.get(`${base}/roles`, { params }).then((response) => response.data),
  getRole: (id) => axios.get(`${base}/roles/${id}`).then((response) => response.data),
  createRole: (data) => axios.post(`${base}/roles`, data).then((response) => response.data),
  updateRole: (id, data) =>
    axios.put(`${base}/roles/${id}`, data).then((response) => response.data),
  deleteRole: (id) => axios.delete(`${base}/roles/${id}`).then((response) => response.data),
  listPermissions: (params) =>
    axios.get(`${base}/permissions`, { params }).then((response) => response.data),
  listStaff: (params) => axios.get(`${base}/staff`, { params }).then((response) => response.data),
  listDepartments: (params) => axios.get(`${base}/departments`, { params }).then((response) => response.data),
  getDepartment: (id) => axios.get(`${base}/departments/${encodeURIComponent(id)}`).then((response) => response.data),
  departmentStaffOptions: (params) => axios.get(`${base}/departments/staff-options`, { params }).then((response) => response.data),
  createDepartment: (data) => axios.post(`${base}/departments`, data).then((response) => response.data),
  updateDepartment: (id, data) => axios.put(`${base}/departments/${encodeURIComponent(id)}`, data).then((response) => response.data),
  listPartners: (params) => axios.get(`${base}/partners`, { params }).then((response) => response.data),
  getPartner: (id) => axios.get(`${base}/partners/${encodeURIComponent(id)}`).then((response) => response.data),
  createPartner: (data) => axios.post(`${base}/partners`, data).then((response) => response.data),
  updatePartner: (id, data) => axios.put(`${base}/partners/${encodeURIComponent(id)}`, data).then((response) => response.data),
  submitPartner: (id, data) => axios.post(`${base}/partners/${encodeURIComponent(id)}/submit`, data).then((response) => response.data),
  decidePartner: (id, data) => axios.post(`${base}/partners/${encodeURIComponent(id)}/decision`, data).then((response) => response.data),
  inviteStaff: (data) =>
    axios.post(`${base}/staff/invitations`, data).then((response) => response.data),
  updateStaffRoles: (id, data) =>
    axios.put(`${base}/staff/${id}/roles`, data).then((response) => response.data),
  updateStaffStatus: (id, data) =>
    axios.patch(`${base}/staff/${id}/status`, data).then((response) => response.data),
  revokeStaffSessions: (id) =>
    axios.post(`${base}/staff/${id}/sessions/revoke`).then((response) => response.data),
  getStaffPermissions: (id) =>
    axios.get(`${base}/staff/${id}/permissions`).then((response) => response.data),
  listAuditLogs: (params) =>
    axios.get(`${base}/audit-logs`, { params }).then((response) => response.data),
  auditExportUrl: (params) => {
    const query = new URLSearchParams(params).toString();
    return `${base}/audit-logs/export${query ? `?${query}` : ''}`;
  },
  acceptInvitation: (data) =>
    axios.post('/api/admin/invitations/accept', data).then((response) => response.data),
  contentReviewQueue: (params) => axios.get(`${base}/content/review-queue`, { params }).then((response) => response.data),
  contentDuplicates: (params) => axios.get(`${base}/content/duplicates`, { params }).then((response) => response.data),
  contentSuitabilityCriteria: (params) => axios.get(`${base}/content/suitability/criteria`, { params }).then((response) => response.data),
  createContentSuitabilityCriterion: (data) => axios.post(`${base}/content/suitability/criteria`, data).then((response) => response.data),
  updateContentSuitabilityCriterion: (id, data) => axios.put(`${base}/content/suitability/criteria/${encodeURIComponent(id)}`, data).then((response) => response.data),
  getContentSuitabilityAssessment: (id) => axios.get(`${base}/content/reviews/${id}/suitability`).then((response) => response.data),
  saveContentSuitabilityAssessment: (id, data) => axios.put(`${base}/content/reviews/${id}/suitability`, data).then((response) => response.data),
  searchPublishedContent: (params) => axios.get(`${base}/content/published-search`, { params }).then((response) => response.data),
  contentReleaseCalendar: (params) => axios.get(`${base}/content/release-calendar`, { params }).then((response) => response.data),
  contentLicenseWindow: (type, id) =>
    axios.get(`${base}/content/${encodeURIComponent(type)}/${encodeURIComponent(id)}/license-window`).then((response) => response.data),
  updateContentLicenseWindow: (type, id, data) =>
    axios.put(`${base}/content/${encodeURIComponent(type)}/${encodeURIComponent(id)}/license-window`, data).then((response) => response.data),
  contentRightsContracts: (params) => axios.get(`${base}/content-rights/contracts`, { params }).then((response) => response.data),
  createContentRightsContract: (data) => axios.post(`${base}/content-rights/contracts`, data).then((response) => response.data),
  deactivateContentRightsContract: (id, data) => axios.post(`${base}/content-rights/contracts/${id}/deactivate`, data).then((response) => response.data),
  replaceContentRightsContract: (id, data) => axios.post(`${base}/content-rights/contracts/${id}/replace`, data).then((response) => response.data),
  uploadContentRightsDocument: (id, file) => { const body = new FormData(); body.append('document', file); return axios.post(`${base}/content-rights/contracts/${id}/document`, body).then((response) => response.data); },
  contentAcquisitionLicensors: (params) => axios.get(`${base}/content-acquisitions/licensors`, { params }).then((response) => response.data),
  createContentAcquisitionLicensor: (data) => axios.post(`${base}/content-acquisitions/licensors`, data).then((response) => response.data),
  updateContentAcquisitionLicensor: (id, data) => axios.put(`${base}/content-acquisitions/licensors/${encodeURIComponent(id)}`, data).then((response) => response.data),
  contentAcquisitionOpportunities: (params) => axios.get(`${base}/content-acquisitions/opportunities`, { params }).then((response) => response.data),
  createContentAcquisitionOpportunity: (data) => axios.post(`${base}/content-acquisitions/opportunities`, data).then((response) => response.data),
  updateContentAcquisitionOpportunity: (id, data) => axios.put(`${base}/content-acquisitions/opportunities/${encodeURIComponent(id)}`, data).then((response) => response.data),
  submitContentAcquisitionOpportunity: (id) => axios.post(`${base}/content-acquisitions/opportunities/${encodeURIComponent(id)}/submit`).then((response) => response.data),
  decideContentAcquisitionOpportunity: (id, data) => axios.post(`${base}/content-acquisitions/opportunities/${encodeURIComponent(id)}/decision`, data).then((response) => response.data),
  contentAcquisitionNegotiations: (id) => axios.get(`${base}/content-acquisitions/opportunities/${encodeURIComponent(id)}/negotiations`).then((response) => response.data),
  recordContentAcquisitionNegotiation: (id, data) => axios.post(`${base}/content-acquisitions/opportunities/${encodeURIComponent(id)}/negotiations`, data).then((response) => response.data),
  submitContent: (id, data = {}) => axios.post(`${base}/content/${encodeURIComponent(id)}/submit`, data).then((response) => response.data),
  submitContentRevision: (type, id, data) => axios.post(`${base}/content/${encodeURIComponent(type)}/${encodeURIComponent(id)}/revisions`, data).then((response) => response.data),
  approveContent: (id, data) => axios.post(`${base}/content/reviews/${id}/approve`, data).then((response) => response.data),
  rejectContent: (id, data) => axios.post(`${base}/content/reviews/${id}/reject`, data).then((response) => response.data),
  publishContent: (id) => axios.post(`${base}/content/reviews/${id}/publish`).then((response) => response.data),
  contentPublicationReadiness: (id) => axios.get(`${base}/content/reviews/${id}/readiness`).then((response) => response.data),
  searchArchiveableContent: (params) => axios.get(`${base}/content/archives/search`, { params }).then((response) => response.data),
  listContentArchives: (params) => axios.get(`${base}/content/archives`, { params }).then((response) => response.data),
  archiveContent: (contentType, contentId, data) => axios.post(`${base}/content/archives/${encodeURIComponent(contentType)}/${encodeURIComponent(contentId)}`, data).then((response) => response.data),
  archiveContentMany: (contentType, data) => axios.post(`${base}/content/archives/${encodeURIComponent(contentType)}/bulk`, data).then((response) => response.data),
  restoreArchivedContent: (archiveId, data) => axios.post(`${base}/content/archives/${encodeURIComponent(archiveId)}/restore`, data).then((response) => response.data),
  mediaOverview: () => axios.get(`${base}/media/overview`).then((response) => response.data),
  subscriptionsOverview: () => axios.get(`${base}/subscriptions/overview`).then((response) => response.data),
  financeOverview: () => axios.get(`${base}/finance/overview`).then((response) => response.data),
  marketingOverview: () => axios.get(`${base}/marketing/overview`).then((response) => response.data),
  analyticsOverview: () => axios.get(`${base}/analytics/overview`).then((response) => {
    const { audience, subscriptions, content, revenue, playback } = response.data.data;
    return { data: {
      active_accounts: audience?.active_accounts ?? null,
      new_subscribers: subscriptions?.new_subscribers ?? audience?.new_subscribers ?? null,
      watch_hours: content?.watch_hours ?? null,
      paid_payments: revenue?.paid_payment_count ?? null,
      playback_startup_failures: playback?.startup_failures ?? null,
      mrr_by_currency: subscriptions?.mrr_by_currency?.map((item) => `${item.currency} ${item.mrr}`).join(', ') ?? null,
    } };
  }),
  operationsOverview: () => axios.get(`${base}/operations/overview`).then((response) => response.data),
  operationsHealth: () => axios.get(`${base}/operations/health`).then((response) => response.data),
  operationsPlayback: (params) => axios.get(`${base}/operations/playback`, { params }).then((response) => response.data),
  operationsLogs: (params) => axios.get(`${base}/operations/logs`, { params }).then((response) => response.data),
  operationsJobs: (params) => axios.get(`${base}/operations/jobs`, { params }).then((response) => response.data),
  retryOperationsJob: (id) => axios.post(`${base}/operations/jobs/${encodeURIComponent(id)}/retry`).then((response) => response.data),
  operationsIncidents: (params) => axios.get(`${base}/operations/incidents`, { params }).then((response) => response.data),
  liveTvCategories: () => axios.get(`${base}/live-tv/operations/categories`).then((response) => response.data),
  liveTvChannels: () => axios.get(`${base}/live-tv/operations/channels`).then((response) => response.data),
  createLiveTvChannel: (data) => axios.post(`${base}/live-tv/operations/channels`, data).then((response) => response.data),
  updateLiveTvChannel: (id, data) => axios.put(`${base}/live-tv/operations/channels/${encodeURIComponent(id)}`, data).then((response) => response.data),
  deleteLiveTvChannel: (id) => axios.delete(`${base}/live-tv/operations/channels/${encodeURIComponent(id)}`).then((response) => response.data),
  probeLiveTvChannel: (id) => axios.post(`${base}/live-tv/operations/channels/${encodeURIComponent(id)}/probe`).then((response) => response.data),
  liveTvProbeHistory: (id, params) => axios.get(`${base}/live-tv/operations/channels/${encodeURIComponent(id)}/probe-history`, { params }).then((response) => response.data),
  liveTvSchedules: (params) => axios.get(`${base}/live-tv/operations/schedules`, { params }).then((response) => response.data),
  createLiveTvSchedule: (data) => axios.post(`${base}/live-tv/operations/schedules`, data).then((response) => response.data),
  updateLiveTvSchedule: (id, data) => axios.put(`${base}/live-tv/operations/schedules/${id}`, data).then((response) => response.data),
  transitionLiveTvSchedule: (id, data) => axios.patch(`${base}/live-tv/operations/schedules/${id}/status`, data).then((response) => response.data),
  updateLiveTvChannelStatus: (id, data) => axios.patch(`${base}/live-tv/operations/channels/${encodeURIComponent(id)}/status`, data).then((response) => response.data),
  createOperationsIncident: (data) => axios.post(`${base}/operations/incidents`, data).then((response) => response.data),
  updateOperationsIncident: (id, data) => axios.patch(`${base}/operations/incidents/${id}`, data).then((response) => response.data),
};
