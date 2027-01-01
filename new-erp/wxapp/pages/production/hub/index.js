const util = require('../../../utils/util.js');
const view = require('../../../utils/warehouse-page.js');
const nav = require('../../../utils/production-nav');
const production = require('../../../services/production.js');
const warehouse = require('../../../services/warehouse.js');
const packing = require('../../../services/packing.js');
const display = require('../../../utils/production-display');
const auth = require('../../../services/erp-auth.js');

function toNum(value, fallback = 0) {
  const num = Number(value);
  return Number.isFinite(num) ? num : fallback;
}

function formatHours(value) {
  const num = toNum(value, 0);
  if (num <= 0) return '0h';
  const rounded = Math.round(num * 10) / 10;
  return `${rounded}h`;
}

function sessionSnapshot() {
  const user = wx.getStorageSync('erp_user') || {};
  const permissions = wx.getStorageSync('erp_permissions') || [];
  // 权限列表顺序可能变化，只有账号或实际授权变化才需要丢弃已展示的数据。
  const codes = Array.isArray(permissions) ? permissions.slice() : Object.keys(permissions).filter(key => permissions[key] === true);
  return JSON.stringify([user.legacy_id || user.id, codes.sort()]);
}

function moduleState(result) {
  if (result.status === 'fulfilled' && result.value === null) return { status: 'hidden', label: '', message: '' };
  if (result.status === 'fulfilled') return { status: 'ready', label: '', message: '' };
  const error = result.reason || {};
  if (error.statusCode === 403) return { status: 'forbidden', label: '无权查看', message: '当前账号没有查看权限' };
  return { status: 'error', label: '加载失败', message: view.errorText(error) };
}

function hubAccess() {
  const can = view.permissions();
  return {
    workOrder: can('production.task.execute') || can('production.task.view'),
    cutting: can('production.task.execute') || can('production.work_order.edit'),
    warehouse: ['inventory.post.view', 'sales_return.view', 'sales_order.shipment.view', 'sales_order.shipment.post', 'purchase_return.view'].some(can),
    shipment: ['sales_order.shipment.packing.execute', 'sales_order.shipment.packing.quality', 'sales_order.shipment.packing.view', 'sales_order.shipment.post', 'sales_order.shipment.dispatch', 'sales_order.shipment.view', 'inventory.outbound.execute'].some(can),
    stats: can('production.board') || can('production.task.view'),
    scan: can('production.serial.view')
  };
}

