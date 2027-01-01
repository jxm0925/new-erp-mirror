const packing = require('../../../services/packing');
const production = require('../../../services/production');
const view = require('../../../utils/warehouse-page');
const display = require('../../../utils/production-display');
const { previewProductImage } = require('../../../components/workshop-reference/files');
const { productLine } = require('../shipment-station/product');

// 同一包裹可能有多道包装作业，不能把同一条实物内容按工序重复计量。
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

function stationLabor(item, operations) {
  // 工位卡统计本工位全员已记工时。多包裹逐作业相加，发运用装车人员汇总，不把前道包装时间计入。
  const jobs = operations.length ? operations : [item.labor];
  const timing = jobs.some(job => job.my?.timing || job.labor?.active_count > 0 || job.participants?.some(p => p.is_timing));
  const minutes = jobs.reduce((total, job) => {
    const people = job.participants || [];
    const closed = job.labor?.closed_minutes ?? (people.length
      ? people.reduce((sum, p) => sum + Number(p.actual_labor_minutes ?? p.closed_minutes ?? 0), 0) : job.my?.closed_minutes);
    return total + Number(closed || 0);
  }, 0);
  const laborText = [timing && '计时中', minutes > 0 && '已记 ' + display.formatMinutes(minutes)].filter(Boolean).join(' · ');
  return { timing, laborText: laborText || '未开始' };
}

function stationCard(row, filters) {
  const quality = filters.station === 'quality';
  const station = row.station || (quality ? display.stationFor(row) : filters.station);
  // 质检逐作业分页，同一发货单的不同包裹必须分别定位。普通包装工位仍按发货单展示。
  if (quality && station === 'pack') row = { ...row, active_packing_operations: [row] };
  const candidates = row.active_packing_operations || row.dispatch_operations || row.loading_labor?.operations || [];
  const matches = op => (!filters.operation_id || filters.operation_id === op.production_operation_id)
    && (!filters.stage_id || filters.stage_id === op.stage_id);
  const scheme = row.ready_lines?.flatMap(line => line.schemes || []).find(entry => entry.operations?.[0] && matches(entry.operations[0]));
  const selected = candidates.find(op => matches(op) && op.my?.timing)
    || candidates.find(op => matches(op) && op.status !== 'WAITING') || candidates.find(matches)
    || (scheme && { ...scheme.operations[0], next_step: scheme.next_step });
  const item = display.stationRow(row, station, selected);
  const info = item.order_info || {};
  const badges = (info.flags || []).filter(tag => tag.tone !== 'config')
    .map(tag => tag.tone === 'amber' && info.is_delay ? { text: '延期', tone: tag.tone } : tag);
  const operations = row.active_packing_operations || [];
  const passed = (row.ready_lines || []).filter(line => line.pre_packing_completed ?? line.water_test_passed).length;
  if (passed) badges.push({ text: '前序完成 ' + passed + ' 项', tone: 'green' });
  if (station === 'dispatch' && (info.addressChanged || info.changed?.some(change => change?.field === 'customer_address_id'))) {
    badges.push({ text: '地址已改', tone: 'soft-red' });
  }
  const packages = station === 'dispatch' ? (row.ready_packages || []).length : new Set(operations.map(op => op.package_id)).size;
  const direct = (row.direct_lines || []).length;
  const summary = quality ? row.package_no : [packages && `${packages} 个包裹`, direct && `直发 ${direct} 项`].filter(Boolean).join(' · ');
  const notes = row.operation_notes || {};
  const labor = stationLabor(item, operations);
  const status = quality ? 'WAIT_QUALITY' : selected?.status || item.labor.status;
  const statusText = item.routeBlockedOnly ? '待配置' : ({
    WAIT_QUALITY: '待质检', WAITING: '等待前序', IN_PROGRESS: '作业中', COMPLETED: '已完成',
  })[status] || (labor.timing ? '作业中' : '待作业');
  const canInspect = row.allowed_actions?.inspect || row.allowed_actions?.inspect_complete;
  return {
    key: quality ? 'quality-' + row.id : station + '-' + item.key, station,
    url: quality ? display.detailUrl('quality', null, row.id) : display.detailUrl(station, item.key, selected?.id)
      + (!selected?.id && selected?.production_operation_id ? '&production_operation_id=' + selected.production_operation_id : ''),
    meta: item.operationTitle, funding: item.funding, statusText,
    statusTone: status === 'WAIT_QUALITY' || item.routeBlockedOnly ? 'amber' : status === 'COMPLETED' ? 'green' : 'gray',
    next: item.next, shipmentNo: row.shipment_no, badges, summary,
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
    ...labor,
    buttonText: quality ? (canInspect ? '去质检' : '查看作业') : item.routeBlockedOnly ? '查看' : item.buttonText,
  };
}

function stationTabs(rows, canInspect, qualityCount) {
  const stages = new Map();
  for (const row of rows) {
    if (row.stage_id && row.stage_name) stages.set(row.stage_id, { key: 'stage-' + row.stage_id, stage_id: row.stage_id, label: row.stage_name });
  }
  if (canInspect) rows.unshift(display.qualityTab(qualityCount));
  return display.stationLabels(rows.concat([...stages.values()], { key: 'progress', station: 'progress', label: '订单进度' }));
}

