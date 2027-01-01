const pumpYes = ['需要控制水泵', '需要', '是', '1', 'true']
const pumpNo = ['不需要控制水泵', '不需要', '否', '0', 'false']

function pumpFlag(value) {
  const text = String(value).trim().toLowerCase()
  if (pumpYes.includes(text)) return true
  if (pumpNo.includes(text)) return false
  return null
}

// 旧草稿可能只有独立列。水泵的 false 是有效选值，需转换成当前 BOM 实际使用的文字。
export function bomOptionValue(line, option) {
  const { option_code: code, option_values: values } = option
  const options = line.configuration_snapshot?.bom_options || {}
  let selected = Object.prototype.hasOwnProperty.call(options, code) ? options[code] : null
  if ((selected == null || selected === '') && (code === 'electric' || code === 'need_pump')) selected = line[code]
  if (selected == null || selected === '') return ''
  const text = String(typeof selected === 'boolean' ? Number(selected) : selected)
  if (code === 'need_pump' && !values.includes(text)) {
    const pump = pumpFlag(text)
    if (pump != null) return (pump ? pumpYes : pumpNo).find(alias => values.includes(alias)) || text
  }
  return text
}

// 商品属性与 BOM 使用同一种快照，只有真正的 BOM 定义才能参与用料试算。
export function lineOptionDefinitions(line) {
  const bom = line.bom_option_definitions_preview || line.bom_option_definitions || []
  return bom.length ? bom : (line.custom_options || [])
}

// 按定义重建整份选择，换规格不沿用旧键。无默认值的空项留给确认前补齐。
export function configureBomOptions(line, { reset = false, code, value } = {}) {
  const snapshot = { ...line.configuration_snapshot }
  // 旧单初始化、修改独立电气列都不能移除已冻结而现已停用的属性，或替历史行补入新默认值。
  if (!reset && !code && line.id && snapshot.bom_option_source === 'product') return
  delete snapshot.bom_option_source
  delete snapshot.bom_option_labels
  const options = {}
  const definitions = lineOptionDefinitions(line)
  for (const option of definitions) {
    const selected = code === option.option_code ? value : !reset && bomOptionValue(line, option)
    const next = code === option.option_code ? selected : selected || option.default_value
    if (next) options[option.option_code] = next
  }
  if (definitions.length) {
    snapshot.bom_options = options
  } else {
    delete snapshot.bom_options
  }
  if (line.bom_option_definitions_preview.length) {
    line.electric = options.electric || ''
    line.need_pump = pumpFlag(options.need_pump)
  } else {
    if (reset || line.product_electric_mode === 'hidden') line.electric = ''
    if (reset || line.product_need_pump_mode === 'hidden') line.need_pump = null
  }
  line.configuration_snapshot = snapshot
}

// 详情优先使用成交时的中文名称，后续 BOM 改名或停用不影响旧单。
export function selectedBomOptions(line) {
  const { bom_options: options = {}, bom_option_labels: labels } = line.configuration_snapshot || {}
  if (!options || !Object.keys(options).length) return []
  const definitions = lineOptionDefinitions(line)
  const names = new Map(definitions.map(option => [option.option_code, option.option_name]))
  const values = { ...options }
  if (values.electric == null && line.electric) values.electric = line.electric
  if (values.need_pump == null && line.need_pump != null) values.need_pump = line.need_pump
  return Object.entries(values).filter(([, value]) => value != null && value !== '').map(([code, value]) => {
    const pump = code === 'need_pump' ? pumpFlag(value) : null
    const name = labels?.[code] || names.get(code) || ({ electric: '工作电压', need_pump: '原水泵控制' })[code] || code
    const text = pump == null ? value : (pump ? '需要' : '不需要')
    const short = pump == null ? (code === 'electric' ? value : `${name}:${text}`) : (pump ? '控原水泵' : '不控原水泵')
    return { code, name, text, short }
  })
}
