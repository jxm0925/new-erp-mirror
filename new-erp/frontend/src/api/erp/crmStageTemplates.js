import api from './master'

const endpoint = '/v1/erp/master/crm-stage-templates'

export const listCrmStageTemplates = params => api.get(endpoint, { params })
export const saveCrmStageTemplate = data => data.id ? api.put(`${endpoint}/${data.id}`, data) : api.post(endpoint, data)
export const toggleCrmStageTemplate = (row, status) => api.post(`${endpoint}/${row.id}/toggle`, { status, expected_version: row.business_version })
export const deleteCrmStageTemplate = row => api.delete(`${endpoint}/${row.id}`, { data: { expected_version: row.business_version } })
