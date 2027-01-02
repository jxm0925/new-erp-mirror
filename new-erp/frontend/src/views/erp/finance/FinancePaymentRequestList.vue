<template>
  <div class="pr-page" v-loading="reading">
    <header class="page-head">
      <div class="heading">
        <span class="head-icon">
          <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1">
            <rect x="2" y="5" width="20" height="14" rx="2" />
            <path d="M2 10h20" />
          </svg>
        </span>
        <div>
          <div class="title-line">
            <h1>付款申请</h1>
            <span class="pr-pill green">全渠道集中收付<template v-if="syncReady"> · 钉钉同步已配置</template></span>
          </div>
          <div class="subtitle">统一承接电商代付、扫码付款、垫付报销、充值、对公转账及钉钉审批进度同步</div>
        </div>
      </div>
      <div class="head-actions">
        <el-button v-if="permissions.create" icon="el-icon-bank-card" @click="panel = 'payee'">个人收款码</el-button>
        <el-button v-if="permissions.phone_book" icon="el-icon-phone-outline" @click="panel = 'phones'">号码簿管理</el-button>
        <el-button v-if="canSync" class="sync" icon="el-icon-refresh" @click="panel = 'sync'">同步钉钉报销</el-button>
        <el-button v-if="permissions.create" type="success" icon="el-icon-plus" @click="panel = 'create'">发起付款申请</el-button>
      </div>
    </header>
    <section class="kpis">
      <button v-for="card in cards" :key="card.key" type="button" class="kpi" :class="[card.tone, { active: card.key !== 'paid' && view === card.view }]"
        :aria-pressed="card.key !== 'paid' && view === card.view" @click="switchView(card.view)">
        <span class="kpi-label">{{ card.label }}<b>{{ card.key === 'dingtalk' ? '同步 ' : '' }}{{ count(card.key) }} 笔</b></span>
        <strong v-for="group in amounts(card.key)" :key="group.currency">
          {{ money(group[card.key + '_amount'], group.currency) }}
        </strong>
        <strong v-if="!count(card.key)">{{ money(0, meta.base_currency) }}</strong>
        <small>{{ card.hint }}</small>
      </button>
    </section>
    <section class="table-card">
      <nav aria-label="付款申请视角">
        <button v-for="(label, key) in tabs" :key="key" type="button" :class="{ active: key === view }"
          :aria-pressed="key === view" @click="switchView(key)">
          {{ label }}
          <span :class="{ urgent: ['pending_pay', 'need_fix'].includes(key) && count(key) > 0 }">{{ count(key) }}</span>
        </button>
      </nav>
      <form class="filters" @submit.prevent="search">
        <el-select v-model="filters.channel" clearable placeholder="全部付款渠道" @change="search">
          <el-option v-for="(label, key) in meta.channels" :key="key" :value="key" :label="label" />
        </el-select>
        <el-select v-model="filters.payment_entity" clearable filterable allow-create default-first-option
          placeholder="全部公司主体" @change="search">
          <el-option v-for="item in entityFilters" :key="item" :value="item" :label="item" />
        </el-select>
        <el-select v-model="filters.expense_category" clearable filterable allow-create default-first-option
          placeholder="全部费用类别" @change="search">
          <el-option v-for="item in categoryFilters" :key="item" :value="item" :label="item" />
        </el-select>
        <el-input v-model="filters.keyword" clearable maxlength="120" placeholder="搜单号 / 事项 / 申请人 / 关联业务 / 手机号"
          @clear="search" @input="scheduleSearch" />
        <div class="filter-actions">
          <el-checkbox v-if="canViewAll" v-model="filters.mine_only" @change="search">只看我的</el-checkbox>
          <el-button native-type="submit" type="success" icon="el-icon-search">搜索</el-button>
          <el-button icon="el-icon-refresh" @click="reset">重置</el-button>
        </div>
      </form>
      <payment-request-rows v-loading="loading" :rows="rows" :meta="meta" :legacy-id="legacyId" @open="open">
        <template v-if="failure">
          {{ failure }} <el-button type="text" @click="refresh">重新加载</el-button>
        </template>
        <template v-else-if="!loading">当前筛选条件下暂无付款申请记录</template>
      </payment-request-rows>
      <footer v-if="active && (total || !loading)">
        <span>共 {{ total }} 条记录，当前第 {{ page }} / {{ Math.max(1, Math.ceil(total / size)) }} 页</span>
        <el-pagination background :current-page="page" :page-size="size" :page-sizes="[10, 20, 50, 100]"
          layout="sizes, prev, pager, next, jumper" :total="total" :pager-count="5"
          @size-change="resize" @current-change="goTo" />
      </footer>
    </section>

    <payment-request-create-dialog v-if="panel === 'create'" :meta="meta" @close="close" @refresh="loadMeta" @saved="onCreated" />
    <payment-request-my-payee-dialog v-if="panel === 'payee'" :meta="meta" @close="close" @saved="payeeSaved" />
    <payment-request-phone-book-dialog v-if="panel === 'phones'" :meta="meta" @close="close" @refresh="loadMeta" />
    <payment-request-ding-talk-dialog v-if="panel === 'sync' && canSync" :meta="meta" @close="close" @refresh="refresh" />

    <template v-if="row">
      <payment-request-detail-dialog v-if="panel === 'detail'" :key="'detail' + row.id" v-bind="context"
        @close="closeDetail" @action="act" />
      <payment-request-pay-dialog v-if="panel === 'pay'" :key="'pay' + row.id" v-bind="context"
        @close="close" @action="act" @saved="saved" @conflict="conflict" @navigate="navigate" />
      <payment-request-invoice-dialog v-if="action === 'invoice'" v-bind="context"
        @close="closeAction" @saved="invoiceSaved" @conflict="conflict" />
      <payment-request-action-dialogs v-else-if="action" :key="action" v-bind="context" :action="action"
        :auto-next="autoNext" @close="closeAction" @saved="saved" @conflict="conflict" />
    </template>
  </div>
