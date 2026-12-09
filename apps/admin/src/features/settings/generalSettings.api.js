import axios from 'src/utils/axios';

const API = '/api/admin/settings/general';

export const generalSettingsApi = {
  get: () => axios.get(API).then((response) => response.data),
  update: (payload) => axios.put(API, payload).then((response) => response.data),
};
