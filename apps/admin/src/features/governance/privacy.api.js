import axios from 'src/utils/axios';

const base = '/api/admin/privacy/requests';

export const privacyApi = {
  list: (params) => axios.get(base, { params }).then((response) => response.data),
  show: (id) => axios.get(`${base}/${encodeURIComponent(id)}`).then((response) => response.data.data),
  startReview: (id) => axios.post(`${base}/${encodeURIComponent(id)}/start-review`).then((response) => response.data.data),
  decide: (id, data) => axios.post(`${base}/${encodeURIComponent(id)}/decision`, data).then((response) => response.data.data),
  resolve: (id, data) => axios.post(`${base}/${encodeURIComponent(id)}/resolve`, data).then((response) => response.data.data),
  retryExecution: (id) => axios.post(`${base}/${encodeURIComponent(id)}/retry-execution`).then((response) => response.data.data),
  downloadExport: (id) => axios.get(`${base}/${encodeURIComponent(id)}/export`, { responseType: 'blob' }).then((response) => response.data),
};
