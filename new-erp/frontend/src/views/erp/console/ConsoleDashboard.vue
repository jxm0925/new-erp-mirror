<template>
  <section v-loading="loading" class="console-page">
    <div class="console-hero">
      <div class="sun-badge"><i class="el-icon-sunny" /></div>
      <div class="hero-copy">
        <h1>{{ greeting }}，{{ currentUserName }}</h1>
        <p>今天是 {{ todayText }}&emsp;当前有 <b>{{ dashboard ? totalTodo : '—' }}</b> 项待办、<b>{{ dashboard ? warningRows.length : '—' }}</b> 类异常需要处理</p>
        <small v-if="dashboard" class="data-time">数据更新：{{ shortTime(dashboard.as_of) }} <button @click="load()">刷新</button></small>
      </div>
      <div class="hero-art"><i class="el-icon-document-checked" /></div>
      <div class="quick-actions">
        <el-button v-if="canOpen('/sales/orders')" size="small" icon="el-icon-notebook-2" @click="$router.push('/sales/orders')">销售订单</el-button>
        <el-button v-if="canOpen('/production/work-orders')" size="small" icon="el-icon-s-operation" @click="$router.push('/production/work-orders')">工单管理</el-button>
        <el-button v-if="$can('purchase.request.create')" size="small" icon="el-icon-document-add" @click="$router.push('/purchase/requests/create')">新建采购需求</el-button>
        <el-button v-if="$can(['purchase.receipt.create', 'purchase.receipt.confirm'])" size="small" icon="el-icon-truck" @click="$router.push('/purchase/receipts')">采购到货验收</el-button>
        <el-button v-if="$can('finance.payment.create') && $can('finance.view')" size="small" icon="el-icon-wallet" @click="$router.push('/finance/payments/create')">新增付款</el-button>
        <el-button v-if="$can(['finance.payable.view', 'finance.payable'])" size="small" icon="el-icon-tickets" @click="$router.push('/finance/payables')">应付管理</el-button>
        <el-button v-if="$can('inventory.adjustment.view')" size="small" icon="el-icon-sort" @click="$router.push('/inventory/adjustments')">库存调整</el-button>
        <el-button v-if="$can('bom.manage.create')" size="small" icon="el-icon-share" @click="$router.push('/bom/create')">新建BOM</el-button>
      </div>
    </div>

    <el-alert v-if="loadError" type="error" :closable="false" :title="loadError" show-icon>
      <span v-if="dashboard">当前显示上次加载成功的数据。</span>
      <el-button type="text" @click="showAllTodos">清空筛选并重试</el-button>
    </el-alert>
    <template v-if="dashboard">
    <div class="todo-cards">
      <button v-for="card in visibleTaskCards" :key="card.key" type="button" class="todo-card" @click="selectTodoType(card.key)">
        <i :class="[card.icon, card.tone]" />
        <span class="card-content"><span>{{ card.name }}</span><strong>{{ card.count }}</strong><small>当前实时待办</small></span>
        <em>查看 <i class="el-icon-arrow-right" /></em>
      </button>
    </div>

    <div class="console-grid">
      <section class="console-panel todo-panel">
        <div class="panel-head">
          <h2>{{ todoTitle }}</h2>
          <el-tabs :value="todoTab" @tab-click="changeTodoTab($event.name)">
            <el-tab-pane label="全部" name="todo" />
            <el-tab-pane label="优先处理" name="soon" />
          </el-tabs>
        </div>
        <el-table v-if="visibleTodos.length" :data="visibleTodos" size="mini" class="console-table erp-scroll-columns" height="230">
          <el-table-column label="优先级" width="76"><template slot-scope="{ row }"><el-tag size="mini" :type="priorityType(row.priority)">{{ row.priority }}</el-tag></template></el-table-column>
          <el-table-column prop="type" label="业务类型" width="90" />
          <el-table-column label="单据编号" min-width="138"><template slot-scope="{ row }"><router-link :to="row.to" class="todo-number">{{ row.no }}</router-link></template></el-table-column>
          <el-table-column prop="summary" label="业务摘要" min-width="180" show-overflow-tooltip />
          <el-table-column prop="owner" label="经办人" width="76" />
          <el-table-column label="状态时间" width="126"><template slot-scope="{ row }">{{ shortTime(row.time) }}</template></el-table-column>
          <el-table-column label="等待时长" width="78"><template slot-scope="{ row }">{{ waitText(row.time) }}</template></el-table-column>
          <el-table-column label="当前状态" width="82"><template slot-scope="{ row }"><el-tag size="mini" type="warning">{{ row.statusText }}</el-tag></template></el-table-column>
          <el-table-column label="操作" width="86" fixed="right"><template slot-scope="{ row }"><el-button type="text" size="mini" @click="$router.push(row.to)">{{ row.action }}</el-button></template></el-table-column>
        </el-table>
        <div v-else class="console-empty"><i class="el-icon-finished" /><strong>{{ hasTodoAccess ? '当前范围没有需要处理的事项' : '无待办查看权限' }}</strong><span>可通过右上角快捷入口创建新业务，或进入业务模块查看历史记录。</span></div>
        <el-pagination class="todo-pagination" background small layout="total, prev, pager, next" :pager-count="5" :current-page="todoPage" :page-size="10" :total="dashboard.todos.total" @current-change="changeTodoPage" />
        <button class="panel-link" @click="showAllTodos">查看全部待办 <i class="el-icon-arrow-right" /></button>
      </section>

      <section class="console-panel warning-panel">
        <div class="panel-head warning-head">
          <h2>异常与预警</h2>
          <nav>
            <button v-for="tab in warningTabs" :key="tab" :class="{ active: warningTab === tab }" @click="warningTab = tab">{{ tab }}</button>
          </nav>
        </div>
        <div v-if="filteredWarnings.length" class="warning-list">
          <article v-for="item in filteredWarnings" :key="item.id" @click="$router.push(item.to)">
            <el-tag size="mini" :type="warningType(item.level)">{{ item.level }}</el-tag>
            <div><b>{{ item.title }}</b><span>{{ item.object }}</span></div>
            <p>{{ item.desc }}</p>
            <time>{{ item.time ? shortTime(item.time) : '当前' }}</time>
            <a>{{ item.action }}</a>
          </article>
        </div>
        <div v-else class="console-empty small"><i class="el-icon-circle-check" /><strong>{{ dashboard.warning_available ? '当前没有可查看的异常与预警' : '无异常查看权限' }}</strong></div>
      </section>
    </div>

    <div class="module-overview">
      <article v-for="module in modules" :key="module.title" class="module-card">
        <h3><i :class="module.icon" />{{ module.title }}</h3>
        <dl>
          <template v-for="metric in module.metrics">
            <dt :key="metric.label + '-dt'">{{ metric.label }}</dt><dd :key="metric.label + '-dd'">{{ metric.value === null || metric.value === undefined ? '无权限' : metric.value }}</dd>
          </template>
        </dl>
        <div class="module-links"><button v-for="link in module.links" :key="link.text" @click="$router.push(link.to)">{{ link.text }}</button></div>
      </article>
    </div>


    <div class="bottom-grid">
      <section v-for="chart in trendPanels" :key="chart.to" class="console-panel chart-panel">
        <div class="panel-head">
          <h2>{{ chart.title }}</h2>
          <span class="trend-total">合计 {{ chart.total }} 笔</span>
        </div>
        <finance-chart :option="chart.option" :height="216" :label="chart.title" :empty="!chart.total" empty-text="暂无可展示趋势数据" />
        <button v-if="canOpen(chart.to)" class="panel-link" @click="$router.push(chart.to)">{{ chart.link }} <i class="el-icon-arrow-right" /></button>
      </section>
      <section class="console-panel ops-panel">
        <div class="panel-head"><h2>最近业务更新</h2></div>
        <div v-if="recentOps.length" class="ops-scroll">
          <table class="ops-table" aria-label="最近业务更新">
            <thead><tr><th>操作时间</th><th>操作人</th><th>业务模块</th><th>业务对象</th><th>更新内容</th></tr></thead>
            <tbody>
              <tr v-for="(row, index) in recentOps" :key="index">
                <td class="ops-identifier">{{ shortTime(row.time) }}</td>
                <td>{{ row.operator || '系统' }}</td>
                <td>{{ row.module }}</td>
                <td class="ops-identifier">{{ row.object }}</td>
                <td class="ops-content">{{ row.content || '—' }}</td>
              </tr>
            </tbody>
          </table>
        </div>
        <div v-else class="console-empty chart-empty"><span>暂无最近操作记录</span></div>
      </section>
    </div>
    </template>
  </section>
