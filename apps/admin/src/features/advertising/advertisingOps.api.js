import axios from 'src/utils/axios';

const API = '/api/admin/advertising/ops';

export const advertisingOpsApi = {
  overview: () => axios.get(`${API}/overview`).then((r) => r.data.data),
  storeAgency: (data) => axios.post(`${API}/agencies`, data).then((r) => r.data.data),
  storeAdvertiser: (data) => axios.post(`${API}/advertisers`, data).then((r) => r.data.data),
  storeDisplayCampaign: (data) => axios.post(`${API}/display-campaigns`, data).then((r) => r.data.data),
  approveDisplayCampaign: (id) => axios.post(`${API}/display-campaigns/${id}/approve`).then((r) => r.data.data),
  storeInvoice: (data) => axios.post(`${API}/invoices`, data).then((r) => r.data.data),
  storeExperiment: (data) => axios.post('/api/admin/marketing/experiments', data).then((r) => r.data.data),
};
