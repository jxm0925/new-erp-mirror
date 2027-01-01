const view = require('./warehouse-page');

// 页签键只标识当前选择。按备货原因细分时，列表带筛选条件，详情仍按备货工单 ID 查询。
const progressScopes = [
  { key: 'sales', label: '销售订单', apiScope: 'sales' },
  { key: 'stock', label: '备货生产', apiScope: 'stock' },
];

function progressFilters(key) {
  const { apiScope, stockReason } = progressScopes.find(item => item.key === key) || progressScopes[0];
  return stockReason ? { scope: apiScope, stock_reason: stockReason } : { scope: apiScope };
}

function progressDetailUrl(id, key) {
  return '/pages/production/order-progress/index?id=' + Number(id) + '&scope=' + progressFilters(key).scope;
}

function stockBadge(row) {
  return row.stock_reason_code === 'sample' ? { text: '样品', tone: 'soft-red' } : { text: '备货', tone: 'gray' };
}

function isSkuText(value, wo) {
  const normalize = text => String(text || '').replace(/\s+/g, '').toLowerCase();
  const key = normalize(value);
  return key && [wo?.sku_name, wo?.specification, wo?.specText].some(text => normalize(text) === key);
}

function configTags(info, workOrder) {
  // 选配项已包含电压和原水泵的真实选值，不能再追加兼容列的简写。
  const items = [info?.bom_option_items, workOrder?.bom_option_items].find(list => Array.isArray(list) && list.length);
  const codes = new Set();
  const tags = [];
  (items || [{ text: info?.electric || workOrder?.electric }, { text: info?.pump_label || workOrder?.pump_label }]).forEach(item => {
    const text = String(item?.text || '').trim();
    // 有明确编码的合同选配即使取值恰好等于规格名也应显示，只有旧版无编码摘要可能是 SKU 回填。
    if (!text || (!item.code && (isSkuText(text, workOrder) || isSkuText(item.value, workOrder)))
      || (item.code && codes.has(item.code)) || tags.some(tag => tag.text === text)) return;
    if (item.code) codes.add(item.code);
    tags.push({ text, tone: 'config' });
  });
  return tags;
}

// 待审变更尚未生效，沿用 OrderBrief 按工单或包裹筛过的文案，不混入已生效的 changed。
function pendingChange(info) {
  const change = info?.pending_change;
  if (!change) return null;
  const submission = [change.submitted_by, change.submitted_at].filter(Boolean).join(' · ');
  const items = Array.isArray(change.summary_items) ? change.summary_items.filter(Boolean) : [];
  return {
    headline: change.headline,
    candidate_no: change.candidate_no,
    submissionText: submission ? `${submission} 提交` : '',
    summary_items: items,
    itemsText: items.join('、'),
    tip: change.tip,
  };
}

function changeText(change, compact = false) {
  const value = raw => {
    const text = raw == null || raw === '' ? '（空）' : String(raw);
    if (!compact) return text;
    const chars = Array.from(text.replace(/\s+/g, ' '));
    return chars.length > 18 ? chars.slice(0, 18).join('') + '…' : chars.join('');
  };
  return change.label ? `${change.label}：${value(change.before)} → ${value(change.after)}` : value(change.text);
}

function orderChanges(info) {
  const changes = [];
  const seen = new Set();
  (info?.changed || []).forEach((raw, index) => {
    if (!raw) return;
    const change = typeof raw === 'string' ? { text: raw } : raw;
    const text = changeText(change);
    // 同一单据里的重复提示只显示一次。不同次生效即使改回相同值也要保留时间顺序。
    const identity = `${change.change_id || change.change_no || change.applied_at || ''}:${text}`;
    if (seen.has(identity)) return;
    seen.add(identity);
    changes.push({
      ...change,
      key: change.key || `order-${index}`,
      text,
      metaText: change.applied_at ? view.dateTime(change.applied_at).slice(5, 16) : '',
    });
  });
  return changes;
}

function appliedChangeLine(info) {
  const changes = orderChanges(info);
  const count = changes.length;
  if (!count) return null;
  const preview = changes.slice(0, 2).map(change => changeText(change, true)).join('；');
  return { count, headline: '订单已修改', itemsText: count > 2 ? `${preview} 等 ${count} 项` : preview };
}