Page({
  data: {
    hasToken: false,
    hasHubData: false,
    access: { workOrder: false, cutting: false, warehouse: false, shipment: false, stats: false, scan: false },
    loading: false,
    moduleStates: {},
    loadErrors: [],
    userName: '生产账号',
    userRole: '生产与仓储',
    userInitial: '生',
    statusSubtitle: '生产工单 · 仓储出入库 · 发货作业 · 实时看板',
    heroStats: {
      availableOrders: '--',
      activeOrders: '--',
      warehouseTodoCount: '--',
      shipmentPendingCount: '--',
      todayHours: '--'
    },
    moduleStats: {
      workOrder: {
        badge: '车间作业',
        mineCount: '--',
        claimableCount: '--'
      },
      warehouse: {
        badge: '出入库',
        inboundToday: '--',
        outboundToday: '--'
      },
      shipment: {
        badge: '发货作业'
      },
      stats: {
        badge: '实时看板',
        completedUnitsToday: '--',
        secondaryValue: '--',
        secondaryLabel: '待入库'
      }
    },
    shipmentStations: [],
    activeWorkList: [],
    showStatsModal: false,
    statsDetail: {
      completedUnitsToday: '--',
      inProgressUnits: '--',
      pendingReceiptUnits: '--',
      reworkUnits: '--',
      availableOrders: '--',
      activeOrders: '--',
      todayHours: '--',
      warehouseTodoCount: '--',
      inboundToday: '--',
      outboundToday: '--',
      shipmentPendingCount: '--',
      recentReports: [],
      recentReceipts: []
    },
    serialScanResult: null,
    orderProgress: null
  },

  onLoad(options = {}) {
    this.options = options || {};
    this._openStatsOnLoad = this.options.panel === 'stats';
  },

  onShow() {
    this._unloaded = false;
    this.syncSessionAndLoad();
  },

  onUnload() {
    this._unloaded = true;
    this._requestId = (this._requestId || 0) + 1;
    this._sessionRequestId = (this._sessionRequestId || 0) + 1;
  },

  onPullDownRefresh() {
    this.syncSessionAndLoad();
  },

  syncSessionAndLoad(refreshSession = true) {
    const token = wx.getStorageSync('erp_token');
    const erpUser = wx.getStorageSync('erp_user') || {};
    const hasToken = Boolean(token);
    const permissionSnapshot = sessionSnapshot();
    const displayName =
      erpUser.nickname || erpUser.display_name || erpUser.realname || erpUser.name || erpUser.username || '生产账号';
    const roleName = erpUser.role_name || erpUser.department_name || '生产与仓储';
    const initial = String(displayName).trim().slice(0, 1) || '生';
    if (this._sessionToken !== token || this._permissionSnapshot !== permissionSnapshot) {
      if (this._sessionToken !== token || refreshSession) {
        this._sessionRequestId = (this._sessionRequestId || 0) + 1;
        this._sessionPromise = null;
      }
      this._sessionToken = token;
      this._permissionSnapshot = permissionSnapshot;
      this._requestId = (this._requestId || 0) + 1;
      this._loadPromise = null;
      this.setData({
        loading: false,
        access: hasToken ? hubAccess() : { workOrder: false, cutting: false, warehouse: false, shipment: false, stats: false, scan: false },
        showStatsModal: false,
        serialScanResult: null
      });
      this.applyAggregatedData(null, null, null, null, {});
    }

    this.setData({
      hasToken,
      userName: hasToken ? displayName : '生产账号',
      userRole: hasToken ? roleName : '未登录',
      userInitial: hasToken ? initial : '生'
    });
    if (!hasToken) {
      wx.stopPullDownRefresh();
      return;
    }

    if (!refreshSession) {
      if (this._openStatsOnLoad && this.data.access.stats) {
        this._openStatsOnLoad = false;
        this.setData({ showStatsModal: true });
      }
      return this.loadHubData();
    }
    if (this._sessionPromise) return this._sessionPromise;
    const sessionRequestId = this._sessionRequestId = (this._sessionRequestId || 0) + 1;
    this._requestId = (this._requestId || 0) + 1;
    this._loadPromise = null;
    this.setData({ loading: true });
    this._sessionPromise = auth.me({ silent: true })
      .then(response => {
        if (this._unloaded || sessionRequestId !== this._sessionRequestId) return;
        if (wx.getStorageSync('erp_token') !== token) return this.syncSessionAndLoad();
        wx.setStorageSync('erp_user', response.user || {});
        wx.setStorageSync('erp_permissions', response.permissions || []);
        // 权限可能已在后台调整；每次成功刷新都重新放行，让后续接口重新确认上次的403。
        this.setData({ access: hubAccess() });
        return this.syncSessionAndLoad(false);
      })
      .catch(error => {
        if (this._unloaded || sessionRequestId !== this._sessionRequestId) return;
        if (wx.getStorageSync('erp_token') !== token) return this.syncSessionAndLoad();
        this.setData({
          loading: false,
          loadErrors: [{ key: 'session', name: '账号权限', message: view.errorText(error) }],
          statusSubtitle: '账号权限未能更新，请重试'
        });
      })
      .finally(() => {
        if (this._unloaded || sessionRequestId !== this._sessionRequestId) return;
        this._sessionPromise = null;
        wx.stopPullDownRefresh();
      });
    return this._sessionPromise;
  },

  async shipmentSummary(requestId) {
    if (display.qualityOnly()) {
      return packing.operations({ scope: 'quality', page: 1, per_page: 10 });
    }
    const entry = display.stations()[0];
    if (!entry) return null;
    const page = { page: 1, per_page: 10, include_counts: 1 };
    const response = await packing.workstations({ ...page, station: entry.station });
    if (this._unloaded || requestId !== this._requestId || view.rows(response).rows.length) return response;
    const target = display.stations(response.data || response).find(row => row.count > 0 && row.station !== entry.station);
    if (!target || wx.getStorageSync('erp_token') !== this._sessionToken) return response;
    // 首个有权限的入口可能没有任务，按概览补读一个有待办的分页供首页直达，不遍历所有工位。
    return packing.workstations({ ...page, ...display.stationFilters(target) }).catch(() => response);
  },

  loadHubData() {
    const token = wx.getStorageSync('erp_token');
    if (!token || token !== this._sessionToken || sessionSnapshot() !== this._permissionSnapshot) return this.syncSessionAndLoad();
    if (this._loadPromise) return this._loadPromise;
    const requestId = this._requestId = (this._requestId || 0) + 1;
    const permissionSnapshot = this._permissionSnapshot;
    const access = this.data.access;

    this.setData({ loading: true });
    // 从进度页返回时保留卡片和待办高度，避免刷新瞬间滚动位置改变、误触其他入口。
    if (!this.data.hasHubData) {
      const loadingState = { status: 'loading', label: '同步中', message: '' };
      const hiddenState = { status: 'hidden', label: '', message: '' };
      this.applyAggregatedData(null, null, null, null, {
        workOrder: access.workOrder ? loadingState : hiddenState,
        warehouse: access.warehouse ? loadingState : hiddenState,
        shipment: access.shipment ? loadingState : hiddenState,
        stats: access.stats ? loadingState : hiddenState
      });
    }

    this._loadPromise = Promise.allSettled([
      access.workOrder ? production.tasks({ tab: 'mine', page: 1, per_page: 10 }) : null,
      access.warehouse ? warehouse.summary() : null,
      access.shipment ? this.shipmentSummary(requestId) : null,
      access.stats ? production.board({}) : null
    ])
      .then(([tasksRes, warehouseRes, packingRes, boardRes]) => {
        if (this._unloaded || requestId !== this._requestId) return;
        if (wx.getStorageSync('erp_token') !== token || sessionSnapshot() !== permissionSnapshot) {
          this.syncSessionAndLoad();
          return;
        }
        const taskRaw = tasksRes.status === 'fulfilled' ? tasksRes.value : null;
        const warehouseRaw = warehouseRes.status === 'fulfilled' ? warehouseRes.value : null;
        const packingRaw = packingRes.status === 'fulfilled' ? packingRes.value : null;
        const boardRaw = boardRes.status === 'fulfilled' ? boardRes.value : null;

        this.applyAggregatedData(taskRaw, warehouseRaw, packingRaw, boardRaw, {
          workOrder: moduleState(tasksRes), warehouse: moduleState(warehouseRes),
          shipment: moduleState(packingRes), stats: moduleState(boardRes)
        });
      })
      .finally(() => {
        if (this._unloaded || requestId !== this._requestId) return;
        this._loadPromise = null;
        this.setData({ loading: false });
        wx.stopPullDownRefresh();
      });
    return this._loadPromise;
  },

  applyAggregatedData(taskRaw, warehouseRaw, packingRaw, boardRaw, moduleStates) {
    const access = Object.assign({}, this.data.access);
    Object.keys(moduleStates).forEach(key => {
      if (moduleStates[key].status === 'forbidden') access[key] = false;
    });
    const taskReady = access.workOrder && Boolean(taskRaw);
    const warehouseReady = access.warehouse && Boolean(warehouseRaw);
    const packingReady = access.shipment && Boolean(packingRaw);
    const boardReady = access.stats && Boolean(boardRaw);
    const labels = { workOrder: '工单', warehouse: '仓库', shipment: '发货', stats: '统计' };
    const loadErrors = Object.keys(moduleStates).filter(key => moduleStates[key].status === 'error')
      .map(key => ({ key, name: labels[key], message: moduleStates[key].message }));
    taskRaw = taskReady ? taskRaw : {};
    warehouseRaw = warehouseReady ? warehouseRaw : {};
    packingRaw = packingReady ? packingRaw : {};
    boardRaw = boardReady ? boardRaw : {};
    // 1. 工单任务数据（TaskQueryService::tasks）
    const taskPaged = view.rows(taskRaw);
    const taskItems = Array.isArray(taskPaged.rows) ? taskPaged.rows : [];
    const taskCounts = taskRaw.counts || (taskRaw.data && taskRaw.data.counts) || {};
    const mineCount = toNum(taskCounts.mine, taskPaged.total || taskItems.length);
    const claimableCount = toNum(taskCounts.available, 0);
    const timingCount = taskItems.filter(item => Boolean(item.timing)).length;

    // 2. 仓库工作设备数据（Warehouse summary）
    const whBody = warehouseRaw.data || warehouseRaw || {};
    const whTodosRaw = (whBody.todos && whBody.todos.data) || (Array.isArray(whBody.todos) ? whBody.todos : []);
    const whTodoCount = toNum(whBody.todos && whBody.todos.total, whTodosRaw.length);
    const inboundToday = toNum(whBody.today_inbound, 0);
    const outboundToday = toNum(whBody.today_outbound, 0);

    // 3. 发货数据（Packing operations）
    const packingPaged = view.rows(packingRaw);
    const activePackingItems = Array.isArray(packingPaged.rows) ? packingPaged.rows : [];
    const stationBody = packingRaw.data || packingRaw;
    const stationCounts = stationBody.station_counts || {};
    const qualityOnly = display.qualityOnly();
    const entries = qualityOnly ? [display.qualityTab(packingPaged.total)] : display.stations(packingReady ? stationBody : { stations: [] });
    const shipmentStations = display.stationLabels(entries).map(station => ({
      ...station, count: packingReady ? toNum(station.count) : '--',
    }));
    // 纯质检看逐作业待检总数。兼岗用户仍看工位汇总，不重复加上同一批待检商品。
    const shipmentPendingCount = qualityOnly ? packingPaged.total : Object.values(stationCounts).reduce((sum, count) => sum + toNum(count), 0);

    // 4. 统计看板数据（TaskQueryService::board）
    const boardBody = boardRaw.data || boardRaw || {};
    const boardStats = boardBody.stats || {};
    const completedUnitsToday = toNum(boardStats.today_completed_units, 0);
    const inProgressUnits = toNum(boardStats.in_progress_units, 0);
    const pendingReceiptUnits = toNum(boardStats.waiting_receipt, 0);
    const reworkUnits = toNum(boardStats.rework_units, 0);
    const availableOrders = toNum(taskCounts.available_work_orders);
    const activeOrders = toNum(taskCounts.active_work_orders);
    const displayHours = boardStats.today_minutes > 0 && boardStats.today_minutes < 60
      ? display.formatMinutes(boardStats.today_minutes)
      : formatHours(boardStats.today_hours);
    const recentReports = Array.isArray(boardBody.recent_reports) ? boardBody.recent_reports.slice(0, 5) : [];
    const recentReceipts = Array.isArray(boardBody.today_receipts) ? boardBody.today_receipts.slice(0, 5) : [];

    // 5. 构建【我的当前作业】直达待办列表
    const activeWorkList = [];

    taskItems.slice(0, 3).forEach(task => {
      const isTiming = Boolean(task.timing);
      const hereQty = toNum(task.here_qty, Math.max(0, toNum(task.planned_qty, 0) - toNum(task.done_qty, 0)));
      activeWorkList.push({
        id: `task-${task.key || task.id}`,
        type: 'task',
        targetId: task.id,
        lane: task.lane || 'normal',
        tagText: isTiming ? '工单 · 计时中' : '工单 · 待报工',
        tagClass: 'tag-red',
        code: `${task.work_order_no || '工单'} · ${task.title || task.operation_name || '工序'}`,
        desc: `${task.product_name || '生产任务'}（本道 ${hereQty} ${task.unit_short || '台'}）`,
        configText: display.configText(task.order_info, task),
        btnText: isTiming ? '继续报工' : '去报工',
        btnClass: isTiming ? 'btn-solid-red' : 'btn-outline-red'
      });
    });

    whTodosRaw.slice(0, 2).forEach(todo => {
      const decorated = view.decorate(todo);
      activeWorkList.push({
        id: `wh-${todo.key || todo.id}`,
        type: 'warehouse',
        rawTodo: decorated,
        tagText: `仓库 · ${todo.title || '待办理'}`,
        tagClass: 'tag-orange',
        code: todo.number || todo.work_order_no || todo.title || '仓库单据',
        desc: `${todo.item_name || '仓储物料'}${decorated.quantityText ? ` · ${decorated.quantityText} ${todo.unit_name || ''}` : ''}`,
        btnText: '去办理',
        btnClass: 'btn-outline-red'
      });
    });

    activePackingItems.slice(0, 2).forEach(raw => {
      const station = raw.station || display.stationFor(raw);
      if (!station) return;
      const item = display.stationRow(qualityOnly && station === 'pack' ? { ...raw, active_packing_operations: [raw] } : raw, station);
      activeWorkList.push({
        id: qualityOnly ? 'quality-' + raw.id : 'station-' + station + '-' + item.key,
        type: 'shipment', station: qualityOnly ? 'quality' : station, targetId: item.key,
        operationId: qualityOnly ? raw.id : station === 'pack' ? item.labor?.id : 0,
        tagText: qualityOnly ? '待质检 · ' + item.operationTitle : item.operationTitle,
        tagClass: 'tag-red', code: item.shipment_no || item.title,
        fundingAlert: item.funding?.blocked ? item.funding.label : '',
        configText: item.lineConfigs || display.configText(item.order_info, item),
        desc: [qualityOnly && raw.package_no, item.title, item.next?.text].filter(Boolean).join(' · '),
        btnText: qualityOnly && raw.allowed_actions?.inspect ? '去质检' : item.buttonText, btnClass: 'btn-outline-red'
      });
    });

    this.setData({
      access,
      hasHubData: taskReady || warehouseReady || packingReady || boardReady,
      moduleStates,
      shipmentStations,
      loadErrors,
      showStatsModal: this.data.showStatsModal && access.stats,
      statusSubtitle:
        loadErrors.length > 0
          ? '部分数据未能加载，请查看提示后重试'
          : this.data.loading && !taskReady
          ? '正在同步生产与仓储数据'
          : timingCount > 0
          ? `当前有 ${timingCount} 道工序正在计时作业`
          : boardReady && warehouseReady
          ? `今日合格 ${completedUnitsToday} 台 · 待办出入库 ${whTodoCount} 单`
          : '生产工单 · 仓储出入库 · 发货作业 · 实时看板',
      heroStats: {
        availableOrders: taskReady ? availableOrders : '--',
        activeOrders: taskReady ? activeOrders : '--',
        warehouseTodoCount: warehouseReady ? whTodoCount : '--',
        shipmentPendingCount: packingReady ? shipmentPendingCount : '--',
        todayHours: boardReady ? displayHours : '--'
      },
      moduleStats: {
        workOrder: {
          badge: !taskReady ? ((moduleStates.workOrder || {}).label || '待登录') : mineCount > 0 ? `${mineCount} 项待报工` : claimableCount > 0 ? `${claimableCount} 项可接` : '车间作业',
          mineCount: taskReady ? mineCount : '--',
          claimableCount: taskReady ? claimableCount : '--'
        },
        warehouse: {
          badge: !warehouseReady ? ((moduleStates.warehouse || {}).label || '待登录') : whTodoCount > 0 ? `${whTodoCount} 单待办` : '出入库',
          inboundToday: warehouseReady ? inboundToday : '--',
          outboundToday: warehouseReady ? outboundToday : '--'
        },
        shipment: {
          badge: !packingReady ? ((moduleStates.shipment || {}).label || '待登录')
            : shipmentPendingCount ? shipmentPendingCount + ' 项待办' : '发货作业',
        },
        stats: {
          badge: boardReady ? '实时看板' : ((moduleStates.stats || {}).label || '待登录'),
          completedUnitsToday: boardReady ? `${completedUnitsToday} 台` : '--',
          secondaryValue: boardReady ? `${pendingReceiptUnits} 台` : '--',
          secondaryLabel: '待入库'
        }
      },
      activeWorkList: activeWorkList.slice(0, 5),
      statsDetail: {
        completedUnitsToday: boardReady ? `${completedUnitsToday} 台` : '--',
        inProgressUnits: boardReady ? inProgressUnits : '--',
        pendingReceiptUnits: boardReady ? pendingReceiptUnits : '--',
        reworkUnits: boardReady ? reworkUnits : '--',
        availableOrders: taskReady ? availableOrders : '--',
        activeOrders: taskReady ? activeOrders : '--',
        todayHours: boardReady ? displayHours : '--',
        warehouseTodoCount: warehouseReady ? whTodoCount : '--',
        inboundToday: warehouseReady ? inboundToday : '--',
        outboundToday: warehouseReady ? outboundToday : '--',
        shipmentPendingCount: packingReady ? shipmentPendingCount : '--',
        recentReports,
        recentReceipts
      }
    });
  },

  ensureLogin() {
    const token = wx.getStorageSync('erp_token');
    const permissionSnapshot = sessionSnapshot();
    if (this.data.hasToken && token && token === this._sessionToken && permissionSnapshot === this._permissionSnapshot) {
      return true;
    }
    this.syncSessionAndLoad();
    if (token) return false;
    util.BadgePopup('production');
    return false;
  },

  ensureAccess(moduleKey) {
    return this.ensureLogin() && this.data.access[moduleKey] === true;
  },

  openLogin() {
    util.BadgePopup('production');
  },

  handleUserTap() {
    if (!this.data.hasToken) {
      util.BadgePopup('production');
    }
  },

  refreshAll() {
    if (!this.ensureLogin()) return;
    return this.syncSessionAndLoad();
  },

  openModule(e) {
    if (!this.ensureLogin()) return;
    const moduleKey = e.currentTarget.dataset.module;
    this.navigateByModuleKey(moduleKey, e.currentTarget.dataset.tab);
  },

  openModuleFromSheet(e) {
    if (!this.ensureLogin()) return;
    const moduleKey = e.currentTarget.dataset.module;
    this.setData({
      showStatsModal: false,
      serialScanResult: null
    });
    this.navigateByModuleKey(moduleKey, e.currentTarget.dataset.tab);
  },

  navigateByModuleKey(moduleKey, tab) {
    if (!this.ensureAccess(moduleKey)) return;
    if (moduleKey === 'cutting') {
      wx.navigateTo({ url: '/pages/production/cutting-run/index' });
      return;
    }
    if (moduleKey === 'workOrder') {
      wx.navigateTo({ url: `/pages/production/tasks/index?tab=${tab === 'available' ? 'available' : 'mine'}` });
      return;
    }
    if (moduleKey === 'warehouse') {
      wx.navigateTo({ url: '/pages/warehouse/workbench/index' });
      return;
    }
    if (moduleKey === 'shipment') {
      wx.navigateTo({ url: display.qualityOnly() ? display.stationUrl(display.qualityTab()) : '/pages/production/shipment-packing/index' });
      return;
    }
    if (moduleKey === 'stats') {
      this.setData({ showStatsModal: true });
    }
  },

  closeStatsModal() {
    this.setData({ showStatsModal: false });
  },

  openOrderProgress() {
    if (!wx.getStorageSync('erp_token')) return this.openLogin();
    const page = this.data.access.shipment && !this.data.access.workOrder ? 'shipment-packing' : 'tasks';
    wx.navigateTo({ url: '/pages/production/' + page + '/index?tab=progress' });
  },
  openStation(event) {
    if (!this.ensureAccess('shipment')) return;
    const row = this.data.shipmentStations.find(item => item.key === event.currentTarget.dataset.station);
    if (row) wx.navigateTo({ url: display.stationUrl(row) });
  },

  openWorkItem(e) {
    const item = e.currentTarget.dataset.item;
    if (!item || !this.ensureAccess(item.type === 'task' ? 'workOrder' : item.type)) return;

    if (item.type === 'task' && item.targetId) {
      nav.openTask(item.targetId, item.lane || 'normal');
      return;
    }
    if (item.type === 'warehouse') {
      if (item.rawTodo && item.rawTodo.id) {
        view.openDocument(item.rawTodo);
        return;
      }
      wx.navigateTo({
        url: '/pages/warehouse/workbench/index'
      });
      return;
    }
    if (item.type === 'shipment') {
      wx.navigateTo({ url: display.detailUrl(item.station, item.targetId, item.operationId) });
      return;
    }
  },

  scanCode() {
    if (!this.ensureAccess('scan')) return;
    const token = this._sessionToken;
    const permissionSnapshot = this._permissionSnapshot;
    wx.scanCode({
      onlyFromCamera: false,
      success: res => {
        if (this._unloaded || token !== this._sessionToken || permissionSnapshot !== this._permissionSnapshot || !this.ensureAccess('scan')) return;
        const raw = String((res && res.result) || '').trim();
        if (!raw) return;

        production
          .serialLookup({ serial_no: raw })
          .then(lookupRes => {
            if (this._unloaded || token !== this._sessionToken || permissionSnapshot !== this._permissionSnapshot) return;
            if (wx.getStorageSync('erp_token') !== token || sessionSnapshot() !== permissionSnapshot) {
              if (!this._unloaded) this.syncSessionAndLoad();
              return;
            }
            if (!this.data.access.scan) return;
            const detail = (lookupRes && lookupRes.data) || lookupRes || null;
            if (detail && detail.serial_no) {
              const wo = detail.work_order || {};
              this.setData({
                serialScanResult: {
                  serial_no: detail.serial_no,
                  status: detail.status,
                  status_label: detail.status_label,
                  current_operation_name: detail.current_operation_name || '',
                  current_task_id: detail.current_operation_id || null,
                  work_order_no: wo.work_order_no || '',
                  product_name: wo.product_name || wo.item_name || ''
                }
              });
              return;
            }
            this.openScannedTasks(raw);
          })
          .catch(error => {
            if (this._unloaded || token !== this._sessionToken || permissionSnapshot !== this._permissionSnapshot) return;
            if (wx.getStorageSync('erp_token') !== token || sessionSnapshot() !== permissionSnapshot) {
              this.syncSessionAndLoad();
              return;
            }
            if (error.statusCode === 403) {
              this.setData({ 'access.scan': false, serialScanResult: null });
              return;
            }
            if (error.statusCode !== 404) {
              wx.showToast({ title: view.errorText(error), icon: 'none' });
              return;
            }
            this.openScannedTasks(raw);
          });
      }
    });
  },

  closeScanModal() {
    this.setData({ serialScanResult: null });
  },

  openScannedTasks(keyword) {
    if (!this.ensureAccess('workOrder')) {
      wx.showToast({ title: '未找到对应设备', icon: 'none' });
      return;
    }
    wx.navigateTo({ url: `/pages/production/tasks/index?keyword=${encodeURIComponent(keyword)}` });
  },

  openScannedTask(e) {
    if (!this.ensureAccess('scan') || !this.ensureAccess('workOrder')) return;
    const id = e.currentTarget.dataset.id;
    this.setData({ serialScanResult: null });
    nav.openTask(id);
  },

  noop() {}
});
