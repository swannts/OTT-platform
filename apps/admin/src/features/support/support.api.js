import axios from 'src/utils/axios';

const API = '/api/admin/support';

export const supportApi = {
  overview: () => axios.get(`${API}/overview`).then((r) => r.data.data),
  responseTemplates: () => axios.get(`${API}/response-templates`).then((r) => r.data.data),
  saveResponseTemplate: (id, data) => (id
    ? axios.put(`${API}/response-templates/${id}`, data)
    : axios.post(`${API}/response-templates`, data)).then((r) => r.data.data),
  slaPolicies: () => axios.get(`${API}/sla-policies`).then((r) => r.data.data),
  saveSlaPolicy: (category, priority, data) => axios.put(`${API}/sla-policies/${category}/${priority}`, data).then((r) => r.data.data),
  customers: (search) => axios.get(`${API}/customers`, { params: { search, per_page: 25 } }).then((r) => r.data),
  customer: (id) => axios.get(`${API}/customers/${id}`).then((r) => r.data.data),
  payments: (id) => axios.get(`${API}/customers/${id}/payments`).then((r) => r.data.data),
  devices: (id) => axios.get(`${API}/customers/${id}/devices`).then((r) => r.data.data),
  playback: (id) => axios.get(`${API}/customers/${id}/playback`).then((r) => r.data.data),
  revoke: (customerId, deviceId) => axios.post(`${API}/customers/${customerId}/devices/${deviceId}/revoke`),
  revokePlaybackSession: (customerId, sessionId) => axios.post(`${API}/customers/${customerId}/playback-sessions/${sessionId}/revoke`),
  tickets: (params = {}) => axios.get(`${API}/tickets`, { params }).then((r) => r.data),
  assignees: () => axios.get(`${API}/assignees`).then((r) => r.data.data),
  ticket: (id) => axios.get(`${API}/tickets/${id}`).then((r) => r.data.data),
  createTicket: (data) => axios.post(`${API}/tickets`, data).then((r) => r.data.data),
  updateTicket: (id, data) => axios.patch(`${API}/tickets/${id}`, data).then((r) => r.data.data),
  addNote: (id, note) => axios.post(`${API}/tickets/${id}/notes`, { note }).then((r) => r.data.data),
  logFirstResponse: (id, data) => axios.post(`${API}/tickets/${id}/first-response`, data).then((r) => r.data.data),
  escalate: (id, data) => axios.post(`${API}/tickets/${id}/escalate`, data).then((r) => r.data.data),
  reply: (id, message) => axios.post(`${API}/tickets/${id}/reply`, { message }).then((r) => r.data.data),
  attachments: (id) => axios.get(`${API}/tickets/${id}/attachments`).then((r) => r.data.data),
  uploadAttachment: (id, file) => {
    const formData = new FormData();
    formData.append('file', file);
    return axios.post(`${API}/tickets/${id}/attachments`, formData, { headers: { 'Content-Type': 'multipart/form-data' } }).then((r) => r.data.data);
  },
  downloadAttachment: (id, attachmentId) => axios.get(`${API}/tickets/${id}/attachments/${attachmentId}/download`, { responseType: 'blob' }).then((r) => r.data),
  survey: (id) => axios.get(`${API}/tickets/${id}/survey`).then((r) => r.data.data),
  submitSurvey: (id, data) => axios.post(`${API}/tickets/${id}/survey`, data).then((r) => r.data.data),
  escalateBreachedSla: (limit = 100) => axios.post(`${API}/sla/escalate-breached`, { limit }).then((r) => r.data.data),
};
