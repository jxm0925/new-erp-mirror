<!--
Design reference: D:\codex-introduce\new_erp\docs\product-design\phase6-order\phase6-sales-order-list.png
Design status: 按“基础档案”页面风格重做（页头卡片 / 提示条 / 带数量页签 / 居中弹窗），待用户确认。
说明：订单修改按实际工时及财务影响判断审核。
-->
<template>
  <div class="sales-order-page">
    <!-- 页面头部：图标、标题、当前页签统计与主要操作 -->
    <header class="page-head">
      <div class="head-left">
        <span class="head-icon"><i class="el-icon-s-order" /></span>
        <div class="head-title-wrap">
          <div class="title-row">
            <h1 class="page-title">销售订单</h1>
            <el-tag size="small" type="success" effect="plain" class="head-tag">当前模块：{{ currentTabLabel }}（{{ currentTabCount }}项）</el-tag>
          </div>
        </div>
      </div>
      <div class="head-actions">
        <el-button size="small" icon="el-icon-refresh" class="btn-refresh" @click="load">刷新</el-button>
        <el-button v-if="$can('sales_order.create')" size="small" type="success" icon="el-icon-plus" class="btn-theme-create" @click="$router.push('/sales/orders/create')">新增订单</el-button>
      </div>
    </header>

    <!-- 页面提示条：说明订单流程 -->
    <div class="erp-page-tip">
      <i class="el-icon-info" />
      <span>订单流程：草稿 → <b>确认订单</b> → 核实期 → <b>生产确认</b>（销售与生产均可确认排产）。受影响主、子工单均未开工时免生产审核；已有实际工时须审核。金额及结算条件按财务规则审核。</span>
    </div>

    <section class="table-container-card">
      <!-- 带数量徽标的状态页签 -->
      <div class="status-tabs">
        <button v-for="tab in tabs" :key="tab.value" type="button" :class="['tab-item', { active: activeTab === tab.value }]" @click="switchTab(tab.value)">
          {{ tab.label }}<span class="tab-badge">{{ tab.count }}</span>
        </button>
      </div>

      <div class="filter-toolbar">
        <div class="filter-fields">
          <el-input v-model="query.keyword" clearable size="small" prefix-icon="el-icon-search" class="filter-input-search" placeholder="订单号 / 原始单号 / 客户 / 商品 / 规格" @keyup.enter.native="reload" />
          <el-select v-model="query.order_status" clearable size="small" placeholder="订单状态" class="filter-select" @change="changeOrderStatus">
            <el-option label="草稿" value="draft" />
            <el-option label="已确认" value="confirmed" />
            <el-option label="已完成" value="closed" />
            <el-option label="已取消" value="cancelled" />
          </el-select>
          <el-select v-model="query.fulfillment_status" clearable size="small" placeholder="交付状态" class="filter-select" @change="changeProgressFilter('fulfillment_status')">
            <el-option label="待交付" value="pending" />
            <el-option label="部分交付" value="partial" />
            <el-option label="已交付" value="fulfilled" />
            <el-option label="已取消" value="cancelled" />
          </el-select>
          <el-select v-model="query.production_confirm_status" clearable size="small" placeholder="生产确认" class="filter-select" @change="changeProgressFilter('production_confirm_status')">
            <el-option label="无需确认" value="not_required" />
            <el-option label="待确认" value="pending" />
            <el-option label="已确认" value="confirmed" />
          </el-select>
        </div>
        <div class="filter-buttons">
          <el-button size="small" type="success" icon="el-icon-search" class="btn-theme-search" @click="reload">查询</el-button>
          <el-button size="small" icon="el-icon-refresh-left" class="btn-theme-reset" @click="reset">重置</el-button>
        </div>
      </div>

      <div class="table-body">
        <el-table v-loading="loading" :data="rows" border stripe size="small" class="order-data-table erp-scroll-columns">
          <el-table-column label="订单号 / 原始单号" min-width="160">
            <template slot-scope="{ row }">
              <el-button type="text" size="mini" class="order-no-link" @click="openSummary(row)">{{ row.sales_order_no }}</el-button>
              <small class="muted">{{ salesOrderOriginalNo(row) || '-' }}</small>
            </template>
          </el-table-column>
          <el-table-column label="客户 / 电话" min-width="122">
            <template slot-scope="{row}">
              <strong>{{ row.customer_name || '-' }}</strong>
              <small class="muted">{{ row.customer_phone || row.contact_phone || '-' }}</small>
            </template>
          </el-table-column>
          <el-table-column label="销售 / 平台" min-width="94">
            <template slot-scope="{ row }">
              {{ (row.sales_user && row.sales_user.display_name) || (row.sales_user_legacy_id ? '账号 ' + row.sales_user_legacy_id : '-') }}
              <small class="muted">{{ row.platform_label || '-' }}</small>
            </template>
          </el-table-column>
          <el-table-column label="订单日期" width="100">
            <template slot="header">订单日期<br>要求交期</template>
            <template slot-scope="{ row }">
              {{ dateOnly(row.order_time || row.channel_ordered_at || row.order_date || row.created_at) }}
              <small class="delivery-date">{{ dateOnly(row.required_delivery_date) }}</small>
            </template>
          </el-table-column>
          <el-table-column label="金额 / 资金" min-width="108" align="right">
            <template slot-scope="{ row }">
              <strong class="order-amount">{{ salesMoney(row.total_amount, row.currency) }}</strong>
              <span v-if="row.is_legacy_history" class="muted">历史收款未迁入</span>
              <span v-else-if="['draft', 'cancelled'].includes(row.order_status)" class="muted">-</span>
              <el-tag v-else size="mini" :type="row.shipment_funding_status === 'passed' ? 'success' : 'warning'">{{ row.shipment_funding_status === 'passed' ? '款项已放行' : (row.channel_type_snapshot === 'online_platform' ? '款项待确认' : '未达发货门槛') }}</el-tag>
            </template>
          </el-table-column>
          <el-table-column label="状态 / 阶段" min-width="106">
            <template slot-scope="{ row }">
              <el-tag size="mini" :type="orderStatusTag(row.order_status)">{{ orderStatusText(row.order_status) }}</el-tag>
              <el-tooltip :content="stageOf(row).hint" :disabled="!stageOf(row).hint" placement="top">
                <small class="stage-label">{{ stageOf(row).label }} <i v-if="stageOf(row).hint" class="el-icon-info" /></small>
              </el-tooltip>
            </template>
          </el-table-column>
          <el-table-column label="交付 / 发货" min-width="110">
            <template slot-scope="{row}">
              <el-tag size="mini" :type="fulfillmentStatusTag(row.fulfillment_status)">{{ fulfillmentStatusText(row.fulfillment_status) }}</el-tag>
              <small class="muted">发货：{{ row.order_status === 'cancelled' ? '-' : shipmentStatusText(row.shipment_status) }}</small>
              <el-button v-if="row.cancellation && row.cancellation.production_pending" type="text" size="mini" @click.stop="$router.push('/sales/orders/' + row.id + '/detail')">{{ row.cancellation.production_pending }}张工单待生产处理</el-button>
              <small v-if="row.order_status !== 'cancelled' && row.fulfillment_composition_label" class="muted">{{ row.fulfillment_composition_label }}</small>
            </template>
          </el-table-column>
          <el-table-column label="生产 / 标记" min-width="100">
            <template slot-scope="{ row }">
              <div>
                <span v-if="['draft','cancelled'].includes(row.order_status)" class="muted">-</span>
                <el-tag v-else size="mini" :type="productionTag(row.production_confirm_status)">{{ productionText(row.production_confirm_status) }}</el-tag>
              </div>
              <el-tag v-if="row.priority && row.priority !== 3" size="mini" :type="priorityTagType(row.priority)">{{ priorityText(row) }}</el-tag>
              <el-tag v-else-if="row.is_urgent" size="mini" :type="priorityTagType(2)">{{ priorityRule(2).label }}</el-tag>
              <el-tag v-if="row.is_delay" size="mini" type="warning">延期</el-tag>
              <el-tag v-if="row.is_customized" size="mini">定制</el-tag>
              <span v-if="(!row.priority || row.priority === 3) && !row.is_urgent && !row.is_delay && !row.is_customized" class="muted">-</span>
            </template>
          </el-table-column>
          <el-table-column label="操作" width="212" fixed="right" align="center">
            <template slot-scope="{row}">
              <div class="order-actions">
                <el-button type="text" size="mini" @click.stop="$router.push(`/sales/orders/${row.id}/detail`)">查看</el-button>
                <el-button v-if="canEdit(row)" type="text" size="mini" @click.stop="$router.push(`/sales/orders/${row.id}/edit`)">{{ editLabel(row) }}</el-button>
                <el-button v-if="!row.is_legacy_history && row.allowed_actions && row.allowed_actions.submit_confirmation" type="text" size="mini" @click.stop="confirmOrder(row)">确认订单</el-button>
                <el-button v-if="!row.is_legacy_history && row.allowed_actions && row.allowed_actions.production_confirmation" type="text" size="mini" @click.stop="openProductionConfirmation(row)">生产确认</el-button>
                <el-dropdown v-if="moreActions(row).length" trigger="click" @command="cmd => handleCommand(cmd, row)">
                  <span class="more-link">更多<i class="el-icon-arrow-down" /></span>
                  <el-dropdown-menu slot="dropdown">
                    <el-dropdown-item v-for="item in moreActions(row)" :key="item.command" :command="item.command">{{ item.label }}</el-dropdown-item>
                  </el-dropdown-menu>
                </el-dropdown>
              </div>
            </template>
          </el-table-column>
        </el-table>
        <el-pagination
          background
          layout="total, sizes, prev, pager, next, jumper"
          :current-page.sync="query.page"
          :page-size.sync="query.per_page"
          :page-sizes="[10, 20, 50, 100]"
          :total="total"
          @current-change="load"
          @size-change="reload"
        />
      </div>
    </section>

    <!-- 订单概要与处理建议：居中弹窗 -->
    <el-dialog :visible.sync="summaryVisible" width="520px" append-to-body custom-class="order-summary-dialog" title="订单概要与处理建议">
      <div v-if="selected" class="summary-body">
        <div class="summary-title">
          <h3>{{ selected.sales_order_no }}</h3>
          <el-tag size="mini" :type="stageOf(selected).type">{{ stageOf(selected).label }}</el-tag>
        </div>
        <div class="summary-next"><i class="el-icon-s-flag" /><span>{{ nextStep(selected) }}</span></div>
        <dl>
          <dt>客户</dt><dd>{{ selected.customer_name || '-' }}</dd>
          <dt>金额</dt><dd>{{ salesMoney(selected.total_amount, selected.currency) }}</dd>
          <dt>订单行</dt><dd>{{ (selected.lines || []).length }} 行</dd>
          <dt>交付状态</dt>
          <dd>
            <el-tag size="mini" :type="fulfillmentStatusTag(selected.fulfillment_status)">{{ fulfillmentStatusText(selected.fulfillment_status) }}</el-tag>
            <small v-if="selected.order_status !== 'cancelled' && selected.fulfillment_composition_label" class="muted">{{ selected.fulfillment_composition_label }}</small>
          </dd>
          <dt>发货状态</dt><dd><el-tag size="mini" :type="statusTag(selected.shipment_status)">{{ selected.order_status === 'cancelled' ? '-' : shipmentStatusText(selected.shipment_status) }}</el-tag></dd>
          <dt>生产确认</dt><dd>{{ selected.order_status === 'cancelled' ? '-' : productionText(selected.production_confirm_status) }}</dd>
        </dl>
      </div>
      <span slot="footer" class="dialog-footer">
        <el-button size="small" @click="summaryVisible = false">关闭</el-button>
        <el-button v-if="selected" size="small" @click="$router.push(`/sales/orders/${selected.id}/detail`)">查看详情</el-button>
        <el-button v-if="selected && canEdit(selected)" size="small" @click="$router.push(`/sales/orders/${selected.id}/edit`)">{{ editLabel(selected) }}</el-button>
        <el-button
          v-if="selected && !selected.is_legacy_history && selected.allowed_actions && selected.allowed_actions.production_confirmation"
          size="small"
          type="success"
          icon="el-icon-s-operation"
          class="btn-theme-create"
          @click="openProductionConfirmation(selected)"
        >生产确认</el-button>
      </span>
    </el-dialog>
  </div>
