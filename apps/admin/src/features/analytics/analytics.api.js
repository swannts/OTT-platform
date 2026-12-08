import axios from 'src/utils/axios';

const API = '/api/admin/analytics';

export const analyticsApi = {
  dashboard: (params) => axios.get(`${API}/overview`, { params }).then((r) => r.data.data),
  realtime: () => axios.get(`${API}/realtime`).then((r) => r.data.data),
  reports: () => axios.get(`${API}/reports`).then((r) => r.data.data),
  report: (id) => axios.get(`${API}/reports/${id}`).then((r) => r.data.data),
  downloadReportCsv: (id) => axios.get(`${API}/reports/${id}/download`, { responseType: 'blob' }).then((r) => r.data),
  scheduleReport: (data) => axios.post(`${API}/reports`, data).then((r) => r.data.data),
  cancelReport: (id) => axios.post(`${API}/reports/${id}/cancel`).then((r) => r.data.data),
  export: (params) => axios.get(`${API}/export`, { params, responseType: 'blob' }).then((r) => r.data),
};
