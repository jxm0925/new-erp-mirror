// 原料领用／余料登记：实际来源关联集中开料批次，完工时按已登记余料结算库存和成本。
const production = require('../../../services/production');
const view = require('../../../utils/warehouse-page');

const num = (value, digits = 4) => {
  const p = Math.pow(10, digits);
  return String(Math.round(Number(value || 0) * p) / p);
};
const keyOf = () => `wxscut-${Date.now().toString(36)}-${Math.random().toString(36).slice(2, 12)}${Math.random().toString(36).slice(2, 8)}`;
const measureUnit = value => value === 'm2' ? 'm²' : value || '';
const sourceUnit = row => row.unit_name || row.unit_code || (['sheet', 'root'].includes(row.unit_kind) ? '件' : measureUnit(row.unit_kind || row.measure_unit));
const runLabels = { running: '开料中', awaiting_confirm: '待补齐余料登记', finished: '已结束', cancelled: '已作废' };
function sizeText(row) {
  const d = row.dimensions || {};
  if (row.mode === 'length' || row.measure_unit === 'm') return row.unit_kind === 'root' ? `每${sourceUnit(row)} ${num(row.measure_qty, 5)} m` : (d.length_mm ? `剩余 ${num(Number(d.length_mm) / 1000, 5)} m` : '按实际长度计');
  if (String(row.shape).toUpperCase() === 'AREA_ONLY') return `异形余板 ${num(d.area_m2 || row.measure_qty || row.input_measure)} m²${d.thickness_mm ? ` · 厚 ${Number(d.thickness_mm)} mm` : ''}`;
  return [d.length_mm, d.width_mm, d.thickness_mm].filter(v => v !== null && v !== undefined).map(Number).join(' × ') + ' mm';
}
const partSize = line => [line.length_mm, line.width_mm, line.thickness_mm].filter(v => v !== null && v !== undefined).map(Number).join('×') + (line.allow_rotation ? '（允许旋转）' : '');
function batchView(batch) {
  const measure = batch.measure_unit || (batch.inputs || [])[0]?.measure_unit || 'm2';
  return Object.assign({}, batch, {
    unitText: measureUnit(measure), editable: batch.status === 'issued' || Boolean(batch.can_resubmit),
    inputText: batch.input_qty != null && sourceUnit(batch) !== measureUnit(measure) ? `${num(batch.input_qty)} ${sourceUnit(batch)}（${num(batch.input_measure, 8)} ${measureUnit(measure)}）` : `${num(batch.input_measure, 8)} ${measureUnit(measure)}`, netText: num(batch.net_measure), poolText: num(batch.pool_measure), allocatedText: num(batch.allocated_measure), leftText: num(batch.left_measure),
    issuedText: String(batch.issued_at || '').replace('T', ' ').slice(5, 16),
    allocations: (batch.allocations || []).map(a => Object.assign({}, a, { measure: num(a.measure) })),
  });
}