</template>

<script>
import { canAccessRoute, sessionAccess } from '../../../utils/routeAccess'
import { getConsoleDashboard } from '@/api/erp/console'
import { consoleTime, consoleWait, consoleAmounts, consoleQuantities } from '@/utils/consoleDashboard'
import FinanceChart from '@/components/finance/FinanceChart.vue'
import { use } from 'echarts/core'
import { LabelLayout } from 'echarts/features'

use([LabelLayout])

function trendOption(rows, name, color) {
  const axisLine = { show: true, lineStyle: { color: '#94a3b8' } }
  return {
    animation: false,
    aria: { enabled: true },
    grid: { left: 14, right: 26, top: 36, bottom: 16, containLabel: true },
    tooltip: { trigger: 'axis', confine: true, axisPointer: { type: 'shadow' }, valueFormatter: value => `${value} 笔` },
    xAxis: {
      type: 'category', data: rows.map(row => row.date), axisLine,
      axisTick: { alignWithLabel: true },
      axisLabel: { color: '#475569', showMinLabel: true, showMaxLabel: true, hideOverlap: true, formatter: date => date.slice(5).replace('-', '/') }
    },
    yAxis: {
      type: 'value', name: '笔', min: 0, minInterval: 1, splitNumber: 4, axisLine,
      axisLabel: { color: '#475569' }, splitLine: { lineStyle: { color: '#e2e8f0', type: 'dashed' } }
    },
    series: [{
      name, type: 'bar', barMaxWidth: 22, itemStyle: { color, borderRadius: [3, 3, 0, 0] },
      data: rows.map(row => row.count),
      label: { show: true, position: 'top', color: '#334155', fontSize: 11, formatter: point => point.value ? String(point.value) : '' },
      labelLayout: { hideOverlap: true }
    }]
  }
}

