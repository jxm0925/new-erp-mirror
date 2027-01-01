import api from './master'
import { submitWarehouseCommand } from './warehouse'

export const getInventoryDictSettings = () => api.get('/v1/erp/system/settings/inventory')
export const saveInventoryDictSettings = data => api.put('/v1/erp/system/settings/inventory', data)
export const getInventoryDictionaries = () => api.get('/v1/erp/inventory/dictionaries')

export function transferTargetPurposeCodes(rows = []) {
  return rows.filter(row => row.enabled && !row.is_blocking && row.allow_transfer_target &&
    !['shipping_staging', 'repair'].includes(row.code)).map(row => row.code)
}

export const listPendingReceipts = params => api.get('/v1/erp/inventory/posting/pending-receipts', { params })
export const repairPostingReceiptAllocations = (id, data) => api.put(`/v1/erp/inventory/posting/receipts/${id}/allocations`, data)
export const postPostingReceipt = (id, payload = {}) => api.post(`/v1/erp/inventory/posting/receipts/${id}/post`, payload)

export const listInventoryBalances = params => api.get('/v1/erp/inventory/balances', { params })
export const listInventoryItemBatches = (itemId, params) => api.get(`/v1/erp/inventory/balances/items/${itemId}/batches`, { params })
export const listInventoryBalanceSerials = (balanceId, params) => api.get(`/v1/erp/inventory/balances/${balanceId}/serials`, { params })

export const getInventoryQualityContext = balanceId => api.get(`/v1/erp/inventory/quality-events/context/${balanceId}`)
export const listInventoryQualityEvents = params => api.get('/v1/erp/inventory/quality-events', { params })
export const createInventoryQualityEvent = data => api.post('/v1/erp/inventory/quality-events', data)

export const listInventoryTransactions = params => api.get('/v1/erp/inventory/transactions', { params })

export const listInventoryAdjustments = params => api.get('/v1/erp/inventory/adjustments', { params })
export const listInventoryAdjustmentReasons = () => api.get('/v1/erp/inventory/adjustments/reasons')
export const generateInventoryAdjustmentSerials = data => api.post('/v1/erp/inventory/adjustments/serials/generate', data)
export const saveInventoryAdjustment = data => data.id ? api.put(`/v1/erp/inventory/adjustments/${data.id}`, data) : api.post('/v1/erp/inventory/adjustments', data)
export const submitInventoryAdjustment = id => api.post(`/v1/erp/inventory/adjustments/${id}/submit`)
export const postInventoryAdjustment = id => api.post(`/v1/erp/inventory/adjustments/${id}/post`)
export const cancelInventoryAdjustment = id => api.post(`/v1/erp/inventory/adjustments/${id}/cancel`)
export const deleteInventoryAdjustment = id => api.delete(`/v1/erp/inventory/adjustments/${id}`)
export const listInventoryAlerts = params => api.get('/v1/erp/inventory/alerts', { params })
export const getInventoryAlert = (id, params = {}) => api.get(`/v1/erp/inventory/alerts/${id}`, { params })
export const getInventoryAlertPolicy = itemId => api.get(`/v1/erp/inventory/alerts/policies/${itemId}`)
export const saveInventoryAlertPolicyBatch = (itemId, data) => api.post(`/v1/erp/inventory/alerts/policies/${itemId}/batch-save`, data)
export const activateInventoryAlertPolicy = (itemId, data) => api.post(`/v1/erp/inventory/alerts/policies/${itemId}/activate`, data)
export const disableInventoryAlertPolicy = (itemId, data = {}) => api.post(`/v1/erp/inventory/alerts/policies/${itemId}/disable`, data)
export const markInventoryAlertRead = id => api.post(`/v1/erp/inventory/alerts/${id}/read`)
export const listUnreadInventoryAlerts = params => api.get('/v1/erp/inventory/alerts/unread', { params })
export const createPurchaseRequestFromInventoryAlert = id => api.post(`/v1/erp/inventory/alerts/${id}/purchase-request`)

export const listStocktakes = params => api.get('/v1/erp/inventory/stocktakes', { params })
export const listActiveStocktakes = params => api.get('/v1/erp/inventory/stocktakes/active', { params })
export const getStocktake = (id, params = {}) => api.get(`/v1/erp/inventory/stocktakes/${id}`, { params })
export const getStocktakeLocationPreview = params => api.get('/v1/erp/inventory/stocktakes/location-preview', { params })
export const createStocktake = data => api.post('/v1/erp/inventory/stocktakes', data)
export const listStocktakeItems = (id, params) => api.get(`/v1/erp/inventory/stocktakes/${id}/items`, { params })
export const addStocktakeLine = (id, data) => api.post(`/v1/erp/inventory/stocktakes/${id}/lines`, data)
export const saveStocktakeCounts = (id, lines, expected_version) => api.put(`/v1/erp/inventory/stocktakes/${id}/counts`, { lines, expected_version })
export const listStocktakeEntries = (id, lineId, params) => api.get(`/v1/erp/inventory/stocktakes/${id}/lines/${lineId}/entries`, { params })
export const listStocktakeSourceEntries = (id, params) => api.get(`/v1/erp/inventory/stocktakes/${id}/source-entries`, { params })
export const completeStocktake = (id, expected_version) => api.post(`/v1/erp/inventory/stocktakes/${id}/complete`, { expected_version })
export const cancelStocktake = (id, expected_version) => api.post(`/v1/erp/inventory/stocktakes/${id}/cancel`, { expected_version })

export const listTransfers = params => api.get('/v1/erp/inventory/transfers', { params })
export const getTransferOptions = () => api.get('/v1/erp/inventory/transfers/options')
export const listTransferBalances = params => api.get('/v1/erp/inventory/transfers/balances', { params })
export const getTransfer = id => api.get(`/v1/erp/inventory/transfers/${id}`)
export const saveTransfer = data => submitWarehouseCommand(data.id ? 'inventory_transfer.update' : 'inventory_transfer.create', data.id || data.source_warehouse_id, data)
export const postTransfer = (id, data) => submitWarehouseCommand('inventory_transfer.post', id, data)
export const confirmTransfer = (id, data) => submitWarehouseCommand('inventory_transfer.confirm', id, data)
export const recordTransferException = (id, data) => submitWarehouseCommand('inventory_transfer.exception', id, data)
export const cancelTransfer = (id, data) => submitWarehouseCommand('inventory_transfer.cancel', id, data)
export const deleteTransfer = (id, data) => submitWarehouseCommand('inventory_transfer.delete', id, data)
// 管材米数／板材尺寸：仓库里的板材实物，修正入库录错的长宽厚、余料每根长度。
export const listInventoryItemPhysicals = (itemId, params) => api.get(`/v1/erp/inventory/balances/items/${itemId}/physicals`, { params })
export const updatePhysicalDimensions = (id, data) => api.post(`/v1/erp/inventory/material-physicals/${id}/dimensions`, data)
export const updateMaterialLotLength = (id, data) => api.post(`/v1/erp/inventory/material-lots/${id}/length`, data)