</template>

<script>
import { getPaymentRequestMeta, listPaymentRequests, getPaymentRequest, getPaymentDingTalkConfig } from '@/api/erp/paymentRequests'
import './paymentRequest/payment.css'
import { availableActions, money } from './paymentRequest/payment'
import PaymentRequestRows from './paymentRequest/PaymentRequestRows.vue'
import PaymentRequestCreateDialog from './paymentRequest/PaymentRequestCreateDialog.vue'
import PaymentRequestMyPayeeDialog from './paymentRequest/PaymentRequestMyPayeeDialog.vue'
import PaymentRequestPhoneBookDialog from './paymentRequest/PaymentRequestPhoneBookDialog.vue'
import PaymentRequestDingTalkDialog from './paymentRequest/PaymentRequestDingTalkDialog.vue'
import PaymentRequestPayDialog from './paymentRequest/PaymentRequestPayDialog.vue'
import PaymentRequestDetailDialog from './paymentRequest/PaymentRequestDetailDialog.vue'
import PaymentRequestInvoiceDialog from './paymentRequest/PaymentRequestInvoiceDialog.vue'
import PaymentRequestActionDialogs from './paymentRequest/PaymentRequestActionDialogs.vue'

const blankFilters = () => ({ channel: '', payment_entity: '', expense_category: '', keyword: '', mine_only: false })
// 历史单据和钉钉原文可能已不在可选范围内，仅筛选区补入当前页可见值，避免重新开放给新申请。
const filterOptions = (options = [], rows, field) => [...new Set([...options, ...rows.map(row => row[field]).filter(Boolean)])]

