const view = require('./warehouse-page');

function configTags(info, workOrder) {
  // 选配项已包含电压和原水泵的真实选值，不能再追加兼容列的简写。
  const items = [info?.bom_option_items, workOrder?.bom_option_items].find(list => Array.isArray(list) && list.length);
  const codes = new Set();
  const tags = [];
  (items || [{ text: info?.electric || workOrder?.electric }, { text: info?.pump_label || workOrder?.pump_label }]).forEach(item => {
    const text = String(item?.text || '').trim();
    if (!text || (item.code && codes.has(item.code)) || tags.some(tag => tag.text === text)) return;
    if (item.code) codes.add(item.code);
    tags.push({ text, tone: 'config' });
  });
  return tags;
}

function configText(info, workOrder) {
  return configTags(info, workOrder).map(tag => tag.text).join(' · ');
}

// 合包、整单发运可能对应多种配置，按商品标明选值，不能把首行配置套给整单。
function lineConfigText(lines) {
  const descriptions = new Set();
  (lines || []).forEach(line => {
    const text = line.config_summary || configText(line);
    const name = line.product_name || line.item_name || line.name || line.item_code;
    if (text) descriptions.add(name ? `${name}：${text}` : text);
  });
  return Array.from(descriptions).join('；');
}

function flags(info = {}, workOrder = {}, withDue = true) {
  info = info || {};
  workOrder = workOrder || {};
  const result = [];
  const priority = info.priority == null ? workOrder.priority : info.priority;
  if (info.is_urgent || workOrder.is_urgent || (priority != null && Number(priority) <= 2)) result.push({ text: '加急', tone: 'red' });
  if (info.is_delay) result.push({ text: `延期${info.delay_short ? '至 ' + info.delay_short : ''}`, tone: 'amber' });
  if (info.is_special_customized || workOrder.is_special_customized) result.push({ text: '特殊定制', tone: 'purple' });
  else if (info.is_customized || workOrder.is_customized || workOrder.is_custom) result.push({ text: '定制', tone: 'purple' });
  result.push(...configTags(info, workOrder));
  if (!info.sales_order_no && !workOrder.sales_order_no && workOrder.source_type !== 'sales' && Object.keys(workOrder).length) result.push({ text: '备货', tone: 'gray' });
  const due = info.due_short || workOrder.dueText || String(workOrder.planned_finish_date || '').slice(5, 10);
  if (withDue && due) result.push({ text: `${info.sales_order_no || workOrder.sales_order_no ? '交期' : '截止'} ${due}`, tone: 'soft-red' });
  return result;
}

function orderInfo(info, row) {
  if (!info) return null;
  if (!info.bom_option_items?.length && row?.bom_option_items?.length) {
    info = Object.assign({}, info, { bom_option_items: row.bom_option_items });
  }
  return Object.assign({}, info, {
    config_summary: configText(info) || info.config_summary || row?.config_summary || null,
    flags: flags(info, {}, false),
    addressChanged: (info.changed || []).some(change => change.field === 'address' || change === 'address'),
    dueTone: info.is_overdue || info.is_urgent ? 'red' : (info.is_delay ? 'amber' : 'muted'),
    dueText: [info.is_delay && info.delay_date ? info.delay_date : info.required_delivery_date, info.due_left_text, info.is_delay ? '已延期' : ''].filter(Boolean).join(' · '),
  });
}

function notices(info, notes = {}, operationName = '', config = configText(info) || info?.config_summary || notes.config_summary || '') {
  const sales = notes.sales_note || null;
  const supervisor = notes.supervisor_note || null;
  const changes = ((info && info.changed) || []).filter(change => change.field !== 'line_remark').map(change => ({
    text: typeof change === 'string' ? change : `${change.label}：${change.before || '（空）'} → ${change.after || '（空）'}`,
  }));
  if (sales && sales.is_modified) changes.push({ text: `${operationName}备注：${sales.previous_content || '（空）'} → ${sales.content || '（已清空）'}` });
  return {
    changes,
    mustKnow: { sales_note: sales, supervisor_note: supervisor, config_summary: config,
      visible: Boolean(sales && sales.content || supervisor && supervisor.content || config), operation_name: operationName },
  };
}

function steps(rows) {
  return (rows || []).map((row, index) => Object.assign({}, row, {
    key: `${index}-${row.name}`, doneText: view.quantity(row.done), totalText: view.quantity(row.total),
    tone: Number(row.total) > 0 && Number(row.done) >= Number(row.total) ? 'green' : (row.active || Number(row.done) > 0 ? 'red' : 'gray'),
  }));
}

function progressRow(row) {
  const info = orderInfo(row.order_info, row);
  const tags = info ? info.flags : configTags(null, row);
  const showLineConfigs = !tags.some(tag => tag.tone === 'config');
  return Object.assign({}, row, {
    order_info: info, flags: tags, steps: steps(row.steps),
    config_summary: info?.config_summary || row.config_summary || configText(row) || null,
    content_items: (row.content_items || []).map(item => Object.assign({}, item, {
      configText: showLineConfigs ? item.config_summary || configText(item) : '',
      tone: ({ grn: 'green', amb: 'amber' })[item.state_cls] || item.state_cls || 'muted',
    })),
  });
}

