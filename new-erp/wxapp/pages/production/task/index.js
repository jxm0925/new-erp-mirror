const production = require('../../../services/production');
const view = require('../../../utils/warehouse-page');
const nav = require('../../../utils/production-nav');
const display = require('../../../utils/production-display');
const { fileUrl, prepareFiles, openReferenceFile, previewProductImage } = require('../../../components/workshop-reference/files');

const pad = n => (n < 10 ? '0' : '') + n;
function clock(seconds) {
  const s = Math.max(0, Math.floor(seconds));
  return `${pad(Math.floor(s / 3600))}:${pad(Math.floor(s % 3600 / 60))}:${pad(s % 60)}`;
}
const { buildSpecText, parseSerial } = require('./task-format');

function scrapWarning(units, selected) {
  const blocked = units.filter(u => selected[u.id] && u.can_scrap === false);
  if (!blocked.length) return '';
  const first = blocked[0];
  return (first.serial_no || '第' + first.unit_no + '台') + (blocked.length > 1 ? '等' + blocked.length + '台' : '')
    + '：' + (first.scrap_block_reason || '当前不能制造报废');
}

const materialActions = require('./materials');
const { actualActions, buildActualReport } = require('./actual-materials');
const reportActions = require('./reporting');
const peopleActions = require('./people');

