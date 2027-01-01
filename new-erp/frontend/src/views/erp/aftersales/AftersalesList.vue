<template>
  <section class="as-page">
    <div class="page-head">
      <h1>售后单</h1>
      <div class="head-actions">
        <el-button v-if="$can('aftersales.create')" size="small" type="success" icon="el-icon-plus" @click="openCreate">新建售后单</el-button>
      </div>
    </div>

    <div class="filter-card">
      <label>售后单号/订单号<el-input v-model="query.keyword" clearable size="small" placeholder="售后单号 / 订单号" @keyup.enter.native="reload" /></label>
      <label>客户<el-input v-model="query.customer_keyword" clearable size="small" placeholder="客户名称 / 电话" @keyup.enter.native="reload" /></label>
      <label>序列号<el-input v-model="query.serial_no" clearable size="small" placeholder="设备序列号" @keyup.enter.native="reload" /></label>
      <label>问题类型
        <el-select v-model="query.issue_type" clearable filterable size="small" placeholder="全部">
          <el-option v-for="t in aftersalesDictionaries.issue_type" :key="t.code" :label="t.label" :value="t.code" />
        </el-select>
      </label>
      <label>处理方式
        <el-select v-model="query.action_type" clearable size="small" placeholder="全部">
          <el-option v-for="(label, code) in aftersalesActionLabels" :key="code" :label="label" :value="code" />
        </el-select>
      </label>
      <label>负责人<el-input v-model="query.owner" clearable size="small" placeholder="负责人" @keyup.enter.native="reload" /></label>
      <label class="date-field">创建日期<el-date-picker v-model="dateRange" size="small" type="daterange" value-format="yyyy-MM-dd" range-separator="~" start-placeholder="开始日期" end-placeholder="结束日期" /></label>
      <div class="filter-actions"><el-button size="small" type="success" @click="reload">查询</el-button><el-button size="small" @click="reset">重置</el-button></div>
    </div>

    <div v-loading="loading" class="table-card" :class="{ 'is-revalidating': revalidating }">
      <div class="stab">
        <span v-for="t in statusTabs" :key="t.value" :class="{ on: statusTab === t.value }" @click="statusTab = t.value; reload()">{{ t.label }} {{ countFor(t.value) }}</span>
      </div>
      <el-table :data="rows" border size="mini" class="case-table">
        <el-table-column label="售后单号 / 原订单" min-width="126">
          <template slot-scope="{ row }">
            <strong>{{ row.case_no }}</strong>
            <small class="secondary">{{ row.sales_order_no || '—' }}</small>
          </template>
        </el-table-column>
        <el-table-column label="客户 / 商品" min-width="96">
          <template slot-scope="{ row }">
            {{ row.customer_name || '—' }}
            <small class="secondary case-items">{{ row.items_summary || '—' }}</small>
          </template>
        </el-table-column>
        <el-table-column label="问题类型 / 描述" min-width="123">
          <template slot-scope="{ row }">
            <strong>{{ aftersalesLabel(row, 'issue_type') }}</strong>
            <span class="as-description">{{ row.description || '—' }}</span>
          </template>
        </el-table-column>
        <el-table-column label="处理方式" min-width="76"><template slot-scope="{ row }">
          <template v-if="row.action_types && row.action_types.length"><el-tag v-for="t in row.action_types" :key="t" size="mini" class="as-tag">{{ aftersalesActionLabel(t) }}</el-tag></template>
          <span v-else class="muted">未定</span>
        </template></el-table-column>
        <el-table-column label="负责人 / 创建时间" min-width="84">
          <template slot="header">负责人 / <span class="field-name">创建时间</span></template>
          <template slot-scope="{ row }">
            {{ row.owner_name || '—' }}
            <small class="secondary">{{ erpDateTime(row.created_at) }}</small>
          </template>
        </el-table-column>
        <el-table-column label="状态 / 保修" min-width="80" align="center">
          <template slot="header">状态 / <span class="field-name">保修</span></template>
          <template slot-scope="{ row }">
            <el-tag size="mini" :type="statusTag(row.status)">{{ statusLabel(row.status) }}</el-tag>
            <small class="secondary">{{ aftersalesLabel(row, 'warranty_status') }}</small>
          </template>
        </el-table-column>
        <el-table-column label="操作" width="86" align="center"><template slot-scope="{ row }">
          <el-button type="text" size="mini" @click="$router.push(`/sales/aftersales/${row.id}/detail`)">查看</el-button>
          <el-button v-if="row.can_accept" type="text" size="mini" @click="accept(row)">受理</el-button>
        </template></el-table-column>
      </el-table>
      <div class="pager">
        <el-pagination background layout="total, sizes, prev, pager, next, jumper" :total="total" :page-sizes="[10, 20, 50]" :page-size="query.per_page" :current-page.sync="query.page" @current-change="load" @size-change="size => { query.per_page = size; reload() }" />
      </div>
    </div>

    <aftersales-case-form v-if="$can('aftersales.create')" ref="caseForm" :order="null" @saved="load" />
  </section>
