import api from './master'

export const getAftersalesRules = () => api.get('/v1/erp/aftersales/rules')