Page(Object.assign({}, materialActions, actualActions, reportActions, peopleActions, {
  openReceiptRequests() { wx.navigateTo({ url: '/pages/warehouse/list/index?direction=inbound&kind=mfg_receipt&keyword=' + encodeURIComponent(this.data.task.work_order.work_order_no) }); },
  data: {
    id: 0, lane: '', task: null, loading: true, busy: false, error: '', selected: {}, selectedCount: 0, selectedCompletionCount: 0, clockText: '00:00:00',
    workTab: 'report',
    panel: '', semiForm: null, actualForm: null, actualExpanded: false, rejectCurrent: false, runPick: 0, selectedHasStock: false, scrapWarning: '',
    reject: { mode: 'return', returnId: 0, tags: {}, reason: '', media: [] }, uploading: false,
    peopleKeyword: '', peopleRows: [], peoplePage: 1, peopleLast: 1, picked: [], showMaterials: false, showSemiMaterials: false,
    completionLocatorOpen: false,
    repairReturn: null, repairReturnReason: '', repairReturnError: '', repairReturnLocator: {}, repairLocatorOpen: false,
    returnForm: { types: [], type: 'surplus', rows: [], picked: {}, qty: {}, reason: '', hint: '',
      planActions: [], planNeedsReview: false, planReviewers: '', planAction: '', planMaterial: 0, planStart: 0, planMedia: [], hasMade: false },
  },
  onLoad(options) { this.initialReturnType = options.return_type === 'cancellation' ? 'cancellation' : ''; this.initialReturnDispositionId = Number(options.disposition_id || 0); this.setData({ id: Number(options.id || 0), lane: options.lane === 'rework' ? 'rework' : (options.lane === 'normal' ? 'normal' : '') }); this.load(); },
  onShow() {
    this.hidden = false;
    if (view.resumingScan(this) || this.mediaReturning || (this.data.panel === 'semi' && this.data.busy)) {
      this.mediaReturning = false;
      this.startClock();
      return;
    }
    if (this.data.task) this.load(true);
  },
  onHide() { this.hidden = true; this.stopClock(); if (this.mediaActive || this._warehouseScanActive || this._warehouseScanReturning) this.mediaReturning = true; else this.closeCompletionLocator(); },
  mediaActivity(event) { this.mediaActive = event.detail.active; },
  mediaBusy(event) { this.setData({ uploading: event.detail.busy }); },
  onUnload() { this.unloaded = true; this.completionJob = null; this.stopClock(); this.sequence = (this.sequence || 0) + 1; },
  onPullDownRefresh() {
    if (this.data.busy || this.data.panel === 'semi') return wx.stopPullDownRefresh();
    this.load().finally(() => wx.stopPullDownRefresh());
  },
  switchWorkTab(event) {
    const tab = event && event.currentTarget && event.currentTarget.dataset && event.currentTarget.dataset.tab;
    if (tab && tab !== this.data.workTab) this.setData({ workTab: tab });
  },
  hideProductImage() { this.setData({ 'task.work_order.product_image': '' }); },
  previewProduct() {
    previewProductImage(this.data.task.work_order.product_image, this);
  },
  async openFirstDrawing() {
    if (this.openingDrawing || this.mediaActive) return;
    const task = this.data.task;
    const files = prepareFiles(task.workshop_reference);
    this.openingDrawing = true;
    try {
      await openReferenceFile(files[0], {
        files,
        current: () => !this.unloaded && !this.hidden && this.data.task === task && this.data.workTab === 'report',
        activity: active => { this.mediaActive = active; },
      });
    } finally {
      this.openingDrawing = false;
    }
  },
  viewTaskDrawings() {
    this.setData({ workTab: 'docs' }, () => wx.pageScrollTo({ selector: '.tk-seg-tabs', duration: 160 }));
  },
  load(keepSelection) {
    const sequence = this.sequence = (this.sequence || 0) + 1;
    this.completionJob = null;
    this.setData({ loading: true, error: '', completionLocatorOpen: false });
    return production.task(this.data.id, this.data.lane).then(response => {
      if (sequence === this.sequence) this.apply(response.data || response, keepSelection);
    }).catch(error => { if (sequence === this.sequence) this.setData({ loading: false, error: view.errorText(error) }); });
  },
  apply(task, keepSelection) {
    const actualReport = buildActualReport(task.actual_material_report);
    // 配置实耗的工序直接按台报工，不能再按旧开料产出套数限制报工按钮。
    const cutting = actualReport.enabled ? null : task.cutting;
    const prep = !actualReport.enabled && task.prep;
    const rawOrder = task.work_order || {};
    const wo = display.orderCard(rawOrder, task.order_info, buildSpecText(rawOrder));
    const blockedIds = new Set(task.blocked_unit_ids || wo.blocked_unit_ids || []);
    const productionIds = task.production_unit_ids || wo.production_unit_ids;
    const units = (task.units || []).map(unit => {
      const canProduce = !blockedIds.has(unit.id) && (!productionIds || productionIds.includes(unit.id)) && (!unit.disposition_status || ['normal', 'stock'].includes(unit.disposition_status));
      return Object.assign({}, unit, { selectable: Boolean(unit.selectable && canProduce), status_label: canProduce ? unit.status_label : '订单变更待处理' });
    });
    const selected = {};
    const old = keepSelection ? this.data.selected : Object.fromEntries(((task.my && task.my.timing && task.my.unit_ids) || []).map(id => [id, true]));
    units.forEach(u => { if (u.selectable && old[u.id]) selected[u.id] = true; });
    const me = Number((wx.getStorageSync('erp_user') || {}).legacy_id || 0);
    const owner = (task.participants || []).find(p => p.role === 'owner');
    const others = (task.participants || []).filter(p => p.role !== 'owner');
    const ownerName = owner ? owner.employee_name : '';
    const canReceiveMaterials = Boolean(task.allowed && task.allowed.receive_materials);
    const shareText = '';
    wx.setNavigationBarTitle({ title: (task.title || task.operation_name || '工序') + '报工' });
    const unitShort = task.unit_short || '台';
    const noun = task.unit_word === '台设备' || !task.unit_word ? '设备' : (task.work_order.item_name || '件');
    const notes = display.notices(wo.order_info, task.must_know || task, task.operation_name, '');
    const materials = (task.materials || []).map((m, idx) => {
      const req = Number(m.required_qty || 0);
      const iss = Number(m.issued_qty || 0);
      const isShort = !m.actual_reference && iss + 0.00001 < req;
      return Object.assign({}, m, {
        rowKey: m.id || `${m.component_item_code || 'm'}-${idx}`,
        specText: buildSpecText(m),
        unitQtyText: view.quantity(m.unit_qty),
        requiredText: view.quantity(req),
        issuedText: view.quantity(iss),
        isShort,
        shortText: view.quantity(Math.max(0, req - iss)),
      });
    });
    // 现场登记独立于 BOM 已领数，参考行保留原定额和领料事实，不计缺料或齐套。
    const required = materials.filter(m => !m.actual_reference);
    const matReady = required.filter(m => !m.isShort).length;
    const materialSummary = { total: materials.length, required: required.length, ready: matReady, short: required.length - matReady };

    const semiRows = (task.semi_components || []).map(r => Object.assign({}, r, {
      positionText: ['用料行 ' + r.material_id, r.position_path ? '位置 ' + r.position_path : (r.bom_item_id ? 'BOM 行 ' + r.bom_item_id : ''),
        r.child_bom_no || r.child_bom_id ? '子 BOM ' + (r.child_bom_no || '#' + r.child_bom_id) : ''].filter(Boolean).join(' · '),
      specText: buildSpecText(r),
      requiredText: view.quantity(r.required_qty), issuedText: view.quantity(r.issued_qty),
      availableText: view.quantity(r.available_qty), openText: view.quantity(r.open_qty), heldText: view.quantity(r.held_qty), gapText: view.quantity(r.gap_qty),
    }));
    const semiReady = semiRows.filter(r => !(Number(r.gap_qty || 0) > 0.00001)).length;
    const semiSummary = { total: semiRows.length, ready: semiReady, short: semiRows.length - semiReady };

    // 同一物料可分布在多个 BOM 位置，只有同一用料行才重复。
    const materialIds = new Set(materials.map(m => m.id));
    const extraSemiRows = semiRows.filter(r => !materialIds.has(r.material_id));
    const extraSemiShort = extraSemiRows.filter(r => Number(r.gap_qty || 0) > 0.00001).length;
    const totalMaterialItems = required.length + extraSemiRows.length;
    const totalShortCount = materialSummary.short + extraSemiShort;
    const totalReadyCount = Math.max(0, totalMaterialItems - totalShortCount);

    const matById = {};
    const matByItemId = {};
    materials.forEach(m => {
      if (m.id) matById[m.id] = m;
      if (m.component_item_id) matByItemId[m.component_item_id] = m;
    });
    const deliveries = (task.deliveries || []).map(d => {
      const tableRows = (d.lines || []).map(l => {
        const matched = matById[l.material_id] || matByItemId[l.component_item_id] || {};
        return {
          name: l.component_item_name || matched.component_item_name || '物料',
          code: l.component_item_code || matched.component_item_code || '',
          spec: buildSpecText(l) || matched.specText || '标准规格',
          qty: `${view.quantity(l.qty)} ${l.unit_name || matched.unit_name || ''}`.trim(),
        };
      });
      return Object.assign({}, d, {
        tableRows, lineCount: tableRows.length,
        dispatchedTime: view.dateTime(d.dispatched_at).slice(0, 16),
        signedTime: view.dateTime(d.signed_at).slice(0, 16),
      });
    });
    const unsignedDeliveryCount = deliveries.filter(d => d.status === 'dispatched').length;

    const files = prepareFiles(task.workshop_reference);
    const docsCount = files.length;
    const hasReference = docsCount > 0 || Boolean(task.workshop_reference?.notes?.length);
    // 未到工序、暂停和只读账号也可能没有操作按钮，完成态以整道工序的状态为准。
    const completed = task.status === 'done' && !task.allowed.start && !task.allowed.prepare && !task.allowed.report;
    const canGoNext = completed && task.progress.can_open_next === true
      && Number(task.progress.next_operation_id) > 0 && Boolean(task.progress.next_operation_name);

    this.setData({
      lane: task.lane || 'normal',
      task: Object.assign({}, task, {
        units,
        completed, canGoNext,
        actual_material_report: actualReport,
        actualCutting: Boolean(actualReport.enabled && task.cutting),
        cutting, prep,
        order_info: wo.order_info,
        pendingChange: wo.pendingChange,
        changes: notes.changes,
        notice: notes.mustKnow,
        unitShort, noun, isRework: task.lane === 'rework',
        work_order: Object.assign(wo, { product_image: fileUrl(wo.product_image) }),
        materials,
        materialSummary,
        deliveries,
        unsignedDeliveryCount,
        orderChangedText: ((task.order_info && task.order_info.changed) || []).map(c => c.label).join('、'),
        semiRows,
        semiOrderHint: !['planned', 'released', 'in_progress', 'paused'].includes(wo.status) ? '当前工单状态不能开半成品子工单。'
          : task.allowed && task.allowed.claim ? '请先接下本道工序，再开半成品子工单。' : '需由本道接单人或有工单创建、编辑权限的主管开单。',
        semiSummary,
        totalMaterialItems,
        totalShortCount,
        totalReadyCount,
        hasReference,
        docsCount,
        firstFileCopy: docsCount > 0 && !files[0].isImage && !files[0].canOpen,
        firstFileBadge: files[0]?.source_badge || '',
        firstFileKind: files[0]?.source_kind || '',
        participants: (task.participants || []).map(p => ({ ...p, is_me: Number(p.employee_legacy_id) === me, minutesText: display.formatMinutes(p.labor_minutes) })),
        participant_history: (task.participant_history || []).map(p => ({ ...p, minutesText: display.formatMinutes(p.labor_minutes) })),
        plannedText: view.quantity(task.progress.planned), doneText: view.quantity(task.progress.done),
        ownerName, canReceiveMaterials, collaboratorNames: others.map(p => p.employee_name).join('、'),
        selectableCount: units.filter(u => u.selectable).length,
        myUnitText: ((task.my && task.my.unit_ids) || []).map(id => { const unit = units.find(u => u.id === id); return unit ? (unit.serial_no || `第${unit.unit_no}个`) : `编号${id}`; }).join('、'),
        showTimer: Boolean(task.my.is_participant || task.allowed.start && (!task.allowed.claim || task.my.closed_minutes > 0)),
        // 前几台随单计时不妨碍剩余编号领取集中成品；正在计时仍先暂停再切换。
        prepMode: Boolean(prep && task.allowed && task.allowed.prepare && !task.my.timing),
        needsCuttingStart: Boolean(cutting && cutting.reportable_units > 0 && !task.my.timing && !(Number(task.my.closed_minutes || 0) > 0)),
      }),
      ...(this.data.panel === 'actual' && !actualReport.can_record ? { panel: '', actualForm: null } : {}),
      selected, selectedCount: Object.keys(selected).length,
      scrapWarning: scrapWarning(units, selected),
      selectedCompletionCount: units.filter(u => selected[u.id] && u.needs_completion).length,
      selectedHasStock: units.some(u => selected[u.id] && u.production_destination === 'stock'),
      shareText, loading: false,
      runPick: task.cutting_runs && (task.cutting_runs.runs || []).some(r => r.id === this.data.runPick) ? this.data.runPick : 0,
    });
    this.startClock();
    if (this.initialReturnType) { const type = this.initialReturnType; this.initialReturnType = ''; this.openMaterialReturn(type, this.initialReturnDispositionId); }
  },
  startClock() {
    this.stopClock();
    const task = this.data.task;
    if (!task || this.hidden) return;
    const base = Number(task.my.closed_minutes || 0) * 60;
    const started = task.my.timing && task.my.started_at ? new Date(task.my.started_at).getTime() : 0;
    const deadline = task.my.timing_deadline_at ? new Date(task.my.timing_deadline_at).getTime() : 0;
    const tick = () => {
      const until = deadline ? Math.min(Date.now(), deadline) : Date.now();
      this.setData({ clockText: clock(base + (started ? Math.max(0, until - started) / 1000 : 0)) });
    };
    tick();
    if (started) this.timer = setInterval(tick, 1000);
  },
  stopClock() { if (this.timer) { clearInterval(this.timer); this.timer = null; } },

  toggleUnit(event) {
    const id = Number(event.currentTarget.dataset.id);
    const unit = (this.data.task.units || []).find(u => u.id === id);
    if (!unit || !unit.selectable) return;
    const selected = Object.assign({}, this.data.selected);
    if (selected[id]) delete selected[id]; else selected[id] = true;
    this.setSelection(selected);
  },
  selectAll() {
    const units = (this.data.task.units || []).filter(u => u.selectable);
    const all = this.data.selectedCount === units.length;
    const selected = {};
    if (!all) units.forEach(u => { selected[u.id] = true; });
    this.setSelection(selected);
  },
  scan() {
    if (this.data.busy || this.data.loading || this._warehouseScanActive) return;
    const task = this.data.task;
    this._warehouseScanActive = true;
    wx.scanCode({
      success: result => {
        if (this.unloaded || task !== this.data.task) return;
        const parsed = parseSerial(result.result || result.path);
        if (!parsed) return wx.showToast({ title: '未识别到唯一序列号', icon: 'none' });
        const matches = (task.units || []).filter(u => u.serial_no === parsed);
        if (matches.length !== 1) return wx.showToast({ title: matches.length ? '序列号重复，请核对设备' : '序列号不在当前任务中', icon: 'none' });
        const unit = matches[0];
        if (!unit.selectable) { wx.showToast({ title: unit.status_label || '该编号当前不能作业', icon: 'none' }); return; }
        const selected = Object.assign({}, this.data.selected, { [unit.id]: true });
        this.setSelection(selected);
        wx.showToast({ title: `已选中 ${unit.serial_no}`, icon: 'none' });
      },
      complete: () => { this._warehouseScanActive = false; },
    });
  },
  setSelection(selected) {
    this.setData({ selected, selectedCount: Object.keys(selected).length,
      scrapWarning: scrapWarning(this.data.task.units || [], selected),
      selectedHasStock: (this.data.task.units || []).some(u => selected[u.id] && u.production_destination === 'stock'),
      selectedCompletionCount: (this.data.task.units || []).filter(u => selected[u.id] && u.needs_completion).length });
  },
  selectedIds() { return (this.data.task.units || []).filter(unit => unit.selectable && this.data.selected[unit.id]).map(unit => unit.id); },



  run(payload, okText) {
    if (this.data.busy) return Promise.resolve(false);
    this.completionJob = null;
    this.setData({ busy: true, completionLocatorOpen: false });
    return production.action(this.data.id, Object.assign({ lane: this.data.lane || 'normal' }, payload)).then(response => {
      if (payload.completion_action === 'store') {
        const numbers = response.receipt_nos || (response.data && response.data.receipt_nos) || [];
        view.modal(this, { title: '入库申请已提交', content: numbers.length ? `已生成入库申请：${numbers.join('、')}，等待仓库分别核对。` : response.message || '已提交入库，等待仓库确认', showCancel: false, confirmText: '知道了' });
      } else if (response.reminders && response.reminders.length) {
        view.modal(this, { theme: 'warn', title: '已开始计时', infoMain: '子件还没有着落，完成本工序前必须收齐', infoSub: response.reminders.join('；'), showCancel: false, confirmText: '知道了' });
      } else wx.showToast({ title: response.message || okText || '已完成', icon: 'none', duration: 2500 });
      this.setData({ panel: '' });
      // 动作回包已按实际产线重查详情。接单不改变本次选中的设备，也不能自动代签。
      if (response.data) this.apply(response.data, payload.action === 'claim');
      else return this.load(payload.action === 'claim').then(() => true);
      return true;
    }).catch(error => {
      if (error && error.errorCode === 'material_not_received') {
        view.modal(this, this.buildShortageModal(error, this.data.task, { mode: 'not_received' }));
      } else if (error && error.errorCode === 'stock_short') {
        view.modal(this, this.buildShortageModal(error, this.data.task, { mode: 'stock_short' }));
      } else if (error && error.errorCode === 'cutting_not_settled') {
        view.modal(this, {
          theme: 'warn',
          title: '开料产出待登记',
          infoMain: '当前工单尚有开料批次未完成结算登记',
          infoSub: view.errorText(error),
          confirmText: '前往开料',
          cancelText: '稍后处理',
          success: res => { if (res.confirm) this.openCutting(); },
        });
      } else if (error && error.errorCode === 'material_not_signed') {
        view.modal(this, {
          theme: 'warn',
          title: '配送物料待签收',
          infoMain: '请先签收仓库配送物料后再继续操作',
          infoSub: view.errorText(error),
          confirmText: '前往签收',
          cancelText: '稍后处理',
          success: res => { if (res.confirm) this.setData({ workTab: 'materials' }); },
        });
      } else {
        view.modal(this, { theme: 'warn', title: '操作失败', content: view.errorText(error), showCancel: false });
      }
      this.load(true);
      return false;
    }).finally(() => this.setData({ busy: false }));
  },
  claim() {
    const { task, busy, loading } = this.data;
    if (busy || loading || !task || !task.allowed || !task.allowed.claim) return;
    return this.run({ action: 'claim' }, '接单成功');
  },
  switchLane() {
    const other = this.data.task && this.data.task.other_lane;
    if (this.data.busy || this.data.loading || !other || !other.count) return;
    this.setData({ lane: other.lane, selected: {}, selectedCount: 0, selectedCompletionCount: 0, panel: '' });
    this.load();
  },
  callPhone(event) { const phone = event.currentTarget.dataset.phone; if (phone) wx.makePhoneCall({ phoneNumber: String(phone) }); },
  start() { const ids = this.selectedIds(); if (!ids.length) return wx.showToast({ title: '请先勾选本次加工的编号', icon: 'none' }); this.run({ action: 'start', unit_ids: ids }, '开始计时'); },
  pause() { this.run({ action: 'pause' }, '已暂停'); },



  closePanel() { if (!this.data.busy && !this.data.uploading) this.setData({ panel: '', semiForm: null }); },
  stop() {},

  openWorkOrder() {
    nav.openWorkOrder(this.data.task?.work_order?.id);
  },
  goNext() {
    const { task, busy, loading, error } = this.data;
    if (busy || loading || error || !task?.canGoNext) return;
    nav.openTask(task.progress.next_operation_id, task.progress.next_operation_lane, { replace: true });
  },
  returnToList() {
    if (this.data.busy) return;
    const route = 'pages/production/tasks/index';
    const pages = getCurrentPages();
    const index = pages.map(page => page.route).lastIndexOf(route);
    if (index >= 0) wx.navigateBack({ delta: pages.length - 1 - index });
    else wx.redirectTo({ url: '/' + route });
  },
}));
