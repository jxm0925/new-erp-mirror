export function poolNames(metadata = {}, scope, current) {
  const source = (metadata.pool_catalog || {})[scope] || metadata.all_customer_pools || metadata.customer_pools || metadata.pools || []
  const names = source.filter(item => typeof item === 'string' || ((!item.status || item.status === 'enabled') && (!scope || !(item.applicable_scopes || []).length || item.applicable_scopes.includes(scope))))
    .map(item => typeof item === 'string' ? item : item.pool_name)
  return [...new Set([...names, current].filter(Boolean))]
}

function normalizeStages(stages) {
  const rows = Array.isArray(stages) ? stages : Object.entries(stages || {}).map(([value, label]) => typeof label === 'object' ? { value, ...label } : { value, label })
  return rows.map(item => typeof item === 'string' ? { value: item, label: item } : { ...item, value: item.key || item.value, label: item.label || item.name || item.key || item.value })
    .filter(item => item.value)
}

export function resolveStageTemplate(metadata = {}, department) {
  const templates = (metadata.stage_templates || []).filter(item => !item.status || item.status === 'enabled')
  let departmentId = Number(typeof department === 'object' && department ? department.department_legacy_id || department.owner_department_legacy_id : department)
  const departments = metadata.stage_template_departments || metadata.departments || []
  const parents = new Map(departments.map(item => [Number(item.legacy_id || item.id), Number(item.parent_legacy_id || item.parent_id)]))
  const visited = new Set()
  // 部门绑定向父级逐层查找，子部门专属模板优先；失父或成环时回到默认模板。
  while (departmentId > 0 && !visited.has(departmentId)) {
    visited.add(departmentId)
    const template = templates.find(item => (item.department_legacy_ids || []).some(id => Number(id) === departmentId))
    if (template) return template
    departmentId = parents.get(departmentId)
  }
  return metadata.default_stage_template || templates.find(item => item.is_default) || null
}

function legacyStageOptions(metadata, scope) {
  const catalog = (metadata.stage_catalog || {})[scope] || metadata.nine_step_stages
  return normalizeStages(Array.isArray(catalog) ? catalog : scope === 'opportunity' ? metadata.stages : catalog)
}

function legacyStageValue(scope, value) {
  const aliases = scope === 'opportunity'
    ? { requirement: 'step_4_solution', solution: 'step_5_value', product: 'step_6_consensus', price: 'step_7_commitment', contract: 'step_8_closing', 2: 'step_4_solution', 3: 'step_5_value', 4: 'step_6_consensus', 5: 'step_7_commitment', 6: 'step_8_closing' }
    : scope === 'lead' ? { step_1: 'step_1_self', step_2: 'step_2_discover', step_3: 'step_3_confirm', 0: 'step_1_self', 1: 'step_3_confirm', '第1步｜营销自己': 'step_1_self', '第2步｜发现需求': 'step_2_discover', '第3步｜确认需求': 'step_3_confirm' } : { '第9步｜赢销企业': 'step_9_advocacy' }
  return aliases[value] || value
}

export function stageLabel(metadata = {}, scope, department, value, currentLabel) {
  if (value == null || value === '') return ''
  const template = resolveStageTemplate(metadata, department)
  const sources = [...normalizeStages((template || {}).stages), ...legacyStageOptions(metadata, scope), ...(metadata.stage_templates || []).flatMap(item => normalizeStages(item.stages))]
  const canonical = legacyStageValue(scope, value)
  const stage = sources.find(item => (!item.scope || item.scope === scope) && (item.value === value || item.label === value)) || sources.find(item => (!item.scope || item.scope === scope) && (item.value === canonical || item.label === canonical))
  if (stage) return stage.label
  if (currentLabel && currentLabel !== value) return currentLabel
  const historicalLabels = { step_1_self: '第1步｜营销自己', step_2_discover: '第2步｜发现需求', step_3_confirm: '第3步｜确认需求', step_4_solution: '第4步｜产品方案', step_5_value: '第5步｜营销产品', step_6_consensus: '第6步｜达成共识', step_7_commitment: '第7步｜要求承诺', step_8_closing: '第8步｜确认成交', step_9_advocacy: '第9步｜赢销企业' }
  return historicalLabels[canonical] || canonical
}

export function stageOptions(metadata = {}, scope, department, current, currentLabel) {
  const template = resolveStageTemplate(metadata, department)
  const stages = template ? normalizeStages(template.stages).filter(item => !scope || item.scope === scope).sort((a, b) => Number(a.sort_order || 0) - Number(b.sort_order || 0)) : legacyStageOptions(metadata, scope)
  // 只保留旧值作为当前选项，不把历史 key/中文标签自动改写成新模板的 key。
  if (current != null && current !== '' && !stages.some(item => item.value === current)) stages.push({ value: current, label: stageLabel(metadata, scope, department, current, currentLabel), historical: true })
  return stages
}

export function inferTradeType(department = {}, values = []) {
  if (department.trade_type) return department.trade_type
  const name = department.pathLabel || department.department_path || department.department_name || department.name || ''
  const choices = /外贸/.test(name) ? ['外贸', 'foreign'] : /B端|B 端|内贸业务/.test(name) ? ['内贸业务', 'domestic'] : ['内贸销售', 'domestic']
  return choices.find(value => !values.length || values.includes(value)) || choices[0]
}
