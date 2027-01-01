<template>
  <div class="flow-page" v-loading="loading">
    <section>
      <header>
        <div class="head-copy">
          <h1>{{ currentMenuTitle() || '流程配置' }}</h1>
          <p>统一配置业务审核节点、条件、处理角色、时限与通知</p>
        </div>
        <div class="head-actions">
          <el-button class="validation-button" size="small" icon="el-icon-circle-check" :loading="validating" @click="validateAll">校验当前筛选全部流程</el-button>
          <el-button size="small" type="success" icon="el-icon-plus" @click="$router.push('/approvals/flows/create')">新增审核流程</el-button>
        </div>
      </header>
      <div class="kpis">
        <article v-if="summary.enabled != null"><span>已启用流程</span><b class="blue">{{ summary.enabled }}</b><i class="el-icon-document blue" /></article>
        <article v-if="summary.draft != null"><span>草稿</span><b>{{ summary.draft }}</b><i class="el-icon-tickets orange" /></article>
        <article v-if="summary.invalid != null"><span>配置异常</span><b class="red">{{ summary.invalid }}</b><i class="el-icon-warning-outline red" /></article>
        <article v-if="summary.monthly_triggered != null"><span>本月触发</span><b>{{ summary.monthly_triggered }}</b><i class="el-icon-top-right green" /></article>
      </div>
      <section class="filters">
        <label>业务模块
          <el-select v-model="filters.business_module" clearable size="small" placeholder="请选择业务模块">
            <el-option v-for="item in flowCategories" :key="item.value" :label="item.label" :value="item.value" />
          </el-select>
        </label>
        <label>业务类型编码<el-input v-model.trim="filters.business_type" size="small" placeholder="请输入业务类型编码" /></label>
        <label>模板状态
          <el-select v-model="filters.status" clearable size="small" placeholder="请选择模板状态">
            <el-option label="启用中" value="enabled" />
            <el-option label="已停用" value="disabled" />
            <el-option label="草稿" value="draft" />
          </el-select>
        </label>
        <label>关键字<el-input v-model.trim="filters.keyword" size="small" placeholder="请输入流程名称/编码/业务场景" /></label>
        <div>
          <el-button size="small" type="success" @click="search">查询</el-button>
          <el-button size="small" @click="reset">重置</el-button>
        </div>
      </section>
      <section class="table">
        <el-table class="erp-scroll-columns" :data="rows" border size="mini">
          <el-table-column label="流程名称" min-width="118">
            <template slot-scope="{ row }">
              {{ row.flow_name || approvalBusinessName(row.flow_code) }}
            </template>
          </el-table-column>
          <el-table-column label="业务模块 / 对象" min-width="104">
            <template slot-scope="{ row }">
              {{ row.business_module }}
              <small class="subline">{{ approvalBusinessName(row.business_object_code || row.business_type, row.business_object_name) }}</small>
            </template>
          </el-table-column>
          <el-table-column label="版本 / 节点" min-width="80">
            <template slot-scope="{ row }">
              v{{ row.current_version || row.latest_version_no || '-' }}
              <small class="subline">{{ row.node_count }} 个节点</small>
            </template>
          </el-table-column>
          <el-table-column label="组织 / 状态" min-width="80">
            <template slot-scope="{ row }">
              <div>{{ scopeName(row.applicable_scope) }}</div>
              <el-tag size="mini" :type="row.status === 'enabled' ? 'success' : 'warning'">{{ row.status === 'enabled' ? '启用中' : row.status === 'draft' ? '草稿' : '已停用' }}</el-tag>
            </template>
          </el-table-column>
          <el-table-column label="最近修改人 / 时间" min-width="124">
            <template slot-scope="{ row }">
              {{ row.updated_by || '-' }}
              <small class="subline">{{ time(row.updated_at) }}</small>
            </template>
          </el-table-column>
          <el-table-column label="操作" width="196">
            <template slot-scope="{ row }">
              <div class="row-actions">
                <el-button type="text" size="mini" @click="open(row, 'view')">查看</el-button>
                <el-button type="text" size="mini" @click="open(row, 'edit')">编辑</el-button>
                <el-button type="text" size="mini" @click="copy(row)">复制</el-button>
                <el-button type="text" size="mini" :class="row.status === 'enabled' ? 'danger-link' : ''" @click="toggle(row)">{{ row.status === 'enabled' ? '停用' : '启用' }}</el-button>
                <el-button type="text" size="mini" @click="versions(row)">版本记录</el-button>
              </div>
            </template>
          </el-table-column>
        </el-table>
        <footer>
          <span>共 {{ total }} 条</span>
          <el-pagination background layout="sizes, prev, pager, next, jumper" :current-page.sync="page" :page-size="perPage" :page-sizes="[10, 20, 50]" :total="total" @current-change="load" @size-change="sizeChange" />
        </footer>
      </section>
    </section>
  </div>
