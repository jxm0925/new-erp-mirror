function decimal(value, scale, allowZero) {
  const text = String(value === undefined || value === null ? '' : value).trim();
  if (!new RegExp('^\\d{1,10}(?:\\.\\d{1,' + scale + '})?$').test(text) || (!allowZero && compare(text, '0') === 0)) throw new Error('实际耗用数量或尺寸必须为有效的正十进制数');
  return text;
}
function parts(value) {
  const pair = String(value).split('.');
  return [pair[0].replace(/^0+(?=\d)/, ''), (pair[1] || '').padEnd(8, '0')];
}
function compare(left, right) {
  const a = parts(left); const b = parts(right);
  if (a[0].length !== b[0].length) return a[0].length > b[0].length ? 1 : -1;
  if (a[0] !== b[0]) return a[0] > b[0] ? 1 : -1;
  return a[1] === b[1] ? 0 : a[1] > b[1] ? 1 : -1;
}
function add(left, right) {
  const a = parts(left); const b = parts(right); const fraction = Number(a[1]) + Number(b[1]);
  return String(Number(a[0]) + Number(b[0]) + Math.floor(fraction / 100000000)) + '.' + String(fraction % 100000000).padStart(8, '0');
}
// 库存来源与打包实耗使用同一套板材规格。任一结构化边长存在时，不从旧规格拼接另一边。
function boardDimensions(item) {
  const dimension = value => Number.isFinite(Number(value)) && Number(value) > 0 ? String(Number(value)) : '';
  const result = {
    board_length_mm: dimension(item?.standard_sheet_length_mm),
    board_width_mm: dimension(item?.standard_sheet_width_mm),
    board_thickness_mm: dimension(item?.standard_thickness_mm),
  };
  if (item?.management_scope === 'office' ||
    [item?.standard_sheet_length_mm, item?.standard_sheet_width_mm].some(value => String(value ?? '').trim())) return result;
  const spec = String(item?.spec || '').trim();
  const match = spec.match(/^(\d{1,10}(?:\.\d{1,3})?)\s*[*×x]\s*(\d{1,10}(?:\.\d{1,2})?)(?:\s*[*×x]\s*(\d{1,10}(?:\.\d{1,3})?))?\s*(?:mm|毫米)?$/i);
  if (!match) return result;
  const parts = match.slice(1).filter(Boolean).sort((a, b) => a - b);
  if (!dimension(parts[0])) return result;
  const thickness = parts.length === 3 ? parts.shift() : null;
  // 与 Item::cuttingSpec 和 PC 一致，只推断首尾且不超过短边十分之一的板厚。
  if (thickness && (Number(thickness) === Number(match[2]) || thickness * 10 > Number(parts[0]) ||
    !/^\d{1,7}(?:\.\d{1,3})?$/.test(thickness))) return result;
  if (parts.some(value => /\.\d{3}$/.test(value))) return result;
  result.board_length_mm = dimension(parts[1]);
  result.board_width_mm = dimension(parts[0]);
  result.board_thickness_mm = result.board_thickness_mm || dimension(thickness);
  return result;
}

