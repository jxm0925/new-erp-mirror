import api from './master'

export const globalSearch = (params, signal) => api.get('/v1/erp/global-search', { params, signal })
