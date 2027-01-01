<template>
  <div class="customer-page">
    <header class="page-head">
      <span class="page-icon"><i class="el-icon-user" /></span>
      <h1>{{ currentMenuTitle() || '客户管理' }}</h1>
      <div class="head-actions">
        <crm-list-view-controls ref="views" resource="customers" title="客户" :configuration="viewConfiguration" :filters="query" :column-groups="columnGroups" :filter-options="viewFilterOptions" @apply="applyView" />
        <el-button v-if="!$can || $can('sales.customer.create')" size="small" type="success" icon="el-icon-plus" @click="openCreate">新增客户</el-button>
      </div>
    </header>

    <el-tabs v-model="query.tab" class="customer-tabs" @tab-click="search">
      <el-tab-pane :label="`我负责的 ${tabs.mine === undefined ? '' : tabs.mine}`" name="mine" />
      <el-tab-pane :label="`我协作的 ${tabs.collab === undefined ? '' : tabs.collab}`" name="collab" />
      <el-tab-pane :label="`全部可见 ${tabs.all === undefined ? '' : tabs.all}`" name="all" />
    </el-tabs>

    <section class="filter-card">
      <el-input v-model.trim="query.keyword" size="small" clearable placeholder="客户名称 / 编码 / 联系人 / 电话" class="kw" @keyup.enter.native="search" />
      <label>行业
        <el-select v-model="query.industry" size="small" clearable filterable allow-create placeholder="全部" @change="search">
          <el-option v-for="item in profileOptions.industry" :key="item" :label="item" :value="item" />
        </el-select>
      </label>
      <label>客户等级
        <el-select v-model="query.customer_grade" size="small" clearable filterable allow-create placeholder="全部" @change="search">
          <el-option v-for="item in profileOptions.customer_grade" :key="item" :label="item" :value="item" />
        </el-select>
      </label>
      <label>负责销售
        <el-select v-model="query.owner_name" size="small" clearable filterable placeholder="全部" @change="search">
          <el-option v-for="name in ownerOptions" :key="name" :label="name" :value="name" />
        </el-select>
      </label>
      <label>状态
        <el-select v-model="query.status" size="small" clearable placeholder="全部" @change="search">
          <el-option label="启用" value="enabled" />
          <el-option label="潜在" value="potential" />
          <el-option label="停用" value="disabled" />
          <el-option label="黑名单" value="blacklisted" />
        </el-select>
      </label>
      <label>维系客户池
        <el-select v-model="query.customer_pool" size="small" clearable filterable placeholder="全部客户池" @change="search">
          <el-option v-for="name in pools" :key="name" :value="name" :label="name" />
        </el-select>
      </label>
      <div class="filter-actions">
        <el-button size="small" type="success" icon="el-icon-search" @click="search">查询</el-button>
        <el-button size="small" icon="el-icon-refresh" @click="reset">重置</el-button>
      </div>
    </section>

    <section ref="tableCard" class="table-card">
      <el-table :key="viewTableKey" v-loading="loading && rows.length > 0" class="customer-table" :span-method="viewGroupSpan" :data="rows" size="small" row-key="id" @expand-change="handleExpandChange">
        <el-table-column v-if="canExpand" type="expand" width="36"><template slot-scope="{row}"><crm-customer-list-expansion :customer-id="row.id" :base-currency="crmCatalog.base_currency" @open="openExpanded" /></template></el-table-column>
        <el-table-column v-if="viewConfiguration.group_by" prop="__view_group" :label="groupTitle" min-width="104"><template slot-scope="{row}">{{ groupValue(row) }}</template></el-table-column>
        <el-table-column v-for="group in tableColumns" :key="group.key" :label="group.label" :min-width="group.width" :align="group.align">
          <template slot-scope="{row}">
            <div :class="{ 'customer-grid': group.compact }">
              <div v-for="column in group.columns" :key="column.key" class="customer-value">
                <small v-if="group.compact" class="field-label">{{ column.label }}</small>
                <template v-if="column.key === 'identity'">
                  <el-button v-if="hasField('customer_name')" type="text" class="name-link" @click="openDetail(row)">{{ row.customer_name }}</el-button><small v-if="hasField('customer_code') || hasField('company_background')" class="cell-sub">{{ [hasField('customer_code') ? row.customer_code : '',hasField('company_background') ? (row.company_background || '未填写背景') : ''].filter(Boolean).join(' · ') }}</small>
                </template>
                <template v-else-if="column.key === 'profile'">
                  <b>{{ [hasField('customer_kind') ? (row.customer_kind === 'enterprise' ? '企业' : '个人') : '',hasField('customer_grade') ? (row.customer_grade || '未填写') : ''].filter(Boolean).join(' · ') }}</b><small v-if="hasField('industry')" class="cell-sub">{{ row.industry || '未填写' }}</small>
                </template>
                <template v-else-if="column.key === 'business'">
                  <b v-if="hasField('purchasing_power')">{{ row.purchasing_power || '未填写' }}</b><small v-if="hasField('business_lines')" class="cell-sub">{{ (row.business_lines || []).join('、') || '未填写' }}</small>
                </template>
                <template v-else-if="column.key === 'contact'">
                  <b>{{ defaultContact(row).contact_name || row.contact_name || '—' }}<span v-if="defaultContact(row).position" class="muted">（{{ defaultContact(row).position }}）</span></b><small class="cell-sub">{{ maskPhone(defaultContact(row).mobile || defaultContact(row).phone || row.contact_phone) }}</small>
                </template>
                <template v-else-if="column.key === 'owner'">
                  <b>{{ row.owner_name || '暂无' }}</b>
                  <small v-if="row.owner_department_name" class="cell-sub">{{ row.owner_department_name }}</small>
                  <small v-else-if="!row.owner_name" class="cell-sub">{{ row.abilities && row.abilities.select === false ? '由接收线索的销售负责' : '首次使用自动归属' }}</small>
                </template>
                <template v-else-if="column.key === 'deal'">
                  <el-button v-if="row.money_abilities && row.money_abilities.view_amounts && row.money_abilities.view_orders" type="text" size="mini" class="amount-link" @click="openOrders(row)"><span v-for="item in (row.money_summary && row.money_summary.currencies) || []" :key="item.currency" class="amount-line" :title="item.verification_count ? '含待核实订单' : ''">{{ orderMoney(item.deal_amount,item.currency) }}</span><span v-if="!row.money_summary">—</span><span v-else-if="!row.money_summary.currencies.length">无生效订单</span></el-button><template v-else-if="row.money_abilities && row.money_abilities.view_amounts"><span v-for="item in (row.money_summary && row.money_summary.currencies) || []" :key="item.currency" class="amount-line">{{ orderMoney(item.deal_amount,item.currency) }}</span><span v-if="!row.money_summary">—</span><span v-else-if="!row.money_summary.currencies.length">无生效订单</span></template><span v-else class="muted">—</span>
                </template>
                <template v-else-if="column.key === 'open_opportunity_count'">
                  <el-button v-if="row.opportunity_summary" type="text" size="mini" @click="openOpportunities(row)">{{ row.opportunity_summary.open_count }}</el-button><span v-else>—</span>
                </template>
                <template v-else-if="column.key === 'expected_amounts'">
                  <el-button v-if="row.opportunity_summary" type="text" class="amount-link" @click="openOpportunities(row)"><span v-for="item in row.opportunity_summary.currencies || []" :key="item.currency" class="amount-line">{{ orderMoney(item.expected_amount,item.currency) }}</span><span v-if="!(row.opportunity_summary.currencies || []).length">无进行中商机</span></el-button><span v-else>—</span>
                </template>
                <template v-else-if="column.key === 'pools'">
                  <crm-progress-controls scope="customer" :subject="row" :metadata="crmCatalog" @changed="load" @refresh="load" />
                </template>
                <template v-else-if="column.key === 'schedule'">
                  <b v-if="hasField('last_contact_at')">{{ date(row.last_contact_at) }}</b><small v-if="hasField('next_contact_at')" :class="['cell-sub',overdue(row) ? 'red' : '']">{{ row.next_contact_at ? date(row.next_contact_at) + (overdue(row) ? ' 已逾期' : '') : '—' }}</small>
                </template>
                <template v-else-if="column.key === 'status'">
                  <span :class="['status-dot',row.status]" />{{ statusText(row.status) }}
                </template>
                <template v-else>
                  {{ extraValue(row,column.key) }}
                </template>
              </div>
            </div>
          </template>
        </el-table-column>
        <el-table-column label="操作" width="170" align="center" class-name="customer-actions">
          <template slot-scope="{row}">
            <el-button type="text" size="mini" icon="el-icon-view" @click="openDetail(row)">查看</el-button>
            <el-button v-if="row.abilities && row.abilities.follow && (!$can || $can('crm.lead.follow'))" type="text" size="mini" icon="el-icon-chat-line-round" @click="openFollowup(row)">跟进</el-button>
            <el-button v-if="row.abilities && row.abilities.edit" type="text" size="mini" icon="el-icon-edit" @click="openEdit(row)">编辑</el-button>
          </template>
        </el-table-column>
        <template slot="empty">
          <div class="empty" role="status">
            <template v-if="loading">
              <i class="el-icon-loading" />
              <span>正在加载客户</span>
            </template>
            <span v-else-if="loadFailed">客户列表加载失败</span>
            <template v-else>
              <i class="el-icon-office-building" />
              <b>{{ query.tab === 'mine' ? '暂无你负责的客户' : query.tab === 'collab' ? '暂无协作客户' : '暂无可见客户' }}</b>
            </template>
          </div>
        </template>
      </el-table>
      <footer class="pager">
        <span>共 {{ total }} 位客户</span>
        <el-pagination background layout="sizes, prev, pager, next, jumper" :current-page="query.page" :page-size="query.per_page"
                       :page-sizes="[10, 20, 50, 100]" :total="total" @size-change="changeSize" @current-change="changePage" />
      </footer>
    </section>

    <entity-detail-dialog-host entity="lead" ref="leadDetail" @changed="load" />
    <entity-detail-dialog-host entity="opportunity" ref="opportunityDetail" @changed="load" />
    <customer-drawer ref="customerDrawer" @saved="handleCustomerSaved" />
    <entity-detail-dialog-host entity="customer" ref="detail" @edit="openEdit" @changed="load" />
  </div>
