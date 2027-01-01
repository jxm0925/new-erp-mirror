<template>
  <section v-if="searchKeyword" class="invoice-list-page">
    <header class="page-head">
      <div class="head-left search-heading">
        <div class="title-row"><h1>发票搜索</h1></div>
        <p class="subtitle">进项与销项发票 · {{ searchKeyword }}</p>
      </div>
      <el-button v-if="canInvoice || canRequest" size="small" @click="$router.push('/finance/invoices')">发票管理</el-button>
    </header>
    <section class="board-card invoice-results">
      <el-table v-loading="loading" :data="rows" :empty-text="searchFailed ? '发票搜索失败，请重试' : '未找到匹配发票'" size="small">
        <el-table-column prop="code" label="发票号 / 单据号" min-width="180" />
        <el-table-column prop="title" label="往来单位" min-width="180" />
        <el-table-column prop="subtitle" label="类型" width="110" />
        <el-table-column prop="status_label" label="状态" width="100" />
        <el-table-column v-if="canInvoice" label="操作" width="80">
          <template slot-scope="{ row }"><el-button type="text" @click="view(row)">详情</el-button></template>
        </el-table-column>
      </el-table>
      <footer class="search-pages">
        <el-button v-if="searchFailed" size="small" :loading="loading" @click="loadSearch(page)">重试</el-button>
        <el-button size="small" :disabled="loading || page <= 1" @click="loadSearch(page - 1)">上一页</el-button>
        <span>第 {{ page }} 页</span>
        <el-button size="small" :disabled="loading || !hasMore" @click="loadSearch(page + 1)">下一页</el-button>
      </footer>
    </section>
  </section>
  <section v-else class="invoice-list-page">
    <!-- 顶部标准页头卡片 -->
    <header class="page-head">
      <div class="head-left">
        <div class="title-row">
          <h1>发票管理</h1>
          <el-tag size="mini" type="success" effect="plain">财务中心</el-tag>
        </div>
        <p class="subtitle">统一管理供应商开具的进项发票、向客户开具的销项发票及销售端发起的开票申请</p>
      </div>
      <div class="heading-actions">
        <template v-if="tab === 'purchase'">
          <el-button
            v-if="$can('finance.invoice.create')"
            size="small"
            type="success"
            icon="el-icon-plus"
            class="green-button"
            @click="$router.push('/finance/invoices/create')"
          >
            登记进项发票
          </el-button>
          <el-button size="small" icon="el-icon-connection" @click="toUnmatched">待匹配发票</el-button>
          <el-button size="small" icon="el-icon-download" @click="exportCurrent">导出当前页</el-button>
        </template>
        <template v-else-if="tab === 'sales'">
          <el-button
            v-if="$can('finance.invoice_request.view')"
            size="small"
            type="success"
            plain
            icon="el-icon-tickets"
            @click="switchTab('requests')"
          >
            处理开票申请
            <span v-if="pendingRequests" class="btn-count-pill">{{ pendingRequests }}</span>
          </el-button>
          <el-button size="small" icon="el-icon-download" @click="exportCurrent">导出当前页</el-button>
        </template>
      </div>
    </header>

    <!-- 业务提示条 -->
    <div class="erp-page-tip">
      <i class="el-icon-info" />
      <span>
        <strong>业务说明：</strong>进项发票由供应商开具，登记后需与采购结算单完成匹配确认；销项发票由销售订单发起<strong>开票申请</strong>，财务登记发票号后自动生成。
      </span>
    </div>

    <!-- 主内容区卡片 -->
    <section class="board-card">
      <el-tabs :value="tab" class="invoice-tabs" @tab-click="t => switchTab(t.name)">
        <el-tab-pane v-if="canInvoice" name="purchase">
          <span slot="label">
            <i class="el-icon-download" /> 进项发票
            <small>供应商开具</small>
          </span>
        </el-tab-pane>
        <el-tab-pane v-if="canInvoice" name="sales">
          <span slot="label">
            <i class="el-icon-upload2" /> 销项发票
            <small>开具给客户</small>
          </span>
        </el-tab-pane>
        <el-tab-pane v-if="canRequest" name="requests">
          <span slot="label">
            <i class="el-icon-tickets" /> 开票申请
            <el-badge v-if="pendingRequests" class="tab-badge" :value="pendingRequests" />
          </span>
        </el-tab-pane>
      </el-tabs>

      <!-- Tab 3: 开票申请内嵌视图 -->
      <finance-invoice-request-list
        ref="requests"
        v-if="tab === 'requests'"
        embedded
        @summary="s => (pendingRequests = Number(s.pending_count || 0))"
      />

      <!-- Tab 1 & 2: 进项发票 / 销项发票 -->
      <template v-else>
        <!-- 核心指标统计条 -->
        <section v-if="isSales" class="metrics-strip metrics-3">
          <div class="metric-card">
            <div class="metric-icon icon-slate"><i class="el-icon-document-checked" /></div>
            <div class="metric-body">
              <span class="metric-label">销项发票总额</span>
              <div v-for="group in summaryByCurrency" :key="group.currency" class="metric-val"><b>{{ money(group.invoice_total_amount) }}</b><em>{{ group.currency }}</em></div>
            </div>
          </div>
          <div class="metric-card">
            <div class="metric-icon icon-green"><i class="el-icon-circle-check" /></div>
            <div class="metric-body">
              <span class="metric-label">已确认销项金额</span>
              <div v-for="group in summaryByCurrency" :key="group.currency" class="metric-val"><b class="green">{{ money(group.confirmed_amount) }}</b><em>{{ group.currency }}</em></div>
            </div>
          </div>
          <div class="metric-card clickable" @click="canRequest && switchTab('requests')">
            <div class="metric-icon icon-orange"><i class="el-icon-bell" /></div>
            <div class="metric-body">
              <span class="metric-label">待处理开票申请 <i v-if="canRequest" class="el-icon-right" /></span>
              <div class="metric-val"><b class="orange">{{ pendingRequests }}</b><em>张</em></div>
            </div>
          </div>
        </section>

        <section v-else class="metrics-strip metrics-4">
          <div class="metric-card">
            <div class="metric-icon icon-slate"><i class="el-icon-tickets" /></div>
            <div class="metric-body">
              <span class="metric-label">进项发票总额</span>
              <div v-for="group in summaryByCurrency" :key="group.currency" class="metric-val"><b>{{ money(group.invoice_total_amount) }}</b><em>{{ group.currency }}</em></div>
            </div>
          </div>
          <div class="metric-card">
            <div class="metric-icon icon-green"><i class="el-icon-circle-check" /></div>
            <div class="metric-body">
              <span class="metric-label">已确认金额</span>
              <div v-for="group in summaryByCurrency" :key="group.currency" class="metric-val"><b class="green">{{ money(group.confirmed_amount) }}</b><em>{{ group.currency }}</em></div>
            </div>
          </div>
          <div class="metric-card clickable" @click="toUnmatched">
            <div class="metric-icon icon-orange"><i class="el-icon-connection" /></div>
            <div class="metric-body">
              <span class="metric-label">待匹配金额 <i class="el-icon-right" /></span>
              <div v-for="group in summaryByCurrency" :key="group.currency" class="metric-val"><b class="orange">{{ money(group.unmatched_amount) }}</b><em>{{ group.currency }}</em></div>
            </div>
          </div>
          <div class="metric-card">
            <div class="metric-icon icon-red"><i class="el-icon-refresh-left" /></div>
            <div class="metric-body">
              <span class="metric-label">待红冲金额</span>
              <div v-for="group in summaryByCurrency" :key="group.currency" class="metric-val"><b class="red">{{ money(group.pending_red_amount) }}</b><em>{{ group.currency }}</em></div>
            </div>
          </div>
        </section>

        <!-- 紧凑筛选栏 -->
        <section class="filter-panel">
          <el-form :model="filters" size="small" class="filter-form" @submit.native.prevent="search">
            <div class="filter-fields">
              <div class="filter-item">
                <span class="filter-label">{{ isSales ? '客户名称' : '供应商' }}</span>
                <el-input
                  v-model.trim="filters.supplier_keyword"
                  :placeholder="isSales ? '输入客户名称搜索' : '输入供应商名称/编码'"
                  clearable
                  prefix-icon="el-icon-search"
                  @keyup.enter.native="search"
                  @clear="search"
                />
              </div>
              <div class="filter-item">
                <span class="filter-label">发票号码</span>
                <el-input
                  v-model.trim="filters.invoice_no"
                  placeholder="输入发票号码"
                  clearable
                  @keyup.enter.native="search"
                  @clear="search"
                />
              </div>
              <div class="filter-item">
                <span class="filter-label">发票代码</span>
                <el-input
                  v-model.trim="filters.invoice_code"
                  placeholder="输入发票代码"
                  clearable
                  @keyup.enter.native="search"
                  @clear="search"
                />
              </div>
              <div class="filter-item filter-item-date">
                <span class="filter-label">开票日期</span>
                <el-date-picker
                  v-model="invoiceDateRange"
                  type="daterange"
                  value-format="yyyy-MM-dd"
                  range-separator="至"
                  start-placeholder="开始日期"
                  end-placeholder="结束日期"
                  @change="search"
                />
              </div>
              <div v-if="!isSales" class="filter-item">
                <span class="filter-label">收票日期</span>
                <el-date-picker
                  v-model="receivedDateRange"
                  type="date"
                  value-format="yyyy-MM-dd"
                  placeholder="选择收票日期"
                  @change="search"
                />
              </div>
              <div class="filter-item filter-item-select">
                <span class="filter-label">发票状态</span>
                <el-select v-model="filters.status" clearable placeholder="全部状态" @change="search">
                  <el-option label="草稿" value="draft" />
                  <el-option label="已确认" value="confirmed" />
                  <el-option label="待红冲" value="pending_red" />
                  <el-option label="已红冲" value="red" />
                </el-select>
              </div>
              <div v-if="!isSales" class="filter-item filter-item-select">
                <span class="filter-label">匹配状态</span>
                <el-select v-model="filters.match_status" clearable placeholder="全部匹配状态" @change="search">
                  <el-option label="待匹配" value="pending" />
                  <el-option label="未匹配" value="unmatched" />
                  <el-option label="部分匹配" value="partial" />
                  <el-option label="已匹配" value="matched" />
                </el-select>
              </div>
              <div class="filter-item filter-item-select">
                <span class="filter-label">币种</span>
                <el-select v-model="filters.currency" clearable placeholder="全部币种" :loading="loadingCurrencies" @change="search">
                  <el-option v-for="c in currencies" :key="c.currency_code" :value="c.currency_code" :label="c.currency_code + ' ' + c.currency_name" />
                </el-select>
              </div>
              <div class="filter-actions">
                <el-button type="success" size="small" icon="el-icon-search" class="green-button" @click="search">查询</el-button>
                <el-button size="small" icon="el-icon-refresh" @click="reset">重置</el-button>
              </div>
            </div>
          </el-form>
        </section>

        <!-- 数据表格 -->
        <section ref="invoiceTable" class="table-section">
          <el-table
            :key="tab"
            v-loading="loading"
            :data="rows"
            border
            stripe
            fit
            size="small"
            class="invoice-table"
            :empty-text="isSales ? '暂无销项发票，开票申请登记后会自动出现在这里' : '暂无进项发票记录'"
          >
            <el-table-column label="发票记录 / 票面信息" min-width="148">
              <template slot-scope="{ row }">
                <div class="code-text">{{ row.document_no || '—' }}</div>
                <div>票号 {{ row.invoice_no || '—' }}</div>
                <div v-if="row.invoice_code" class="sub-code">代码 {{ row.invoice_code }}</div>
                <div class="sub-code">{{ invoiceType(row.invoice_type) }}</div>
                <div class="sub-code">开票 {{ row.invoice_date || '—' }}</div>
                <div v-if="!isSales" class="sub-code">收票 {{ row.received_date || '—' }}</div>
              </template>
            </el-table-column>
            <el-table-column :label="isSales ? '客户 / 销售订单' : '供应商 / 状态'" min-width="128">
              <template slot-scope="{ row }">
                <div class="party-name">{{ row.party_name_snapshot || '—' }}</div>
                <template v-if="isSales">
                  <div v-for="o in row.sales_orders || []" :key="o.id">
                    <el-button v-if="$can('sales_order.view')" type="text" size="mini" class="action-link-green font-mono order-link" @click="$router.push(`/sales/orders/${o.id}/detail`)">{{ o.no }}</el-button>
                    <span v-else class="font-mono">{{ o.no }}</span>
                  </div>
                  <div v-if="row.invoice_request_no" class="sub-code">申请 {{ row.invoice_request_no }}</div>
                </template>
                <div class="invoice-status">
                  <el-tag size="mini" :type="statusTone(row.status)">{{ isRedDraft(row) ? '红冲草稿' : statusText(row.status) }}</el-tag>
                  <el-tag v-if="!row.red_invoice_of_id" size="mini" :type="matchTone(row.match_status)">{{ matchText(row.match_status) }}</el-tag>
                </div>
              </template>
            </el-table-column>
            <el-table-column label="票面金额与匹配（原币）" min-width="182">
              <template slot-scope="{ row }">
                <div class="amount-lines">
                  <div class="amount-strong"><span>价税合计</span><b>{{ row.currency }} {{ money(row.amount_incl_tax) }}</b></div>
                  <div><span>未税</span><span>{{ money(row.amount_excl_tax) }}</span></div>
                  <div><span>税额</span><span>{{ money(row.tax_amount) }}</span></div>
                  <div><span>已匹配</span><span class="amount-green">{{ money(row.matched_amount) }}</span></div>
                  <div><span>未匹配</span><span>{{ money(row.unmatched_amount) }}</span></div>
                </div>
              </template>
            </el-table-column>
            <el-table-column label="操作" :width="isSales ? 156 : 184" align="center">
              <template slot-scope="{ row }">
                <div class="row-actions">
                  <el-button type="text" size="mini" icon="el-icon-view" class="action-link-green" @click="view(row)">查看</el-button>
                  <el-button v-if="canOpenRed(row)" type="text" size="mini" icon="el-icon-refresh-left" class="action-link-green" @click="openRed(row)">
                    {{ isRedDraft(row) ? '继续红冲' : '红冲' }}
                  </el-button>
                  <template v-else-if="row.status === 'draft' && !row.red_invoice_of_id">
                    <el-button v-if="!isSales && $can('finance.invoice.edit_draft')" type="text" size="mini" icon="el-icon-edit" class="action-link-green" @click="edit(row)">编辑</el-button>
                    <el-button v-if="$can('finance.invoice.match')" type="text" size="mini" icon="el-icon-connection" class="action-link-green" @click="match(row)">匹配</el-button>
                  </template>
                </div>
              </template>
            </el-table-column>
          </el-table>

          <div class="pagination-bar">
            <el-pagination
              background
              layout="total, prev, pager, next, sizes, jumper"
              :current-page="page"
              :page-size="perPage"
              :page-sizes="[10, 20, 50, 100]"
              :total="total"
              @current-change="p => { page = p; load() }"
              @size-change="s => { perPage = s; page = 1; load() }"
            />
          </div>
        </section>
      </template>
    </section>
  </section>
