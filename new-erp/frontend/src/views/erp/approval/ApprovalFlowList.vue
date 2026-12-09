<template>
  <div class="flow-page" v-loading="loading"><main><header><div class="head-copy"><h1>审核流程模板</h1><p>统一配置业务审核节点、条件、处理角色、时限与通知</p></div><div class="head-actions"><el-button class="validation-button" size="small" icon="el-icon-circle-check" :loading="validating" @click="validateAll">校验当前筛选全部流程</el-button><el-button size="small" type="success" icon="el-icon-plus" @click="$router.push('/approvals/flows/create')">新增审核流程</el-button></div></header><div class="kpis"><article><span>已启用流程</span><b class="blue">{{ summary.enabled||0 }}</b><i class="el-icon-document blue"/></article><article><span>草稿</span><b>{{ summary.draft||0 }}</b><i class="el-icon-tickets orange"/></article><article><span>配置异常</span><b class="red">{{ summary.invalid||0 }}</b><i class="el-icon-warning-outline red"/></article><article><span>本月触发</span><b>{{ summary.monthly_triggered||0 }}</b><i class="el-icon-top-right green"/></article></div><section class="filters"><label>业务模块<el-select v-model="filters.business_module" clearable size="small" placeholder="请选择业务模块"><el-option label="销售管理" value="销售管理"/><el-option label="采购管理" value="采购管理"/></el-select></label><label>业务场景<el-input v-model.trim="filters.business_type" size="small" placeholder="请输入业务场景"/></label><label>模板状态<el-select v-model="filters.status" clearable size="small" placeholder="请选择模板状态"><el-option label="启用中" value="enabled"/><el-option label="已停用" value="disabled"/><el-option label="草稿" value="draft"/></el-select></label><label>关键字<el-input v-model.trim="filters.keyword" size="small" placeholder="请输入流程名称/编码/描述"/></label><div><el-button size="small" type="success" @click="search">查询</el-button><el-button size="small" @click="reset">重置</el-button></div></section><section class="table"><el-table :data="rows" border size="mini"><el-table-column prop="flow_code" label="流程编码" min-width="190" class-name="flow-code-column"/><el-table-column prop="flow_name" label="流程名称" min-width="155"/><el-table-column prop="business_module" label="业务模块" width="100"/><el-table-column prop="business_scene" label="业务场景" min-width="130"/><el-table-column label="版本" width="60"><template slot-scope="{row}">v{{ row.current_version||row.latest_version_no||'-' }}</template></el-table-column><el-table-column prop="node_count" label="节点数" width="62"/><el-table-column prop="applicable_scope" label="适用组织" width="90"/><el-table-column label="启用状态" width="86"><template slot-scope="{row}"><el-tag size="mini" :type="row.status==='enabled'?'success':'warning'">{{ row.status==='enabled'?'启用中':row.status==='draft'?'草稿':'已停用' }}</el-tag></template></el-table-column><el-table-column label="最近发布时间" width="136"><template slot-scope="{row}">{{ time(row.updated_at) }}</template></el-table-column><el-table-column prop="updated_by" label="最近修改人" width="92"/><el-table-column label="操作" width="252" fixed="right"><template slot-scope="{row}"><el-button type="text" size="mini" @click="open(row,'view')">查看</el-button><el-button type="text" size="mini" @click="open(row,'edit')">编辑</el-button><el-button type="text" size="mini" @click="copy(row)">复制</el-button><el-button type="text" size="mini" :class="row.status==='enabled'?'danger-link':''" @click="toggle(row)">{{ row.status==='enabled'?'停用':'启用' }}</el-button><el-button type="text" size="mini" @click="versions(row)">版本记录</el-button></template></el-table-column></el-table><footer><span>共 {{ total }} 条</span><el-pagination background layout="sizes, prev, pager, next, jumper" :current-page.sync="page" :page-size="perPage" :page-sizes="[10,20,50]" :total="total" @current-change="load" @size-change="sizeChange"/></footer></section></main><aside><section><h2><i class="el-icon-info"/> 扩展机制</h2><article v-for="(item,i) in mechanisms" :key="item.title"><b><em>{{ i+1 }}</em>{{ item.title }}</b><p>{{ item.text }}</p></article></section><section class="validation"><h2>配置校验</h2><p><i class="el-icon-circle-check green"/>正常 <b>{{ Math.max((summary.enabled||0)-(summary.invalid||0),0) }}</b></p><p><i class="el-icon-circle-close red"/>配置异常 <b>{{ summary.invalid||0 }}</b></p><p><i class="el-icon-bell orange"/>未配置通知 <b>0</b></p><p><i class="el-icon-warning-outline purple"/>版本冲突 <b>0</b></p></section></aside></div>