</template>
<script>
import { createTabRefreshMixin } from '@/mixins/tabRefresh'
import { erpDateTime } from '../../../utils/dateTime'
import { approvalBusinessName } from './approvalDisplay'
import { copyApprovalFlow, getApprovalFlow, getApprovalFlowConfigOptions, getApprovalFlowSummary, listApprovalFlows, toggleApprovalFlow, validateApprovalFlows } from '@/api/erp/approval'
const blank=()=>({business_module:'',business_type:'',status:'',keyword:''})
export default {
  mixins: [createTabRefreshMixin(function () {
    if (!this.loading && !this._rowsRequest) this.loadAll().catch(error => this.$message.error(error.userMessage || '流程列表加载失败'))
  })],
  name: 'ApprovalFlowList',
  inject: ['currentMenuTitle'],
  data: () => ({
    loading: false, validating: false, rows: [], summary: {}, flowCategories: [],
    filters: blank(), page: 1, perPage: 10, total: 0
  }),
  created() {
    this.loadAll()
  },
  methods: {
    async loadAll() {
      this.loading = true
      try {
        await Promise.all([this.load(), this.loadSummary(), this.loadCategories()])
      } finally {
        this.loading = false
      }
    },
    async loadCategories() {
      const { data } = await getApprovalFlowConfigOptions()
      this.flowCategories = data.data?.flow_categories || []
    },
    approvalBusinessName,
    scopeName(scope) {
      const type = scope && scope.type || scope
      const names = { all: '全部组织', departments: '指定部门', initiator_department: '发起人所属部门' }
      return names[type] || (/[\u4e00-\u9fff]/.test(type) ? type : '未指定')
    },
    async load() {
      const request = this._rowsRequest = {}
      try {
        const { data } = await listApprovalFlows({ ...this.filters, page: this.page, per_page: this.perPage })
        if (this._rowsRequest !== request) return
        this.rows = data.data || []
        this.total = Number(data.total || 0)
      } finally {
        if (this._rowsRequest === request) this._rowsRequest = null
      }
    },
    async loadSummary(){const{data}=await getApprovalFlowSummary();this.summary=data.data||{}},search(){this.page=1;this.load()},reset(){this.filters=blank();this.search()},sizeChange(v){this.perPage=v;this.page=1;this.load()},open(row,mode){this.$router.push({path:`/approvals/flows/${row.id}/edit`,query:{mode}})},async copy(row){await this.$confirm(`复制流程“${row.flow_name}”为新草稿？`,'复制流程');await copyApprovalFlow(row.id);this.$message.success('已复制为新草稿');this.loadAll()},async toggle(row){const enabled=row.status!=='enabled';await this.$confirm(`确认${enabled?'启用':'停用'}流程“${row.flow_name}”？`,'状态确认',{type:'warning'});await toggleApprovalFlow(row.id,enabled);this.$message.success(enabled?'流程已启用':'流程已停用');this.loadAll()},async versions(row){const{data}=await getApprovalFlow(row.id);const versions=(data.data&&data.data.versions)||[];this.$alert(versions.map(v=>`v${v.version_no} · ${v.version_status==='published'?'已发布':'草稿'} · ${this.time(v.published_at||v.updated_at)} · ${v.published_by||v.updated_by||'-'}`).join('\n')||'暂无版本','版本记录',{customClass:'approval-version-dialog',confirmButtonText:'关闭'})},async validateAll() {
  if (this.validating) return
  this.validating = true
  try {
    const { data } = await validateApprovalFlows({ ...this.filters })
    const { total, invalid } = data.data
    if (!total) return this.$message.info('当前筛选没有可校验的流程')
    this.$message[invalid ? 'warning' : 'success'](`当前筛选共校验 ${total} 个流程，${invalid ? `${invalid} 个配置异常` : '全部通过'}`)
  } catch (error) {
    this.$message.error(error.userMessage || '流程批量校验失败')
  } finally {
    this.validating = false
  }
},time(v){return v?erpDateTime(v, 16):'-'}}}
</script>
<style scoped>
.flow-page {
  min-width: 0;
  box-sizing: border-box;
  min-height: calc(100vh - 52px);
  padding: 16px 18px;
  background: #f7f8fa;
  color: #172535;
}
.flow-page > section,
.filters label {
  min-width: 0;
}
.flow-page header {
  min-height: 64px;
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  flex-wrap: wrap;
  gap: 12px 16px;
  padding-bottom: 14px;
  box-sizing: border-box;
}
.flow-page h1 {
  margin: 0 0 6px;
  font-size: 22px;
}
.flow-page header p {
  margin: 0;
  color: #788594;
  font-size: 12px;
  line-height: 1.6;
}
.kpis {
  display: grid;
  grid-template-columns: repeat(4, minmax(0, 1fr));
  gap: 12px;
  margin-bottom: 14px;
}
.kpis article {
  min-width: 0;
  box-sizing: border-box;
  height: 104px;
  padding: 18px 20px;
  background: #fff;
  border: 1px solid #e2e7ec;
  border-radius: 6px;
  position: relative;
}
.kpis span,.kpis b {
  display: block;
}
.kpis span {
  font-size: 13px;
}
.kpis b {
  font-size: 28px;
  margin-top: 10px;
}
.kpis i {
  position: absolute;
  right: 21px;
  bottom: 27px;
  font-size: 30px;
}
.filters {
  display: grid;
  grid-template-columns: repeat(4, minmax(0, 1fr)) 158px;
  gap: 16px;
  padding: 15px 16px;
  margin-bottom: 14px;
  background: #fff;
  border: 1px solid #e2e7ec;
  border-radius: 6px;
}
.filters label {
  display: flex;
  flex-direction: column;
  gap: 7px;
  font-size: 12px;
}
.filters>div {
  display: flex;
  flex-wrap: wrap;
  align-items: end;
  gap: 8px;
}
.table {
  box-sizing: border-box;
  min-width: 0;
  max-width: 100%;
  background: #fff;
  border: 1px solid #e2e7ec;
  border-radius: 6px;
  overflow: hidden;
}
.table ::v-deep th {
  background: #f7f9fb;
}
.table ::v-deep .el-table__body-wrapper {
  overflow-x: auto;
}
.table ::v-deep .el-table .cell {
  padding-inline: 6px;
  line-height: 20px;
  overflow-wrap: anywhere;
}
.subline {
  display: block;
  font-size: 12px;
  color: #64748b;
}
.row-actions {
  display: flex;
  align-items: center;
  gap: 8px;
  white-space: nowrap;
}
.row-actions .el-button {
  flex: none;
  margin-left: 0;
  padding-inline: 0;
  border: 0;
  font-size: 12px;
}
.table footer {
  min-height: 60px;
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  align-items: center;
  justify-content: space-between;
  padding: 8px 14px;
}
.table .el-pagination {
  max-width: 100%;
  overflow-x: auto;
}
.danger-link,.red {
  color: #e45454;
}
.green {
  color: #12a45e;
}
.blue {
  color: #008b4b;
}
.orange {
  color: #ec8b14;
}
@media(max-width:1450px) {
  .flow-page {
    padding: 14px;
  }
}
@media(max-width:1180px) {
  .flow-page {
    padding-inline: 10px;
  }
  .filters,
  .kpis {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
}
@media (max-width: 780px) {
  .filters {
    grid-template-columns: minmax(0, 1fr);
  }
}
.head-copy {
  flex: 1 1 300px;
  min-width: 0;
}
.head-actions {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
  min-width: 0;
  max-width: 100%;
}
.head-actions .el-button {
  margin: 0;
  white-space: nowrap;
  flex-shrink: 0;
}
.validation-button.el-button {
  color: #008b4b;
  border-color: #008b4b;
  background: #fff;
}
.validation-button.el-button:hover,
.validation-button.el-button:focus {
  color: #008b4b;
  border-color: #008b4b;
  background: #f0fdf4;
}
.validation-button.el-button:active {
  color: #00763f;
  border-color: #00763f;
  background: #f0fdf4;
}
</style>