export default {
  name: 'ConsoleDashboard',
  components: { FinanceChart },
  data: () => ({ loading: false, loadError: '', dashboard: null, appliedFilters: null, todoTab: 'todo', todoType: '', todoPage: 1, warningTab: '全部', loadVersion: 0, resumeOnActivation: false }),
  computed: {
    todayText() { return new Intl.DateTimeFormat('zh-CN', { timeZone: this.timezone, year: 'numeric', month: 'long', day: 'numeric', weekday: 'long' }).format(new Date()) },
    timezone() { return this.dashboard?.timezone || 'Asia/Shanghai' },
    currentUserName() { try { const u = JSON.parse(localStorage.getItem('erp_user') || '{}'); return u.nickname || u.username || '用户' } catch { return '用户' } },
    greeting() { const h = Number(new Intl.DateTimeFormat('en-GB', { hour: 'numeric', hourCycle: 'h23', timeZone: this.timezone }).format(new Date())); return h < 6 ? '夜深了' : h < 12 ? '早上好' : h < 18 ? '下午好' : '晚上好' },
    taskCards() {
      return [
        ['requests', '待确认采购需求', 'el-icon-document', 'brand'], ['plans', '待审核采购计划', 'el-icon-tickets', 'orange'],
        ['orders', '待审核采购订单', 'el-icon-notebook-2', 'green'], ['receipts', '待过账采购到货', 'el-icon-truck', 'purple'],
        ['adjustments', '待处理库存调整', 'el-icon-sort', 'brand'], ['boms', '待审核/待启用BOM', 'el-icon-share', 'orange'],
        ['approvals', '其他待我审核', 'el-icon-s-check', 'green'], ['cash', '待确认资金单', 'el-icon-wallet', 'purple']
      ].map(([key, name, icon, tone]) => ({ key, name, icon, tone, count: this.dashboard?.counts[key] ?? null }))
    },
    visibleTaskCards() { return this.taskCards.filter(card => card.count !== null) },
    totalTodo() { return this.dashboard?.total_todo ?? 0 },
    todoTitle() { return this.taskCards.find(c => c.key === this.todoType)?.name || '业务待办' },
    hasTodoAccess() { return this.taskCards.some(c => c.count !== null) },
    visibleTodos() { return this.dashboard?.todos?.data || [] },
    warningRows() { return this.dashboard?.warnings || [] },
    // 预警分类按实际有数据的模块生成，不再固定显示无权限或无数据的分类。
    warningTabs() { return ['全部', ...new Set(this.warningRows.map(row => row.module).filter(Boolean))] },
    filteredWarnings() { return this.warningTab === '全部' ? this.warningRows : this.warningRows.filter(r => r.module === this.warningTab) },
    recentOps() { return this.dashboard?.recent || [] },
    trendPanels() {
      const trends = this.dashboard?.trends || {}
      return [
        { rows: trends.purchase, title: '最近30天已审核采购单', name: '已审核采购单', color: '#008b4b', to: '/purchase/orders', link: '查看采购订单' },
        { rows: trends.inventory, title: '最近30天库存事务趋势', name: '库存事务', color: '#7c5ce6', to: '/inventory/transactions', link: '查看库存流水明细' }
      ].filter(chart => Array.isArray(chart.rows)).map(chart => ({
        ...chart,
        total: chart.rows.reduce((sum, row) => sum + row.count, 0),
        option: trendOption(chart.rows, chart.name, chart.color)
      }))
    },
    modules() {
      const d = this.dashboard || {}, m = d.master || {}, p = d.purchase || {}, i = d.inventory || {}, b = d.bom || {}, f = d.finance || {}
      const sales = d.sales || {}, production = d.production || {}
      const metric = (label, value) => ({ label, value })
      const link = (text, to) => ({ text, to })
      return [
        { title: '主数据中心', icon: 'el-icon-menu', metrics: [metric('商品总数', m.products), metric('SKU总数', m.skus), metric('物料总数', m.items), metric('SKU-物料关联率', m.relation_rate), metric('停用物料', m.disabled_items), metric('未关联物料的SKU', m.missing_skus)], links: [link('商品管理', '/master/products'), link('SKU管理', '/master/skus'), link('物料管理', '/master/items'), link('SKU-物料关系', '/master/sku-item-relations')] },
        {
          title: '销售管理', icon: 'el-icon-notebook-2',
          metrics: [
            metric('销售订单总数', sales.total), metric('草稿', sales.draft), metric('已确认', sales.confirmed),
            metric('已完成', sales.closed), metric('已取消', sales.cancelled)
          ],
          links: [link('销售订单', '/sales/orders'), link('销售发货单', '/sales/shipments'), link('销售工作台', '/sales/workbench'), link('商机中心', '/sales/opportunities')]
        },
        {
          title: '生产管理', icon: 'el-icon-s-operation',
          metrics: [
            metric('工单总数', production.total), metric('计划', production.planned), metric('已下达', production.released),
            metric('生产中', production.in_progress), metric('暂停', production.paused), metric('已完工', production.completed), metric('已关闭', production.closed)
          ],
          links: [link('工单管理', '/production/work-orders'), link('生产作业看板', '/production/board'), link('订单生产确认', '/production/order-confirmations'), link('序列号查询', '/production/serials')]
        },
        { title: '采购管理', icon: 'el-icon-shopping-cart-2', metrics: [metric('本月采购需求', p.requests_month), metric('本月采购订单', p.orders_month), metric('待到货', p.awaiting_delivery), metric('待过账', p.receipts_to_post), metric('本月已审核金额', consoleAmounts(p.approved_amounts_month)), metric('不合格到货待处理', p.defects)], links: [link('采购需求', '/purchase/requests'), link('采购计划', '/purchase/plans'), link('采购订单', '/purchase/orders'), link('到货验收', '/purchase/receipts'), link('不合格品处理', '/purchase/defects')] },
        { title: '库存管理', icon: 'el-icon-house', metrics: [metric('有库存物料', i.stock_items), metric('库存数量（按单位）', consoleQuantities(i.quantity_by_unit)), metric('今日入库事务', i.today_in), metric('今日库存流水', i.today_transactions), metric('待处理库存调整', i.adjustments), metric('库存预警', i.alerts)], links: [link('库存余额', '/inventory/balances'), link('库存流水', '/inventory/transactions'), link('到货过账', '/inventory/posting'), link('库存调整', '/inventory/adjustments'), link('仓库库位', '/master/warehouse-locations')] },
        { title: 'BOM管理', icon: 'el-icon-share', metrics: [metric('BOM总数', b.total), metric('已启用且有效', b.active), metric('待审核', b.pending), metric('有效默认BOM', b.defaults), metric('7天内到期', b.expiring), metric('缺少默认BOM的SKU', b.missing_defaults)], links: [link('BOM列表', '/bom/boms'), link('新建BOM', '/bom/create'), link('BOM展开', '/bom/expand')] },
        { title: '财务管理', icon: 'el-icon-coin', metrics: [metric('应付未付款', f.unpaid_payable ? consoleAmounts(f.unpaid_payable) : null), metric('应付未收票', f.unreceived_invoice ? consoleAmounts(f.unreceived_invoice) : null), metric('本月已付款', f.payments_month ? consoleAmounts(f.payments_month) : null), metric('本月已收款', f.receipts_month ? consoleAmounts(f.receipts_month) : null), metric('待确认资金单', f.draft_cash_documents)], links: [link('应付管理', '/finance/payables'), link('付款管理', '/finance/payments'), link('收款管理', '/finance/receipts'), link('发票管理', '/finance/invoices'), link('资金账户', '/finance/accounts')] }
      ].map(module => ({
        ...module,
        metrics: module.metrics.filter(item => item.value !== null && item.value !== undefined),
        // 快捷链接按目标页面的路由权限过滤，避免点进去才提示无权访问。
        links: module.links.filter(item => this.canOpen(item.to))
      }))
        .filter(module => module.metrics.length > 0)
    }
  },
  created() { this.load() },
  mounted() { window.addEventListener('focus', this.refresh) },
  activated() {
    // 仅从后台恢复时补绑焦点事件。首次挂载已经由 created 发起查询。
    if (!this.resumeOnActivation) return
    this.resumeOnActivation = false
    window.addEventListener('focus', this.refresh)
    this.refresh()
  },
  deactivated() {
    this.resumeOnActivation = true
    window.removeEventListener('focus', this.refresh)
  },
  beforeDestroy() { this.loadVersion++; window.removeEventListener('focus', this.refresh) },
  methods: {
    canOpen(path) {
      return canAccessRoute(this.$router.resolve(path).route, sessionAccess())
    },
    refresh() { if (!this.loading) this.load() },
    async load() {
      const version = ++this.loadVersion
      this.loading = true
      this.loadError = ''
      try {
        const res = await getConsoleDashboard({ page: this.todoPage, per_page: 10, type: this.todoType || undefined, priority: this.todoTab === 'soon' ? 'high' : undefined })
        if (version !== this.loadVersion) return
        const dashboard = res.data.data
        if (!Array.isArray(dashboard?.todos?.data) || !dashboard.counts || !dashboard.trends) {
          throw new Error('控制台数据不完整')
        }
        if (this.todoPage > 1 && !dashboard.todos.data.length) { this.todoPage = 1; return this.load() }
        this.dashboard = dashboard
        if (!this.warningTabs.includes(this.warningTab)) this.warningTab = '全部'
        this.appliedFilters = { todoType: this.todoType, todoTab: this.todoTab, todoPage: this.todoPage }
      } catch (error) {
        if (version !== this.loadVersion) return
        // 保留上一份结果时也恢复其分类和页码，避免把旧待办误标成新筛选结果。
        if (this.appliedFilters) Object.assign(this, this.appliedFilters)
        this.loadError = error.userMessage || error.response?.data?.message || '控制台数据加载失败，请重新加载。'
      } finally { if (version === this.loadVersion) this.loading = false }
    },
    // Element 的 input 也会响应程序切换和失败回滚，只有用户操作才发起待办查询。
    applyTodoFilters(type, tab = 'todo', page = 1) {
      this.todoType = type
      this.todoTab = tab
      this.todoPage = page
      this.load()
    },
    selectTodoType(type) {
      if (this.dashboard?.counts[type] === null) return
      this.applyTodoFilters(type)
      this.$nextTick(() => this.$el.querySelector('.todo-panel')?.scrollIntoView({ block: 'start' }))
    },
    showAllTodos() { this.applyTodoFilters('') },
    changeTodoTab(tab) {
      if (this.todoTab !== tab) this.applyTodoFilters(this.todoType, tab)
    },
    changeTodoPage(page) {
      if (this.todoPage !== page) this.applyTodoFilters(this.todoType, this.todoTab, page)
    },
    shortTime(v) { return consoleTime(v, this.timezone) },
    waitText(v) { return consoleWait(v) },
    priorityType(v) { return ({ 紧急: 'danger', 高: 'danger', 中: 'warning', 低: 'info' })[v] || 'info' },
    warningType(v) { return ({ 严重: 'danger', 警告: 'warning' })[v] || 'info' }
  }
}
</script>

