const production = require('../../../services/production');
const view = require('../../../utils/warehouse-page');
const nav = require('../../../utils/production-nav');
const display = require('../../../utils/production-display');

function stateTone(cls) {
  return ({ grn: 'done', amb: 'amber' })[cls] || cls || 'muted';
}
function groupSteps(stages, rows, stock = false) {
  const groups = new Map((stages || []).map(stage => [stage.stage_key, {
    key: stage.stage_key, label: stage.stage_label || stage.stage_name, steps: [],
  }]));
  for (const row of rows || []) {
    const key = row.stage_key || 'legacy';
    if (!groups.has(key)) groups.set(key, { key, label: row.stage_name || '', steps: [] });
    groups.get(key).steps.push(row);
  }
  return Array.from(groups.values()).filter(group => group.steps.length).map(group => ({
    ...group, steps: stock ? group.steps : display.steps(group.steps),
    activeText: group.steps.filter(step => step.active && step.status_label).map(step => step.status_label).join('、'),
  }));
}
function shipmentCard(shipment, orderInfo) {
  return Object.assign({}, shipment, {
    funding: display.shipmentFunding(typeof shipment.order_info?.funding_ready === 'boolean' ? shipment.order_info : orderInfo),
    statusTone: shipment.status_tone || 'gray',
    stages: groupSteps(shipment.stages, shipment.shipment_steps?.length ? shipment.shipment_steps : shipment.steps),
    boundaries: shipment.shipment_steps?.length ? display.steps((shipment.steps || []).filter(step => !step.stage_key)) : [],
    items: (shipment.items || []).map(item => Object.assign({}, item, { stateTone: stateTone(item.state_cls) })),
  });
}
function workOrders(lines) {
  const rows = [];
  const visit = list => (list || []).forEach(wo => { rows.push(wo); visit(wo.children); });
  (lines || []).forEach(line => visit(line.work_orders));
  return rows;
}
function unitLink(unit, orders, fallbackId, canOpenWorkOrder) {
  const wo = orders.find(row => (row.units || []).some(u => u.serial_no === unit.serial_no));
  const source = wo && wo.units.find(u => u.serial_no === unit.serial_no);
  const op = source && (wo.operations || []).find(o => o.can_open === true && o.name === source.operation_name);
  return Object.assign({}, unit, {
    workOrderId: wo ? wo.id : fallbackId,
    operationId: op ? op.id : 0,
    canOpenWorkOrder: canOpenWorkOrder && Boolean(wo ? wo.can_open_work_order === true : fallbackId),
    lane: op ? op.lane : 'normal',
    where_text: unit.where_text || (source ? [source.operation_name, source.worker_names || source.status_label].filter(Boolean).join(' · ') : ''),
  });
}
Page({
  data: { id: 0, scope: 'sales', detail: null, loading: true, error: '', stickyVisible: false },
  onLoad(options) { this.setData({ id: Number(options.id), scope: options.scope === 'stock' ? 'stock' : 'sales' }); this.load(); },
  onShow() { if (this.data.detail) this.load(); },
  onUnload() { this.sequence = (this.sequence || 0) + 1; },
  onPullDownRefresh() { this.load().finally(() => wx.stopPullDownRefresh()); },
  onPageScroll(event) {
    this.scrollTop = event.scrollTop;
    const visible = this.data.scope === 'sales' && event.scrollTop > (this.orderCardBottom || 180);
    if (visible !== this.data.stickyVisible) this.setData({ stickyVisible: visible });
  },
  load() {
    const sequence = this.sequence = (this.sequence || 0) + 1;
    this.setData({ loading: true, error: '' });
    return production.orderProgressDetail(this.data.id, this.data.scope).then(response => {
      if (sequence !== this.sequence) return;
      const detail = response.data || response;
      const orders = workOrders(detail.lines);
      const stockBadge = this.data.scope === 'stock' ? display.stockBadge(detail) : null;
      // 主单的打样原因不改变下挂半成品的真实来源。
      const allLines = stockBadge ? orders.map(wo => ({
        id: wo.id, name: wo.name, qty_text: wo.planned_text, state_label: wo.status_label,
        sourceBadge: wo.source_type === 'stock' ? display.stockBadge(wo) : { text: '子工单', tone: 'gray' },
        state_cls: ({ blocked: 'red', paused: 'amb' })[wo.block_type],
        block_type: wo.block_type, block_title: wo.block_title, block_reason: wo.block_reason, block_alerts: wo.block_alerts,
        spec: wo.config_summary || display.configText(wo),
        work_order_id: wo.id, work_order_no: wo.work_order_no, can_open_work_order: wo.can_open_work_order,
        steps: (wo.operations || []).filter(op => op.lane === 'normal'), units: wo.units || [], operation_progress: wo.operation_progress,
      })) : detail.all_lines || [];
      const lines = allLines.map(line => Object.assign({}, line, {
        canOpenWorkOrder: detail.can_open_work_order === true && line.can_open_work_order === true
          && !orders.some(wo => wo.id === line.work_order_id && wo.can_open_work_order !== true),
        fulfillmentParts: line.fulfillment_parts || [],
        src_label: line.sourceBadge?.text || line.src_label,
        sourceTone: line.sourceBadge?.tone || (line.unconfirmed_qty > 0 ? 'amber'
          : ({ '自产': 'soft-red', '现货': 'gray', '外购': 'amber', '服务': 'gray' })[line.src_label] || 'gray'),
        stateTone: stateTone(line.state_cls),
        block_alerts: display.progressBlocks(line).map(alert => ({
          ...alert,
          reasonText: alert.reason && !/[。！？.!?;；]\s*$/.test(alert.reason) ? alert.reason.trimEnd() + '。' : alert.reason,
        })),
        stages: groupSteps(detail.stages, line.steps, this.data.scope === 'stock'),
        units: (line.units || []).map(unit => unitLink(unit, orders, line.work_order_id, detail.can_open_work_order === true && line.can_open_work_order === true)),
      }));
      const info = display.orderInfo(detail.order_info, detail);
      this.setData({ detail: Object.assign({}, detail, {
        stockBadge,
        order_info: info,
        pendingChange: display.pendingChange(info),
        changes: display.notices(info).changes,
        all_lines: lines,
        funding: display.shipmentFunding(info),
        shipments: (detail.shipments || []).map(shipment => shipmentCard(shipment, info)),
      }), loading: false }, () => {
        if (this.data.scope === 'sales') wx.createSelectorQuery().in(this).select('#order-card').boundingClientRect(rect => {
          if (rect && sequence === this.sequence) this.orderCardBottom = rect.bottom + (this.scrollTop || 0);
        }).exec();
      });
      wx.setNavigationBarTitle({ title: (stockBadge?.text || '订单') + ' ' + detail.order_no });
    }).catch(error => { if (sequence === this.sequence) this.setData({ loading: false, error: view.errorText(error) }); });
  },
  callPhone(event) { const phone = event.currentTarget.dataset.phone; if (phone) wx.makePhoneCall({ phoneNumber: String(phone) }); },
  openUnit(event) {
    const d = event.currentTarget.dataset;
    if (Number(d.operation)) nav.openTask(d.operation, d.lane || 'normal');
    else if (this.data.detail && this.data.detail.can_open_work_order === true && d.canOpenWorkOrder === true) nav.openWorkOrder(d.wo);
  },
  openWorkOrder(event) {
    const id = Number(event.currentTarget.dataset.id);
    const detail = this.data.detail;
    if (!detail || detail.can_open_work_order !== true || !(detail.all_lines || []).some(line => line.work_order_id === id && line.canOpenWorkOrder)) return;
    nav.openWorkOrder(id);
  },
});