</template>

<script>
import salesRulesMixin from '@/components/sales/salesRulesMixin'
import { createTabRefreshMixin } from '@/mixins/tabRefresh'
import { routeSearchKeyword } from '../../../utils/routeAccess'
import { salesMoney } from '@/utils/salesAgreedDeposit'
import { erpDateTime } from '@/utils/dateTime'
import { salesOrderOriginalNo } from '@/utils/salesOrderOriginalNo'
import { checkPlatformPaymentBeforeConfirm } from '@/utils/salesOrderPlatformPayment'
import { confirmSalesOrder, deleteSalesOrderDraft, listSalesOrders } from '@/api/erp/sales'
import { statusTag, statusText, shipmentStatusText, orderStatusText, orderStatusTag } from '@/utils/erpStatus'

const TABS = [
  { label: '全部', value: '', countKey: 'all' },
  { label: '草稿', value: 'draft', countKey: 'draft' },
  { label: '待生产确认', value: 'pending_production', countKey: 'pending_production' },
  { label: '待交付', value: 'pending', countKey: 'pending' },
  { label: '部分交付', value: 'partial', countKey: 'partial' },
  { label: '已交付', value: 'fulfilled', countKey: 'fulfilled' }
]

const emptyQuery = () => ({ keyword: '', order_status: '', fulfillment_status: '', production_confirm_status: '', stage: '', page: 1, per_page: 10 })

