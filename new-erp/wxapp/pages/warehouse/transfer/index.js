const warehouse = require('../../../services/warehouse');
const page = require('../../../utils/warehouse-page');

function serialLimit(balance) {
  return Math.min(500, Number(balance.available_serials_count), Math.floor(Number(balance.quantity_available)));
}

function pendingTransfers() {
  return ['inventory_transfer.create', 'inventory_transfer.post', 'material_physical_transfer.dispatch'].flatMap(warehouse.pendingJobs);
}

Page({
  data: { loading: true, saving: false, error: '', formError: '', physicalMode: false, status: 'in_transit', keyword: '', rows: [], page: 1, lastPage: 1, total: 0,
    sourcePurposes: [], targetPurposes: [], opening: false,
    canCreate: false, canPhysical: false, canPost: false, canReadQuantity: false, canReadPhysical: false, formOpen: false, source: {}, target: {}, physical: null, lines: [], quantity: '', selectedBalance: null, serials: [], reason: '', targetBatch: '',
    locatorOpen: false, locatorSide: 'source', locatorValue: {}, balanceOpen: false, balanceKeyword: '', balanceRows: [], balancePage: 1, balanceLast: 1, balanceTotal: 0, balanceLoading: false,
    balanceCategories: [{ id: 0, name: '全部分类' }], balanceCategory: 0, selectionOpen: false, selectionMode: 'physical', selectionContext: {}, selectionValue: [], serialMaximum: 500, pendingJobs: [], sourceBlocked: false, recovered: null },
  onLoad() { const can = page.permissions(); const canReadQuantity = can('inventory.transfer.view') || can('inventory.inbound.confirm'); const canReadPhysical = canReadQuantity || can('inventory.physical.manage'); this.setData({ canCreate: can('inventory.transfer.create'), canPhysical: can('inventory.physical.manage'), canPost: can('inventory.transfer.post'), canReadQuantity, canReadPhysical, physicalMode: !canReadQuantity && !can('inventory.transfer.create') && canReadPhysical }); },
  onShow() { if (!page.resumingScan(this)) this.load(); },
  onUnload() { this.sequence = (this.sequence || 0) + 1; this.balanceSequence = (this.balanceSequence || 0) + 1; },
  onPullDownRefresh() { this.load().finally(() => wx.stopPullDownRefresh()); },
  load() {
    const sequence = this.sequence = (this.sequence || 0) + 1;
    const pendingJobs = pendingTransfers();
    this.setData({ loading: true, error: '', pendingJobs, sourceBlocked: !this.data.physicalMode && !!warehouse.pendingTransfer(this.data.source.warehouse_id, pendingJobs) });
    const query = { status: this.data.status, keyword: this.data.keyword.trim(), page: this.data.page, per_page: 10 };
    if (!this.data.physicalMode && !this.data.canReadQuantity) { this.setData({ loading: false, rows: [], total: 0, lastPage: 1 }); return Promise.resolve(); }
    return (this.data.physicalMode ? warehouse.physicalTransfers(query) : warehouse.transfers(query)).then(response => {
      if (sequence !== this.sequence) return; const result = page.rows(response);
      this.setData({ rows: result.rows.map(row => Object.assign({}, row, { dateText: page.dateTime(row.dispatched_at || row.created_at),
        sourceName: (row.source_warehouse || {}).warehouse_name, targetName: (row.target_warehouse || {}).warehouse_name })), total: result.total, lastPage: result.lastPage, loading: false });
    }).catch(error => { if (sequence === this.sequence) this.setData({ loading: false, error: page.errorText(error) }); });
  },
  input(event) {
    const field = event.currentTarget.dataset.field;
    if (field === 'quantity') this.quantityEntered = !!event.detail.value;
    this.setData({ [field]: event.detail.value });
  },
  search() { this.setData({ page: 1 }); this.load(); },
  switchMode(event) { if (this.data.saving) return; this.setData({ physicalMode: event.currentTarget.dataset.mode === 'physical', status: 'in_transit', page: 1, recovered: null }); this.load(); },
  switchStatus(event) { this.setData({ status: event.currentTarget.dataset.status, page: 1 }); this.load(); },
  turn(event) { const target = this.data.page + Number(event.currentTarget.dataset.delta); if (target > 0 && target <= this.data.lastPage && !this.data.loading) { this.setData({ page: target }); this.load(); } },
  open(event) { const row = this.data.rows.find(row => Number(row.id) === Number(event.currentTarget.dataset.id)); if (row) page.openDocument({ kind: this.data.physicalMode ? 'material_physical_transfer' : 'inventory_transfer', id: row.id }); },
  async newTransfer() {
    if (this.data.saving || this.data.opening) return;
    this.setData({ opening: true, error: '' });
    const mode = this.data.physicalMode;
    try {
      const { data } = await warehouse.get('inventory/dictionaries');
      if (mode !== this.data.physicalMode) return;
      // 已停用常规用途仍可调出既有库存，调入另须启用且明确放行。
      const regular = data.location_purposes.filter(row => !row.is_blocking && !['shipping_staging', 'repair'].includes(row.code));
      const sourcePurposes = mode ? [] : regular.map(row => row.code);
      const targetPurposes = regular.filter(row => row.enabled && row.allow_transfer_target).map(row => row.code);
      if (!targetPurposes.length) throw new Error('没有允许调入的库位用途，请检查库存字典配置');
      this.setData({ formOpen: true, sourcePurposes, targetPurposes, source: {}, target: {}, physical: null, lines: [], selectedBalance: null, serials: [], quantity: '', reason: '', targetBatch: '', formError: '', selectionOpen: false, balanceOpen: false, sourceBlocked: false, recovered: null });
    } catch (error) {
      this.setData({ error: page.errorText(error) });
    } finally { this.setData({ opening: false }); }
  },
  closeForm() { if (!this.data.saving) this.setData({ formOpen: false, selectionOpen: false, balanceOpen: false }); },
  openLocator(event) { const side = event.currentTarget.dataset.side; this.setData({ locatorOpen: true, locatorSide: side, locatorValue: this.data[side] }); },
  closeLocator() { this.setData({ locatorOpen: false }); },
  chooseLocator(event) {
    const side = this.data.locatorSide; const value = event.detail;
    if (side === 'source') { this.setData({ locatorOpen: false }); return this.changeSource(value); }
    this.setData({ [side]: value, locatorOpen: false });
  },
  async changeSource(source, physical) {
    const current = this.data.source;
    const sameLocation = Number(source.warehouse_id || 0) === Number(current.warehouse_id || 0) && Number(source.location_id || 0) === Number(current.location_id || 0);
    if (sameLocation && (!physical || this.data.physical && physical.id === this.data.physical.id)) return;
    if (this.data.lines.length || this.data.selectedBalance || this.data.physical) {
      const answer = await page.modal(this, { title: '更换调出来源？', content: '更换后，已选物料、批次和序列号需要重新选择。', confirmText: '更换来源' });
      if (!answer.confirm || !this.data.formOpen) return;
    }
    this.balanceSequence = (this.balanceSequence || 0) + 1;
    const pendingJobs = pendingTransfers();
    const sourceBlocked = !this.data.physicalMode && !!warehouse.pendingTransfer(source.warehouse_id, pendingJobs);
    this.setData({ source, pendingJobs, sourceBlocked, lines: [], selectedBalance: null, quantity: '', serials: [], physical: physical || null, targetBatch: physical && physical.batch_no || '', balanceOpen: false, formError: '' });
  },
  async scanSource(event) {
    return this.acceptSource(event.detail.result);
  },
  acceptSource(result) {
    if (this.data.physicalMode && result.type !== 'physical') return this.setData({ formError: '请扫码或手动选择可用的板材、管材实物' });
    if (result.type === 'location') return this.changeSource(result);
    if (result.type === 'physical') {
      if (!this.data.physicalMode || result.status !== 'AVAILABLE' || !result.warehouse_id) return this.setData({ formError: '请选择实物调拨，并选择可用的仓内实物' });
      return this.changeSource({ warehouse_id: result.warehouse_id, warehouse_name: result.warehouse_name, location_id: result.location_id, location_code: result.location_code }, result);
    }
    if (this.data.physicalMode) return this.setData({ formError: '请扫描板材或管材实物编号' });
    if (!this.data.source.warehouse_id) return this.setData({ formError: '请先选择调出仓库与库位' });
    if (this.data.sourceBlocked) return;
    this.setData({ balanceKeyword: result.item_code || result.code || '', balancePage: 1, balanceOpen: true }); this.loadBalances();
  },
  scanTarget(event) {
    const result = event.detail.result;
    if (!this.data.targetPurposes.includes(result.location_purpose)) return this.setData({ target: {}, formError: '该库位用途不允许调入，请重新选择' });
    this.setData({ formError: '', target: { warehouse_id: result.warehouse_id, warehouse_name: result.warehouse_name, location_id: result.location_id, location_code: result.location_code, location_name: result.location_name } });
  },
  openBalances() { if (!this.data.source.warehouse_id) return this.setData({ formError: '请先选择调出仓库与库位' }); this.setData({ balanceOpen: true, balancePage: 1, balanceCategory: 0, balanceKeyword: '' }); this.loadBalances(); },
  closeBalances() { this.setData({ balanceOpen: false }); },
  loadBalances() { const sequence = this.balanceSequence = (this.balanceSequence || 0) + 1; const source = JSON.stringify(this.data.source); this.setData({ balanceLoading: true, formError: '' }); return warehouse.transferBalances({ warehouse_id: this.data.source.warehouse_id, location_id: this.data.source.location_id || undefined, keyword: this.data.balanceKeyword, category_id: (this.data.balanceCategories[this.data.balanceCategory] || {}).id || undefined, page: this.data.balancePage, per_page: 10 }).then(response => { if (sequence !== this.balanceSequence || source !== JSON.stringify(this.data.source) || !this.data.balanceOpen) return; const result = page.rows(response); this.setData({ balanceRows: result.rows, balanceLast: result.lastPage, balanceTotal: result.total, balanceCategories: [{ id: 0, name: '全部分类' }].concat(response.categories || []) }); }).catch(error => { if (sequence === this.balanceSequence) this.setData({ balanceRows: [], formError: page.errorText(error) }); }).finally(() => { if (sequence === this.balanceSequence) this.setData({ balanceLoading: false }); }); },
  balanceCategoryChanged(event) { this.setData({ balanceCategory: Number(event.detail.value), balancePage: 1 }); this.loadBalances(); },
  searchBalances() { this.setData({ balancePage: 1 }); this.loadBalances(); },
  turnBalance(event) { const target = this.data.balancePage + Number(event.currentTarget.dataset.delta); if (target > 0 && target <= this.data.balanceLast) { this.setData({ balancePage: target }); this.loadBalances(); } },
  chooseBalance(event) {
    if (this.data.balanceLoading || this.data.saving || this.data.sourceBlocked) return;
    const row = this.data.balanceRows.find(row => Number(row.id) === Number(event.currentTarget.dataset.id));
    if (!row) return;
    this.quantityEntered = false;
    this.setData({ selectedBalance: row, serials: [], quantity: '', balanceOpen: false, formError: '' });
  },
  openPhysicalSelection() { if (!this.data.saving) this.setData({ selectionOpen: true, selectionMode: 'physical', selectionContext: Object.assign({}, this.data.source), selectionValue: this.data.physical ? [this.data.physical] : [] }); },
  openSerialSelection() {
    const balance = this.data.selectedBalance;
    if (!balance || this.data.saving || !(serialLimit(balance) > 0)) return;
    this.setData({ selectionOpen: true, selectionMode: 'serial', selectionContext: { balance_id: balance.id, warehouse_id: this.data.source.warehouse_id },
      selectionValue: this.data.serials, serialMaximum: serialLimit(balance) });
  },
  updateSerials(rows) {
    const serials = rows.map(row => Object.assign({ batch_no: this.data.selectedBalance.batch_no }, row));
    // 混合库存允许总数大于所选编号，追加或移除序列号时保留库管手填的总数。
    this.setData({ serials, quantity: this.quantityEntered ? this.data.quantity : String(rows.length || ''), selectionOpen: false, formError: '' });
  },
  closeSelection() { this.setData({ selectionOpen: false }); },
  async chooseSelection(event) {
    if (this.data.saving || !this.data.formOpen || !this.data.selectionOpen) return;
    const rows = event.detail.rows;
    if (this.data.selectionMode === 'serial') {
      const b = this.data.selectedBalance;
      if (!b || Number(b.id) !== Number(this.data.selectionContext.balance_id) || rows.some(row => Number(row.inventory_balance_id) !== Number(b.id))) return this.setData({ formError: '库存批次已变化，请重新选择编号', selectionOpen: false });
      this.updateSerials(rows); return;
    }
    const source = JSON.stringify(this.data.source); const token = wx.getStorageSync('erp_token'); const row = rows[0]; this.setData({ saving: true });
    try {
      const response = await warehouse.resolveScan('ERP:PHY:' + row.id); const result = response.data || response;
      if (token !== wx.getStorageSync('erp_token') || source !== JSON.stringify(this.data.source) || !this.data.formOpen) return;
      if ((this.data.source.warehouse_id && Number(result.warehouse_id) !== Number(this.data.source.warehouse_id)) || (this.data.source.location_id && Number(result.location_id) !== Number(this.data.source.location_id))) throw new Error('该实物已离开所选来源仓库或库位，请重新选择');
      await this.acceptSource(result); this.setData({ selectionOpen: false });
    } catch (error) { this.setData({ selectionOpen: false, formError: page.errorText(error) }); }
    finally { this.setData({ saving: false }); }
  },
  scanSerial(event) {
    const result = event.detail.result; const balance = this.data.selectedBalance;
    if (!balance || Number(result.inventory_balance_id) !== Number(balance.id) || result.status !== 'available') return this.setData({ formError: '该序列号不属于所选可用库存批次' });
    if (this.data.serials.some(row => Number(row.id) === Number(result.inventory_serial_id))) return this.setData({ formError: '该序列号已核对' });
    if (this.data.serials.length >= serialLimit(balance)) return this.setData({ formError: '已达到本次可选择数量' });
    this.updateSerials(this.data.serials.concat(Object.assign({}, result, { id: result.inventory_serial_id })));
  },
  addLine() {
    const balance = this.data.selectedBalance; const qty = Number(this.data.quantity);
    if (!balance || !(qty > 0) || qty > Number(balance.quantity_available)) return this.setData({ formError: '请填写大于零且不超过可用库存的数量' });
    if (this.data.lines.some(row => row.inventory_balance_id === balance.id)) return this.setData({ formError: '同一库存批次已添加，请移除后重新选择' });
    const count = this.data.serials.length;
    const availableSerials = Number(balance.available_serials_count);
    const unnumbered = Number(balance.unnumbered_available);
    if (!Number.isInteger(availableSerials) || !Number.isFinite(unnumbered) || count > serialLimit(balance)) return this.setData({ formError: '请重新选择库存批次并核对可用编号' });
    // 与后端一致，只有未启用编号且没有历史编号的批次允许小数，其余按件拆分有号和无号库存。
    if ((balance.serial_tracking_mode !== 'none' || availableSerials > 0) && !Number.isInteger(qty)) return this.setData({ formError: '涉及单件编号，调拨数量必须为整数' });
    if (count > qty) return this.setData({ formError: '已核对序列号数量超过调拨数量' });
    if (qty - count > unnumbered + 0.00000001) return this.setData({ formError: `无编号可用 ${unnumbered} 件，请补选序列号或减少调拨数量` });
    this.setData({ lines: this.data.lines.concat({ inventory_balance_id: balance.id, item_name: balance.item_name, batch_no: balance.batch_no, unit_name: balance.unit_name,
      quantity: this.data.quantity, serial_ids: this.data.serials.map(row => row.id), serial_nos: this.data.serials.map(row => row.serial_no) }), selectedBalance: null, serials: [], quantity: '', formError: '' });
  },
  removeLine(event) { this.setData({ lines: this.data.lines.filter(row => row.inventory_balance_id !== Number(event.currentTarget.dataset.id)) }); },
  async save(event) {
    if (this.data.saving) return;
    const sourceId = this.data.source.warehouse_id;
    if (!this.data.physicalMode && warehouse.pendingTransfer(sourceId)) {
      this.setData({ sourceBlocked: true, pendingJobs: pendingTransfers() });
      return;
    }
    if (!this.data.target.location_id) return this.setData({ formError: '请扫描或选择目标仓库和申请库位' });
    if (this.data.physicalMode && (!this.data.physical || !this.data.reason.trim() || !this.data.targetBatch.trim())) return this.setData({ formError: '请核对实物、目标批次和调拨原因' });
    if (!this.data.physicalMode && !this.data.lines.length) return this.setData({ formError: '请先添加调拨明细' });
    this.setData({ saving: true, formError: '' }); let createdDraft = null;
    try {
      let result;
      if (this.data.physicalMode) result = await warehouse.submit('material_physical_transfer.dispatch', this.data.physical.id, { expected_version: this.data.physical.business_version, target_warehouse_id: this.data.target.warehouse_id, target_location_id: this.data.target.location_id, target_batch_no: this.data.targetBatch.trim(), reason: this.data.reason.trim() });
      else {
        const post = this.data.canPost && String(event.currentTarget.dataset.post) === 'true';
        result = await warehouse.submit('inventory_transfer.create', sourceId, {
          source_warehouse_id: sourceId, target_warehouse_id: this.data.target.warehouse_id, remark: this.data.reason || undefined,
          lines: this.data.lines.map(row => ({ inventory_balance_id: row.inventory_balance_id, target_location_id: this.data.target.location_id, quantity: row.quantity, serial_ids: row.serial_ids })),
        }, { post, description: `${this.data.source.warehouse_name || sourceId} → ${this.data.target.warehouse_name || this.data.target.warehouse_id} · ${this.data.lines.length} 项` });
        createdDraft = result;
        this.setData({ formOpen: false, status: 'draft' });
        if (post) result = await this.postDraft(result);
      }
      wx.showToast({ title: result.status === 'POSTED' || result.transfer_status === 'posted' ? '同仓移库已完成' : result.transfer_status === 'draft' ? '调拨草稿已保存' : '已调出，等待目标仓接收', icon: 'none' });
      this.setData({ formOpen: false, status: result.transfer_status === 'draft' ? 'draft' : result.status === 'POSTED' || result.transfer_status === 'posted' ? 'posted' : 'in_transit', page: 1 }); await this.load();
    } catch (error) { this.setData({ formError: page.errorText(error) }); if (error.pendingCommand || createdDraft) this.setData({ formOpen: false, status: createdDraft ? 'draft' : this.data.status }); await this.load(); this.setData({ error: page.errorText(error) }); }
    finally { this.setData({ saving: false }); }
  },
  postDraft(row) {
    if (!this.data.canPost || row.transfer_status !== 'draft' || !row.id || !row.business_version) throw new Error('请刷新后重新核对调拨草稿');
    return warehouse.submit('inventory_transfer.post', row.id, { expected_version: row.business_version }, {
      sourceWarehouseId: row.source_warehouse_id, description: row.transfer_no,
    });
  },
  async post(event) {
    const row = this.data.rows.find(row => Number(row.id) === Number(event.currentTarget.dataset.id));
    if (!row || !row.can_post || this.data.saving) return;
    this.setData({ saving: true });
    try {
      const result = await this.postDraft(row);
      this.setData({ recovered: null });
      wx.showToast({ title: result.transfer_status === 'posted' ? '同仓移库已完成' : '已调出，等待目标仓接收', icon: 'none' });
      await this.load();
    } catch (error) { await this.load(); this.setData({ error: page.errorText(error) }); }
    finally { this.setData({ saving: false }); }
  },
  async recover(event) {
    const job = this.data.pendingJobs.find(entry => entry.client_command_id === event.currentTarget.dataset.command);
    if (!job || this.data.saving || this.data.formOpen) return;
    this.setData({ saving: true });
    try {
      const result = await warehouse.recoverCommand(job, async () => {
        const action = job.action === 'inventory_transfer.create' ? '保存上一笔调拨草稿' : '执行上一笔调出';
        const answer = await page.modal(this, { title: '未查到原操作结果', content: `是否使用原单据和原参数重新${action}？`, confirmText: '重发原单', confirmColor: '#d81e06' });
        return answer.confirm;
      });
      // 恢复只处理原命令，不串联调出。即使上次点的是直接调出，也必须在草稿列表重新确认。
      const draft = result.transfer_status === 'draft';
      const status = draft ? 'draft' : result.status === 'POSTED' || result.transfer_status === 'posted' ? 'posted' : 'in_transit';
      const recovered = draft ? { id: result.id, number: result.transfer_no } : null;
      this.setData({ recovered, status, page: 1, keyword: '', physicalMode: job.action === 'material_physical_transfer.dispatch' });
      if (!draft) wx.showToast({ title: '原操作结果已核对', icon: 'none' });
      await this.load();
    } catch (error) { await this.load(); this.setData({ error: page.errorText(error) }); }
    finally { this.setData({ saving: false }); }
  },
  openRecovered() {
    if (this.data.recovered && this.data.canReadQuantity) page.openDocument({ kind: 'inventory_transfer', id: this.data.recovered.id });
  },
  stop() {},
});