function urgentText(info, workOrder) {
  const infoUrgent = [1, 2].includes(Number(info?.priority));
  const workOrderUrgent = [1, 2].includes(Number(workOrder?.priority));
  if (!info?.is_urgent && !workOrder?.is_urgent && !infoUrgent && !workOrderUrgent) return '';
  if (infoUrgent && info.priority_label) return info.priority_label;
  if (workOrderUrgent && workOrder.priority_label) return workOrder.priority_label;
  return Number(info?.priority ?? workOrder?.priority) === 1 ? '特急' : '加急';
}

// OrderBrief 的历史 config_summary 会回填 SKU 名。两页只按实际选配构造标签和订单配置。
function orderCard(wo, info, specText) {
  const card = Object.assign({}, wo, { specText });
  const tags = configTags(info, card);
  const due = info?.is_delay && info.delay_date || info?.required_delivery_date || wo.required_date || wo.planned_finish_date;
  const summary = tags.map(tag => tag.text).join(' · ');
  const custom = String(wo.custom_description || '').trim();
  const changes = orderChanges(info);
  const changed = changes.some(change => ['bom_options_text', 'configuration_snapshot', 'electric', 'need_pump'].includes(change.field));
  return Object.assign(card, {
    productText: wo.product_name || wo.item_name,
    plannedText: view.quantity(wo.planned_qty),
    dueText: String(due || '').slice(5, 10),
    urgentText: urgentText(info, wo),
    stockBadge: wo.source_type === 'stock' ? stockBadge(wo) : null,
    custom: Boolean(wo.is_custom || info?.is_customized || info?.is_special_customized),
    configTags: tags,
    pendingChange: pendingChange(info),
    changes,
    // 原开单要求仍保留在图纸资料中，销售撤销选配后不能再当作当前配置。
    customText: isSkuText(custom, card) || custom === summary || (changed && custom === wo.special_requirement) ? '' : custom,
    order_info: info ? Object.assign({}, orderInfo(info, wo), { config_summary: summary, changed: changes }) : null,
  });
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
  const priorityText = urgentText(info, workOrder);
  if (priorityText) result.push({ text: priorityText, tone: 'red' });
  if (info.is_delay) result.push({ text: `延期${info.delay_short ? '至 ' + info.delay_short : ''}`, tone: 'amber' });
  if (info.is_special_customized || workOrder.is_special_customized) result.push({ text: '特殊定制', tone: 'purple' });
  else if (info.is_customized || workOrder.is_customized || workOrder.is_custom) result.push({ text: '定制', tone: 'purple' });
  result.push(...configTags(info, workOrder));
  if (workOrder.source_type === 'stock') result.push(stockBadge(workOrder));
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
    addressChanged: (info.changed || []).some(change => ['address', 'full_address'].includes(change?.field || change)),
    dueTone: info.is_overdue || info.is_urgent ? 'red' : (info.is_delay ? 'amber' : 'muted'),
    dueText: [info.is_delay && info.delay_date ? info.delay_date : info.required_delivery_date, info.due_left_text, info.is_delay ? '已延期' : ''].filter(Boolean).join(' · '),
  });
}

function notices(info, notes = {}, operationName = '', config = configText(info) || info?.config_summary || notes.config_summary || '') {
  const sales = notes.sales_note || null;
  const supervisor = notes.supervisor_note || null;
  const changes = orderChanges(info);
  if (sales && sales.is_modified) {
    const text = `${operationName}备注：${sales.previous_content || '（空）'} → ${sales.content || '（已清空）'}`;
    if (!changes.some(change => change.text === text)) changes.push({ key: 'sales-operation-note', text });
  }
  return {
    changes,
    mustKnow: { sales_note: sales, supervisor_note: supervisor, config_summary: config,
      visible: Boolean(sales && sales.content || supervisor && supervisor.content || config), operation_name: operationName },
  };
}

function steps(rows) {
  return (rows || []).map((row, index) => Object.assign({}, row, {
    key: `${index}-${row.name}`, doneText: view.quantity(row.done), totalText: view.quantity(row.total),
    tone: Number(row.total) > 0 && Number(row.done) >= Number(row.total) ? 'done' : (row.active || Number(row.done) > 0 ? 'red' : 'gray'),
  }));
}

function dueShort(info) {
  return (info?.is_delay && info.delay_short) || info?.due_short;
}

