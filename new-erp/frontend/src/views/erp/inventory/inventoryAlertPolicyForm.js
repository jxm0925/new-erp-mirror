// Element UI 会把 null 回写为数字 0。空阈值用 undefined，避免重开草稿后把无上限改成上限为零。
const thresholdFields = ['min_stock', 'safety_stock', 'max_stock', 'suggested_replenishment_qty']

export function policyForm(row = {}) {
  const form = { enabled: row.enabled == null ? true : Boolean(row.enabled) }
  thresholdFields.forEach(field => {
    form[field] = row[field] == null || row[field] === '' ? undefined : Number(row[field])
  })
  return form
}

export function readPolicyEditor(editor) {
  return {
    // 历史配置可能只有仓库覆盖；删掉最后一条时不能强制先启用公司规则。
    company: policyForm(editor.company || { enabled: !editor.warehouse_ids.length }),
    overrides: editor.overrides.map(row => ({ ...policyForm(row), warehouse_id: row.warehouse_id, warehouse: row.warehouse })),
    warehouseIds: editor.warehouse_ids.map(Number),
    hasDraft: editor.has_draft
  }
}

export function validPolicyForm(form) {
  if (!form.enabled) return true
  const required = [form.min_stock, form.safety_stock, form.suggested_replenishment_qty]
  return required.every(value => Number.isFinite(value) && value >= 0) &&
    form.min_stock <= form.safety_stock && (form.max_stock == null || form.safety_stock <= form.max_stock)
}

export function policyBatchPayload(company, overrides, warehouseIds, activate) {
  // 同时覆盖删除、改选仓库、删除后重新添加，以及草稿重开后继续发布。
  const retained = new Set(overrides.map(row => Number(row.warehouse_id)))
  return {
    company: policyForm(company),
    overrides: overrides.map(row => ({ ...policyForm(row), warehouse_id: row.warehouse_id })),
    removed_warehouse_ids: warehouseIds.filter(id => !retained.has(id)),
    activate
  }
}
