import api from './master'

const orderPath = id => `/v1/erp/sales/orders/${id}/finance`
export const getSalesOrderFinance = id => api.get(orderPath(id))
export const listSalesPurchaseLinks = (id, params) => api.get(`${orderPath(id)}/purchase-links`, { params })
export const reverseSalesPurchaseLink = (id, linkId, data) => api.post(`${orderPath(id)}/purchase-links/${linkId}/reverse`, data)
