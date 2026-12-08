import axios from 'src/utils/axios';

const API = '/api/admin/cms/blogs';

export const cmsBlogsApi = {
  blogs: (params) => axios.get(API, { params }).then((response) => response.data),
  blog: (slug) => axios.get(`${API}/by-slug/${encodeURIComponent(slug)}`).then((response) => response.data.data),
  revisions: (params) => axios.get(`${API}/revisions`, { params }).then((response) => response.data),
  revision: (id) => axios.get(`${API}/revisions/${encodeURIComponent(id)}`).then((response) => response.data.data),
  createRevision: (data) => axios.post(`${API}/revisions`, data).then((response) => response.data.data),
  updateRevision: (id, data) => axios.patch(`${API}/revisions/${encodeURIComponent(id)}`, data).then((response) => response.data.data),
  submit: (id) => axios.post(`${API}/revisions/${encodeURIComponent(id)}/submit`).then((response) => response.data.data),
  approve: (id, data) => axios.post(`${API}/revisions/${encodeURIComponent(id)}/approve`, data).then((response) => response.data.data),
  reject: (id, data) => axios.post(`${API}/revisions/${encodeURIComponent(id)}/reject`, data).then((response) => response.data.data),
};