</template>

<script>
import { createTabRefreshMixin } from '@/mixins/tabRefresh'
import cachedPageRoute from '@/utils/cachedPageRoute'
import { formatMoney as displayMoney, settlementAmount } from '../../../utils/money.js'
import { routeSearchKeyword } from '../../../utils/routeAccess'
import { globalSearch } from '../../../api/erp/globalSearch'
import { listFinanceInvoices, listSalesInvoiceRequests } from '../../../api/erp/finance'
import { listPurchase } from '@/api/erp/purchase'
import FinanceInvoiceRequestList from './FinanceInvoiceRequestList.vue'

const emptyFilters = direction => ({
  invoice_direction: direction,
  supplier_keyword: '',
  invoice_no: '',
  invoice_code: '',
  status: '',
  match_status: '',
  currency: ''
})

export default {
  mixins: [cachedPageRoute, createTabRefreshMixin(function () {
    if (this.loading) return
    if (this.searchKeyword) return this.loadSearch(this.page)
    if (this.tab === 'requests') {
      const requests = this.$refs.requests
      if (this.canRequest && requests && !requests.loading && !requests.issue.saving) requests.load()
      return
    }
    if (this.canInvoice) this.load()
    this.loadPendingCount()
  })],
  components: { FinanceInvoiceRequestList },
  data: () => ({
    searchFailed: false,
    hasMore: false,
    tab: 'purchase',
    pendingRequests: 0,
    loading: false,
    rows: [],
    page: 1,
    perPage: 10,
    total: 0,
    summary: {},
    currencyTotals: [],
    currencies: [],
    loadingCurrencies: false,
    invoiceDateRange: [],
    receivedDateRange: '',
    filters: emptyFilters('purchase')
  }),
  computed: {
    summaryByCurrency() {
      return this.currencyTotals.length ? this.currencyTotals : [this.summary]
    },
    searchKeyword() { return routeSearchKeyword(this.pageRoute) },
    isSales() {
      return this.tab === 'sales'
    },
    canInvoice() {
      return this.$can('finance.invoice.view')
    },
    canRequest() {
      return this.$can('finance.invoice_request.view')
    }
  },
  created() {
    if (this.searchKeyword) {
      this.loadSearch(1)
      return
    }
    this.applyRouteTab()
    // 开票申请子页会随列表返回待办数，避免重复请求同一接口。
    if (this.tab !== 'requests') this.loadPendingCount()
  },
  methods: {
    async loadCurrencies() {
      // 与发票表单共用启用币种，查看发票即可访问，无需财务设置权限。
      if (!this.canInvoice || this.loadingCurrencies) return
      this.loadingCurrencies = true
      try {
        const { data } = await listPurchase('currencies')
        this.currencies = data.data.currencies
      } catch (e) {
        this.$message.error(e.userMessage || '币种加载失败')
      } finally {
        this.loadingCurrencies = false
      }
    },
    // 通用财务查看权仅允许搜索公开摘要，不能请求带金额的发票台账、详情或开票申请统计。
    async loadSearch(page) {
      if (this.loading) return
      this.loading = true
      this.searchFailed = false
      this.page = page
      try {
        const { data } = await globalSearch({ q: this.searchKeyword, scope: 'finance_invoices', page, limit: this.perPage })
        const group = data.groups.find(entry => entry.key === 'finance_invoices')
        this.rows = group?.items || []
        this.hasMore = !!group?.has_more
      } catch {
        this.rows = []
        this.hasMore = false
        this.searchFailed = true
      } finally {
        this.loading = false
      }
    },
    params() {
      return {
        ...this.filters,
        invoice_date_start: this.invoiceDateRange?.[0] || '',
        invoice_date_end: this.invoiceDateRange?.[1] || '',
        received_date_start: this.receivedDateRange || '',
        page: this.page,
        per_page: this.perPage
      }
    },
    async load() {
      const serial = this._listSerial = (this._listSerial || 0) + 1
      this.loading = true
      try {
        const r = await listFinanceInvoices(this.params())
        if (serial !== this._listSerial) return
        this.rows = r.data.data || []
        this.total = Number(r.data.total || 0)
        this.summary = r.data.summary || {}
        this.currencyTotals = r.data.summary_by_currency || []
        return true
      } catch (e) {
        if (serial === this._listSerial) this.$message.error(e.userMessage || '发票列表加载失败')
      } finally {
        if (serial === this._listSerial) this.loading = false
      }
    },
    applyRouteTab() {
      const q = this.pageRoute.query.tab || (this.pageRoute.query.invoice_direction === 'sales' ? 'sales' : '')
      const allowed = [...(this.canInvoice ? ['purchase', 'sales'] : []), ...(this.canRequest ? ['requests'] : [])]
      const next = allowed.includes(q) ? q : allowed[0] || 'purchase'
      const changed = next !== this.tab || !this.loadedOnce
      this.tab = next
      if (next !== 'requests' && changed) {
        this.filters = emptyFilters(next)
        this.loadCurrencies()
        this.invoiceDateRange = []
        this.receivedDateRange = ''
        this.page = 1
        this.rows = []
        this.summary = {}
        this.currencyTotals = []
        this.loadedOnce = true
        this.load()
      }
    },
    switchTab(name) {
      if (name === this.tab) return
      this.$router.replace({ path: '/finance/invoices', query: { tab: name } }).catch(() => {})
    },
    async loadPendingCount() {
      if (!this.canRequest || this._pendingCountLoading) return
      this._pendingCountLoading = true
      try {
        const r = await listSalesInvoiceRequests({ status: 'pending', per_page: 10 })
        this.pendingRequests = Number((r.data.summary || {}).pending_count || 0)
      } catch {
        // 待办角标不可用不影响发票台账。
      } finally {
        this._pendingCountLoading = false
      }
    },
    search() {
      this.page = 1
      this.load()
    },
    reset() {
      this.filters = emptyFilters(this.tab)
      this.invoiceDateRange = []
      this.receivedDateRange = ''
      this.search()
    },
    async toUnmatched() {
      this.filters.match_status = 'pending'
      this.page = 1
      if (!await this.load() || !this.isPageRouteActive || this.tab !== 'purchase') return
      this.$refs.invoiceTable?.scrollIntoView({ block: 'nearest', behavior: 'smooth' })
      this.$message.info('当前筛选下待匹配 ' + this.total + ' 张（未匹配和部分匹配）')
    },
    view(r) {
      this.$router.push({ path: `/finance/invoices/${r.id}`, query: { mode: 'view' } })
    },
    isRedDraft(row) {
      return row.status === 'draft' && row.red_invoice_of_id != null
    },
    canOpenRed(row) {
      if (this.isRedDraft(row)) return this.$can(['finance.invoice.create', 'finance.invoice.confirm'])
      return row.status === 'confirmed' && !row.red_invoice_of_id && Number(row.red_remaining_amount) > 0 && this.$can('finance.invoice.create')
    },
    openRed(row) {
      const id = row.red_invoice_of_id || row.id
      this.$router.push({ path: `/finance/invoices/${id}/red`, query: this.isRedDraft(row) ? { draft_id: row.id } : {} })
    },
    edit(r) {
      this.$router.push(`/finance/invoices/${r.id}/edit`)
    },
    match(r) {
      this.$router.push(`/finance/invoices/${r.id}/match`)
    },
    money(v) {
      return displayMoney(v || 0)
    },
    invoiceType(v) {
      return { vat_special: '增值税专用发票', vat_normal: '增值税普通发票', other: '其他' }[v] || v || '—'
    },
    statusText(v) {
      return { draft: '草稿', confirmed: '已确认', pending_red: '待红冲', red: '已红冲', voided: '已作废' }[v] || v
    },
    statusTone(v) {
      return { draft: 'info', confirmed: 'success', pending_red: 'danger', red: 'danger', voided: 'info' }[v] || 'info'
    },
    matchText(v) {
      return { unmatched: '未匹配', partial: '部分匹配', matched: '已匹配' }[v] || '—'
    },
    matchTone(v) {
      return { unmatched: 'warning', partial: 'warning', matched: 'success' }[v] || 'info'
    },
    exportCurrent() {
      const cols = [
        ['发票记录号', r => r.document_no],
        ['发票号码', r => r.invoice_no],
        ['发票代码', r => r.invoice_code],
        [this.isSales ? '客户' : '供应商', r => r.party_name_snapshot],
        ...(this.isSales ? [['关联销售订单', r => (r.sales_orders || []).map(o => o.no).join(' ')]] : []),
        ['币种', r => r.currency],
        ['状态', r => this.isRedDraft(r) ? '红冲草稿' : this.statusText(r.status)],
        ['价税合计', r => settlementAmount(r.amount_incl_tax)],
        ['已匹配', r => settlementAmount(r.matched_amount)],
        ['未匹配', r => settlementAmount(r.unmatched_amount)]
      ]
      const useCols = this.isSales ? cols.filter(c => !['已匹配', '未匹配'].includes(c[0])) : cols
      const csv = [
        useCols.map(x => x[0]).join(','),
        ...this.rows.map(r => useCols.map(([, f]) => `"${String(f(r) || '').replace(/"/g, '""')}"`).join(','))
      ].join('\n')
      const a = document.createElement('a')
      a.href = URL.createObjectURL(new Blob(['\ufeff' + csv], { type: 'text/csv;charset=utf-8' }))
      a.download = `${this.isSales ? '销项' : '进项'}发票-${new Date().toISOString().slice(0, 10)}-第${this.page}页.csv`
      a.click()
      URL.revokeObjectURL(a.href)
      this.$message.success('已导出当前页数据')
    }
  }
}
</script>

