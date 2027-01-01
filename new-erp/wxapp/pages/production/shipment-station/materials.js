const packing = require('../../../services/packing');
const view = require('../../../utils/warehouse-page');
const materialUsage = require('../../../utils/packing-material-usage');
const clone = value => JSON.parse(JSON.stringify(value));
// 方法仍由原 Page 实例执行，保留事件名、状态与统一提交入口。
module.exports = {
  toggleMaterialsSection() { this.setData({ showMaterials: !this.data.showMaterials }); },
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
    const content = op.actual_material_report?.enabled
      ? '请确认包裹内的整机和随货配件已拿齐，设备编号与现场一致。'
      : '请确认清单中的整机、随货配件和包装材料已经全部拿齐，设备编号与现场一致。';
    view.modal(this, { title: '东西都齐了吗？', content, confirmText: '确认已拿齐',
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
  chooseMaterial(event) {
    if (this.data.busy || this.data.pending) return;
    const id = Number(event.currentTarget.dataset.id);
    const row = this.data.materialRows.find(row => Number(row.id) === id);
    if (!row || this.materialSelected[id]) return;
    this.materialSelected[id] = Object.assign({}, clone(row), {
      base_qty: '', identities: [], usage_dimensions: { length_mm: '', width_mm: '', thickness_mm: '' }, usage_remark: '',
      area: { enabled: false, ...materialUsage.boardDimensions(row), pieces_text: '', remnant: 'return', text: '' },
    });
    this.updateDrafts();
  },
  areaToggle(event) { const id = Number(event.currentTarget.dataset.id); const row = this.materialSelected[id]; if (this.data.busy || this.data.pending || !row || row.physical) return; row.area.enabled = !row.area.enabled; this.applyArea(row); },
  areaInput(event) { const id = Number(event.currentTarget.dataset.id); const field = event.currentTarget.dataset.field; const row = this.materialSelected[id]; if (this.data.busy || this.data.pending || !row || !['board_length_mm', 'board_width_mm', 'pieces_text'].includes(field)) return; row.area[field] = event.detail.value; this.applyArea(row); },
  areaRemnant(event) { const id = Number(event.currentTarget.dataset.id); const row = this.materialSelected[id]; if (this.data.busy || this.data.pending || !row) return; row.area.remnant = event.currentTarget.dataset.value === 'loss' ? 'loss' : 'return'; this.applyArea(row); },
  applyArea(row) { if (row.area.enabled) { row.area.text = materialUsage.areaText(row); try { row.base_qty = String(materialUsage.areaResult(row).quantity); } catch { /* 尺寸未填完整时保留原数量 */ } } this.updateDrafts(); },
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
  confirmIdentities() {
    const material = this.materialSelected[this.data.identityMaterial.id];
    const selected = Object.values(this.identitySelected);
    if (material.physical) {
      try { material.base_qty = materialUsage.physicalQuantity(material, selected); }
      catch (error) { return wx.showToast({ title: error.message, icon: 'none' }); }
    } else {
      material.base_qty = String(material.serial_tracking_mode === 'required' ? selected.length : Math.max(Number(material.base_qty) || 0, selected.length));
    }
    material.identities = selected;
    this.updateDrafts();
    this.setData({ identityOpen: false });
  },
  closeIdentities() { if (!this.data.busy) { this.identitySequence = (this.identitySequence || 0) + 1; this.setData({ identityOpen: false }); } },
  saveMaterials() {
    if (this.data.busy) return;
    if (this.data.pending) return this.recover();
    let materials;
    try { materials = materialUsage.buildMaterials(Object.values(this.materialSelected)); } catch (error) { return this.setData({ materialError: error.message }); }
    return this.execute('materials', { materials });
  },
  closeMaterials() { if (!this.data.busy) { this.materialSequence = (this.materialSequence || 0) + 1; this.identitySequence = (this.identitySequence || 0) + 1; this.setData({ materialsOpen: false, identityOpen: false }); } },
};
