const production = require('../../../services/production');
const view = require('../../../utils/warehouse-page');
const { createClientCommandId } = require('../../../utils/erp-request');

function candidate(item) {
  const specs = [item.spec, item.model, item.material_grade].filter(Boolean);
  return Object.assign({}, item, {
    specText: Array.from(new Set(specs)).join(' · '),
    availableText: view.quantity(item.available_qty),
  });
}

function buildActualReport(report) {
  if (!report) return { enabled: false, records: [] };
  return Object.assign({}, report, {
    can_record: Boolean(report.enabled && report.can_record),
    bom_suggestions: (report.bom_suggestions || []).map(candidate),
    records: (report.records || []).map(row => Object.assign({}, row, {
      qtyText: view.quantity(row.qty), timeText: view.dateTime(row.created_at).slice(0, 16),
    })),
  });
}

const actualActions = {
  toggleActualRecords() { this.setData({ actualExpanded: !this.data.actualExpanded }); },
  openActual(event) {
    const { task, loading, busy, panel } = this.data;
    const report = task.actual_material_report;
    if (busy || loading || panel || !report.can_record) return;
    const id = Number(event.currentTarget.dataset.id);
    const item = id ? report.bom_suggestions.find(row => Number(row.id) === id) : null;
    this.setData({
      panel: 'actual',
      actualForm: {
        item, qty: '', remark: '', category: 0, keyword: '', query: '', rows: [], page: 1, last: 1, searching: false, error: '',
      },
    });
    if (!item) this.searchActual();
  },
  closeActual() {
    if (this.data.busy) return;
    this.actualSequence = (this.actualSequence || 0) + 1;
    this.setData({ panel: '', actualForm: null });
    if (this.actualRetry) this.load(true);
  },
  editActual(event) {
    if (!this.data.busy) this.setData({ ['actualForm.' + event.currentTarget.dataset.field]: event.detail.value });
  },
  async searchActual(event) {
    const { actualForm: form, id } = this.data;
    if (!form || this.data.busy) return;
    const { category = form.category, page: requestedPage, clear } = event ? event.currentTarget.dataset : {};
    const keyword = clear ? '' : form.keyword;
    const query = keyword.trim();
    const page = query === form.query ? Number(requestedPage || 1) : 1;
    // 切换分类、翻页或重开面板会产生并行请求，只接受最后一次查询。
    const sequence = this.actualSequence = (this.actualSequence || 0) + 1;
    this.setData({
      actualForm: Object.assign({}, form, {
        item: null, rows: [], category: Number(category), keyword, query, page, searching: true, error: '',
      }),
    });
    try {
      const response = await production.actualMaterialCandidates(id, {
        category_id: Number(category) || undefined, keyword: query, page, per_page: 10,
      });
      if (this.unloaded || this.data.panel !== 'actual' || this.actualSequence !== sequence) return;
      const data = response.data || response;
      this.setData({
        'actualForm.searching': false, 'actualForm.rows': data.list.map(candidate),
        'actualForm.page': Number(data.current_page), 'actualForm.last': Number(data.last_page) || 1,
      });
    } catch (error) {
      if (this.unloaded || this.data.panel !== 'actual' || this.actualSequence !== sequence) return;
      this.setData({ 'actualForm.searching': false, 'actualForm.error': view.errorText(error) });
    }
  },
  chooseActual(event) {
    const item = this.data.actualForm.rows.find(row => Number(row.id) === Number(event.currentTarget.dataset.id));
    if (item) this.setData({ 'actualForm.item': item, 'actualForm.qty': '', 'actualForm.remark': '' });
  },
  async submitActual() {
    const { actualForm: form, busy, loading, task, id } = this.data;
    if (busy || loading || !task.actual_material_report.can_record || !form || !form.item || form.item.unavailable_reason) return;
    const qty = form.qty.trim();
    if (!/^(?:\d+|\d*\.\d{1,4})$/.test(qty) || Number(qty) < 0.0001 || Number(qty) > 1000000) {
      return wx.showToast({ title: '请输入 0.0001 至 1000000，最多 4 位小数', icon: 'none' });
    }
    const payload = { item_id: form.item.id, qty: String(Number(qty)), remark: form.remark.trim() };
    // 超时可能发生在服务端已过账之后。同一登记重试沿用原命令号，避免重复扣库。
    const key = JSON.stringify(payload);
    if (!this.actualRetry || this.actualRetry.key !== key) this.actualRetry = { key, command: createClientCommandId('actual') };
    payload.client_command_id = this.actualRetry.command;
    this.setData({ busy: true });
    try {
      await production.recordActualMaterial(id, payload);
      if (this.unloaded) return;
      this.actualRetry = null;
      this.setData({ panel: '', actualForm: null });
      wx.showToast({ title: '已登记并扣库', icon: 'none' });
      await this.load(true);
    } catch (error) {
      if (this.unloaded) return;
      const details = error.details || {};
      const uncertain = !error.statusCode || error.statusCode >= 500;
      if (!uncertain) this.actualRetry = null;
      if (error.statusCode === 422 && Number(details.short_qty) > 0) {
        this.setData({ 'actualForm.item.availableText': view.quantity(details.available_qty) });
        view.modal(this, {
          theme: 'warn', title: '可用库存不足', showCancel: false,
          infoMain: '还差 ' + view.quantity(details.short_qty) + ' ' + form.item.unit_name,
          infoSub: view.errorText(error),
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
  revokeActual(event) {
    const { task, id, loading, busy } = this.data;
    if (busy || loading) return;
    const row = task.actual_material_report.records.find(r => Number(r.id) === Number(event.currentTarget.dataset.id));
    if (!row || !row.can_revoke) return;
    view.modal(this, {
      theme: 'danger', title: '确认撤销这笔实耗？', confirmText: '确认撤销',
      infoMain: [row.item_name, row.spec].filter(Boolean).join(' · '),
      infoSub: `${row.operator_name} · ${row.timeText}`,
      content: `将按原批次和库位退回 ${row.qtyText} ${row.unit_name}，并冲回本笔材料成本。`,
      success: async result => {
        if (!result.confirm || this.hidden || this.data.busy || this.data.loading || this.data.task !== task) return;
        this.setData({ busy: true });
        try {
          await production.revokeActualMaterial(id, row.id);
          if (!this.unloaded) wx.showToast({ title: '已撤销并退回库存', icon: 'none' });
        } catch (error) {
          if (!this.unloaded) view.modal(this, { title: '请核对撤销结果', content: view.errorText(error), showCancel: false, theme: 'warn' });
        } finally {
          if (!this.unloaded) {
            this.setData({ busy: false });
            this.load(true);
          }
        }
      },
    });
  },
};

module.exports = { actualActions, buildActualReport };