function parsePieces(text) {
  return String(text || '').split(/[\n;；,，]+/).map(line => line.trim()).filter(Boolean).map(line => {
    const match = line.match(/^(\d+(?:\.\d{1,2})?)\s*[*×xX]\s*(\d+(?:\.\d{1,2})?)(?:\s*[*×xX]\s*(\d+))?$/);
    if (!match) throw new Error('裁切块格式应为：长*宽*块数，例如 1200*600*2');
    return { length_mm: match[1], width_mm: match[2], qty: Number(match[3] || 1) };
  });
}
function scaledAreaUnits(amount, unitArea, places) {
  // 微信旧基础库不能解析大整数字面量。支持 BigInt 时一次精确向上取整，否则逐位计算小数。
  if (typeof BigInt === 'function') {
    const divisor = BigInt(unitArea);
    return Number((BigInt(amount) * BigInt(Math.pow(10, places)) + divisor - BigInt(1)) / divisor);
  }
  let remainder = amount % unitArea;
  let units = (amount - remainder) / unitArea;
  for (let i = 0; i < places; i++) {
    const expanded = remainder * 10;
    if (!Number.isSafeInteger(expanded) || !Number.isSafeInteger(units * 10)) {
      throw new Error('尺寸或数量超出可换算精度，请分批登记');
    }
    remainder = expanded % unitArea;
    units = units * 10 + (expanded - remainder) / unitArea;
    if (!Number.isSafeInteger(units)) throw new Error('尺寸或数量超出可换算精度，请分批登记');
  }
  return units + (remainder ? 1 : 0);
}
function areaResult(row) {
  const area = row.area || {};
  if (['length_piece', 'length_measure'].includes(row.cutting_measure_role)) throw new Error('长度单位不适用板材面积换算');
  const hundredths = value => {
    if (!/^\d{1,6}(?:\.\d{1,2})?$/.test(String(value)) || Number(value) <= 0) throw new Error('长宽须大于 0，最多保留两位小数');
    return Math.round(Number(value) * 100);
  };
  const board = hundredths(area.board_length_mm) * hundredths(area.board_width_mm);
  const pieces = parsePieces(area.pieces_text);
  if (!pieces.length || pieces.length > 50) throw new Error('请登记1至50条裁切块');
  const used = pieces.reduce((sum, p) => {
    if (p.qty < 1 || p.qty > 10000) throw new Error('裁切块数须为 1 至 10000 的整数');
    return sum + hundredths(p.length_mm) * hundredths(p.width_mm) * p.qty;
  }, 0);
  const measured = row.cutting_measure_role === 'area_measure';
  const loss = area.remnant === 'loss';
  const places = row.unit_allow_decimal === false || (loss && !measured) ? 0 : Number(row.unit_decimal_places || 0);
  if (!Number.isInteger(places) || places < 0 || places > 8) throw new Error('请核对库存单位的小数精度');
  const metric = Number(row.cutting_metric_factor);
  if (measured && !(Math.round(metric * 1e8) > 0)) throw new Error('请核对库存单位的面积换算因子');
  // 按 0.0001 mm² 计，区分整片损耗面积和实际库存单位。超出整数精度时由用户核对后分批登记。
  const fullArea = Math.ceil(used / board) * board;
  const unitArea = measured ? Math.round(metric * 1e8) * 100 : board;
  if (![board, used, fullArea, unitArea].every(Number.isSafeInteger)) throw new Error('尺寸或数量超出可换算精度，请分批登记');
  const amount = loss ? fullArea : used;
  const units = scaledAreaUnits(amount, unitArea, places);
  const quantity = units / Math.pow(10, places);
  // 后续表单使用 Number，转回十进制后也必须能保留最末一位库存精度。
  if (!Number.isSafeInteger(units) || Number(quantity.toFixed(places).replace('.', '')) !== units) {
    throw new Error('尺寸或数量超出可换算精度，请分批登记');
  }
  return { pieces, used: used / 10000, quantity, lossArea: loss ? (fullArea - used) / 10000 : 0 };
}
function wholeOnly(row) { return (row.area || {}).remnant !== 'loss' && (row.unit_allow_decimal === false || !Number(row.unit_decimal_places || 0)); }
function areaText(row) {
  try {
    const r = areaResult(row);
    const remnant = row.area.remnant === 'loss' ? '，损耗 ' + (r.lossArea / 1e6).toFixed(4) + ' m²' : '，余板回库';
    const precision = wholeOnly(row) ? '。当前库存单位仅支持整数，扣库数量已向上取整' : '';
    return '裁切面积 ' + (r.used / 1e6).toFixed(4) + ' m²，扣库存 ' + r.quantity + (row.unit_name ? ' ' + row.unit_name : '') + remnant + precision;
  } catch (error) { return error.message; }
}
function physicalQuantity(material, identities) {
  const measured = ['length_measure', 'area_measure'].includes(material.cutting_measure_role);
  // 历史按件的来源没有折算量。长度和面积必须使用库存接口按逐件实物换算的值。
  const total = identities.reduce((sum, item) => {
    const qty = item.inventory_qty ?? (measured ? null : '1');
    if (qty == null) throw new Error('缺少实物库存数量，请刷新后重新选择');
    return add(sum, decimal(qty, 8, false));
  }, '0');
  return total.replace(/(\.\d*?[1-9])0+$|\.0+$/, '$1');
}

