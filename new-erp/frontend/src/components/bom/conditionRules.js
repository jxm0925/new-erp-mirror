import { percentText as formatPercent, isPieceRate, validPiecePrice, piecePriceError, pricingInputs, pricingPayload } from '@/utils/performance-pricing'

const materialActions = { set_qty: '改数量', remove_item: '移除物料', replace_item: '替换物料', add_item: '新增物料' }
const operationActions = { include_operation: '启用工序', exclude_operation: '跳过工序', set_operation_standard: '调整工序工时/提成' }
export const actionGroups = [
  { label: '物料动作', types: Object.keys(materialActions) },
  { label: '工序与工时动作', types: Object.keys(operationActions) }
]
export const isOperationAction = type => Object.prototype.hasOwnProperty.call(operationActions, type)
export function actionName(type, perfView) {
  if (!perfView && type === 'set_operation_standard') return '调整工序工时'
  return operationActions[type] || materialActions[type]
}
export const operatorNames = { eq: '等于', neq: '不等于', in: '属于以下任一值' }

export function materialLabel(row) {
  return [row.component_item_name, row.component_item_code, row.component_item_spec || row.component_item?.spec].filter(Boolean).join(' · ')
}

// 分钟精度为 0.0001，回显小时保留 6 位才能无损换回。最小比例用定点字符串，避免转成科学计数法。
export const hoursText = minutes => minutes == null || minutes === '' ? '' : String(Number((Number(minutes) / 60).toFixed(6)))
export const percentText = formatPercent
export const validPerformancePercent = value => /^\d+(\.\d{1,4})?$/.test(String(value ?? '').trim()) && Number(value) > 0 && Number(value) <= 100
const minutesFromHours = value => String(value ?? '').trim() === '' ? null : Number((Number(value) * 60).toFixed(4))

export function pricingIssue(row) {
  if (row.performance_mode !== 'override' || row.price_locked) return ''
  if (isPieceRate(row)) return validPiecePrice(row.fixed_unit_price) ? '' : piecePriceError
  return validPerformancePercent(row.performance_percent) ? '' : '指定比例须大于 0% 且不超过 100%，最多 4 位小数'
}

export function standardInputs(row) {
  return {
    setup_hours: hoursText(row.setup_minutes),
    unit_hours: hoursText(row.unit_minutes),
    performance_mode: row.performance_mode || '',
    ...pricingInputs(row)
  }
}

export function standardIssue(row, canEditRate) {
  for (const [key, label] of [['setup_hours', '准备工时'], ['unit_hours', '单件工时']]) {
    const value = String(row[key] ?? '').trim()
    if (value !== '' && (!/^\d+(\.\d+)?$/.test(value) || Number(value) * 60 > 999999 || (Number(value) > 0 && minutesFromHours(value) === 0))) {
      return `${label}须为 0 至 16666.65 小时，最小计时单位为 0.0001 分钟`
    }
  }
  return canEditRate ? pricingIssue(row) : ''
}

export function standardPayload(row, canEditRate) {
  const record = {
    routing_operation_id: row.routing_operation_id,
    setup_minutes: minutesFromHours(row.setup_hours),
    unit_minutes: minutesFromHours(row.unit_hours)
  }
  // 没有选提成方式时保留前序规则的结果。显式选择 inherit 才恢复到 BOM 基准。
  if (canEditRate && row.performance_mode) Object.assign(record, pricingPayload(row))
  return record
}

// 条件规则的预览与保存共用同一份业务字段。物料名称、单位和编辑中的标签文本都不写回规则。
function actionPayload(action, canEditRate) {
  const { type, target_position_uid, component_item_id, qty, loss_rate, fixed_qty, operation_id, remark } = action
  if (type === 'set_operation_standard') return { type, ...standardPayload(action, canEditRate) }
  if (isOperationAction(type)) return { type, routing_operation_id: action.routing_operation_id }
  if (type === 'add_item') {
    return { type, component_item_id, qty, loss_rate: loss_rate || 0, fixed_qty: fixed_qty || 0, operation_id: operation_id || null, remark }
  }
  if (type === 'replace_item') {
    return { type, target_position_uid, component_item_id, operation_id: operation_id || null, qty: qty == null || qty === '' ? undefined : qty }
  }
  return type === 'remove_item' ? { type, target_position_uid } : { type, target_position_uid, qty }
}

export function rulePayload(bom, canEditRate = false) {
  return {
    option_definitions: (bom.option_definitions || []).map(({ id, option_code, option_name, option_values, default_value, is_required, sort_order }) => ({
      id, option_code, option_name, option_values, default_value: default_value || null, is_required, sort_order
    })),
    condition_rules: (bom.condition_rules || []).map(({ id, rule_name, priority, enabled, conditions_json, actions_json, remark }) => ({
      id, rule_name, priority, enabled, conditions_json, actions_json: actions_json.map(action => actionPayload(action, canEditRate)), remark
    }))
  }
}

export function ruleIssue(bom, operations, nodes, canEditRate) {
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
    if (!rule.conditions_json.length || !rule.actions_json.length) return prefix + '需至少一个条件和一个执行动作'
    for (const condition of rule.conditions_json) {
      const option = definitions.find(item => item.option_code === condition.option_code)
      const values = condition.operator === 'in' ? condition.value : [condition.value]
      if (!option || !values?.length || values.some(val => !option.option_values.includes(val))) return prefix + '请补齐选配项与条件值'
    }
    for (const action of rule.actions_json) {
      if (isOperationAction(action.type)) {
        if (!bom.routing_id) return prefix + '请先在「工艺路线与工时提成」中选定工艺路线'
        if (!action.routing_operation_id) return prefix + '请选择车间生产工序'
        const node = nodes.find(op => op.execution_context === 'production' && Number(op.routing_operation_id) === Number(action.routing_operation_id))
        if (!node) return prefix + '关联的工序已不在当前路线中，请重新选择车间生产工序'
        if (action.type === 'exclude_operation' && node.output_mode !== 'flow_only') return prefix + '不能跳过入库工序「' + node.operation_name + '」'
        if (action.type === 'set_operation_standard') {
          const issue = standardIssue(action, canEditRate)
          if (issue) return prefix + '工序「' + node.operation_name + '」的' + issue
        }
        continue
      }
      if (action.type !== 'add_item' && (!action.target_position_uid || !bom.items.some(row => row.component_item_id && row.position_uid === action.target_position_uid))) return prefix + '请重选原用料行'
      if (['replace_item', 'add_item'].includes(action.type)) {
        if (!action.component_item_id) return prefix + '请选择物料'
        if (Number(action.component_item_id) === Number(bom.output_item_id)) return prefix + '物料不能与产出物料相同'
      }
      if (action.type === 'set_qty' && action.qty == null) return prefix + '请填写数量，填 0 将移除物料'
      if (['add_item', 'replace_item'].includes(action.type) && operations && action.operation_id && !operations.some(op => Number(op.id) === Number(action.operation_id))) {
        return prefix + '请重选适用的用料工序，或清空后按路线规则分配'
      }
      if ((action.type === 'add_item' || (action.type === 'replace_item' && action.qty != null)) && !(Number(action.qty) > 0)) return prefix + '物料数量须大于 0'
    }
  }
  return ''
}
