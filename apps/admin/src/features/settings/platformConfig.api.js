import axios from 'src/utils/axios';

const API = '/api/admin/enterprise/ops';

export const platformConfigApi = {
  overview: () => axios.get(`${API}/overview`).then((r) => r.data.data),
  saveTranscodeProfile: (data) => axios.post(`${API}/transcode-profiles`, data).then((r) => r.data.data),
  saveAlertThreshold: (data) => axios.post(`${API}/alert-thresholds`, data).then((r) => r.data.data),
  saveFeatureFlag: (data) => axios.post(`${API}/feature-flags`, data).then((r) => r.data.data),
  savePlatformSettings: (data) => axios.put(`${API}/platform-settings`, data).then((r) => r.data.data),
  saveTranslation: (data) => axios.post(`${API}/translations`, data).then((r) => r.data),
  saveApprovalPolicy: (data) => axios.post(`${API}/approval-policies`, data).then((r) => r.data.data),
  storeRecurringTask: (data) => axios.post(`${API}/recurring-tasks`, data).then((r) => r.data.data),
};