function buildMaterials(rows) {
  if (!rows.length) throw new Error('请选择实际材料和库存来源');
  const totals = {};
  return rows.map(row => {
    const id = Number(row.id); if (!Number.isSafeInteger(id) || id <= 0) throw new Error('库存来源必须引用真实记录');
    const quantity = decimal(row.base_qty, 8, false); const available = decimal(row.quantity_available, 8, true);
    totals[id] = add(totals[id] || '0', quantity);
    if (compare(totals[id], available) > 0) throw new Error('实际耗用不能超过该库存来源的可用数量');
    if (row.unit_decimal_places !== undefined && row.unit_decimal_places !== null) {
      const places = row.unit_allow_decimal === false ? 0 : Number(row.unit_decimal_places);
      const fraction = quantity.split('.')[1] || '';
      if (!Number.isInteger(places) || places < 0 || places > 8 || /[1-9]/.test(fraction.slice(places))) throw new Error('实际耗用超过库存单位允许的小数精度');
    }
    const identities = (row.identities || []).map(person => Number(person.id));
    if (identities.some(value => !Number.isSafeInteger(value) || value <= 0) || new Set(identities).size !== identities.length) throw new Error('材料实物或序列号身份无效或重复');
    if (row.physical) {
      if (!identities.length || compare(quantity, physicalQuantity(row, row.identities)) !== 0) throw new Error('实际耗用必须与所选实物的库存数量一致');
    } else {
      if (row.serial_tracking_mode === 'required' && compare(quantity, String(identities.length)) !== 0) throw new Error('实际耗用数量必须与序列号数量一致');
      if (row.serial_tracking_mode === 'optional' && compare(quantity, String(identities.length)) < 0) throw new Error('材料序列号数量不能超过实际耗用');
    }
    const result = { inventory_balance_id: id, base_qty: quantity,
      physical_material_ids: row.physical ? identities : [], inventory_serial_ids: !row.physical && row.serial_tracking_mode !== 'none' ? identities : [] };
    const dimensions = {};
    ['length_mm', 'width_mm', 'thickness_mm'].forEach(axis => {
      const value = row.usage_dimensions && row.usage_dimensions[axis];
      if (value !== undefined && value !== null && String(value).trim() !== '') dimensions[axis] = decimal(value, axis === 'thickness_mm' ? 3 : 2, false);
    });
    const remark = String(row.usage_remark || '').trim(); if (Array.from(remark).length > 500) throw new Error('实际用料备注最多500字');
    if (Object.keys(dimensions).length) result.usage_dimensions = dimensions;
    if (remark) result.usage_remark = remark;
    if (row.area && row.area.enabled && !row.physical) {
      const area = areaResult(row);
      if (compare(quantity, String(area.quantity)) !== 0) throw new Error('按面积应耗用 ' + area.quantity + (row.unit_name ? ' ' + row.unit_name : '') + '，请核对实际耗用数量');
      result.area_usage = { board_length_mm: Number(row.area.board_length_mm).toFixed(2), board_width_mm: Number(row.area.board_width_mm).toFixed(2),
        remnant: row.area.remnant === 'loss' ? 'loss' : 'return', pieces: area.pieces };
    }
    return result;
  });
}
module.exports = { buildMaterials, physicalQuantity, boardDimensions, areaResult, areaText };
