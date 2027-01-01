const packing = require('../../../services/packing');
const view = require('../../../utils/warehouse-page');
const { fileUrl, prepareFiles, openReferenceFile, previewProductImage } = require('../../../components/workshop-reference/files');
const { productLine } = require('./product');
const display = require('../../../utils/production-display');
const { parseSerial } = require('../task/task-format');
const shipmentLabels = require('../../../utils/warehouse-document').labels;
const statusLabels = { READY: '待作业', WAITING: '等待前序', IN_PROGRESS: '作业中', WAIT_QUALITY: '待质检', COMPLETED: '已完成', CANCELLED: '已取消' };
const statusTags = { READY: 'gray', WAITING: 'gray', IN_PROGRESS: 'red', WAIT_QUALITY: 'amber', COMPLETED: 'green', CANCELLED: 'gray' };
const outboundLabels = { pending: '待库管审核', approved: '审核通过', rejected: '已驳回', posted: '已出库', withdrawn: '已撤回' };
const outboundTags = { pending: 'amber', approved: 'green', rejected: 'red', posted: 'green', withdrawn: 'gray' };
const pad = n => (n < 10 ? '0' : '') + n;
function stagingValue(detail, row) {
  return row ? { warehouse_id: row.warehouse_id || detail.warehouse_id, warehouse_name: row.warehouse_name || detail.warehouse_name,
    location_id: row.id, location_code: row.location_code, label: row.label } : {};
}
function pickSerialAllowed(detail, code) {
  if ((detail.serial_nos || []).length) return detail.serial_nos.includes(code);
  return (detail.candidate_serials || []).some(serial => serial.serial_no === code
    && Number(serial.warehouse_id) === Number(detail.warehouse_id));
}
function hm(iso) {
  if (!iso) return '';
  const d = new Date(iso);
  return isNaN(d.getTime()) ? '' : `${pad(d.getMonth() + 1)}-${pad(d.getDate())} ${pad(d.getHours())}:${pad(d.getMinutes())}`;
}
function buildSpecText(obj) {
  if (!obj) return '';
  if (obj.specification) return obj.specification;
  const parts = [obj.item_spec || obj.component_item_spec || obj.spec, obj.material_grade].filter(Boolean);
  if (parts.length) return parts.join(' · ');
  if (obj.sku_name && obj.sku_name !== obj.product_name && obj.sku_name !== obj.item_name) return obj.sku_name;
  return obj.sku_name || '';
}
function describeOutbound(application) {
  if (!application) return null;
  const { status, delivery_mode } = application;
  const deliveryLabel = ({ dispatch: '物流发货', pickup: '客户自提' })[delivery_mode] || '';
  const statusLabel = status === 'posted' && deliveryLabel
    ? (delivery_mode === 'pickup' ? '已提货' : '已发货')
    : (outboundLabels[status] || '出库申请');
  return Object.assign({}, application, {
    statusLabel, deliveryLabel, statusTag: outboundTags[status] || 'gray',
    packageText: (application.package_nos || []).join('、'),
  });
}
function deliveryPackage(row) {
  return Object.assign({}, row, {
    delivery_lines: (row.delivery_lines || []).map(line => productLine(line)),
  });
}
function deliveryKey(row) {
  // 仅展示的主图、规格、选配和格式化字段可能随刷新改变，不能使已扫码的同一交付明细失效。
  const lines = row.delivery_lines?.map(({
    sales_order_line_id, bom_option_items, bom_options_text, config_summary,
    product_image, product_name, product_id, sku_name, imageUrl, productText, specText, configTags, unitText, ...line
  }) => line);
  return JSON.stringify([row.package_no, row.item_code, row.batch_no, row.base_qty, row.serial_nos, lines]);
}

function productSummary(lines, image, summary) {
  const first = lines[0];
  const single = first && lines.every(line => line.product_id === first.product_id
    && line.productText === first.productText && line.specText === first.specText && line.unitText === first.unitText
    && JSON.stringify(line.configTags) === JSON.stringify(first.configTags));
  const totals = new Map();
  for (const line of lines) totals.set(line.unitText, (totals.get(line.unitText) || 0) + Number(line.base_qty));
  const quantity = lines.length === 1 ? first.qtyText + ' ' + first.unitText
    : Array.from(totals, ([unit, qty]) => view.quantity(qty.toFixed(8)) + ' ' + unit).join('、');
  return {
    single: Boolean(single), title: single ? first.productText : summary,
    quantity, specText: single ? first.specText : '', configTags: single ? first.configTags : [],
    imageUrl: single ? fileUrl(image) || first.imageUrl : '',
  };
}

function stationBadges(detail, operation, lines) {
  const report = operation.actual_material_report;
  detail.hasMaterials = Boolean(detail.station === 'pack' || report?.enabled || report?.records?.length);
  if (report?.enabled || report?.records?.length) {
    detail.materialBadge = report.required_before_complete && !report.records.length ? '必录' : report.records.length;
  }
  switch (detail.station) {
    case 'pick':
      detail.pickQtyText = view.quantity(detail.base_qty);
      detail.workCount = detail.completed ? 0 : detail.pickQtyText;
      break;
    case 'dispatch':
      detail.workCount = detail.ready_packages.length + detail.direct_lines.length;
      break;
    case 'water_test':
      detail.workCount = detail.completed ? 0 : operation.qtyText;
      if (operation.serialResults.length) {
        detail.workCount = operation.serialResults.filter(row => row.line_status === 'prepared'
          && ['ready', 'wait_quality'].includes(row.status)).length;
      }
      break;
    case 'pack': {
      const kit = operation.kitting;
      const missing = kit?.materials.filter(row => row.hasShortage).length || 0;
      detail.workCount = operation.id && detail.product.single ? operation.qtyText : lines.length;
      detail.needsCheck = Boolean(operation.id && kit && !kit.confirmed);
      if (report?.enabled) {
        detail.materialBadge = report.required_before_complete && !report.records.length ? '必录'
          : detail.needsCheck ? '待核' : report.records.length;
        break;
      }
      detail.materialBadge = (operation.materials || []).length;
      if (kit && (kit.materials.length || detail.materialBadge)) {
        detail.materialBadge = missing ? '缺' + missing : kit.confirmed ? '齐套' : '待核';
      }
      break;
    }
  }
}