<style scoped>
.search-heading,
.invoice-results {
  min-width: 0;
  overflow-wrap: anywhere;
}
.invoice-results {
  overflow-x: auto;
}
.search-pages {
  display: flex;
  justify-content: flex-end;
  align-items: center;
  flex-wrap: wrap;
  gap: 12px;
  margin-top: 16px;
  font-size: 13px;
}
.invoice-results .el-button--text {
  color: #008b4b;
}
.invoice-list-page {
  min-height: calc(100vh - 58px);
  padding: 16px 20px 24px;
  background: #f8fafc;
  color: #1e293b;
  box-sizing: border-box;
}

/* 顶部页头卡片 */
.page-head {
  background: #ffffff;
  border: 1px solid #e2e8f0;
  border-radius: 8px;
  padding: 16px 20px;
  margin-bottom: 12px;
  box-shadow: 0 1px 3px rgba(0, 0, 0, 0.03);
  display: flex;
  justify-content: space-between;
  align-items: center;
  flex-wrap: wrap;
  gap: 12px;
}

.head-left {
  display: flex;
  flex-direction: column;
  gap: 4px;
}

.title-row {
  display: flex;
  align-items: center;
  gap: 10px;
}

.title-row h1 {
  margin: 0;
  font-size: 20px;
  font-weight: 700;
  color: #0f172a;
  line-height: 1.3;
}

