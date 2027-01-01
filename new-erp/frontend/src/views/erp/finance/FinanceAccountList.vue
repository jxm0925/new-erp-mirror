<template>
  <div class="finance-account-page">
    <div class="finance-page-title">
      <div><h1>资金账户</h1><p>管理企业的资金账户信息，支持账户的新增、编辑、启用/停用等操作。</p></div>
      <el-button v-if="$can('finance.account.manage')" :disabled="financeRulesLoading" class="finance-primary" type="success" icon="el-icon-plus" @click="openCreate">新增资金账户</el-button>
    </div>
    <section class="finance-filter account-filter">
      <label>账户编号<el-input size="small" v-model.trim="query.keyword" placeholder="请输入账户编号" clearable @keyup.enter.native="search" /></label>
      <label>账户名称<el-input size="small" v-model.trim="query.account_name" placeholder="请输入账户名称" clearable @keyup.enter.native="search" /></label>
      <label>账户类型<el-select size="small" v-model="query.account_type" clearable placeholder="请选择账户类型">
        <el-option v-for="o in types" :key="o.code" :label="typeOption(o)" :value="o.code" />
      </el-select></label>
      <label>币种<paged-record-select v-model="query.currency" size="small" clearable placeholder="请选择币种" :request="listCurrencies" :columns="[{ prop: 'currency_code', label: '币种编码' }, { prop: 'currency_name', label: '币种名称' }]" :params="{ status: 'enabled' }" value-key="currency_code" :label="currencyLabel" title="选择币种" /></label>
      <label>状态<el-select size="small" v-model="query.status" clearable placeholder="请选择状态"><el-option label="启用" value="enabled" /><el-option label="停用" value="disabled" /></el-select></label>
      <div class="filter-actions">
        <el-button size="small" class="finance-primary" type="success" icon="el-icon-search" @click="search">查询</el-button>
        <el-button size="small" icon="el-icon-refresh" @click="reset">重置</el-button>
      </div>
    </section>
    <section ref="tableCard" class="finance-table-card">
      <el-table :key="compact" v-loading="loading || financeRulesLoading" :data="rows" border size="small" class="account-table">
        <el-table-column v-if="!compact" prop="account_no" label="账户编号" min-width="122" />
        <el-table-column :label="compact ? '账户信息' : '账户名称'" min-width="146">
          <template slot-scope="{row}">
            {{ row.account_name }}
            <template v-if="compact">
              <div class="secondary">{{ row.account_no }}</div>
              <div class="secondary">更新于 {{ formatDateTime(row.updated_at) }}</div>
            </template>
          </template>
        </el-table-column>
        <el-table-column :label="compact ? '账户类型 / 开户信息' : '账户类型'" :min-width="compact ? 146 : 96">
          <template slot-scope="{row}">
            {{ typeLabel(row.account_type) }}
            <template v-if="compact">
              <div class="secondary">{{ row.bank_name || '--' }}</div>
              <div class="secondary">{{ row.bank_account_no || '--' }}</div>
            </template>
          </template>
        </el-table-column>
        <el-table-column v-if="!compact" prop="bank_name" label="开户行" min-width="96"><template slot-scope="{row}">{{ row.bank_name || '--' }}</template></el-table-column>
        <el-table-column v-if="!compact" prop="bank_account_no" label="银行账号" min-width="108"><template slot-scope="{row}">{{ row.bank_account_no || '--' }}</template></el-table-column>
        <el-table-column v-if="!compact" prop="currency" label="币种" width="54" />
        <el-table-column label="当前余额" min-width="98" align="right">
          <template slot-scope="{row}">
            <span :class="{ 'danger-text': Number(row.current_balance) < 0 }">{{ balanceText(row.current_balance) }}</span>
            <el-tooltip v-if="Number(row.current_balance) < 0" content="账户余额为负，请核对期初余额或是否漏记收款" placement="top"><i class="el-icon-warning danger-text" style="margin-left:4px" /></el-tooltip>
            <div v-if="compact" class="secondary">{{ row.currency }}</div>
          </template>
        </el-table-column>
        <el-table-column label="状态" width="68" align="center">
          <template slot-scope="{row}">
            <el-tag :type="row.status==='enabled'?'success':'danger'" size="mini">{{ row.status==='enabled'?'启用':'停用' }}</el-tag>
            <div v-if="compact" class="secondary">排序 {{ row.sort || '--' }}</div>
          </template>
        </el-table-column>
        <el-table-column v-if="!compact" prop="sort" label="排序" width="52" align="center"><template slot-scope="{row}">{{ row.sort || '--' }}</template></el-table-column>
        <el-table-column v-if="!compact" label="更新时间" min-width="146"><template slot-scope="{row}">{{formatDateTime(row.updated_at)}}</template></el-table-column>
        <el-table-column label="操作" width="108" align="center"><template slot-scope="{row}"><el-button v-if="$can('finance.account.manage')" type="text" @click="openEdit(row)">编辑</el-button><el-button v-if="$can('finance.account.manage')" :class="row.status==='enabled'?'danger-text':'success-text'" type="text" @click="toggle(row)">{{ row.status==='enabled'?'停用':'启用' }}</el-button></template></el-table-column>
      </el-table>
      <el-pagination background layout="total, sizes, prev, pager, next, jumper" :current-page="page" :page-size="perPage" :page-sizes="[10,20,50,100]" :total="total" @current-change="p=>{page=p;load()}" @size-change="s=>{perPage=s;page=1;load()}" />
    </section>
    <el-dialog :title="form.id?'编辑资金账户':'新增资金账户'" :visible.sync="dialog" append-to-body width="620px" :close-on-click-modal="false">
      <el-form ref="form" :model="form" :rules="rules" label-width="105px">
        <el-row :gutter="18"><el-col :span="12"><el-form-item label="账户编号"><el-input v-model="form.account_no" disabled class="erp-system-number" placeholder="系统正在预占编号…" /></el-form-item></el-col><el-col :span="12"><el-form-item label="账户名称" prop="account_name"><el-input v-model.trim="form.account_name" /></el-form-item></el-col></el-row>
        <el-row :gutter="18">
          <el-col :span="12">
            <el-form-item label="账户类型" prop="account_type">
              <el-select v-model="form.account_type">
                <el-option v-for="o in editableTypes" :key="o.code" :label="typeOption(o)" :value="o.code" />
              </el-select>
            </el-form-item>
          </el-col>
          <el-col :span="12"><el-form-item label="币种" prop="currency"><paged-record-select v-model="form.currency" :disabled="Boolean(form.movements_exists)" :request="listCurrencies" :columns="[{ prop: 'currency_code', label: '币种编码' }, { prop: 'currency_name', label: '币种名称' }]" :params="{ status: 'enabled' }" value-key="currency_code" :label="currencyLabel" title="选择币种" /><small v-if="form.movements_exists" class="currency-lock">已产生资金流水，币种不可变更；请新建对应币种账户。</small></el-form-item></el-col>
        </el-row>
        <el-row :gutter="18"><el-col :span="12"><el-form-item label="开户行/平台"><el-input v-model.trim="form.bank_name" /></el-form-item></el-col><el-col :span="12"><el-form-item label="银行账号"><el-input v-model.trim="form.bank_account_no" /></el-form-item></el-col></el-row>
        <el-form-item label="备注"><el-input v-model.trim="form.remark" type="textarea" :rows="3" maxlength="1000" show-word-limit /></el-form-item>
      </el-form>
      <span slot="footer"><el-button @click="dialog=false">取消</el-button><el-button class="finance-primary" type="success" :loading="saving" :disabled="!form.id && !reservation" @click="save">保存</el-button></span>
    </el-dialog>
  </div>
