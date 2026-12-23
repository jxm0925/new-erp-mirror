// 自由开料的产出按 MCR 批号入库。历史 BOM 批次继续走原来的件数与余料结算。
const production = require('../../../services/production');
const view = require('../../../utils/warehouse-page');
const { createClientCommandId } = require('../../../utils/erp-request');

const toast = title => wx.showToast({ title, icon: 'none', duration: 2400 });
const specText = item => Array.from(new Set([item.item_code, item.spec, item.model, item.material_grade].filter(Boolean))).join(' · ');
const validQty = value => /^(?:\d{1,10}|\d{0,10}\.\d{1,4})$/.test(value);
const elapsedText = minutes => {
  const seconds = Math.max(0, Math.round(minutes * 60));
  const two = n => String(n).padStart(2, '0');
  return [Math.floor(seconds / 3600), Math.floor(seconds / 60) % 60, seconds % 60].map(two).join(':');
};
const hm = minutes => {
  const m = Math.max(0, Math.round(Number(minutes || 0)));
  return m >= 60 ? `${Math.floor(m / 60)} 小时 ${m % 60} 分` : `${m} 分钟`;
};
const num = v => String(Math.round(Number(v || 0) * 10000) / 10000);
// 库存与成本采用实际领用来源和净耗，BOM用量只提供加工参考。
const materialText = (l, input) => {
  const unit = l.unit_name || '';
  if (l.material_qty !== undefined && l.material_qty !== null) return { text: `已扣库存 ${num(l.material_qty)}${unit} · 未领 ${num(l.left_material_qty)}${unit}`, short: false };
  if (l.source_tracked || l.physical) return { text: '请先选择实际原料或余料，并登记本次余料', short: false };
  if (l.material_per_piece === null || l.material_per_piece === undefined) return { text: '', short: false };
  // 旧开料记录沿用冻结时的数量扣料方式，避免更换历史来源口径。
  const need = Number(l.material_per_piece) * Number(input || 0);
  const stock = Number(l.stock_available || 0);
  return { text: `切完扣库存约 ${num(need)}${unit}（仓库可用 ${num(stock)}${unit}）`, short: need > stock + 0.00001 };
};
const lineView = (l, input) => { const m = materialText(l, input); return Object.assign({}, l, { input: String(input), materialText: m.text, materialShort: m.short }); };
const sizeText = l => l.total_length_mm ? `总长 ${Number(l.total_length_mm)}mm` : [l.length_mm, l.width_mm, l.thickness_mm].filter(v => v !== null && v !== undefined).map(Number).join('×') + 'mm';

function runView(run) {
  const inputs = (run.inputs || []).map(row => Object.assign({}, row, {
    qtyText: view.quantity(row.qty), specText: specText(row), timeText: view.dateTime(row.created_at).slice(5, 16),
  }));
  return Object.assign({}, run, {
    free: run.mode === 'free_stock',
    editable: run.status === 'running' && !!run.can_operate,
    outputText: view.quantity(run.output_qty),
    inputs, activeCount: inputs.filter(row => row.status === 'active').length,
    material_items: run.material_items || run.sheet_items || [],
    laborText: hm(run.labor_minutes), allocatedText: hm(run.allocated_minutes),
    startedText: view.dateTime(run.started_at).slice(5, 16), finishedText: view.dateTime(run.finished_at).slice(5, 16),
    lines: (run.lines || []).map(l => lineView(Object.assign({}, l, { sizeText: sizeText(l) }), l.actual_pieces)),
  });
}