.subtitle {
  margin: 0;
  font-size: 12px;
  color: #64748b;
}

.heading-actions {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 8px;
}

.green-button {
  background-color: #008b4b !important;
  border-color: #008b4b !important;
  color: #ffffff !important;
}

.green-button:hover,
.green-button:focus {
  background-color: #00763f !important;
  border-color: #00763f !important;
}

.btn-count-pill {
  display: inline-block;
  margin-left: 4px;
  padding: 0 6px;
  line-height: 16px;
  font-size: 11px;
  border-radius: 10px;
  background: #ef4444;
  color: #ffffff;
}

/* 主看板容器 */
.board-card {
  background: #ffffff;
  border: 1px solid #e2e8f0;
  border-radius: 8px;
  padding: 12px 18px 18px;
  box-shadow: 0 1px 3px rgba(0, 0, 0, 0.03);
  box-sizing: border-box;
}

/* Tabs 品牌绿定制 */
.invoice-tabs {
  margin-bottom: 14px;
}

.invoice-tabs ::v-deep .el-tabs__item {
  font-size: 14px;
  height: 42px;
  line-height: 42px;
  color: #475569;
  font-weight: 500;
}

.invoice-tabs ::v-deep .el-tabs__item.is-active {
  color: #008b4b;
  font-weight: 600;
}

