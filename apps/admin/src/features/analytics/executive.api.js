import axios from 'src/utils/axios';

export const executiveApi = {
  overview: (params) => axios.get('/api/admin/executive/overview', { params }).then((r) => r.data.data),
  saveTarget: (data) => axios.post('/api/admin/executive/targets', data).then((r) => r.data),
};
