import axios from 'src/utils/axios';

const API = '/api/admin/settings/integrations';

export const integrationsApi = {
  get: () => axios.get(API).then((response) => response.data.data),
  update: (payload) => axios.put(API, payload).then((response) => response.data.data),
};
