import api from './master'
import { createIdempotentCommand } from '../../utils/idempotentCommand'

const commands = createIdempotentCommand('erp_warehouse_pending', context =>
  `erp_warehouse_pending:${encodeURIComponent(context.configuredApi)}:${context.actorLegacyId}:`)

export function pendingWarehouseCommands(action) {
  return commands.list(action + ':')
}

export function pendingWarehouseCommand(action, id) {
  return commands.read(`${action}:${id}`)
}

export function submitWarehouseCommand(action, id, payload = {}) {
  const finish = (response, job) => {
    if (response.action !== job.action || Number(response.aggregate_id) !== Number(job.id)) throw new Error('返回结果与当前操作不一致，请重新核对')
    return response.result
  }
  return commands.execute(`${action}:${id}`, () => ({ id: Number(id), action, payload: { ...payload,
    client_command_id: 'warehouse-' + Date.now() + '-' + Math.random().toString(36).slice(2, 12) } }), {
    queryResult: async clientCommandId => {
      const { data } = await api.get('/v1/erp/inventory/warehouse-commands/result', { params: { client_command_id: clientCommandId } })
      return data.data || data
    },
    recoverResponse: finish,
    send: async job => {
      const { client_command_id, ...data } = job.payload
      const response = await api.post('/v1/erp/inventory/warehouse-commands', {
        action: job.action, aggregate_id: job.id, client_command_id, payload: data
      })
      return finish(response.data.data || response.data, job)
    }
  })
}

export const listWarehouseQueue = params => api.get('/v1/erp/inventory/warehouse-workspace', { params })
export const getWarehouseDocument = (kind, id, params) => api.get(`/v1/erp/inventory/warehouse-workspace/documents/${kind}/${id}`, { params })
export const resolveWarehouseScan = code => api.get('/v1/erp/inventory/scan/resolve', { params: { code: String(code || '').trim() } })
export const getWarehouseLocators = params => api.get('/v1/erp/inventory/warehouse-workspace/locators', { params })
