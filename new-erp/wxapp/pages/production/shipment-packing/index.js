const packing = require('../../../services/packing');
const production = require('../../../services/production');
const view = require('../../../utils/warehouse-page');
const display = require('../../../utils/production-display');
const { previewProductImage } = require('../../../components/workshop-reference/files');
const { productLine } = require('../shipment-station/product');

// 同一包裹可能有多道打包作业，不能把同一条实物内容按工序重复计量。
function stationProducts(row, station) {
  const products = [];
  const seen = new Set();
  if (station === 'pick') products.push(row);
  if (station === 'water_test') products.push(...(row.contents || []));
  if (station === 'pack') {
    products.push(...(row.ready_lines || []));
    for (const operation of row.active_packing_operations || []) {
      for (const line of operation.contents || []) {
        if (line.id && seen.has(line.id)) continue;
        seen.add(line.id);
        products.push(line);
      }
    }
  }
  if (station === 'dispatch') {
    for (const pkg of row.ready_packages || []) products.push(...(pkg.delivery_lines || []));
    products.push(...(row.direct_lines || []));
  }
  // 同一订单行按台拆包后合计展示。小数数量保留原值，避免前端浮点相加改变业务数量。
  const groups = new Map();
  const rows = [];
  for (const line of products) {
    const { productText, specText, imageUrl, configTags, qtyText, unitText } = productLine(
      line, products.length === 1 ? row.order_info : null
    );
    const direct = station === 'dispatch' && !line.content_id;
    const group = JSON.stringify([line.sales_order_line_id, direct, productText, specText, unitText, configTags]);
    const existing = groups.get(group);
    const qty = Number(qtyText);
    if (existing && Number.isSafeInteger(qty) && Number.isSafeInteger(Number(existing.qtyText) + qty)) {
      existing.qtyText = String(Number(existing.qtyText) + qty);
      continue;
    }
    // 不把图纸、工时记录、逐台质检等详情字段重复交给列表渲染层。
    const product = { key: rows.length, productText, specText, imageUrl, configTags, qtyText, unitText, direct };
    rows.push(product);
    if (line.sales_order_line_id && Number.isSafeInteger(qty)) groups.set(group, product);
  }
  return rows;
}

function stationLabor(row, operations) {
  if (operations.length < 2) {
    return { timing: Boolean(row.labor_summary?.timing), laborText: row.labor_summary?.text || '未开始' };
  }
  // 打包行的服务端摘要来自首道作业。多包裹时计时人可能在其他包裹上。
  const timing = operations.some(op => op.my?.timing || op.participants?.some(p => p.is_timing));
  const minutes = operations.reduce((total, op) => total + Number(op.labor?.closed_minutes || 0), 0);
  const text = [minutes && `已记 ${view.quantity(minutes.toFixed(2))} 分`, timing && '计时中'].filter(Boolean).join(' · ');
  return { timing, laborText: text || row.labor_summary?.text || '未开始' };
}

function stationCard(row, station) {
  const item = display.stationRow(row, station);
  const info = item.order_info || {};
  const badges = (info.flags || []).filter(tag => tag.tone !== 'config')
    .map(tag => tag.tone === 'amber' && info.is_delay ? { text: '延期', tone: tag.tone } : tag);
  const operations = row.active_packing_operations || [];
  const passed = (row.ready_lines || []).filter(line => line.water_test_passed).length;
  if (passed) badges.push({ text: passed === row.ready_lines.length && !operations.length ? '试水合格' : `试水合格 ${passed} 项`, tone: 'green' });
  if (station === 'dispatch') {
    badges.push({ text: info.funding_label || (info.funding_ready ? '款已收齐' : '待放行'), tone: info.funding_ready ? 'green' : 'amber' });
    if (info.addressChanged || info.changed?.some(change => change?.field === 'customer_address_id')) {
      badges.push({ text: '地址已改', tone: 'soft-red' });
    }
  }
  const packages = station === 'dispatch' ? (row.ready_packages || []).length : new Set(operations.map(op => op.package_id)).size;
  const direct = (row.direct_lines || []).length;
  const summary = [packages && `${packages} 个包裹`, direct && `直发 ${direct} 项`].filter(Boolean).join(' · ');
  const notes = row.operation_notes || {};
  return {
    key: item.key, shipmentNo: row.shipment_no, badges, summary,
    products: stationProducts(row, station),
    orderNo: info.sales_order_no || row.sales_order_no || '',
    customer: info.customer_name || row.customer_name || '',
    salesperson: info.salesperson_name || '',
    due: (info.is_delay && info.delay_short) || info.due_short || '-',
    source: row.source_location_text || '',
    receiver: [info.contact_name, info.contact_phone].filter(Boolean).join(' '),
    address: info.address || '',
    pendingChange: item.pendingChange,
    appliedChange: display.appliedChangeLine(info),
    routeBlockers: item.routeBlockers,
    notice: { operation_name: item.operationName, sales_note: notes.sales_note, supervisor_note: notes.supervisor_note },
    ...stationLabor(row, operations),
    buttonText: item.routeBlockedOnly ? '查看' : item.buttonText,
  };
}

