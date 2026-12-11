import axios from 'src/utils/axios';

const API = '/api/admin/customers';

export const customersApi = {
  list: (params) => axios.get(API, { params }).then((response) => response.data),
  get: (id) => axios.get(`${API}/${id}`).then((response) => response.data.data),
  update: (id, payload) => axios.patch(`${API}/${id}`, payload).then((response) => response.data.data),
  setStatus: (id, payload) => axios.patch(`${API}/${id}/status`, payload).then((response) => response.data.data),
  sendPasswordReset: (id, payload) => axios.post(`${API}/${id}/password-reset`, payload),
  notes: (id) => axios.get(`${API}/${id}/notes`).then((response) => {
    const payload = response.data?.data;
    return Array.isArray(payload) ? payload : Array.isArray(payload?.data) ? payload.data : [];
  }),
  addNote: (id, payload) => axios.post(`${API}/${id}/notes`, payload).then((response) => response.data.data),
};
