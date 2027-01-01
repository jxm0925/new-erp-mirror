const legacyRoles = { M: 'length_measure', M2: 'area_measure', SQM: 'area_measure', ROOT: 'length_piece', SHEET: 'area_piece' }
const canonicalUnit = unit => (unit?.is_legacy && (unit.standard_unit || unit.standardUnit)) || unit || {}
const positive = value => Number.isFinite(Number(value)) && Number(value) > 0 ? Number(value) : null

export function cuttingUnitRole(unit) {
  const current = canonicalUnit(unit)
  // 老单据缺少角色时才按旧编码识别。名称、显示符号可编辑，不能作为换算依据。
  return current.cutting_measure_role || legacyRoles[String(current.unit_code || '').trim().toUpperCase()] || 'none'
}

export function cuttingUnitKind(unit) {
  return ({ length_measure: 'm', area_measure: 'm2', length_piece: 'root', area_piece: 'sheet' })[cuttingUnitRole(unit)] || null
}

export function cuttingMetricFactor(unit) {
  const current = canonicalUnit(unit)
  if (!['length_measure', 'area_measure'].includes(cuttingUnitRole(current))) return null
  return positive(current.cutting_metric_factor ?? current.unit_metric_factor ?? (current.cutting_measure_role ? null : 1))
}

export function sheetDimensions(item = {}) {
  const result = {
    length_mm: positive(item.standard_sheet_length_mm),
    width_mm: positive(item.standard_sheet_width_mm),
    thickness_mm: positive(item.standard_thickness_mm)
  }
  if (item.management_scope === 'office' ||
    [item.standard_sheet_length_mm, item.standard_sheet_width_mm].some(value => String(value ?? '').trim())) return result
  const spec = String(item.spec || '').trim()
  const match = spec.match(/^(\d{1,10}(?:\.\d{1,3})?)\s*[*×x]\s*(\d{1,10}(?:\.\d{1,2})?)(?:\s*[*×x]\s*(\d{1,10}(?:\.\d{1,3})?))?\s*(?:mm|毫米)?$/i)
  if (!match) return result
  const parts = match.slice(1).filter(Boolean).sort((a, b) => a - b)
  if (!positive(parts[0])) return result
  const thickness = parts.length === 3 ? parts.shift() : null
  // 与 Item::cuttingSpec 和小程序一致，只推断首尾且不超过短边十分之一的板厚。
  if (thickness && (Number(thickness) === Number(match[2]) || thickness * 10 > Number(parts[0]) ||
    !/^\d{1,7}(?:\.\d{1,3})?$/.test(thickness))) return result
  if (parts.some(value => /\.\d{3}$/.test(value))) return result
  return { length_mm: Number(parts[1]), width_mm: Number(parts[0]), thickness_mm: result.thickness_mm || positive(thickness) }
}

// 面积按 0.0001 mm² 计，按库存单位精度向上取，避免临界值浮点偏差。
// 计入损耗时先算整片面积，避免把片数当作面积单位的扣库量。
export function packingAreaQuantity(used, board, loss, item) {
  const measured = cuttingUnitRole(item) === 'area_measure'
  const places = item.unit_allow_decimal === false || (loss && !measured) ? 0 : Number(item.unit_decimal_places || 0)
  if (!Number.isInteger(places) || places < 0 || places > 8) return null
  if (board <= 0n || used <= 0n || ['length_measure', 'length_piece'].includes(cuttingUnitRole(item))) return null
  const fullArea = ((used + board - 1n) / board) * board
  let unitArea = board
  if (measured) {
    const factor = cuttingMetricFactor(item)
    if (!factor) return null
    unitArea = BigInt(factor.toFixed(8).replace('.', '')) * 100n
    if (unitArea <= 0n) return null
  }
  const amount = (loss ? fullArea : used) * (10n ** BigInt(places))
  const units = (amount + unitArea - 1n) / unitArea
  return { units, places, lossArea: loss ? fullArea - used : 0n }
}

// 各库位均用实际尺寸换算库存数量。采购单位的换算只发生在采购数量转为库存数量时。
export function physicalInventoryQuantity(entries, mode, unit) {
  const role = cuttingUnitRole(unit)
  if (role === (mode === 'length' ? 'length_piece' : 'area_piece')) return entries.length
  const factor = cuttingMetricFactor(unit)
  if (!factor || role !== (mode === 'length' ? 'length_measure' : 'area_measure')) return null
  const amount = entries.reduce((sum, { dimensions: d }) => {
    const length = Number(d?.length_mm || 0)
    return sum + (mode === 'length' ? length / 1000 : length * Number(d?.width_mm || 0) / 1000000)
  }, 0)
  return Number((amount / factor).toFixed(8))
}

export function cuttingQuantityBasis(line) {
  return line?.cutting_quantity_basis || line?.cut_dimensions?.quantity_basis || line?.cutting_quantity_snapshot?.quantity_basis || 'dimensions_pieces'
}

export function totalLengthMetres(value) {
  const text = value == null ? '' : String(value).trim()
  if (!/^\d+(?:\.\d+)?$/.test(text)) return ''
  const [whole, fraction = ''] = text.split('.')
  const padded = whole.padStart(4, '0')
  return `${padded.slice(0, -3)}.${padded.slice(-3)}${fraction}`.replace(/^0+(?=\d)/, '').replace(/0+$/, '').replace(/\.$/, '')
}

