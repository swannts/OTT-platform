import axios from 'src/utils/axios';

export const subscriptionOpsApi = {
  adjustments: (params) => axios.get('/api/admin/subscriptions/adjustments', { params }).then((r) => r.data),
  requestAdjustment: (data) => axios.post('/api/admin/subscriptions/adjustments', data).then((r) => r.data.data),
  reviewAdjustment: (id, data) => axios.post(`/api/admin/subscriptions/adjustments/${id}/review`, data).then((r) => r.data.data),
  revokeAdjustment: (id, data) => axios.post(`/api/admin/subscriptions/adjustments/${id}/revoke`, data).then((r) => r.data.data),
  reconcileCustomer: (customerId) => axios.post(`/api/admin/subscriptions/reconcile/${customerId}`).then((r) => r.data.data),
};
