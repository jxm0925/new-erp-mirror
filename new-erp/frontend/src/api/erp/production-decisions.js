import { createIdempotentCommand } from '../../utils/idempotentCommand'

const commands = createIdempotentCommand('erp_pending_production', context => `erp_pending_production_${context.actorLegacyId}_`, false)

export function pendingProductionDecision(key) {
  return commands.read(key)?.payload || null
}

export function executeProductionDecision(key, data, send) {
  return commands.execute(key, () => ({ payload: {
    ...data, client_command_id: 'production-' + Date.now() + '-' + Math.random().toString(36).slice(2, 10)
  } }), { send: job => send(job.payload) })
}
