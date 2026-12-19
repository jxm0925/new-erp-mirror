const production = require('../../../services/production');
const view = require('../../../utils/warehouse-page');
const { buildSpecText } = require('./task-format');
const drawingTypes = ['pdf', 'png', 'jpg', 'jpeg', 'webp', 'gif', 'dwg', 'dxf', 'step', 'stp', 'zip'];

async function pickedDrawing(file, photoNo) {
  const path = file.tempFilePath || file.path;
  if (!path || !file.size) throw new Error('无法读取图纸，请重新选择。');
  if (file.size > 50 * 1024 * 1024) throw new Error('单份图纸不能超过 50 MB。');
  let name = file.name;
  if (!name && file.tempFilePath) {
    let extension = (path.match(/\.(png|jpe?g|webp|gif)$/i) || [])[1];
    if (!extension) {
      extension = await new Promise((resolve, reject) => wx.getImageInfo({
        src: path, success: image => resolve(image.type),
        fail: () => reject(new Error('无法识别图片格式，请重新选择。')),
      }));
    }
    name = `现场照片${photoNo}.${extension}`;
  }
  const suffix = ((name || '').match(/\.([a-z0-9]+)$/i) || [])[1];
  if (!suffix || !drawingTypes.includes(suffix.toLowerCase())) throw new Error('请选择 PDF、PNG、JPG、JPEG、WEBP、GIF、DWG、DXF、STEP、STP 或 ZIP 图纸。');
  const size = file.size < 1048576 ? `${Math.ceil(file.size / 1024)} KB` : `${(file.size / 1048576).toFixed(1)} MB`;
  return { name, path, size };
}

