import api from './master'
import { erpDateTime } from '@/utils/dateTime'

export const getCrmLeadMetadata = () => api.get('/v1/erp/crm/leads/metadata')
export const getCrmRules = () => api.get('/v1/erp/crm/rules')
const progressCatalogRequests = new Map()
export const getCrmProgressCatalog = () => {
  const identity = localStorage.getItem('erp_token') || ''
  // 同屏多行共用正在进行的请求；完成后立即释放，模板维护后重新进入即可读取新配置。
  if (!progressCatalogRequests.has(identity)) {
    const request = api.get('/v1/erp/crm/customer-pools/catalog').finally(() => progressCatalogRequests.delete(identity))
    progressCatalogRequests.set(identity, request)
  }
  return progressCatalogRequests.get(identity)
}
export const listCrmCustomerPools = params => api.get('/v1/erp/crm/customer-pools', { params })
export const saveCrmCustomerPool = data => data.id ? api.put(`/v1/erp/crm/customer-pools/${data.id}`, data) : api.post('/v1/erp/crm/customer-pools', data)
export const setCrmCustomerPoolStatus = (row, status) => api.post(`/v1/erp/crm/customer-pools/${row.id}/status`, { status, expected_version: row.business_version })
export const deleteCrmCustomerPool = row => api.delete(`/v1/erp/crm/customer-pools/${row.id}`, { data: { expected_version: row.business_version } })
export const updateCrmProgress = (scope, id, data) => api.post(`/v1/erp/crm/${{ lead: 'leads', opportunity: 'opportunities', customer: 'customers' }[scope]}/${id}/progress`, data)
export const listCrmLeads = params => api.get('/v1/erp/crm/leads', { params })
export const getCrmLead = id => api.get(`/v1/erp/crm/leads/${id}`)
export const saveCrmLead = data => data.id ? api.put(`/v1/erp/crm/leads/${data.id}`, data) : api.post('/v1/erp/crm/leads', data)
export const actCrmLead = (id, action, data) => api.post(`/v1/erp/crm/leads/${id}/${action}`, data)
export const listCrmLeadLogs = (id, params) => api.get(`/v1/erp/crm/leads/${id}/logs`, { params })
export const listCrmLeadAssignees = (id, params) => api.get(`/v1/erp/crm/leads/${id}/assignees`, { params })
export const listMyCrmSalesDelegations = params => api.get('/v1/erp/crm/sales-delegations/mine', { params })
export const createMyCrmSalesDelegation = data => api.post('/v1/erp/crm/sales-delegations/mine', data)
export const endMyCrmSalesDelegation = (id, data) => api.post(`/v1/erp/crm/sales-delegations/mine/${id}/end`, data)
export const listCrmSalesDelegationCandidates = params => api.get('/v1/erp/crm/sales-delegations/candidates', { params })
export const listCrmFollowups = params => api.get('/v1/erp/crm/followups', { params })
export const saveCrmFollowup = data => data.id ? api.put(`/v1/erp/crm/followups/${data.id}`, data) : api.post('/v1/erp/crm/followups', data)
export const uploadCrmAttachment = form => api.post('/v1/erp/crm/attachments', form, { headers: { 'Content-Type': 'multipart/form-data' } })
export const downloadCrmAttachment = id => api.get(`/v1/erp/crm/attachments/${id}/download`, { responseType: 'blob' })
export const getCrmTeamMetadata = () => api.get('/v1/erp/crm/team/metadata')
export const listCrmTeamStaff = params => api.get('/v1/erp/crm/team/staff', { params })
export const getCrmTeamStaff = id => api.get(`/v1/erp/crm/team/staff/${id}`)
export const getCrmStaffAiSuggestions = userId => api.get(`/v1/erp/crm/team/staff/${userId}/ai-suggestions`)
// 网关单次提炼最长 45 秒，团队刷新串行处理最多 10 人，避免默认 20 秒超时后误触重复刷新。
export const refreshCrmStaffAiSuggestions = (userId, data = {}) => api.post(`/v1/erp/crm/team/staff/${userId}/ai-suggestions/refresh`, data, { timeout: 75000 })
export const refreshCrmTeamAiSuggestions = (data = {}) => api.post('/v1/erp/crm/team/staff/ai-suggestions/refresh', data, { timeout: 510000 })
export const dismissCrmStaffAiSuggestion = (userId, data) => api.post(`/v1/erp/crm/team/staff/${userId}/ai-suggestions/dismiss`, data)
export const saveCrmStaffCapability = (id, data) => api.put(`/v1/erp/crm/team/staff/${id}/capability`, data)
export const listCrmGrants = params => api.get('/v1/erp/crm/team/grants', { params })
export const saveCrmGrant = data => data.id ? api.put(`/v1/erp/crm/team/grants/${data.id}`, data) : api.post('/v1/erp/crm/team/grants', data)
export const listCrmTeamUsers = params => api.get('/v1/erp/crm/team/users', { params })
export const listCrmSalesDelegations = params => api.get('/v1/erp/crm/team/sales-delegations', { params })
export const createCrmSalesDelegation = data => api.post('/v1/erp/crm/team/sales-delegations', data)
export const endCrmSalesDelegation = (id, data) => api.post(`/v1/erp/crm/team/sales-delegations/${id}/end`, data)
export const getCrmDuplicateReview = id => api.get(`/v1/erp/crm/duplicate-reviews/${id}`)
export const createCrmDuplicateReview = data => api.post('/v1/erp/crm/duplicate-reviews', data)
export const resolveCrmDuplicateReview = (id, data) => api.post(`/v1/erp/crm/duplicate-reviews/${id}/resolve`, data)
export const getCrmOpportunityMetadata = () => api.get('/v1/erp/crm/opportunities/metadata')
export const listCrmOpportunities = params => api.get('/v1/erp/crm/opportunities', { params })
export const listCrmOpportunityOwners = params => api.get('/v1/erp/crm/opportunities/owners', { params })
export const getCrmOpportunity = id => api.get(`/v1/erp/crm/opportunities/${id}`)
export const suggestCrmOpportunityName = data => api.post('/v1/erp/crm/opportunities/suggest-name', data, { timeout: 30000 })
export const saveCrmOpportunity = data => data.id ? api.put(`/v1/erp/crm/opportunities/${data.id}`, data, { timeout: 30000 }) : api.post('/v1/erp/crm/opportunities', data, { timeout: 30000 })
export const actCrmOpportunity = (id, action, data) => api.post(`/v1/erp/crm/opportunities/${id}/${action}`, data)
export const listCrmOpportunityFiles = (id, params) => api.get(`/v1/erp/crm/opportunities/${id}/files`, { params })
export const saveCrmOpportunityFile = (id, data) => api.post(`/v1/erp/crm/opportunities/${id}/files`, data)
export const confirmCrmOpportunityFile = (id, fileId, data) => api.post(`/v1/erp/crm/opportunities/${id}/files/${fileId}/confirm`, data)
export const deleteCrmOpportunityFile = (id, fileId, data) => api.delete(`/v1/erp/crm/opportunities/${id}/files/${fileId}`, { data })
export const listCrmOpportunityLogs = (id, params) => api.get(`/v1/erp/crm/opportunities/${id}/logs`, { params })
export const listCrmOpportunityOrders = (id, params) => api.get(`/v1/erp/crm/opportunities/${id}/orders`, { params })
export const getCrmOpportunityOrderContext = id => api.get(`/v1/erp/crm/opportunities/${id}/order-context`)
export const listCustomerOrderAmounts = (id, params) => api.get(`/v1/erp/sales/customers/${id}/order-amounts`, { params })
export const getCrmWorkbench = () => api.get('/v1/erp/crm/workbench')
export const listCrmWorkbenchTasks = params => api.get('/v1/erp/crm/workbench/tasks', { params })
export const listCrmWorkbenchPriorities = params => api.get('/v1/erp/crm/workbench/priorities', { params })
export const getCrmWorkbenchResults = () => api.get('/v1/erp/crm/workbench/results')
export const listCrmWorkbenchBusiness = params => api.get('/v1/erp/crm/workbench/business', { params })
export const listCustomerReceipts = (id, params) => api.get(`/v1/erp/sales/customers/${id}/receipts`, { params })
export const listCustomerShipments = (id, params) => api.get(`/v1/erp/sales/customers/${id}/shipments`, { params })
export const listCustomerAftersales = (id, params) => api.get(`/v1/erp/sales/customers/${id}/aftersales`, { params })
export const listCustomerOrderDelivery = (id, orderId, params) => api.get(`/v1/erp/sales/customers/${id}/orders/${orderId}/delivery`, { params })

export const crmError = (error, fallback) => {
  const data = error.response && error.response.data
  const errors = data && data.errors
  return (errors && Object.values(errors).flat()[0]) || (data && data.message) || fallback
}
export const crmDate = value => erpDateTime(value, 16) || '—'