</template>

<script>
import { createTabRefreshMixin } from '@/mixins/tabRefresh'
import cachedPageRoute from '@/utils/cachedPageRoute'
import EntityDetailDialogHost from '@/components/common/EntityDetailDialogHost.vue'
import CrmProgressControls from '@/components/crm/CrmProgressControls.vue'
import { formatMoney as displayMoney } from '../../../utils/money.js'
import { listSalesCustomers } from '@/api/erp/sales'
import { customerProfileOptions, loadCustomerCatalog } from '@/utils/customerProfileOptions'
import { poolNames } from '@/utils/crmProgress'
import CustomerDrawer from '@/components/sales/CustomerDrawer.vue'

import CrmListViewControls from '@/components/crm/CrmListViewControls.vue'
import CrmCustomerListExpansion from '@/components/crm/CrmCustomerListExpansion.vue'


import { customerColumnGroups, orderedColumnGroups, listViewQuery, listViewGroupSpan, responsiveListColumns } from '@/components/crm/listViewColumns'

const blankQuery = (perPage = 10, tab = 'mine') => ({ tab, keyword: '', industry: '', customer_grade: '', owner_name: '', status: '', customer_pool: '', page: 1, per_page: perPage })
const columnWidths = {
  identity: 134, profile: 90, business: 87, contact: 92, owner: 68,
  deal: 85, open_opportunity_count: 90, expected_amounts: 104, pools: 104,
  schedule: 96, status: 62
}

