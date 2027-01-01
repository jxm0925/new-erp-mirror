const packing = require('../../../services/packing');
const view = require('../../../utils/warehouse-page');
const { parseSerial } = require('../task/task-format');
// 方法仍由原 Page 实例执行，保留事件名、状态与统一提交入口。
module.exports = {
  checkCompletionMaterials() {
    const report = this.data.operation.actual_material_report;
    if (report?.enabled && report.required_before_complete && !(report.records || []).length) {
      wx.showToast({ title: '请先登记至少 1 项现场实耗材料', icon: 'none' });
      return false;
    }
    return true;
  },
  completeOperation() {
    const op = this.data.operation;
    if (op.inspectComplete || op.allowed_actions.inspect) {
      if (op.inspectComplete && !this.checkCompletionMaterials()) return;
      const ids = this.actionSerials('inspect'); if (ids === false) return;
      const payload = { result: 'passed', media: this.data.workMedia };
      if (ids) payload.inventory_serial_ids = ids;
      if (op.inspectComplete) payload.complete_before_inspect = true;
      return this.execute('inspect', payload);
    }
    if (!op.allowed_actions.complete || !this.checkCompletionMaterials()) return;
    const ids = this.actionSerials('complete'); if (ids === false) return;
    return this.execute('complete', Object.assign({ media: this.data.workMedia, completed_base_qty: ids ? ids.length : op.planned_base_qty }, ids ? { inventory_serial_ids: ids } : {}));
  },
  scanOperationSerial() { if (this.data.busy || this.data.pending) return; this.scanCode(code => {
    const sn = parseSerial(code);
    const matches = (this.data.operation.serialResults || []).filter(s => sn && s.serial_no === sn);
    if (matches.length !== 1 || !matches[0].canSelect) return wx.showToast({ title: matches.length > 1 ? '设备编号重复，请逐台选择' : '该设备不在本次可选范围', icon: 'none' });
    const row = matches[0];
    if (!this.data.operationSerialIds.includes(row.inventory_serial_id)) this.toggleSerial({ currentTarget: { dataset: { id: row.inventory_serial_id } } });
  }); },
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
      wx.showToast({ title: response.message || '已返回待发区，请按路线重新作业', icon: 'none' });
      this.setData({ repairReturnOpen: false });
      return this.load();
    }).catch(error => this.setData({ repairReturnError: view.errorText(error) })).finally(() => this.setData({ busy: false }));
  },
  chooseOperationSerials(event) { const ids = event.detail.value.map(Number); this.setData({ operationSerialIds: ids, 'operation.serialResults': (this.data.operation.serialResults || []).map(row => Object.assign({}, row, { selected: ids.includes(row.inventory_serial_id) })) }); },
  actionSerials(action) {
    const rows = this.data.operation.serial_results || [];
    if (!rows.length) return null;
    const ids = this.data.operationSerialIds;
    const combined = action === 'inspect' && this.data.operation.inspectComplete;
    if (!ids.length || ids.some(id => !rows.some(row => row.inventory_serial_id === id && row.allowed_actions
      && (row.allowed_actions[action] || (combined && row.allowed_actions.complete))))) { this.setData({ operationError: '请选择满足本次操作条件的设备序列号' }); return false; }
    return ids.slice();
  },
  needsReturnOperation() { return (this.data.operation.serial_results || []).some(row => this.data.operationSerialIds.includes(row.inventory_serial_id) && row.requires_return_operation === true); },
  canInspect() {
    const { operation: op, canQuality, pending, busy, mediaBusy, loading } = this.data;
    if (!canQuality || pending || busy || mediaBusy || loading || !op.id) return false;
    return op.inspection;
  },
  openInspection(event) {
    if (!this.canInspect() || this.actionSerials('inspect') === false) return;
    const result = event.currentTarget.dataset.result === 'failed' ? 'failed' : 'passed';
    this.setData({
      inspectionOpen: true, inspectionResult: result, inspectionReason: '',
      inspectionMedia: this.data.workMedia.slice(),
      inspectionError: '', repairLocator: {}, returnOperation: null, inspectionNeedsReturn: this.needsReturnOperation(),
    });
  },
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
    if (!this.data.inspectionOpen || !this.canInspect()) return;
    if (this.data.operation.inspectComplete && !this.checkCompletionMaterials()) return;
    const ids = this.actionSerials('inspect'); if (ids === false) return;
    const payload = { result: this.data.inspectionResult, reason: this.data.inspectionReason, media: this.data.inspectionMedia };
    if (this.data.operation.inspectComplete) payload.complete_before_inspect = true;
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
};