</template>

<script>
import { createTabRefreshMixin } from '@/mixins/tabRefresh'
import AftersalesCaseForm from './AftersalesCaseForm.vue'
import { listAftersalesCases, acceptAftersalesCase } from '@/api/erp/aftersales'
import { erpDateTime } from '@/utils/dateTime'

import aftersalesRulesMixin from '@/components/sales/aftersalesRulesMixin'

export default {
  mixins: [aftersalesRulesMixin, createTabRefreshMixin(function () {
    this.load()
  })],
  name: 'AftersalesList',
  components: { AftersalesCaseForm },
  data() {
    return {
      rows: [], total: 0, loading: false, revalidating: false, loadSequence: 0, statusTab: 'all', counts: {}, dateRange: [],
      query: { keyword: '', customer_keyword: '', serial_no: '', issue_type: '', action_type: '', owner: '', page: 1, per_page: 10 },
      statusTabs: [
        { value: 'all', label: '全部' }, { value: 'pending', label: '待受理' }, { value: 'processing', label: '处理中' },
        { value: 'ready_to_close', label: '待关闭' }, { value: 'closed', label: '已关闭' }, { value: 'cancelled', label: '已取消' }
      ]
    }
  },
  created() { this.load() },
  deactivated() {
    // 离开时保留表格高度，令在途请求失效，避免旧响应先于回切刷新撤掉遮罩。
    this.revalidating = true
    this.loadSequence++
  },
  methods: {
    erpDateTime,
    params() {
      const params = { ...this.query, status: this.statusTab }
      if (this.dateRange && this.dateRange.length === 2) { params.date_from = this.dateRange[0]; params.date_to = this.dateRange[1] }
      return params
    },
    async load() {
      if (this._tabDeactivated) return
      const sequence = ++this.loadSequence
      this.loading = true
      try {
        const [{ data }] = await Promise.all([listAftersalesCases(this.params()), this.refreshAftersalesRules()])
        if (sequence !== this.loadSequence) return
        this.rows = data.data || []
        this.total = data.meta?.total || 0
        this.counts = data.meta?.status_counts || {}
      } catch (error) {
        if (sequence !== this.loadSequence) return
        this.rows = []
        this.total = 0
        this.counts = {}
        this.$message.error(error.userMessage || '售后单加载失败，请重试')
      } finally {
        if (sequence === this.loadSequence) {
          this.loading = false
          this.revalidating = false
        }
      }
    },
    reload() { this.query.page = 1; this.load() },
    reset() { this.query = { keyword: '', customer_keyword: '', serial_no: '', issue_type: '', action_type: '', owner: '', page: 1, per_page: 10 }; this.dateRange = []; this.statusTab = 'all'; this.load() },
    countFor(v) { const n = v === 'all' ? this.counts.all : this.counts[v]; return n == null ? 0 : n },
    openCreate() { this.$refs.caseForm.open() },
    async accept(row) {
      if (!row.can_accept) return
      try {
        await acceptAftersalesCase(row.id)
        this.$message.success('已受理'); this.load()
      } catch (e) { this.$message.error(e.response?.data?.message || '受理失败') }
    },
    statusLabel: v => ({ pending: '待受理', processing: '处理中', ready_to_close: '待关闭', closed: '已关闭', cancelled: '已取消' })[v] || v,
    statusTag: v => ({ pending: 'info', processing: 'warning', ready_to_close: '', closed: 'info', cancelled: 'info' })[v] || 'info'
  }
}
</script>

