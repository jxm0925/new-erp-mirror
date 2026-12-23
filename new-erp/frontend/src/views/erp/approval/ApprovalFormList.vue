<template>
  <div class="form-list-page" v-loading="loading">
    <section>
      <header class="page-head"><div class="head-copy"><h1>{{ currentMenuTitle() || '表单管理' }}</h1><p>先创建并发布表单，再在流程配置中选择“自定义表单”。</p></div><div class="head-actions"><el-button class="validation-button" size="small" :loading="validating" @click="validateAll">校验当前筛选全部表单</el-button><el-button size="small" type="success" icon="el-icon-plus" @click="$router.push('/approvals/forms/create')">新建自定义表单</el-button></div></header>
      <section class="stats"><article><i class="el-icon-files blue"/><div><span>表单总数</span><b>{{ summary.total||0 }}</b></div></article><article><i class="el-icon-circle-check green"/><div><span>已启用</span><b>{{ summary.enabled||0 }}</b></div></article><article><i class="el-icon-document orange"/><div><span>草稿</span><b>{{ summary.draft||0 }}</b></div></article><article><i class="el-icon-circle-close gray"/><div><span>已停用</span><b>{{ summary.disabled||0 }}</b></div></article></section>
      <section class="filters card"><label>业务模块<el-select v-model="filters.business_module" size="small" clearable placeholder="全部"><el-option v-for="item in modules" :key="item" :label="item" :value="item" /></el-select></label><label>状态<el-select v-model="filters.status" size="small" clearable placeholder="全部"><el-option label="已启用" value="enabled"/><el-option label="草稿" value="draft"/><el-option label="已停用" value="disabled"/></el-select></label><label class="keyword">表单编码/名称<el-input v-model.trim="filters.keyword" size="small" clearable placeholder="请输入表单编码或名称关键词" @keyup.enter.native="search"/></label><div class="filter-actions"><el-button size="small" type="success" @click="search">查询</el-button><el-button size="small" @click="reset">重置</el-button></div></section>
      <section class="table-card card">
        <el-table :data="rows" size="mini" border>
          <el-table-column label="表单名称 / 编码" min-width="136">
            <template slot-scope="{ row }">
              {{ row.form_name }}
              <small class="subline">{{ row.form_code }}</small>
            </template>
          </el-table-column>
          <el-table-column label="业务模块" min-width="84">
            <template slot-scope="{ row }">
              {{ row.business_module }}
              <small class="subline">{{ row.field_count }} 个字段</small>
            </template>
          </el-table-column>
          <el-table-column label="版本 / 状态" min-width="80">
            <template slot-scope="{ row }">
              <div>v{{ row.current_version || '-' }}</div>
              <el-tag size="mini" :type="statusTag(row.status)">{{ statusText(row.status) }}</el-tag>
            </template>
          </el-table-column>
          <el-table-column prop="linked_flow_count" label="已关联流程" min-width="84" align="center" />
          <el-table-column prop="submissions_count" label="申请记录" min-width="72" align="center" />
          <el-table-column label="更新时间" min-width="86">
            <template slot-scope="{ row }">{{ time(row.updated_at) }}</template>
          </el-table-column>
          <el-table-column label="操作" width="176" fixed="right">
            <template slot-scope="{ row }">
              <div class="row-actions">
                <el-button type="text" size="mini" @click="edit(row)">编辑</el-button>
                <el-button type="text" size="mini" @click="copy(row)">复制</el-button>
                <el-button type="text" size="mini" @click="versions(row)">版本</el-button>
                <el-button v-if="Number(row.current_version || 0) > 0" type="text" size="mini" @click="toggle(row)">{{ row.status === 'enabled' ? '停用' : '启用' }}</el-button>
                <el-button v-if="canDelete(row)" type="text" size="mini" class="danger" @click="remove(row)">删除</el-button>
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
    <aside class="rules card"><h2><i class="el-icon-info blue"/> 自定义表单规则</h2><ul><li>表单发布后版本不可变</li><li>已被流程引用的表单禁止删除</li><li>修改后发布新版本</li><li>历史申请保留原表单快照</li></ul></aside>
  </div>
