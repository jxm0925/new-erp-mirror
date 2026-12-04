const packing = require('../../../services/packing');
const view = require('../../../utils/warehouse-page');
const shipmentLabels = require('../../../utils/warehouse-document').labels;
const materialUsage = require('../../../utils/packing-material-usage');
const statusLabels = { READY: '待作业', WAITING: '等待前序', IN_PROGRESS: '作业中', WAIT_QUALITY: '待质检', COMPLETED: '已完成', CANCELLED: '已取消' };
const statusTags = { READY: 'blue', WAITING: 'gray', IN_PROGRESS: 'amber', WAIT_QUALITY: 'purple', COMPLETED: 'green', CANCELLED: 'gray' };
const outboundLabels = { pending: '待库管审核', approved: '审核通过', rejected: '已驳回', posted: '已出库', withdrawn: '已撤回' };
const outboundTags = { pending: 'amber', approved: 'green', rejected: 'red', posted: 'green', withdrawn: 'gray' };
const clone = value => JSON.parse(JSON.stringify(value));
const pad = n => (n < 10 ? '0' : '') + n;
function clock(seconds) {
  const s = Math.max(0, Math.floor(seconds));
  return `${pad(Math.floor(s / 3600))}:${pad(Math.floor(s % 3600 / 60))}:${pad(s % 60)}`;
}
function minutesText(m) {
  const v = Number(m || 0);
  return v >= 60 ? `${Math.floor(v / 60)}时${Math.round(v % 60)}分` : `${Math.round(v)}分`;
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
const display = require('../../../utils/production-display');
const request = require('../../../utils/erp-request');
const { getErpApiBaseUrl } = require('../../../config/erp');
Page({
  data: {
    station: "", stationName: "", id: 0, detail: null, canExecute: false, stationPending: false,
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
    dispatchOpen: false, dispatchMode: 'dispatch', carrierName: '', trackingNo: '', dispatchError: '', dispatchCode: '',
    dispatchRows: [], dispatchSelected: {}, dispatchSelectedRows: [], dispatchPackageCount: 0,
    dispatchPage: 1, dispatchLast: 1, dispatchLoading: false, dispatchVersion: 0, dispatchShipmentNo: '',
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
    const waterInspection = Boolean(row.shipment_operation_type === 'water_test' && ownerOnly
      && can('sales_order.shipment.packing.quality') && (actions.complete || actions.inspect));
    const repairRows = (row.serial_results || []).filter(serial => serial.repair && serial.repair.state !== 'returned');
    const specText = contents.map(c => buildSpecText(c)).filter(Boolean).filter((v, i, a) => a.indexOf(v) === i).join('、');
    const outbound = row.outbound || {};
    const outboundMaterials = describeOutbound(outbound.materials);
    actions.materials = Boolean(actions.materials && !['pending', 'approved'].includes(outboundMaterials?.status));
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
      myMinutesText: minutesText(my.closed_minutes) + (my.timing ? '+' : ''), totalMinutesText: minutesText(row.labor && row.labor.closed_minutes),
      changedText: ((info && info.changed) || []).map(c => c.label).join('、'),
      repairRows, repairCount: repairRows.length,
      participants: (row.participants || []).map(person => Object.assign({}, person, { minutesText: minutesText(person.actual_labor_minutes) })),
      sessionRows: (((row.labor || {}).sessions || {}).data || []).map(session => Object.assign({}, session, {
        timeText: hm(session.started_at) + (session.ended_at ? ' ~ ' + hm(session.ended_at).slice(6) : ' 起'),
        minutesText: session.ended_at ? minutesText(session.actual_labor_minutes) : '计时中' })),
      material_requirements: (row.material_requirements || []).map(req => Object.assign({}, req, {
        specText: buildSpecText(req),
        qtyText: view.quantity(req.required_base_qty),
      })),
      is_public_snapshot: row.is_public_snapshot === true || row.is_public_snapshot === 1 || row.is_public_snapshot === '1',
      qtyText: view.quantity(row.planned_base_qty), allowed_actions: actions, waterInspection,
      salesOrderNo: (info && info.sales_order_no) || row.sales_order_no || '',
      salespersonName: (info && info.salesperson_name) || row.salesperson_name || '',
      customerName: (info && info.customer_name) || row.customer_name || '',
      dueText: info && info.required_delivery_date ? String(info.required_delivery_date).slice(5, 10) : '',
      docsCount: ((row.workshop_reference && ((row.workshop_reference.drawings || []).length + (row.workshop_reference.notes || []).length)) || 0) + (info ? 1 : 0),
      materialsTabCount: (row.material_requirements || []).length || (row.materials || []).length,
      selectableSerialCount: (row.serial_results || []).filter(serial => Boolean(serial.allowed_actions && (serial.allowed_actions.complete || serial.allowed_actions.inspect))).length,
      allSerialsSelected: (row.serial_results || []).some(serial => Boolean(serial.allowed_actions && (serial.allowed_actions.complete || serial.allowed_actions.inspect)))
        && (row.serial_results || []).filter(serial => Boolean(serial.allowed_actions && (serial.allowed_actions.complete || serial.allowed_actions.inspect))).every(serial => this.data.operationSerialIds.includes(serial.inventory_serial_id)),
      serialResults: (row.serial_results || []).map(serial => Object.assign({}, serial, {
        can_repair_return: Boolean(serial.allowed_actions?.repair_return && (can('sales_order.shipment.packing.execute') || can('sales_order.shipment.packing.quality') || can('sales_order.shipment.post'))),
        allowed_actions: Object.assign({}, serial.allowed_actions, { inspect: Boolean(serial.allowed_actions?.inspect && can('sales_order.shipment.packing.quality')) }),
        selected: this.data.operationSerialIds.includes(serial.inventory_serial_id),
        canSelect: Boolean(serial.line_status === 'prepared' && ['ready', 'wait_quality'].includes(serial.status) && (can('sales_order.shipment.packing.execute') || can('sales_order.shipment.packing.quality'))),
        statusLabel: serial.line_status === 'repair' ? '返修中' : (({ waiting: '等待前序', ready: '待作业', completed: '已完成', wait_quality: '待检验', failed: '不合格' })[serial.status] || serial.status),
        tag: serial.line_status === 'repair' ? 'red' : (({ ready: 'blue', completed: 'green', wait_quality: 'purple', failed: 'red' })[serial.status] || 'gray'),
      })),
      materials: (row.materials || []).map(material => {
        const usage = material.usage_snapshot || {}; const labels = { length_mm: '长', width_mm: '宽', thickness_mm: '厚' };
        return Object.assign({}, material, {
          specText: buildSpecText(material),
          usageText: Object.keys(labels).filter(axis => usage.dimensions && usage.dimensions[axis] !== undefined && usage.dimensions[axis] !== null)
            .map(axis => labels[axis] + ' ' + usage.dimensions[axis] + ' mm').join(' / ') || (usage.area_usage ? '木板 ' + usage.area_usage.board_length_mm + '×' + usage.area_usage.board_width_mm + ' mm：用料 ' + usage.area_usage.used_area_m2 + ' m²，' + (usage.area_usage.remnant === 'loss' ? '损耗 ' + usage.area_usage.loss_area_m2 + ' m²' : '余板回库') : ''),
          usageRemark: usage.remark || '',
        });
      }),
      contents: (row.contents || []).map(content => Object.assign({}, content, {
        specText: buildSpecText(content),
        qtyText: view.quantity(content.base_qty),
        serialText: (content.serial_nos || []).join('、'),
      })) });
  },
  onLoad(options = {}) {
    this.peopleSelected = {}; this.materialSelected = {}; this.identitySelected = {};
    const station = options.station || 'water_test';
    this.selectedOperationId = Number(options.operation_id || 0);
    this.setData({ station, id: Number(options.id), canExecute: display.stationExecute(station), canQuality: view.permissions()('sales_order.shipment.packing.quality'),
      stationName: ({ pick: '拣配', water_test: '试水', pack: '打包', dispatch: '装车' })[station] || '发货' });
    wx.setNavigationBarTitle({ title: station === 'dispatch' ? '发运' : this.data.stationName });
    this.load();
  },
  onShow() {
    this.hidden = false;
    if (this.mediaReturning || view.resumingScan(this) || this.scanReturning) { this.mediaReturning = false; this.scanReturning = false; this.startClock(); return; }
    if (this.data.detail) this.load();
  },
  onHide() { this.hidden = true; this.stopClock(); if (this.mediaActive || this.data.mediaBusy) this.mediaReturning = true; },
  onUnload() { this.sequence = (this.sequence || 0) + 1; this.invalidateSelectors(); this.stopClock(); },
  onPullDownRefresh() { if (this.data.busy || this.data.mediaBusy) return wx.stopPullDownRefresh(); this.load().finally(() => wx.stopPullDownRefresh()); },
  invalidateSelectors() { ['peopleSequence', 'materialSequence', 'identitySequence', 'reworkSequence', 'replacementSequence'].forEach(key => { this[key] = (this[key] || 0) + 1; }); },
  mediaActivity(event) { this.mediaActive = event.detail.active; },
  workMediaChanged(event) { this.setData({ workMedia: event.detail.value }); },
  load() {
    const sequence = this.sequence = (this.sequence || 0) + 1;
    this.setData({ loading: true, error: '', operationError: '' });
    if (!display.stations().some(s => s.key === this.data.station) || !this.data.id) {
      this.setData({ loading: false, error: '工位不存在或当前账号无查看权限' }); return Promise.resolve();
    }
    return packing.workstationDetail(this.data.station, this.data.id).then(async response => {
      if (sequence !== this.sequence) return;
      const row = response.data || response;
      // 历史包裹深链仍可回看，但不能拿别单作业替换当前详情。
      if (this.data.station === 'pack' && !this.data.creatingPackage && this.selectedOperationId && !(row.active_packing_operations || []).some(op => op.id === this.selectedOperationId)) {
        const old = await packing.operation(this.selectedOperationId);
        if (sequence !== this.sequence) return;
        const op = old.data || old;
        if (Number(op.shipment_id) === Number(row.shipment_id) && op.shipment_operation_type === 'packing') row.history_operation = op;
      }
      this.applyDetail(row);
    }).catch(error => { if (sequence === this.sequence) this.setData({ loading: false, error: view.errorText(error) }); });
  },
  applyDetail(raw) {
    this.rawDetail = raw;
    const station = this.data.station;
    const detail = display.stationRow(raw, station);
    // 扫码核货仅在本页保留；刷新后只保留仍在本单待发范围内的核对标记。
    const previous = this.data.detail || {};
    detail.ready_packages = (raw.ready_packages || []).map(row => Object.assign({}, row, { verified: (previous.ready_packages || []).some(old => old.id === row.id && old.verified) }));
    detail.direct_lines = (raw.direct_lines || []).map(row => Object.assign({}, row, { verified: (previous.direct_lines || []).some(old => old.shipment_line_id === row.shipment_line_id && old.verified) }));
    const ops = raw.active_packing_operations || [];
    const chosen = this.data.creatingPackage ? null : ops.find(op => op.id === this.selectedOperationId) || raw.history_operation
      || ops.find(op => op.my && op.my.timing) || ops.find(op => op.my && op.my.is_participant) || ops[0];
    const operation = station === 'water_test' ? this.decorate(raw) : (station === 'pack' && chosen ? this.decorate(chosen) : { allowed_actions: {}, contents: [], media: [], serialResults: [], my: {} });
    const labor = station === 'pick' ? raw.pick_task : (station === 'dispatch' ? raw.loading_labor : operation);
    detail.my = labor && labor.my || {};
    detail.participants = (labor && labor.participants || []).filter(p => p.is_active !== false);
    detail.ownerId = labor && labor.owner_legacy_id || (detail.participants.find(p => p.role === 'OWNER') || {}).employee_legacy_id || 0;
    detail.order_info = display.orderInfo(operation.order_info || raw.order_info);
    const notice = display.notices(detail.order_info, operation.operation_notes || raw.operation_notes || {}, detail.operationName,
      station === 'water_test' && detail.order_info ? detail.order_info.config_summary : '');
    detail.changes = notice.changes; detail.notice = notice.mustKnow;
    if (station === 'pack' && operation.id) detail.title = operation.contents.map(item => (item.product_name || item.item_name) + ' × ' + item.qtyText).join(' + ');
    detail.completed = station === 'pick' ? ['COMPLETED', 'CANCELLED'].includes((raw.pick_task || {}).status)
      : station === 'water_test' ? ['COMPLETED', 'CANCELLED'].includes(operation.status)
      : station === 'pack' ? Boolean(operation.id && ['COMPLETED', 'CANCELLED'].includes(operation.status)) : !(raw.ready_packages || []).length && !(raw.direct_lines || []).length;
    detail.canStart = this.data.canExecute && !detail.completed && !detail.my.timing
      && (station === 'water_test' || station === 'pack' && operation.id ? Boolean(operation.allowed_actions && operation.allowed_actions.start) : true);
    if (station === 'dispatch' && raw.loading_labor && raw.loading_labor.can_start === false && !(raw.direct_lines || []).length) detail.canStart = false;
    if (detail.routeBlockedOnly) detail.canStart = false;
    detail.canPeople = this.data.canExecute && !detail.completed && (!detail.ownerId || detail.my.role === 'OWNER');
    detail.canPause = Boolean(detail.my.timing && this.data.canExecute);
    detail.savedMedia = station === 'dispatch' ? raw.loading_labor && raw.loading_labor.media || [] : operation.media || [];
    const firstLoad = !this.data.detail;
    const chosenIds = firstLoad ? [] : this.data.lineIds;
    const readyLines = (raw.ready_lines || []).map(line => Object.assign({}, line, {
      qtyText: view.quantity(line.base_qty), serialText: (line.serial_nos || []).join('、'), selected: chosenIds.includes(line.shipment_line_id),
    }));
    const lineIds = readyLines.filter(line => line.selected).map(line => line.shipment_line_id);
    const selectedPackages = this.selectedPackageIds || this.data.packageIds;
    const packageIds = (raw.ready_packages || []).filter(p => selectedPackages.includes(p.id)).map(p => p.id);
    this.selectedPackageIds = null;
    const directIds = (raw.direct_lines || []).filter(line => this.data.directIds.includes(line.shipment_line_id)).map(line => line.shipment_line_id);
    const defaultLocation = (raw.staging_locations || []).find(l => Number(l.id) === Number(raw.default_staging_location_id));
    const staging = this.data.staging.location_id ? this.data.staging : defaultLocation ? { location_id: defaultLocation.id, label: defaultLocation.label } : {};
    const canReturn = view.permissions()('sales_order.shipment.post');
    if (operation.serialResults) {
      operation.serialResults = operation.serialResults.map(serial => Object.assign({}, serial, { canReplace: canReturn && serial.line_status === 'repair' }));
      const selectable = operation.serialResults.filter(serial => serial.canSelect);
      operation.selectableSerialCount = selectable.length;
      operation.allSerialsSelected = selectable.length > 0 && selectable.every(serial => this.data.operationSerialIds.includes(serial.inventory_serial_id));
    }
    const companions = detail.participants.filter(p => p.role === 'COLLABORATOR').map(p => ({ legacy_id: p.employee_legacy_id, nickname: p.name }));
    this.setData({ detail, operation, shipmentId: raw.shipment_id, loading: false, readyLines, lineIds, packageIds, directIds, staging,
      activeOperations: ops.map(op => ({ id: op.id, package_no: op.package_no, operation_name: op.operation_name, timing: Boolean(op.my && op.my.timing) })),
      selectedOperationId: operation.id || 0,
      companions: detail.my.is_participant || firstLoad ? companions : this.data.companions,
      pending: Boolean(operation.id && packing.pending(operation.id)) || Boolean(this.pendingStation()),
      stationPending: Boolean(this.pendingStation()),
      pickedSerials: (this.data.pickedSerials || []).filter(sn => (raw.serial_nos || []).length ? raw.serial_nos.includes(sn)
        : (raw.requires_serial_scan || raw.serial_tracking_mode === 'optional') && (!(raw.candidate_serials || []).length || raw.candidate_serials.some(serial => serial.serial_no === sn))),
    });
    this.updateSchemes(); this.syncDispatchSelection(); this.startClock();
    if (firstLoad && station === 'dispatch') this.setData({ carrierName: raw.carrier_name || '', trackingNo: raw.tracking_no || '' });
  },
  chooseActiveOperation(event) {
    if (this.data.busy || this.data.pending) return;
    this.selectedOperationId = Number(event.currentTarget.dataset.id) || 0;
    this.setData({ operationSerialIds: [], workMedia: [], operation: {}, creatingPackage: false }); this.load();
  },
  newPackage() {
    if (this.data.busy || this.data.pending || this.data.detail.my.timing) return;
    this.selectedOperationId = 0;
    this.setData({ operation: {}, selectedOperationId: 0, creatingPackage: true, workMedia: [] });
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
  callPhone(event) { const phone = event.currentTarget.dataset.phone; if (phone) wx.makePhoneCall({ phoneNumber: String(phone) }); },
  storageKey() {
    const user = wx.getStorageSync('erp_user') || {};
    return 'erp_station_pending:' + encodeURIComponent(getErpApiBaseUrl()) + ':' + (user.legacy_id || user.id || 0) + ':' + this.data.station + ':' + this.data.id;
  },
  pendingStation() { return wx.getStorageSync(this.storageKey()) || null; },
  async stationCommand(method, payload, finish = false) {
    if (this.data.busy) return false;
    const key = this.storageKey();
    const job = this.pendingStation() || { method, payload: Object.assign({}, payload, { client_command_id: request.createClientCommandId('station') }), finish };
    const methods = ['startPickTask', 'pausePickTask', 'pickTaskCollaborators', 'pickAndStage', 'startWorkstationPacking', 'startWorkstationLoading', 'pauseWorkstationLoading', 'loadingCollaborators', 'dispatchWorkstation', 'replaceSerial'];
    if (!methods.includes(job.method)) { this.setData({ operationError: '原操作无法识别，请重新登录后核对' }); return false; }
    // 未确认结果的写入固定原参数与命令号，重试时不能变成另一张单或另一批设备。
    wx.setStorageSync(key, job);
    this.setData({ busy: true, operationError: '' });
    try {
      const response = job.method === 'pickAndStage' ? await packing.pickAndStage(job.payload)
        : job.method === 'replaceSerial' ? await packing.replaceSerial(this.data.shipmentId, job.payload.shipment_line_id, job.payload)
        : await packing[job.method](this.data.station === 'pick' ? this.data.detail.pick_task_id : this.data.shipmentId, job.payload);
      if (key !== this.storageKey()) throw new Error('登录账号已变化，请重新打开当前单据');
      wx.removeStorageSync(key);
      const result = response.data || response;
      if (result.operation_id && this.data.station === 'pack') { this.selectedOperationId = result.operation_id; this.setData({ creatingPackage: false }); }
      if (result.selected_package_ids) this.selectedPackageIds = result.selected_package_ids;
      this.setData({ pending: false, stationPending: false, peopleOpen: false, replacementOpen: false, workMedia: job.method === 'dispatchWorkstation' ? [] : this.data.workMedia });
      wx.showToast({ title: response.message || '操作已完成', icon: 'none' });
      if (job.finish) this.returnToList(); else await this.load();
      return true;
    } catch (error) {
      if ([422, 409].includes(error.statusCode) && !['idempotency_hash_conflict', 'command_processing'].includes(error.errorCode)) wx.removeStorageSync(key);
      this.setData({ operationError: view.errorText(error), peopleError: view.errorText(error), replacementError: view.errorText(error), pending: Boolean(wx.getStorageSync(key)), stationPending: Boolean(wx.getStorageSync(key)) });
      return false;
    } finally { this.setData({ busy: false }); }
  },
  returnToList() {
    if (getCurrentPages().length > 1) wx.navigateBack();
    else wx.redirectTo({ url: '/pages/production/shipment-packing/index?station=' + this.data.station });
  },
  recover() { const job = this.pendingStation(); return job ? this.stationCommand(job.method, job.payload, job.finish) : this.execute('recover'); },
  execute(action, payload) {
    if (this.data.busy || !this.data.operation.id) return Promise.resolve(false);
    const op = this.data.operation;
    const original = packing.pending(op.id);
    const effectiveAction = original && original.payload ? original.payload.action : action;
    this.setData({ busy: true, operationError: '' });
    return packing.action(op.id, Object.assign({ action, expected_version: op.business_version }, payload || {})).then(() => {
      this.setData({ pending: false, peopleOpen: false, materialsOpen: false, identityOpen: false, inspectionOpen: false, operationSerialIds: ['complete', 'inspect'].includes(effectiveAction) ? [] : this.data.operationSerialIds, workMedia: ['complete', 'inspect'].includes(effectiveAction) ? [] : this.data.workMedia });
      wx.showToast({ title: '操作已完成', icon: 'none' });
      return this.load().then(() => true);
    }).catch(error => {
      const message = view.errorText(error);
      this.setData({ operationError: message, materialError: message, peopleError: message, inspectionError: message, pending: Boolean(error.pendingCommand) }); return false;
    }).finally(() => this.setData({ busy: false }));
  },
  runAction(event) { return this.execute(event.currentTarget.dataset.action); },
  companionIds() {
    const me = Number((wx.getStorageSync('erp_user') || {}).legacy_id || 0);
    return this.data.companions.map(p => Number(p.legacy_id)).filter(id => id && id !== me && id !== this.data.detail.ownerId);
  },
  startStation() {
    if (this.data.busy || this.data.mediaBusy) return;
    if (this.data.pending) return this.recover();
    if (!this.data.detail.canStart) return;
    const { station, detail, operation } = this.data;
    const companion_employee_ids = detail.canPeople ? this.companionIds() : [];
    if (station === 'pick') return this.stationCommand('startPickTask', { companion_employee_ids });
    if (station === 'water_test' || station === 'pack' && operation.id) return this.execute('start');
    if (station === 'pack') {
      if (!this.data.lineIds.length) return this.setData({ operationError: '请选择装进包裹的商品' });
      if (!this.data.schemes.length || this.data.schemeId === null) return this.setData({ operationError: '请选择这些商品共同适用的包装方案' });
      const payload = { expected_version: detail.business_version, shipment_line_ids: this.data.lineIds, companion_employee_ids };
      if (this.data.schemeId) payload.packaging_scheme_id = this.data.schemeId;
      return this.stationCommand('startWorkstationPacking', payload);
    }
    if (!this.data.packageIds.length && !this.data.directIds.length) return this.setData({ operationError: '请选择本次装车的包裹或直发明细' });
    view.modal(this, { title: '开始装车', content: '请核对所选包裹、设备编号及随货物品已全部拿齐。确认后开始记录本人工时。', confirmText: '已核对，开始装车',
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
    if (!this.data.canExecute && !(station === 'water_test' && this.data.canQuality)) return;
    if (detail.routeBlockedOnly) return this.setData({ operationError: '本单暂无可作业明细，请先配置发货工艺路线' });
    if (station === 'water_test') return this.passWater();
    if (station === 'pack') {
      if (!operation.allowed_actions.complete) return;
      const payload = { completed_base_qty: operation.planned_base_qty, media: this.data.workMedia };
      if (operation.serial_results && operation.serial_results.length) {
        const completable = operation.serial_results.filter(serial => serial.allowed_actions && serial.allowed_actions.complete).map(serial => serial.inventory_serial_id);
        const selected = this.data.operationSerialIds.filter(id => completable.includes(id));
        payload.inventory_serial_ids = selected.length ? selected : completable;
      }
      return view.modal(this, { title: '完成打包', content: '确认本包裹内容、包装材料和齐套核对均已完成？', confirmText: '完成打包',
        success: result => { if (result.confirm) this.execute('complete', payload); } });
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
      return this.stationCommand('pickAndStage', payload, true);
    }
    if (!this.data.canExecute) return;
    if (!detail.order_info || !detail.order_info.funding_ready) return this.setData({ operationError: '财务放行后才能确认发运' });
    if (!this.data.packageIds.length && !this.data.directIds.length) return this.setData({ operationError: '请选择本次实际发运的物品' });
    if (detail.my.active_package_id && !this.data.packageIds.includes(detail.my.active_package_id)) return this.setData({ operationError: '本次发运须包含本人正在装车的包裹；如需改发其他包裹，请先暂停计时' });
    const payload = { expected_version: detail.business_version, package_ids: this.data.packageIds, shipment_line_ids: this.data.directIds,
      delivery_mode: this.data.dispatchMode, companion_employee_ids: detail.canPeople ? this.companionIds() : [], media: this.data.workMedia };
    if (payload.delivery_mode === 'dispatch') Object.assign(payload, { carrier_name: this.data.carrierName.trim(), tracking_no: this.data.trackingNo.trim() });
    view.modal(this, { title: payload.delivery_mode === 'pickup' ? '确认客户提货' : '确认发运',
      content: '本次 ' + this.data.packageIds.length + ' 个包裹、' + this.data.directIds.length + ' 项直发明细。确认货物已实际交付后，将正式扣减库存并结束计时。',
      confirmText: '确认已交付', success: result => { if (result.confirm) this.stationCommand('dispatchWorkstation', payload, true); } });
  },
  passWater() {
    const op = this.data.operation;
    if (op.waterInspection || op.allowed_actions.inspect) {
      const ids = this.actionSerials('inspect'); if (ids === false) return;
      const payload = { result: 'passed', media: this.data.workMedia };
      if (ids) payload.inventory_serial_ids = ids;
      if (op.waterInspection) payload.complete_before_inspect = true;
      return this.execute('inspect', payload);
    }
    if (!op.allowed_actions.complete) return;
    const ids = this.actionSerials('complete'); if (ids === false) return;
    return this.execute('complete', Object.assign({ media: this.data.workMedia, completed_base_qty: ids ? ids.length : op.planned_base_qty }, ids ? { inventory_serial_ids: ids } : {}));
  },
  scanCode(callback) {
    this.scanReturning = true;
    wx.scanCode({ success: result => callback(String(result.result || '').trim()), fail: error => { if (!String(error.errMsg || '').includes('cancel')) wx.showToast({ title: '扫码失败，请重试', icon: 'none' }); } });
  },
  scanWater() { if (this.data.busy || this.data.pending) return; this.scanCode(code => {
    const sn = code.startsWith('ERP:SN:') ? code.slice(7) : code;
    const row = (this.data.operation.serialResults || []).find(s => s.serial_no === sn && s.canSelect);
    if (!row) return this.setData({ operationError: '该设备不在本次可试水范围内' });
    if (!this.data.operationSerialIds.includes(row.inventory_serial_id)) this.toggleSerial({ currentTarget: { dataset: { id: row.inventory_serial_id } } });
  }); },
  pickInput(event) { this.setData({ pickCode: event.detail.value }); },
  pickQtyInput(event) { this.setData({ pickQty: event.detail.value }); },
  scanPick() { if (this.data.busy || this.data.pending) return; this.scanCode(code => { this.setData({ pickCode: code }); this.verifyPick(); }); },
  verifyPick() {
    if (this.data.busy || this.data.pending || this.data.detail.completed) return;
    const detail = this.data.detail;
    const code = this.data.pickCode.trim().replace(/^ERP:(SN|ITEM):/, '');
    const serials = detail.serial_nos || [];
    const candidates = detail.candidate_serials || [];
    const candidateMatch = candidates.some(serial => serial.serial_no === code);
    if (serials.length || detail.requires_serial_scan || detail.serial_tracking_mode === 'optional' && candidateMatch) {
      if (!code || (serials.length ? !serials.includes(code) : candidates.length && !candidateMatch)) return this.setData({ operationError: '该序列号不属于本次可用拣配设备' });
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
  stagingChosen(event) { this.setData({ staging: Object.assign({}, event.detail, { label: event.detail.warehouse_name + ' · ' + event.detail.location_name }), stagingOpen: false }); },
  chooseStaging(event) { const row = (this.data.detail.staging_locations || [])[Number(event.detail.value)]; if (row) this.setData({ staging: { location_id: row.id, label: row.label } }); },
  scanStaging() { if (this.data.busy || this.data.pending || this.data.detail.completed) return; this.scanCode(code => {
    const match = (this.data.detail.staging_locations || []).find(l => l.location_code === code.replace(/^ERP:LOC:/, ''));
    if (match) this.setData({ staging: { location_id: match.id, label: match.label } });
    else { this.setData({ stagingOpen: true }); wx.showToast({ title: '请选择或在库位选择中扫码', icon: 'none' }); }
  }); },
  toggleLine(event) {
    if (this.data.busy || this.data.pending) return;
    const id = Number(event.currentTarget.dataset.id);
    if (!this.data.readyLines.some(line => line.shipment_line_id === id)) return;
    const ids = this.data.lineIds.includes(id) ? this.data.lineIds.filter(x => x !== id) : this.data.lineIds.concat(id);
    this.setData({ lineIds: ids, readyLines: this.data.readyLines.map(line => Object.assign({}, line, { selected: ids.includes(line.shipment_line_id) })) }); this.updateSchemes();
  },
  selectAllLines() {
    if (this.data.busy || this.data.pending) return;
    const ids = this.data.lineIds.length === this.data.readyLines.length ? [] : this.data.readyLines.map(line => line.shipment_line_id);
    this.setData({ lineIds: ids, readyLines: this.data.readyLines.map(line => Object.assign({}, line, { selected: ids.includes(line.shipment_line_id) })) }); this.updateSchemes();
  },
  updateSchemes() {
    const lines = this.data.readyLines.filter(line => this.data.lineIds.includes(line.shipment_line_id));
    const schemes = lines.length ? (lines[0].schemes || []).filter(s => lines.every(line => (line.schemes || []).some(candidate => Number(candidate.id) === Number(s.id)))) : [];
    const schemeId = schemes.some(s => Number(s.id) === this.data.schemeId) ? this.data.schemeId : schemes.length === 1 ? Number(schemes[0].id) : null;
    this.setData({ schemes, schemeId });
  },
  chooseScheme(event) { if (!this.data.busy && !this.data.pending) this.setData({ schemeId: Number(event.currentTarget.dataset.id) }); },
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
    if (this.data.busy || this.data.pending || this.data.detail.completed) return;
    const code = this.data.dispatchCode.trim().replace(/^ERP:(PKG|SN|ITEM):/, '');
    const packages = this.data.detail.ready_packages.filter(row => code && (row.package_no === code || (row.serial_nos || []).includes(code)));
    const lines = this.data.detail.direct_lines.filter(row => code && ([row.item_code, row.batch_no].includes(code) || (row.serial_nos || []).includes(code)));
    if (!packages.length && !lines.length) return this.setData({ operationError: '所扫条码不属于本单待发包裹或直发明细' });
    this.setData({
      packageIds: Array.from(new Set(this.data.packageIds.concat(packages.map(row => row.id)))),
      directIds: Array.from(new Set(this.data.directIds.concat(lines.map(row => row.shipment_line_id)))),
      'detail.ready_packages': this.data.detail.ready_packages.map(row => Object.assign({}, row, { verified: row.verified || packages.includes(row) })),
      'detail.direct_lines': this.data.detail.direct_lines.map(row => Object.assign({}, row, { verified: row.verified || lines.includes(row) })),
      dispatchCode: '', operationError: '',
    });
    this.syncDispatchSelection();
  },
  chooseDispatchMode(event) { if (!this.data.busy && !this.data.pending) this.setData({ dispatchMode: event.currentTarget.dataset.mode }); },
  dispatchInput(event) { if (['carrierName', 'trackingNo'].includes(event.currentTarget.dataset.field)) this.setData({ [event.currentTarget.dataset.field]: event.detail.value }); },
  scanTracking() { this.scanCode(code => this.setData({ trackingNo: code })); },
  openPeople() {
    if (this.data.busy || this.data.pending || !this.data.detail.canPeople) return;
    this.peopleSelected = Object.fromEntries(this.data.companions.map(p => [p.legacy_id, p]));
    this.setData({ peopleOpen: true, peopleRows: [], peopleKeyword: '', peoplePage: 1, peopleLast: 1, departmentIndex: 0,
      selectedPeople: Object.values(this.peopleSelected), peopleError: '' }); this.loadPeople(true);
  },
  loadPeople(include) {
    const sequence = this.peopleSequence = (this.peopleSequence || 0) + 1;
    const opId = this.data.operation.id;
    const query = { keyword: this.data.peopleKeyword, page: this.data.peoplePage, per_page: 10 };
    const isOperation = Boolean(opId && ['water_test', 'pack'].includes(this.data.station));
    if (!isOperation) {
      query.shipment_id = this.data.shipmentId || (this.data.detail && this.data.detail.shipment_id) || undefined;
      if (this.data.station === 'pack') {
        if (this.data.lineIds.length) query.shipment_line_ids = this.data.lineIds;
        query.packaging_scheme_id = this.data.schemeId || undefined;
      } else if (this.data.station === 'dispatch') {
        if (this.data.packageIds.length) query.package_ids = this.data.packageIds;
        if (this.data.directIds.length) query.shipment_line_ids = this.data.directIds;
      }
    }
    const result = isOperation ? packing.people(opId, Object.assign(query, { department_id: this.data.departments[this.data.departmentIndex].id || undefined, include_departments: include ? 1 : undefined }))
      : packing.workstationPeople(Object.assign(query, { station: this.data.station }));
    return result.then(response => {
      if (sequence !== this.peopleSequence || !this.data.peopleOpen) return;
      const page = view.rows(response);
      this.setData({ peopleRows: page.rows.filter(p => Number(p.legacy_id) !== Number(this.data.detail.ownerId)).map(p => Object.assign({}, p, { selected: Boolean(this.peopleSelected[p.legacy_id]), avatarText: String(p.nickname || p.username || '工')[0] })),
        peoplePage: page.page, peopleLast: page.lastPage });
      if (response.departments) this.setData({ departments: [{ id: 0, name: '全部部门' }].concat(response.departments) });
    }).catch(error => { if (sequence === this.peopleSequence) this.setData({ peopleError: view.errorText(error) }); });
  },
  togglePerson(event) {
    if (this.data.busy || this.data.pending) return;
    const id = Number(event.currentTarget.dataset.id); const row = this.data.peopleRows.find(p => Number(p.legacy_id) === id) || this.peopleSelected[id];
    if (!row || id === Number(this.data.detail.ownerId)) return;
    if (this.peopleSelected[id]) delete this.peopleSelected[id]; else this.peopleSelected[id] = row;
    this.setData({ selectedPeople: Object.values(this.peopleSelected), peopleRows: this.data.peopleRows.map(p => Object.assign({}, p, { selected: Boolean(this.peopleSelected[p.legacy_id]) })) });
  },
  savePeople() {
    if (this.data.busy || this.data.pending) return;
    const ids = Object.keys(this.peopleSelected).map(Number);
    if (['water_test', 'pack'].includes(this.data.station) && this.data.operation.id) return this.execute('collaborators', { employee_legacy_ids: ids });
    if (this.data.station === 'pick' && this.data.detail.ownerId) return this.stationCommand('pickTaskCollaborators', { employee_legacy_ids: ids });
    if (this.data.station === 'dispatch' && this.data.detail.ownerId) {
      if (!this.data.packageIds.length) return this.setData({ peopleError: '请先勾选本次维护协同人的包裹' });
      return this.stationCommand('loadingCollaborators', { employee_legacy_ids: ids, package_ids: this.data.packageIds, expected_version: this.data.detail.business_version });
    }
    this.setData({ companions: Object.values(this.peopleSelected), peopleOpen: false });
  },
  syncDispatchSelection() {
    if (this.data.station !== 'dispatch' || !this.data.detail) return;
    const me = Number((wx.getStorageSync('erp_user') || {}).legacy_id || 0);
    const selectedOps = ((this.data.detail.loading_labor || {}).operations || []).filter(op => this.data.packageIds.includes(op.package_id));
    const canPeople = this.data.canExecute && !this.data.detail.completed && selectedOps.every(op => !op.owner_id || op.owner_id === me);
    this.setData({ 'detail.canPeople': canPeople });
    this.setData({ 'detail.ready_packages': this.data.detail.ready_packages.map(p => Object.assign({}, p, { selected: this.data.packageIds.includes(p.id) })), 'detail.direct_lines': this.data.detail.direct_lines.map(line => Object.assign({}, line, { selected: this.data.directIds.includes(line.shipment_line_id) })) });
  },
  toggleMaterialsSection() { this.setData({ showMaterials: !this.data.showMaterials }); },
  switchDetailTab(event) { const tab = event.currentTarget.dataset.tab; if (tab && tab !== this.data.detailTab) this.setData({ detailTab: tab }); },
  toggleAllSerials() {
    if (this.data.busy || this.data.pending) return;
    const rows = this.data.operation.serialResults || [];
    const selectable = rows.filter(row => row.canSelect);
    if (!selectable.length) return;
    const allSelected = selectable.every(row => this.data.operationSerialIds.includes(row.inventory_serial_id));
    const ids = allSelected ? [] : selectable.map(row => row.inventory_serial_id);
    this.setData({ operationSerialIds: ids, 'operation.allSerialsSelected': !allSelected, 'operation.serialResults': rows.map(row => Object.assign({}, row, { selected: ids.includes(row.inventory_serial_id) })) });
  },
  toggleSerial(event) {
    const id = Number(event.currentTarget.dataset.id);
    const serial = (this.data.operation.serialResults || []).find(row => row.inventory_serial_id === id);
    if (!serial || !serial.canSelect || this.data.busy || this.data.pending) return;
    const ids = this.data.operationSerialIds.includes(id) ? this.data.operationSerialIds.filter(x => x !== id) : this.data.operationSerialIds.concat([id]);
    const selectable = (this.data.operation.serialResults || []).filter(row => row.canSelect);
    this.setData({ operationSerialIds: ids, 'operation.allSerialsSelected': selectable.length > 0 && selectable.every(row => ids.includes(row.inventory_serial_id)), 'operation.serialResults': this.data.operation.serialResults.map(row => Object.assign({}, row, { selected: ids.includes(row.inventory_serial_id) })) });
  },
  openRepairReturn(event) {
    const lineId = Number(event.currentTarget.dataset.id);
    const serial = (this.data.operation.serialResults || []).find(row => row.shipment_line_id === lineId);
    if (!serial || !serial.can_repair_return || this.data.busy || this.data.pending) return;
    this.setData({ repairReturnOpen: true, repairReturnSerial: serial, repairReturnReason: '', repairReturnError: '', finishedLocator: {} });
  },
  closeRepairReturn() { if (!this.data.busy) this.setData({ repairReturnOpen: false }); },
  repairReturnInput(event) { this.setData({ repairReturnReason: event.detail.value }); },
  openFinishedLocator() { if (!this.data.busy) this.setData({ finishedLocatorOpen: true }); },
  chooseFinishedLocator(event) { this.setData({ finishedLocator: event.detail, finishedLocatorOpen: false }); },
  closeFinishedLocator() { this.setData({ finishedLocatorOpen: false }); },
  saveRepairReturn() {
    const op = this.data.operation; const serial = this.data.repairReturnSerial;
    if (this.data.busy || this.data.pending || !serial.can_repair_return || !serial.shipment_line_id) return;
    if (!this.data.finishedLocator.location_id) return this.setData({ repairReturnError: '请选择成品仓库和库位' });
    if (!String(this.data.repairReturnReason || '').trim()) return this.setData({ repairReturnError: '请填写返修合格说明' });
    this.setData({ busy: true, repairReturnError: '' });
    return packing.repairReturn(op.shipment_id, serial.shipment_line_id, { expected_version: op.shipment_version,
      finished_location_id: this.data.finishedLocator.location_id, reason: String(this.data.repairReturnReason).trim() }).then(response => {
      wx.showToast({ title: response.message || '已返回待发区，请重新试水', icon: 'none' });
      this.setData({ repairReturnOpen: false });
      return this.load();
    }).catch(error => this.setData({ repairReturnError: view.errorText(error) })).finally(() => this.setData({ busy: false }));
  },
  toggleKittingShortages() {
    if (this.data.busy || this.data.pending) return;
    this.setData({ showKittingShortages: !this.data.showKittingShortages, productShortages: {} });
  },
  kittingQuantity(event) {
    this.setData({ productShortages: Object.assign({}, this.data.productShortages, { [event.currentTarget.dataset.id]: event.detail.value }) });
  },
  requestProduct(event) {
    const op = this.data.operation;
    const id = Number(event.currentTarget.dataset.id);
    const row = (op.kitting?.products || []).find(item => item.content_id === id);
    const qty = Number(this.data.productShortages[id]);
    if (this.data.busy || this.data.pending || !op.kitting?.can_request_products || !row) return;
    if (!Number.isFinite(qty) || qty <= 0 || qty > Number(row.required_qty)) return wx.showToast({ title: '请填写实际缺少数量', icon: 'none' });
    view.modal(this, { title: '申请补齐产品', content: `${row.item_name} 缺少 ${qty} ${row.unit_name || ''}，提交仓库核对并交付。已到位的产品不要重复申请。`, confirmText: '提交申请',
      success: result => { if (result.confirm && this.data.operation.id === op.id) this.execute('request_products', { products: [{ content_id: id, base_qty: qty }] }); } });
  },
  confirmKitting() {
    const op = this.data.operation;
    if (this.data.busy || this.data.pending || this.data.showKittingShortages || !op.kitting?.can_confirm) return;
    view.modal(this, { title: '东西都齐了吗？', content: '请确认清单中的整机、随货配件和包装材料已经全部拿齐，设备编号与现场一致。', confirmText: '确认已拿齐',
      success: result => { if (result.confirm && this.data.operation.id === op.id) this.execute('confirm_kitting', { kitting_fingerprint: op.kitting.fingerprint }); } });
  },
  changeOutbound(event) {
    const { kind, action } = event.currentTarget.dataset;
    const op = this.data.operation;
    const application = op.outbound?.[kind];
    const confirming = action === 'confirm_dispatch';
    if (this.data.busy || this.data.pending || !(confirming ? application?.can_confirm : application?.can_withdraw)) return;
    const title = confirming ? (application.delivery_mode === 'pickup' ? '确认提货' : '确认发货') : '撤回出库申请';
    view.modal(this, {
      title, confirmText: title,
      subtitle: confirming ? '请在货物实际交付后确认' : '',
      kvRows: [{ k: '包裹', v: application.packageText || op.package_no }],
      success: result => {
        if (result.confirm && op.id === this.data.operation.id && !this.data.pending) this.execute(action, { application_id: application.id });
      },
    });
  },
  peopleInput(event) { this.setData({ peopleKeyword: event.detail.value }); },
  clearPeopleKeyword() { this.setData({ peopleKeyword: '', peoplePage: 1 }); this.loadPeople(); },
  searchPeople() { this.setData({ peoplePage: 1 }); this.loadPeople(); },
  chooseDepartment(event) { this.setData({ departmentIndex: Number(event.detail.value), peoplePage: 1 }); this.loadPeople(); },
  turnPeople(event) { const page = this.data.peoplePage + Number(event.currentTarget.dataset.delta); if (page > 0 && page <= this.data.peopleLast) { this.setData({ peoplePage: page }); this.loadPeople(); } },
  closePeople() { if (!this.data.busy) { this.peopleSequence = (this.peopleSequence || 0) + 1; this.setData({ peopleOpen: false }); } },
  openMaterials() { if (this.data.busy || this.data.pending || !this.data.operation.allowed_actions?.materials) return; this.materialSelected = {}; this.setData({ materialsOpen: true, materialRows: [], materialDrafts: [], materialError: '', materialKeyword: '', materialPage: 1, materialLast: 1, categoryIndex: 0 }); return this.loadMaterials(true); },
  loadMaterials(include) {
    const sequence = this.materialSequence = (this.materialSequence || 0) + 1; const operationId = this.data.operation.id;
    return packing.materials(this.data.operation.id, { keyword: this.data.materialKeyword, page: this.data.materialPage, per_page: 10,
      category_id: this.data.categories[this.data.categoryIndex].id || undefined, include_categories: include ? 1 : undefined }).then(response => {
      if (sequence !== this.materialSequence || !this.data.materialsOpen || operationId !== this.data.operation.id) return;
      const paged = view.rows(response); this.setData({ materialRows: paged.rows.map(row => Object.assign({}, row, { selected: Boolean(this.materialSelected[row.id]) })), materialPage: paged.page, materialLast: paged.lastPage });
      if (response.categories) this.setData({ categories: [{ id: 0, category_name: '全部分类' }].concat(response.categories) });
    }).catch(error => { if (sequence === this.materialSequence && this.data.materialsOpen) this.setData({ materialError: view.errorText(error) }); });
  },
  materialInput(event) { this.setData({ materialKeyword: event.detail.value }); },
  searchMaterials() { this.setData({ materialPage: 1 }); this.loadMaterials(); },
  chooseCategory(event) { this.setData({ categoryIndex: Number(event.detail.value), materialPage: 1 }); this.loadMaterials(); },
  turnMaterials(event) { const page = this.data.materialPage + Number(event.currentTarget.dataset.delta); if (page > 0 && page <= this.data.materialLast) { this.setData({ materialPage: page }); this.loadMaterials(); } },
  chooseMaterial(event) { if (this.data.busy || this.data.pending) return; const id = Number(event.currentTarget.dataset.id); const row = this.data.materialRows.find(row => Number(row.id) === id); if (!row || this.materialSelected[id]) return; const size = String(row.spec || '').match(/(\d+(?:\.\d+)?)\s*[*×xX]\s*(\d+(?:\.\d+)?)/); this.materialSelected[id] = Object.assign({}, clone(row), { base_qty: '', identities: [], usage_dimensions: { length_mm: '', width_mm: '', thickness_mm: '' }, usage_remark: '', area: { enabled: false, board_length_mm: size ? size[1] : '', board_width_mm: size ? size[2] : '', pieces_text: '', remnant: 'return', text: '' } }); this.updateDrafts(); },
  areaToggle(event) { const id = Number(event.currentTarget.dataset.id); const row = this.materialSelected[id]; if (this.data.busy || this.data.pending || !row || row.physical) return; row.area.enabled = !row.area.enabled; this.applyArea(row); },
  areaInput(event) { const id = Number(event.currentTarget.dataset.id); const field = event.currentTarget.dataset.field; const row = this.materialSelected[id]; if (this.data.busy || this.data.pending || !row || !['board_length_mm', 'board_width_mm', 'pieces_text'].includes(field)) return; row.area[field] = event.detail.value; this.applyArea(row); },
  areaRemnant(event) { const id = Number(event.currentTarget.dataset.id); const row = this.materialSelected[id]; if (this.data.busy || this.data.pending || !row) return; row.area.remnant = event.currentTarget.dataset.value === 'loss' ? 'loss' : 'return'; this.applyArea(row); },
  applyArea(row) { if (row.area.enabled) { row.area.text = materialUsage.areaText(row); try { row.base_qty = String(materialUsage.areaResult(row).boards); } catch (error) { /* 尺寸未填完整时保留原数量 */ } } this.updateDrafts(); },
  updateDrafts() { this.setData({ materialDrafts: Object.values(this.materialSelected), materialRows: this.data.materialRows.map(row => Object.assign({}, row, { selected: Boolean(this.materialSelected[row.id]) })) }); },
  quantityInput(event) { if (this.data.busy || this.data.pending) return; const id = Number(event.currentTarget.dataset.id); if (this.materialSelected[id]) { this.materialSelected[id].base_qty = event.detail.value; this.updateDrafts(); } },
  usageDimensionInput(event) { const id = Number(event.currentTarget.dataset.id); const axis = event.currentTarget.dataset.axis; if (this.data.busy || this.data.pending || !this.materialSelected[id] || !['length_mm', 'width_mm', 'thickness_mm'].includes(axis)) return; this.materialSelected[id].usage_dimensions[axis] = event.detail.value; this.updateDrafts(); },
  usageRemarkInput(event) { const id = Number(event.currentTarget.dataset.id); if (!this.data.busy && !this.data.pending && this.materialSelected[id]) { this.materialSelected[id].usage_remark = event.detail.value; this.updateDrafts(); } },
  removeMaterial(event) { if (this.data.busy || this.data.pending) return; delete this.materialSelected[Number(event.currentTarget.dataset.id)]; this.updateDrafts(); },
  openIdentities(event) { const material = this.materialSelected[Number(event.currentTarget.dataset.id)]; if (!material || this.data.busy || this.data.pending) return; this.identitySelected = Object.fromEntries(material.identities.map(row => [row.id, row])); this.setData({ identityOpen: true, identityRows: [], identityKeyword: '', identityMaterial: material, identityPage: 1, identityLast: 1, selectedIdentities: Object.values(this.identitySelected) }); return this.loadIdentities(); },
  loadIdentities() { const sequence = this.identitySequence = (this.identitySequence || 0) + 1; const sourceId = this.data.identityMaterial.id; const operationId = this.data.operation.id; return packing.identities(operationId, { inventory_balance_id: sourceId, keyword: this.data.identityKeyword, page: this.data.identityPage, per_page: 10 }).then(response => { if (sequence !== this.identitySequence || !this.data.identityOpen || sourceId !== this.data.identityMaterial.id || operationId !== this.data.operation.id) return; const paged = view.rows(response); this.setData({ identityRows: paged.rows.map(row => Object.assign({}, row, { selected: Boolean(this.identitySelected[row.id]) })), identityPage: paged.page, identityLast: paged.lastPage }); }).catch(error => { if (sequence === this.identitySequence && this.data.identityOpen) wx.showToast({ title: view.errorText(error), icon: 'none' }); }); },
  identityInput(event) { this.setData({ identityKeyword: event.detail.value }); },
  searchIdentities() { this.setData({ identityPage: 1 }); this.loadIdentities(); },
  turnIdentities(event) { const page = this.data.identityPage + Number(event.currentTarget.dataset.delta); if (page > 0 && page <= this.data.identityLast) { this.setData({ identityPage: page }); this.loadIdentities(); } },
  toggleIdentity(event) { const id = Number(event.currentTarget.dataset.id); const row = this.data.identityRows.find(row => Number(row.id) === id) || this.identitySelected[id]; if (this.identitySelected[id]) delete this.identitySelected[id]; else this.identitySelected[id] = row; this.setData({ selectedIdentities: Object.values(this.identitySelected), identityRows: this.data.identityRows.map(row => Object.assign({}, row, { selected: Boolean(this.identitySelected[row.id]) })) }); },
  confirmIdentities() { const material = this.materialSelected[this.data.identityMaterial.id]; material.identities = Object.values(this.identitySelected); material.base_qty = String(material.physical || material.serial_tracking_mode === 'required' ? material.identities.length : Math.max(Number(material.base_qty) || 0, material.identities.length)); this.updateDrafts(); this.setData({ identityOpen: false }); },
  closeIdentities() { if (!this.data.busy) { this.identitySequence = (this.identitySequence || 0) + 1; this.setData({ identityOpen: false }); } },
  saveMaterials() {
    if (this.data.busy) return;
    if (this.data.pending) return this.recover();
    let materials;
    try { materials = materialUsage.buildMaterials(Object.values(this.materialSelected)); } catch (error) { return this.setData({ materialError: error.message }); }
    return this.execute('materials', { materials });
  },
  closeMaterials() { if (!this.data.busy) { this.materialSequence = (this.materialSequence || 0) + 1; this.identitySequence = (this.identitySequence || 0) + 1; this.setData({ materialsOpen: false, identityOpen: false }); } },
  chooseOperationSerials(event) { const ids = event.detail.value.map(Number); this.setData({ operationSerialIds: ids, 'operation.serialResults': (this.data.operation.serialResults || []).map(row => Object.assign({}, row, { selected: ids.includes(row.inventory_serial_id) })) }); },
  actionSerials(action) {
    const rows = this.data.operation.serial_results || [];
    if (!rows.length) return null;
    const ids = this.data.operationSerialIds;
    const combined = action === 'inspect' && this.data.operation.waterInspection;
    if (!ids.length || ids.some(id => !rows.some(row => row.inventory_serial_id === id && row.allowed_actions
      && (row.allowed_actions[action] || (combined && row.allowed_actions.complete))))) { this.setData({ operationError: '请选择满足本次操作条件的设备序列号' }); return false; }
    return ids.slice();
  },
  needsReturnOperation() { return (this.data.operation.serial_results || []).some(row => this.data.operationSerialIds.includes(row.inventory_serial_id) && row.requires_return_operation === true); },
  openInspection(event) { if (!(this.data.operation.waterInspection || this.data.operation.allowed_actions.inspect) || this.data.pending || this.data.busy || this.actionSerials('inspect') === false) return; const result = event && event.currentTarget && event.currentTarget.dataset.result === 'failed' ? 'failed' : 'passed'; this.setData({ inspectionOpen: true, inspectionResult: result, inspectionReason: '', inspectionMedia: this.data.workMedia.slice(), mediaBusy: false, inspectionError: '', repairLocator: {}, returnOperation: null, inspectionNeedsReturn: this.needsReturnOperation() }); },
  inspectionMediaChanged(event) { this.setData({ inspectionMedia: event.detail.value }); },
  mediaBusy(event) { this.setData({ mediaBusy: event.detail.busy }); },
  inspectionChange(event) { this.setData({ inspectionResult: event.detail.value }); },
  inspectionInput(event) { this.setData({ inspectionReason: event.detail.value }); },
  openRepairLocator() { if (!this.data.busy) this.setData({ repairLocatorOpen: true }); },
  chooseRepairLocator(event) { this.setData({ repairLocator: event.detail, repairLocatorOpen: false }); },
  closeRepairLocator() { this.setData({ repairLocatorOpen: false }); },
  openReworkOperations() { this.setData({ reworkOpen: true, reworkPage: 1, reworkKeyword: '', reworkRows: [], reworkError: '' }); this.loadReworkOperations(); },
  loadReworkOperations() {
    const op = this.data.operation; const serial = (op.serial_results || []).find(row => this.data.operationSerialIds.includes(row.inventory_serial_id) && row.requires_return_operation);
    if (!serial) return;
    const sequence = this.reworkSequence = (this.reworkSequence || 0) + 1;
    return packing.reworkOperations(this.data.shipmentId || op.shipment_id, serial.shipment_line_id, { page: this.data.reworkPage, per_page: 10, keyword: this.data.reworkKeyword }).then(response => {
      if (sequence !== this.reworkSequence || !this.data.reworkOpen) return;
      const result = view.rows(response); this.setData({ reworkRows: result.rows, reworkPage: result.page, reworkLast: result.lastPage });
    }).catch(error => { if (sequence === this.reworkSequence) this.setData({ reworkError: view.errorText(error) }); });
  },
  reworkInput(event) { this.setData({ reworkKeyword: event.detail.value }); },
  searchReworkOperations() { this.setData({ reworkPage: 1 }); this.loadReworkOperations(); },
  turnReworkOperations(event) { const page = this.data.reworkPage + Number(event.currentTarget.dataset.delta); if (page > 0 && page <= this.data.reworkLast) { this.setData({ reworkPage: page }); this.loadReworkOperations(); } },
  chooseReworkOperation(event) { const row = this.data.reworkRows.find(row => Number(row.id) === Number(event.currentTarget.dataset.id)); if (row) this.setData({ returnOperation: row, reworkOpen: false }); },
  closeReworkOperations() { this.reworkSequence = (this.reworkSequence || 0) + 1; this.setData({ reworkOpen: false }); },
  saveInspection() {
    if (this.data.mediaBusy || this.data.busy) return;
    const ids = this.actionSerials('inspect'); if (ids === false) return;
    const payload = { result: this.data.inspectionResult, reason: this.data.inspectionReason, media: this.data.inspectionMedia };
    if (this.data.operation.waterInspection) payload.complete_before_inspect = true;
    if (payload.result === 'failed' && !String(payload.reason || '').trim()) return this.setData({ inspectionError: '请填写不合格原因' });
    if (ids) payload.inventory_serial_ids = ids;
    if (ids && payload.result === 'failed') {
      const needsReturn = this.needsReturnOperation();
      if (!payload.reason || !this.data.repairLocator.location_id || needsReturn && !this.data.returnOperation) return this.setData({ inspectionError: needsReturn ? '请填写不合格原因，并选择返修库位与返工工序' : '请填写不合格原因并选择返修库位' });
      payload.repair_location_id = this.data.repairLocator.location_id; if (needsReturn) payload.return_operation_id = this.data.returnOperation.id;
    }
    return this.execute('inspect', payload).then(result => { if (!result) this.setData({ inspectionError: this.data.operationError }); });
  },
  closeInspection() { if (!this.data.busy && !this.data.mediaBusy) this.setData({ inspectionOpen: false }); },
  openReplacement(event) {
    if (this.data.busy || this.data.pending || !view.permissions()('sales_order.shipment.post')) return;
    const serial = (this.data.operation.serialResults || []).find(s => s.shipment_line_id === Number(event.currentTarget.dataset.id) && s.canReplace);
    if (!serial) return;
    this.setData({ replacementOpen: true, replacementLine: serial, replacementRows: [], replacementPage: 1, replacementLast: 1,
      replacementKeyword: '', replacementSerial: null, replacementReason: '', replacementError: '' }); this.loadReplacements();
  },
  loadReplacements() {
    const sequence = this.replacementSequence = (this.replacementSequence || 0) + 1;
    return packing.replacementSerials(this.data.shipmentId, this.data.replacementLine.shipment_line_id,
      { page: this.data.replacementPage, per_page: 10, keyword: this.data.replacementKeyword }).then(response => {
      if (sequence !== this.replacementSequence || !this.data.replacementOpen) return;
      const page = view.rows(response); this.setData({ replacementRows: page.rows, replacementPage: page.page, replacementLast: page.lastPage });
    }).catch(error => { if (sequence === this.replacementSequence) this.setData({ replacementError: view.errorText(error) }); });
  },
  replacementInput(event) {
    const field = event.currentTarget.dataset.field;
    if (field === 'replacementKeyword' || field === 'replacementReason') this.setData({ [field]: event.detail.value });
  },
  searchReplacements() { this.setData({ replacementPage: 1 }); this.loadReplacements(); },
  scanReplacement() { this.scanCode(code => { this.setData({ replacementKeyword: code.replace(/^ERP:SN:/, ''), replacementPage: 1 }); this.loadReplacements(); }); },
  turnReplacements(event) { const page = this.data.replacementPage + Number(event.currentTarget.dataset.delta); if (page >= 1 && page <= this.data.replacementLast) { this.setData({ replacementPage: page }); this.loadReplacements(); } },
  chooseReplacement(event) { const row = this.data.replacementRows.find(r => r.id === Number(event.currentTarget.dataset.id)); if (row) this.setData({ replacementSerial: row }); },
  closeReplacement() { if (!this.data.busy) { this.replacementSequence = (this.replacementSequence || 0) + 1; this.setData({ replacementOpen: false }); } },
  saveReplacement() {
    if (this.data.busy || this.data.pending) return;
    if (!this.data.replacementSerial || !this.data.replacementReason.trim()) return this.setData({ replacementError: '请选择替换设备并填写换机原因' });
    return this.stationCommand('replaceSerial', { shipment_line_id: this.data.replacementLine.shipment_line_id,
      replacement_inventory_serial_id: this.data.replacementSerial.id, reason: this.data.replacementReason.trim(),
      expected_version: this.data.operation.shipment_version });
  },
  back: view.back,
  stop() {},
});