export function totalLengthMillimetres(value, precision = 2) {
  if (value == null || String(value).trim() === '') return null
  const digitsAfterPoint = precision + 3
  const text = typeof value === 'number' && Number.isFinite(value) ? value.toFixed(digitsAfterPoint) : String(value).trim()
  if (!new RegExp(`^\\d+(?:\\.\\d{0,${digitsAfterPoint}})?$`).test(text)) return null
  const [whole, fraction = ''] = text.split('.')
  const digits = `${whole}${fraction.padEnd(digitsAfterPoint, '0')}`
  return `${digits.slice(0, -precision)}.${digits.slice(-precision)}`.replace(/^0+(?=\d)/, '')
}

export function cuttingAreaSquareMetres(value) {
  const text = value == null ? '' : String(value).trim()
  if (!/^\d+(?:\.\d+)?$/.test(text)) return ''
  const [whole, fraction = ''] = text.split('.')
  const padded = whole.padStart(7, '0')
  return `${padded.slice(0, -6)}.${padded.slice(-6)}${fraction}`.replace(/^0+(?=\d)/, '').replace(/0+$/, '').replace(/\.$/, '')
}

export function cuttingAreaSquareMillimetres(value) {
  const text = value == null ? '' : String(value).trim()
  if (!/^\d+(?:\.\d{0,8})?$/.test(text)) return null
  const [whole, fraction = ''] = text.split('.')
  const digits = `${whole}${fraction.padEnd(8, '0')}`
  return `${digits.slice(0, -2)}.${digits.slice(-2)}`.replace(/^0+(?=\d)/, '')
}

// 即时展示使用同一几何口径；正式数量及八位快照始终由后端重新计算。
export function previewCuttingQuantity(line, unit) {
  const mode = line.cutting_mode || (line.is_length_cut_material ? 'length' : 'none')
  if (!['length', 'sheet'].includes(mode)) return { quantity: Number(line.qty), error: null }
  const current = unit || line.unit || line
  const kind = cuttingUnitKind(current)
  const factor = cuttingMetricFactor(current)
  if (kind && (mode === 'length') !== ['m', 'root'].includes(kind)) return { quantity: null, error: '下料方式与库存单位的物理角色不一致，请核对物料' }
  if (['m', 'm2'].includes(kind) && !factor) return { quantity: null, error: '请核对库存单位的下料换算因子' }
  const basis = cuttingQuantityBasis(line)
  if (!['dimensions_pieces', 'total_length'].includes(basis) || (basis === 'total_length' && mode !== 'length')) return { quantity: null, error: '按总用量仅适用于长料，板材仍按单件尺寸和件数登记' }
  const totalLength = basis === 'total_length' ? Number(line.total_length_mm) : null
  const length = Number(line.cut_length_mm)
  const width = Number(line.cut_width_mm)
  const pieces = Number(line.piece_qty)
  if (basis === 'total_length' && totalLength > 9999999999.99) return { quantity: null, error: '请填写有效的每份总用量，最多保留五位小数（米）' }
  const stock = line.stock_dimensions || {}
  const item = line.component_item || line
  const sheet = mode === 'sheet' ? sheetDimensions(item) : {}
  // 手工指定的原板尺寸始终成组使用，防止把实际长度和另一种标准板的宽度拼接计算。
  const selectedSheet = stock.length_mm || stock.width_mm ? stock : sheet
  const stockLength = Number(mode === 'length' ? (stock.length_mm || line.standard_stock_length_mm || item.standard_stock_length_mm) : selectedSheet.length_mm)
  const stockWidth = Number(selectedSheet.width_mm)
  const warnings = []
  if (mode === 'length' && basis !== 'total_length' && stockLength > 0 && length > stockLength) warnings.push('单段下料长度超过所选标准原料长度。')
  if (mode === 'sheet' && length > 0 && width > 0 && stockLength > 0 && stockWidth > 0) {
    const fits = length <= stockLength && width <= stockWidth
    const rotated = line.allow_cut_rotation && length <= stockWidth && width <= stockLength
    if (!fits && !rotated) warnings.push('单件裁切长宽超过所选标准原料尺寸。')
  }
  const stockThickness = Number(stock.nominal_thickness_mm || stock.thickness_mm || sheet.thickness_mm)
  if (stockThickness > 0 && Number(line.cut_thickness_mm) > 0 && Number(line.cut_thickness_mm) !== stockThickness) warnings.push('裁切要求厚度与所选原料规格厚度不一致。')

  // 板厚不参与面积换算。尺寸缺失或非几何库存单位仍可手填用量。
  const complete = basis === 'total_length' ? totalLength > 0 : length > 0 && pieces > 0 && (mode !== 'sheet' || width > 0)
  const divisor = mode === 'length' ? { m: 1000 * factor, root: stockLength }[kind] : { m2: 1000000 * factor, sheet: stockLength * stockWidth }[kind]
  if (!complete || !(divisor > 0)) {
    return { manual: true, quantity: line.qty, warnings, error: null }
  }
  const theoretical = (basis === 'total_length' ? totalLength : length * pieces * (mode === 'sheet' ? width : 1)) / divisor
  const theoreticalQuantity = Math.round((theoretical + Number.EPSILON) * 100000000) / 100000000
  const quantity = Math.round((theoreticalQuantity + Number.EPSILON) * 10000) / 10000
  if (!(quantity > 0) || quantity > 9999999999.9999) return { quantity: null, warnings, error: '理论耗用超出 BOM 四位小数可记录范围，请调整计量单位' }
  return { quantity, theoreticalQuantity, warnings, error: null }
}