</template>
<script>
import { erpDateTime } from '../../../utils/dateTime'
import { copyApprovalFlow, getApprovalFlow, getApprovalFlowSummary, listApprovalFlows, toggleApprovalFlow, validateApprovalFlows } from '@/api/erp/approval'
const blank=()=>({business_module:'',business_type:'',status:'',keyword:''})
export default{name:'ApprovalFlowList',data:()=>({loading:false,validating:false,rows:[],summary:{},filters:blank(),page:1,perPage:10,total:0,mechanisms:[{title:'业务接入器',text:'通过 business_type + business_id + snapshot 接入业务数据。'},{title:'条件路由',text:'基于金额、风险、部门、字段变化等条件进行路由分支与合并。'},{title:'节点处理人',text:'支持角色、部门负责人、指定人、表达式动态计算处理人。'},{title:'通知事件',text:'通过 WebSocket + 站内通知实时触达处理进度与结果。'},{title:'回调机制',text:'审批通过/驳回触发回调，支持 approved/rejected hooks。'}]}),created(){this.loadAll()},methods:{async loadAll(){this.loading=true;try{await Promise.all([this.load(),this.loadSummary()])}finally{this.loading=false}},async load(){const{data}=await listApprovalFlows({...this.filters,page:this.page,per_page:this.perPage});this.rows=data.data||[];this.total=Number(data.total||0)},async loadSummary(){const{data}=await getApprovalFlowSummary();this.summary=data.data||{}},search(){this.page=1;this.load()},reset(){this.filters=blank();this.search()},sizeChange(v){this.perPage=v;this.page=1;this.load()},open(row,mode){this.$router.push({path:`/approvals/flows/${row.id}/edit`,query:{mode}})},async copy(row){await this.$confirm(`复制流程“${row.flow_name}”为新草稿？`,'复制流程');await copyApprovalFlow(row.id);this.$message.success('已复制为新草稿');this.loadAll()},async toggle(row){const enabled=row.status!=='enabled';await this.$confirm(`确认${enabled?'启用':'停用'}流程“${row.flow_name}”？`,'状态确认',{type:'warning'});await toggleApprovalFlow(row.id,enabled);this.$message.success(enabled?'流程已启用':'流程已停用');this.loadAll()},async versions(row){const{data}=await getApprovalFlow(row.id);const versions=(data.data&&data.data.versions)||[];this.$alert(versions.map(v=>`v${v.version_no} · ${v.version_status==='published'?'已发布':'草稿'} · ${this.time(v.published_at||v.updated_at)} · ${v.published_by||v.updated_by||'-'}`).join('\n')||'暂无版本','版本记录',{customClass:'approval-version-dialog',confirmButtonText:'关闭'})},async validateAll() {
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
  min-height: calc(100vh - 52px);
  padding: 16px 18px;
  display: grid;
  grid-template-columns: minmax(0,1fr) 280px;
  gap: 14px;
  background: #f7f8fa;
  color: #172535;
}
.flow-page main {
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
  grid-template-columns: repeat(4,1fr);
  gap: 12px;
  margin-bottom: 14px;
}
.kpis article {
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
  grid-template-columns: repeat(4,minmax(150px,1fr)) 158px;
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
  align-items: end;
  gap: 8px;
}
.table {
  background: #fff;
  border: 1px solid #e2e7ec;
  border-radius: 6px;
  overflow: hidden;
}
.table ::v-deep th {
  background: #f7f9fb;
}
.table footer {
  height: 60px;
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: 0 14px;
}
.flow-page aside {
  padding-top: 64px;
}
.flow-page aside section {
  padding: 15px;
  margin-bottom: 12px;
  background: #fff;
  border: 1px solid #e2e7ec;
  border-radius: 6px;
}
.flow-page aside h2 {
  font-size: 16px;
  margin: 0 0 14px;
}
.flow-page aside h2 i {
  color: #008b4b;
}
.flow-page aside article {
  padding: 12px;
  margin-bottom: 8px;
  border: 1px solid #e5e9ee;
  border-radius: 5px;
}
.flow-page aside article b {
  font-size: 13px;
}
.flow-page aside article em {
  display: inline-grid;
  place-items: center;
  width: 20px;
  height: 20px;
  margin-right: 7px;
  border-radius: 4px;
  background: #f0fdf4;
  color: #008b4b;
  font-style: normal;
}
.flow-page aside article p {
  font-size: 12px;
  color: #657384;
  line-height: 1.7;
  margin: 7px 0 0;
}
.validation p {
  display: flex;
  gap: 8px;
}
.validation p b {
  margin-left: auto;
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
.purple {
  color: #7456d9;
}
@media(max-width:1450px) {
  .flow-page {
    grid-template-columns: minmax(0,1fr) 240px;
    padding: 14px;
  }
  .filters {
    grid-template-columns: repeat(3,1fr);
  }
  .table {
    overflow-x: auto;
  }
  .table .el-table {
    min-width: 1220px;
  }
}
@media(max-width:1050px) {
  .flow-page {
    grid-template-columns: 1fr;
  }
  .flow-page aside {
    padding-top: 0;
    display: grid;
    grid-template-columns: 1fr 1fr;
  }
  .kpis {
    grid-template-columns: repeat(2,1fr);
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
.table ::v-deep .flow-code-column .cell {
  white-space: nowrap;
  word-break: normal;
  overflow-wrap: normal;
}
</style>
