import axios from 'src/utils/axios';

const API = '/api/admin/security/governance';

export const securityGovernanceApi = {
  overview: () => axios.get(`${API}/overview`).then((r) => r.data.data),
  updateMfaPolicy: (mfa_enforced) => axios.put(`${API}/mfa-policy`, { mfa_enforced }).then((r) => r.data.data),
  revokeSession: (tokenId) => axios.delete(`${API}/sessions/${tokenId}`).then((r) => r.data),
  requestTempPermission: (data) => axios.post(`${API}/temporary-permissions`, data).then((r) => r.data.data),
  approveTempPermission: (id) => axios.post(`${API}/temporary-permissions/${id}/approve`).then((r) => r.data.data),
  revokeTempPermission: (id) => axios.post(`${API}/temporary-permissions/${id}/revoke`).then((r) => r.data),
  storeDelegation: (data) => axios.post(`${API}/delegations`, data).then((r) => r.data.data),
  revokeDelegation: (id) => axios.post(`${API}/delegations/${id}/revoke`).then((r) => r.data),
  resetStaffMfa: (staffId, reason) => axios.post(`${API}/mfa/${staffId}/reset`, { reason }).then((r) => r.data),
  recordAccessReview: (data) => axios.post(`${API}/access-reviews`, data).then((r) => r.data.data),
  verifyAccessReviewRemediation: (reviewId, notes) => axios.post(`${API}/access-reviews/${reviewId}/verify-remediation`, { notes }).then((r) => r.data.data),
  accessReviewSubjects: (params) => axios.get(`${API}/access-review-subjects`, { params }).then((r) => r.data),
  accessReviewCampaigns: () => axios.get(`${API}/access-review-campaigns`).then((r) => r.data.data),
  accessReviewAssignments: () => axios.get(`${API}/access-review-assignments`).then((r) => r.data.data),
  createAccessReviewCampaign: (data) => axios.post(`${API}/access-review-campaigns`, data).then((r) => r.data.data),
  accessReviewCampaignItems: (id) => axios.get(`${API}/access-review-campaigns/${id}/items`).then((r) => r.data),
  reassignAccessReviewCampaignItem: (campaignId, itemId, data) => axios.post(`${API}/access-review-campaigns/${campaignId}/items/${itemId}/reassign`, data).then((r) => r.data),
  waiveAccessReviewCampaignItem: (campaignId, itemId, data) => axios.post(`${API}/access-review-campaigns/${campaignId}/items/${itemId}/waive`, data).then((r) => r.data),
  approveAccessReviewCampaignItemWaiver: (campaignId, itemId, data) => axios.post(`${API}/access-review-campaigns/${campaignId}/items/${itemId}/waive/approve`, data).then((r) => r.data),
  storeCase: (data) => axios.post(`${API}/cases`, data).then((r) => r.data.data),
  cases: (params) => axios.get(`${API}/cases`, { params }).then((r) => r.data),
  resolveCase: (id, data) => axios.post(`${API}/cases/${id}/resolve`, data).then((r) => r.data.data),
  caseEvents: (id) => axios.get(`${API}/cases/${id}/events`).then((r) => r.data.data),
  addCaseNote: (id, note) => axios.post(`${API}/cases/${id}/events`, { note }).then((r) => r.data.data),
};