// 款项限制的是最终发运。前序工位展示相同原因，不参与接单、开工或质检的权限判定。
function shipmentFunding(info, station) {
  if (info?.funding_ready === false) {
    const credit = info.credit_shipment_enabled;
    return {
      blocked: true,
      label: credit ? '未达发货门槛' : '未收款阻断',
      message: info.shipment_block_message || (credit ? '订单实收未达到约定发货门槛，暂不能发货。' : '待财务确认收齐全款后可发运。'),
    };
  }
  if (station === 'dispatch' && info?.funding_ready === true) {
    return { blocked: false, label: info.funding_label || (info.credit_shipment_enabled ? '账期可发货' : '已放行') };
  }
  return null;
}

// 汇总原因只是首条告警的兼容字段。多工单时保留每一条原文，不能把子工单的原因算到主工单上。
function progressBlocks(row) {
  const alerts = row.block_alerts?.length ? row.block_alerts : (row.block_reason ? [{
    work_order_id: row.work_order_id || row.id, type: row.block_type, title: row.block_title, reason: row.block_reason,
  }] : []);
  return alerts.map(alert => {
    const type = alert.type || row.block_type || 'blocked';
    return {
      ...alert, type,
      title: alert.title || (type === 'paused' ? '工单已暂停' : '资料不全，工单停在计划'),
      sourceText: alert.is_sub ? ['子工单', alert.name, alert.work_order_no].filter(Boolean).join(' ')
        : (alerts.length > 1 || (row.work_order_id && row.work_order_id !== alert.work_order_id) ? alert.work_order_no : ''),
    };
  });
}

// 总装与发货的进度卡共用同一份展示数据，整单分页只取设备汇总，不逐单拉取详情。
function progressRow(row, scope) {
  const info = orderInfo(row.order_info, row);
  const tags = info ? info.flags : configTags(null, row);
  const badges = tags.filter(tag => tag.tone !== 'config');
  if (scope === 'stock') badges.push(stockBadge(row));
  const showLineConfigs = !tags.some(tag => tag.tone === 'config');
  const progressSteps = steps(row.steps);
  // 待确认量还没有工单，单独提示，不混入已下达设备的四段统计。
  const unitParts = !progressSteps.length && row.unit_text ? row.unit_text.split(' · ') : [];
  const unconfirmedText = row.unconfirmed_text ? unitParts.pop() || row.unconfirmed_text : '';
  const contentItems = (row.content_items || []).map((item, index) => Object.assign({}, item, {
    key: index,
    configText: showLineConfigs ? item.config_summary || configText(item) : '',
    tone: ({ grn: 'done', amb: item.block_type === 'paused' ? 'amber' : 'red' })[item.state_cls] || item.state_cls || 'muted',
    block_alerts: progressBlocks(item),
  }));
  const blockAlerts = progressBlocks(row);
  const hasBlocked = row.has_blocked || row.block_type === 'blocked' || blockAlerts.some(alert => alert.type === 'blocked')
    || contentItems.some(item => item.block_type === 'blocked' || item.block_alerts.some(alert => alert.type === 'blocked'));
  return Object.assign({}, row, {
    order_info: info, flags: tags, steps: progressSteps, funding: shipmentFunding(info),
    badges, isStock: scope === 'stock',
    configTags: tags.filter(tag => tag.tone === 'config'),
    dueLabel: [dueShort(info), info?.due_left_text].filter(Boolean).join(' · '),
    unitParts, unconfirmedText,
    salesLine: [info?.salesperson_name && '销售 ' + info.salesperson_name, info?.address].filter(Boolean).join(' · '),
    pendingChange: pendingChange(info),
    appliedChange: appliedChangeLine(info),
    config_summary: info?.config_summary || row.config_summary || configText(row) || null,
    content_items: contentItems,
    block_alerts: blockAlerts,
    has_blocked: hasBlocked,
  });
}

