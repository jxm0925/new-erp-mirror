const production = require('../../../services/production');
const view = require('../../../utils/warehouse-page');
const nav = require('../../../utils/production-nav');
const display = require('../../../utils/production-display');
const { fileUrl, referenceFiles, previewProductImage } = require('../../../components/workshop-reference/files');

const UNIT_TAG = { waiting: 'gray', in_progress: 'amber', rework: 'red', completed: 'blue', pending_receipt: 'amber', stored: 'green', scrapped: 'gray', cancelled: 'gray' };

function buildSpecText(obj) {
  if (!obj) return '';
  if (obj.specification) return obj.specification;
  const parts = [obj.item_spec || obj.component_item_spec, obj.material_grade, obj.cut_spec].filter(Boolean);
  if (parts.length) return parts.join(' · ');
  if (obj.sku_name && obj.sku_name !== obj.product_name && obj.sku_name !== obj.item_name) return obj.sku_name;
  return obj.sku_name || '';
}

Page({
  openReceiptRequests() { wx.navigateTo({ url: '/pages/warehouse/list/index?direction=inbound&kind=mfg_receipt&keyword=' + encodeURIComponent(this.data.wo.work_order_no) }); },
  data: {
    id: 0,
    wo: null,
    woTab: 'ops',
    ops: [],
    kittingOps: [],
    materialSummary: { total: 0, ready: 0, short: 0 },
    units: [],
    showChildren: false,
    showMaterials: false,
    loading: true,
    error: '',
  },
  onLoad(options) { this.setData({ id: Number(options.id || 0) }); this.load(); },
  onShow() {
    if (this.mediaReturning) {
      this.mediaReturning = false;
      return;
    }
    if (this.data.wo) this.load();
  },
  onHide() { if (this.mediaActive) this.mediaReturning = true; },
  mediaActivity(event) { this.mediaActive = event.detail.active; },
  hideProductImage() { this.setData({ 'wo.product_image': '' }); },
  previewProduct() {
    previewProductImage(this.data.wo.product_image, this);
  },
  onPullDownRefresh() { this.load().finally(() => wx.stopPullDownRefresh()); },
  callPhone(event) { const phone = event.currentTarget.dataset.phone; if (phone) wx.makePhoneCall({ phoneNumber: String(phone) }); },
  switchWoTab(event) {
    const tab = event && event.currentTarget && event.currentTarget.dataset && event.currentTarget.dataset.tab;
    if (tab && tab !== this.data.woTab) this.setData({ woTab: tab });
  },
  toggleChildren() { this.setData({ showChildren: !this.data.showChildren }); },
  toggleMaterials() { this.setData({ showMaterials: !this.data.showMaterials }); },
  openTask(event) {
    const { id, lane } = event.currentTarget.dataset;
    nav.openTask(id, lane);
  },
  openWorkOrder(event) {
    nav.openWorkOrder(event.currentTarget.dataset.id);
  },
  load() {
    this.setData({ loading: true, error: '' });
    return production.workOrder(this.data.id).then(response => {
      const wo = response.data || response;
      const planned = Number(wo.planned_qty || 0);
      const runnable = ['released', 'in_progress'].includes(wo.status)
        || (wo.status === 'completed' && (wo.shipment_repairs || []).some(r => r.state === 'repairing'));
      const ops = (wo.operations || []).filter(op => op.execution_context === 'production').map(op => {
        const here = Number(op.here_qty || 0);
        const done = Number(op.completed_qty || 0);
        const isDone = op.status === 'done' || (planned > 0 && done >= planned && !here);
        const canAct = runnable && here > 0 && !isDone;
        // here_qty 包含返工件。只有返工件在场时，直接进入返工线，避免显示正常线主责。
        const lane = (here > 0 && Number(op.rework_qty) === here) || wo.rework_of_work_order_id ? 'rework' : 'normal';
        const owner = lane === 'rework' ? op.rework_owner_name : op.owner_name;
        const statusTheme = isDone ? 'green' : (canAct ? 'amber' : 'gray');
        const actionText = canAct ? (owner ? '去报工' : '去接单') : '查看';
        return Object.assign({}, op, {
          lane, owner,
          statusText: canAct && op.work_status === 'ready' ? (owner ? '已接单' : '待接单') : op.work_status_label,
          doneText: view.quantity(done),
          percent: planned > 0 ? Math.min(100, Math.round(done / planned * 100)) : 0,
          statusTheme,
          actionText,
          actionPrimary: canAct,
        });
      });

      let matTotal = 0;
      let matShort = 0;
      const kittingOps = (wo.kitting || []).filter(k => (k.materials || []).length > 0).map(k => Object.assign({}, k, {
        materials: (k.materials || []).map((m, idx) => {
          matTotal++;
          const req = Number(m.required_qty || 0);
          const iss = Number(m.issued_qty || 0);
          const shortQty = Math.max(Number(m.shortage_qty || 0), Math.max(0, req - iss));
          const isShort = shortQty > 0.00001;
          if (isShort) matShort++;
          return Object.assign({}, m, {
            rowKey: m.id || `${m.component_item_code || 'm'}-${idx}`,
            specText: buildSpecText(m),
            unitQtyText: view.quantity(m.unit_qty),
            requiredText: view.quantity(req),
            issuedText: view.quantity(iss),
            availableText: view.quantity(m.available_qty),
            shortageText: view.quantity(m.shortage_qty),
            isShort,
            shortDisplayText: view.quantity(shortQty),
          });
        }),
      }));
      const materialSummary = { total: matTotal, ready: matTotal - matShort, short: matShort };

      const units = (wo.units || []).map(u => Object.assign({}, u, {
        short: u.serial_no ? String(u.serial_no).slice(-4) : String(u.unit_no),
        tag: UNIT_TAG[u.status] || 'gray',
        text: u.status_label + (u.current_operation_name && ['in_progress', 'rework'].includes(u.status) ? ' · ' + u.current_operation_name : ''),
      }));
      const inProgressCount = units.length
        ? units.filter(u => ['waiting', 'in_progress', 'rework'].includes(u.status)).length
        : Math.max(0, planned - Number(wo.stored_qty || 0));

      const parentWo = wo.parent_work_order ? Object.assign({}, wo.parent_work_order, {
        specText: buildSpecText(wo.parent_work_order),
        plannedText: view.quantity(wo.parent_work_order.planned_qty),
        storedText: view.quantity(wo.parent_work_order.stored_qty),
      }) : null;
      const childWos = (wo.child_work_orders || []).map(c => Object.assign({}, c, {
        specText: buildSpecText(c),
        plannedText: view.quantity(c.planned_qty),
        storedText: view.quantity(c.stored_qty),
      }));
      const childSummaryNames = childWos
        .map(c => c.item_name || c.product_name)
        .filter(Boolean)
        .filter((v, i, a) => a.indexOf(v) === i)
        .join('、');
      const costFields = view.permissions()('inventory.amount.view') ? [
        ['工单已归集材料成本', wo.actual_material_cost_amount],
        ['每台已归集材料成本', wo.actual_material_cost_per_unit],
        ['每台材料暂估成本', wo.actual_material_cost_amount == null ? wo.estimated_material_cost_per_unit : null],
      ].map(([label, value]) => ({ label, value: view.money(value) })).filter(field => field.value) : [];

      const oi = wo.order_info || {};
      const salesOrderNo = oi.sales_order_no || wo.sales_order_no || (parentWo && parentWo.sales_order_no) || '';
      const salespersonName = oi.salesperson_name || wo.salesperson_name || '';
      const customerName = oi.customer_name || wo.customer_name || (parentWo && parentWo.customer_name) || '';
      const docsCount = referenceFiles(wo.workshop_reference).length;
      const hasReference = docsCount > 0 || Boolean(wo.workshop_reference?.notes?.length);

      this.setData({
        wo: Object.assign(display.orderCard(wo, wo.order_info, buildSpecText(wo)), {
          salesOrderNo,
          stockOnly: wo.source_type === 'stock' && !salesOrderNo,
          actual_material_records: (wo.actual_material_records || []).map(row => Object.assign({}, row, {
            qtyText: view.quantity(row.qty), timeText: view.dateTime(row.created_at).slice(0, 16),
          })),
          customerSales: [customerName, salespersonName].filter(Boolean).join(' · '),
          inProgressCount: view.quantity(inProgressCount),
          hasReference,
          docsCount,
          storedText: view.quantity(wo.stored_qty),
          product_image: fileUrl(wo.product_image),
          parent_work_order: parentWo,
          child_work_orders: childWos,
          childSummaryNames,
          costFields,
        }),
        ops,
        kittingOps,
        materialSummary,
        units,
        loading: false,
      });
    }).catch(error => this.setData({ loading: false, error: view.errorText(error) }));
  },
});
