<template>
  <div class="crm-page">
    <header class="crm-head"><span class="crm-head-icon"><i class="el-icon-aim" /></span><h1>商机中心</h1><div class="crm-actions"><span class="crm-muted">{{ (metadata.current_user || {}).name }} / {{ (metadata.current_user || {}).department_name }}</span><crm-list-view-controls ref="views" resource="opportunities" title="商机" :configuration="viewConfiguration" :filters="viewFilters" :column-groups="columnGroups" :filter-options="viewFilterOptions" @apply="applyView" /><el-button v-if="abilities.create && canViewCustomers" type="success" size="small" icon="el-icon-plus" @click="$refs.form.open()">新建商机</el-button></div></header>
    <el-tabs v-model="query.tab" @tab-click="changeTab"><el-tab-pane v-for="item in tabs" :key="item.value" :name="item.value" :label="item.label + ' ' + (counts[item.value] || 0)" /></el-tabs>
    <el-alert v-if="error" :title="error" type="error" :closable="false" show-icon />
    <div class="crm-filters"><el-input v-model.trim="query.keyword" size="small" clearable placeholder="客户 / 商机名称" @keyup.enter.native="search" /><label>业务线<el-select v-model="query.business_line" clearable size="small" placeholder="全部" popper-class="crm-select-popper"><el-option v-for="item in metadata.business_lines || []" :key="item" :label="item" :value="item" /></el-select></label><label>客户池<el-select v-model="query.customer_pool" size="small" clearable popper-class="crm-select-popper" @change="search"><el-option v-for="item in pools" :key="item" :value="item" :label="item" /></el-select></label><label>商机状态<el-select v-model="query.status" size="small" clearable popper-class="crm-select-popper" @change="search"><el-option v-for="(label,key) in metadata.statuses || {}" :key="key" :value="key" :label="label" /></el-select></label><label>预计成交日期<el-date-picker v-model="dateRange" type="daterange" value-format="yyyy-MM-dd" size="small" start-placeholder="开始日期" end-placeholder="结束日期" popper-class="crm-date-popper" /></label><el-button size="small" type="success" @click="search">查询</el-button><el-button size="small" @click="reset">重置</el-button></div>
    <section class="crm-box"><div class="crm-inline"><b>{{ currentTabLabel }} · 阶段筛选</b><label class="crm-inline">所属部门<el-select v-model="query.department_legacy_id" clearable filterable size="small" placeholder="全部部门" popper-class="crm-select-popper" @change="departmentChanged"><el-option v-for="item in departmentOptions" :key="item.id" :value="item.id" :label="item.pathLabel">{{ item.branchPrefix }}{{ item.name }}</el-option></el-select></label><span class="crm-muted">进行中 {{ openCount }} 项<span v-for="item in expectedAmounts" :key="item.currency"> · 预计金额 {{ money(item.amount,item.currency) }}</span></span></div><div class="crm-opportunity-stages"><button v-for="item in stages" :key="item.value" type="button" class="crm-opportunity-stage" :class="{current:query.stage === item.value}" @click="selectStage(item.value)">{{ item.label }} <b>{{ stageCounts[item.value] || 0 }}</b></button></div></section>
    <section class="crm-card">
      <el-table :key="viewTableKey" v-loading="loading" class="opportunity-table" :span-method="viewGroupSpan" :data="rows" size="small">
        <el-table-column v-if="viewConfiguration.group_by" prop="__view_group" :label="groupTitle" min-width="100"><template slot-scope="{row}">{{ groupValue(row) }}</template></el-table-column>
        <el-table-column v-for="column in viewColumns" :key="column.key" :label="column.label" :min-width="columnWidths[column.key] || 100" :align="column.key === 'expected_amount' ? 'right' : 'left'">
          <template slot-scope="{row}">
            <template v-if="column.key === 'customer_name'"><el-button v-if="canViewCustomers" class="customer-link" type="text" size="mini" @click="$refs.customer.open(row.customer_id)">{{ row.customer_name }}</el-button><span v-else>{{ row.customer_name }}</span></template>
            <crm-progress-controls v-else-if="column.key === 'stage' || column.key === 'customer_pool'" scope="opportunity" :subject="row" :metadata="metadata" :show-stage="column.key === 'stage'" :show-pool="column.key === 'customer_pool'" @changed="load" @refresh="load" />
            <template v-else-if="column.key === 'expected_amount'">{{ money(row.expected_amount,row.currency) }}</template>
            <template v-else-if="column.key === 'expected_close_date'">{{ shortDate(row.expected_close_date) }}</template>
            <template v-else-if="column.key === 'last_contact_at' || column.key === 'next_contact_at'">{{ date(column.key === 'last_contact_at' ? (row.latest_followup_at || row.last_contact_at) : row[column.key]) }}<el-tooltip v-if="column.key === 'last_contact_at' && row.latest_followup_summary" :content="row.latest_followup_content || row.latest_followup_summary" placement="top"><div class="crm-followup-summary">{{ row.latest_followup_summary }}</div></el-tooltip></template>
            <template v-else>{{ row[column.key] || '—' }}</template>
          </template>
        </el-table-column>
        <el-table-column label="操作" width="112" fixed="right" align="center">
          <template slot-scope="{row}">
            <div class="opportunity-actions">
              <el-button type="text" size="mini" icon="el-icon-view" @click="$refs.detail.open(row.id)">查看</el-button>
              <el-button v-if="(row.abilities || {}).follow" type="text" size="mini" icon="el-icon-chat-line-round" @click="follow(row)">跟进</el-button>
            </div>
          </template>
        </el-table-column>
      </el-table>
      <footer class="crm-pager"><el-pagination background layout="total, sizes, prev, pager, next, jumper" :total="total" :current-page.sync="query.page" :page-size.sync="query.per_page" :page-sizes="[10,20,50]" @size-change="search" @current-change="load" /></footer>
    </section>
    <crm-opportunity-form-dialog ref="form" @saved="saved" /><entity-detail-dialog-host entity="opportunity" ref="detail" @changed="load" /><crm-followup-dialog ref="follow" @saved="load" /><entity-detail-dialog-host entity="customer" ref="customer" />
  </div>