Page({
  data: {
    station: '', activeKey: '', stations: [], rows: [], keyword: '', page: 1, lastPage: 1, total: 0, loading: true, error: '',
    progressScopes: display.progressScopes, progressScope: display.progressScopes[0].key, progressRows: [],
    shortcut: null, tabsLeft: 0, canInspect: false,
  },
  onLoad(options = {}) {
    // 全厂进度独立于工位权限，只追加到当前页，不能作为工位传入发货接口。
    const canInspect = view.permissions()('sales_order.shipment.packing.quality');
    const stations = stationTabs(display.stations(), canInspect, null);
    const requested = ['progress', 'quality'].includes(options.tab) ? options.tab : options.station;
    const stage = Number(options.stage_id);
    const op = Number(options.production_operation_id);
    const defaultStation = display.qualityOnly() ? 'quality' : display.stations()[0]?.station || 'progress';
    const station = requested === 'progress' || (requested === 'quality' && canInspect) || display.stationAccess(requested) ? requested
      : stage || op || options.capability ? '' : defaultStation;
    this.filters = display.stationFilters({ station, stage_id: stage, operation_id: op, capability: options.capability });
    this.initial = !requested && station !== 'quality' && !stage && !op && !options.capability;
    this.setData({ stations, station, activeKey: station, canInspect,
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
    const { station, keyword, progressScope, canInspect } = this.data;
    const progress = station === 'progress';
    const quality = station === 'quality';
    this.setData({ loading: true, error: '' }, () => this.revealTab(sequence));
    const query = { keyword, page: this.data.page, per_page: 10 };
    const progressQuery = progress && display.progressFilters(progressScope);
    const request = progress
      ? production.orderProgress({ ...progressQuery, ...query })
      : quality ? packing.operations({ scope: 'quality', ...query, include_summary: 1 })
      : packing.workstations({ ...this.filters, ...query, include_counts: 1, include_quality_count: canInspect ? 1 : 0 });
    return request.then(response => {
      if (sequence !== this.sequence) return;
      const body = response.data || response;
      const page = view.rows(response);
      if (page.page > page.lastPage) { this.setData({ page: page.lastPage }); return this.load(); }
      // 作业接口的工位概览和 data 同级，工位接口则放在 data 内。待检角标直接采用本次分页总数。
      const stations = progress ? this.data.stations
        : stationTabs(display.stations(quality ? response : body), canInspect, quality ? page.total : body.quality_count);
      let current = progress ? null : stations.find(row => row.station === this.filters.station
        && (row.stage_id || 0) === (this.filters.stage_id || 0) && (row.operation_id || 0) === (this.filters.operation_id || 0));
      const shortcut = !progress && !page.rows.length && stations.find(row => row.count > 0 && row !== current
        && (!display.qualityOnly() || row.station === 'quality'));
      // 无指定工位的首页只在首次进入时定位到有待办的工位。搜索无结果、手动切换或刷新不能抢走用户的选择。
      if (this.initial && shortcut && !keyword) {
        this.initial = false;
        this.filters = display.stationFilters(shortcut);
        this.setData({ station: shortcut.station, activeKey: shortcut.key, page: 1 });
        return this.load();
      }
      this.initial = false;
      if (!progress && (!current || this.filters.capability)) {
        const label = this.filters.capability ? '按能力筛选' : display.stationName(station);
        current = { ...this.filters, key: 'selected', label, tabLabel: label, count: page.total };
        stations.unshift(current);
      }
      const list = progress
        ? { progressRows: page.rows.map(row => display.progressRow(row, progressQuery.scope)) }
        : { rows: page.rows.map(row => stationCard(row, this.filters)), stations, activeKey: current.key };
      this.setData({ ...list, shortcut: shortcut || null, page: page.page, lastPage: page.lastPage, total: page.total, loading: false },
        () => this.revealTab(sequence));
    }).catch(error => {
      if (sequence === this.sequence) this.setData({ loading: false, rows: [], progressRows: [], total: 0, lastPage: 1, error: view.errorText(error) });
    });
  },
  pickStation(event) {
    const activeKey = event.currentTarget.dataset.station;
    const selected = this.data.stations.find(row => row.key === activeKey);
    if (!selected || activeKey === this.data.activeKey) return;
    this.initial = false;
    this.filters = display.stationFilters(selected);
    const station = selected.station || '';
    // 快捷提示按全工位待办数展示，原搜索词可能在目标工位查不到这些单据。
    this.setData({ station, activeKey, keyword: event.currentTarget.dataset.shortcut ? '' : this.data.keyword,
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
    wx.navigateTo({ url: display.progressDetailUrl(event.currentTarget.dataset.id, this.data.progressScope) });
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
  revealTab(sequence) {
    if (this.data.stations.length <= 4 || sequence !== this.sequence) return;
    // 以实际可见边界定位，已完整显示的页签不动。首项永远留出内边距，末项不会越过内容宽度。
    const query = wx.createSelectorQuery().in(this);
    query.select('.tabs-scroll').boundingClientRect();
    query.select('.tabs-strip').boundingClientRect();
    query.select('.station-tab.on').boundingClientRect();
    query.exec(([box, strip, tab]) => {
      if (sequence !== this.sequence || !box || !strip || !tab) return;
      const inset = wx.getWindowInfo().windowWidth * 12 / 750;
      const left = box.left - strip.left;
      const offset = tab.left < box.left + inset ? tab.left - box.left - inset
        : tab.right > box.right - inset ? tab.right - box.right + inset : 0;
      if (Math.abs(offset) < 1) return;
      this.setData({ tabsLeft: Math.max(0, Math.min(strip.width - box.width, left + offset)) });
    });
  },
  turnPage(event) { const page = this.data.page + Number(event.currentTarget.dataset.delta); if (!this.data.loading && page >= 1 && page <= this.data.lastPage) { this.setData({ page }); this.load(); } },
  open(event) {
    const row = this.data.rows.find(item => item.key === event.currentTarget.dataset.id);
    if (row) wx.navigateTo({ url: row.url });
  },
});
