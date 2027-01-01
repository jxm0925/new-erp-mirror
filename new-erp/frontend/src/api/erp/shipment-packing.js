import api from './master'
import { executeProductionDecision } from './production-decisions'
import { createIdempotentCommand } from '../../utils/idempotentCommand'

export const shipmentCommandId = () => `packing-${Date.now()}-${Math.random().toString(36).slice(2, 12)}`
const commands = createIdempotentCommand('erp_packing_pending', context =>
  `erp_packing_pending:${process.env.VUE_APP_BASE_API}:${context.actorLegacyId}:`)
export const pendingPackingCommand = (kind, id) => commands.read(`${kind}:${id}`)
const packingCommand = (kind, id, path, payload) => commands.execute(`${kind}:${id}`, () => ({
  path, payload: { ...payload, client_command_id: shipmentCommandId() }
}), {
  queryResult: async clientCommandId => {
    const { data } = await api.get('/v1/erp/production/shipment-packing/commands/result', { params: { client_command_id: clientCommandId } })
    return data.data || data
  },
  recoverResponse: response => ({ data: { data: response } }),
  send: job => api.post(job.path, job.payload)
})
export const listShipments = params => api.get('/v1/erp/sales/shipments', { params })
export const listShipmentOrderSources = params => api.get('/v1/erp/sales/shipments/order-sources', { params })
export const getShipment = id => api.get(`/v1/erp/sales/shipments/${id}`)
export const listShipmentOutboundApplications = params => api.get('/v1/erp/inventory/shipment-outbound-applications', { params })
export const getShipmentOutboundApplication = id => api.get(`/v1/erp/inventory/shipment-outbound-applications/${id}`)
export const reviewShipmentOutboundApplication = (id, data) => packingCommand('review-outbound', id, `/v1/erp/inventory/shipment-outbound-applications/${id}/review`, data)
export const listShipmentPickSerials = (id, lineId, params) => api.get(`/v1/erp/sales/shipments/${id}/lines/${lineId}/pick-serials`, { params })
export const pickAndStageShipment = (id, data) => packingCommand('pick-and-stage', id, '/v1/erp/production/shipment-packing/pick-and-stage', { ...data, shipment_id: id })
export const createShipment = data => executeProductionDecision('shipment_create_' + data.sales_order_id, data, payload =>
  api.post(payload.lines?.length || payload.shipment_id ? '/v1/erp/sales/shipments' : '/v1/erp/sales/shipments/pending', payload))
export const createPendingShipment = orderId => executeProductionDecision('shipment_plan_' + orderId, { sales_order_id: orderId },
  payload => api.post('/v1/erp/sales/shipments/pending', payload))
export const actShipment = (id, action, data = {}) => executeProductionDecision('shipment_' + id + '_' + action, data, payload => api.post(`/v1/erp/sales/shipments/${id}/${action}`, payload))
export const listShipmentReworkOperations = (id, lineId, params) => api.get(`/v1/erp/sales/shipments/${id}/serials/${lineId}/rework-operations`, { params })
export const listShipmentReplacementSerials = (id, lineId, params) => api.get(`/v1/erp/sales/shipments/${id}/serials/${lineId}/replacement-serials`, { params })
export const listShipmentSources = params => api.get('/v1/erp/sales/shipments/sources', { params })
export const listShipmentSourceSerials = (id, params) => api.get(`/v1/erp/sales/shipments/sources/${id}/serials`, { params })
export const getShipmentPacking = (id, params) => api.get(`/v1/erp/sales/shipments/${id}/packing`, { params })
export const saveShipmentSupervisorNotes = (shipmentId, data) => api.put(`/v1/erp/sales/shipments/${shipmentId}/packing/supervisor-notes`, data)
export const configureShipmentPacking = (id, data) => packingCommand('configure', id, `/v1/erp/sales/shipments/${id}/packing`, data)
export const listShipmentWorkstations = params => api.get('/v1/erp/production/shipment-packing/workstations', { params })
export const listPackingOperations = params => api.get('/v1/erp/production/shipment-packing/operations', { params })
export const getPackingOperation = (id, params) => api.get(`/v1/erp/production/shipment-packing/operations/${id}`, { params })
// 实耗登记以用料快照中的 client_command_id 防重，不能通过通用包装命令查询或重放。
export const listPackingActualMaterialCandidates = (id, params) => api.get(`/v1/erp/production/shipment-packing/operations/${id}/actual-materials/candidates`, { params })
export const recordPackingActualMaterial = (id, data) => api.post(`/v1/erp/production/shipment-packing/operations/${id}/actual-materials`, data)
export const revokePackingActualMaterial = (id, materialId) => api.delete(`/v1/erp/production/shipment-packing/operations/${id}/actual-materials/${materialId}`)
export const listPackingRoutings = (id, params) => api.get(`/v1/erp/sales/shipments/${id}/packing/routings`, { params })
export const actPackingOperation = (id, data) => packingCommand('operation', id, `/v1/erp/production/shipment-packing/operations/${id}/actions`, data)
export const listPackingPeople = (id, params) => api.get(`/v1/erp/production/shipment-packing/operations/${id}/people`, { params })
export const listPackingMaterials = (id, params) => api.get(`/v1/erp/production/shipment-packing/operations/${id}/material-sources`, { params })
export const listPackingIdentities = (id, params) => api.get(`/v1/erp/production/shipment-packing/operations/${id}/material-identities`, { params })