export default {
  name: 'FinancePaymentRequestList',
  components: {
    PaymentRequestRows, PaymentRequestCreateDialog, PaymentRequestMyPayeeDialog, PaymentRequestPhoneBookDialog,
    PaymentRequestDingTalkDialog, PaymentRequestPayDialog, PaymentRequestDetailDialog,
    PaymentRequestInvoiceDialog, PaymentRequestActionDialogs
  },
  data: () => ({
    tabs: {
      all: '全部申请', pending_approval: '待审批', pending_pay: '待付款', need_fix: '待更新码/链', dingtalk: '钉钉同步',
      invoice: '已付待追票', refund: '退款记录', rejected: '已驳回', withdrawn: '已撤回'
    },
    cards: [
      { key: 'pending_pay', view: 'pending_pay', label: '待付款', tone: 'brand', hint: '点击直达集中付款处理' },
      { key: 'paid', view: 'all', label: '已付款净支出', hint: '含差额退款自动冲减' },
      { key: 'dingtalk', view: 'dingtalk', label: '钉钉已付净额', hint: 'Stream 实时同步 · 审批中自动跟单' },
      { key: 'invoice', view: 'invoice', label: '已付待追票', tone: 'amber', hint: '提醒会计跟进专/普票' },
      { key: 'need_fix', view: 'need_fix', label: '码/链失效待补', tone: 'red', hint: '原地换码，无需重填' }
    ],
    view: 'all', filters: blankFilters(), rows: [], meta: {}, summary: {}, byCurrency: [], total: 0, page: 1, size: 10,
    active: false, loading: false, reading: false, failure: '', syncReady: false, legacyId: null,
    panel: '', row: null, action: '', autoNext: false, metaSeq: 0, listSeq: 0, detailSeq: 0
  }),
  computed: {
    permissions() { return this.meta.permissions || {} },
    canSync() { return this.permissions.view && this.permissions.dingtalk_sync },
    canRead() { return this.permissions.view || this.permissions.approval_view },
    entityFilters() { return filterOptions(this.meta.payment_entities, this.rows, 'payment_entity') },
    categoryFilters() { return filterOptions(this.meta.expense_categories, this.rows, 'expense_category') },
    canViewAll() { return this.permissions.pay || this.permissions.invoice || this.permissions.refund },
    context() {
      return { row: this.row, meta: this.meta, actions: availableActions(this.row, this.permissions, this.legacyId) }
    }
  },
  watch: {
    '$route.query.request_id'(id) {
      if (!this.active || this.$route.path !== '/finance/payment-requests') return
      if (id) this.openLinkedRequest()
      else if (this.panel === 'detail' || this.reading) this.close()
    },
    panel(value) {
      clearInterval(this.progressTimer)
      if (value === 'detail' && this.row?.source_type === 'dingtalk' && this.row.status === 'pending_approval') {
        this.progressTimer = setInterval(this.refreshProgress, 15000)
      }
    }
  },
  mounted() { this.activate() },
  activated() { this.activate() },
  deactivated() { this.leave() },
  beforeDestroy() { this.leave() },
  methods: {
    money,
    amounts(key) { return this.byCurrency.filter(group => Number(group[key + '_count']) > 0) },
    count(key) { return Number(this.summary[key === 'all' ? 'total' : key + '_count'] || 0) },
    async activate() {
      if (this.active) return
      this.active = true
      this.legacyId = JSON.parse(localStorage.getItem('erp_user') || '{}')?.legacy_id
      if (await this.refresh()) this.openLinkedRequest()
    },
    openLinkedRequest() {
      // 标签缓存期间也会收到路由变化。只在本页权限已就绪时按最新单号读取，避免跨标签串单。
      if (!this.active || !this.canRead || this.$route.path !== '/finance/payment-requests') return
      const id = this.$route.query.request_id
      if (typeof id === 'string' && /^[1-9]\d*$/.test(id)) this.open('detail', id)
    },
    closeDetail() {
      this.close()
      if (this.$route.path !== '/finance/payment-requests' || !this.$route.query.request_id) return
      const query = { ...this.$route.query }
      delete query.request_id
      this.$router.replace({ path: this.$route.path, query })
    },
    leave() {
      // 标签停用后保留筛选和页码，销毁挂到 body 的弹窗、凭证和付款明细，过期请求不得重新打开弹窗。
      this.active = false
      this.metaSeq++
      this.listSeq++
      clearTimeout(this.timer)
      clearInterval(this.progressTimer)
      this.close()
      this.rows = []
      this.total = 0
      this.summary = {}
      this.byCurrency = []
      this.meta = {}
      this.syncReady = false
    },
    async loadMeta() {
      const seq = ++this.metaSeq
      try {
        const { data } = await getPaymentRequestMeta({ per_page: 10 })
        if (seq !== this.metaSeq) return false
        this.meta = data.data
        this.failure = ''
        if (!this.canViewAll) this.filters.mine_only = false
        if (this.canSync) {
          getPaymentDingTalkConfig().then(response => {
            if (seq === this.metaSeq) this.syncReady = !!response.data.data.ready
          }).catch(() => { if (seq === this.metaSeq) this.syncReady = false })
        } else this.syncReady = false
        return true
      } catch (error) {
        if (seq !== this.metaSeq) return false
        this.loading = false
        this.failure = error.userMessage || '付款资料读取失败'
        this.$message.error(this.failure)
        if (error.response?.status === 403) {
          this.leave()
          this.active = true
        }
        return false
      }
    },
    async refresh() {
      this.listSeq++
      this.loading = true
      if (!await this.loadMeta()) return false
      this.load()
      return true
    },
    async load() {
      if (!this.active || !this.canRead) return
      clearTimeout(this.timer)
      const seq = ++this.listSeq
      this.loading = true
      this.failure = ''
      const params = { view: this.view, page: this.page, per_page: this.size }
      for (const [key, value] of Object.entries(this.filters)) {
        if (value) params[key] = key === 'mine_only' ? 1 : value.trim()
      }
      try {
        const { data } = await listPaymentRequests(params)
        if (seq !== this.listSeq) return
        this.summary = data.summary
        this.byCurrency = data.summary_by_currency || []
        this.total = data.total
        this.size = data.per_page || 10
        if (this.page > data.last_page && data.last_page) return this.goTo(data.last_page)
        this.rows = data.data
      } catch (error) {
        if (seq !== this.listSeq) return
        this.failure = error.userMessage || '读取付款申请失败'
        this.rows = []
        this.summary = {}
        this.byCurrency = []
        this.total = 0
        if (error.response?.status === 403) {
          this.close()
          this.meta = {}
        }
      } finally {
        if (seq === this.listSeq) this.loading = false
      }
    },
    switchView(key) {
      this.view = key
      this.search()
    },
    scheduleSearch() {
      clearTimeout(this.timer)
      this.timer = setTimeout(this.search, 350)
    },
    reset() {
      this.size = 10
      this.filters = blankFilters()
      this.search()
    },
    search() { this.goTo(1) },
    resize(size) {
      this.size = size
      this.search()
    },
    goTo(page) {
      this.page = page
      this.load()
    },
    close() {
      this.detailSeq++
      this.reading = false
      this.panel = ''
      this.action = ''
      this.row = null
    },
    async refreshProgress() {
      // 只读当前打开单据的 ERP 进度，不在浏览器中触发钉钉补拉或影响编辑中的其他弹窗。
      if (document.hidden || !this.active || this.panel !== 'detail' || this.updatingProgress || !this.row) return
      const seq = this.detailSeq
      this.updatingProgress = true
      try {
        const { data } = await getPaymentRequest(this.row.id)
        if (seq !== this.detailSeq || this.panel !== 'detail') return
        this.row = data.data
        if (this.row.status !== 'pending_approval') {
          clearInterval(this.progressTimer)
          this.load()
        }
      } catch (error) {
        if (seq === this.detailSeq && [401, 403, 404].includes(error.response?.status)) this.closeDetail()
      } finally {
        this.updatingProgress = false
      }
    },
    async open(action, id) {
      this.close()
      const seq = ++this.detailSeq
      this.reading = true
      try {
        const { data } = await getPaymentRequest(id)
        if (seq !== this.detailSeq) return
        this.row = data.data
        if (!this.context.actions.includes(action)) {
          this.$message.warning('单据状态已变化，请重新选择')
          this.conflict()
          return
        }
        this.act(action)
      } catch (error) {
        if (seq !== this.detailSeq) return
        this.$message.error(error.userMessage || '读取付款详情失败')
        this.conflict()
      } finally {
        if (seq === this.detailSeq) this.reading = false
      }
    },
    navigate(id) { if (id) this.open('pay', id) },
    act(action, autoNext = false) {
      if (!this.context.actions.includes(action)) return
      this.autoNext = autoNext
      if (action === 'pay' || action === 'detail') this.panel = action
      else this.action = action
    },
    closeAction() {
      this.action = ''
      if (!this.panel) this.close()
    },
    invoiceSaved(updated) {
      // 以更新响应推进版本，保留出纳已填写的实付金额和回单。若单据已被其他人处理，不再展示旧付款操作。
      this.row = updated
      if (this.panel === 'pay' && !this.context.actions.includes('pay')) this.close()
      else this.closeAction()
      this.load()
    },
    saved(nextId) {
      this.close()
      this.load()
      this.navigate(nextId)
    },
    conflict() {
      this.close()
      this.refresh()
    },
    onCreated() {
      this.close()
      this.view = 'all'
      this.filters = blankFilters()
      this.search()
    },
    payeeSaved() {
      this.close()
      this.loadMeta()
    }
  }
}
</script>

<style scoped src="./paymentRequest/list.css"></style>