function stationDisplay(detail, operation, readyLines, labor) {
  const { station, order_info: info, ready_packages: packages, direct_lines: direct } = detail;
  const source = operation.id && station !== 'dispatch' ? operation : detail;
  const lines = station === 'pick' ? [productLine(detail, info)]
    : station === 'dispatch' ? packages.flatMap(pkg => pkg.delivery_lines).concat(direct)
    : operation.id ? operation.contents : readyLines;
  const summary = station === 'dispatch' ? [packages.length && packages.length + ' 个包裹', direct.length && direct.length + ' 项直发'].filter(Boolean).join(' · ')
    : lines.length ? (operation.id ? '包裹内 ' : '待合包 ') + lines.length + ' 项商品' : '';
  detail.product = productSummary(lines, source.product_image, summary || (detail.routeBlockedOnly ? '发货工艺待配置' : '暂无待作业商品'));
  if (station === 'dispatch' && detail.completed) {
    detail.product.title = lines.length ? '剩余待发运 · ' + detail.product.title : '本次发运已完成';
  }
  // 前置工位按作业返回，订单 ID 只在订单摘要内，不能用作业或发货单 ID 代替。
  detail.sales_order_id = Number(detail.sales_order_id || info?.sales_order_id || 0);
  const packageNo = station === 'pack' ? operation.package_no || '' : '';
  const prefix = detail.shipment_no + '-';
  detail.packageLabel = packageNo.startsWith(prefix) ? '包裹 ' + packageNo.slice(prefix.length) : packageNo;
  detail.dueText = String((info?.is_delay && info.delay_date) || info?.required_delivery_date || '').slice(5, 10);
  detail.flowNext = detail.completed ? '' : detail.next?.text || '';
  detail.flowTarget = detail.completed ? '' : detail.next?.flowText || '';
  detail.prepared = station === 'pack' && !operation.id && readyLines.length > 0
    && readyLines.every(line => line.prepared);
  detail.ownerName = detail.participants.filter(p => p.role === 'OWNER').map(p => p.name).join('、') || '待接单';
  const active = detail.my.timing || detail.participants.some(p => p.is_timing) || labor?.operations?.some(op => op.status === 'IN_PROGRESS');
  const status = detail.completed ? 'COMPLETED' : labor?.status || (active ? 'IN_PROGRESS' : 'READY');
  detail.statusText = detail.routeBlockedOnly ? '待配置' : statusLabels[status] || status;
  detail.statusTone = detail.routeBlockedOnly ? 'amber' : statusTags[status] || 'gray';
  detail.historyPeople = (labor?.participants || []).filter(p => p.is_active === false && p.has_labor)
    .map(p => ({ ...p, minutesText: display.formatMinutes(p.actual_labor_minutes ?? p.closed_minutes) }));
  stationBadges(detail, operation, lines);
  detail.reference = source.workshop_reference || { files: [], notes: [] };
  const files = prepareFiles(detail.reference);
  detail.docsCount = files.length;
  detail.hasReference = Boolean(files.length || detail.reference.notes?.length);
  detail.firstFileBadge = files[0]?.source_badge || '';
  detail.firstFileKind = files[0]?.source_kind || '';
  detail.firstFileCopy = Boolean(files.length && !files[0].isImage && !files[0].canOpen);
  if (info) {
    // OrderBrief 的兼容摘要可能只有 SKU 名称，订单卡和产品盒都从去重后的真实选配生成。
    const configs = lines.filter(line => line.configTags.length).map(line => {
      const prefix = detail.product.single ? '' : [line.productText, line.specText].filter(Boolean).join(' · ') + '：';
      return prefix + line.configTags.map(tag => tag.text).join(' · ');
    });
    info.config_summary = Array.from(new Set(configs)).join('；');
    info.changed = detail.changes;
    info.addressChanged = info.addressChanged || info.changed.some(change => change.field === 'customer_address_id');
    info.shipment_no = info.shipment_no || detail.shipment_no;
    info.carrier_name = info.carrier_name || detail.carrier_name;
  }
}

const request = require('../../../utils/erp-request');
const { getErpApiBaseUrl } = require('../../../config/erp');
const { createCommandStore } = require('../../../utils/command-store');
const stationCommands = createCommandStore({
  prefix: 'erp_station_pending',
  legacyPrefix: context => 'erp_station_pending:' + encodeURIComponent(context.apiEnv) + ':' + context.actorLegacyId + ':',
  storage: {
    getItem: key => { const value = wx.getStorageSync(key); return value ? JSON.stringify(value) : null; },
    setItem: (key, value) => wx.setStorageSync(key, JSON.parse(value)),
    removeItem: key => wx.removeStorageSync(key),
    keys: () => wx.getStorageInfoSync().keys || [],
  },
  getContext: () => {
    const user = wx.getStorageSync('erp_user') || {};
    return { apiEnv: getErpApiBaseUrl(), actorLegacyId: Number(user.legacy_id || user.id || 0), token: wx.getStorageSync('erp_token') };
  },
});
const materialActions = require('./materials');
const { packingActualActions, buildPackingActualReport } = require('./actual-materials');
const qualityActions = require('./quality');
const peopleActions = require('./people');