Page({
  data: {
    tab: 'runs', canCreate: false, loading: true, busy: false, error: '', runs: [], page: 1, lastPage: 1,
    picker: null, categories: [], categoryPage: 0, categoryLast: 1, categoryLoading: false, categoryError: false,
    run: null, liveText: '', outputQty: '', zeroOutput: false, finishRemark: '', locatorOpen: false, location: {},
  },

  onLoad(options) {
    this.initialId = Number(options.id);
    this.querySequence = 0;
    this.listSequence = 0;
  },
  onShow() {
    this.hidden = false;
    const canCreate = ['production.task.execute', 'production.work_order.edit'].some(view.permissions());
    this.setData({ canCreate });
    if (!canCreate && this.data.tab === 'new') {
      this.querySequence++;
      this.setData({ tab: 'runs', picker: null });
    }
    if (this.data.tab === 'runs') this.load();
    const id = this.initialId || (this.data.run && this.data.run.id);
    this.initialId = 0;
    if (this.data.run) this.resumeTick();
    if (id && !this.data.busy && !this.data.picker && !this.data.locatorOpen) this.openRun(id);
  },
  onHide() { this.hidden = true; this.stopTick(); },
  onUnload() { this.unloaded = true; this.stopTick(); },
  onPullDownRefresh() {
    const { busy, picker, run } = this.data;
    if (busy || (picker && picker.item)) return wx.stopPullDownRefresh();
    const task = picker ? this.search(picker.page) : run ? this.openRun(run.id) : this.load();
    task.finally(() => wx.stopPullDownRefresh());
  },
  stop() {},

  async load() {
    const sequence = ++this.listSequence;
    this.setData({ loading: true, error: '' });
    try {
      const list = await production.cuttingRuns({ page: this.data.page, per_page: 10 });
      if (this.unloaded || sequence !== this.listSequence) return;
      this.setData({ runs: (list.data || []).map(runView), lastPage: list.last_page || 1, loading: false });
    } catch (error) {
      if (!this.unloaded && sequence === this.listSequence) this.setData({ loading: false, error: view.errorText(error) });
    }
  },
  pickTab(event) {
    const tab = event.currentTarget.dataset.tab;
    if (this.data.busy || this.data.tab === tab) return;
    this.setData({ tab });
    if (tab === 'new') this.openPicker(false);
    else {
      this.closePicker();
      this.load();
    }
  },
  turnPage(event) {
    const page = this.data.page + Number(event.currentTarget.dataset.delta);
    if (page < 1 || page > this.data.lastPage || this.data.loading) return;
    this.setData({ page });
    this.load();
  },

  // 产出、原料共用单选和服务端分页，分类条按需加载，切换筛选后丢弃过期响应。
  openInput() {
    if (this.data.busy || !this.data.run.editable) return;
    this.openPicker(true);
  },
  openPicker(raw) {
    this.setData({ picker: { raw, category: 0, keyword: '', query: '', page: 1, last: 1, rows: [], item: null } });
    if (!this.data.categories.length) this.moreCategories();
    this.search();
  },
  closePicker() {
    if (this.data.busy) return;
    this.querySequence++;
    this.setData({ picker: null });
    if (this.data.run && this.retryInput) this.refreshRun();
  },
  async moreCategories() {
    const { categoryPage, categoryLast, categoryLoading } = this.data;
    if (categoryLoading || categoryPage >= categoryLast) return;
    this.setData({ categoryLoading: true, categoryError: false });
    try {
      const { data } = await production.cuttingRunMaterialCategories({ page: categoryPage + 1, per_page: 10 });
      if (!this.unloaded) this.setData({
        categories: this.data.categories.concat(data.list), categoryPage: Number(data.current_page), categoryLast: Number(data.last_page),
      });
    } catch (error) {
      if (!this.unloaded) this.setData({ categoryError: true });
    } finally {
      if (!this.unloaded) this.setData({ categoryLoading: false });
    }
  },
  editPicker(event) {
    if (!this.data.busy) this.setData({ ['picker.' + event.currentTarget.dataset.field]: event.detail.value });
  },
  filterItems(event) {
    const { category, page, clear } = event.currentTarget.dataset;
    if (clear) this.setData({ 'picker.keyword': '' });
    if (category !== undefined) this.setData({ 'picker.category': Number(category) });
    this.search(Number(page) || 1);
  },
  async search(page = 1) {
    const { picker, busy } = this.data;
    if (busy || !picker) return;
    const sequence = ++this.querySequence;
    const query = picker.keyword.trim();
    if (query !== picker.query) page = 1;
    this.setData({ 'picker.item': null, 'picker.rows': [], 'picker.query': query, 'picker.loading': true, 'picker.error': '' });
    try {
      const get = picker.raw ? production.cuttingRunMaterialCandidates : production.cuttingRunOutputItems;
      const { data } = await get({ category_id: picker.category || undefined, keyword: query, page, per_page: 10 });
      if (this.unloaded || this.querySequence !== sequence) return;
      this.setData({
        'picker.loading': false, 'picker.page': Number(data.current_page), 'picker.last': Number(data.last_page),
        'picker.rows': data.list.map(item => Object.assign({}, item, {
          specText: specText(item), availableText: view.quantity(item.available_qty),
        })),
      });
      if (!picker.raw) wx.pageScrollTo({ scrollTop: 0, duration: 0 });
    } catch (error) {
      if (!this.unloaded && this.querySequence === sequence) this.setData({ 'picker.loading': false, 'picker.error': view.errorText(error) });
    }
  },
  chooseItem(event) {
    const { picker, busy } = this.data;
    const item = picker.rows[Number(event.currentTarget.dataset.index)];
    if (busy || !item) return;
    if (picker.raw) {
      this.setData({ 'picker.item': item, 'picker.qty': '', 'picker.remark': '' });
      return;
    }
    view.modal(this, {
      mode: 'input', title: '新建开料批次', infoMain: item.item_name, infoRight: item.unit_name, infoSub: item.specText,
      placeholderText: '开料备注（选填）', confirmText: '开始计时',
      success: res => {
        if (!res.confirm || this.hidden || this.data.busy) return;
        const payload = { mode: 'free_stock', output_item_id: item.id, remark: res.content.trim() || null };
        this.submit(() => production.cuttingRunStart(payload), '已开始开料并计时', '启动失败');
      },
    });
  },
  async openRun(id) {
    if (this.data.busy) return;
    this.setData({ busy: true });
    try {
      const response = await production.cuttingRun(id);
      if (!this.unloaded) this.showRun(response.data);
    } catch (error) {
      if (!this.unloaded) view.modal(this, { theme: 'warn', title: '读取失败', content: view.errorText(error), showCancel: false });
    } finally {
      if (!this.unloaded) this.setData({ busy: false });
    }
  },
  openRunTap(event) { this.openRun(Number(event.currentTarget.dataset.id)); },
  refreshRun() { this.openRun(this.data.run.id); },
  showRun(raw) {
    const run = runView(raw);
    const same = this.data.run && this.data.run.id === run.id;
    if (this.retryInput && run.inputs.some(row => row.client_command_id === this.retryInput.id)) this.retryInput = null;
    if (same && !run.free && run.editable) {
      const counts = new Map(this.data.run.lines.map(line => [line.line_key, line.input]));
      run.lines = run.lines.map(line => counts.has(line.line_key) ? lineView(line, counts.get(line.line_key)) : line);
    }
    // 计时、登记和撤销都返回新版本。重绘时保留尚未提交的入库数量、库位和损耗原因。
    const draft = same ? {} : { finishRemark: run.free ? '' : run.remark || '', outputQty: '', zeroOutput: false, location: {} };
    this.loadedAt = Date.now();
    this.setData(Object.assign({ run, picker: null, tab: 'runs' }, draft));
    this.resumeTick();
  },
  resumeTick() {
    this.stopTick();
    this.tick();
    const { run } = this.data;
    if (!this.hidden && run.status === 'running' && run.people.some(p => p.timing)) {
      this.timer = setInterval(() => this.tick(), 1000);
    }
  },
  tick() {
    const { run } = this.data;
    const now = Date.now();
    let minutes = Number(run.labor_minutes);
    const change = {};
    let expired = false;
    run.people.forEach((person, index) => {
      // labor_minutes 已含当次计时的前半段。仅追加打开详情后的有效时间，单段封顶 4 小时。
      const deadline = (Date.parse(person.started_at) || this.loadedAt) + 4 * 3600000;
      if (person.live && now >= deadline) expired = true;
      const extra = person.timing ? Math.max(0, Math.min(deadline, now) - this.loadedAt) / 60000 : 0;
      minutes += extra;
      change['run.people[' + index + '].minutesText'] = elapsedText(Number(person.labor_minutes) + extra);
      change['run.people[' + index + '].live'] = person.timing && now < deadline;
    });
    change.liveText = elapsedText(minutes);
    this.setData(change);
    if (expired && !this.data.picker && !this.data.locatorOpen) this.refreshRun();
  },
  stopTick() { clearInterval(this.timer); this.timer = null; },
  closePanel() {
    if (this.data.busy) return;
    this.stopTick();
    this.setData({ run: null });
    this.load();
  },
  timing(event) {
    const action = event.currentTarget.dataset.action;
    const { run } = this.data;
    this.submit(() => production.cuttingRunAction(run.id, { action }), action === 'start' ? '开始计时' : '已暂停', '操作失败');
  },

  // 超时可能发生在正式过账之后。同批次、相同参数的重试必须沿用原命令号。
  command(slot, payload) {
    const key = JSON.stringify([this.data.run.id, payload]);
    if (!this[slot] || this[slot].key !== key) this[slot] = { key, id: createClientCommandId('cut-run') };
    payload.client_command_id = this[slot].id;
    return payload;
  },
  async submit(send, success, failure, slot) {
    if (this.data.busy || this.hidden) return;
    this.setData({ busy: true });
    try {
      const response = await send();
      if (this.unloaded) return;
      if (slot) this[slot] = null;
      if (this.data.tab === 'new') this.setData({ page: 1 });
      this.showRun(response.data);
      toast(success || response.message || '已结束');
    } catch (error) {
      if (this.unloaded) return;
      const unknown = !error.statusCode || error.statusCode >= 500;
      if (slot && !unknown) this[slot] = null;
      const details = error.details || {};
      if (slot === 'retryInput' && Number(details.short_qty) > 0) {
        const unit = details.unit_name || this.data.picker.item.unit_name;
        this.setData({ 'picker.item.availableText': view.quantity(details.available_qty) });
        view.modal(this, {
          theme: 'warn', title: '可用库存不足', showCancel: false,
          infoMain: '可用 ' + view.quantity(details.available_qty) + ' ' + unit,
          infoSub: '还差 ' + view.quantity(details.short_qty) + ' ' + unit + '，请催仓库先办理入库后再登记。',
        });
      } else {
        view.modal(this, {
          theme: 'warn', title: unknown ? '请核对操作结果' : failure, showCancel: false,
          content: unknown ? '请刷新核对批次记录。' + (slot ? '保留原内容重试不会重复过账。' : '') : view.errorText(error),
        });
      }
    } finally {
      if (!this.unloaded) this.setData({ busy: false });
    }
  },
  submitInput() {
    const { picker, run, busy } = this.data;
    if (busy || !picker.item || !run.editable) return;
    const qty = picker.qty.trim();
    if (!validQty(qty) || Number(qty) <= 0) return toast('实耗须大于 0，最多 4 位小数');
    const payload = this.command('retryInput', { item_id: picker.item.id, qty: String(Number(qty)), remark: picker.remark.trim() || null });
    this.submit(() => production.cuttingRunInput(run.id, payload), '已登记并扣库', '登记失败', 'retryInput');
  },
  revokeInput(event) {
    const { run, busy } = this.data;
    const input = run.inputs[Number(event.currentTarget.dataset.index)];
    if (busy || !input.can_revoke) return;
    view.modal(this, {
      theme: 'danger', title: '撤销这笔原料实耗？', confirmText: '确认撤销',
      infoMain: input.item_name, infoSub: [input.specText, input.operator_name, input.timeText].filter(Boolean).join(' · '),
      content: `将按原批次和库位退回 ${input.qtyText} ${input.unit_name}，冲回本笔材料成本。`,
      success: res => {
        if (res.confirm) this.submit(() => production.revokeCuttingRunInput(run.id, input.id), '已撤销并退回库存', '撤销失败');
      },
    });
  },
  outputInput(event) {
    const outputQty = event.detail.value.trim();
    this.setData({ outputQty, zeroOutput: validQty(outputQty) && Number(outputQty) === 0 });
  },
  openLocator() { if (!this.data.busy) this.setData({ locatorOpen: true }); },
  closeLocator() { this.setData({ locatorOpen: false }); },
  chooseLocator(event) { this.setData({ location: event.detail, locatorOpen: false }); },
  finishRemarkInput(event) { this.setData({ finishRemark: event.detail.value }); },
  finish() {
    const { run, busy, outputQty, zeroOutput, location, finishRemark } = this.data;
    if (busy || !run.editable) return;
    if (!run.free) return this.finishBom();
    if (!validQty(outputQty)) return toast('请输入实际产出数量，最多 4 位小数');
    if (!zeroOutput && !run.activeCount) return toast('请先登记至少一笔原料实耗');
    if (!zeroOutput && !location.location_id) return toast('请选择入库仓库和库位');
    if (zeroOutput && !finishRemark.trim()) return toast('请填写切废或损耗原因');
    const payload = { output_qty: String(Number(outputQty)), remark: finishRemark.trim() || null };
    const rows = [{ k: '产出数量', v: payload.output_qty + ' ' + run.output_unit_name, red: true }];
    if (zeroOutput) rows.push({ k: '损耗原因', v: payload.remark });
    else {
      payload.warehouse_id = location.warehouse_id;
      payload.location_id = location.location_id;
      rows.push({ k: '入库位置', v: location.warehouse_name + ' / ' + location.location_name });
    }
    this.confirmFinish(run, payload, {
      title: zeroOutput ? '确认零产出结束？' : '确认切完并入库？',
      subtitle: zeroOutput ? '停止全部计时，保留原料实耗，不生成入库流水。' : '停止全部计时，按本批原料实耗结转成本。',
      infoMain: run.output_item_name, infoSub: run.run_no, kvRows: rows,
      confirmText: zeroOutput ? '零产出结束' : '确认入库',
    });
  },
  confirmFinish(run, fields, options) {
    view.modal(this, Object.assign({}, options, {
      success: res => {
        if (!res.confirm || this.data.busy) return;
        const payload = this.command('retryFinish', Object.assign({ action: 'finish', expected_version: run.business_version }, fields));
        this.submit(() => production.cuttingRunAction(run.id, payload), '', '结束失败', 'retryFinish');
      },
    }));
  },
  piecesInput(event) {
    const index = Number(event.currentTarget.dataset.index);
    this.setData({ [`run.lines[${index}]`]: lineView(this.data.run.lines[index], event.detail.value) });
  },
  finishBom() {
    const run = this.data.run;
    const lines = [];
    for (const l of run.lines) {
      const v = String(l.input).trim();
      if (!/^\d+$/.test(v)) { wx.showToast({ title: `${l.component_item_name} 的产出件数须为整数`, icon: 'none' }); return; }
      lines.push({ line_key: l.line_key, actual_pieces: Number(v) });
    }
    const total = lines.reduce((s, l) => s + l.actual_pieces, 0);
    if (!total && (run.sheet_batches || []).some(batch => batch.status === 'issued')) {
      wx.showToast({ title: '零产出请先逐批登记实际余料', icon: 'none' }); return;
    }
    const short = run.lines.filter(l => l.materialShort);
    if (short.length) { view.modal(this, { theme: 'warn', title: '库存不够', content: short.map(l => `${l.component_item_name} ${l.sizeText}：${l.materialText}`).join('\n') + '\n请先办好入库再结束。', showCancel: false }); return; }

    this.confirmFinish(run, { lines, remark: this.data.finishRemark.trim() || null }, {
      title: '确认开料完工结算',
      subtitle: '停止全部人员计时，锁定产出件数，并按已选来源及实际余料结算库存成本。',
      kvRows: [{ k: '合计产出件数', v: total + ' 件', red: true }, { k: '累计作业工时', v: this.data.liveText }],
      confirmText: '确认完工',
    });
  },
  cancelRun() {
    const { run, busy, finishRemark } = this.data;
    if (busy || !run.can_cancel) return;
    view.modal(this, {
      theme: 'danger', title: '作废当前开料批次', infoMain: run.run_no,
      infoSub: run.free ? '作废将停止全部人员计时，无法继续登记。'
        : '已有领料请先逐批登记实际余料。误领未切须全额退回，零产出有净耗须填写切废原因。作废将结算余料并停止全部人员计时。',
      confirmText: '确认作废',
      success: res => {
        if (!res.confirm) return;
        const payload = { action: 'cancel', expected_version: run.business_version, remark: finishRemark.trim() || null };
        this.submit(() => production.cuttingRunAction(run.id, payload), '已作废', '作废失败');
      },
    });
  },
  openSheet(event) {
    const item = this.data.run.material_items[Number(event.currentTarget.dataset.index)];
    wx.navigateTo({ url: `/pages/production/shared-cutting/index?run_id=${this.data.run.id}&item_id=${item.item_id}&item_name=${encodeURIComponent(item.item_name)}&measure_unit=${item.measure_unit}&mode=${item.mode}` });
  },
  openSheetBatches() { wx.navigateTo({ url: `/pages/production/shared-cutting/index?run_id=${this.data.run.id}&tab=batches` }); },
});
