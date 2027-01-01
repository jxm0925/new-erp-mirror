// 界面用百分数，接口用 6 位小数比例。只提交当前计酬方式对应的值，避免切换后旧输入覆盖本次选择。
export const percentText = rate => rate == null || rate === '' ? '' : String(Number((Number(rate) * 100).toFixed(4)))
export const isPieceRate = row => row?.pricing_mode === 'fixed_piece_rate'
export const validPiecePrice = value => /^\d+(\.\d{1,4})?$/.test(String(value ?? '').trim()) && Number(value) > 0 && Number(value) <= 99999999.9999
export const piecePriceError = '固定计件单价须大于 0 且不超过 99999999.9999 元，最多 4 位小数'

export function pricingInputs(row) {
  return {
    pricing_mode: row.pricing_mode || 'sales_ratio',
    price_locked: isPieceRate(row) && row.fixed_unit_price == null,
    performance_percent: percentText(row.performance_rate ?? row.rate),
    fixed_unit_price: row.fixed_unit_price == null ? '' : String(Number(row.fixed_unit_price))
  }
}

export function pricingPayload(row) {
  const override = row.performance_mode === 'override'
  return {
    performance_mode: row.performance_mode,
    pricing_mode: override ? row.pricing_mode : null,
    performance_rate: override && !isPieceRate(row) ? (Number(row.performance_percent) / 100).toFixed(6) : null,
    fixed_unit_price: override && isPieceRate(row) && !row.price_locked ? String(row.fixed_unit_price).trim() : null
  }
}

export function pricingText(row) {
  if (!row || row.source === 'missing' || row.pricing_source === 'missing') return '未配置'
  if (['zero', 'none'].includes(row.pricing_source ?? row.source) || row.pricing_mode === 'none') return '不计'
  if (isPieceRate(row)) {
    return row.fixed_unit_price == null || row.fixed_unit_price === '' ? '固定计件' : '固定计件 ¥' + Number(row.fixed_unit_price) + '/件'
  }
  const percent = percentText(row.rate ?? row.performance_rate)
  return percent === '' ? '未配置' : '比例 ' + percent + '%'
}

export function basePricingText(row) {
  return pricingText({
    pricing_mode: row.base_pricing_mode,
    fixed_unit_price: row.base_fixed_unit_price,
    rate: row.base_performance_rate,
    source: row.base_performance_source
  })
}