Page({
  openRemnantReceipt(event) { const id = Number(event.currentTarget.dataset.id); if (id) wx.navigateTo({ url: '/pages/warehouse/inbound/index?kind=cutting_remnant&id=' + id }); },
  data: {
    tab: 'demand', loading: true, busy: false, error: '', items: [], batches: [], openCount: 0, page: 1, lastPage: 1,
    runStatus: '', runHint: '', canIssue: false, canManage: false,
    panel: '', current: null, keyword: '', rows: [], sourcePage: 1, sourceLastPage: 1, sourceLoading: false, sourceError: '',
    picked: {}, pickedCount: 0, pickedMeasureText: '0',
    batch: null, remnants: [], remark: '', confirmed: false, locatorOpen: false, locatorIndex: -1, locatorValue: {},
  },
  onLoad(options) {
    this.runId = Number(options.run_id || 0) || null;
    this.autoItem = Number(options.item_id || 0) || null;
    if (options.tab === 'batches') this.setData({ tab: 'batches' });
  },
  onShow() {
    if (view.resumingScan(this)) return;
    this.load();
  },
  onPullDownRefresh() { this.load().finally(() => wx.stopPullDownRefresh()); },
  stop() {},

  load() {
    const sequence = this.loadSequence = (this.loadSequence || 0) + 1;
    const filters = this.runId ? { cutting_run_id: this.runId } : {};
    this.setData({ loading: true, error: '' });
    return Promise.all([production.sharedCuttingDemand(filters), production.sharedCuttings({ ...filters, page: this.data.page, per_page: 10 })]).then(([demand, list]) => {
      if (sequence !== this.loadSequence) return;
      const data = demand.data || demand;
      const run = data.cutting_run;
      if (this.runId && (!run || Number(run.id) !== this.runId)) throw new Error('未能核对开料批次，请刷新后重试。');
      const canManage = Boolean(this.runId && data.can_manage);
      const canIssue = canManage && run.status === 'running';
      let runHint = '全厂待切需求汇总，仅供查看。请从「集中开料」选择具体批次后领用原料。';
      if (run) {
        const state = runLabels[run.status] || '状态异常';
        const action = canIssue ? '仅显示本批 BOM 可用的板件需求。' : run.status === 'running' ? '当前账号仅可查看。' : '不可继续选料领用。';
        runHint = `批次 ${run.run_no} · ${state}，${action}`;
      }
      const opened = this.data.items.filter(i => i.open).map(i => i.item_id);
      const items = (data.items || []).map(item => Object.assign({}, item, {
        needText: num(item.need_measure), poolText: num(item.pool_measure), shortText: num(item.short_measure), short: Number(item.short_measure) > 0.0005, unitText: measureUnit(item.measure_unit || 'm2'),
        open: opened.includes(item.item_id),
        lines: (item.lines || []).map(line => Object.assign({}, line, { sizeText: partSize(line), startText: String(line.planned_start_date || '').slice(5, 10) })),
      }));
      const batches = (list.data || []).map(batchView);
      if (!canIssue && this.data.panel === 'sources') this.closePanel();
      this.setData({ items, batches, runHint, runStatus: run ? run.status : '', canIssue, canManage,
        openCount: batches.filter(b => ['issued', 'awaiting_confirm'].includes(b.status)).length, lastPage: list.last_page || 1, loading: false });
      if (this.autoItem && canIssue) {
        // 直达的管材或提前备料可能没有工单板件需求，只信任服务端返回的本批原料。
        const current = items.find(i => Number(i.item_id) === this.autoItem) || run.material_items.find(i => Number(i.item_id) === this.autoItem);
        this.autoItem = null;
        if (current) this.openSourcesFor(current);
        else wx.showToast({ title: '该原料不在本批可领用范围内', icon: 'none' });
      }
    }).catch(error => {
      if (sequence !== this.loadSequence) return;
      if (this.data.panel === 'sources') this.closePanel();
      this.setData({ loading: false, error: view.errorText(error), runHint: '', canIssue: false, canManage: false, items: [], batches: [], openCount: 0 });
    });
  },
  pickTab(event) { this.setData({ tab: event.currentTarget.dataset.tab }); },
  toggleItem(event) {
    const index = Number(event.currentTarget.dataset.index);
    this.setData({ [`items[${index}].open`]: !this.data.items[index].open });
  },
  turnPage(event) {
    const page = this.data.page + Number(event.currentTarget.dataset.delta || 0);
    if (this.data.loading || page < 1 || page > this.data.lastPage) return;
    this.setData({ page });
    this.load();
  },

  openSources(event) { this.openSourcesFor(this.data.items[Number(event.currentTarget.dataset.index)]); },
  openSourcesFor(current) {
    if (!current || this.data.loading || !this.data.canIssue) return;
    this.picks = {};
    this.setData({ panel: 'sources', current: Object.assign({}, current, { unitText: measureUnit(current.measure_unit || 'm2') }), keyword: '', rows: [], sourcePage: 1, picked: {}, pickedCount: 0, pickedMeasureText: '0' });
    this.loadSources(1);
  },
  keywordInput(event) { this.setData({ keyword: event.detail.value }); },
  searchSources() { this.loadSources(1); },
  moreSources() { if (this.data.sourcePage < this.data.sourceLastPage && !this.data.sourceLoading) this.loadSources(this.data.sourcePage + 1); },
  loadSources(page) {
    if (!this.data.canIssue || this.data.panel !== 'sources') return;
    const sequence = this.sourceSequence = (this.sourceSequence || 0) + 1;
    this.setData({ sourceLoading: true, sourceError: '' });
    return production.sharedCuttingSources({ item_id: this.data.current.item_id, cutting_run_id: this.runId, keyword: this.data.keyword, page, per_page: 10 }).then(response => {
      if (sequence !== this.sourceSequence || this.data.panel !== 'sources') return;
      const rows = (response.data || []).map(row => {
        const available = num(row.available_qty) + ' ' + sourceUnit(row);
        const inventoryUnit = row.inventory_unit_name || row.inventory_unit_code || measureUnit(row.inventory_unit_kind);
        const inventoryQty = row.physical_material_id ? Number(row.available_qty) * Number(row.inventory_qty || 1) : row.inventory_available_qty;
        return Object.assign({}, row, {
          sizeText: sizeText(row), measureText: num(row.measure_qty, 8), unitText: measureUnit(row.measure_unit),
          countUnitText: sourceUnit(row), countable: !row.physical_material_id,
          availableText: inventoryQty != null && inventoryUnit && inventoryUnit !== sourceUnit(row)
            ? num(inventoryQty) + ' ' + inventoryUnit + '（可领 ' + available + '）' : available,
        });
      });
      this.setData({ rows: page === 1 ? rows : this.data.rows.concat(rows), sourcePage: page, sourceLastPage: response.last_page || 1, sourceLoading: false });
    }).catch(error => {
      if (sequence !== this.sourceSequence || this.data.panel !== 'sources') return;
      this.setData({ sourceLoading: false, sourceError: view.errorText(error) });
      if (error.errorCode === 'cutting_run_required') this.load();
    });
  },
  toggleSource(event) {
    const row = this.data.rows.find(item => item.source_key === event.currentTarget.dataset.key);
    if (!row) return;
    if (this.picks[row.source_key]) delete this.picks[row.source_key]; else this.picks[row.source_key] = Object.assign({}, row, { qty: row.unit_kind === 'm' || row.unit_kind === 'm2' ? String(row.available_qty) : String(Math.min(1, Number(row.available_qty))) });
    this.updatePicked();
  },
  pickedQtyInput(event) {
    const row = this.picks[event.currentTarget.dataset.key];
    if (!row) return;
    row.qty = event.detail.value;
    this.updatePicked();
  },
  updatePicked() {
    const list = Object.values(this.picks);
    const picked = {};
    list.forEach(r => { picked[r.source_key] = r; });
    this.setData({ picked, pickedCount: list.length, pickedMeasureText: num(list.reduce((s, r) => s + Number(r.measure_qty || 0) * Number(r.qty || 0), 0), 8) });
  },
  commandKey(name, payload) {
    const signature = JSON.stringify(payload);
    this.commands = this.commands || {};
    if (!this.commands[name] || this.commands[name].signature !== signature) this.commands[name] = { signature, key: keyOf() };
    return this.commands[name].key;
  },
  issue() {
    const list = Object.values(this.picks || {});
    if (this.data.busy || this.data.loading || !this.data.canIssue || !list.length) return;
    for (const row of list) {
      const qty = Number(row.qty);
      const max = row.physical_material_id ? 1 : Number(row.available_qty);
      if (!Number.isFinite(qty) || qty <= 0 || qty > max + 1e-8 || (row.physical_material_id || ['sheet', 'root'].includes(row.unit_kind)) && !Number.isInteger(qty)
        || (['m', 'm2'].includes(row.unit_kind) && !/^\d+(?:\.\d{1,4})?$/.test(String(qty)))) {
        wx.showToast({ title: `${row.physical_no || row.batch_no || row.source_key}：请核对领用量，余料最多四位小数`, icon: 'none' }); return;
      }
    }
    const sourceCount = list.reduce((sum, row) => sum + (!row.physical_material_id && ['root', 'sheet'].includes(row.unit_kind) ? Math.ceil(Number(row.qty)) : 1), 0);
    if (sourceCount > 200) { wx.showToast({ title: '单次最多领用 200 条实际来源，请分批领用', icon: 'none' }); return; }
    const sources = [];
    list.forEach(row => {
      const source = { source_key: row.source_key, inventory_balance_id: row.inventory_balance_id, physical_material_id: row.physical_material_id, source_version: row.source_version, qty: String(row.qty) };
      if (!row.physical_material_id && ['root', 'sheet'].includes(row.unit_kind)) {
        for (let i = 0; i < Number(row.qty); i++) sources.push(Object.assign({}, source, { source_key: `${row.source_key}:${i + 1}`, qty: '1' }));
      } else sources.push(source);
    });
    const payload = { item_id: this.data.current.item_id, cutting_run_id: this.runId, sources };
    payload.idempotency_key = this.commandKey('issue', payload);
    view.modal(this, {
      title: '确认领用原料',
      subtitle: '切割完成后请在「开料批次」中登记余料',
      kvRows: [
        { k: '领用原料', v: this.data.current.item_name },
        { k: '来源条数', v: `${list.length} 条`, red: true },
        { k: '合计投入', v: `${this.data.pickedMeasureText} ${this.data.current.unitText}`, red: true },
      ],
      confirmText: '确认领出',
      success: res => {
        if (!res.confirm || !this.data.canIssue || this.data.loading || this.data.busy) return;
        this.setData({ busy: true });
        production.sharedCuttingIssue(payload).then(response => {
          this.commands.issue = null;
          wx.showToast({ title: '原料已领出，完成后请登记余料', icon: 'none', duration: 2500 });
          this.setData({ panel: '', tab: 'batches', page: 1 });
          const batch = response.data;
          return this.load().then(() => { if (batch && batch.id) this.openBatchById(batch.id); });
        }).catch(error => {
          if (error.errorCode === 'cutting_run_required') this.load();
          view.modal(this, { theme: 'warn', title: '领料失败', content: view.errorText(error), showCancel: false });
        })
          .finally(() => this.setData({ busy: false }));
      } });
  },

  openBatch(event) { this.openBatchById(Number(event.currentTarget.dataset.id)); },
  openBatchById(id) {
    return production.sharedCutting(id).then(response => {
      const batch = batchView(response.data || response);
      batch.editable = this.data.canManage && Number(batch.cutting_run_id) === this.runId && batch.editable;
      const saved = (batch.remnants || []).length ? batch.remnants : batch.remnant_receipt?.requested_lines || [];
      const remnants = (batch.inputs || []).map(input => Object.assign({ source_key: input.source_key, physical_no: input.physical_no || input.batch_no || input.source_key, sizeText: sizeText(input),
        input_measure: Number(input.input_measure), measure_qty: '', warehouse_id: input.warehouse_id, warehouse_name: input.warehouse_name, location_id: input.location_id, location_name: input.location_name },
        saved.find(row => row.source_key === input.source_key) || {}, { input_measure: Number(input.input_measure), physical_no: input.physical_no || input.batch_no || input.source_key, unitText: measureUnit(input.measure_unit) }));
      this.setData({ panel: 'batch', batch, remnants, remark: batch.remark || '', confirmed: false });
    }).catch(error => view.modal(this, { theme: 'warn', title: '读取失败', content: view.errorText(error), showCancel: false }));
  },
  remnantInput(event) {
    this.setData({ [`remnants[${Number(event.currentTarget.dataset.index)}].measure_qty`]: event.detail.value, confirmed: false });
  },
  returnAll() {
    if (this.data.busy || !this.data.batch || !this.data.batch.editable) return;
    this.setData({ remnants: this.data.remnants.map(row => Object.assign({}, row, { measure_qty: String(this.data.batch.inputs.find(input => input.source_key === row.source_key).input_measure) })),
      remark: '误领未切，原料全额退回', confirmed: false });
  },
  remarkInput(event) { this.setData({ remark: event.detail.value }); },
  toggleConfirmed() { this.setData({ confirmed: !this.data.confirmed }); },
  openLocator(event) {
    const index = Number(event.currentTarget.dataset.index);
    const row = this.data.remnants[index];
    this.setData({ locatorOpen: true, locatorIndex: index, locatorValue: row.warehouse_id ? { warehouse_id: row.warehouse_id, warehouse_name: row.warehouse_name, location_id: row.location_id, location_name: row.location_name } : {} });
  },
  chooseLocator(event) {
    const value = event.detail || {};
    const index = this.data.locatorIndex;
    this.setData({ locatorOpen: false, confirmed: false,
      [`remnants[${index}].warehouse_id`]: value.warehouse_id, [`remnants[${index}].warehouse_name`]: value.warehouse_name,
      [`remnants[${index}].location_id`]: value.location_id, [`remnants[${index}].location_name`]: [value.location_code, value.location_name].filter(Boolean).join(' ') });
  },
  closeLocator() { this.setData({ locatorOpen: false }); },
  settle() {
    const batch = this.data.batch;
    if (this.data.busy || !this.data.canManage || !batch || !batch.editable || !this.data.confirmed) return;
    const rows = this.data.remnants;
    for (const row of rows) {
      const qty = String(row.measure_qty).trim();
      if (qty === '' || !/^\d+(\.\d{1,12})?$/.test(qty)) { wx.showToast({ title: `${row.physical_no} 余料请填写有效数值（无余料填 0）`, icon: 'none' }); return; }
      if (Number(qty) > row.input_measure + 1e-8) { wx.showToast({ title: `${row.physical_no} 余料不可超过实际投入`, icon: 'none' }); return; }
      if (Number(qty) > 0 && !row.location_id) { wx.showToast({ title: `${row.physical_no} 存在余料，请选择回库库位`, icon: 'none' }); return; }
    }
    const payload = { expected_version: batch.business_version, confirmed: true, remark: String(this.data.remark || '').trim() || null,
      remnants: rows.map(r => Object.assign({ source_key: r.source_key, measure_qty: String(r.measure_qty).trim() },
        Number(r.measure_qty) > 0 ? { warehouse_id: r.warehouse_id, location_id: r.location_id } : {})) };
    payload.idempotency_key = this.commandKey('settle', payload);
    this.setData({ busy: true });
    production.sharedCuttingSettle(batch.id, payload).then(response => {
      this.commands.settle = null;
      const result = response.data || response;
      wx.showToast({ title: result.status === 'awaiting_confirm' ? '余料已保存，完成下料登记后结算' : '余料已登记结算', icon: 'none', duration: 2500 });
      this.setData({ panel: '' });
      return this.load();
    }).catch(error => view.modal(this, { theme: 'warn', title: '登记失败', content: view.errorText(error), showCancel: false }))
      .finally(() => this.setData({ busy: false }));
  },
  closePanel() { this.setData({ panel: '' }); },
});
