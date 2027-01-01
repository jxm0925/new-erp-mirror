const production = require('../../../services/production');
const view = require('../../../utils/warehouse-page');
const nav = require('../../../utils/production-nav');
const display = require('../../../utils/production-display');
const { fileUrl } = require('../../../components/workshop-reference/files');

const TABS = [{ key: 'mine', label: '我的待做' }, { key: 'available', label: '可接工序' }, { key: 'done', label: '已完工' }, { key: 'progress', label: '订单进度' }];
const REVIEW_TAB = { key: 'review', label: '待审核' };

function tabsFor(counts, tab) {
  const can = view.permissions();
  const execute = can('production.task.execute');
  const approve = can('production.scrap.approve');
  if (!can('production.task.view') && !execute) {
    const progress = TABS.find(item => item.key === 'progress');
    return approve ? [REVIEW_TAB, progress] : [progress];
  }
  // 生产负责人也可审核自己工单的申请，待审数量由后端按本人范围计算。
  return approve || (execute && (counts.review > 0 || tab === 'review'))
    ? TABS.concat([REVIEW_TAB])
    : TABS;
}

function buildSpecText(obj) {
  if (!obj) return '';
  if (obj.specification) return obj.specification;
  const parts = [obj.item_spec || obj.component_item_spec, obj.material_grade, obj.cut_spec].filter(Boolean);
  if (parts.length) return parts.join(' · ');
  if (obj.sku_name && obj.sku_name !== obj.product_name && obj.sku_name !== obj.item_name) return obj.sku_name;
  return '';
}

function decorate(row, tab, canExecute) {
  const planned = Number(row.planned_qty || 0);
  const done = Number(row.done_qty || 0);
  const canClaim = Boolean(canExecute && row.allowed && row.allowed.claim);
  const parent = row.parent_work_order;
  const parentOrderId = String(row.parent_work_order_id || (parent && parent.id) || '');
  const specText = buildSpecText(row);
  const pendingReturn = Number(row.pending_repair_return_count) > 0;
  const started = row.work_status === 'in_progress' || done > 0 || Number(row.my_labor_hours) > 0;
  let opStatusLabel = row.work_status_label || '';
  let opStatusTheme = 'gray';
  if (pendingReturn) {
    opStatusLabel = '待交回发货';
    opStatusTheme = 'amber';
  } else if (row.timing) {
    opStatusLabel = '计时中';
    opStatusTheme = 'soft-red';
  } else if (row.paused) {
    opStatusLabel = '已暂停';
    opStatusTheme = 'amber';
  } else if (tab === 'done' || row.status === 'done') {
    opStatusLabel = '已完工';
    opStatusTheme = 'green';
  } else if (tab === 'mine' || row.owner_name) {
    opStatusLabel = started ? '作业中' : (row.here_qty ? '待作业' : row.work_status_label);
    opStatusTheme = 'amber';
  } else if (tab === 'available') {
    opStatusLabel = row.work_status_label || '可接';
    opStatusTheme = canClaim ? 'soft-red' : 'gray';
  }
  // 派工或提前认领就会有参与角色，不能据此判断已经开工。交回发货可能在末道完成之后。
  let buttonText = '查看';
  if (canExecute && tab !== 'done' && !row.paused) {
    if (tab === 'available') buttonText = canClaim ? '接单开始' : '查看';
    else if (pendingReturn || row.timing) buttonText = '继续作业';
    else if (row.status !== 'done' && row.here_qty) {
      if (started) buttonText = '继续作业';
      else if (row.is_owner) buttonText = '开始作业';
    }
  }
  return Object.assign({}, row, {
    key: row.key || `${row.id}-${row.lane || 'normal'}`,
    lane: row.lane || 'normal',
    title: row.title || row.operation_name,
    unitShort: row.unit_short || row.unit_name || '台',
    parentOrderId,
    parentOrderNo: row.parent_work_order_no || (parent && parent.work_order_no),
    specText,
    opStatusLabel,
    opStatusTheme,
    plannedText: view.quantity(row.planned_qty),
    doneText: view.quantity(row.done_qty),
    percent: planned > 0 ? Math.min(100, Math.round(done / planned * 100)) : 0,
    dueText: display.dueShort(row.order_info) || String(row.planned_finish_date || '').slice(5, 10),
    order_info: display.orderInfo(row.order_info, row),
    flags: display.flags(row.order_info, { ...row, specText }, false),
    opNote: row.current_op_note || row.sales_note || null,
    myText: display.formatMinutes(row.my_labor_minutes ?? Number(row.my_labor_hours) * 60),
    buttonText,
  });
}