</template>
<script>
import { createTabRefreshMixin } from '@/mixins/tabRefresh'
import cachedPageRoute from '@/utils/cachedPageRoute'
import EntityDetailDialogHost from '@/components/common/EntityDetailDialogHost.vue'
import { poolNames, stageOptions, stageLabel } from '@/utils/crmProgress'
import { crmDepartmentTree } from '@/utils/crmDepartmentTree'
import CrmProgressControls from '@/components/crm/CrmProgressControls.vue'
import { formatMoney as displayMoney } from '../../../utils/money.js'
import { getCrmOpportunityMetadata, listCrmOpportunities, crmDate, crmError } from '@/api/erp/crm'
import { erpDateTime } from '@/utils/dateTime'
import CrmOpportunityFormDialog from '@/components/crm/CrmOpportunityFormDialog.vue'

import CrmFollowupDialog from '@/components/crm/CrmFollowupDialog.vue'
import CrmListViewControls from '@/components/crm/CrmListViewControls.vue'
import { opportunityColumnGroups, orderedColumnGroups, listViewQuery, listViewGroupSpan } from '@/components/crm/listViewColumns'
import '@/styles/crm.css'
const blank = (perPage = 10, tab = 'all') => ({tab,keyword:'',business_line:'',customer_pool:'',status:'',stage:'',department_legacy_id:'',page:1,per_page:perPage})
export default {
  name:'CrmOpportunityList',
  mixins: [cachedPageRoute, createTabRefreshMixin(function () {
    if (this.sequence && !this.loading) this.load()
  })],
  components: { EntityDetailDialogHost, CrmProgressControls, CrmListViewControls, CrmOpportunityFormDialog, CrmFollowupDialog },
  data:() => ({
    columnWidths: {
      customer_name: 128, name: 130, business_line: 78, owner_name: 66, customer_pool: 96,
      stage: 104, expected_amount: 112, expected_close_date: 96, last_contact_at: 94, next_contact_at: 92
    },
    columnGroups: opportunityColumnGroups,
    viewConfiguration: { columns: opportunityColumnGroups.flatMap(group => group.fields), filters: {}, sort: { field: '', direction: 'desc' }, group_by: '' },
    metadata: {}, query: blank(), dateRange: [], rows: [], total: 0, counts: {}, stageCounts: {}, expectedAmounts: [], loading: false, error: '', sequence: 0
  }),
  computed:{
    pools() { return poolNames(this.metadata, 'opportunity', this.query.customer_pool) },
    stages() { return stageOptions(this.metadata, 'opportunity', this.query.department_legacy_id, this.query.stage) },
    departmentOptions() { return crmDepartmentTree((this.metadata.stage_template_departments || this.metadata.departments || []).map(item => ({ ...item, id: item.legacy_id || item.id, parent_id: item.parent_legacy_id || item.parent_id }))) },
    viewColumns() { return orderedColumnGroups(this.viewConfiguration.columns,this.columnGroups) },
    viewTableKey() { return this.viewConfiguration.columns.join(',') + ':' + this.viewConfiguration.group_by },
    viewFilters() { return { ...this.query, expected_close_from:(this.dateRange || [])[0] || '', expected_close_to:(this.dateRange || [])[1] || '' } },
    groupTitle() { const field = ((this.$refs.views && this.$refs.views.metadata.group_fields) || []).find(field => field.key === this.viewConfiguration.group_by); return field ? field.label : '分组' },
    viewFilterOptions() { return { tab: Object.fromEntries(this.tabs.map(item => [item.value,item.label])), stage: Object.fromEntries(this.stages.map(item => [item.value, item.label])), department_legacy_id: Object.fromEntries(this.departmentOptions.map(item => [item.id, item.pathLabel])) } },
    abilities() { return this.metadata.abilities || {} },
    canViewCustomers() { return this.$can(['sales.customer', 'sales.customer.view']) },
    tabs() { return [{value:'all',label:'全部商机'},{value:'mine',label:'我负责的'},{value:'delegated',label:'我代办的'},{value:'collaborating',label:'我协作的'},{value:'won',label:'已成交'},{value:'lost',label:'已丢单'}] },
    currentTabLabel() { return (this.tabs.find(item => item.value === this.query.tab) || this.tabs[0]).label },
    openCount() { return Object.values(this.stageCounts).reduce((sum,value) => sum + Number(value || 0),0) }
  },
  async created() {
    try {
      const {data} = await getCrmOpportunityMetadata()
      this.metadata = data.data || data
      await this.$nextTick()
      if (this._isDestroyed) return
      const configuration = await this.$refs.views.initialize()
      if (this._isDestroyed) return
      if (configuration) this.applyView(configuration, false)
      this.readRouteQuery()
      await this.load()
    } catch(error) { this.error = crmError(error,'商机中心加载失败') }
  },
  beforeDestroy() { this.sequence += 1 },
  methods:{
    // 业务参数变化会按 fullPath 新建实例，回切时不能再用地址覆盖手动筛选。
    readRouteQuery() {
      const route = this.pageRoute.query
      if (!Object.keys(route).length) return
      const query = blank(10)
      Object.keys(query).forEach(key => { if (typeof route[key] === 'string') query[key] = route[key] })
      query.page = Math.max(1, Number.parseInt(query.page, 10) || 1)
      query.per_page = [10,20,50].includes(Number(query.per_page)) ? Number(query.per_page) : 10
      query.department_legacy_id = Number(query.department_legacy_id) || ''
      if (!this.tabs.some(tab => tab.value === query.tab)) query.tab = 'all'
      this.query = query
      this.dateRange = route.expected_close_from || route.expected_close_to ? [route.expected_close_from || '', route.expected_close_to || ''] : []
    },
    viewGroupSpan: listViewGroupSpan,
    applyView(configuration, reload = true) {
      this.viewConfiguration = configuration
      const filters = { ...configuration.filters }
      this.dateRange = filters.expected_close_from || filters.expected_close_to ? [filters.expected_close_from || '',filters.expected_close_to || ''] : []
      delete filters.expected_close_from
      delete filters.expected_close_to
      this.query = { ...blank(this.query.per_page), ...filters, page: 1 }
      this.query.department_legacy_id = Number(this.query.department_legacy_id) || ''
      if (!this.tabs.some(item => item.value === this.query.tab)) this.query.tab = 'all'
      if (reload) this.load()
    },
    groupValue(row) { return this.viewConfiguration.group_by === 'stage' ? stageLabel(this.metadata, 'opportunity', row, row.stage, row.stage_label) : this.viewConfiguration.group_by === 'status' ? row.status_label : (row[this.viewConfiguration.group_by] || '未填写') },
    date:crmDate,
    shortDate(value) { return erpDateTime(value,10) || '—' },
    money(value,currency) { return value === null || value === undefined || value === '' ? '—' : `${currency || 'CNY'} ${displayMoney(value)}` },
    async load() {
      const sequence = ++this.sequence
      this.loading = true
      this.error = ''
      try {
        const {data} = await listCrmOpportunities({...this.query,...listViewQuery(this.viewConfiguration),expected_close_from:(this.dateRange || [])[0],expected_close_to:(this.dateRange || [])[1]})
        if (sequence !== this.sequence) return
        this.rows = data.data || []
        this.total = data.total || 0
        this.counts = data.tabs || {}
        this.stageCounts = data.stage_counts || {}
        const amounts = data.expected_amounts || {}
        this.expectedAmounts = Array.isArray(amounts) ? amounts : Object.entries(amounts).map(([currency,amount]) => ({currency,amount}))
      } catch (error) {
        if (sequence !== this.sequence) return
        this.rows = []
        this.total = 0
        this.counts = {}
        this.stageCounts = {}
        this.expectedAmounts = []
        this.error = crmError(error,'商机列表加载失败')
      } finally {
        if (sequence === this.sequence) this.loading = false
      }
    },
    changeTab() { if (['won', 'lost'].includes(this.query.tab)) this.query.status = ''; this.search() },
    departmentChanged() { if (!stageOptions(this.metadata, 'opportunity', this.query.department_legacy_id).some(item => item.value === this.query.stage)) this.query.stage = ''; this.search() },
    search() { this.query.page = 1; this.load() },
    reset() { this.query = blank(this.query.per_page,this.query.tab); this.dateRange = []; this.load() },
    selectStage(key) { this.query.stage = this.query.stage === key ? '' : key; this.search() },
    follow(row) { this.$refs.follow.open({subject_type:'opportunity',subject_id:row.id,customer_id:row.customer_id,customer_name:row.customer_name,opportunity_name:row.name,contact_name:row.contact_name,delegated:row.delegated,contacts:row.contacts || []}) },
    saved(row) { this.load(); if(row && row.id && (!row.abilities || row.abilities.view !== false)) this.$refs.detail.open(row.id) }
  }
}
</script>

<style scoped>
.opportunity-table ::v-deep .el-table__cell > .cell {
  padding: 0 6px;
}
.customer-link,
.opportunity-table ::v-deep .crm-progress-controls .el-tag {
  max-width: 100%;
  height: auto;
  white-space: normal;
  overflow-wrap: anywhere;
  line-height: 1.5;
  text-align: left;
}
.opportunity-table ::v-deep .crm-progress-controls,
.opportunity-table ::v-deep .crm-progress-controls .el-dropdown {
  max-width: 100%;
  min-width: 0;
}
.opportunity-actions {
  display: flex;
  justify-content: center;
  align-items: center;
  gap: 10px;
}
.opportunity-actions .el-button {
  margin: 0;
  font-size: 12px;
}
@media (max-width: 1180px) {
  .crm-opportunity-stages {
    flex-wrap: wrap;
  }
  .crm-opportunity-stage {
    flex-basis: 30%;
    overflow-wrap: anywhere;
  }
}
</style>
