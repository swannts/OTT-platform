import axios from 'src/utils/axios';

const API = '/api/admin';

export const catalogApi = {
  listEntertainments: (params) => axios.get(`${API}/entertainments`, { params }).then((r) => r.data),
  getEntertainment: (id) => axios.get(`${API}/entertainments/${encodeURIComponent(id)}`).then((r) => r.data.data),
  createEntertainment: (data) => axios.post(`${API}/entertainments`, data).then((r) => r.data),
  updateEntertainment: (id, data) => axios.patch(`${API}/entertainments/${encodeURIComponent(id)}`, data).then((r) => r.data),
  deleteEntertainment: (id) => axios.delete(`${API}/entertainments/${encodeURIComponent(id)}`).then((r) => r.data),

  listSeasons: (params) => axios.get(`${API}/seasons`, { params }).then((r) => r.data),
  createSeason: (data) => axios.post(`${API}/seasons`, data).then((r) => r.data),
  updateSeason: (id, data) => axios.patch(`${API}/seasons/${encodeURIComponent(id)}`, data).then((r) => r.data),
  deleteSeason: (id) => axios.delete(`${API}/seasons/${encodeURIComponent(id)}`).then((r) => r.data),

  listEpisodes: (params) => axios.get(`${API}/episodes`, { params }).then((r) => r.data),
  createEpisode: (data) => axios.post(`${API}/episodes`, data).then((r) => r.data),
  updateEpisode: (id, data) => axios.patch(`${API}/episodes/${encodeURIComponent(id)}`, data).then((r) => r.data),
  deleteEpisode: (id) => axios.delete(`${API}/episodes/${encodeURIComponent(id)}`).then((r) => r.data),

  listGenres: (params) => axios.get(`${API}/genres`, { params }).then((r) => r.data),
  createGenre: (data) => axios.post(`${API}/genres`, data).then((r) => r.data),
  updateGenre: (id, data) => axios.patch(`${API}/genres/${encodeURIComponent(id)}`, data).then((r) => r.data),
  deleteGenre: (id) => axios.delete(`${API}/genres/${encodeURIComponent(id)}`).then((r) => r.data),

  listCastCrew: (params) => axios.get(`${API}/cast-crew`, { params }).then((r) => r.data),
  createCastCrew: (data) => axios.post(`${API}/cast-crew`, data).then((r) => r.data),
  updateCastCrew: (id, data) => axios.patch(`${API}/cast-crew/${encodeURIComponent(id)}`, data).then((r) => r.data),
  deleteCastCrew: (id) => axios.delete(`${API}/cast-crew/${encodeURIComponent(id)}`).then((r) => r.data),

  bulkImport: (entityType, file, castCrewType = 'actor') => {
    const body = new FormData();
    body.append('entity_type', entityType);
    body.append('file', file);
    if (entityType === 'cast_crew') {
      body.append('cast_crew_type', castCrewType);
    }
    return axios.post(`${API}/catalog/import`, body).then((r) => r.data);
  },
  listImports: (params) => axios.get(`${API}/catalog/import-runs`, { params }).then((r) => r.data),
  retryImport: (id, reason) => axios.post(`${API}/catalog/import-runs/${encodeURIComponent(id)}/retry`, { reason }).then((r) => r.data.data),
  listMediaAssets: (params = {}) => axios.get(`${API}/media/assets`, { params }).then((r) => r.data),
};