function buildGroups(rows, expandedMap) {
  const map = {};
  const list = [];
  const workOrders = new Map();
  const parentIds = new Set();
  rows.forEach(item => {
    const id = String(item.work_order_id);
    if (!workOrders.has(id)) workOrders.set(id, item);
    if (item.parentOrderId && item.parentOrderId !== id) parentIds.add(item.parentOrderId);
  });

  rows.forEach(item => {
    const parent = item.parent_work_order;
    const id = String(item.work_order_id);
    const parentRow = item.parentOrderId !== id && workOrders.get(item.parentOrderId);
    // 折叠区只展示一级，带有本页子工序的工单要保留自己的卡片。
    const nested = Boolean(parentRow && !parentIds.has(id));
    const card = nested ? parentRow : item;
    const groupKey = `wo-${card.work_order_id}`;
    if (!map[groupKey]) {
      const mainInfo = {
        id: card.work_order_id,
        work_order_no: card.work_order_no,
        product_name: card.product_name || card.item_name,
        imageUrl: fileUrl(card.product_image),
        specText: card.specText,
        order_info: card.order_info,
        pendingChange: display.pendingChange(card.order_info),
        appliedChange: display.appliedChangeLine(card.order_info),
        badges: card.flags.filter(tag => tag.tone !== 'config'),
        configTags: card.flags.filter(tag => tag.tone === 'config'),
        stock_reason_text: card.stock_reason_text || card.stock_reason_label,
        customer_name: card.order_info?.customer_name || card.customer_name,
        sales_order_no: card.order_info?.sales_order_no || card.sales_order_no,
        plannedText: card.plannedText,
        unit_name: card.unit_name || card.unitShort || '台',
        dueText: card.dueText,
        paused: card.paused,
        pause_reason: card.pause_reason,
        is_rework_order: card.is_rework_order,
        parentOrderNo: card.parentOrderNo,
        semi_summary: [],
      };
      map[groupKey] = {
        key: groupKey,
        expanded: false,
        main: mainInfo,
        mainTasks: [],
        subMap: {},
        subGroups: [],
      };
      list.push(map[groupKey]);
    }
    const group = map[groupKey];
    if (!group.main.sales_order_no && (item.sales_order_no || (parent && parent.sales_order_no))) {
      group.main.sales_order_no = (parent && parent.sales_order_no) || item.sales_order_no;
    }
    if (!group.main.customer_name && (item.customer_name || (parent && parent.customer_name))) {
      group.main.customer_name = (parent && parent.customer_name) || item.customer_name;
    }
    if (!nested && item.semi_summary && item.semi_summary.length && !group.main.semi_summary.length) {
      group.main.semi_summary = item.semi_summary.map(s => Object.assign({}, s, {
        specText: buildSpecText(s),
        plannedText: view.quantity(s.planned_qty),
        storedText: view.quantity(s.stored_qty),
      }));
    }
    if (nested) {
      const subKey = `sub-${item.work_order_id}`;
      if (!group.subMap[subKey]) {
        const subGroup = {
          id: item.work_order_id,
          work_order_no: item.work_order_no,
          product_name: item.product_name || item.item_name,
          item_name: item.item_name,
          item_code: item.item_code,
          specText: item.specText,
          configText: display.configText(item.order_info, item),
          pendingChange: display.pendingChange(item.order_info),
          appliedChange: display.appliedChangeLine(item.order_info),
          plannedText: item.plannedText,
          storedText: view.quantity(item.stored_qty || 0),
          unit_name: item.unit_name || item.unitShort || '件',
          dueText: item.dueText,
          is_rework_order: item.is_rework_order,
          status_label: item.work_order_status_label,
          paused: item.paused,
          pause_reason: item.pause_reason,
          tasks: [],
        };
        group.subMap[subKey] = subGroup;
        group.subGroups.push(subGroup);
      }
      group.subMap[subKey].tasks.push(item);
    } else {
      group.mainTasks.push(item);
    }
  });

  // 合并 semi_summary 中的子工单信息，保证下挂子工单区域可查看全部子工单及生产内容
  list.forEach(group => {
    const semiList = group.main.semi_summary || [];
    semiList.forEach(semi => {
      if (map[`wo-${semi.id}`]) return;
      const subKey = `sub-${semi.id}`;
      if (!group.subMap[subKey]) {
        const subGroup = {
          id: semi.id,
          work_order_no: semi.work_order_no,
          product_name: semi.item_name || semi.product_name,
          item_name: semi.item_name,
          item_code: semi.item_code,
          specText: semi.specText || buildSpecText(semi),
          configText: display.configText(semi.order_info, semi),
          pendingChange: display.pendingChange(semi.order_info),
          appliedChange: display.appliedChangeLine(semi.order_info),
          plannedText: semi.plannedText || view.quantity(semi.planned_qty),
          storedText: semi.storedText || view.quantity(semi.stored_qty),
          unit_name: semi.unit_name || '件',
          is_rework_order: false,
          status_label: semi.status_label || '',
          tasks: [],
        };
        group.subMap[subKey] = subGroup;
        group.subGroups.push(subGroup);
      } else if (!group.subMap[subKey].specText && semi.specText) {
        group.subMap[subKey].specText = semi.specText;
      }
    });

    // 子工单当前工序和人员：上级工序可先开工等子件，折叠时也要能看到谁在做。
    const progressById = {};
    semiList.forEach(semi => { progressById[String(semi.id)] = (semi.progress || []).join('；'); });
    const mainConfig = group.main.configTags.map(tag => tag.text).join(' · ');
    group.subGroups.forEach(sub => {
      sub.progressText = progressById[String(sub.id)] || '';
      if (sub.configText === mainConfig) sub.configText = '';
    });

    const subNames = group.subGroups
      .map(s => {
        const name = s.product_name || s.item_name || '';
        const state = s.progressText || s.status_label;
        return name && state ? `${name}（${state}）` : name;
      })
      .filter(Boolean)
      .filter((v, i, a) => a.indexOf(v) === i)
      .join('、');
    const subTaskCount = group.subGroups.reduce((sum, s) => sum + (s.tasks ? s.tasks.length : 0), 0);
    const hasExplicitExpand = Boolean(expandedMap && Object.prototype.hasOwnProperty.call(expandedMap, group.key));

    if (group.main.is_rework_order || group.mainTasks.some(task => task.lane === 'rework')) {
      group.main.badges.push({ text: '返工', tone: 'soft-red' });
    }
    if (group.main.paused) group.main.badges.push({ text: '已暂停', tone: 'amber' });
    group.subCount = group.subGroups.length;
    group.subSummaryNames = subNames;
    group.expanded = hasExplicitExpand ? Boolean(expandedMap[group.key]) : subTaskCount > 0;
  });

  // 分组只在本地构建时需要索引，避免将所有子工序重复传到渲染层。
  return list.map(({ subMap, ...group }) => group);
}

