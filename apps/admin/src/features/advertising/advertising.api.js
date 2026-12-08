import axios from 'src/utils/axios';

const base = '/api/admin/advertising/campaigns';

export const advertisingApi = {
  campaigns: (params) => axios.get(base, { params }).then((response) => response.data),
  revisions: (params) => axios.get(`${base}/revisions`, { params }).then((response) => response.data),
  targets: (params) => axios.get(`${base}/targets`, { params }).then((response) => response.data),
  createRevision: (data) => axios.post(`${base}/revisions`, data).then((response) => response.data),
  updateRevision: (id, data) => axios.patch(`${base}/revisions/${encodeURIComponent(id)}`, data).then((response) => response.data),
  submit: (id) => axios.post(`${base}/revisions/${encodeURIComponent(id)}/submit`).then((response) => response.data),
  approve: (id, data) => axios.post(`${base}/revisions/${encodeURIComponent(id)}/approve`, data).then((response) => response.data),
  reject: (id, data) => axios.post(`${base}/revisions/${encodeURIComponent(id)}/reject`, data).then((response) => response.data),
  pause: (id, data) => axios.post(`${base}/${encodeURIComponent(id)}/pause`, data).then((response) => response.data),
};
