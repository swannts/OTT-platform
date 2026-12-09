import axios from 'src/utils/axios';

const API = '/api/admin/marketing';

export const marketingApi = {
  dashboard: () => axios.get(`${API}/dashboard`).then((response) => response.data.data),
  campaigns: () => axios.get(`${API}/campaigns?per_page=100`).then((response) => response.data.data),
  createCampaign: (data) => axios.post(`${API}/campaigns`, data).then((response) => response.data.data),
  updateCampaign: (id, data) => axios.put(`${API}/campaigns/${id}`, data).then((response) => response.data.data),
  submit: (id) => axios.post(`${API}/campaigns/${id}/submit`).then((response) => response.data.data),
  approve: (id) => axios.post(`${API}/campaigns/${id}/approve`).then((response) => response.data.data),
  reject: (id, data) => axios.post(`${API}/campaigns/${id}/reject`, data).then((response) => response.data.data),
  schedule: (id, data) => axios.post(`${API}/campaigns/${id}/schedule`, data).then((response) => response.data.data),
  pause: (id) => axios.post(`${API}/campaigns/${id}/pause`).then((response) => response.data.data),
  analytics: (id) => axios.get(`${API}/campaigns/${id}/analytics`).then((response) => response.data.data),
  segments: () => axios.get(`${API}/segments`).then((response) => response.data.data),
  banners: () => axios.get(`${API}/banners?per_page=100`).then((response) => response.data.data),
  bannerContentTypes: () => axios.get(`${API}/banners/content-types`).then((response) => response.data.data.content_types),
  uploadBannerArtwork: (file) => {
    const body = new FormData();
    body.append('image', file);
    return axios.post(`${API}/banners/artwork`, body).then((response) => response.data.data);
  },
  createBanner: (data) => axios.post(`${API}/banners`, data).then((response) => response.data.data),
  updateBanner: (id, data) => axios.put(`${API}/banners/${id}`, data).then((response) => response.data.data),
  deleteBanner: (id) => axios.delete(`${API}/banners/${id}`).then((response) => response.data.data),
  homepage: () => axios.get(`${API}/homepage`).then((response) => response.data.data),
  homepageCatalog: (search = '', contentType = 'movie') => axios.get(`${API}/homepage/catalog`, { params: { content_type: contentType, ...(search.trim() ? { search: search.trim() } : {}), per_page: 20 } }).then((response) => response.data.data),
  updateHomepage: (data) => axios.put(`${API}/homepage`, data).then((response) => response.data.data),
  saveHomepageDraft: (data) => axios.post(`${API}/homepage/draft`, data).then((response) => response.data.data),
  previewHomepageDraft: (data) => axios.post(`${API}/homepage/preview`, data).then((response) => response.data.data),
  scheduleHomepage: (data) => axios.post(`${API}/homepage/schedule`, data).then((response) => response.data.data),
  homepageRevisions: () => axios.get(`${API}/homepage/revisions?per_page=20`).then((response) => response.data),
  rollbackHomepageRevision: (id) => axios.post(`${API}/homepage/revisions/${id}/rollback`).then((response) => response.data.data),
};
