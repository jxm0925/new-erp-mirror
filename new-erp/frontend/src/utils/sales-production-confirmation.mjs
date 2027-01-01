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
  // 数量变化后沿用后端的定制规则，真实可用量仅供手工调整。
  const inventory = row.is_customized || row.is_special_customized
    ? 0
    : Math.min(quantity, Math.max(0, Number(row.available_sales_qty || 0)))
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

export function bomAdditionPrecision(item) {
  return Math.min(4, Math.max(0, Number(item.unit_precision ?? 4)))
}

export function productionVersionLabel(version) {
  const value = String(version ?? '').trim()
  return value ? `V${value.replace(/^v/i, '')}` : ''
}

// 标准明细按位置保留，新增按物料去重。移除后可重选，替换后只占用替入物料。
export function retainedBomIds(row) {
  const removed = new Set(row.bom_draft?.removals)
  return new Set((row.bom_detail?.items || []).filter(item => !removed.has(item.position_key))
    .map(item => Number(row.bom_draft?.replacements?.[item.position_key]?.id || item.component_item_id)))
}

export function bomAdjustmentProblem(row) {
  const draft = row.bom_draft
  const replacements = Object.keys(draft?.replacements || {})
  const removals = new Set(draft?.removals || [])
  const additions = draft?.additions || []
  if (!replacements.length && !removals.size && !additions.length) return ''
  if (row.plan_locked) return '本行已确认，不能调整本单 BOM'
  if (!(Number(row.production_qty) > 0)) return '本次生产量须大于 0，请撤销本单 BOM 调整或修改生产数量'
  if (!draft.revision || draft.revision !== row.bom_detail?.revision) return 'BOM 或工艺路线已变化，请重新核对本单调整'
  if (replacements.some(key => removals.has(key))) return '同一 BOM 位置不能同时替换和移除'
  if ((row.bom_detail.items?.length || 0) - removals.size + additions.length < 1) return '本单 BOM 至少保留 1 项物料，请撤销移除或添加物料'
  if (removals.size > 100) return '每行本单 BOM 最多移除 100 项物料'
  if (additions.length > 100) return '每行本单 BOM 最多新增 100 项物料'
  const seen = retainedBomIds(row)
  for (const addition of additions) {
    const { item } = addition
    const qty = Number(addition.qty)
    if (!item?.id) return '请重新选择本单新增物料'
    const precision = bomAdditionPrecision(item)
    if (!(qty > 0)) return `${item.item_name}的单位用量须大于 0`
    if (qty > 9999999999.9999) return '本单新增物料的单位用量不能超过 9999999999.9999'
    if (Number(qty.toFixed(precision)) !== qty) return `${item.item_name}的单位用量最多允许 ${precision} 位小数`
    if (seen.has(Number(item.id))) return `「${item.item_name}」已在本单 BOM 中，请移除重复新增项`
    seen.add(Number(item.id))
  }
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
    const additions = draft?.additions || []
    if (replacements.length || removals.length || additions.length) {
      line.bom_revision = draft.revision
      line.bom_adjustment_reason = draft.reason.trim()
      if (replacements.length) line.bom_replacements = replacements.map(([position_key, item]) => ({ position_key, replacement_item_id: item.id }))
      if (removals.length) line.bom_removals = removals
      if (additions.length) line.bom_additions = additions.map(({ item, qty, operation_id }) => ({
        component_item_id: item.id, qty: Number(qty), operation_id: operation_id || null
      }))
    }
    return line
  })
  return { client_command_id: commandId, expected_version: version, adjustment_reason: String(reason || '').trim() || null, lines }
}