export default {
  mixins: [salesRulesMixin, createTabRefreshMixin(function () {
    if (!this.loading) this.load()
  })],
  data: () => ({
    loading: false,
    rows: [],
    total: 0,
    stageCounts: {},
    selected: null,
    summaryVisible: false,
    loadSequence: 0,
    query: emptyQuery()
  }),
  computed: {
    // 草稿由唯一的订单状态驱动，避免草稿页签残留隐藏的 stage 条件。
    activeTab() {
      const { order_status, fulfillment_status, stage } = this.query
      if (order_status === 'draft') return 'draft'
      if (stage) return stage
      return order_status === 'confirmed' && ['pending', 'partial'].includes(fulfillment_status) ? fulfillment_status : ''
    },
    tabs() {
      return TABS.map(tab => ({ ...tab, count: this.stageCounts[tab.countKey] || 0 }))
    },
    currentTabLabel() {
      const tab = TABS.find(item => item.value === this.activeTab)
      return tab ? tab.label : '全部'
    },
    currentTabCount() {
      return this.total
    }
  },
  created() {
    this.query.keyword = routeSearchKeyword(this.$route)
    this.load()
  },
  methods: {
    salesOrderOriginalNo,
    async load() {
      const sequence = ++this.loadSequence
      this.loading = true
      try {
        const { data } = await listSalesOrders({ ...this.query })
        if (sequence !== this.loadSequence) return
        this.rows = data.data || []
        this.total = data.total || 0
        this.stageCounts = data.stage_counts || this.stageCounts
        if (this.selected) this.selected = this.rows.find(item => item.id === this.selected.id) || this.selected
      } catch (error) {
        if (sequence !== this.loadSequence) return
        this.rows = []
        this.total = 0
        this.stageCounts = {}
        this.$message.error(error.userMessage || '销售订单加载失败，请重试')
      } finally {
        if (sequence === this.loadSequence) this.loading = false
      }
    },
    reload() {
      this.query.page = 1
      this.load()
    },
    reset() {
      this.query = emptyQuery()
      this.load()
    },
    switchTab(tab) {
      this.query.order_status = tab === 'draft' ? 'draft' : (['pending_production', 'pending', 'partial'].includes(tab) ? 'confirmed' : '')
      this.query.production_confirm_status = ''
      this.query.fulfillment_status = ['pending', 'partial', 'fulfilled'].includes(tab) ? tab : ''
      // 待生产确认还包含受阻单，已交付还包含已完结单，沿用服务端复合条件。
      this.query.stage = ['pending_production', 'fulfilled'].includes(tab) ? tab : ''
      this.reload()
    },
    changeOrderStatus() {
      this.query.stage = ''
      this.query.fulfillment_status = ''
      this.query.production_confirm_status = ''
      this.reload()
    },
    changeProgressFilter(field) {
      if (this.query.order_status === 'draft') this.query.order_status = ''
      const stageField = { pending_production: 'production_confirm_status', fulfilled: 'fulfillment_status' }
      if (stageField[this.query.stage] === field) this.query.stage = ''
      this.reload()
    },
    openSummary(row) {
      this.selected = row
      this.summaryVisible = true
    },
    openProductionConfirmation(row) {
      this.summaryVisible = false
      this.$router.push(`/sales/orders/${row.id}/production-confirmation`)
    },
    canEdit(row) {
      if (row.is_legacy_history) return false
      const actions = row.allowed_actions || {}
      return !!(actions.edit_draft || actions.edit)
    },
    editLabel(row) {
      const actions = row.allowed_actions || {}
      if (row.order_status !== 'confirmed') return '编辑'
      return actions.production_released ? '申请修改' : '编辑'
    },
    // 订单所处阶段：用于让销售一眼看出“现在能不能随便改”。
    stageOf(row) {
      if (row.is_legacy_history) return { label: '历史订单', type: 'info', hint: '旧系统历史记录' }
      const actions = row.allowed_actions || {}
      if (row.order_status === 'draft') return { label: '草稿', type: 'info', hint: '可随意修改' }
      if (row.order_status === 'cancelled') return { label: '已取消', type: 'danger', hint: row.cancellation?.finance_status === 'pending' ? '资金待处理' : '资金已结清' }
      if (row.order_status === 'closed') return { label: '已完成', type: 'success', hint: '已收齐款并全部发出' }
      if (row.order_status !== 'confirmed') return { label: statusText(row.order_status), type: 'info', hint: '' }
      if (row.short_closed_at) return { label: '已短交', type: 'warning', hint: '剩余未发已关闭，待收款/退款后完成' }
      if (actions.production_released) return { label: '已生产确认', type: 'warning', hint: '受影响主、子工单已有实际工时须审核，金额与结算条件按财务规则审核' }
      if (['pending', 'blocked'].includes(row.production_confirm_status)) return { label: '核实期', type: 'success', hint: '待生产确认，金额修改需财务审核' }
      if (row.production_confirm_status === 'not_required') return { label: '已确认', type: 'success', hint: '无需生产确认' }
      return { label: '待开工', type: 'success', hint: '开工及安排发货前，金额修改需财务审核' }
    },
    nextStep(row) {
      if (row.is_legacy_history) return '旧系统历史记录；未完成工单需核对后接续'
      const actions = row.allowed_actions || {}
      if (row.order_status === 'draft') return '请核对订单信息，无误后点击“确认订单”。草稿可随意修改。'
      if (row.order_status === 'cancelled') return [row.cancellation?.production_pending ? `${row.cancellation.production_pending}个编号待实际接单人处置` : '生产处置已办结', row.cancellation?.finance_status === 'pending' ? '资金待财务处理' : '资金已结清'].join('；') + '。'
      if (row.order_status !== 'confirmed') return '该订单已结束，无需处理。'
      if (row.short_closed_at) return '订单已短交关闭，剩余未发不再发货；应收已按实发金额调整，收齐款或办完退款后自动完成。'
      if (actions.production_released) return '受影响主、子工单均未开工时免生产审核；已有实际工时的修改须审核，正式生效后由接单人处理原工单。金额及结算条件按财务规则审核。'
      if (['pending', 'blocked'].includes(row.production_confirm_status)) {
        return actions.production_confirmation
          ? '订单已确认生效，尚未生成工单。你可直接点击“生产确认”核对备货并下达工单，也可等待生产端处理。'
          : '订单已确认生效，已流转至生产端（生产主管 / 技术）进行生产确认与排产。'
      }
      if (row.production_confirm_status === 'not_required') return '该订单无需生产确认。'
      return '修改按受影响主、子工单实际工时及财务影响判断审核；影响生产和交付的修改生效后，按受影响商品重新确认备货。'
    },
    async confirmOrder(row) {
      if (!await checkPlatformPaymentBeforeConfirm(this, row, location => this.$router.push(location))) return
      // 一步确认：服务端先检查、通过后立即确认；未通过不改状态。确认订单不会生成工单。
      try {
        await this.$confirm('确认后将锁定单位换算与资金条款，订单进入核实期：此时不会生成工单，金额及结算条件修改需财务审核，其他修改按实际影响处理。系统会先自动检查，是否继续？', '确认订单', { type: 'warning' })
      } catch {
        return
      }
      const response = await confirmSalesOrder(row.id)
      const result = response.data && response.data.data ? response.data.data : response.data
      if (result.passed && !(result.checks || []).some(check => check.status === 'blocked')) {
        this.$message.success(result.message || '订单已确认，可直接进行生产确认，或等待生产端核对排产。')
        await this.load()
        return
      }
      const blocked = (result.checks || []).find(check => check.status === 'blocked')
      const canEdit = this.canEdit(row) && result.can_edit === true
      try {
        await this.$alert(this.precheckMessage(result), '订单暂不能确认', { confirmButtonText: canEdit ? '返回编辑' : '关闭' })
      } catch {
        return
      }
      if (canEdit && !this._isDestroyed) {
        this.$router.push({ path: `/sales/orders/${row.id}/edit`, query: blocked?.field ? { focus: blocked.field } : {} })
      }
    },
    precheckMessage(result) {
      const h = this.$createElement
      const items = (result.checks || []).map(check => h('li', { class: check.status }, [
        h('b', check.status === 'passed' ? '通过' : '阻塞'), ` ${check.message}`
      ]))
      if (!items.length) items.push(h('li', { class: 'blocked' }, '服务端未返回逐项检查结果，请勿进入下一阶段。'))
      return h('div', [h('p', result.message || '确认前检查未通过'), h('ul', { class: 'sales-precheck-list' }, items)])
    },
    moreActions(row) {
      const actions = []
      if (!row.is_legacy_history && row.allowed_actions && row.allowed_actions.delete_draft) actions.push({ command: 'delete-draft', label: '删除草稿' })
      if (row.order_status === 'confirmed') actions.push({ command: 'logs', label: '日志与版本' })
      actions.push({ command: 'summary', label: '处理建议' })
      return actions
    },
    async handleCommand(cmd, row) {
      if (cmd === 'summary') this.openSummary(row)
      if (cmd === 'logs') this.$router.push(`/sales/orders/${row.id}/detail?tab=logs`)
      if (cmd === 'delete-draft') {
        await this.$confirm('删除后草稿及其订单行将不能恢复，附件绑定会保留审计记录。确认删除？', '删除销售订单草稿', { type: 'warning' })
        await deleteSalesOrderDraft(row.id)
        this.$message.success('销售订单草稿已删除')
        if (this.selected && this.selected.id === row.id) this.selected = null
        await this.load()
      }
    },
    salesMoney,
    statusText,
    orderStatusText,
    orderStatusTag,
    statusTag,
    shipmentStatusText,
    productionText(value) { return ({ pending: '待生产确认', blocked: '受阻', confirmed: '已确认', not_required: '无需确认' })[value] || value || '-' },
    productionTag(value) { return ({ pending: 'warning', blocked: 'danger', confirmed: 'success', not_required: 'info' })[value] || 'info' },
    fulfillmentStatusText(value) { return ({ pending: '待交付', partial: '部分交付', fulfilled: '已交付', cancelled: '已取消' })[value] || value || '-' },
    fulfillmentStatusTag(value) { return ({ pending: 'warning', partial: 'warning', fulfilled: 'success', cancelled: 'danger' })[value] || 'info' },
    dateOnly(v) {
      return v ? erpDateTime(v, 10) : '-'
    }
  }
}
</script>