.invoice-tabs ::v-deep .el-tabs__item:hover {
  color: #008b4b;
}

.invoice-tabs ::v-deep .el-tabs__active-bar {
  background-color: #008b4b;
  height: 3px;
  border-radius: 2px;
}

.invoice-tabs small {
  margin-left: 6px;
  color: #94a3b8;
  font-size: 12px;
  font-weight: 400;
}

.tab-badge {
  margin-left: 6px;
}

.tab-badge ::v-deep .el-badge__content {
  top: -2px;
}

/* 指标统计条 */
.metrics-strip {
  display: grid;
  gap: 12px;
  margin-bottom: 14px;
}

.metrics-4 {
  grid-template-columns: repeat(4, minmax(0, 1fr));
}

.metrics-3 {
  grid-template-columns: repeat(3, minmax(0, 1fr));
}

.metric-card {
  display: flex;
  align-items: center;
  gap: 14px;
  padding: 14px 16px;
  border: 1px solid #e2e8f0;
  border-radius: 8px;
  background: #f8fafc;
  box-sizing: border-box;
  transition: all 0.2s ease;
}

.metric-card.clickable {
  cursor: pointer;
}

.metric-card.clickable:hover {
  border-color: #008b4b;
  background: #f0fdf4;
}

.metric-icon {
  width: 40px;
  height: 40px;
  border-radius: 8px;
  display: flex;
  align-items: center;
  justify-content: center;
  font-size: 18px;
  flex-shrink: 0;
}