<style scoped>
.as-page,
.table-card,
.filter-card,
.pager ::v-deep .el-pagination {
  box-sizing: border-box;
  min-width: 0;
}
.as-page { padding: 16px; }
.page-head { display: flex; justify-content: space-between; align-items: flex-end; margin-bottom: 12px; }
h1 { font-size: 20px; margin: 0; color: #1f2a37; }
.filter-card { background: #fff; border: 1px solid #e8ecf1; border-radius: 8px; padding: 12px; display: flex; flex-wrap: wrap; gap: 10px; align-items: flex-end; margin-bottom: 12px; }
.filter-card label { display: flex; flex-direction: column; font-size: 12px; color: #5b6472; gap: 4px; }
.filter-card .el-input, .filter-card .el-select { width: 170px; }
.date-field .el-date-editor { width: 240px; }
.field-name {
  display: inline-block;
}
@media (min-width: 940px) and (max-width: 1460px) {
  .filter-card {
    display: grid;
    grid-template-columns: minmax(0, 1fr) minmax(0, 1fr) minmax(222px, 1.25fr) minmax(130px, 1fr);
  }
  .filter-card label,
  .filter-card .el-input,
  .filter-card .el-select,
  .date-field .el-date-editor {
    min-width: 0;
    width: 100%;
    box-sizing: border-box;
  }
}
.table-card { background: #fff; border: 1px solid #e8ecf1; border-radius: 8px; padding: 12px; }
.table-card.is-revalidating > .stab,
.table-card.is-revalidating > .case-table,
.table-card.is-revalidating > .pager {
  visibility: hidden;
}
.table-card.is-revalidating ::v-deep .el-loading-mask {
  background: #fff;
  transition: none;
}
.stab { display: flex; flex-wrap: wrap; gap: 4px; margin-bottom: 10px; border-bottom: 1px solid #edf0f4; padding-bottom: 8px; }
.stab span { cursor: pointer; font-size: 13px; color: #5b6472; padding: 4px 10px; border-radius: 4px; }
.stab span.on { color: #008b4b; background: rgba(0, 139, 75, .08); font-weight: 600; }
.case-table ::v-deep .cell {
  padding: 0 7px;
  line-height: 20px;
  overflow-wrap: anywhere;
}
.case-table .el-button + .el-button {
  margin-left: 10px;
}
@media (max-width: 1180px) {
  .as-page {
    padding: 8px;
  }
  .case-table ::v-deep .cell {
    padding-inline: 5px;
    word-break: normal;
  }
}
.case-table ::v-deep .el-table__empty-block {
  position: sticky;
  left: 0;
  max-width: 100%;
}
.case-table .el-button--text {
  font-size: 12px;
  color: #008b4b;
}
.secondary {
  display: block;
  color: #64748b;
  font-size: 12px;
}
.as-tag {
  margin: 2px 0;
  color: #00763f;
  border-color: #bbf7d0;
  background: #f0fdf4;
}
.muted { color: #9aa3b2; }
.case-items {
  overflow-wrap: anywhere;
}
.as-description {
  display: block;
  white-space: pre-wrap;
  overflow-wrap: anywhere;
}
.pager ::v-deep .el-pagination__editor.el-input {
  width: 50px;
  border: 0;
  box-shadow: none;
}
.pager ::v-deep .el-pagination__editor .el-input__inner {
  box-sizing: border-box;
  height: 28px;
  padding: 0 4px;
  border: 1px solid #dcdfe6;
  border-radius: 4px;
  box-shadow: none;
  appearance: textfield;
}
.pager ::v-deep .el-pagination__editor .el-input__inner:focus {
  border-color: #008b4b;
}
.pager { display: flex; justify-content: flex-end; margin-top: 12px; }
.pager ::v-deep .el-pagination {
  display: flex;
  flex-wrap: wrap;
  justify-content: flex-end;
  row-gap: 8px;
}
</style>