<style scoped>
.sales-order-page { min-height: calc(100vh - 52px); padding: 16px 20px 30px; background: #f5f7fa; color: #1f2937; box-sizing: border-box; }

/* 页面头部 */
.page-head { display: flex; justify-content: space-between; align-items: center; gap: 12px; flex-wrap: wrap; padding: 16px 20px; background: #fff; border: 1px solid #e2e8f0; border-radius: 8px; margin-bottom: 14px; box-shadow: 0 1px 3px rgba(0, 0, 0, 0.03); }
.head-left { display: flex; align-items: center; gap: 12px; }
.head-icon { width: 38px; height: 38px; border-radius: 8px; background: #f0fdf4; color: #008b4b; display: flex; align-items: center; justify-content: center; font-size: 20px; flex-shrink: 0; }
.head-title-wrap { display: flex; flex-direction: column; }
.title-row { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; }
.page-title { margin: 0; font-size: 18px; font-weight: 700; color: #0f172a; }
.head-tag { border-radius: 4px; font-weight: 500; }
.head-actions { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; min-width: 0; }
.btn-refresh { border-color: #cbd5e1 !important; color: #475569 !important; }
.btn-refresh:hover { border-color: #008b4b !important; color: #008b4b !important; }
.btn-theme-create, .btn-theme-search { background: #008b4b !important; border-color: #008b4b !important; color: #fff !important; font-weight: 500; }
.btn-theme-create:hover, .btn-theme-search:hover { background: #00763f !important; border-color: #00763f !important; }
.btn-theme-reset { background: #fff !important; border: 1px solid #dcdfe6 !important; color: #4b5563 !important; }
.btn-theme-reset:hover { border-color: #008b4b !important; color: #008b4b !important; }

/* 页面提示条 */
.erp-page-tip { display: flex; align-items: flex-start; gap: 8px; padding: 9px 14px; background: #f0fdf4; border: 1px solid #bbf7d0; border-radius: 6px; color: #00763f; font-size: 13px; line-height: 1.5; margin-bottom: 14px; }
.erp-page-tip i { font-size: 15px; color: #008b4b; flex-shrink: 0; margin-top: 2px; }

/* 主卡片 */
.table-container-card { background: #fff; border: 1px solid #e5e7eb; border-radius: 8px; box-shadow: 0 1px 3px rgba(0, 0, 0, 0.03); overflow: hidden; box-sizing: border-box; }
.status-tabs { display: flex; gap: 6px; padding: 10px 18px 0; border-bottom: 1px solid #edf1f5; flex-wrap: wrap; }
.tab-item { display: inline-flex; align-items: center; gap: 6px; height: 36px; padding: 0 14px; border: 0; border-bottom: 2px solid transparent; background: transparent; color: #475569; font-size: 13px; cursor: pointer; }
.tab-item:hover { color: #008b4b; }
.tab-item.active { color: #008b4b; border-bottom-color: #008b4b; font-weight: 600; }
.tab-badge { min-width: 20px; padding: 0 6px; height: 18px; line-height: 18px; border-radius: 9px; background: #eef2f6; color: #64748b; font-size: 12px; text-align: center; }
.tab-item.active .tab-badge { background: #dcfce7; color: #00763f; }

.filter-toolbar { display: flex; align-items: center; justify-content: space-between; padding: 12px 18px; background: #fafbfc; border-bottom: 1px solid #edf1f5; flex-wrap: wrap; gap: 12px; }
.filter-fields {
  display: flex;
  align-items: center;
  min-width: 0;
  max-width: 100%;
  gap: 12px;
  flex-wrap: wrap;
}
.filter-input-search { width: 280px; }
.filter-select { width: 140px; }
.filter-buttons {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  min-width: 0;
  margin-left: auto;
}
.filter-buttons .el-button + .el-button {
  margin-left: 0;
}

.table-body {
  min-width: 0;
  overflow-x: auto;
  padding: 0;
}
.order-data-table ::v-deep th { background: #f8fafc !important; color: #374151 !important; font-weight: 600; height: 40px; }
.table-body .el-pagination {
  display: flex;
  flex-wrap: wrap;
  justify-content: flex-end;
  row-gap: 6px;
  min-width: 0;
  padding: 14px 18px;
}
.muted { display: block; color: #8b96a5; font-size: 11px; line-height: 1.4; }
.order-data-table ::v-deep .cell {
  padding: 0 6px;
  line-height: 20px;
  overflow-wrap: anywhere;
}
.order-data-table ::v-deep th.el-table__cell {
  height: 48px;
}
.order-data-table ::v-deep .el-table__fixed-right {
  background: #fff;
}
.order-data-table ::v-deep .el-table__empty-block {
  position: sticky;
  left: 0;
  max-width: 100%;
}
.order-data-table .muted {
  color: #64748b;
  font-size: 12px;
}
.order-no-link,
.order-data-table .el-button--text {
  color: #008b4b;
  padding: 3px 0;
  white-space: normal;
  overflow-wrap: anywhere;
}
.order-no-link {
  font-weight: 600;
  max-width: 100%;
  text-align: left;
}
.order-amount,
.stage-label,
.delivery-date {
  display: block;
  font-size: 12px;
  font-variant-numeric: tabular-nums;
}
.stage-label {
  color: #475569;
}
.delivery-date {
  font-weight: 600;
}
.order-actions {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: center;
  min-width: 0;
  box-sizing: border-box;
  gap: 4px 10px;
}
.order-actions .el-button {
  margin: 0;
  font-size: 12px;
  white-space: nowrap;
}
.more-link {
  color: #008b4b;
  font-size: 12px;
  cursor: pointer;
  white-space: nowrap;
}

/* 概要弹窗 */
.dialog-footer {
  display: flex;
  flex-wrap: wrap;
  justify-content: flex-end;
  min-width: 0;
  box-sizing: border-box;
  gap: 10px;
}
.dialog-footer .el-button {
  margin: 0;
}
.summary-title { display: flex; align-items: center; gap: 10px; margin-bottom: 10px; }
.summary-title h3 { margin: 0; font-size: 17px; }
.summary-next { display: flex; gap: 8px; padding: 9px 12px; background: #f0fdf4; border: 1px solid #bbf7d0; border-radius: 6px; color: #00763f; font-size: 13px; line-height: 1.5; }
.summary-next i { color: #008b4b; margin-top: 2px; }
.summary-body dl { display: grid; grid-template-columns: 80px 1fr; gap: 10px 8px; margin: 14px 0 0; }
.summary-body dt { color: #718096; }
.summary-body dd { margin: 0; color: #1f2937; }

@media (min-width: 901px) and (max-width: 1100px) {
  .sales-order-page { padding: 12px; }
  .status-tabs,
  .filter-toolbar {
    padding-left: 12px;
    padding-right: 12px;
  }
  .tab-item {
    padding: 0 8px;
    white-space: nowrap;
  }
  .filter-fields {
    flex: 1 1 640px;
    gap: 8px;
  }
  .filter-input-search {
    flex: 1 1 242px;
    min-width: 0;
  }
  .filter-select { width: 116px; }
}

/* 响应式：900px 以下工具栏纵向排列，600px 以下弹窗与页边距收窄 */
@media (max-width: 900px) {
  .sales-order-page { padding: 12px; }
  .filter-input-search, .filter-select { width: 100%; }
  .filter-fields { width: 100%; }
  .filter-buttons { width: 100%; }
  .table-body .el-pagination { text-align: center; overflow-x: auto; }
}
@media (max-width: 600px) {
  .page-head { padding: 12px; }
  .status-tabs { padding: 8px 8px 0; }
  .tab-item { padding: 0 10px; }
}
</style>
<style>
.order-summary-dialog { max-width: 94vw; }
@media (max-width: 600px) { .order-summary-dialog { width: 94vw !important; } }
</style>