</template>
<script>
import { createTabRefreshMixin } from '@/mixins/tabRefresh'
import financeRules from '@/mixins/financeRules'
import { formatMoney as displayMoney } from '../../../utils/money.js'
import PagedRecordSelect from '@/components/common/PagedRecordSelect.vue'
import { erpDateTime } from '../../../utils/dateTime'
import { listFinanceAccounts, createFinanceAccount, updateFinanceAccount, setFinanceAccountStatus, listFinanceCurrencies } from '../../../api/erp/finance'
import { reserveForCreatePage, clearCreatePageReservation } from '../../../utils/documentNumberReservation'
const blank=()=>({id:null,account_no:'',account_name:'',account_type:'',bank_name:'',bank_account_no:'',currency:'CNY',remark:''})
export default {
  mixins: [financeRules, createTabRefreshMixin(function () {
    if (!this.loading && !this.saving) this.load()
  })],
  components: { PagedRecordSelect },
  data:()=>({loading:false,saving:false,dialog:false,rows:[],currencies:[],page:1,perPage:10,total:0,query:{keyword:'',account_name:'',account_type:'',currency:'',status:''},
    form:blank(),reservation:null,originalType:'',compact:true,
    rules:{account_name:[{required:true,message:'请输入账户名称',trigger:'blur'}],account_type:[{required:true,message:'请选择账户类型',trigger:'change'}],currency:[{required:true,message:'请选择币种',trigger:'change'}]}}),
  computed: {
    types() { return this.financeRules.finance_account_types },
    editableTypes() { return this.types.filter(type => type.enabled || type.code === this.originalType) }
  },
  created(){this.load()},
  mounted() {
    if (typeof ResizeObserver === 'undefined') return
    this._tableResize = new ResizeObserver(([entry]) => {
      // 换列会改变卡片高度，延至下一帧以免在同一轮观察中反复触发布局。
      cancelAnimationFrame(this._tableFrame)
      const width = entry.contentRect.width
      if (width) this._tableFrame = requestAnimationFrame(() => { this.compact = width < 1100 })
    })
    this._tableResize.observe(this.$refs.tableCard)
  },
  beforeDestroy() {
    this._tableResize?.disconnect()
    cancelAnimationFrame(this._tableFrame)
  },
  methods: {
    listCurrencies:listFinanceCurrencies,currencyLabel(row){return `${row.currency_code} · ${row.currency_name}`},
    typeLabel(v){return this.types.find(x=>x.code===v)?.label||v},
    typeOption(type) { return type.enabled ? type.label : type.label + '（已停用）' },
    formatDateTime(v){return erpDateTime(v,19)||'—'},
    balanceText(v){return displayMoney(v||0)},
    async load(){this.loading=true;try{const r=await listFinanceAccounts({...this.query,page:this.page,per_page:this.perPage});this.rows=r.data.data||[];this.total=Number(r.data.total||0)}catch(e){this.$message.error(e.userMessage||'资金账户加载失败')}finally{this.loading=false}},
    search(){this.page=1;this.load()},
    reset(){this.query={keyword:'',account_name:'',account_type:'',currency:'',status:''};this.search()},
    async openCreate() {
      const form = blank()
      this.originalType = ''
      form.account_type = this.types.find(type => type.enabled)?.code || ''
      this.form = form
      this.reservation = null
      this.dialog = true
      try {
        const reservation = await reserveForCreatePage('finance_account', '/finance/accounts#create')
        // 慢响应不能回填到下次打开的编辑表单，也不能用上一次的预占令牌保存。
        if (this.form !== form || !this.dialog) return
        if (!reservation.document_no || !reservation.reservation_token) throw new Error('编号预占结果不完整')
        this.reservation = reservation
        form.account_no = reservation.document_no
      } catch (e) {
        if (this.form !== form || !this.dialog) return
        this.dialog = false
        this.$message.error(e.userMessage || '账户编号生成失败')
      }
    },
    openEdit(row) {
      this.reservation = null
      this.originalType = row.account_type
      this.form = { ...blank(), ...row }
      this.dialog = true
    },
    save() {
      if (this.saving || (!this.form.id && !this.reservation)) return
      this.$refs.form.validate(async ok => {
        if (!ok) return
        this.saving = true
        try {
          if (this.form.id) await updateFinanceAccount(this.form.id, this.form)
          else {
            const { reservation_token, creation_session_id } = this.reservation
            await createFinanceAccount({ ...this.form, reservation_token, creation_session_id })
            clearCreatePageReservation(this.reservation)
          }
          this.$message.success('保存成功')
          this.dialog = false
          await this.load()
        } catch (e) {
          this.$message.error(e.userMessage || '保存失败')
        } finally {
          this.saving = false
        }
      })
    },
    async toggle(row){try{await this.$confirm(`确认${row.status==='enabled'?'停用':'启用'}账户“${row.account_name}”？`,'状态确认',{type:'warning'});await setFinanceAccountStatus(row.id,row.status==='enabled'?'disabled':'enabled');this.$message.success('状态已更新');await this.load()}catch(e){if(e!=='cancel')this.$message.error(e.userMessage||'操作失败')}}
  }
}
</script>
<style scoped>
.finance-account-page {
  padding: 26px 26px 40px;
  background: #f7f9fb;
  min-height: calc(100vh - 64px);
  box-sizing: border-box;
  color: #202938;
}
.finance-page-title {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  margin: 0 0 20px;
}
.finance-page-title h1 {
  margin: 0 0 7px;
  font-size: 27px;
  line-height: 1.25;
  color: #151d2b;
}
.finance-page-title p {
  margin: 0;
  font-size: 14px;
  color: #728095;
}
.finance-primary {
  background: #008b4b;
  border-color: #008b4b;
}
.finance-primary:hover,
.finance-primary:focus {
  background: #00763f;
  border-color: #00763f;
}
.finance-filter,
.finance-table-card {
  background: #fff;
  border: 1px solid #e0e6ee;
  border-radius: 6px;
  box-shadow: 0 2px 6px rgba(16,24,40,.04);
}
.finance-filter {
  display: grid;
  grid-template-columns: repeat(5, minmax(0, 1fr)) auto;
  align-items: end;
  gap: 14px 16px;
  padding: 16px 20px;
  margin-bottom: 10px;
}