.icon-slate {
  background: #e2e8f0;
  color: #334155;
}

.icon-green {
  background: #dcfce7;
  color: #008b4b;
}

.icon-orange {
  background: #ffedd5;
  color: #ea580c;
}

.icon-red {
  background: #fee2e2;
  color: #dc2626;
}

.metric-body {
  min-width: 0;
  flex: 1;
}

.metric-label {
  display: block;
  font-size: 12px;
  color: #64748b;
  margin-bottom: 4px;
}

.metric-val {
  display: flex;
  align-items: baseline;
  gap: 6px;
}

.metric-val + .metric-val {
  margin-top: 4px;
}

.metric-val b {
  min-width: 0;
  overflow-wrap: anywhere;
  font-variant-numeric: tabular-nums;
  font-size: 20px;
  font-weight: 700;
  color: #0f172a;
  line-height: 1.2;
}

.metric-val em {
  flex-shrink: 0;
  font-style: normal;
  font-size: 12px;
  color: #94a3b8;
}

.metric-val .green {
  color: #008b4b;
}

.metric-val .orange {
  color: #ea580c;
}

.metric-val .red {
  color: #dc2626;
}

/* 筛选面板 */
.filter-panel {
  background: #f8fafc;
  border: 1px solid #e2e8f0;
  border-radius: 8px;
  padding: 14px 16px;
  margin-bottom: 14px;
}

