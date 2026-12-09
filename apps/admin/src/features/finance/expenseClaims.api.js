import axios from 'src/utils/axios';

const API = '/api/admin/finance/expenses';

export const expenseClaimsApi = {
  summary: () => axios.get(`${API}/summary`).then((response) => response.data.data),
  list: (params) => axios.get(API, { params }).then((response) => response.data),
  create: (data) => axios.post(API, data).then((response) => response.data),
  review: (id, data) => axios.post(`${API}/${id}/review`, data).then((response) => response.data.data),
};
