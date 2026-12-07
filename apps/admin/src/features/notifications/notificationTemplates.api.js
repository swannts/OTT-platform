import axios from 'src/utils/axios';

const API = '/api/admin/notification-templates';

export const notificationTemplatesApi = {
  list: (params) => axios.get(API, { params }).then((response) => response.data),
  get: (id) => axios.get(`${API}/${encodeURIComponent(id)}`).then((response) => response.data),
  update: (id, payload) => axios.put(`${API}/${encodeURIComponent(id)}`, payload).then((response) => response.data),
};
