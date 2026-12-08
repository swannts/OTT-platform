import axios from 'src/utils/axios';

export const ppvApi = {
  offers: (params) => axios.get('/api/admin/ppv/operations', { params }).then((response) => response.data),
};
