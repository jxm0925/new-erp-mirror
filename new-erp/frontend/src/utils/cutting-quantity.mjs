export function cuttingUnitKind(unit) {
  if (!unit) return null
  if (unit.is_legacy && unit.standard_unit) unit = unit.standard_unit
  const code = String(unit.unit_code || '').trim().toUpperCase()
  const symbol = String(unit.symbol || unit.unit_symbol || '').trim().toUpperCase().replace(/²/g, '2').replace(/㎡/g, 'M2').replace(/\^/g, '')
  if (code === 'M' || symbol === 'M') return 'm'
  if (['M2', 'SQM', 'SQUAREMETRE'].includes(code) || ['M2', '平方米'].includes(symbol)) return 'm2'
  if (code === 'ROOT' || symbol === '根') return 'root'
  if (code === 'SHEET' || symbol === '张') return 'sheet'
  return null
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
  const kind = cuttingUnitKind(unit)
  const basis = cuttingQuantityBasis(line)
  if (!['dimensions_pieces', 'total_length'].includes(basis) || (basis === 'total_length' && mode !== 'length')) return { quantity: null, error: '按总用量仅适用于长料，板材仍按单件尺寸和件数登记' }
  const totalLength = basis === 'total_length' ? Number(line.total_length_mm) : null
  const length = Number(line.cut_length_mm)
  const width = Number(line.cut_width_mm)
  const pieces = Number(line.piece_qty)
  if (basis === 'total_length' && totalLength > 9999999999.99) return { quantity: null, error: '请填写有效的每份总用量，最多保留五位小数（米）' }
  const stock = line.stock_dimensions || {}
  const stockLength = Number(stock.length_mm || (mode === 'length' ? line.standard_stock_length_mm : null))
  const stockWidth = Number(stock.width_mm)
  const warnings = []
  if (mode === 'length' && basis !== 'total_length' && stockLength > 0 && length > stockLength) warnings.push('单段下料长度超过所选标准原料长度。')
  if (mode === 'sheet' && length > 0 && width > 0 && stockLength > 0 && stockWidth > 0) {
    const fits = length <= stockLength && width <= stockWidth
    const rotated = line.allow_cut_rotation && length <= stockWidth && width <= stockLength
    if (!fits && !rotated) warnings.push('单件裁切长宽超过所选标准原料尺寸。')
  }
  const stockThickness = Number(stock.nominal_thickness_mm || stock.thickness_mm)
  if (stockThickness > 0 && Number(line.cut_thickness_mm) > 0 && Number(line.cut_thickness_mm) !== stockThickness) warnings.push('裁切要求厚度与所选原料规格厚度不一致。')

  // 与 CuttingQuantityCalculator 一致：板厚不参与面积换算，缺尺寸或单位不适配时使用库存基本单位的手填量。
  const complete = basis === 'total_length' ? totalLength > 0 : length > 0 && pieces > 0 && (mode !== 'sheet' || width > 0)
  const divisor = mode === 'length' ? { m: 1000, root: stockLength }[kind] : { m2: 1000000, sheet: stockLength * stockWidth }[kind]
  if (!complete || !(divisor > 0)) {
    return { manual: true, quantity: line.qty, warnings, error: null }
  }
  const theoretical = (basis === 'total_length' ? totalLength : length * pieces * (mode === 'sheet' ? width : 1)) / divisor
  const theoreticalQuantity = Math.round((theoretical + Number.EPSILON) * 100000000) / 100000000
  const quantity = Math.round((theoreticalQuantity + Number.EPSILON) * 10000) / 10000
  if (!(quantity > 0) || quantity > 9999999999.9999) return { quantity: null, warnings, error: '理论耗用超出 BOM 四位小数可记录范围，请调整计量单位' }
  return { quantity, theoreticalQuantity, warnings, error: null }
}