export default {
  inject: ['currentMenuTitle'],
  name: 'SalesCustomerList',
  mixins: [cachedPageRoute, responsiveListColumns, createTabRefreshMixin(function () {
    this.loadOptions()
    if (!this.loading) this.load({ preserveView: true })
  })],
  components: { EntityDetailDialogHost, CrmProgressControls, CustomerDrawer, CrmListViewControls, CrmCustomerListExpansion },
  data: () => ({
    columnGroups: customerColumnGroups,
    viewConfiguration: { columns: customerColumnGroups.filter(group => !['open_opportunity_count','expected_amounts','region','credit_code','first_source','customer_tags','remark'].includes(group.key)).flatMap(group => group.fields), filters: {}, sort: { field: '', direction: 'desc' }, group_by: '' },
    sequence: 0,
    tableRevision: 0,
    expandedCustomerRows: [],
    rows: [],
    total: 0,
    tabs: {},
    ownerOptions: [],
    loading: true,
    loadFailed: false,
    crmCatalog: {},
    catalogSequence: 0,
    query: blankQuery()
  }),
  async mounted() {
    const configuration = await this.$refs.views.initialize()
    if (this._isDestroyed) return
    // 初始化期间点击页签或查询产生的请求优先于异步恢复的视图。
    if (!this.sequence) {
      if (configuration) this.applyView(configuration, false)
      this.readRouteQuery()
      this.load({ initial: !Object.prototype.hasOwnProperty.call(this.pageRoute.query, 'tab') })
    }
    this.loadOptions()
  },
  beforeDestroy() {
    this.sequence += 1
    this.catalogSequence += 1
  },
  watch: {
    viewTableKey() { this.expandedCustomerRows = [] }
  },
  computed: {
    profileOptions() { return this.crmCatalog.customer_profile_options || customerProfileOptions() },
    pools() { return poolNames(this.crmCatalog, 'customer', this.query.customer_pool) },
    viewColumns() { return orderedColumnGroups(this.viewConfiguration.columns,this.columnGroups) },
    tableColumns() {
      const reserved = 170 + (this.canExpand ? 36 : 0) + (this.viewConfiguration.group_by ? 104 : 0)
      return this.fitColumns('客户资料', columnWidths, reserved, ['deal', 'open_opportunity_count', 'expected_amounts'])
    },
    viewTableKey() { return this.viewConfiguration.columns.join(',') + ':' + this.viewConfiguration.group_by + ':' + this.tableRevision },
    canExpand() { return !this.$can || this.$can('crm.lead.view') || this.$can('crm.opportunity.view') },
    groupTitle() { const field = ((this.$refs.views && this.$refs.views.metadata.group_fields) || []).find(field => field.key === this.viewConfiguration.group_by); return field ? field.label : '分组' },
    viewFilterOptions() { return { tab: { mine: '我负责的', collab: '我协作的', all: '全部可见' }, status: { enabled: '启用', potential: '潜在', disabled: '停用', blacklisted: '黑名单' } } }
  },
  methods: {
    async loadOptions() {
      const sequence = ++this.catalogSequence
      try {
        const catalog = await loadCustomerCatalog({ optionalRules: true })
        if (sequence === this.catalogSequence) this.crmCatalog = catalog
      } catch (error) {
        if (sequence !== this.catalogSequence) return
        this.crmCatalog = {}
        this.$message.error(error.userMessage || '客户属性与客户池加载失败')
      }
    },
    // 仅在按 fullPath 新建实例时应用入口参数，避免回切触发 load 清空展开行。
    readRouteQuery() {
      const route = this.pageRoute.query
      if (!Object.keys(route).length) return
      const query = blankQuery(10, 'all')
      Object.keys(query).forEach(key => { if (typeof route[key] === 'string') query[key] = route[key] })
      query.page = Math.max(1, Number.parseInt(query.page, 10) || 1)
      query.per_page = [10,20,50,100].includes(Number(query.per_page)) ? Number(query.per_page) : 10
      if (!['mine', 'collab', 'all'].includes(query.tab)) query.tab = 'all'
      this.query = query
    },
    viewGroupSpan: listViewGroupSpan,
    handleExpandChange(row, expandedRows) { this.expandedCustomerRows = expandedRows },
    hasField(key) { return this.viewConfiguration.columns.includes(key) },
    applyView(configuration, reload = true) {
      this.viewConfiguration = configuration
      this.query = { ...blankQuery(this.query.per_page), ...configuration.filters, page: 1 }
      if (reload) this.load()
    },
    extraValue(row,key) {
      if (key === 'region') return [row.province,row.city,row.district].filter(Boolean).join(' / ') || '—'
      if (key === 'customer_tags') return (row.customer_tags || []).join('、') || '—'
      return row[key] || '—'
    },
    groupValue(row) { return this.viewConfiguration.group_by === 'status' ? this.statusText(row.status) : this.viewConfiguration.group_by === 'customer_kind' ? (row.customer_kind === 'enterprise' ? '企业' : '个人') : (row[this.viewConfiguration.group_by] || '未填写') },
    async openExpanded(tab,row,section) {
      const host = this.$refs[tab === 'opportunities' ? 'opportunityDetail' : 'leadDetail']
      await host.open(row.id)
      const detail = host.getCurrent()
      if (section === 'orders' && detail.visible && detail.opportunity.id === row.id && !detail.error && detail.canViewOrder) {
        detail.tab = 'orders'
        detail.loadOrders()
      }
    },
    async openOpportunities(row) {
      await this.$refs.detail.open(row.id,'leads')
      const detail = this.$refs.detail.getCurrent()
      if (detail.customerId === row.id) detail.openOpportunities()
    },
    orderMoney(value, currency) {
      if (value === null || value === undefined || value === '') return `${currency || '—'} 待核实`
      return `${currency === 'CNY' ? '¥' : (currency || '—') + ' '}${displayMoney(value)}`
    },
    async openFollowup(row) {
      await this.$refs.detail.open(row.id, 'followups')
      await this.$nextTick()
      const detail = this.$refs.detail.getCurrent()
      if (detail.customerId === row.id && detail.can('follow')) detail.openFollowup()
    },
    statusText(status) {
      return ({ enabled: '启用', potential: '潜在', disabled: '停用', blacklisted: '黑名单' })[status] || '—'
    },
    defaultContact(row) {
      return (row.contacts || []).find(item => item.is_default) || (row.contacts || [])[0] || {}
    },
    maskPhone(phone) {
      const value = String(phone || '').trim()
      return value.length >= 7 ? `${value.slice(0, 3)}****${value.slice(-4)}` : (value || '—')
    },
    date(value) {
      return value ? String(value).slice(0, 10) : '—'
    },
    overdue(row) {
      return !!row.next_contact_at && new Date(row.next_contact_at) < new Date(new Date().toDateString())
    },
    async load(options) {
      const sequence = ++this.sequence
      this.loading = true
      this.loadFailed = false
      try {
        const { data } = await listSalesCustomers({ ...this.query, ...listViewQuery(this.viewConfiguration) })
        if (sequence !== this.sequence) return
        if (options?.initial && this.query.tab === 'mine' && Number(data.tabs?.mine) === 0 && Number(data.tabs?.all) > 0) {
          this.tabs = data.tabs
          this.query.tab = 'all'
          this.query.page = 1
          return this.load()
        }
        // 回切时沿用表格实例，Element UI 会按 row-key 关联仍在当前页的展开行。
        if (!options?.preserveView) {
          this.tableRevision += 1
          this.expandedCustomerRows = []
        }
        this.rows = data.data || []
        this.total = data.total || 0
        this.tabs = data.tabs || {}
        this.ownerOptions = data.owner_options || []
      } catch (error) {
        if (sequence !== this.sequence) return
        this.loadFailed = true
        this.rows = []
        this.total = 0
        this.$message.error(error.userMessage || '客户列表加载失败')
      } finally {
        if (sequence === this.sequence) this.loading = false
      }
    },
    search() {
      this.query.page = 1
      this.load()
    },
    reset() {
      this.query = blankQuery(this.query.per_page, this.query.tab)
      this.load()
    },
    changePage(page) {
      this.query.page = page
      this.load()
    },
    changeSize(size) {
      this.query.per_page = size
      this.query.page = 1
      this.load()
    },
    openCreate() {
      this.$refs.customerDrawer.openCreate('individual')
    },
    openEdit(row) {
      if (!(row.abilities && row.abilities.edit)) return
      this.$refs.customerDrawer.openEdit(row.id)
    },
    openDetail(row) {
      this.$refs.detail.open(row.id)
    },
    openOrders(row) {
      this.$refs.detail.open(row.id, 'orders')
    },
    async handleCustomerSaved(customer) {
      await this.load()
      const detail = this.$refs.detail.getCurrent()
      if (customer && customer.id && detail.visible) detail.load(customer.id)
    }
  }
}
</script>