Page(Object.assign({}, materialActions, packingActualActions, qualityActions, peopleActions, {
  data: {
    station: "", stationName: "", id: 0, detail: null, canExecute: false, stationPending: false, failedImages: {},
    nextStep: null, canGoNext: false,
    companions: [], laborPeople: [], workMedia: [], activeOperations: [], selectedOperationId: 0, creatingPackage: false,
    lineIds: [], readyLines: [], schemes: [], schemeId: null, packageIds: [], directIds: [],
    staging: {}, stagingOpen: false, pickCode: "", pickCodeMatched: false, matchedPickCode: "", pickQty: "", pickedSerials: [],
    replacementOpen: false, replacementLine: {}, replacementRows: [], replacementPage: 1, replacementLast: 1, replacementKeyword: "", replacementSerial: null, replacementReason: "", replacementError: "", shipmentId: 0, page: 1, lastPage: 1, total: 0, rows: [], loading: true, busy: false, error: '', keyword: '',
    scope: 'mine', counts: { mine: 0, available: 0 }, userName: '', userInitial: '工', clockText: '00:00:00', detailTab: 'work',
    expandedShipmentId: 0, pendingLines: [], pendingLinesLoading: false, pendingLinesError: '',
    repairReturnOpen: false, repairReturnSerial: {}, repairReturnReason: '', repairReturnError: '', finishedLocatorOpen: false, finishedLocator: {},
    detailOpen: false, showMaterials: false, operation: {}, pending: false, operationError: '', peopleOpen: false, peopleRows: [], selectedPeople: [], peopleKeyword: '',
    peoplePage: 1, peopleLast: 1, departments: [{ id: 0, name: '全部部门' }], departmentIndex: 0, peopleError: '',
    materialsOpen: false, materialRows: [], materialDrafts: [], materialKeyword: '', materialPage: 1, materialLast: 1, materialError: '', productShortages: {}, showKittingShortages: false,
    packingActualForm: null, actualExpanded: false,
    dispatchOpen: false, dispatchMode: 'dispatch', carrierName: '', trackingNo: '', dispatchError: '', dispatchCode: '',
    dispatchChoices: [], dispatchChoiceCount: 0, dispatchReview: null,
    categories: [{ id: 0, category_name: '全部分类' }], categoryIndex: 0,
    identityOpen: false, identityRows: [], selectedIdentities: [], identityMaterial: {}, identityPage: 1, identityLast: 1, identityKeyword: '',
    operationSerialIds: [], inspectionOpen: false, inspectionResult: 'passed', inspectionReason: '', inspectionMedia: [], mediaBusy: false, inspectionError: '', inspectionNeedsReturn: false,
    repairLocatorOpen: false, repairLocator: {}, reworkOpen: false, reworkRows: [], reworkPage: 1, reworkLast: 1, reworkKeyword: '', reworkError: '', returnOperation: null },
  decorate(row) {
    const can = view.permissions();
    const actions = Object.assign({}, row.allowed_actions || {});
    Object.keys(actions).forEach(action => { actions[action] = actions[action] && can(action === 'inspect' ? 'sales_order.shipment.packing.quality' : 'sales_order.shipment.packing.execute'); });
    const owner = (row.participants || []).find(person => person.role === 'OWNER');
    const info = row.order_info || null;
    const contents = row.contents || [];
    const my = row.my || { closed_minutes: 0, timing: false };
    const ownerOnly = Boolean(my.is_participant && my.role === 'OWNER');
    // 新接口明确关闭时不能用旧类型重新开启。能力兜底也必须有完工、质检权限及当前作业主责身份。
    const combined = actions.inspect_complete ?? (ownerOnly && actions.complete && display.supportsInspectComplete(row));
    const inspectComplete = Boolean(combined && can('sales_order.shipment.packing.quality'));
    const inspection = inspectComplete || Boolean(actions.inspect);
    const packaging = row.capabilities?.requires_packaging ?? display.stationFor(row) === 'pack';
    const repairRows = (row.serial_results || []).filter(serial => serial.repair && serial.repair.state !== 'returned');
    const specText = contents.map(c => buildSpecText(c)).filter(Boolean).filter((v, i, a) => a.indexOf(v) === i).join('、');
    const outbound = row.outbound || {};
    const outboundMaterials = describeOutbound(outbound.materials);
    const report = buildPackingActualReport(row.actual_material_report);
    const canReport = can('sales_order.shipment.packing.execute') || can('sales_order.shipment.post');
    report.can_record = report.can_record && canReport;
    if (!canReport) report.records.forEach(record => { record.can_revoke = false; });
    actions.materials = Boolean(!report.enabled && actions.materials && !['pending', 'approved'].includes(outboundMaterials?.status));
    return Object.assign({}, row, { statusLabel: statusLabels[row.status] || row.status, statusTag: statusTags[row.status] || 'gray', ownerName: owner ? owner.name : '待接单',
      shipmentProgress: shipmentLabels[row.shipment_progress_status],
      my, productText: contents.map(c => c.item_name || c.product_name).filter(Boolean).filter((v, i, a) => a.indexOf(v) === i).join('、'),
      specText,
      kitting: row.kitting ? Object.assign({}, row.kitting, {
        products: (row.kitting.products || []).map(item => Object.assign({}, item, { requiredText: view.quantity(item.required_qty), serialText: (item.serial_nos || []).join('、') })),
        materials: (row.kitting.materials || []).map(item => Object.assign({}, item, {
          requiredText: view.quantity(item.required_qty), receivedText: view.quantity(item.received_qty),
          shortageText: view.quantity(item.shortage_qty), hasShortage: Number(item.shortage_qty) > 0,
        })),
        can_confirm: row.kitting.can_confirm && can('sales_order.shipment.packing.execute'),
        can_request_products: row.kitting.can_request_products && can('sales_order.shipment.packing.execute'),
      }) : null,
      outbound: {
        materials: outboundMaterials, dispatch: describeOutbound(outbound.dispatch),
        can_request_dispatch: false,
        can_dispatch: Boolean(outbound.can_dispatch && can('sales_order.shipment.packing.execute')),
        actual_dispatch: outbound.actual_dispatch,
        can_add_tracking: Boolean(outbound.can_add_tracking && can('sales_order.shipment.packing.execute')),
        products: describeOutbound(outbound.products),
        dispatch_block_reason: outbound.dispatch_block_reason || '',
        dispatchPackageText: (outbound.dispatch_package_nos || []).join('、') || row.package_no || '',
      },
      changedText: ((info && info.changed) || []).map(c => c.label).join('、'),
      repairRows, repairCount: repairRows.length,
      participants: (row.participants || []).map(person => Object.assign({}, person, { minutesText: display.formatMinutes(person.actual_labor_minutes) })),
      sessionRows: (((row.labor || {}).sessions || {}).data || []).map(session => Object.assign({}, session, {
        timeText: hm(session.started_at) + (session.ended_at ? ' ~ ' + hm(session.ended_at).slice(6) : ' 起'),
        minutesText: session.ended_at ? display.formatMinutes(session.actual_labor_minutes) : '计时中' })),
      material_requirements: (row.material_requirements || []).map(req => Object.assign({}, req, {
        specText: buildSpecText(req),
        qtyText: view.quantity(req.required_base_qty),
      })),
      is_public_snapshot: row.is_public_snapshot === true || row.is_public_snapshot === 1 || row.is_public_snapshot === '1',
      qtyText: view.quantity(row.planned_base_qty), allowed_actions: actions, inspectComplete, inspection, packaging,
      salesOrderNo: (info && info.sales_order_no) || row.sales_order_no || '',
      salespersonName: (info && info.salesperson_name) || row.salesperson_name || '',
      customerName: (info && info.customer_name) || row.customer_name || '',
      dueText: info && info.required_delivery_date ? String(info.required_delivery_date).slice(5, 10) : '',
      serialResults: (row.serial_results || []).map(serial => Object.assign({}, serial, {
        can_repair_return: Boolean(serial.allowed_actions?.repair_return && (can('sales_order.shipment.packing.execute') || can('sales_order.shipment.packing.quality') || can('sales_order.shipment.post'))),
        allowed_actions: Object.assign({}, serial.allowed_actions, { inspect: Boolean(serial.allowed_actions?.inspect && can('sales_order.shipment.packing.quality')) }),
        // 分步质检只选待检设备，组合检验允许同时选择当轮可完工设备。
        canSelect: Boolean(serial.line_status === 'prepared' && (
          (actions.inspect && serial.allowed_actions?.inspect) ||
          ((inspectComplete || (!packaging && !actions.inspect)) && actions.complete && serial.allowed_actions?.complete)
        )),
        statusLabel: serial.line_status === 'repair' ? '返修中' : (({ waiting: '等待前序', ready: '待作业', completed: '已完成', wait_quality: '待检验', failed: '不合格' })[serial.status] || serial.status),
        tag: serial.line_status === 'repair' ? 'red' : (({ ready: 'blue', completed: 'green', wait_quality: 'purple', failed: 'red' })[serial.status] || 'gray'),
      })),
      actual_material_report: report,
      legacyMaterials: (row.materials || []).filter(material => material.usage_snapshot?.mode !== 'actual_report'
        && material.usage_snapshot?.status !== 'revoked').map(material => {
        const usage = material.usage_snapshot || {}; const labels = { length_mm: '长', width_mm: '宽', thickness_mm: '厚' };
        return Object.assign({}, material, {
          specText: buildSpecText(material),
          usageText: Object.keys(labels).filter(axis => usage.dimensions && usage.dimensions[axis] !== undefined && usage.dimensions[axis] !== null)
            .map(axis => labels[axis] + ' ' + usage.dimensions[axis] + ' mm').join(' / ') || (usage.area_usage ? '单片 ' + usage.area_usage.board_length_mm + '×' + usage.area_usage.board_width_mm + ' mm：用料 ' + usage.area_usage.used_area_m2 + ' m²，' + (usage.area_usage.remnant === 'loss' ? '损耗 ' + usage.area_usage.loss_area_m2 + ' m²' : '余板回库') : ''),
          usageRemark: usage.remark || '',
        });
      }),
      contents: contents.map(content => productLine(content, contents.length === 1 ? info : null)) });
  },
  onLoad(options = {}) {
    this.fromQuality = options.from === 'quality';
    this.peopleSelected = {}; this.materialSelected = {}; this.identitySelected = {};
    this.selectedOperationId = Number(options.operation_id || 0);
    this.requestedOperationId = Number(options.production_operation_id || 0);
    const station = options.station || (this.selectedOperationId && !options.id ? '' : 'water_test');
    this.setData({ station, id: Number(options.id || 0), creatingPackage: station === 'pack' && !this.selectedOperationId && Boolean(this.requestedOperationId),
      canExecute: display.stationExecute(station), canQuality: view.permissions()('sales_order.shipment.packing.quality'),
      stationName: display.stationName(station) });
    wx.setNavigationBarTitle({ title: this.data.stationName });
    this.load();
  },
  onShow() {
    this.hidden = false;
    if (this.mediaReturning || view.resumingScan(this) || this.scanReturning) { this.mediaReturning = false; this.scanReturning = false; this.startClock(); return; }
    if (this.data.detail) this.load();
  },
  onHide() { this.hidden = true; this.stopClock(); if (this.mediaActive || this.data.mediaBusy) this.mediaReturning = true; },
  onUnload() { this.unloaded = true; this.sequence = (this.sequence || 0) + 1; this.invalidateSelectors(); this.stopClock(); },
  onPullDownRefresh() { if (this.data.busy || this.data.mediaBusy) return wx.stopPullDownRefresh(); this.load().finally(() => wx.stopPullDownRefresh()); },
  invalidateSelectors() {
    ['peopleSequence', 'materialSequence', 'identitySequence', 'reworkSequence', 'replacementSequence', 'packingActualSequence']
      .forEach(key => { this[key] = (this[key] || 0) + 1; });
    if (!this.unloaded) this.setData({ packingActualForm: null, actualExpanded: false });
  },
  mediaActivity(event) { this.mediaActive = event.detail.active; },
  previewProduct(event) { previewProductImage(event.currentTarget.dataset.url, this); },
  hideProductImage(event) {
    const url = event.currentTarget.dataset.url;
    if (url && !this.data.failedImages[url]) this.setData({ failedImages: { ...this.data.failedImages, [url]: true } });
  },
  async openFirstDrawing() {
    if (this.openingDrawing || this.mediaActive || this.data.loading) return;
    const detail = this.data.detail;
    const files = prepareFiles(detail.reference);
    this.openingDrawing = true;
    try {
      await openReferenceFile(files[0], {
        files,
        current: () => !this.unloaded && !this.hidden && this.data.detail === detail && this.data.detailTab === 'work',
        activity: active => { this.mediaActive = active; },
      });
    } finally {
      this.openingDrawing = false;
    }
  },
  workMediaChanged(event) { this.setData({ workMedia: event.detail.value }); },
  load(targetOperationId) {
    const sequence = this.sequence = (this.sequence || 0) + 1;
    this.setData({ loading: true, error: '', operationError: '' });
    const resolveOperation = !this.data.id && this.selectedOperationId;
    const switching = this.data.station === 'pack' && Number.isInteger(targetOperationId) && targetOperationId > 0;
    if (resolveOperation ? !display.stations().length : (!display.stationAccess(this.data.station) || !this.data.id)) {
      this.setData({ loading: false, error: '工位不存在或当前账号无查看权限' }); return Promise.resolve();
    }
    return packing.workstationDetail(resolveOperation ? 'operation' : this.data.station, resolveOperation || this.data.id,
      { operation_id: switching ? targetOperationId : (!this.data.creatingPackage && this.selectedOperationId
          && (this.data.station !== 'dispatch' || view.permissions()('sales_order.shipment.packing.execute')) ? this.selectedOperationId : undefined),
        dispatch_id: this.dispatchId }).then(response => {
      if (sequence !== this.sequence) return;
      const row = response.data || response;
      if (switching) {
        // 网络失败或目标作业已失效时，原包裹、选台、影像和下次刷新目标必须保持一致。
        if (row.history_operation?.id !== targetOperationId && !row.active_packing_operations?.some(op => op.id === targetOperationId)) {
          return this.setData({ loading: false, error: '包裹作业已变化，请刷新后重新选择' });
        }
        this.selectedOperationId = targetOperationId;
        this.requestedOperationId = 0;
        this.setData({ creatingPackage: false });
      }
      if (resolveOperation) {
        const station = row.station;
        if (!display.stationAccess(station)) return this.setData({ loading: false, error: '当前账号无该工位查看权限' });
        const stationName = row.operation_name || display.stationName(station);
        this.setData({ station, id: station === 'water_test' ? Number(row.id) : Number(row.shipment_id),
          stationName, canExecute: display.stationExecute(station) });
        wx.setNavigationBarTitle({ title: stationName });
      }
      this.applyDetail(row);
    }).catch(error => { if (sequence === this.sequence) this.setData({ loading: false, error: view.errorText(error) }); });
  },
  applyDetail(raw) {
    this.rawDetail = raw;
    const station = this.data.station;
    const ops = raw.active_packing_operations || [];
    if (this.data.creatingPackage && !raw.ready_lines?.length) this.setData({ creatingPackage: false });
    const chosen = this.data.creatingPackage ? null : ops.find(op => op.id === this.selectedOperationId) || raw.history_operation
      || (!this.data.canExecute && this.data.canQuality && ops.find(op => op.allowed_actions?.inspect))
      || ops.find(op => op.my && op.my.timing) || ops.find(op => op.my && op.my.is_participant) || ops[0];
    const materialOperations = raw.material_operations || [];
    const dispatchMaterial = materialOperations.find(op => op.id === (this.materialOperationId || this.selectedOperationId))
      || materialOperations[0];
    const source = dispatchMaterial || (station === 'water_test' ? raw : station === 'pack' ? chosen : null);
    const operation = source ? this.decorate(source) : { allowed_actions: {}, contents: [], media: [], serialResults: [], my: {} };
    // 切换包裹时，页首标签、订单信息和改选提醒都应对应当前作业。
    const requested = op => this.requestedOperationId && op.production_operation_id === this.requestedOperationId;
    let selected = operation.id ? operation : null;
    if (!selected && station === 'dispatch') {
      selected = raw.history_operation || raw.dispatch_operations?.find(requested)
        || raw.loading_labor?.operations?.find(op => op.id === this.selectedOperationId);
    } else if (!selected && this.data.creatingPackage) {
      const scheme = raw.ready_lines?.flatMap(line => line.schemes || []).find(row => row.operations?.[0] && requested(row.operations[0]));
      selected = scheme ? { ...scheme.operations[0], next_step: scheme.next_step } : { operation_name: display.stationName(station), next_step: null };
    }
    // 跨工序摘要只含放行结果，不能覆盖整单的收货信息。完整作业仍按本包裹的可见行展示。
    const info = operation.dispatch_only ? raw.order_info || operation.order_info : operation.order_info || raw.order_info;
    const detail = display.stationRow({ ...raw, order_info: info }, station, selected);
    const stationName = detail.operationName;
    if (stationName !== this.data.stationName) wx.setNavigationBarTitle({ title: stationName });
    // 只保留本单未变的核对记录。包裹内容、批次、数量或设备已变时需要重新核对。
    const previous = this.data.detail || {};
    detail.ready_packages = (raw.ready_packages || []).map(deliveryPackage).map(row => Object.assign(row, {
      verified: (previous.ready_packages || []).some(old => old.id === row.id && old.verified && deliveryKey(old) === deliveryKey(row)),
    }));
    detail.direct_lines = (raw.direct_lines || []).map(line => productLine(line)).map(row => Object.assign(row, {
      verified: (previous.direct_lines || []).some(old => old.shipment_line_id === row.shipment_line_id && old.verified && deliveryKey(old) === deliveryKey(row)),
    }));
    // 从质检待办进入时，服务端可单独返回已授权工序。其他商品缺路线不能挡住这道已完工待检的工序。
    if (operation.inspection) detail.routeBlockedOnly = false;
    const labor = station === 'pick' ? raw.pick_task : (station === 'dispatch' ? raw.loading_labor : operation);
    detail.my = labor && labor.my || {};
    detail.participants = (labor && labor.participants || []).filter(p => p.is_active !== false);
    detail.ownerId = labor && labor.owner_legacy_id || (detail.participants.find(p => p.role === 'OWNER') || {}).employee_legacy_id || 0;
    const notes = operation.operation_notes || raw.operation_notes;
    const notice = display.notices(detail.order_info, notes || {}, detail.operationName, '');
    detail.changes = notice.changes; detail.notice = notice.mustKnow;
    // 同页新建包裹时，原详情中的完成标记和下一步只属于上一个包裹。
    detail.completed = !this.data.creatingPackage && (raw.completed ?? (labor?.status === 'COMPLETED'));
    detail.cancelled = labor?.status === 'CANCELLED';
    detail.emptyDispatch = station === 'dispatch' && !detail.ready_packages.length && !detail.direct_lines.length;
    const nextStep = detail.completed ? display.nextStep(raw.next_step) : detail.next;
    const canGoNext = Boolean(detail.completed && nextStep?.reachable);
    if (detail.completed) detail.routeBlockedOnly = false;
    detail.editable = !detail.completed && !detail.cancelled && !detail.emptyDispatch && !detail.routeBlockedOnly;
    detail.canStart = this.data.canExecute && detail.editable && !detail.my.timing
      && (station === 'dispatch' || !operation.id || Boolean(operation.allowed_actions?.start));
    if (station === 'dispatch' && raw.loading_labor && raw.loading_labor.can_start === false && !(raw.direct_lines || []).length) detail.canStart = false;
    // 已建作业的协同、暂停以本作业授权为准，建包前仅编辑本次准备提交的人选。
    detail.canPeople = this.data.canExecute && detail.editable
      && (operation.id && station !== 'dispatch' ? Boolean(operation.allowed_actions.collaborators) : !detail.ownerId || detail.my.role === 'OWNER');
    detail.canPause = Boolean(detail.editable && detail.my.timing && this.data.canExecute && (station === 'dispatch' || !operation.id || operation.allowed_actions.pause));
    detail.savedMedia = station === 'dispatch' ? raw.loading_labor && raw.loading_labor.media || [] : operation.media || [];
    const firstLoad = !this.data.detail;
    const chosenIds = firstLoad ? [] : this.data.lineIds;
    const readyLines = (raw.ready_lines || []).map(line => ({
      ...productLine(line), prepared: line.pre_packing_completed ?? line.water_test_passed, selected: chosenIds.includes(line.shipment_line_id),
    }));
    stationDisplay(detail, operation, readyLines, labor);
    const lineIds = readyLines.filter(line => line.selected).map(line => line.shipment_line_id);
    const selectedPackages = this.selectedPackageIds || this.data.packageIds;
    const packageIds = (raw.ready_packages || []).filter(p => selectedPackages.includes(p.id)).map(p => p.id);
    this.selectedPackageIds = null;
    const directIds = (raw.direct_lines || []).filter(line => this.data.directIds.includes(line.shipment_line_id)).map(line => line.shipment_line_id);
    const defaultLocation = (raw.staging_locations || []).find(l => Number(l.id) === Number(raw.default_staging_location_id));
    const staging = this.data.staging.location_id ? this.data.staging : stagingValue(raw, defaultLocation);
    const canReturn = view.permissions()('sales_order.shipment.post');
    const sameOperation = operation.id && operation.id === this.data.operation.id && operation.business_version === this.data.operation.business_version;
    const operationSerialIds = sameOperation ? this.data.operationSerialIds.filter(id => operation.serialResults.some(s => s.canSelect && s.inventory_serial_id === id)) : [];
    if (operation.serialResults) {
      operation.serialResults = operation.serialResults.map(serial => Object.assign({}, serial, {
        canReplace: canReturn && serial.line_status === 'repair', selected: operationSerialIds.includes(serial.inventory_serial_id),
      }));
      const selectable = operation.serialResults.filter(serial => serial.canSelect);
      operation.selectableSerialCount = selectable.length;
      operation.allSerialsSelected = selectable.length > 0 && selectable.length === operationSerialIds.length;
    }
    const companions = detail.participants.filter(p => p.role === 'COLLABORATOR').map(p => ({ legacy_id: p.employee_legacy_id, nickname: p.name }));
    const changedPackage = station === 'pack' && operation.id !== this.data.operation.id;
    if (changedPackage || (dispatchMaterial && !sameOperation) || (this.data.packingActualForm && !operation.actual_material_report?.can_record)) {
      this.invalidateSelectors();
    }
    const scrollToStart = !firstLoad && (changedPackage || (detail.completed && !previous.completed));
    this.setData({ detail, operation, stationName, nextStep, canGoNext, shipmentId: raw.shipment_id, loading: false, readyLines, lineIds, packageIds, directIds, staging,
      detailTab: changedPackage ? 'work' : this.validTab(this.data.detailTab, detail),
      ...(changedPackage ? { workMedia: [] } : {}),
      ...(!sameOperation && station === 'pack' ? { productShortages: {}, showKittingShortages: false, showMaterials: false } : {}),
      dispatchReview: null, dispatchChoices: [], dispatchChoiceCount: 0,
      operationSerialIds, inspectionOpen: Boolean(sameOperation && this.data.inspectionOpen),
      showOperationChoices: ops.some(op => op.id !== operation.id),
      activeOperations: ops.map(op => ({ id: op.id, package_no: op.package_no, operation_name: op.operation_name,
        inspect: Boolean(this.data.canQuality && op.allowed_actions?.inspect), timing: Boolean(op.my && op.my.timing) })),
      selectedOperationId: operation.id || 0,
      materialOperations: materialOperations.map(op => ({ id: op.id, package_no: op.package_no, operation_name: op.operation_name })),
      companions: detail.my.is_participant || firstLoad || changedPackage ? companions : this.data.companions,
      pending: Boolean(operation.id && packing.pending(operation.id)) || Boolean(this.pendingStation()),
      stationPending: Boolean(this.pendingStation()),
      pickedSerials: (this.data.pickedSerials || []).filter(sn => pickSerialAllowed(raw, sn)),
    }, () => {
      if (scrollToStart && !this.hidden && !this.unloaded) wx.pageScrollTo({ scrollTop: 0, duration: 160 });
    });
    this.updateSchemes(); this.syncDispatchSelection(); this.startClock();
    if (operation.actual_material_report?.can_record && (!this.selectedOperationId || dispatchMaterial)
      && (!dispatchMaterial || view.permissions()('sales_order.shipment.packing.execute'))) {
      this.loadPackingSuggestions(operation);
    }
    if (firstLoad && station === 'dispatch') this.setData({ carrierName: raw.carrier_name || '', trackingNo: raw.tracking_no || '' });
  },
  chooseMaterialOperation(event) {
    if (this.data.busy || this.data.pending || this.data.loading || this.data.mediaBusy || this.data.packingActualForm) return;
    this.materialOperationId = Number(event.currentTarget.dataset.id);
    this.applyDetail(this.rawDetail);
  },
  chooseActiveOperation(event) {
    const id = Number(event.currentTarget.dataset.id);
    if (this.data.busy || this.data.pending || this.data.loading || this.data.mediaBusy || !id || id === this.data.operation.id) return;
    this.setData({ busy: true });
    return this.load(id).finally(() => { if (!this.unloaded) this.setData({ busy: false }); });
  },
  newPackage() {
    if (this.data.busy || this.data.pending || this.data.loading || this.data.mediaBusy || this.data.detail.my.timing) return;
    if (!this.data.canExecute && !(this.data.canGoNext && this.data.nextStep?.same_page_new_package)) return;
    this.selectedOperationId = 0;
    this.requestedOperationId = this.data.canGoNext && this.data.nextStep?.same_page_new_package
      ? this.data.nextStep.production_operation_id || 0 : 0;
    this.setData({ selectedOperationId: 0, creatingPackage: true, schemeId: null, lineIds: [], detailTab: 'work', workMedia: [], operationError: '' });
    this.applyDetail(this.rawDetail);
  },
  startClock() {
    this.stopClock();
    if (!this.data.detail) return;
    const tick = () => {
      const detail = this.data.detail;
      this.setData({ clockText: display.clock(display.laborSeconds(detail.my)),
        laborPeople: detail.participants.map(p => Object.assign({}, p, { timeText: display.clock(display.laborSeconds(p)) })) });
    };
    tick();
    if (!this.hidden && (this.data.detail.my.timing || this.data.detail.participants.some(p => p.is_timing))) this.timer = setInterval(tick, 1000);
  },
  stopClock() { if (this.timer) clearInterval(this.timer); this.timer = null; },
  openOrderProgress() {
    const id = Number(this.data.detail?.sales_order_id);
    if (!Number.isSafeInteger(id) || id <= 0 || this.data.busy || this.data.mediaBusy) return;
    wx.navigateTo({ url: '/pages/production/order-progress/index?id=' + id + '&scope=sales' });
  },
  callPhone(event) { const phone = event.currentTarget.dataset.phone; if (phone) wx.makePhoneCall({ phoneNumber: String(phone) }); },
  storageKey() {
    return stationCommands.key(this.data.station + ':' + this.data.id);
  },
  pendingStation() { return stationCommands.read(this.data.station + ':' + this.data.id); },
  async stationCommand(method, payload) {
    if (this.data.busy) return false;
    const key = this.storageKey();
    const job = this.pendingStation() || { method, payload: Object.assign({}, payload, { client_command_id: request.createClientCommandId('station') }) };
    const methods = ['startPickTask', 'pausePickTask', 'pickTaskCollaborators', 'pickAndStage', 'startWorkstationPacking', 'startWorkstationLoading', 'pauseWorkstationLoading', 'loadingCollaborators', 'dispatchWorkstation', 'replaceSerial'];
    if (!methods.includes(job.method)) { this.setData({ operationError: '原操作无法识别，请重新登录后核对' }); return false; }
    this.setData({ busy: true, operationError: '' });
    try {
      const targetId = this.data.station === 'pick' ? this.data.detail.pick_task_id : this.data.shipmentId;
      const shipmentId = this.data.shipmentId;
      const response = await stationCommands.execute(this.data.station + ':' + this.data.id, () => job, {
        send: async saved => {
          const result = saved.method === 'pickAndStage' ? await packing.pickAndStage(saved.payload)
            : saved.method === 'replaceSerial' ? await packing.replaceSerial(shipmentId, saved.payload.shipment_line_id, saved.payload)
            : await packing[saved.method](targetId, saved.payload);
          if (key !== this.storageKey()) throw new Error('登录账号或单据已变化，请重新打开当前单据');
          return result;
        },
      });
      const result = response.data || response;
      if (result.operation_id && this.data.station === 'pack') { this.selectedOperationId = result.operation_id; this.setData({ creatingPackage: false }); }
      if (result.selected_package_ids) this.selectedPackageIds = result.selected_package_ids;
      if (job.method === 'dispatchWorkstation') {
        // 只在本页保留刚确认的批次。跳转后重新按剩余物品读取，不能一直停在部分发运完成态。
        this.dispatchId = result.dispatch_id;
        this.selectedOperationId = 0;
        this.materialOperationId = 0;
      }
      this.setData({ pending: false, stationPending: false, peopleOpen: false, replacementOpen: false, workMedia: job.method === 'dispatchWorkstation' ? [] : this.data.workMedia });
      wx.showToast({ title: response.message || '操作已完成', icon: 'none' });
      await this.refreshAfterCommand(job.method === 'pickAndStage' || job.method === 'dispatchWorkstation');
      return true;
    } catch (error) {
      const pending = Boolean(error.pendingCommand);
      this.setData({ operationError: view.errorText(error), peopleError: view.errorText(error), replacementError: view.errorText(error), pending, stationPending: pending });
      return false;
    } finally { this.setData({ busy: false }); }
  },
  async refreshAfterCommand(completed) {
    await this.load();
    if (!completed || this.unloaded || !this.data.error) return;
    // 提交成功、回读失败时不能保留旧的确认出库或完工按钮，重试只刷新详情。
    this.stopClock();
    this.setData({ detail: null, nextStep: null, canGoNext: false, error: '本步已完成，刷新详情失败：' + this.data.error });
  },
  returnToList() {
    if (this.data.busy || this.data.mediaBusy) return;
    const routes = getCurrentPages().map(page => page.route);
    const index = routes.lastIndexOf('pages/production/shipment-packing/index');
    if (index >= 0) wx.navigateBack({ delta: routes.length - 1 - index });
    else wx.redirectTo({ url: display.stationUrl({ station: this.fromQuality || display.qualityOnly() ? 'quality' : this.data.station }) });
  },
  goNext() {
    const { station, nextStep, canGoNext, busy, pending, loading, mediaBusy, error } = this.data;
    if (!canGoNext || !nextStep || busy || pending || loading || mediaBusy || error) return;
    if (nextStep.preview || !nextStep.id || !display.stationAccess(nextStep.station)) return this.setData({ canGoNext: false });
    if (station === 'pack' && nextStep.same_page_new_package) return this.newPackage();
    if (station === 'pack' && nextStep.station === 'pack' && nextStep.operation_id) return this.load(nextStep.operation_id);
    wx.redirectTo({ url: display.detailUrl(nextStep.station, nextStep.id, nextStep.operation_id) });
  },
  recover() { const job = this.pendingStation(); return job ? this.stationCommand(job.method, job.payload) : this.execute('recover'); },
  execute(action, payload) {
    if (this.data.busy || !this.data.operation.id) return Promise.resolve(false);
    const op = this.data.operation;
    const original = packing.pending(op.id);
    const effectiveAction = original && original.payload ? original.payload.action : action;
    this.setData({ busy: true, operationError: '' });
    return packing.action(op.id, Object.assign({ action, expected_version: op.business_version }, payload || {})).then(result => {
      // 列表直接进入时没有 operation_id，完工后必须回读刚提交的作业，避免自动选中其他未完包裹。
      if (this.data.station === 'pack' && ['complete', 'inspect'].includes(effectiveAction)) this.selectedOperationId = op.id;
      this.setData({ pending: false, peopleOpen: false, materialsOpen: false, identityOpen: false, inspectionOpen: false, operationSerialIds: ['complete', 'inspect'].includes(effectiveAction) ? [] : this.data.operationSerialIds, workMedia: ['complete', 'inspect'].includes(effectiveAction) ? [] : this.data.workMedia });
      wx.showToast({ title: '操作已完成', icon: 'none' });
      return this.refreshAfterCommand(result.status === 'COMPLETED').then(() => true);
    }).catch(error => {
      const message = view.errorText(error);
      this.setData({ operationError: message, materialError: message, peopleError: message, inspectionError: message, pending: Boolean(error.pendingCommand) }); return false;
    }).finally(() => this.setData({ busy: false }));
  },
  runAction(event) { return this.execute(event.currentTarget.dataset.action); },
  startStation() {
    if (this.data.busy || this.data.mediaBusy) return;
    if (this.data.pending) return this.recover();
    if (!this.data.detail.canStart) return;
    const { station, detail, operation } = this.data;
    const companion_employee_ids = detail.canPeople ? this.companionIds() : [];
    if (station === 'pick') return this.stationCommand('startPickTask', { companion_employee_ids });
    if (operation.id && station !== 'dispatch') return this.execute('start');
    if (station === 'pack') {
      if (!this.data.lineIds.length) return this.setData({ operationError: '请选择装进包裹的商品' });
      const packingLines = this.selectedPackingLines();
      if (!packingLines.length) return this.setData({ operationError: '所选配件均无需包装，请直接进入待发运' });
      if (!this.data.schemes.length || this.data.schemeId === null) return this.setData({ operationError: '请选择这些商品共同适用的包装方案' });
      const payload = { expected_version: detail.business_version, shipment_line_ids: this.data.lineIds, companion_employee_ids };
      if (this.data.schemeId) payload.packaging_scheme_id = this.data.schemeId;
      return this.stationCommand('startWorkstationPacking', payload);
    }
    if (station !== 'dispatch') return;
    if (!this.data.packageIds.length && !this.data.directIds.length) return this.setData({ operationError: '请选择本次发运的包裹或直发明细' });
    view.modal(this, { title: '开始' + this.data.stationName, content: '请核对所选包裹、设备编号及随货物品已全部拿齐。确认后开始记录本人工时。', confirmText: '已核对，开始',
      success: result => { if (result.confirm) this.stationCommand('startWorkstationLoading', { expected_version: detail.business_version,
        package_ids: this.data.packageIds, shipment_line_ids: this.data.directIds, companion_employee_ids, confirm_kitting: true }); } });
  },
  pauseStation() {
    if (this.data.busy || this.data.pending || !this.data.detail.canPause) return;
    if (this.data.station === 'pick') return this.stationCommand('pausePickTask', {});
    if (this.data.station === 'dispatch') return this.stationCommand('pauseWorkstationLoading', {});
    return this.execute('pause');
  },
  completeStation() {
    if (this.data.busy || this.data.mediaBusy) return;
    if (this.data.pending) return this.recover();
    const { station, detail, operation } = this.data;
    if (!this.data.canExecute && !operation.inspection) return;
    if (detail.routeBlockedOnly) return this.setData({ operationError: '本单暂无可作业明细，请先配置发货工艺路线' });
    if (!detail.editable) return;
    if (operation.id && station !== 'dispatch' && !operation.packaging) return this.completeOperation();
    if (operation.packaging && station !== 'dispatch') {
      if (!operation.allowed_actions.complete || !this.checkCompletionMaterials()) return;
      const report = operation.actual_material_report;
      const payload = { completed_base_qty: operation.planned_base_qty, media: this.data.workMedia };
      if (operation.serial_results && operation.serial_results.length) {
        // 勾选只决定本次包装检验的范围。完工仍按待作业设备和整包的无码配件提交。
        const completable = operation.serial_results.filter(serial => serial.allowed_actions?.complete).map(serial => serial.inventory_serial_id);
        payload.inventory_serial_ids = completable;
        if (operation.contents.every(item => item.serial_nos?.length)) payload.completed_base_qty = completable.length;
      }
      const content = report?.enabled ? '请确认包裹商品已齐套，实际使用的包装材料均已登记。完成后将不能再登记或撤销。'
        : '确认本包裹内容、包装材料和齐套核对均已完成？';
      return view.modal(this, { title: '完成' + this.data.stationName, content, confirmText: '确认完成',
        success: result => { if (result.confirm && !this.data.loading && this.data.operation === operation) this.execute('complete', payload); } });
    }
    if (station === 'pick') {
      const serials = detail.serial_nos || [];
      const scanned = this.data.pickedSerials.length;
      const anonymousQty = this.data.pickCodeMatched ? Number(this.data.pickQty || 0) : 0;
      const serialPick = serials.length || detail.requires_serial_scan;
      if (serialPick ? scanned !== Number(detail.base_qty) || (serials.length && serials.some(sn => !this.data.pickedSerials.includes(sn)))
        : !Number.isFinite(anonymousQty) || anonymousQty < 0 || scanned + anonymousQty !== Number(detail.base_qty))
        return this.setData({ operationError: '请先核对全部设备编号，或扫码核对批次 / 货品及完整数量' });
      if (!this.data.staging.location_id) return this.setData({ operationError: '请选择待发区库位' });
      const payload = { staging_location_id: this.data.staging.location_id, shipment_id: detail.shipment_id,
        shipment_line_ids: [detail.shipment_line_id], companion_employee_ids: detail.canPeople ? this.companionIds() : [] };
      if (scanned) payload.picked_serial_nos = this.data.pickedSerials;
      return this.stationCommand('pickAndStage', payload);
    }
    if (!this.data.canExecute || station !== 'dispatch') return;
    if (!detail.order_info || !detail.order_info.funding_ready) return this.setData({ operationError: '财务放行后才能确认发运' });
    if (!this.data.packageIds.length && !this.data.directIds.length) return this.setData({ operationError: '请选择本次实际发运的物品' });
    if (detail.my.active_package_id && !this.data.packageIds.includes(detail.my.active_package_id)) return this.setData({ operationError: '本次发运须包含本人正在作业的包裹；如需改发其他包裹，请先暂停计时' });
    const payload = { expected_version: detail.business_version, package_ids: this.data.packageIds, shipment_line_ids: this.data.directIds,
      delivery_mode: this.data.dispatchMode, companion_employee_ids: detail.canPeople ? this.companionIds() : [], media: this.data.workMedia };
    if (payload.delivery_mode === 'dispatch') Object.assign(payload, { carrier_name: this.data.carrierName.trim(), tracking_no: this.data.trackingNo.trim() });
    const packages = detail.ready_packages.filter(row => payload.package_ids.includes(row.id));
    const lines = detail.direct_lines.filter(row => payload.shipment_line_ids.includes(row.shipment_line_id));
    if (packages.length !== payload.package_ids.length || lines.length !== payload.shipment_line_ids.length
      || packages.some(row => !row.delivery_lines.length)) return this.setData({ operationError: '交付明细不完整，请刷新后重新核对' });
    // 弹窗清单和最终扣库请求来自同一份选择；刷新详情会关闭弹窗并废弃本次确认。
    this.setData({ dispatchReview: { packages, lines, payload } });
  },
  closeDispatchReview() { this.setData({ dispatchReview: null }); },
  confirmDispatchReview() {
    const { busy, pending, loading, mediaBusy, canExecute, detail, dispatchReview } = this.data;
    if (!dispatchReview || busy || pending || mediaBusy || loading || !canExecute || !detail.order_info?.funding_ready) return;
    this.closeDispatchReview();
    return this.stationCommand('dispatchWorkstation', dispatchReview.payload);
  },
  scanCode(callback) {
    this.scanReturning = true;
    wx.scanCode({ success: result => callback(String(result.result || '').trim()), fail: error => { if (!String(error.errMsg || '').includes('cancel')) wx.showToast({ title: '扫码失败，请重试', icon: 'none' }); } });
  },
  pickInput(event) { this.setData({ pickCode: event.detail.value }); },
  pickQtyInput(event) { this.setData({ pickQty: event.detail.value }); },
  scanPick() { if (this.data.busy || this.data.pending) return; this.scanCode(code => { this.setData({ pickCode: code }); this.verifyPick(); }); },
  verifyPick() {
    if (this.data.busy || this.data.pending || this.data.detail.completed) return;
    const detail = this.data.detail;
    const code = this.data.pickCode.trim().replace(/^ERP:(SN|ITEM):/, '');
    const serials = detail.serial_nos || [];
    const candidateMatch = pickSerialAllowed(detail, code);
    if (serials.length || detail.requires_serial_scan || /^ERP:SN:/.test(this.data.pickCode.trim()) || detail.serial_tracking_mode === 'optional' && candidateMatch) {
      if (!code || !candidateMatch) return this.setData({ operationError: '该序列号不属于原仓本次可用拣配设备' });
      if (!this.data.pickedSerials.includes(code) && this.data.pickedSerials.length + 1 > Number(detail.base_qty)) return this.setData({ operationError: '扫码台数不能超过本次应拣数量' });
      this.setData({ pickedSerials: Array.from(new Set(this.data.pickedSerials.concat(code))), operationError: '', pickCode: '' });
    } else {
      if (![detail.batch_no, detail.item_code].filter(Boolean).includes(code)) return this.setData({ operationError: '条码 / 批次与待拣配货品不一致' });
      this.setData({ pickCodeMatched: true, matchedPickCode: code, pickCode: '', operationError: '' });
    }
  },
  removePicked(event) { if (!this.data.busy && !this.data.pending) this.setData({ pickedSerials: this.data.pickedSerials.filter(sn => sn !== event.currentTarget.dataset.sn) }); },
  openStaging() { if (this.data.busy || this.data.pending || this.data.detail.completed) return; this.setData({ stagingOpen: true }); },
  closeStaging() { this.setData({ stagingOpen: false }); },
  stagingChosen(event) {
    const label = event.detail.location_name ? event.detail.warehouse_name + ' · ' + event.detail.location_name : event.detail.label;
    this.setData({ staging: Object.assign({}, event.detail, { label }), stagingOpen: false, operationError: '' });
  },
  chooseStaging(event) { const row = (this.data.detail.staging_locations || [])[Number(event.detail.value)]; if (row) this.setData({ staging: stagingValue(this.data.detail, row), operationError: '' }); },
  scanStaging() { if (this.data.busy || this.data.pending || this.data.detail.completed) return; this.scanCode(code => {
    const match = (this.data.detail.staging_locations || []).find(l => l.location_code === code.replace(/^ERP:LOC:/, ''));
    if (match) this.setData({ staging: stagingValue(this.data.detail, match), operationError: '' });
    else { this.setData({ stagingOpen: true }); wx.showToast({ title: '请选择或在库位选择中扫码', icon: 'none' }); }
  }); },
  toggleLine(event) {
    if (!this.data.canExecute || this.data.busy || this.data.pending || this.data.loading) return;
    const id = Number(event.currentTarget.dataset.id);
    if (!this.data.readyLines.some(line => line.shipment_line_id === id)) return;
    const ids = this.data.lineIds.includes(id) ? this.data.lineIds.filter(x => x !== id) : this.data.lineIds.concat(id);
    this.setData({ lineIds: ids, readyLines: this.data.readyLines.map(line => Object.assign({}, line, { selected: ids.includes(line.shipment_line_id) })) }); this.updateSchemes();
  },
  selectAllLines() {
    if (!this.data.canExecute || this.data.busy || this.data.pending || this.data.loading) return;
    const ids = this.data.lineIds.length === this.data.readyLines.length ? [] : this.data.readyLines.map(line => line.shipment_line_id);
    this.setData({ lineIds: ids, readyLines: this.data.readyLines.map(line => Object.assign({}, line, { selected: ids.includes(line.shipment_line_id) })) }); this.updateSchemes();
  },
  updateSchemes() {
    const lines = this.selectedPackingLines();
    const schemes = lines.length ? (lines[0].schemes || []).filter(s => lines.every(line => (line.schemes || []).some(candidate => Number(candidate.id) === Number(s.id)))) : [];
    const matches = schemes.filter(s => this.requestedOperationId && s.operations?.[0]?.production_operation_id === this.requestedOperationId);
    const defaultScheme = schemes.length === 1 ? schemes[0] : matches.length === 1 ? matches[0] : null;
    const schemeId = schemes.some(s => Number(s.id) === this.data.schemeId) ? this.data.schemeId : defaultScheme ? Number(defaultScheme.id) : null;
    this.setData({ schemes: schemes.map(scheme => ({
      ...scheme, operationText: (scheme.operations || []).map(op => display.operationTitle(op.stage_name, op.operation_name)).join(' → '),
    })), schemeId });
    if (!this.data.operation.id && this.data.station === 'pack' && !this.data.detail.completed) this.showScheme(schemeId);
  },
  selectedPackingLines() {
    const selected = this.data.readyLines.filter(line => this.data.lineIds.includes(line.shipment_line_id));
    const mainLines = selected.filter(line => !line.can_mix_without_scheme);
    return mainLines.length ? mainLines : selected.filter(line => (line.schemes || []).length > 0);
  },
  chooseScheme(event) {
    if (!this.data.busy && !this.data.pending) this.showScheme(Number(event.currentTarget.dataset.id));
  },
  showScheme(schemeId) {
    const scheme = this.data.schemes.find(row => Number(row.id) === schemeId);
    const first = scheme?.operations?.[0];
    const stationName = first?.operation_name || (this.data.lineIds.length ? display.stationName('pack') : this.data.detail.operationName);
    const next = scheme ? display.nextStep(scheme.next_step) : this.data.lineIds.length ? null : this.data.detail.next;
    this.setData({ stationName, schemeId, 'detail.flowNext': next?.text || '', 'detail.flowTarget': next?.flowText || '',
      'detail.operationTitle': display.operationTitle(first?.stage_name || this.data.detail.stageName, stationName) });
    wx.setNavigationBarTitle({ title: stationName });
  },
  toggleDispatchItem(event) {
    if (this.data.busy || this.data.pending) return;
    const field = event.currentTarget.dataset.kind === 'line' ? 'directIds' : 'packageIds'; const id = Number(event.currentTarget.dataset.id);
    this.setData({ [field]: this.data[field].includes(id) ? this.data[field].filter(x => x !== id) : this.data[field].concat(id) }); this.syncDispatchSelection();
  },
  dispatchCodeInput(event) { this.setData({ dispatchCode: event.detail.value }); },
  scanDispatch() {
    if (this.data.busy || this.data.pending || this.data.detail.completed) return;
    this.scanCode(code => { this.setData({ dispatchCode: code }); this.verifyDispatch(); });
  },
  verifyDispatch() {
    const { busy, pending, loading, detail, dispatchCode, dispatchChoices, dispatchReview } = this.data;
    if (busy || pending || loading || detail.completed || dispatchChoices.length || dispatchReview) return;
    const raw = dispatchCode.trim();
    const prefix = /^ERP:(PKG|SN|ITEM|BATCH):/.exec(raw);
    const parsedSerial = prefix && prefix[1] !== 'SN' ? '' : parseSerial(raw);
    const kind = prefix ? prefix[1] : parsedSerial && parsedSerial !== raw ? 'SN' : '';
    const code = kind === 'SN' ? parsedSerial : prefix ? raw.slice(prefix[0].length) : raw;
    if (!code) return this.setData({ operationError: '请扫描或输入待核对的条码' });
    // 带类型的码不跨类型兜底。裸码撞号时，不能用已核对状态推断它属于另一个包裹或另一台设备。
    const packages = detail.ready_packages.filter(row => ((!kind || kind === 'PKG') && row.package_no === code)
      || ((!kind || kind === 'SN') && (row.serial_nos || []).includes(code)));
    const serials = detail.direct_lines.filter(row => (!kind || kind === 'SN') && (row.serial_nos || []).includes(code));
    const goods = detail.direct_lines.filter(row => ((!kind || kind === 'ITEM') && row.item_code === code)
      || ((!kind || kind === 'BATCH') && row.batch_no === code));
    const repeatedInPackage = (!kind || kind === 'SN') && packages.some(row =>
      row.delivery_lines.filter(line => line.serial_nos.includes(code)).length > 1);
    if (repeatedInPackage || packages.length + serials.length > 1 || ((packages.length || serials.length) && goods.some(row => !serials.includes(row)))) {
      return this.setData({ operationError: '条码对应多个包裹或设备，请核对类型并扫描带前缀的条码' });
    }
    const lines = serials.length ? serials : goods;
    if (!packages.length && !lines.length) return this.setData({ operationError: '所扫条码不属于本单待发包裹或直发明细' });
    const remaining = lines.filter(row => !row.verified);
    if (!remaining.length && !packages.some(row => !row.verified)) {
      this.setData({ dispatchCode: '', operationError: '' });
      return wx.showToast({ title: '该条码已核对', icon: 'none' });
    }
    if (remaining.length > 1) {
      return this.setData({ dispatchChoices: remaining.map(row => Object.assign({}, row, { checked: false })), dispatchChoiceCount: 0, operationError: '' });
    }
    this.markDispatchVerified(packages, remaining);
  },
  toggleDispatchChoice(event) {
    const id = Number(event.currentTarget.dataset.id);
    const rows = this.data.dispatchChoices.map(row => row.shipment_line_id === id ? Object.assign({}, row, { checked: !row.checked }) : row);
    this.setData({ dispatchChoices: rows, dispatchChoiceCount: rows.filter(row => row.checked).length });
  },
  closeDispatchChoices() { this.setData({ dispatchChoices: [], dispatchChoiceCount: 0 }); },
  confirmDispatchChoices() {
    if (this.data.busy || this.data.pending || this.data.loading) return;
    const ids = this.data.dispatchChoices.filter(row => row.checked).map(row => row.shipment_line_id);
    const lines = this.data.detail.direct_lines.filter(row => !row.verified && ids.includes(row.shipment_line_id));
    if (!lines.length || lines.length !== ids.length) return;
    this.markDispatchVerified([], lines);
  },
  markDispatchVerified(packages, lines) {
    this.setData({
      packageIds: Array.from(new Set(this.data.packageIds.concat(packages.map(row => row.id)))),
      directIds: Array.from(new Set(this.data.directIds.concat(lines.map(row => row.shipment_line_id)))),
      'detail.ready_packages': this.data.detail.ready_packages.map(row => Object.assign({}, row, { verified: row.verified || packages.includes(row) })),
      'detail.direct_lines': this.data.detail.direct_lines.map(row => Object.assign({}, row, { verified: row.verified || lines.includes(row) })),
      dispatchCode: '', operationError: '', dispatchChoices: [], dispatchChoiceCount: 0,
    });
    this.syncDispatchSelection();
  },
  chooseDispatchMode(event) { if (!this.data.busy && !this.data.pending) this.setData({ dispatchMode: event.currentTarget.dataset.mode }); },
  dispatchInput(event) { if (['carrierName', 'trackingNo'].includes(event.currentTarget.dataset.field)) this.setData({ [event.currentTarget.dataset.field]: event.detail.value }); },
  scanTracking() { this.scanCode(code => this.setData({ trackingNo: code })); },
  syncDispatchSelection() {
    if (this.data.station !== 'dispatch' || !this.data.detail) return;
    const me = Number((wx.getStorageSync('erp_user') || {}).legacy_id || 0);
    const selectedOps = ((this.data.detail.loading_labor || {}).operations || []).filter(op => this.data.packageIds.includes(op.package_id));
    const canPeople = this.data.canExecute && this.data.detail.editable && selectedOps.every(op => !op.owner_id || op.owner_id === me);
    this.setData({ 'detail.canPeople': canPeople });
    this.setData({ 'detail.ready_packages': this.data.detail.ready_packages.map(p => Object.assign({}, p, { selected: this.data.packageIds.includes(p.id) })), 'detail.direct_lines': this.data.detail.direct_lines.map(line => Object.assign({}, line, { selected: this.data.directIds.includes(line.shipment_line_id) })) });
  },
  validTab(tab, detail = this.data.detail) {
    return tab === 'docs' || (tab === 'materials' && detail?.hasMaterials) ? tab : 'work';
  },
  switchDetailTab(event) {
    const detailTab = this.validTab(event.currentTarget.dataset.tab);
    if (this.data.mediaBusy || detailTab === this.data.detailTab) return;
    this.setData({ detailTab }, () => wx.pageScrollTo({ selector: '.station-tab-anchor', duration: 160 }));
  },
  back: view.back,
  stop() {},
}));
