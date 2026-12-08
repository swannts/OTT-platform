import axios from 'src/utils/axios';

const API = '/api/admin/tasks';

export const tasksApi = {
  list: (params) => axios.get(API, { params }).then((response) => response.data),
  assignees: (params) => axios.get(`${API}/assignees`, { params }).then((response) => response.data),
  departments: () => axios.get(`${API}/departments`).then((response) => response.data),
  get: (id) => axios.get(`${API}/${encodeURIComponent(id)}`).then((response) => response.data),
  create: (data) => axios.post(API, data).then((response) => response.data),
  update: (id, data) => axios.patch(`${API}/${encodeURIComponent(id)}`, data).then((response) => response.data),
  bulkUpdate: (data) => axios.post(`${API}/bulk`, data).then((response) => response.data),
  comment: (id, body) => axios.post(`${API}/${encodeURIComponent(id)}/comments`, { body }).then((response) => response.data),
};
