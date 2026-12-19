export const confirmationQuantityKeys = ['inventory_qty', 'production_qty', 'purchase_qty', 'service_qty', 'no_delivery_qty']

export function confirmationAllocationSum(row) {
  return confirmationQuantityKeys.reduce((sum, key) => sum + Number(row[key] || 0), 0)
}

function isCustomPurchase(row) {
  return row.is_purchase_fulfilled && (row.is_customized || row.is_special_customized)
}

export function currentConfirmationSuggestion(row) {
  const quantity = Math.max(0, Number(row.confirm_qty || 0))
  if (row.line_type === 'service') return { inventory_qty: 0, production_qty: 0, purchase_qty: 0, service_qty: quantity, no_delivery_qty: 0 }
  if (['no_delivery', 'fee', 'auxiliary', 'deduction'].includes(row.line_type)) return { inventory_qty: 0, production_qty: 0, purchase_qty: 0, service_qty: 0, no_delivery_qty: quantity }
  if (isCustomPurchase(row)) return { inventory_qty: 0, production_qty: 0, purchase_qty: quantity, service_qty: 0, no_delivery_qty: 0 }
  const inventory = Math.min(quantity, Math.max(0, Number(row.available_sales_qty || 0)))
  return { inventory_qty: inventory, production_qty: row.is_purchase_fulfilled ? 0 : quantity - inventory,
    purchase_qty: row.is_purchase_fulfilled ? quantity - inventory : 0, service_qty: 0, no_delivery_qty: 0 }
}

export function confirmationIsAdjusted(row) {
  const suggestion = currentConfirmationSuggestion(row)
  if (isCustomPurchase(row)
    && Math.abs(Number(row.inventory_qty || 0)) <= 0.00000001
    && Math.abs(Number(row.purchase_qty || 0)) <= 0.00000001
    && Math.abs(Number(row.production_qty || 0) - Number(row.confirm_qty || 0)) <= 0.00000001) return false
  return confirmationQuantityKeys.some(key => Math.abs(Number(row[key] || 0) - suggestion[key]) > 0.00000001)
}

export function bomAdjustmentProblem(row) {
  const draft = row.bom_draft
  const replacements = Object.keys(draft?.replacements || {})
  const removals = new Set(draft?.removals || [])
  if (!replacements.length && !removals.size) return ''
  if (row.plan_locked) return '本行已确认，不能调整本单 BOM'
  if (!(Number(row.production_qty) > 0)) return '本次生产量须大于 0，请撤销本单 BOM 调整或修改生产数量'
  if (!draft.revision || draft.revision !== row.bom_detail?.revision) return '标准 BOM 已变化，请重新核对本单调整'
  if (replacements.some(key => removals.has(key))) return '同一 BOM 位置不能同时替换和移除'
  if (removals.size && removals.size >= (row.bom_detail.items?.length || 0)) return '本单 BOM 至少保留 1 项物料，不能全部移除'
  if (removals.size > 100) return '每行本单 BOM 最多移除 100 项物料'
  if (!draft.reason?.trim()) return '请填写本单 BOM 的调整原因'
  return ''
}

export function buildSalesProductionConfirmation(order, rows, reason, commandId) {
  const version = Number(order?.business_version)
  if (!Number.isSafeInteger(version) || version < 1) throw new Error('缺少有效订单版本，请刷新后重试')
  if (!commandId) throw new Error('缺少本次确认的操作编号')
  const lines = rows.map(row => {
    const values = Object.fromEntries(confirmationQuantityKeys.map(key => [key, Number(row[key] || 0)]))
    const quantity = Number(row.confirm_qty)
    if (!Number.isFinite(quantity) || quantity < 0 || Object.values(values).some(value => !Number.isFinite(value) || value < 0)) throw new Error('确认数量必须是有效的非负数')
    if (Math.abs(confirmationAllocationSum(values) - quantity) > 0.00000001) throw new Error('库存、生产、外购、服务及无需发货数量之和必须等于本次确认数量')
    if (quantity > Number(row.remaining_confirm_qty ?? row.confirm_qty) + 0.00000001) throw new Error('本次确认数量不能超过剩余可确认数量')
    const line = { sales_order_line_id: row.sales_order_line_id, confirm_qty: quantity, ...values }
    // 服务行（如发红包）默认已完成，可在确认页取消勾选
    if (row.line_type === 'service') line.service_completed = row.service_completed !== false
    const draft = row.bom_draft
    const problem = bomAdjustmentProblem(row)
    if (problem) throw new Error(problem)
    const replacements = Object.entries(draft?.replacements || {})
    const removals = [...new Set(draft?.removals || [])]
    if (replacements.length || removals.length) {
      line.bom_revision = draft.revision
      line.bom_adjustment_reason = draft.reason.trim()
      if (replacements.length) line.bom_replacements = replacements.map(([position_key, item]) => ({ position_key, replacement_item_id: item.id }))
      if (removals.length) line.bom_removals = removals
    }
    return line
  })
  return { client_command_id: commandId, expected_version: version, adjustment_reason: String(reason || '').trim() || null, lines }
}