function reviewMedia(media, photos) {
  const items = (media || []).slice();
  (photos || []).forEach(url => { if (!items.some(item => item.url === url)) items.push({ type: 'image', url }); });
  return items;
}

function decorateReview(row, kind) {
  row = Object.assign({}, row, {
    stockBadge: row.source_type === 'stock' ? display.stockBadge(row) : null,
    order_info: display.orderInfo(row.order_info, row),
    configTags: display.configTags(row.order_info, row),
    pendingChange: display.pendingChange(row.order_info),
    appliedChange: display.appliedChangeLine(row.order_info),
    submittedText: view.dateTime(row.submitted_at).slice(5, 16),
  });
  if (kind === 'scrap') {
    return Object.assign({}, row, {
      key: `s${row.id}`,
      kind,
      line: row.serial_no && '设备 ' + row.serial_no,
      reasonText: [(row.reason_tags || []).join('、'), row.reason].filter(Boolean).join('：'),
      who: row.reporter_name,
      media: reviewMedia(row.media, row.photos),
    });
  }
  const plan = row.plan || {};
  const lines = (row.lines || []).map(l => `${l.component_item_name}${l.serial_no ? ' ' + l.serial_no : ' ' + view.quantity(l.qty) + (l.unit_name || '')}`).join('、');
  return Object.assign({}, row, {
    key: `p${row.id}`,
    kind,
    line: [row.return_no, row.plan_label, plan.action === 'rework' && plan.start_operation_name && '自' + plan.start_operation_name + '工序起'].filter(Boolean).join(' · '),
    reasonText: [row.summary || lines, row.reason].filter(Boolean).join('；'),
    who: row.requested_by_name,
    media: reviewMedia(plan.media, plan.photos),
  });
}

