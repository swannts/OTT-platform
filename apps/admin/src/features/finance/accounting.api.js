import axios from 'src/utils/axios';

const API = '/api/admin/finance/accounting';

export const accountingApi = {
  overview: (params) => axios.get(`${API}/overview`, { params }).then((r) => r.data.data),
  transitionPeriod: (data) => axios.post(`${API}/periods`, data).then((r) => r.data.data),
  taxRules: () => axios.get(`${API}/tax-rules`).then((r) => r.data.data),
  saveTaxRule: (data) => axios.post(`${API}/tax-rules`, data).then((r) => r.data.data),
  settlements: (params) => axios.get(`${API}/settlements`, { params }).then((r) => r.data),
  importSettlement: (data) => axios.post(`${API}/settlements/import`, data).then((r) => r.data.data),
  postSettlement: (batchId) => axios.post(`${API}/settlements/${batchId}/post-gl`).then((r) => r.data.data),
  glEntries: (params) => axios.get(`${API}/gl`, { params }).then((r) => r.data),
  postGlJournal: (data) => axios.post(`${API}/gl`, data).then((r) => r.data),
  documents: (params) => axios.get(`${API}/documents`, { params }).then((r) => r.data),
  storeDocument: (data) => axios.post(`${API}/documents`, data).then((r) => r.data.data),
  reviewDocument: (id, data) => axios.post(`${API}/documents/${id}/review`, data).then((r) => r.data.data),
  settleDocument: (id, data) => axios.post(`${API}/documents/${id}/settle`, data).then((r) => r.data.data),
  adjustments: (params) => axios.get(`${API}/adjustments`, { params }).then((r) => r.data),
  storeAdjustment: (data) => axios.post(`${API}/adjustments`, data).then((r) => r.data.data),
  reviewAdjustment: (id, data) => axios.post(`${API}/adjustments/${id}/review`, data).then((r) => r.data.data),
  policies: () => axios.get(`${API}/policies`).then((r) => r.data.data),
  savePolicy: (data) => axios.post(`${API}/policies`, data).then((r) => r.data.data),
  reconciliationReport: (params) => axios.get(`${API}/reconciliation-report`, { params }).then((r) => r.data.data),
  exportGl: (params) => axios.get(`${API}/export`, { params, responseType: 'blob' }).then((r) => r.data),
};
