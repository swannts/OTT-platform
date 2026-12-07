import axios from 'src/utils/axios';

const API = '/api/admin/finance/budgets';

export const budgetsApi = {
  list: (params) => axios.get(API, { params }).then((response) => response.data),
  create: (data) => axios.post(API, data).then((response) => response.data),
  review: (id, data) => axios.post(`${API}/${id}/review`, data).then((response) => response.data.data),
};