Page({
  data: {
    tabs: [],
    tab: 'mine',
    counts: { mine: 0, available: 0 },
    rows: [],
    groups: [],
    expandedMap: {},
    reviews: [],
    page: 1,
    lastPage: 1,
    total: 0,
    loading: true,
    busy: false,
    error: '',
    keyword: '',
    canExecute: false,
    progressScopes: display.progressScopes,
    progressScope: display.progressScopes[0].key,
    progressRows: [],
  },
  onLoad(options) {
    const tab = String((options && options.tab) || '').trim();
    const tabs = tabsFor(this.data.counts, tab);
    this.setData({
      tabs,
      tab: tabs.some(t => t.key === tab) ? tab : tabs[0].key,
      keyword: options && options.keyword ? decodeURIComponent(options.keyword) : '',
    });
  },
  onShow() { if (this.mediaReturning) { this.mediaReturning = false; return; } this.load(); },
  onHide() { if (this.mediaActive) this.mediaReturning = true; },
  onUnload() { this.sequence = (this.sequence || 0) + 1; },
  mediaActivity(event) { this.mediaActive = event.detail.active; },
  onPullDownRefresh() { this.load().finally(() => wx.stopPullDownRefresh()); },
  load() {
    const sequence = this.sequence = (this.sequence || 0) + 1;
    this.setData({ loading: true, error: '' });
    if (this.data.tab === 'review') return this.loadReviews(sequence);
    if (this.data.tab === 'progress') return this.loadProgress(sequence);
    const tab = this.data.tab;
    return production.tasks({ tab, page: this.data.page, per_page: 10, keyword: this.data.keyword }).then(response => {
      if (sequence !== this.sequence || tab !== this.data.tab) return;
      const paged = view.rows(response);
      const canExecute = Boolean(response.permissions && response.permissions.execute);
      const counts = response.counts || response.data?.counts || {
        mine: tab === 'mine' ? paged.total || paged.rows.length : this.data.counts.mine,
        available: 0,
      };
      const rows = paged.rows.map(row => decorate(row, tab, canExecute));
      const groups = buildGroups(rows, this.data.expandedMap);
      this.setData({
        rows,
        groups,
        page: paged.page,
        lastPage: paged.lastPage,
        total: paged.total,
        canExecute,
        counts,
        tabs: tabsFor(counts, tab),
      });
    }).catch(error => { if (sequence === this.sequence) this.setData({ error: view.errorText(error) }); })
      .finally(() => { if (sequence === this.sequence) this.setData({ loading: false }); });
  },
  hideProductImage(event) {
    const { index, url } = event.currentTarget.dataset;
    // 翻页、切换页签后旧图片的错误事件可能晚到，不清空同位置的新图。
    if (this.data.groups[index]?.main.imageUrl === url) {
      this.setData({ [`groups[${index}].main.imageUrl`]: '' });
    }
  },
  toggleGroup(event) {
    const key = event.currentTarget.dataset.key;
    if (!key) return;
    const target = (this.data.groups || []).find(g => g.key === key);
    const nextExpanded = target ? !target.expanded : !this.data.expandedMap[key];
    const expandedMap = Object.assign({}, this.data.expandedMap, {
      [key]: nextExpanded,
    });
    const groups = (this.data.groups || []).map(g => (
      g.key === key ? Object.assign({}, g, { expanded: nextExpanded }) : g
    ));
    this.setData({ expandedMap, groups });
  },
  // 车间公共订单进度：所有登录员工可看，不按接单人筛选。
  loadProgress(sequence) {
    const filters = display.progressFilters(this.data.progressScope);
    return production.orderProgress({ ...filters, keyword: this.data.keyword, page: this.data.page, per_page: 10 }).then(response => {
      if (sequence !== this.sequence) return;
      const paged = view.rows(response);
      if (paged.page > paged.lastPage && paged.lastPage >= 1) { this.setData({ page: paged.lastPage }); return this.loadProgress(sequence); }
      this.setData({
        progressRows: paged.rows.map(row => display.progressRow(row, filters.scope)), rows: [], groups: [], reviews: [],
        page: paged.page, lastPage: paged.lastPage, total: paged.total,
        loading: false,
      });
    }).catch(error => { if (sequence === this.sequence) this.setData({ loading: false, error: view.errorText(error) }); });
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
  loadReviews(sequence) {
    this.setData({ reviews: [] });
    return production.reviews({ page: this.data.page, per_page: 10 }).then(response => {
      if (sequence !== this.sequence) return;
      const paged = view.rows(response);
      // 处理末页最后一条后，回到新的末页，避免仍有待办却出现空列表。
      if (paged.page > paged.lastPage) {
        this.setData({ page: paged.lastPage });
        return this.loadReviews(sequence);
      }
      const counts = Object.assign({}, this.data.counts, { review: paged.total });
      this.setData({
        reviews: paged.rows.map(row => decorateReview(row, row.kind)),
        counts, tabs: tabsFor(counts, 'review'), page: paged.page, lastPage: paged.lastPage,
        total: paged.total, loading: false,
      });
    }).catch(error => { if (sequence === this.sequence) this.setData({ loading: false, error: view.errorText(error) }); });
  },
  review(event) {
    const { key, approve } = event.currentTarget.dataset;
    const row = this.data.reviews.find(item => item.key === key);
    if (!row || this.data.busy || this.data.loading) return;
    const yes = approve === 'yes' || approve === true;
    const infoSub = row.kind === 'scrap'
      ? (yes ? `确认 ${row.serial_no || ''} 报废？确认后该单件将终止生产。` : '驳回后该单件保留在当前工序继续返工。')
      : (yes ? `处置方案：${row.plan_label}。方案通过后仍需仓库接收入库${row.plan && row.plan.action === 'rework' ? '，接收后下达返工子工单' : ''}。` : '驳回后退回物料保留在原工序。');
    view.modal(this, {
      mode: 'input',
      theme: yes ? 'default' : 'danger',
      title: yes ? (row.kind === 'scrap' ? '审核报废申请' : '审核不良处置申请') : '驳回申请',
      infoMain: row.kind === 'scrap' ? `${row.product_name || ''} · ${row.serial_no || ''}` : `${row.product_name || ''} · ${row.return_no || ''}`,
      infoSub,
      inputLabel: '审核意见 / 备注（选填）：',
      quickTagsLabel: '快捷意见：',
      quickTags: yes ? ['核实属实，同意处置', '按规范执行'] : ['现场复检可修复', '资料不全请补充照片'],
      placeholderText: yes ? '请填写审核意见（选填）' : '请填写驳回原因（选填）',
      confirmText: yes ? '确认审核通过' : '确认驳回',
      success: res => {
        if (!res.confirm) return;
        const payload = { approve: yes, remark: res.content || '', expected_version: row.business_version };
        this.setData({ busy: true });
        (row.kind === 'scrap' ? production.reviewScrap(row.id, payload) : production.reviewPlan(row.id, payload)).then(response => {
          wx.showToast({ title: response.message || '已处理', icon: 'none' });
          this.load();
        }).catch(error => view.modal(this, { theme: 'warn', title: '审核处理失败', content: view.errorText(error), showCancel: false }))
          .finally(() => this.setData({ busy: false }));
      },
    });
  },
  previewPhoto(event) {
    const { url, urls } = event.currentTarget.dataset;
    wx.previewImage({ current: url, urls: urls || [url] });
  },
  pickTab(event) {
    const tab = event.currentTarget.dataset.tab;
    if (tab === this.data.tab || !this.data.tabs.some(item => item.key === tab)) return;
    this.setData({ tab, page: 1, lastPage: 1, total: 0, rows: [], groups: [], reviews: [], progressRows: [] });
    this.load();
  },
  keywordInput(event) { this.setData({ keyword: event.detail.value }); },
  clearKeyword() {
    this.setData({ keyword: '', page: 1 });
    this.load();
  },
  search() { this.setData({ page: 1 }); this.load(); },
  turnPage(event) {
    const page = this.data.page + Number(event.currentTarget.dataset.delta);
    if (!this.data.loading && page > 0 && page <= this.data.lastPage) { this.setData({ page }); this.load(); }
  },
  open(event) {
    const { id, lane } = event.currentTarget.dataset;
    nav.openTask(id, lane || 'normal');
  },
  openWorkOrder(event) {
    nav.openWorkOrder(event.currentTarget.dataset.id);
  },
  back() { view.back(); },
});