</template>

<script>
import { createTabRefreshMixin } from '@/mixins/tabRefresh'
import { erpDateTime } from '../../../utils/dateTime'
import { copyApprovalForm, deleteApprovalForm, getApprovalForm, getApprovalFormSummary, listApprovalForms, toggleApprovalForm, validateApprovalForms } from '@/api/erp/approval'
const blank=()=>({business_module:'',status:'',keyword:''})
export default {
  mixins: [createTabRefreshMixin(function () {
    if (!this.loading && !this._rowsRequest) this.loadAll().catch(error => this.$message.error(error.userMessage || '表单列表加载失败'))
  })],
  name:'ApprovalFormList',inject:['currentMenuTitle'],data:()=>({loading:false,validating:false,rows:[],summary:{},filters:blank(),page:1,perPage:10,total:0,modules:['采购管理','销售管理','库存管理','财务管理','行政管理','其他']}),created(){this.loadAll()},methods:{async loadAll(){this.loading=true;try{await Promise.all([this.load(),this.loadSummary()])}finally{this.loading=false}},
    async load() {
      const request = this._rowsRequest = {}
      try {
        const { data } = await listApprovalForms({ ...this.filters, page: this.page, per_page: this.perPage })
        if (this._rowsRequest !== request) return
        this.rows = data.data || []
        this.total = Number(data.total || 0)
      } finally {
        if (this._rowsRequest === request) this._rowsRequest = null
      }
    },
    async loadSummary(){const{data}=await getApprovalFormSummary();this.summary=data.data||{}},search(){this.page=1;this.load()},reset(){this.filters=blank();this.search()},sizeChange(v){this.perPage=v;this.page=1;this.load()},edit(row){this.$router.push(`/approvals/forms/${row.id}/edit`)},async copy(row){await this.$confirm(`复制表单“${row.form_name}”为新草稿？`,'复制表单');await copyApprovalForm(row.id);this.$message.success('已复制为新草稿');await this.loadAll()},async toggle(row){const enabled=row.status!=='enabled';await this.$confirm(`确认${enabled?'启用':'停用'}表单“${row.form_name}”？`,'状态确认',{type:'warning'});await toggleApprovalForm(row.id,enabled);this.$message.success(enabled?'表单已启用':'表单已停用');await this.loadAll()},async remove(row){await this.$confirm(`删除草稿“${row.form_name}”？删除后不可恢复。`,'删除确认',{type:'warning'});await deleteApprovalForm(row.id);this.$message.success('表单草稿已删除');await this.loadAll()},async versions(row){const{data}=await getApprovalForm(row.id);const versions=(data.data&&data.data.versions)||[];this.$alert(versions.map(v=>`v${v.version_no} · ${v.version_status==='published'?'已发布':'草稿'} · ${this.time(v.published_at||v.updated_at)} · ${v.published_by||v.updated_by||'-'}`).join('\n')||'暂无版本','版本记录',{customClass:'approval-version-dialog',confirmButtonText:'关闭'})},async validateAll() {
  if (this.validating) return
  this.validating = true
  try {
    const { data } = await validateApprovalForms({ ...this.filters })
    const { total, invalid } = data.data
    if (!total) return this.$message.info('当前筛选没有可校验的表单')
    this.$message[invalid ? 'warning' : 'success'](`当前筛选共校验 ${total} 个表单，${invalid ? `${invalid} 个配置异常` : '全部通过'}`)
  } catch (error) {
    this.$message.error(error.userMessage || '表单批量校验失败')
  } finally {
    this.validating = false
  }
},canDelete(row){return row.status==='draft'&&Number(row.linked_flow_count||0)===0&&Number(row.submissions_count||0)===0},statusText(v){return({enabled:'已启用',draft:'草稿',disabled:'已停用'})[v]||v||'-'},statusTag(v){return({enabled:'success',draft:'warning',disabled:'info'})[v]||'info'},time(v){return v?erpDateTime(v, 16):'-'}}}
</script>

