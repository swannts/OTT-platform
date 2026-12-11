import axios from 'src/utils/axios';

const HUB = '/api/admin/analytics/hub';

export const analyticsHubApi = {
  metricDefinitions: () => axios.get(`${HUB}/metric-definitions`).then((r) => r.data.data),
  content: (params) => axios.get(`${HUB}/content`, { params }).then((r) => r.data.data),
  contentSearch: (params) => axios.get(`${HUB}/content/search`, { params }).then((r) => r.data.data),
  previewPosition: (params) => axios.get(`${HUB}/content/preview-position`, { params }).then((r) => r.data.data),
  retention: (params) => axios.get(`${HUB}/content/retention`, { params }).then((r) => r.data.data),
  seriesProgression: (entertainmentId, params) =>
    axios.get(`${HUB}/content/series/${encodeURIComponent(entertainmentId)}/progression`, { params }).then((r) => r.data.data),
  profitability: (params) => axios.get(`${HUB}/content/profitability`, { params }).then((r) => r.data.data),
  storeCost: (data) => axios.post(`${HUB}/content/costs`, data).then((r) => r.data),
  attributionPolicies: () => axios.get(`${HUB}/attribution-policies`).then((r) => r.data.data),
  saveAttributionPolicy: (policyKey, data) =>
    axios.put(`${HUB}/attribution-policies/${encodeURIComponent(policyKey)}`, data).then((r) => r.data.data),
  revenue: (params) => axios.get(`${HUB}/revenue`, { params }).then((r) => r.data.data),
  subscribers: (params) => axios.get(`${HUB}/subscribers`, { params }).then((r) => r.data.data),
  audience: (params) => axios.get(`${HUB}/audience`, { params }).then((r) => r.data.data),
  streaming: (params) => axios.get(`${HUB}/streaming`, { params }).then((r) => r.data.data),
  commercial: (params) => axios.get(`${HUB}/commercial`, { params }).then((r) => r.data.data),
  dashboards: () => axios.get(`${HUB}/custom-dashboards`).then((r) => r.data.data),
  metricWidget: (params) => axios.get(`${HUB}/custom-dashboards/metric-widget`, { params }).then((r) => r.data.data),
  storeDashboard: (data) => axios.post(`${HUB}/custom-dashboards`, data).then((r) => r.data.data),
  updateDashboard: (id, data) => axios.put(`${HUB}/custom-dashboards/${encodeURIComponent(id)}`, data).then((r) => r.data.data),
  deleteDashboard: (id) => axios.delete(`${HUB}/custom-dashboards/${encodeURIComponent(id)}`).then((r) => r.data),
  domainSummary: (domain, params) => axios.get(`${HUB}/domain-summary`, { params: { domain, ...(params || {}) } }).then((r) => r.data.data),
  entityAnalytics: (entityType, entityId, params) =>
    axios.get(`${HUB}/entity`, { params: { entity_type: entityType, entity_id: entityId, ...(params || {}) } }).then((r) => r.data.data),
  alerts: (params) => axios.get(`${HUB}/alerts`, { params }).then((r) => r.data.data),
  storeAlertRule: (data) => axios.post(`${HUB}/alerts/rules`, data).then((r) => r.data.data),
  decideAlertEvent: (eventId, action) =>
    axios.post(`${HUB}/alerts/events/${eventId}/decide`, { action }).then((r) => r.data.data),
};
