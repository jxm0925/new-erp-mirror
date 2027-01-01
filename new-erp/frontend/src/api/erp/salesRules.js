import api from './master'

export const getSalesRules = () => api.get('/v1/erp/sales/rules')
