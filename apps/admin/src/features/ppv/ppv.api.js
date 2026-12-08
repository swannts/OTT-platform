import axios from 'src/utils/axios';

export const ppvApi = {
  offers: (params) => axios.get('/api/admin/ppv/operations', { params }).then((response) => response.data),
  extendRental: (ppvId, data) => axios.post(`/api/admin/ppv/rentals/${ppvId}/extend`, data).then((response) => response.data.data),
  revenueReport: (params) => axios.get('/api/admin/ppv/revenue-report', { params }).then((response) => response.data),
};