const STATIONS = [
  { key: 'pick', label: '待拣配', name: '拣配', permissions: ['sales_order.shipment.post', 'sales_order.shipment.view', 'sales_order.shipment.packing.execute', 'sales_order.shipment.packing.view', 'inventory.outbound.execute'] },
  { key: 'water_test', label: '待试水', name: '试水', permissions: ['sales_order.shipment.packing.execute', 'sales_order.shipment.packing.quality', 'sales_order.shipment.packing.view'] },
  { key: 'pack', label: '待打包', name: '打包', permissions: ['sales_order.shipment.packing.execute', 'sales_order.shipment.packing.quality', 'sales_order.shipment.packing.view'] },
  { key: 'dispatch', label: '待发运', name: '装车', permissions: ['sales_order.shipment.dispatch', 'sales_order.shipment.packing.execute', 'sales_order.shipment.packing.view'] },
];
function stations() {
  const can = view.permissions();
  return STATIONS.filter(station => station.permissions.some(code => can(code)));
}
function stationExecute(station) {
  const can = view.permissions();
  if (station === 'pick') return can('sales_order.shipment.post') || can('inventory.outbound.execute') || can('sales_order.shipment.packing.execute');
  if (station === 'dispatch') return can('sales_order.shipment.dispatch') || can('sales_order.shipment.packing.execute');
  return can('sales_order.shipment.packing.execute');
}
function clock(seconds) {
  const value = Math.max(0, Math.floor(Number(seconds) || 0));
  return [Math.floor(value / 3600), Math.floor(value / 60) % 60, value % 60].map(n => String(n).padStart(2, '0')).join(':');
}
function laborSeconds(person) {
  const closed = Number(person.closed_minutes == null ? person.actual_labor_minutes : person.closed_minutes) || 0;
  const start = (person.timing || person.is_timing) && person.started_at ? new Date(person.started_at).getTime() : 0;
  return closed * 60 + (start && Number.isFinite(start) ? Math.max(0, (Date.now() - start) / 1000) : 0);
}

function stationRow(row, station) {
  const info = orderInfo(row.order_info, row);
  const ops = row.active_packing_operations || [];
  const op = ops.find(item => item.my && item.my.timing) || ops.find(item => item.my && item.my.is_participant) || ops[0];
  const labor = station === 'pick' ? row.pick_task : station === 'dispatch' ? row.loading_labor : station === 'pack' ? op : row;
  const my = labor && labor.my || {};
  const names = { pick: '拣配', water_test: '试水', pack: '打包', dispatch: '装车' };
  const contents = station === 'pack' ? (row.ready_lines || []).concat(ops.flatMap(item => item.contents || [])) : row.contents || [];
  const contentText = contents.map(item => `${item.product_name || item.item_name || ''} × ${view.quantity(item.base_qty)} ${item.unit_name || ''}`).join(' + ');
  const directText = (row.direct_lines || []).map(item => `${item.item_name} ${view.quantity(item.base_qty)} ${item.unit_name || ''}`).join('、');
  let title = contentText;
  if (station === 'pick' && row.item_name) title = `${row.item_name} × ${view.quantity(row.base_qty)} ${row.unit_name || ''}`;
  if (station === 'dispatch') title = `包裹 ${(row.ready_packages || []).length} 个 · ${info && info.customer_name || row.customer_name || ''}${directText ? ' · 直发 ' + directText : ''}`;
  const tags = info ? flags(info) : configTags(null, row);
  const lines = station === 'dispatch'
    ? (row.ready_packages || []).flatMap(pkg => pkg.delivery_lines || []).concat(row.direct_lines || [])
    : contents;
  const lineConfigs = tags.some(tag => tag.tone === 'config') ? '' : lineConfigText(lines);
  if (station === 'dispatch') {
    tags.push({ text: info && info.funding_ready ? (info.funding_label || '款已收齐') : '待放行', tone: info && info.funding_ready ? 'green' : 'amber' });
    if (info && info.addressChanged) tags.push({ text: '地址已改', tone: 'soft-red' });
  }
  const waterLines = (row.ready_lines || []).filter(item => item.water_test_passed);
  const waterQty = waterLines.reduce((sum, item) => sum + Number(item.base_qty || 0), 0);
  if (station === 'pack' && waterQty) tags.push({ text: `试水合格 ${view.quantity(waterQty)}/${view.quantity(waterQty)}`, tone: 'green' });
  const routeBlockers = row.route_blockers || [];
  const routeBlockedOnly = routeBlockers.length > 0 && (station === 'pack'
    ? !(row.ready_lines || []).length && !ops.some(item => !['COMPLETED', 'CANCELLED'].includes(item.status))
    : station === 'dispatch' && !(row.ready_packages || []).length && !(row.direct_lines || []).length);
  return Object.assign({}, row, {
    key: station === 'pick' ? row.pick_task_id : station === 'water_test' ? row.id : row.shipment_id,
    config_summary: lineConfigs || info?.config_summary || row.config_summary || configText(row) || null,
    lineConfigs,
    order_info: info, flags: tags, title: title || routeBlockers.map(item => item.item_name).join('、'), station, routeBlockers, routeBlockedOnly, operationName: station === 'dispatch' ? '发货' : names[station],
    labor: labor || {}, my, participants: labor && labor.participants || [],
    buttonText: routeBlockedOnly ? '查看阻塞原因' : !stationExecute(station) ? '查看' : station === 'water_test' && !my.is_participant && row.allowed_actions && !row.allowed_actions.start ? '查看' : my.is_participant || op ? `继续${names[station]}` : `开始${names[station]}`,
  });
}

module.exports = { configTags, configText, lineConfigText, flags, orderInfo, notices, steps, progressRow, stations, stationExecute, stationRow, clock, laborSeconds };
