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
};
