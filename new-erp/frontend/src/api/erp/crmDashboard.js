import api from './master'

const base = '/v1/erp/crm/dashboard'
// Laravel 的 boolean 查询校验接受 1/0；Axios 默认会把布尔值编码成 true/false 字符串。
const get = path => (params, signal) => api.get(`${base}/${path}`, {
  signal,
  params: Object.fromEntries(Object.entries(params || {})
    .filter(([, value]) => value !== undefined)
    .map(([key, value]) => [key, typeof value === 'boolean' ? Number(value) : value]))
})
export const getDashboardMetadata = () => api.get(`${base}/metadata`)
export const listDashboardSalesOptions = get('sales-options')
export const getDashboardOverview = get('overview')
export const listDashboardSales = get('sales')
export const listDashboardDimensions = get('dimensions')
export const listDashboardSources = get('sources')
export const getDashboardPipeline = get('pipeline')
export const getDashboardFollowups = get('followups')
export const getDashboardIncome = get('income')
export const listDashboardOrders = get('orders')
export const listDashboardDrilldown = get('drilldown')
