import axios from 'src/utils/axios';

const API = '/api/admin/finance/royalties';

export const royaltiesApi = {
  rules: (params) => axios.get(`${API}/rules`, { params }).then((r) => r.data),
  storeRule: (data) => axios.post(`${API}/rules`, data).then((r) => r.data.data),
  approveRule: (id) => axios.post(`${API}/rules/${id}/approve`).then((r) => r.data.data),
  statements: (params) => axios.get(`${API}/statements`, { params }).then((r) => r.data),
  generateStatement: (data) => axios.post(`${API}/statements`, data).then((r) => r.data.data),
  decideStatement: (id, data) => axios.post(`${API}/statements/${id}/decision`, data).then((r) => r.data.data),
  addAdjustment: (id, data) => axios.post(`${API}/statements/${id}/adjustments`, data).then((r) => r.data.data),
  disputes: (params) => axios.get(`${API}/disputes`, { params }).then((r) => r.data),
  storeDispute: (data) => axios.post(`${API}/disputes`, data).then((r) => r.data.data),
  resolveDispute: (id, data) => axios.post(`${API}/disputes/${id}/resolve`, data).then((r) => r.data.data),
  getAcquisitionCommercials: (opportunityId) => axios.get(`${API}/acquisitions/${opportunityId}/commercials`).then((r) => r.data.data),
  fulfillAcquisitionObligation: (opportunityId, obligationId, data) => axios.post(`${API}/acquisitions/${opportunityId}/obligations/${obligationId}/fulfill`, data).then((r) => r.data.data),
  partnerCommissions: (partnerId) => axios.get(`${API}/partners/${partnerId}/commissions`).then((r) => r.data.data),
  storePartnerCommission: (partnerId, data) => axios.post(`${API}/partners/${partnerId}/commissions`, data).then((r) => r.data.data),
  approvePartnerCommission: (commissionId) => axios.post(`${API}/commissions/${commissionId}/approve`).then((r) => r.data.data),
  partnerFinancialSummary: (partnerId) => axios.get(`${API}/partners/${partnerId}/financial-summary`).then((r) => r.data.data),
};
