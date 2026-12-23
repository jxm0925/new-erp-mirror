const production = require('../../../services/production');
const view = require('../../../utils/warehouse-page');
// 方法仍由原 Page 实例执行，保留事件名、状态与统一提交入口。
module.exports = {
  rejectMediaChanged(event) { this.setData({ 'reject.media': event.detail.value }); },
  openRepairReturn(event) {
    if (this.data.busy) return;
    const repair = (this.data.task.pending_repair_returns || []).find(row => Number(row.id) === Number(event.currentTarget.dataset.id));
    if (repair) this.setData({ repairReturn: repair, repairReturnReason: '', repairReturnError: '', repairReturnLocator: {} });
  },
  closeRepairReturn() { if (!this.data.busy) this.setData({ repairReturn: null, repairLocatorOpen: false }); },
  repairReturnInput(event) { this.setData({ repairReturnReason: event.detail.value }); },
  openRepairLocator() { if (!this.data.busy) this.setData({ repairLocatorOpen: true }); },
  closeRepairLocator() { this.setData({ repairLocatorOpen: false }); },
  repairLocationChosen(event) { this.setData({ repairReturnLocator: event.detail, repairLocatorOpen: false }); },
  submitRepairReturn() {
    const repair = this.data.repairReturn;
    if (!repair || this.data.busy) return;
    if (!this.data.repairReturnLocator.location_id) return this.setData({ repairReturnError: '请选择返修合格的成品库位' });
    const reason = String(this.data.repairReturnReason || '').trim();
    if (!reason) return this.setData({ repairReturnError: '请填写返修合格说明' });
    this.setData({ busy: true, repairReturnError: '' });
    return production.action(this.data.id, { action: 'repair_return', lane: 'rework', repair_id: repair.id,
      expected_version: repair.expected_version, finished_location_id: this.data.repairReturnLocator.location_id, reason }).then(response => {
      this.setData({ repairReturn: null });
      this.apply(response.data, false);
      wx.showModal({ title: '已返回待发区', content: '原设备已交回发货工位，请按发货路线重新作业，无需重复领料。', showCancel: false, confirmColor: '#d81e06' });
    }).catch(error => this.setData({ repairReturnError: view.errorText(error) })).finally(() => this.setData({ busy: false }));
  },
  pass() {
    const ids = this.selectedIds();
    if (!ids.length) { wx.showToast({ title: '请先勾选或扫码选择' + this.data.task.noun, icon: 'none' }); return; }
    const task = this.data.task;
    if (task.completion && this.data.selectedCompletionCount) return this.chooseCompletion({ action: 'pass', unit_ids: ids });
    const next = task.completion ? null : task.progress.next_operation_name;
    const done = task.rework_of_work_order_no ? '返工完成并解冻回可用库存' : (task.shipment_repair ? '返修完成，请在本页确认返回待发区' : '工序完工待入库');
    view.modal(this, {
      mediaEnabled: true,
      title: task.isRework ? '确认返工合格' : '确认完工报工',
      subtitle: '请核对本次完工设备数量与流转去向',
      kvRows: [
        { k: '当前工序', v: `${task.operation_name || task.title}（${task.isRework ? '返工作业' : '正常作业'}）` },
        { k: '完工数量', v: `${ids.length} ${task.unitShort}（合格）`, red: true },
        { k: '流转去向', v: next ? `交接至${next}工序` : done },
      ],
      cancelText: '返回核对',
      confirmText: '确认提交',
      success: res => { if (res.confirm && !this.hidden && !this.data.loading && task === this.data.task) this.run({ action: 'pass', unit_ids: ids, media: res.media || [] }); },
    });
  },
  prepare() {
    const ids = this.selectedIds();
    if (!ids.length) { wx.showToast({ title: '请先勾选或扫码选择' + this.data.task.noun, icon: 'none' }); return; }
    const task = this.data.task;
    const runPick = this.data.runPick;
    const next = task.progress.next_operation_name;
    view.modal(this, {
      mode: 'input',
      mediaEnabled: true,
      title: '确认备料交接',
      infoMain: `本次备料：${ids.length} ${task.unitShort}`,
      infoSub: `流转去向：${task.completion ? '下一步选择完工流转去向' : (next ? '交接至' + next + '工序' : '完成本工序')}`,
      quickTagsLabel: '快捷备注（选填）：',
      quickTags: ['批次齐套', '板材余料切出', '按单正常备料'],
      placeholderText: '备料备注（选填，如批次说明）',
      confirmText: '确认备料',
      success: res => { if (res.confirm && !this.hidden && !this.data.loading && task === this.data.task) this.chooseCompletion(Object.assign({ action: 'prepare', unit_ids: ids, media: res.media || [], remark: String(res.content || '').trim() || null }, runPick ? { cutting_run_id: runPick } : {}), '已完成备料交接'); },
    });
  },
  prepareCut() {
    const task = this.data.task;
    const ids = this.selectedIds();
    const qty = ids.length;
    if (!qty) { wx.showToast({ title: '请先勾选本次备料的编号', icon: 'none' }); return; }
    const next = task.progress.next_operation_name;
    const runPick = this.data.runPick;
    view.modal(this, {
      mode: 'input',
      mediaEnabled: true,
      title: '确认备料交接',
      infoMain: `本次备料：${qty} 套`,
      infoSub: `流转去向：${task.completion ? '下一步选择完工流转去向' : (next ? '交接至' + next + '工序' : '完成本工序')}`,
      quickTagsLabel: '快捷备注（选填）：',
      quickTags: ['开料批次齐套', '集中开料领入', '按单正常备料'],
      placeholderText: '备料备注（选填，如开料批次）',
      confirmText: '确认备料',
      success: res => { if (res.confirm && !this.hidden && !this.data.loading && task === this.data.task) this.chooseCompletion(Object.assign({ action: 'prepare', unit_ids: ids, media: res.media || [], remark: String(res.content || '').trim() || null }, runPick ? { cutting_run_id: runPick } : {}), '已完成备料交接'); },
    });
  },
  passCut() {
    const task = this.data.task;
    const ids = this.selectedIds();
    const qty = ids.length;
    if (!qty) { wx.showToast({ title: '请先勾选本次完工的编号', icon: 'none' }); return; }
    if (qty > Number(task.cutting.reportable_units || 0)) { wx.showToast({ title: '所选套数超过当前可报工数量', icon: 'none' }); return; }
    if (task.completion) return this.chooseCompletion({ action: 'pass', unit_ids: ids });
    const next = task.progress.next_operation_name;
    view.modal(this, {
      mediaEnabled: true,
      title: '确认下料完工',
      subtitle: '请核对本次下料完工套数与流转去向',
      kvRows: [
        { k: '当前工序', v: task.operation_name || '下料' },
        { k: '完工套数', v: `${qty} 套`, red: true },
        { k: '流转去向', v: next ? `交接至${next}工序` : '完成生产' },
      ],
      cancelText: '返回核对',
      confirmText: '确认提交',
      success: res => { if (res.confirm && !this.hidden && !this.data.loading && task === this.data.task) this.run({ action: 'pass', unit_ids: ids, media: res.media || [] }, '已完成下料报工'); },
    });
  },
  chooseCompletion(payload, okText) {
    if (this.hidden || this.data.busy || this.data.loading) return;
    const task = this.data.task;
    const completion = task.completion;
    const count = (task.units || []).filter(u => u.needs_completion && payload.unit_ids.indexOf(u.id) >= 0).length;
    if (!completion || !count) return this.run(payload, okText);
    const job = this.completionJob = { task, payload, okText, count,
      repairText: count < payload.unit_ids.length ? `；其余 ${payload.unit_ids.length - count} ${task.unitShort}按返修完成处理` : '' };
    if (!completion.next_operation_name) return this.setData({ completionLocatorOpen: true });
    const wo = task.work_order || {};
    const target = `${completion.target_work_order_no || wo.work_order_no || ''} · ${completion.next_operation_name}`;
    // 随单半成品最多交到主工单还缺的数量，多出的只能入库
    const remaining = completion.remaining_qty === null || completion.remaining_qty === undefined ? null : Number(completion.remaining_qty);
    const over = remaining !== null && count > remaining + 0.00001;
    const completionUnits = (task.units || []).filter(u => u.needs_completion && payload.unit_ids.includes(u.id));
    const stockSelected = completionUnits.some(u => u.production_destination === 'stock');
    if (completion.output_mode === 'flow_only' && stockSelected && completionUnits.some(u => u.production_destination !== 'stock')) {
      this.completionJob = null;
      return view.modal(this, { title: '请分开选择编号', content: '原订单的编号须交给下一道，继续备货的编号须入库。这次请分开勾选并提交，避免把其他设备一起改变去向。', showCancel: false, confirmText: '返回重新选择' });
    }
    const unitHandoffAllowed = !completionUnits.some(u => u.handoff_allowed === false);
    const canHandoff = Boolean(completion.handoff_available) && !over && unitHandoffAllowed && !stockSelected;
    const overText = stockSelected ? '本次含继续备货的编号，只能申请入库。其他编号需要直接交接时，请返回分开选择。' : !unitHandoffAllowed ? '所选编号当前不能直接交接，请申请入库。' : over ? `${target} 还需 ${view.quantity(remaining)} ${task.unitShort}，本次选了 ${count} ${task.unitShort}，超出的不能交接。请返回只选 ${view.quantity(remaining)} ${task.unitShort}交接，或全部入库。` : '';
    // 路线设为「直接交接」：有接收方就直接交，不用选；交不了（没有接收方、超出缺口）才入库
    if (completion.output_mode === 'flow_only') {
      view.modal(this, {
        mediaEnabled: true, media: payload.media || [],
        title: canHandoff ? '交接给下一道' : '本次入库',
        content: canHandoff ? `本次完工 ${count} ${task.unitShort}${job.repairText}，直接交接至 ${target}（系统自动记账）。` : (overText || completion.blocked_reason || '没有可交接的下一道，请入库。'),
        cancelText: '返回',
        confirmText: canHandoff ? '确认交接' : '选择库位',
        success: res => {
          if (!this.completionIsCurrent(job)) return;
          if (!res.confirm) return this.closeCompletionLocator();
          payload.media = res.media || [];
          if (!canHandoff) return this.setData({ completionLocatorOpen: true });
          this.run(Object.assign({}, payload, { completion_action: 'handoff', handoff_operation_id: completion.next_operation_id }), okText);
        },
      });
      return;
    }
    view.modal(this, {
      mode: 'completion', mediaEnabled: true, media: payload.media || [],
      title: '选择完工流转去向',
      infoMain: `本次完工：${count} ${task.unitShort}${job.repairText}`,
      infoSub: `工单：${wo.work_order_no || ''} · ${wo.product_name || wo.item_name || ''}`,
      handoffAvailable: canHandoff,
      handoffTitle: `直接交接至${completion.next_operation_name}`,
      handoffDesc: canHandoff
        ? `目标：${target}（人员直接交接，系统自动记账）${remaining !== null ? '，还需 ' + view.quantity(remaining) + ' ' + task.unitShort : ''}`
        : (overText || completion.blocked_reason || '请先执行完工入库'),
      storeTitle: '申请入库（入成品/半成品库）',
      storeDesc: '选择申请库位后提交，等待仓库核对实物并确认入库',
      handoffConfirmText: `确认交接 (${count}${task.unitShort})`,
      storeConfirmText: '下一步：选择入库库位',
      success: result => {
        if (!this.completionIsCurrent(job)) return;
        if (!result.confirm) {
          this.closeCompletionLocator();
          return;
        }
        payload.media = result.media || [];
        if (result.choice === 'store') {
          this.setData({ completionLocatorOpen: true });
          return;
        }
        this.run(Object.assign({}, payload, { completion_action: 'handoff', handoff_operation_id: completion.next_operation_id }), okText);
      },
    });
  },
  completionIsCurrent(job) { return Boolean(job && this.completionJob === job && this.data.task === job.task && !this.hidden && !this.data.busy && !this.data.loading); },
  completionLocationChosen(event) {
    const job = this.completionJob;
    if (!this.completionIsCurrent(job)) return;
    const location = event.detail || {};
    this.setData({ completionLocatorOpen: false });
    if (!location.location_id) return this.closeCompletionLocator();
    view.modal(this, {
      mediaEnabled: true, media: job.payload.media || [],
      title: '提交入库申请',
      subtitle: '请核对数量与申请库位，提交后等待仓库确认',
      kvRows: [
        { k: '完工数量', v: `${job.count} ${job.task.unitShort}${job.repairText}`, red: true },
        { k: '目标仓库', v: location.warehouse_name || '-' },
        { k: '目标库位', v: location.location_name || '-' },
      ],
      confirmText: '提交入库申请',
      success: res => {
        if (!this.completionIsCurrent(job)) return;
        if (res.confirm) this.run(Object.assign({}, job.payload, { completion_action: 'store', completion_location_id: location.location_id, media: res.media || [] }), job.okText);
        else this.closeCompletionLocator();
      },
    });
  },
  closeCompletionLocator() { this.completionJob = null; this.setData({ completionLocatorOpen: false }); },
  openReject() {
    if (!this.selectedIds().length) { wx.showToast({ title: '请先勾选不合格的' + this.data.task.noun, icon: 'none' }); return; }
    const options = this.data.task.return_options || [];
    const current = options.find(o => o.is_current) || (this.data.scrapWarning && options[0]);
    if (!current && this.data.scrapWarning) return view.modal(this, { title: '无法制造报废', content: this.data.scrapWarning, showCancel: false });
    this.setData({ panel: 'reject', rejectCurrent: Boolean(current && current.is_current),
      reject: { mode: current ? 'return' : 'scrap', returnId: current ? current.id : 0, tags: {}, reason: '', media: [] } });
  },
  pickReturn(event) {
    const id = Number(event.currentTarget.dataset.id);
    const option = (this.data.task.return_options || []).find(o => o.id === id);
    this.setData({ 'reject.mode': id ? 'return' : 'scrap', 'reject.returnId': id, rejectCurrent: Boolean(option && option.is_current) });
  },
  toggleTag(event) {
    const tag = event.currentTarget.dataset.tag;
    const tags = Object.assign({}, this.data.reject.tags);
    if (tags[tag]) delete tags[tag]; else tags[tag] = true;
    this.setData({ 'reject.tags': tags });
  },
  reasonInput(event) { this.setData({ 'reject.reason': event.detail.value }); },
  submitReject() {
    const r = this.data.reject;
    const ids = this.selectedIds();
    if (this.data.busy || this.data.uploading || this.data.loading || !ids.length) return;
    if (r.mode === 'scrap' && this.data.scrapWarning) return wx.showToast({ title: this.data.scrapWarning, icon: 'none' });
    if (r.mode === 'return' && !r.returnId) { wx.showToast({ title: '请选择退回返工工序', icon: 'none' }); return; }
    const tags = Object.keys(r.tags);
    if (!tags.length && !r.reason.trim()) { wx.showToast({ title: '请选择不良原因标签或填写说明', icon: 'none' }); return; }
    const payload = { action: 'reject', unit_ids: ids, mode: r.mode, return_operation_id: r.mode === 'return' ? r.returnId : null,
      reason_tags: tags, reason: r.reason.trim() || null, media: r.media };
    if (r.mode === 'scrap') {
      const review = this.data.task.scrap_review || {};
      const unit = this.data.task.unitShort;
      if (!review.needs_review && !r.media.some(item => item.type === 'image')) { wx.showToast({ title: '报废直接生效需至少上传 1 张照片', icon: 'none' }); return; }
      view.modal(this, {
        theme: 'danger',
        title: review.needs_review ? '提交报废申请' : '确认报废',
        infoMain: `本次报废数量：${ids.length} ${unit}`,
        infoSub: review.needs_review
          ? `提交后待 ${review.reviewers} 审核通过后生效。是否确认提交？`
          : '提交后将直接生效报废并终止对应单件生产。是否确认？',
        confirmText: review.needs_review ? '提交申请' : '确认报废',
        success: res => { if (res.confirm) this.run(payload); },
      });
      return;
    }
    this.run(payload);
  },
};