.finance-filter label {
  display: grid;
  gap: 6px;
  min-width: 0;
  line-height: 18px;
  font-size: 13px;
  font-weight: 500;
  color: #475569;
}

.finance-filter .el-input,
.finance-filter .el-select,
.finance-filter .paged-record-select {
  width: 100%;
  min-width: 0;
  display: block;
  line-height: 1;
}

.finance-filter .el-select ::v-deep .el-input,
.finance-filter .paged-record-select ::v-deep .el-input {
  display: block;
}

.filter-actions {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
}

.filter-actions .el-button {
  height: 32px;
  padding: 0 14px;
  margin-left: 0;
}

.finance-table-card {
  padding: 14px 14px 16px;
}
.account-table {
  width: 100%;
}
.secondary {
  font-size: 12px;
  color: #64748b;
  line-height: 1.6;
}
.account-table ::v-deep .cell {
  padding-inline: 6px;
  overflow-wrap: anywhere;
}
.finance-table-card ::v-deep .el-table th {
  height: 45px;
  background: #f6f8fa;
  color: #2e3746;
  font-weight: 600;
}
.finance-table-card ::v-deep .el-table td {
  height: 45px;
  color: #303946;
}
.finance-table-card ::v-deep .el-table--border:after,
.finance-table-card ::v-deep .el-table--group:after {
  background: #e8edf3;
}
.el-pagination {
  margin: 18px 4px 0;
  text-align: right;
  white-space: normal;
}
.danger-text {
  color: #f04438;
}
.success-text {
  color: #008b4b;
}
@media (max-width: 1440px) {
  .finance-account-page {
    padding-inline: 14px;
  }
  .finance-table-card {
    padding-inline: 8px;
  }
}
@media (max-width: 1260px) {
  .finance-filter {
    grid-template-columns: repeat(3, minmax(0, 1fr));
  }
}
@media (max-width: 820px) {
  .finance-account-page {
    padding: 18px 14px;
  }
  .finance-page-title {
    gap: 14px;
  }
  .finance-filter {
    grid-template-columns: repeat(2, minmax(0, 1fr));
    padding: 18px;
  }
}
@media (max-width: 560px) {
  .finance-page-title {
    flex-direction: column;
  }
  .finance-filter {
    grid-template-columns: 1fr;
  }
  .filter-actions {
    align-items: center;
  }
}
</style>
