const packing = require('../../../services/packing');
const view = require('../../../utils/warehouse-page');
const { createClientCommandId } = require('../../../utils/erp-request');
const { boardDimensions, areaResult, areaText } = require('../../../utils/packing-material-usage');

function specifications(item) {
  return Array.from(new Set([item.spec, item.model, item.material_grade].filter(Boolean))).join(' · ');
}

function candidate(item) {
  const places = item.unit_allow_decimal === false ? 0 : Math.min(4, Number(item.unit_decimal_places || 0));
  return {
    ...item, places, specText: specifications(item), availableText: view.quantity(item.available_qty),
    precisionText: places ? '最多保留 ' + places + ' 位小数' : '仅填整数',
    canUseArea: !['length_measure', 'length_piece'].includes(item.cutting_measure_role) && (item.unit_allow_decimal !== false || ['area_measure', 'area_piece'].includes(item.cutting_measure_role)),
    disabled: Boolean(item.unavailable_reason || !(Number(item.available_qty) > 0)),
  };
}

function areaSummary(area) {
  if (!area) return '';
  const remnant = area.remnant === 'loss' ? '损耗 ' + area.loss_area_m2 + ' m²' : '余板回库';
  return '单片 ' + view.quantity(area.board_length_mm) + '×' + view.quantity(area.board_width_mm)
    + ' mm，裁切 ' + area.used_area_m2 + ' m²，' + remnant;
}

function buildPackingActualReport(report) {
  if (!report) return { enabled: false, can_record: false, records: [], suggestions: [], categories: [] };
  return {
    ...report, enabled: Boolean(report.enabled), can_record: Boolean(report.enabled && report.can_record),
    suggestions: (report.suggestions || []).map(candidate),
    records: (report.records || []).map(row => ({
      ...row, qtyText: view.quantity(row.qty), specText: specifications(row),
      timeText: view.dateTime(row.created_at).slice(0, 16), areaText: areaSummary(row.area_usage),
    })),
  };
}

function itemFields(item) {
  return {
    item, qty: '', manualQty: '', remark: '', areaHint: '',
    area: {
      enabled: false, ...boardDimensions(item),
      pieces_text: '', remnant: 'return',
    },
  };
}

function calculateArea(row) {
  const validSize = text => /^\d{1,6}(?:\.\d{1,2})?$/.test(text) && Number(text) > 0;
  if (!validSize(row.area.board_length_mm) || !validSize(row.area.board_width_mm)) {
    throw new Error('请填写单片长宽，毫米数须大于 0，最多两位小数');
  }
  const result = areaResult(row);
  if (result.pieces.some(p => !validSize(p.length_mm) || !validSize(p.width_mm) || p.qty < 1 || p.qty > 10000)) {
    throw new Error('请核对每块的长宽，块数为 1 至 10000 的整数');
  }
  return result;
}

function payloadFor(form) {
  const { item, area } = form;
  const qty = form.qty.trim();
  const payload = { item_id: item.id, qty: String(Number(qty)), remark: form.remark.trim() };
  if (area.enabled) {
    const { quantity, pieces } = calculateArea({ ...item, area });
    if (Number(qty) !== quantity) throw new Error('请核对按裁切面积换算的用量');
    payload.area_usage = {
      board_length_mm: Number(area.board_length_mm).toFixed(2), board_width_mm: Number(area.board_width_mm).toFixed(2),
      remnant: area.remnant,
      pieces: pieces.map(piece => ({
        length_mm: Number(piece.length_mm).toFixed(2), width_mm: Number(piece.width_mm).toFixed(2), qty: piece.qty,
      })),
    };
  }
  if (!/^(?:\d+|\d*\.\d+)$/.test(qty) || Number(qty) < 0.0001 || Number(qty) > 1000000) {
    throw new Error('实耗数量须大于 0 且不超过 1000000');
  }
  if ((qty.split('.')[1] || '').length > item.places) throw new Error('该物料' + item.precisionText);
  return payload;
}

function blocked(page) {
  const { busy, loading, pending, operation } = page.data;
  return page.unloaded || busy || loading || pending || !operation.id || !operation.actual_material_report;
}

async function refreshReport(page) {
  await page.load();
  if (page.unloaded || !page.data.error) return;
  // 已扣库后回读失败时不能继续展示旧用量和旧操作，用户只需重新读取当前作业。
  page.stopClock();
  page.setData({ detail: null, error: '请刷新核对现场实耗明细。' + page.data.error });
}