Page({
  data: {
    station: '', stations: [], rows: [], keyword: '', page: 1, lastPage: 1, total: 0, counts: {}, loading: true, error: '',
    progressScope: 'sales', progressRows: [], shortcut: null,
  },
  onLoad(options = {}) {
    // 全厂进度独立于工位权限，只追加到当前页，不能作为工位传入发货接口。
    const stations = display.stations().concat({ key: 'progress', label: '订单进度' });
    const requested = options.tab === 'progress' ? 'progress' : options.station;
    const station = stations.some(row => row.key === requested) ? requested : stations[0].key;
    this.setData({ stations, station, canInspect: view.permissions()('sales_order.shipment.packing.quality'),
      keyword: options.keyword ? decodeURIComponent(options.keyword) : '' });
    this.legacyOperation = Number(options.operation_id || 0);
  },
  onShow() {
    if (this.mediaReturning) { this.mediaReturning = false; return; }
    if (this.legacyOperation) return this.openLegacy();
    return this.load();
  },
  onHide() { if (this.mediaActive) this.mediaReturning = true; },
  onUnload() { this.sequence = (this.sequence || 0) + 1; },
  onPullDownRefresh() { this.load().finally(() => wx.stopPullDownRefresh()); },
  openLegacy() {
    const id = this.legacyOperation;
    this.legacyOperation = 0;
    this.setData({ loading: true, error: '' });
    return wx.redirectTo({
      url: '/pages/production/shipment-station/index?operation_id=' + id,
      fail: () => this.setData({ loading: false, error: '无法打开作业详情，请重新进入' }),
    });
  },
  load() {
    const sequence = this.sequence = (this.sequence || 0) + 1;
    const { station, keyword, progressScope } = this.data;
    const progress = station === 'progress';
    this.setData({ loading: true, error: '' });
    const query = { keyword, page: this.data.page, per_page: 10 };
    const request = progress
      ? production.orderProgress({ scope: progressScope, ...query })
      : packing.workstations({ station, ...query, include_counts: 1 });
    return request.then(response => {
      if (sequence !== this.sequence) return;
      const body = response.data || response;
      const page = view.rows(response);
      if (page.page > page.lastPage) { this.setData({ page: page.lastPage }); return this.load(); }
      const counts = body.station_counts || {};
      const shortcut = !progress && !page.rows.length && display.stations().find(s => s.key !== station && counts[s.key] > 0);
      const list = progress
        ? { progressRows: page.rows.map(display.progressRow) }
        : { rows: page.rows.map(row => stationCard(row, station)), counts };
      this.setData({ ...list, shortcut: shortcut || null, page: page.page, lastPage: page.lastPage, total: page.total, loading: false });
    }).catch(error => {
      if (sequence === this.sequence) this.setData({ loading: false, rows: [], progressRows: [], total: 0, lastPage: 1, error: view.errorText(error) });
    });
  },
  pickStation(event) {
    const station = event.currentTarget.dataset.station;
    if (station === this.data.station) return;
    // 快捷提示按全工位待办数展示，原搜索词可能在目标工位查不到这些单据。
    this.setData({ station, keyword: event.currentTarget.dataset.shortcut ? '' : this.data.keyword,
      page: 1, lastPage: 1, total: 0, rows: [], progressRows: [], shortcut: null });
    this.load();
  },
  pickProgressScope(event) {
    const scope = event.currentTarget.dataset.scope;
    if (scope === this.data.progressScope) return;
    this.setData({ progressScope: scope, page: 1, lastPage: 1, total: 0, progressRows: [] });
    this.load();
  },
  openProgress(event) {
    wx.navigateTo({ url: '/pages/production/order-progress/index?id=' + Number(event.currentTarget.dataset.id) + '&scope=' + this.data.progressScope });
  },
  keywordInput(event) { this.setData({ keyword: event.detail.value }); },
  clearKeyword() { this.setData({ keyword: '' }); this.search(); },
  search() { this.setData({ page: 1 }); this.load(); },
  previewProduct(event) { previewProductImage(event.currentTarget.dataset.url, this); },
  hideProductImage(event) {
    const { index, product, url } = event.currentTarget.dataset;
    // 切页后旧图片的错误事件可能晚到，只隐藏当前仍指向原 URL 的缩略图。
    if (this.data.rows[index]?.products[product]?.imageUrl === url) {
      this.setData({ [`rows[${index}].products[${product}].imageUrl`]: '' });
    }
  },
  openQualityTasks() {
    wx.navigateTo({ url: '/pages/production/tasks/index?tab=mine' });
  },
  turnPage(event) { const page = this.data.page + Number(event.currentTarget.dataset.delta); if (!this.data.loading && page >= 1 && page <= this.data.lastPage) { this.setData({ page }); this.load(); } },
  open(event) { const id = Number(event.currentTarget.dataset.id); if (id) wx.navigateTo({ url: '/pages/production/shipment-station/index?station=' + this.data.station + '&id=' + id }); },
});
