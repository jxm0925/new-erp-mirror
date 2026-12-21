export const actionNames = { set_qty: '改数量', remove_item: '移除物料', replace_item: '替换物料', add_item: '新增物料' }
export const operatorNames = { eq: '等于', neq: '不等于', in: '属于以下任一值' }

export function materialLabel(row) {
  return [row.component_item_name, row.component_item_code, row.component_item_spec || row.component_item?.spec].filter(Boolean).join(' · ')
}

// 条件规则的预览与保存共用同一份业务字段。物料名称、单位和编辑中的标签文本都不写回规则。
function actionPayload(action) {
  const { type, target_position_uid, component_item_id, qty, loss_rate, fixed_qty, operation_id, remark } = action
  if (type === 'add_item') {
    return { type, component_item_id, qty, loss_rate: loss_rate || 0, fixed_qty: fixed_qty || 0, operation_id: operation_id || null, remark }
  }
  if (type === 'replace_item') {
    return { type, target_position_uid, component_item_id, qty: qty == null || qty === '' ? undefined : qty }
  }
  return type === 'remove_item' ? { type, target_position_uid } : { type, target_position_uid, qty }
}

export function rulePayload(bom) {
  return {
    option_definitions: (bom.option_definitions || []).map(({ id, option_code, option_name, option_values, default_value, is_required, sort_order }) => ({
      id, option_code, option_name, option_values, default_value: default_value || null, is_required, sort_order
    })),
    condition_rules: (bom.condition_rules || []).map(({ id, rule_name, priority, enabled, conditions_json, actions_json, remark }) => ({
      id, rule_name, priority, enabled, conditions_json, actions_json: actions_json.map(actionPayload), remark
    }))
  }
}

export function ruleIssue(bom, operations = null) {
  const definitions = bom.option_definitions || []
  const codes = new Set()
  for (const [i, option] of definitions.entries()) {
    const code = option.option_code
    if (!option.option_name || !code) return `请补齐第 ${i + 1} 个选配条件的名称和编码`
    if (codes.has(code.toLowerCase())) return `选配编码「${code}」重复`
    codes.add(code.toLowerCase())
    if (!option.option_values.length) return `请为「${option.option_name}」添加可选值`
  }
  for (const [i, rule] of (bom.condition_rules || []).entries()) {
    if (!rule.rule_name) return `请填写第 ${i + 1} 条规则的名称`
    const prefix = `规则「${rule.rule_name}」`
    if (rule.priority == null) return prefix + '请填写优先级'
    if (!rule.conditions_json.length || !rule.actions_json.length) return prefix + '需至少一个条件和一个用料动作'
    for (const condition of rule.conditions_json) {
      const option = definitions.find(item => item.option_code === condition.option_code)
      const values = condition.operator === 'in' ? condition.value : [condition.value]
      if (!option || !values?.length || values.some(val => !option.option_values.includes(val))) return prefix + '请补齐选配项与条件值'
    }
    for (const action of rule.actions_json) {
      if (action.type !== 'add_item' && (!action.target_position_uid || !bom.items.some(row => row.component_item_id && row.position_uid === action.target_position_uid))) return prefix + '请重选原用料行'
      if (['replace_item', 'add_item'].includes(action.type)) {
        if (!action.component_item_id) return prefix + '请选择物料'
        if (Number(action.component_item_id) === Number(bom.output_item_id)) return prefix + '物料不能与产出物料相同'
      }
      if (action.type === 'set_qty' && action.qty == null) return prefix + '请填写数量，填 0 将移除物料'
      if (action.type === 'add_item' && operations && action.operation_id && !operations.some(op => Number(op.id) === Number(action.operation_id))) {
        return prefix + '请重选适用的用料工序，或清空后按路线规则分配'
      }
      if ((action.type === 'add_item' || (action.type === 'replace_item' && action.qty != null)) && !(Number(action.qty) > 0)) return prefix + '物料数量须大于 0'
    }
  }
  return ''
}
