import axios from 'src/utils/axios';

const API = '/api/admin/cms/pages';
const record = (response) => response.data?.data ?? response.data;

export const cmsPagesApi = {
  pages: (params) => axios.get(API, { params }).then((response) => response.data),
  page: (slug) => axios.get(`${API}/by-slug/${encodeURIComponent(slug)}`).then(record),
  revisions: (params) => axios.get(`${API}/revisions`, { params }).then((response) => response.data),
  createRevision: (payload) => axios.post(`${API}/revisions`, payload).then(record),
  updateRevision: (id, payload) => axios.patch(`${API}/revisions/${encodeURIComponent(id)}`, payload).then(record),
  submit: (id) => axios.post(`${API}/revisions/${encodeURIComponent(id)}/submit`).then(record),
  approve: (id, payload) => axios.post(`${API}/revisions/${encodeURIComponent(id)}/approve`, payload).then(record),
  reject: (id, payload) => axios.post(`${API}/revisions/${encodeURIComponent(id)}/reject`, payload).then(record),
};