<style scoped>
.amount-link {
  padding: 0;
  color: #008b4b;
  line-height: 1.6;
  white-space: normal;
}
.amount-line {
  display: block;
  overflow-wrap: anywhere;
}
.pool-tag {
  margin: 2px 4px 2px 0;
}
.customer-page { min-height: calc(100vh - 52px); padding: 16px 20px; background: #f8fafc; box-sizing: border-box; display: flex; flex-direction: column; gap: 12px; min-width: 0; }
.page-head {
  display: flex;
  min-width: 0;
  align-items: center;
  flex-wrap: wrap;
  gap: 12px;
}
.page-icon { width: 40px; height: 40px; border-radius: 10px; background: #f0fdf4; color: #008b4b; display: grid; place-items: center; font-size: 20px; }
.page-head h1 { margin: 0; font-size: 20px; color: #1e293b; }
.head-actions {
  margin-left: auto;
  display: flex;
  min-width: 0;
  flex-wrap: wrap;
  gap: 10px;
}
.customer-tabs ::v-deep .el-tabs__header { margin: 0; }
.customer-tabs ::v-deep .el-tabs__item.is-active, .customer-tabs ::v-deep .el-tabs__item:hover { color: #008b4b; }
.customer-tabs ::v-deep .el-tabs__active-bar { background-color: #008b4b; }
.filter-card { display: flex; flex-wrap: wrap; align-items: center; gap: 12px; padding: 12px 16px; background: #fff; border: 1px solid #e2e8f0; border-radius: 8px; }
.filter-card .kw { width: 260px; }
.filter-card label { display: flex; align-items: center; gap: 6px; color: #475569; font-size: 13px; }
.filter-card label .el-select { width: 130px; }
.filter-actions {
  display: inline-flex;
  flex-wrap: nowrap;
  gap: 8px;
  flex-shrink: 0;
}
.filter-actions .el-button {
  margin: 0;
  white-space: nowrap;
  flex-shrink: 0;
}
.table-card { background: #fff; border: 1px solid #e2e8f0; border-radius: 8px; overflow: hidden; min-width: 0; }
.customer-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(min(142px, 100%), 1fr));
  gap: 12px;
  padding-block: 6px;
}
.customer-value {
  min-width: 0;
  overflow-wrap: anywhere;
}
.field-label {
  display: block;
  color: #64748b;
  font-size: 12px;
  margin-bottom: 3px;
}
.pager .el-pagination {
  display: flex;
  flex-wrap: wrap;
  justify-content: flex-end;
  min-width: 0;
  max-width: 100%;
  row-gap: 6px;
}
.table-card ::v-deep .el-table th.el-table__cell { background: #f8fafc; color: #475569; font-weight: 600; }
.customer-table ::v-deep .el-table__cell > .cell {
  padding: 0 6px;
  overflow-wrap: anywhere;
}
.customer-table ::v-deep .customer-actions > .cell {
  display: flex;
  align-items: center;
  justify-content: center;
  gap: 9px;
}
.customer-table ::v-deep .customer-actions .el-button {
  margin: 0;
  font-size: 12px;
}
.customer-table ::v-deep .crm-progress-controls,
.customer-table ::v-deep .crm-progress-controls .el-dropdown,
.amount-link {
  min-width: 0;
  max-width: 100%;
}
.customer-table ::v-deep .crm-progress-controls .el-tag,
.name-link {
  max-width: 100%;
  height: auto;
  white-space: normal;
  overflow-wrap: anywhere;
  line-height: 1.5;
  text-align: left;
}
.name-link {
  padding: 0;
  font-weight: 600;
  color: #008b4b;
}
.cell-sub { display: block; margin-top: 2px; color: #64748b; font-size: 12px; font-weight: 400; word-break: break-word; }
.cell-sub.red { color: #dc2626; }
.muted { color: #94a3b8; font-weight: 400; }
.status-dot { display: inline-block; width: 6px; height: 6px; margin-right: 5px; border-radius: 50%; background: #9aa4af; }
.status-dot.enabled { background: #00a459; }
.status-dot.potential { background: #f19b26; }
.status-dot.blacklisted { background: #e23e45; }
.empty {
  padding: 40px 0;
  display: grid;
  justify-items: center;
  gap: 8px;
  color: #64748b;
  line-height: 1.5;
}
.empty .el-icon-loading {
  color: #008b4b;
}
.empty i { font-size: 32px; }
.pager { display: flex; justify-content: space-between; align-items: center; padding: 10px 16px; border-top: 1px solid #eef2f7; color: #475569; flex-wrap: wrap; gap: 10px; }
.pager ::v-deep .el-pagination.is-background .el-pager li:not(.disabled).active { background-color: #008b4b; }
</style>