// 方法仍由原 Page 实例执行，保留事件名、状态与统一提交入口。
module.exports = {
  planMediaChanged(event) { this.setData({ 'returnForm.planMedia': event.detail.value }); },
  // 将原本冗长的「下料的料还没收齐：xxx 还差 3个、yyy 还差 3个...」或「库存不够：xxx 要 3，仓库可用 0个...」结构化为清晰表格
  buildShortageModal(error, task, options = {}) {
    const t = task || this.data.task || {};
    const semiLookup = {};
    (t.semiRows || []).forEach(r => {
      if (r.component_item_name) {
        semiLookup[r.component_item_name] = {
          spec: r.specText || '标准规格',
          code: r.component_item_code || '',
          cat: 'semi',
          tag: '半成品',
          unit: r.unit_name || '',
          shortText: `${r.gapText || view.quantity(r.gap_qty)}${r.unit_name || ''}`,
        };
      }
    });
    const itemLookup = Object.assign({}, semiLookup);
    (t.materials || []).forEach(m => {
      if (m.component_item_name) {
        const isSemi = Boolean(semiLookup[m.component_item_name]);
        itemLookup[m.component_item_name] = {
          spec: m.specText || (semiLookup[m.component_item_name] && semiLookup[m.component_item_name].spec) || '标准规格',
          code: m.component_item_code || (semiLookup[m.component_item_name] && semiLookup[m.component_item_name].code) || '',
          cat: isSemi ? 'semi' : 'raw',
          tag: isSemi ? '半成品' : (m.cutting ? '开料' : ''),
          unit: m.unit_name || '',
          shortText: `${m.shortText || view.quantity(Math.max(0, Number(m.required_qty || 0) - Number(m.issued_qty || 0)))}${m.unit_name || ''}`,
        };
      }
    });

    const tableRows = [];
    const rawMsg = error ? view.errorText(error) : '';
    const colonIdx = rawMsg.indexOf('：');
    if (colonIdx >= 0) {
      const afterColon = rawMsg.slice(colonIdx + 1);
      const periodIdx = afterColon.indexOf('。');
      const listPart = (periodIdx >= 0 ? afterColon.slice(0, periodIdx) : afterColon).trim();
      const segments = listPart.split('、').map(s => s.trim()).filter(Boolean);
      segments.forEach(seg => {
        const mDiff = seg.match(/^(.+?)\s*还差\s*(.+)$/);
        const mStock = seg.match(/^(.+?)\s*要\s*([^，,]+)[，,]\s*仓库可用\s*(.+)$/);
        if (mDiff) {
          const name = mDiff[1].trim();
          const qtyStr = mDiff[2].trim();
          const meta = itemLookup[name] || {};
          tableRows.push({
            name,
            code: meta.code || '',
            spec: meta.spec || '标准规格',
            qty: `还差 ${qtyStr}`,
            isBadgeQty: true,
            cat: meta.cat || 'raw',
            tag: meta.tag || '',
          });
        } else if (mStock) {
          const name = mStock[1].trim();
          const reqStr = mStock[2].trim();
          const availStr = mStock[3].trim();
          const meta = itemLookup[name] || {};
          tableRows.push({
            name,
            code: meta.code || '',
            spec: meta.spec || '标准规格',
            qty: `要${reqStr} / 存${availStr}`,
            isBadgeQty: true,
            cat: meta.cat || 'raw',
            tag: meta.tag || '',
          });
        }
      });
    }

    // Fallback：从当前页面已加载的本道缺料项构建表格
    if (!tableRows.length) {
      const seenMaterials = new Set();
      (t.semiRows || []).forEach(r => {
        if (Number(r.gap_qty || 0) > 0.00001) {
          seenMaterials.add(r.material_id);
          tableRows.push({
            name: r.component_item_name,
            code: r.component_item_code || '',
            spec: [r.specText, r.positionText].filter(Boolean).join(' · '),
            qty: `还差 ${r.gapText}${r.unit_name || ''}`,
            isBadgeQty: true,
            cat: 'semi',
            tag: '半成品',
          });
        }
      });
      (t.materials || []).forEach(m => {
        if (m.isShort && !seenMaterials.has(m.id)) {
          const isSemi = Boolean(semiLookup[m.component_item_name]);
          tableRows.push({
            name: m.component_item_name,
            code: m.component_item_code || '',
            spec: m.specText || '标准规格',
            qty: `还差 ${m.shortText}${m.unit_name || ''}`,
            isBadgeQty: true,
            cat: isSemi ? 'semi' : 'raw',
            tag: isSemi ? '半成品' : (m.cutting ? '开料' : ''),
          });
        }
      });
    }

    const semiCount = tableRows.filter(r => r.cat === 'semi').length;
    const rawCount = tableRows.filter(r => r.cat !== 'semi').length;
    const tableFilters = (semiCount > 0 && rawCount > 0) ? [
      { key: 'all', label: `全部未齐 (${tableRows.length})` },
      { key: 'semi', label: `自制半成品 (${semiCount})` },
      { key: 'raw', label: `外购/原料 (${rawCount})` },
    ] : [];

    const soNo = t.salesOrderNo || (t.order_info && t.order_info.sales_order_no) || (t.work_order && t.work_order.sales_order_no) || '';
    const woNo = (t.work_order && t.work_order.work_order_no) || '';
    const infoRight = soNo ? `订单 ${soNo}` : (woNo ? `工单 ${woNo}` : '');

    if (options.mode === 'stock_short') {
      return {
        theme: 'warn',
        title: '仓库可用库存不足',
        headerBadge: tableRows.length ? `缺口 ${tableRows.length} 项` : '',
        infoMain: '以下物料当前仓库可用库存不足，暂不可领料',
        infoRight,
        infoSub: '自制半成品请先在「本道用料」中下达半成品子工单；外购件及原料请联系采购或仓管入库。',
        colQtyLabel: '需领 / 可用',
        tableFilters,
        tableRows,
        content: tableRows.length ? '' : rawMsg,
        showCancel: false,
        confirmText: '我知道了',
      };
    }

    return {
      theme: 'warn',
      title: '工序物料待领用',
      headerBadge: tableRows.length ? `还差 ${tableRows.length} 项` : '',
      infoMain: `${t.operation_name || '当前工序'}尚有未收齐物料`,
      infoRight,
      infoSub: '请先领料；仓库没货的请先开半成品子工单或找采购。',
      colQtyLabel: '还差数量',
      tableFilters,
      tableRows,
      content: tableRows.length ? '' : rawMsg,
      confirmText: t.canReceiveMaterials ? '立即领料' : '我知道了',
      showCancel: Boolean(t.canReceiveMaterials),
      cancelText: '暂不领料',
      success: res => { if (res.confirm && t.canReceiveMaterials) this.receiveMaterials(); },
    };
  },
  openShortagePreview() {
    view.modal(this, this.buildShortageModal(null, this.data.task, { mode: 'not_received' }));
  },
  receiveMaterials() {
    const task = this.data.task;
    if (!task || !task.work_order || !task.canReceiveMaterials || this.data.busy) return;
    const ids = this.selectedIds();
    if (!ids.length) { this.setData({ workTab: 'report' }); return wx.showToast({ title: '请先勾选本次领料的编号', icon: 'none' }); }
    this.setData({ busy: true });
    production.receiveMaterials(task.work_order.id, task.id, { unit_ids: ids }).then(response => {
      wx.showToast({ title: response.message || '已领料', icon: 'none', duration: 2500 });
      this.load(true);
    }).catch(error => {
      if (error && error.errorCode === 'stock_short') {
        view.modal(this, this.buildShortageModal(error, this.data.task, { mode: 'stock_short' }));
      } else {
        view.modal(this, { theme: 'warn', title: '领料失败', content: view.errorText(error), showCancel: false });
      }
    }).finally(() => this.setData({ busy: false }));
  },
  signDelivery(e) {
    const id = Number(e.currentTarget.dataset.id);
    const row = (this.data.task.deliveries || []).find(d => d.id === id);
    if (!row) return;
    view.modal(this, {
      title: '确认签收配送物料',
      infoMain: `配送单号：${row.delivery_no}（共 ${row.lineCount || (row.tableRows || []).length} 项物料）`,
      infoSub: '请对照下方物料明细表，核对实物名称、规格型号与数量无误后确认签收：',
      tableRows: row.tableRows || [],
      confirmText: '确认签收',
      success: res => { if (res.confirm) this.deliveryAction(id, 'sign', {}, '已签收'); },
    });
  },
  rejectDelivery(e) {
    const id = Number(e.currentTarget.dataset.id);
    const row = (this.data.task.deliveries || []).find(d => d.id === id);
    view.modal(this, {
      mode: 'input',
      theme: 'danger',
      title: '拒收配送物料',
      infoMain: row ? `配送单号：${row.delivery_no}（共 ${row.lineCount || (row.tableRows || []).length} 项物料）` : '拒收仓库配送物料',
      infoSub: '请核对下方配送物料明细，并选择或填写拒收原因：',
      tableRows: row ? (row.tableRows || []) : [],
      quickTagsLabel: '快捷选择拒收原因：',
      quickTags: ['数量不符', '规格型号不符', '外观磕碰受损', '发错物料'],
      placeholderText: '请填写拒收原因（如数量不符、规格不符、外观受损）',
      inputRequired: true,
      inputRequiredToast: '请填写拒收原因',
      confirmText: '确认拒收',
      success: res => {
        if (!res.confirm) return;
        this.deliveryAction(id, 'reject', { reason: res.content }, '已拒收，等待仓库处理');
      },
    });
  },
  deliveryAction(id, action, payload, okText) {
    production.deliveryAction(id, action, payload).then(response => {
      wx.showToast({ title: response.message || okText, icon: 'none', duration: 2500 });
      this.load(true);
    }).catch(error => { view.modal(this, { theme: 'warn', title: '操作失败', content: view.errorText(error), showCancel: false }); this.load(true); });
  },
  openCancellationReturn(event) { this.openMaterialReturn('cancellation', Number(event.detail.dispositionId || 0)); },
  openMaterialReturn(preferredType, dispositionId) {
    const task = this.data.task;
    if (!task || !task.work_order || this.data.busy) return;
    if (preferredType === 'cancellation' && !dispositionId) return view.modal(this, { title: '请先确定退料编号', content: '请从具体设备或子件的处置记录进入退料。', showCancel: false });
    production.returnOptions(task.work_order.id, task.id, dispositionId ? { disposition_id: dispositionId } : undefined).then(response => {
      const d = response.data || response;
      this.returnOptions = d.materials || [];
      const types = dispositionId ? (d.types || []).filter(t => t.value === 'cancellation') : d.types || [];
      if (dispositionId && !types.length) throw new Error('这个编号当前不能办理处置退料，请返回核对处理进度');
      const type = typeof preferredType === 'string' && types.some(t => t.value === preferredType) ? preferredType : (types.some(t => t.value === 'surplus') ? 'surplus' : (types[0] || {}).value || 'surplus');
      this.setData({ panel: 'return', returnForm: { types, type, dispositionId: dispositionId || 0, unitText: d.unit_serial_no || (d.unit_no ? `第${d.unit_no}个` : ''), rows: [], picked: {}, qty: {}, reason: '', hint: '',
        planActions: d.plan_actions || [], planNeedsReview: Boolean(d.plan_needs_review), planReviewers: d.plan_reviewers || '',
        planAction: '', planMaterial: 0, planStart: 0, planMedia: [], hasMade: false } });
      this.refreshReturnRows();
    }).catch(error => view.modal(this, { theme: 'warn', title: '读取可退物料失败', content: view.errorText(error), showCancel: false }));
  },
  refreshReturnRows() {
    const type = this.data.returnForm.type;
    const hints = { surplus: '余料或领错退回：核准后冲减本工序已领数量。', defective: '来料或半成品不良退回：核准后冲减已领数量，需重新领料。', scrapped: '报废设备拆回可用物料：核准后入库，不冲减原工序已领数量。', cancellation: '订单变更或取消后拆回可用物料，仓库实际接收入库后形成库存。' };
    const rows = (this.returnOptions || []).map(m => {
      const serials = m.by_number ? (m.serials || []).filter(s => type === 'cancellation' || (s.kind === 'scrapped') === (type === 'scrapped')) : [];
      const limitQty = m.by_qty ? Number((m.limits || {})[type] || 0) : 0;
      return Object.assign({}, m, { specText: buildSpecText(m), serials, limitQty, limit: view.quantity(limitQty), showSerials: serials.length > 0, showQty: limitQty > 0 });
    }).filter(m => m.showSerials || m.showQty);
    this.setData({ 'returnForm.rows': rows, 'returnForm.picked': {}, 'returnForm.qty': {}, 'returnForm.hint': hints[type] || '',
      'returnForm.hasMade': type === 'defective' && rows.some(r => r.made), 'returnForm.planAction': '', 'returnForm.planMaterial': 0, 'returnForm.planStart': 0, 'returnForm.planMedia': [] });
  },
  pickPlanAction(event) {
    if (this.data.busy || this.data.uploading) return;
    const action = event.currentTarget.dataset.action;
    this.setData({ 'returnForm.planAction': this.data.returnForm.planAction === action ? '' : action, 'returnForm.planStart': 0, 'returnForm.planMaterial': 0 });
  },
  pickPlanStart(event) {
    this.setData({ 'returnForm.planMaterial': Number(event.currentTarget.dataset.material), 'returnForm.planStart': Number(event.currentTarget.dataset.seq) });
  },
  pickReturnType(event) {
    if (this.data.busy || this.data.uploading) return;
    this.setData({ 'returnForm.type': event.currentTarget.dataset.type });
    this.refreshReturnRows();
  },
  toggleReturnSerial(event) {
    const id = Number(event.currentTarget.dataset.id);
    const picked = Object.assign({}, this.data.returnForm.picked);
    if (picked[id]) delete picked[id]; else picked[id] = true;
    this.setData({ 'returnForm.picked': picked });
  },
  returnQtyInput(event) { this.setData({ [`returnForm.qty.${event.currentTarget.dataset.id}`]: event.detail.value }); },
  returnReasonInput(event) { this.setData({ 'returnForm.reason': event.detail.value }); },
  submitMaterialReturn() {
    const f = this.data.returnForm;
    const task = this.data.task;
    if (f.type === 'cancellation' && !f.dispositionId) return wx.showToast({ title: '请从具体编号处置进入退料', icon: 'none' });
    const lines = f.rows.map(row => ({
      material_id: row.material_id,
      serial_ids: row.serials.filter(s => f.picked[s.id]).map(s => s.id),
      qty: row.showQty ? Number(f.qty[row.material_id] || 0) : 0,
    })).filter(l => l.serial_ids.length || l.qty > 0);
    const over = f.rows.find(row => row.showQty && Number(f.qty[row.material_id] || 0) > row.limitQty + 0.00001);
    if (over) { wx.showToast({ title: `${over.component_item_name} 可退上限为 ${over.limit}`, icon: 'none' }); return; }
    if (!lines.length) { wx.showToast({ title: '请选择退回序列号或填写退料数量', icon: 'none' }); return; }
    if (!String(f.reason || '').trim()) { wx.showToast({ title: '请填写退料原因', icon: 'none' }); return; }
    let plan = null;
    if (f.type === 'defective' && f.planAction) {
      const notMade = lines.find(l => !(f.rows.find(r => r.material_id === l.material_id) || {}).made);
      if (notMade) { wx.showToast({ title: '指定处置方案时仅限退回自制半成品，外购件请分开提交', icon: 'none' }); return; }
      if (f.planAction === 'rework') {
        if (!f.planStart) { wx.showToast({ title: '请选择返工起始工序', icon: 'none' }); return; }
        if (lines.length !== 1 || lines[0].material_id !== f.planMaterial) { wx.showToast({ title: '返工处置单次仅限退回一种半成品并与所选工序一致', icon: 'none' }); return; }
      }
      if (f.planAction === 'scrap' && !f.planNeedsReview && !f.planMedia.some(item => item.type === 'image')) { wx.showToast({ title: '报废直接生效需至少上传 1 张现场照片', icon: 'none' }); return; }
      plan = { action: f.planAction, start_sequence: f.planAction === 'rework' ? f.planStart : null, media: f.planMedia };
    }
    if (this.data.busy) return;
    this.setData({ busy: true });
    production.createReturn(task.work_order.id, task.id, Object.assign({ return_type: f.type, reason: f.reason.trim(), lines }, f.dispositionId ? { disposition_id: f.dispositionId } : {}, plan ? { disposition_plan: plan } : {})).then(response => {
      wx.showToast({ title: response.message || '退料申请已提交', icon: 'none', duration: 2500 });
      this.setData({ panel: '' });
      this.load(true);
    }).catch(error => view.modal(this, { theme: 'warn', title: '退料提交失败', content: view.errorText(error), showCancel: false }))
      .finally(() => this.setData({ busy: false }));
  },
  canOrderSemi() {
    const task = this.data.task;
    return Boolean(task && task.allowed && task.allowed.semi_order);
  },
  semiOrder(event) {
    if (!this.canOrderSemi()) return wx.showToast({ title: this.data.task.semiOrderHint, icon: 'none' });
    const taskId = this.data.task.id;
    const id = Number(event.currentTarget.dataset.id);
    const row = (this.data.task.semiRows || []).find(r => r.material_id === id);
    if (!row || !row.can_order || this.data.busy || this.data.loading || this.data.panel) return;
    this.photoNo = 0;
    this.setData({
      panel: 'semi',
      semiForm: { taskId, row, qty: String(row.suggested_qty || row.max_order_qty || 1), remark: '', files: [] },
    });
  },
  editSemiOrder(event) {
    if (this.data.busy) return;
    this.setData({ [`semiForm.${event.currentTarget.dataset.field}`]: event.detail.value });
  },
  async pickSemiDrawing(event) {
    if (this.data.busy || this.data.uploading) return;
    const files = this.data.semiForm.files.slice();
    const count = 10 - files.length;
    if (count <= 0) return wx.showToast({ title: '最多选择 10 份图纸', icon: 'none' });
    this.mediaActive = true;
    this.setData({ uploading: true });
    try {
      const result = await new Promise((resolve, reject) => {
        if (event.currentTarget.dataset.source === 'chat') {
          wx.chooseMessageFile({ count, type: 'file', extension: drawingTypes, success: resolve, fail: reject });
        } else {
          wx.chooseMedia({ count: Math.min(count, 9), mediaType: ['image'], sourceType: ['camera', 'album'], success: resolve, fail: reject });
        }
      });
      for (const file of result.tempFiles) {
        const drawing = await pickedDrawing(file, file.tempFilePath ? ++this.photoNo : 0);
        if (!files.some(row => row.path === drawing.path)) files.push(drawing);
      }
      this.setData({ 'semiForm.files': files });
    } catch (error) {
      if (!/cancel/i.test(error.errMsg || '')) wx.showModal({ title: '选择图纸失败', content: error.message || '请检查权限或重新选择文件。', showCancel: false, confirmColor: '#008b4b' });
    } finally {
      this.mediaActive = false;
      this.setData({ uploading: false });
    }
  },
  removeSemiDrawing(event) {
    if (this.data.busy || this.data.uploading) return;
    const files = this.data.semiForm.files.filter((_, i) => i !== Number(event.currentTarget.dataset.index));
    this.setData({ 'semiForm.files': files });
  },
  async submitSemiOrder() {
    const { busy, uploading, loading, panel, task, semiForm } = this.data;
    if (busy || uploading || loading || panel !== 'semi') return;
    const { taskId, row, qty, remark, files } = semiForm;
    const material = task && (task.semiRows || []).find(r => r.material_id === row.material_id && r.component_item_id === row.component_item_id);
    if (!this.canOrderSemi() || task.id !== taskId || task.isRework || !material || !material.can_order) {
      return wx.showToast({ title: '当前任务已变化，请刷新后再开单', icon: 'none' });
    }
    if (!/^\d+(\.\d{1,4})?$/.test(qty) || Number(qty) < 0.0001 || Number(qty) > 100000) {
      return wx.showToast({ title: '数量应为 0.0001 至 100000，最多 4 位小数', icon: 'none' });
    }
    if (!files.length) return wx.showToast({ title: '请先上传加工/焊接图纸', icon: 'none' });
    this.setData({ busy: true });
    let result;
    try {
      result = await production.createSemiOrder(taskId, { material_id: row.material_id, component_item_id: row.component_item_id, qty, remark: remark.trim() }, files);
    } catch (error) {
      if (this.unloaded) return;
      // 网络中断时建单可能已经提交。关掉原表单并回读任务，避免误点再次开单。
      if (error.uncertain) {
        this.setData({ panel: '', semiForm: null });
        this.load(true);
      }
      wx.showModal({ title: error.uncertain ? '请核对开单结果' : '开单失败', showCancel: false, confirmColor: '#008b4b',
        content: view.errorText(error) + (error.uncertain ? ' 请先核对关联半成品工单及图纸，避免重复开单。' : '') });
      return;
    } finally {
      if (!this.unloaded) this.setData({ busy: false });
    }
    if (this.unloaded) return;
    this.setData({ panel: '', semiForm: null });
    this.apply(result.data, true);
    const pending = result.pendingDrawings;
    const message = result.message || '半成品子工单已开。';
    wx.showModal({
      title: pending ? '已开单，部分图纸待核对' : '半成品子工单已开',
      content: pending ? `${message}\n${view.errorText(result.uploadError)}\n请到 PC 工单详情核对并补传以下图纸，请勿重复开单。\n${pending.join('、')}` : message,
      showCancel: false, confirmColor: '#008b4b',
    });
  },
  openSharedCutting() { if (!this.data.task.allowed.shared_cutting) return; wx.navigateTo({ url: '/pages/production/cutting-run/index' }); },
  pickRun(event) { const id = Number(event.currentTarget.dataset.id); this.setData({ runPick: this.data.runPick === id ? 0 : id }); },
  openCutting() {
    const task = this.data.task;
    if (!task || !task.cutting) return;
    if (!task.allowed.cutting) { wx.showToast({ title: '请先接单后再执行开料', icon: 'none' }); return; }
    const ids = this.selectedIds();
    // 待登记批次自带已领编号，不要求先勾选另一批新领料的设备。
    if (!ids.length && !task.cutting.pending_batches) { this.setData({ workTab: 'report' }); return wx.showToast({ title: '请先勾选本次开料的编号', icon: 'none' }); }
    wx.navigateTo({ url: `/pages/production/cutting/index?wo=${Number(task.work_order.id)}&op=${Number(task.id)}&name=${encodeURIComponent(task.operation_name || '')}`,
      events: { productionUnitsChanged: data => { const selected = {}; (this.data.task.units || []).forEach(unit => { if (unit.selectable && (data.unit_ids || []).includes(unit.id)) selected[unit.id] = true; }); this.setSelection(selected); } },
      success: result => result.eventChannel.emit('productionUnits', { units: (task.units || []).filter(unit => ids.includes(unit.id)) }),
    });
  },
  toggleMaterials() { this.setData({ showMaterials: !this.data.showMaterials }); },
  toggleSemiMaterials() { this.setData({ showSemiMaterials: !this.data.showSemiMaterials }); },
};