<style scoped>
.console-page { min-height: calc(100vh - 52px); padding: 14px 16px 22px; background: #f7f8f9; color: #25313b; }
.console-hero { min-height: 112px; display: grid; grid-template-columns: 76px minmax(0,1fr) 180px minmax(280px,420px); gap: 16px; align-items: center; padding: 16px; border: 1px solid #e2e6ea; border-radius: 5px; background: linear-gradient(105deg,#fff 0%,#f7fbf8 58%,#eef8f2 100%); }
.sun-badge { width: 58px; height: 58px; display: grid; place-items: center; border-radius: 50%; background: #fff7e8; color: #f59e0b; font-size: 34px; box-shadow: 0 8px 20px rgba(16,24,40,.06); }
.hero-copy h1 { margin: 0 0 6px; font-size: 22px; font-weight: 700; }
.hero-copy p { margin: 0; color: #59636d; font-size: 13px; }
.hero-copy b { color: #e3342f; font-size: 18px; }
.hero-art { justify-self: center; color: #9bd7b6; font-size: 70px; opacity: .78; }
.quick-actions { display: grid; grid-template-columns: repeat(2,1fr); gap: 10px; }
.quick-actions .el-button { height: 38px; margin: 0; background: #fff; }
.todo-cards {
  display: grid;
  grid-template-columns: repeat(4, minmax(0, 1fr));
  gap: 10px;
  margin: 10px 0;
}
.todo-card {
  display: grid;
  grid-template-columns: 34px minmax(0, 1fr) auto;
  gap: 10px;
  align-items: center;
  min-width: 0;
  min-height: 82px;
  padding: 12px;
  border: 1px solid #e2e6ea;
  border-radius: 5px;
  background: #fff;
  color: inherit;
  text-align: left;
  overflow-wrap: anywhere;
  cursor: pointer;
  transition: transform .15s ease, box-shadow .15s ease;
}
.todo-card:hover { transform: translateY(-1px); box-shadow: 0 8px 22px rgba(17,24,39,.06); }
.todo-card>i { width: 34px; height: 34px; display: grid; place-items: center; border-radius: 7px; color: #fff; font-size: 18px; }
.todo-card .brand { background: #008b4b; }
.todo-card .orange { background: #f59e30; }
.todo-card .green { background: #20b69a; }
.todo-card .purple { background: #7c5ce6; }
.card-content span,
.todo-card small {
  display: block;
  color: #64717d;
}
.todo-card strong {
  display: block;
  font-size: 22px;
  line-height: 1.15;
}
.todo-card em {
  color: #008b4b;
  font-style: normal;
  font-size: 12px;
  white-space: nowrap;
}
.console-grid { display: grid; grid-template-columns: minmax(0,1.35fr) minmax(0,.95fr); gap: 10px; }
.console-panel,.module-card { border: 1px solid #e2e6ea; border-radius: 5px; background: #fff; }
.panel-head { height: 48px; display: flex; align-items: center; justify-content: space-between; padding: 0 14px; border-bottom: 1px solid #edf0f2; }
.panel-head h2 { margin: 0; font-size: 14px; }
.panel-head .el-tabs {
  flex: 1;
  min-width: 0;
  margin-left: 20px;
}
.panel-head ::v-deep .el-tabs__header { margin: 0; }
.panel-head ::v-deep .el-tabs__nav-wrap::after { display: none; }
.panel-head ::v-deep .el-tabs__item.is-active,
.console-page ::v-deep .el-button--text,
.console-table .todo-number,
.warning-list a {
  color: #008b4b;
}
.console-page ::v-deep .el-loading-spinner .path {
  stroke: #008b4b;
}
.panel-head ::v-deep .el-tabs__item:focus.is-active.is-focus:not(:active) {
  box-shadow: inset 0 0 0 2px #008b4b;
}
.console-page button:focus-visible,
.console-table .todo-number:focus-visible {
  outline: 2px solid #008b4b;
  outline-offset: -2px;
}
.panel-head ::v-deep .el-tabs__active-bar,
.todo-pagination.is-background ::v-deep .el-pager li:not(.disabled).active {
  background: #008b4b;
}
.quick-actions .el-button:hover,
.quick-actions .el-button:focus {
  color: #00763f;
  border-color: #bbf7d0;
  background: #f0fdf4;
}
.console-table {
  width: calc(100% - 24px);
  margin: 0 12px;
}
.console-table .todo-number {
  text-decoration: none;
  overflow-wrap: anywhere;
}
.panel-link {
  width: 100%;
  height: 34px;
  border: 0;
  border-top: 1px solid #edf0f2;
  background: #fff;
  color: #008b4b;
  cursor: pointer;
}
.warning-head {
  height: auto;
  min-height: 48px;
  flex-wrap: wrap;
  gap: 8px;
}
.warning-head nav {
  display: flex;
  flex-wrap: wrap;
  gap: 8px 18px;
}
.warning-head button,.seg button { border: 0; background: transparent; color: #5f6b76; cursor: pointer; }
.warning-head button.active,.seg button.active {
  color: #008b4b;
  font-weight: 700;
}
.warning-list { padding: 8px 12px 0; max-height: 230px; overflow: auto; }
.warning-list article { display: grid; grid-template-columns: 46px 1.05fr 1.2fr 112px 58px; gap: 10px; align-items: center; min-height: 42px; border-bottom: 1px solid #edf0f2; cursor: pointer; }
.warning-list b,
.warning-list span {
  display: block;
}
.warning-list span:not(.el-tag),
.warning-list p,
.warning-list time {
  color: #64717d;
  margin: 0;
}
.module-overview,
.bottom-grid {
  display: flex;
  flex-wrap: wrap;
  min-width: 0;
  gap: 10px;
  margin-top: 10px;
}
.module-card {
  flex: 1 1 calc((100% - 30px) / 4);
  display: flex;
  flex-direction: column;
  padding: 12px;
}
.module-card h3 { display: flex; align-items: center; gap: 8px; margin: 0 0 12px; font-size: 14px; }
.module-card h3 i { color: #10a464; }
.module-card dl {
  display: grid;
  grid-template-columns: minmax(0, 1.1fr) minmax(0, 1fr);
  gap: 8px 10px;
  margin: 0 0 12px;
}
.module-card dt {
  min-width: 0;
  overflow-wrap: anywhere;
  color: #64717d;
}
.module-card dd {
  margin: 0;
  text-align: right;
  font-weight: 700;
}
.module-links {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
  margin-top: auto;
}
.module-links button { height: 24px; padding: 0 8px; border: 1px solid #dce2e8; border-radius: 3px; background: #f9fafb; color: #35404b; cursor: pointer; font-size: 11px; }
.chart-panel {
  flex: 1 1 calc((100% - 10px) / 2);
}
.chart-panel .panel-head {
  flex-wrap: wrap;
  min-height: 48px;
  height: auto;
  gap: 4px 10px;
}
.trend-total {
  color: #475569;
  font-size: 12px;
}
.ops-panel {
  flex: 1 1 100%;
}
.ops-scroll {
  max-height: 300px;
  overflow: auto;
}
.ops-table {
  width: 100%;
  border-spacing: 0;
  font-size: 13px;
  line-height: 1.6;
  text-align: left;
}
.ops-table th,
.ops-table td {
  padding: 8px 12px;
  border-bottom: 1px solid #edf0f2;
  overflow-wrap: anywhere;
}
.ops-table th {
  position: sticky;
  top: 0;
  background: #f8fafc;
  color: #475569;
  white-space: nowrap;
}
.ops-identifier {
  white-space: nowrap;
  font-variant-numeric: tabular-nums;
}
.ops-content {
  min-width: 12em;
  width: 48%;
  white-space: pre-wrap;
}
.ops-table tr:hover td {
  background: #f8fafc;
}
.console-empty { min-height: 210px; display: grid; place-content: center; justify-items: center; color: #8a95a0; text-align: center; }
.console-empty i { font-size: 30px; color: #19a463; }.console-empty strong { margin-top: 8px; color: #46515c; }.console-empty span { margin-top: 4px; }
.console-empty.small { min-height: 210px; }.chart-empty { min-height: 176px; }
@media (max-width: 1440px) {
  .console-page { padding: 12px; }
  .console-hero { grid-template-columns: 64px minmax(0, 1fr) 300px; }
  .hero-art { display: none; }
  .console-grid { grid-template-columns: minmax(0, 1fr); }
}
.console-page,.console-page * { box-sizing: border-box; }
@media (max-width: 1280px) {
  .module-card {
    flex-basis: calc((100% - 20px) / 3);
  }
}
@media (max-width: 1180px) {
  .todo-cards {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
  .module-card {
    flex-basis: calc((100% - 10px) / 2);
  }
  .chart-panel {
    flex-basis: 100%;
  }
  .ops-table th,
  .ops-table td {
    padding: 8px;
  }
}
.console-hero>*,.console-grid>*,.module-card,.module-card dd,.todo-card>* { min-width: 0; }
.module-card dd { overflow-wrap: anywhere; }
.data-time { display: block; margin-top: 6px; color: #64717d; }
.data-time button { border: 0; background: transparent; color: #008b4b; cursor: pointer; }
.panel-head ::v-deep .el-tabs__item:hover,
.console-page ::v-deep .el-button--text:enabled:hover,
.console-page ::v-deep .el-button--text:enabled:focus,
.console-table .todo-number:hover,
.todo-card:hover em,
.todo-card:focus-visible em,
.warning-list article:hover a,
.panel-link:hover,
.data-time button:hover,
.warning-head button:hover,
.module-links button:hover {
  color: #00763f;
}
.todo-pagination.is-background ::v-deep .el-pager li:not(.disabled):not(.active):hover,
.todo-pagination.is-background ::v-deep button:not(:disabled):hover {
  color: #00763f !important;
}
.todo-pagination { padding: 8px 12px; overflow: auto; }
.console-panel { min-width: 0; overflow: hidden; }
@media (max-width: 780px) {
  .console-page { padding: 8px; }
  .console-hero { grid-template-columns: 48px minmax(0, 1fr); }
  .quick-actions {
    grid-column: 1 / -1;
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
  .quick-actions .el-button {
    width: 100%;
    min-width: 0;
    padding: 0 4px;
    font-size: 11px;
    white-space: normal;
  }
  .sun-badge { width: 42px; height: 42px; font-size: 26px; }
  .hero-copy h1 { font-size: 18px; }
  .todo-card {
    grid-template-columns: 28px minmax(0, 1fr);
    padding: 8px;
    gap: 6px;
  }
  .todo-card em { grid-column: 2; }
  .todo-card > i { width: 26px; height: 26px; font-size: 14px; }
  .module-card { flex-basis: 100%; }
  .panel-head { padding: 0 8px; }
  .panel-head .el-tabs { margin-left: 8px; }
  .warning-head { padding: 8px; }
  .warning-head nav { gap: 10px; }
  .warning-list article { grid-template-columns: 46px minmax(0, 1fr); gap: 6px; }
  .warning-list article p,
  .warning-list article time,
  .warning-list article a { grid-column: 2; }
  .console-empty { padding: 12px; }
}
</style>