.filter-fields {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(185px, 1fr));
  gap: 12px 14px;
  align-items: end;
}

.filter-item {
  display: flex;
  flex-direction: column;
  gap: 5px;
  min-width: 0;
}

.filter-item-date {
  grid-column: span 2;
}

.filter-label {
  font-size: 12px;
  font-weight: 500;
  color: #475569;
  line-height: 1.2;
}

.filter-item .el-select,
.filter-item .el-input,
.filter-item .el-date-editor {
  width: 100% !important;
}

.filter-actions {
  display: flex;
  align-items: center;
  gap: 8px;
  padding-top: 2px;
}

/* 表格区 */
.table-section {
  width: 100%;
  min-width: 0;
}

.invoice-table {
  width: 100%;
}

.invoice-table ::v-deep th {
  background-color: #f8fafc !important;
  color: #475569;
  font-weight: 600;
}

.invoice-table ::v-deep th > .cell,
.invoice-table ::v-deep td > .cell {
  padding-left: 8px;
  padding-right: 8px;
}

.invoice-table ::v-deep .cell,
.order-link {
  white-space: normal;
  overflow-wrap: anywhere;
  word-break: normal;
}
.invoice-status {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
  margin-top: 6px;
}
.amount-lines {
  display: grid;
  gap: 2px 16px;
  font-variant-numeric: tabular-nums;
  color: #475569;
}
.amount-lines > div {
  display: flex;
  justify-content: space-between;
  gap: 6px;
  min-width: 0;
}
.amount-lines > div > :last-child {
  min-width: 0;
  text-align: right;
}
.amount-lines > div > :first-child {
  flex-shrink: 0;
}
.amount-lines .amount-strong {
  grid-column: 1 / -1;
}
@media (min-width: 1280px) {
  .amount-lines {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
}
.code-text {
  font-family: Menlo, Consolas, monospace;
  font-weight: 600;
  color: #0f172a;
}

.font-mono {
  font-family: Menlo, Consolas, monospace;
}

.sub-code {
  color: #64748b;
  font-size: 12px;
}

.party-name {
  font-weight: 500;
  color: #1e293b;
}

.amount-strong {
  font-weight: 700;
  color: #0f172a;
}

.amount-green {
  color: #008b4b;
  font-weight: 600;
}

.action-link-green {
  color: #008b4b !important;
  font-weight: 500;
}

.action-link-green:hover {
  color: #006334 !important;
}

.row-actions {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  gap: 12px;
  white-space: nowrap;
}

.row-actions .el-button + .el-button {
  margin-left: 0;
}

.muted {
  color: #94a3b8;
  font-size: 12px;
}

.pagination-bar .el-pagination {
  display: flex;
  flex-wrap: wrap;
  justify-content: flex-end;
  min-width: 0;
  row-gap: 6px;
}

.pagination-bar {
  padding-top: 14px;
  display: flex;
  justify-content: flex-end;
}

@media (max-width: 1180px) {
  .metrics-4 {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
}

@media (max-width: 768px) {
  .invoice-list-page {
    padding: 12px;
  }
  .metrics-4,
  .metrics-3 {
    grid-template-columns: 1fr;
  }
  .filter-item-date {
    grid-column: span 1;
  }
}
</style>