// 先落下待确认命令再发送。网络断开后即使退出作业页，同账号、同环境、同工序的相同参数仍重用原命令。
function prepareCommand(page, operationId, payload) {
  const storage = 'packing_actual:' + page.storageKey() + ':' + operationId;
  const key = JSON.stringify(payload);
  const pending = new Map(wx.getStorageSync(storage) || []);
  const command = pending.get(key) || createClientCommandId('packing-actual');
  pending.set(key, command);
  wx.setStorageSync(storage, Array.from(pending));
  payload.client_command_id = command;
  return () => {
    // 回包可能晚于关闭页面或另一次提交，只清理本次对应的命令。
    const current = new Map(wx.getStorageSync(storage) || []);
    if (current.get(key) !== command) return;
    current.delete(key);
    if (current.size) wx.setStorageSync(storage, Array.from(current));
    else wx.removeStorageSync(storage);
  };
}

const packingActualActions = {
  async loadPackingSuggestions(operation) {
    // 从发货单直接进入时各包裹只有列表摘要，只为选中的这一个包裹读取快捷材料。
    if (operation.actual_material_report.suggestions.length) return;
    const sequence = this.sequence;
    try {
      const response = await packing.operation(operation.id);
      if (this.unloaded || sequence !== this.sequence || this.data.operation.id !== operation.id) return;
      const result = response.data || response;
      if (operation.business_version !== result.business_version) return;
      const report = result.actual_material_report;
      if (report?.suggestions?.length) {
        this.setData({
          'operation.actual_material_report.suggestions': report.suggestions.map(candidate),
          'operation.actual_material_report.suggestion_source': report.suggestion_source || 'common',
        });
      }
    } catch (_) {
      // 快捷材料读取失败时仍可从“登记材料”分页选择，作业本身不受影响。
    }
  },
  togglePackingActualRecords() { this.setData({ actualExpanded: !this.data.actualExpanded }); },
  openPackingActual(event) {
    const { operation, packingActualForm } = this.data;
    const report = operation.actual_material_report;
    if (blocked(this) || packingActualForm || !report.enabled || !report.can_record) return;
    const id = Number(event.currentTarget.dataset.id);
    const item = id ? report.suggestions.find(row => Number(row.id) === id) : null;
    this.setData({
      packingActualForm: {
        ...itemFields(item), category: 0, keyword: '', query: '', rows: [], page: 1, last: 1, searching: false, error: '',
      },
    });
    if (!item) this.searchPackingActual();
  },
  closePackingActual() {
    if (this.data.busy) return;
    this.packingActualSequence = (this.packingActualSequence || 0) + 1;
    this.setData({ packingActualForm: null });
    if (this.packingActualUncertain) {
      this.packingActualUncertain = false;
      refreshReport(this);
    }
  },
  editPackingActual(event) {
    if (blocked(this) || !this.data.packingActualForm) return;
    this.setData({ ['packingActualForm.' + event.currentTarget.dataset.field]: event.detail.value });
  },
  async searchPackingActual(event) {
    const { packingActualForm: form, operation } = this.data;
    if (blocked(this) || !form || !operation.actual_material_report.can_record) return;
    const { category = form.category, page: target, clear } = event?.currentTarget.dataset || {};
    const keyword = clear ? '' : form.keyword;
    const query = keyword.trim();
    const page = query === form.query ? Number(target || 1) : 1;
    // 切换分类、翻页、关面板和切包裹时，旧响应不能覆盖当前选择。
    const sequence = this.packingActualSequence = (this.packingActualSequence || 0) + 1;
    this.setData({
      packingActualForm: { ...form, item: null, rows: [], category: Number(category), keyword, query, page, searching: true, error: '' },
    });
    try {
      const response = await packing.actualMaterialCandidates(operation.id, {
        category_id: Number(category) || undefined, keyword: query, page, per_page: 10,
      });
      if (this.unloaded || this.packingActualSequence !== sequence) return;
      const result = response.data || response;
      this.setData({
        'packingActualForm.searching': false, 'packingActualForm.rows': result.list.map(candidate),
        'packingActualForm.page': Number(result.current_page), 'packingActualForm.last': Number(result.last_page) || 1,
      });
    } catch (error) {
      if (this.unloaded || this.packingActualSequence !== sequence) return;
      this.setData({ 'packingActualForm.searching': false, 'packingActualForm.error': view.errorText(error) });
    }
  },
  choosePackingActual(event) {
    const form = this.data.packingActualForm;
    if (blocked(this) || !form || form.item) return;
    const item = form.rows.find(row => Number(row.id) === Number(event.currentTarget.dataset.id));
    if (item && !item.disabled) this.setData({ packingActualForm: { ...form, ...itemFields(item) } });
  },
  editPackingArea(event) {
    const form = this.data.packingActualForm;
    if (blocked(this) || !form?.item?.canUseArea) return;
    const { field, value } = event.currentTarget.dataset;
    const area = { ...form.area, [field]: field === 'enabled' ? !form.area.enabled : value || event.detail.value };
    // 算量时锁定数量，收起后恢复原手填值，避免将换算量误当成手工登记。
    const manualQty = form.area.enabled ? form.manualQty : form.qty;
    const row = { ...form.item, area };
    let qty = manualQty;
    let areaHint = '';
    if (area.enabled) {
      try {
        qty = String(calculateArea(row).quantity);
        areaHint = areaText(row);
      } catch (error) {
        qty = '';
        areaHint = error.message;
      }
    }
    this.setData({
      'packingActualForm.area': area, 'packingActualForm.qty': qty,
      'packingActualForm.manualQty': manualQty, 'packingActualForm.areaHint': areaHint,
    });
  },
  async submitPackingActual() {
    const { packingActualForm: form, operation } = this.data;
    if (blocked(this) || !form?.item || form.item.unavailable_reason || !operation.actual_material_report.can_record) return;
    let payload;
    try { payload = payloadFor(form); }
    catch (error) { return wx.showToast({ title: error.message, icon: 'none' }); }
    let clearCommand;
    try { clearCommand = prepareCommand(this, operation.id, payload); }
    catch (_) {
      return view.modal(this, { theme: 'warn', title: '无法保存登记请求', showCancel: false, content: '本次未提交，请检查设备存储空间后重试。' });
    }
    this.setData({ busy: true });
    try {
      await packing.recordActualMaterial(operation.id, payload);
      clearCommand();
      if (this.unloaded) return;
      this.packingActualUncertain = false;
      this.packingActualSequence = (this.packingActualSequence || 0) + 1;
      this.setData({ packingActualForm: null });
      wx.showToast({ title: '已登记并扣库', icon: 'none' });
      await refreshReport(this);
    } catch (error) {
      const uncertain = !error.statusCode || error.statusCode === 408 || error.statusCode >= 500;
      if ([400, 404, 409, 422].includes(error.statusCode)) clearCommand();
      if (this.unloaded) return;
      if (uncertain) this.packingActualUncertain = true;
      const details = error.details || {};
      if (error.statusCode === 422 && Number(details.short_qty) > 0) {
        this.setData({ 'packingActualForm.item.availableText': view.quantity(details.available_qty) });
        view.modal(this, {
          theme: 'warn', title: '可用库存不足', showCancel: false,
          infoMain: '还差 ' + view.quantity(details.short_qty) + ' ' + form.item.unit_name,
          content: view.errorText(error),
        });
      } else {
        view.modal(this, {
          theme: 'warn', title: uncertain ? '登记结果待确认' : '登记失败', showCancel: false,
          content: uncertain ? '请关闭面板核对登记明细，或保留原内容重试。' : view.errorText(error),
        });
      }
    } finally {
      if (!this.unloaded) this.setData({ busy: false });
    }
  },
  revokePackingActual(event) {
    const { operation } = this.data;
    if (blocked(this)) return;
    const row = operation.actual_material_report.records.find(r => Number(r.id) === Number(event.currentTarget.dataset.id));
    if (!row?.can_revoke) return;
    view.modal(this, {
      theme: 'danger', title: '确认撤销这笔现场实耗？', confirmText: '确认撤销',
      infoMain: [row.item_name, row.specText].filter(Boolean).join(' · '),
      infoSub: row.operator_name + ' · ' + row.timeText,
      content: '将按原批次和库位退回 ' + row.qtyText + ' ' + row.unit_name + '，并冲回本笔实耗材料成本。',
      success: async result => {
        if (!result.confirm || this.hidden || blocked(this) || this.data.operation !== operation) return;
        this.setData({ busy: true });
        try {
          await packing.revokeActualMaterial(operation.id, row.id);
          if (!this.unloaded) wx.showToast({ title: '已撤销并退回库存', icon: 'none' });
        } catch (error) {
          if (!this.unloaded) view.modal(this, { title: '请核对撤销结果', content: view.errorText(error), showCancel: false, theme: 'warn' });
        } finally {
          if (!this.unloaded) {
            this.setData({ busy: false });
            refreshReport(this);
          }
        }
      },
    });
  },
};

module.exports = { packingActualActions, buildPackingActualReport };