// 旧入口只处理路由与权限。展示、数量和筛选键一律优先用服务器按当前账号汇总的工位。
function stationAccess(station) {
  const can = view.permissions();
  if (station === 'pick') return stationExecute(station) || can('sales_order.shipment.view') || can('sales_order.shipment.packing.view');
  if (station === 'dispatch') return stationExecute(station) || can('sales_order.shipment.packing.view');
  return (station === 'pack' || station === 'water_test') && (stationExecute(station) || can('sales_order.shipment.packing.quality')
    || can('sales_order.shipment.packing.view') || (station === 'pack' && can('sales_order.shipment.post')));
}
function stationFor(row) {
  if (row.station) return row.station;
  const caps = row.capabilities;
  if (caps) return caps.is_dispatch_step ? 'dispatch' : caps.requires_packaging ? 'pack' : 'water_test';
  return row.shipment_operation_type === 'loading' ? 'dispatch' : row.shipment_operation_type === 'packing' ? 'pack' : 'water_test';
}
function supportsInspectComplete(row) {
  return row.capabilities ? Boolean(row.capabilities.supports_inspect_complete) : row.shipment_operation_type === 'water_test';
}
function stationName(station) {
  if (station === 'pick') return '拣配';
  if (station === 'dispatch') return '发运';
  if (station === 'quality') return '待质检';
  return station === 'pack' ? '包装' : '发货作业';
}
function qualityOnly() {
  return view.permissions()('sales_order.shipment.packing.quality') && !stationAccess('pick') && !stationAccess('dispatch');
}
function qualityTab(count) {
  return { key: 'quality', station: 'quality', label: '待质检', count };
}
function operationTitle(stage, operation) {
  const name = String(operation || '').trim();
  const group = String(stage || '').trim();
  const normalize = text => text.replace(/(阶段|工序)$/, '').replace(/^水测$/, '试水').replace(/^包装$/, '打包');
  const prefix = normalize(group);
  if (!name) return group;
  if (!prefix || prefix === '发货' || normalize(name).includes(prefix) || (prefix === '发运' && name === '发货')) return name;
  return group + ' · ' + name;
}
// 同名工序才需要阶段前缀。保留原始 label，避免反复切换时将前缀叠加到已有文案。
function stationLabels(rows) {
  const seen = new Set();
  const duplicates = new Set();
  rows.forEach(row => {
    if (seen.has(row.label)) duplicates.add(row.label);
    seen.add(row.label);
  });
  return rows.map(row => ({
    ...row, tabLabel: duplicates.has(row.label) && row.stage_name && row.stage_name !== row.label
      ? row.stage_name + ' · ' + row.label : row.label,
  }));
}
function stations(body = {}) {
  const counts = body.station_counts || {};
  const dynamic = Array.isArray(body.stations);
  const rows = dynamic ? body.stations.slice() : [];
  // 后端没有待办时不返回工序入口。保留可进入的拣配、发运和配置阻塞入口，以及旧接口的兼容导航。
  const entries = dynamic ? ['pick', 'dispatch'] : ['pick', 'water_test', 'pack', 'dispatch'];
  for (const station of entries) {
    if (!stationAccess(station) || rows.some(row => row.station === station)) continue;
    rows.push({ station, key: station, name: stationName(station), count: counts[station] || 0 });
  }
  return rows.filter(row => stationAccess(row.station)).map(row => ({
    ...row, key: row.key.replace(/:/g, '-'), label: row.label || row.name || row.stage_name || stationName(row.station),
  }));
}
function stationFilters(row) {
  const result = {};
  if (row?.station) result.station = row.station;
  if (row?.stage_id) result.stage_id = Number(row.stage_id);
  if (row?.operation_id) result.operation_id = Number(row.operation_id);
  if (row?.capability) result.capability = row.capability;
  return result;
}
function stationUrl(row) {
  if (row.station === 'quality') return '/pages/production/shipment-packing/index?tab=quality';
  const filters = stationFilters(row);
  // 列表历史 operation_id 指作业记录，筛选入口使用独立的工序主档参数，避免把工序 ID 当作作业 ID。
  const query = Object.keys(filters).map(key => (key === 'operation_id' ? 'production_operation_id' : key) + '=' + encodeURIComponent(filters[key]));
  return '/pages/production/shipment-packing/index?' + query.join('&');
}
function nextStep(step) {
  if (!step) return null;
  const label = step.label || step.operation_name || step.stage_name || step.button_text;
  if (!label) return null;
  const preview = Boolean(step.preview);
  const title = operationTitle(step.stage_name, label);
  return { ...step, label, preview, button_text: step.button_text || '下一步：' + label,
    text: (preview ? '预计下一步 · ' : '下一步 → ') + title, flowText: (preview ? '预计 ' : '') + title,
    reachable: !preview && Boolean(Number(step.id)) && stationAccess(step.station) };
}
function detailUrl(station, id, operationId) {
  if (station === 'quality') return '/pages/production/shipment-station/index?operation_id=' + Number(operationId) + '&from=quality';
  return '/pages/production/shipment-station/index?station=' + station + '&id=' + Number(id)
    + (operationId ? '&operation_id=' + Number(operationId) : '');
}
function stationExecute(station) {
  const can = view.permissions();
  if (station === 'pick') return can('sales_order.shipment.post') || can('inventory.outbound.execute') || can('sales_order.shipment.packing.execute');
  if (station === 'dispatch') return can('sales_order.shipment.dispatch') || can('sales_order.shipment.packing.execute');
  return can('sales_order.shipment.packing.execute');
}
function formatMinutes(minutes, options = {}) {
  const { unitMin = '分', unitHour = '时', unitSec = '秒' } = options;
  const value = Number(minutes);
  if (!(value > 0) || !Number.isFinite(value)) return `0${unitMin}`;
  const totalSec = Math.max(1, Math.round(value * 60));
  if (totalSec < 60) return `${totalSec}${unitSec}`;
  const totalMin = Math.round(totalSec / 60);
  return totalMin >= 60
    ? `${Math.floor(totalMin / 60)}${unitHour}${totalMin % 60}${unitMin}`
    : `${totalMin}${unitMin}`;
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

function stationRow(row, station, selected) {
  const info = orderInfo(row.order_info, row);
  const ops = row.active_packing_operations || [];
  const op = station === 'pack' && selected?.id ? selected
    : ops.find(item => item.my && item.my.timing) || ops.find(item => item.my && item.my.is_participant) || ops[0];
  const labor = station === 'pick' ? row.pick_task : station === 'dispatch' ? row.loading_labor : station === 'pack' ? op : row;
  const my = labor && labor.my || {};
  const source = selected || op || row.dispatch_operations?.[0] || row.loading_labor?.operations?.[0] || row.ready_lines?.[0]?.schemes?.[0]?.operations?.[0] || row;
  const operationName = source.operation_name || source.stage_name || stationName(station);
  const stageName = source.stage_name || '';
  const next = nextStep(source.next_step === undefined ? row.next_step : source.next_step);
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
  const funding = shipmentFunding(info, station);
  if (station === 'dispatch' && info?.addressChanged) tags.push({ text: '地址已改', tone: 'soft-red' });
  const prepared = (row.ready_lines || []).filter(item => item.pre_packing_completed ?? item.water_test_passed);
  if (station === 'pack' && prepared.length) tags.push({ text: '前序完成 ' + prepared.length + ' 项', tone: 'green' });
  const routeBlockers = row.route_blockers || [];
  const routeBlockedOnly = routeBlockers.length > 0 && (station === 'pack'
    ? !(row.ready_lines || []).length && !ops.some(item => !['COMPLETED', 'CANCELLED'].includes(item.status))
    : station === 'dispatch' && !(row.ready_packages || []).length && !(row.direct_lines || []).length);
  return Object.assign({}, row, {
    key: station === 'pick' ? row.pick_task_id : station === 'water_test' ? row.id : row.shipment_id,
    funding, operationTitle: operationTitle(stageName, operationName),
    pendingChange: pendingChange(info),
    config_summary: lineConfigs || info?.config_summary || row.config_summary || configText(row) || null,
    lineConfigs,
    order_info: info, flags: tags, title: title || routeBlockers.map(item => item.item_name).join('、'), station, routeBlockers, routeBlockedOnly, operationName, stageName, next,
    labor: labor || {}, my, participants: labor && labor.participants || [],
    buttonText: routeBlockedOnly ? '查看阻塞原因' : !stationExecute(station) ? '查看'
      : !my.is_participant && source.allowed_actions && !source.allowed_actions.start && !source.allowed_actions.claim ? '查看'
      : my.is_participant ? `继续${operationName}` : `开始${operationName}`,
  });
}

module.exports = { orderCard, configTags, configText, lineConfigText, flags, orderInfo, pendingChange, appliedChangeLine, notices, steps, dueShort, progressBlocks, progressRow, stations, stationAccess, stationExecute, stationFor, stationName, stationFilters, stationUrl,
  progressScopes, progressFilters, progressDetailUrl, stockBadge,
  shipmentFunding, qualityOnly, qualityTab, stationLabels, operationTitle,
  supportsInspectComplete, nextStep, detailUrl, stationRow, formatMinutes, clock, laborSeconds };