<style scoped>
.form-list-page {
  min-height: calc(100vh - 52px);
  padding: 18px;
  display: grid;
  grid-template-columns: minmax(0,1fr) 300px;
  gap: 18px;
  background: #f7f8fa;
  color: #172535;
}
.form-list-page > section,
.filters > *,
.stats article {
  min-width: 0;
}
.page-head {
  min-height: 72px;
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  flex-wrap: wrap;
  gap: 12px 16px;
  padding-bottom: 18px;
  box-sizing: border-box;
}
.page-head h1 {
  margin: 2px 0 7px;
  font-size: 22px;
}
.page-head p {
  margin: 0;
  color: #5f7083;
  font-size: 12px;
  line-height: 1.6;
}
.card {
  background: #fff;
  border: 1px solid #e3e8ed;
  border-radius: 6px;
}
.filters {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr)) minmax(0, 1.5fr) max-content;
  gap: 16px;
  align-items: end;
  padding: 18px;
  margin-bottom: 18px;
}
.filters label {
  display: flex;
  flex-direction: column;
  gap: 8px;
  font-size: 12px;
}
.filter-actions {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
}
.filter-actions .el-button {
  margin-left: 0;
}
.stats {
  display: grid;
  grid-template-columns: repeat(4, minmax(0, 1fr));
  gap: 18px;
  margin-bottom: 18px;
}
.stats article {
  height: 108px;
  padding: 0 28px;
  display: flex;
  align-items: center;
  gap: 28px;
  background: #fff;
  border: 1px solid #e3e8ed;
  border-radius: 6px;
}
.stats i {
  font-size: 42px;
}
.stats span {
  display: block;
  color: #45586d;
  font-size: 14px;
}
.stats b {
  display: block;
  margin-top: 8px;
  font-size: 28px;
}
.table-card {
  overflow: hidden;
}
.table-card ::v-deep .el-table th {
  height: 46px;
  background: #f7f9fb;
  color: #24364a;
}
.table-card ::v-deep .el-table td {
  height: 52px;
}
.table-card ::v-deep .el-table .cell {
  padding-inline: 6px;
  line-height: 20px;
  word-break: normal;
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
}
.row-actions .el-button {
  margin-left: 0;
  border: 0;
  font-size: 12px;
}
.table-card footer {
  min-height: 64px;
  padding: 8px 16px;
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  align-items: center;
  justify-content: space-between;
  font-size: 12px;
}
.table-card .el-pagination {
  max-width: 100%;
  overflow-x: auto;
}
.rules {
  align-self: start;
  margin-top: 90px;
  padding: 22px;
}
.rules h2 {
  margin: 0 0 24px;
  font-size: 18px;
}
.rules ul {
  padding-left: 19px;
  margin: 0;
}
.rules li {
  margin-bottom: 23px;
  line-height: 1.6;
  font-size: 13px;
}
.blue {
  color: #008b4b;
}
.green {
  color: #0aa05a;
}
.orange {
  color: #f18a0b;
}
.gray {
  color: #8793a1;
}
.danger {
  color: #e55353!important;
}
@media(max-width:1450px) {
  .form-list-page {
    grid-template-columns: minmax(0,1fr) 250px;
    gap: 12px;
    padding: 14px;
  }
  .filters {
    gap: 10px;
  }
  .stats {
    gap: 10px;
  }
  .stats article {
    padding: 0 18px;
    gap: 18px;
  }
  .rules {
    padding: 16px;
  }
}
@media(max-width:1180px) {
  .form-list-page {
    padding-inline: 10px;
    grid-template-columns: minmax(0, 1fr);
  }
  .rules {
    margin-top: 0;
  }
  .filters,
  .stats {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
}
@media(max-width:720px) {
  .page-head {
    flex-direction: column;
    gap: 12px;
  }
  .page-head .head-copy {
    flex-basis: auto;
  }
  .filters,.stats {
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
