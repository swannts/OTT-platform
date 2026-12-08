import axios from 'src/utils/axios';

const base = '/api/admin/automation';

export const automationApi = {
  rules: (params) => axios.get(`${base}/rules`, { params }).then((response) => response.data),
  versions: (id) => axios.get(`${base}/rules/${encodeURIComponent(id)}/versions`).then((response) => response.data),
  executions: (params) => axios.get(`${base}/executions`, { params }).then((response) => response.data),
  retryExecution: (id, data) => axios.post(`${base}/executions/${encodeURIComponent(id)}/retry`, data).then((response) => response.data),
  createRule: (data) => axios.post(`${base}/rules`, data).then((response) => response.data),
  setStatus: (id, data) => axios.patch(`${base}/rules/${encodeURIComponent(id)}/status`, data).then((response) => response.data),
};
