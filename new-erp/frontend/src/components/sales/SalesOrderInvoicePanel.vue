<template>
  <div v-loading="loading" class="sales-invoice-panel">
    <div class="invoice-toolbar">
      <div><b>给客户开发票</b><span class="muted">销售提交申请，财务开票后在这里能看到发票号和发票文件</span></div>
      <div>
        <el-button v-if="info.can_create" size="small" type="success" icon="el-icon-plus" :disabled="!canRequest" @click="openCreate">申请开票</el-button>
        <el-button size="small" @click="load">刷新</el-button>
      </div>
    </div>
    <el-alert v-if="error" :title="error" type="error" :closable="false" show-icon />
    <el-alert v-else-if="info.request_blocker" :title="info.request_blocker" type="info" :closable="false" show-icon />
    <dl v-if="summary" class="invoice-facts">
      <div><dt>订单应收</dt><dd>{{ currency }} {{ money(summary.receivable_amount) }}</dd></div>
      <div><dt>已开票</dt><dd class="green">{{ currency }} {{ money(summary.invoiced_amount) }}</dd></div>
      <div><dt>开票中</dt><dd class="orange">{{ currency }} {{ money(summary.pending_amount) }}</dd></div>
      <div><dt>还能申请</dt><dd>{{ currency }} {{ money(summary.available_amount) }}</dd></div>
    </dl>
    <el-table :data="info.requests || []" border size="small" empty-text="还没有开票申请">
      <el-table-column label="申请单号" min-width="124"><template slot-scope="{row}"><span class="font-mono">{{ row.request_no }}</span><div class="muted">{{ row.requested_by_name || '-' }} · {{ date(row.created_at) }}</div></template></el-table-column>
      <el-table-column label="开票资料 / 资金账户" min-width="145">
        <template slot-scope="{row}">
          <div>{{ row.invoice_type_label }}</div>
          <div class="muted">{{ row.invoice_title }}<template v-if="row.invoice_tax_no"> · {{ row.invoice_tax_no }}</template></div>
          <div>{{ row.finance_account_name_snapshot || '-' }}</div>
          <div v-if="row.finance_account_no_snapshot" class="muted">{{ row.finance_account_no_snapshot }}</div>
        </template>
      </el-table-column>
      <el-table-column label="开票金额 / 状态" min-width="110" align="right">
        <template slot-scope="{row}">
          <b>{{ row.currency }} {{ money(row.amount) }}</b>
          <div class="muted">税率 {{ Number(row.tax_rate) }}%</div>
          <el-tag size="mini" :type="statusTone(row.status)">{{ row.status_label }}</el-tag>
        </template>
      </el-table-column>
      <el-table-column label="发票号 / 财务处理" min-width="130">
        <template slot-scope="{row}">
          <template v-if="row.status === 'issued'">
            <b class="font-mono">{{ row.invoice_no }}</b> <span class="muted">{{ row.invoice_date }}</span>
            <div><el-button v-for="file in row.attachments" :key="file.id" type="text" size="mini" icon="el-icon-document" @click="openFile(row, file)">{{ file.original_name }}</el-button></div>
          </template>
          <span v-else-if="row.status === 'rejected'" class="red">驳回：{{ row.handle_remark || '-' }}</span>
          <span v-else-if="row.status === 'pending'" class="muted">等待财务开票</span>
          <span v-else class="muted">{{ row.handled_by_name || '' }} 已撤回</span>
          <div v-if="row.remark" class="muted">备注：{{ row.remark }}</div>
        </template>
      </el-table-column>
      <el-table-column v-if="info.can_create" label="操作" width="70"><template slot-scope="{row}"><el-button v-if="row.status === 'pending'" type="text" size="mini" @click="withdraw(row)">撤回</el-button></template></el-table-column>
    </el-table>

    <el-dialog title="申请开票" :visible.sync="dialogVisible" width="min(640px, calc(100vw - 32px))" append-to-body :close-on-click-modal="false">
      <el-form ref="form" :model="form" :rules="rules" label-width="110px" size="small">
        <el-form-item label="发票类型" prop="invoice_type">
          <el-radio-group v-model="form.invoice_type"><el-radio label="vat_normal">增值税普通发票</el-radio><el-radio label="vat_special">增值税专用发票</el-radio></el-radio-group>
        </el-form-item>
        <el-form-item label="资金账户" prop="finance_account_id">
          <paged-record-select v-model="form.finance_account_id" :request="listAccounts" :selected-rows.sync="accounts" :label="accountLabel" :columns="[{ prop: 'account_no', label: '账户编号' }, { prop: 'account_name', label: '账户名称' }, { prop: 'currency', label: '币种' }]" title="选择资金账户" placeholder="请选择资金账户" />
        </el-form-item>
        <el-form-item label="发票抬头" prop="invoice_title"><el-input v-model.trim="form.invoice_title" maxlength="200" placeholder="公司全称或个人姓名" /></el-form-item>
        <el-form-item label="纳税人识别号" prop="invoice_tax_no"><el-input v-model.trim="form.invoice_tax_no" maxlength="60" placeholder="请填写纳税人识别号" /></el-form-item>
        <el-form-item label="地址、电话" prop="invoice_address_phone"><el-input v-model.trim="form.invoice_address_phone" maxlength="300" :placeholder="isSpecial ? '专票必填' : '选填'" /></el-form-item>
        <el-form-item label="开户行及账号" prop="invoice_bank_account"><el-input v-model.trim="form.invoice_bank_account" maxlength="300" :placeholder="isSpecial ? '专票必填' : '选填'" /></el-form-item>
        <el-form-item label="收票邮箱" prop="invoice_email"><el-input v-model.trim="form.invoice_email" maxlength="160" placeholder="电子发票发到这个邮箱（选填）" /></el-form-item>
        <el-form-item label="开票金额" prop="amount">
          <el-input v-model.trim="form.amount" inputmode="decimal" placeholder="0.00" style="width: 200px" @blur="form.amount = settlementAmount(form.amount) || form.amount" />
          <span class="muted amount-hint">最多 {{ currency }} {{ money(summary && summary.available_amount) }}（含税）</span>
        </el-form-item>
        <el-form-item label="税率">
          <el-select v-model="form.tax_rate" style="width: 200px"><el-option v-for="rate in taxRates" :key="rate" :label="`${rate}%`" :value="rate" /></el-select>
          <span v-if="form.amount && invoiceAmounts.net" class="muted amount-hint">未税 {{ currency }} {{ money(invoiceAmounts.net) }}，税额 {{ currency }} {{ money(invoiceAmounts.tax) }}</span>
        </el-form-item>
        <el-form-item label="备注"><el-input v-model.trim="form.remark" type="textarea" :rows="2" maxlength="500" placeholder="例如：开票内容写“机械设备”、随货寄出纸票等" /></el-form-item>
        <el-form-item label=""><el-checkbox v-model="form.save_to_customer">同时保存为该客户的开票资料，下次自动带出</el-checkbox></el-form-item>
      </el-form>
      <span slot="footer"><el-button @click="dialogVisible = false">取消</el-button><el-button type="success" :loading="saving" @click="submit">提交申请</el-button></span>
    </el-dialog>
  </div>
</template>

<script>
import { formatMoney as displayMoney, settlementAmount } from '../../utils/money.js'
import { splitGrossInvoiceAmount } from '../../utils/financeInvoiceAmount.js'
import { getSalesOrderInvoiceRequests, listSalesInvoiceAccounts, createSalesOrderInvoiceRequest, withdrawSalesInvoiceRequest, downloadSalesInvoiceFile } from '@/api/erp/sales'
import PagedRecordSelect from '@/components/common/PagedRecordSelect.vue'
import financeRules from '@/mixins/financeRules'

const required = message => [{ required: true, message, trigger: 'blur' }]

export default {
  mixins: [financeRules],
  components: { PagedRecordSelect },
  props: { orderId: { type: [Number, String], required: true } },
  data() {
    return {
      loading: false, saving: false, error: '', info: {}, dialogVisible: false, loadSequence: 0,
      accounts: [],
      form: this.emptyForm()
    }
  },
  computed: {
    currency() { return this.summary?.currency || '' },
    summary() { return this.info.summary || null },
    isSpecial() { return this.form.invoice_type === 'vat_special' },
    maxCents() { return BigInt((settlementAmount(this.summary && this.summary.available_amount) || '0').replace('.', '')) },
    canRequest() {
      return !this.loading && !this.financeRulesLoading && !this.error && this.info.can_create === true && this.info.can_request === true && this.maxCents > 0n
    },
    invoiceAmounts() { return splitGrossInvoiceAmount(this.form.amount, this.form.tax_rate) },
    rules() {
      const special = this.isSpecial
      return {
        invoice_type: [{ required: true, message: '请选择发票类型', trigger: 'change' }],
        finance_account_id: [{ required: true, message: '请选择资金账户', trigger: 'change' }],
        invoice_title: required('请填写发票抬头'),
        invoice_tax_no: required('请填写纳税人识别号'),
        invoice_address_phone: special ? required('专票必须填写地址、电话') : [],
        invoice_bank_account: special ? required('专票必须填写开户行及账号') : [],
        invoice_email: [{ type: 'email', message: '邮箱格式不对', trigger: 'blur' }],
        amount: [{ required: true, message: '请填写开票金额', trigger: 'change' }]
      }
    }
  },
  watch: {
    orderId: { immediate: true, handler() { this.load() } },
    canRequest(value) { this.$emit('availability', this.orderId, value) }
  },
  methods: {
    settlementAmount,
    emptyForm() { return { invoice_type: '', finance_account_id: null, invoice_title: '', invoice_tax_no: '', invoice_address_phone: '', invoice_bank_account: '', invoice_email: '', amount: undefined, tax_rate: null, remark: '', save_to_customer: true } },
    listAccounts(params) { return listSalesInvoiceAccounts(this.orderId, params) },
    accountLabel(row) { return `${row.account_name}（${row.currency}）` },
    money(v) { return displayMoney(v || 0) },
    date(v) { return v ? String(v).slice(0, 10) : '-' },
    statusTone(v) { return ({ pending: 'warning', issued: 'success', rejected: 'danger', withdrawn: 'info' })[v] || 'info' },
    async load() {
      const sequence = ++this.loadSequence
      this.info = {}
      if (!this.orderId) return
      this.loading = true
      this.error = ''
      try {
        const { data } = await getSalesOrderInvoiceRequests(this.orderId)
        if (sequence !== this.loadSequence || this._isDestroyed) return
        this.info = data.data || {}
        this.$emit('loaded', this.info)
      } catch (e) {
        if (sequence !== this.loadSequence || this._isDestroyed) return
        this.error = e.userMessage || '开票信息加载失败，请重试。'
      } finally { if (sequence === this.loadSequence) this.loading = false }
    },
    openCreate() {
      if (!this.canRequest || this.saving) return
      const d = this.info.billing_defaults || {}
      this.accounts = this.info.receipt_accounts || []
      this.form = { ...this.emptyForm(), tax_rate: Math.max(...this.taxRates), finance_account_id: this.accounts.length === 1 ? this.accounts[0].id : null, invoice_title: d.invoice_title || '', invoice_tax_no: d.invoice_tax_no || '', invoice_address_phone: d.invoice_address_phone || '', invoice_bank_account: d.invoice_bank_account || '', invoice_email: d.invoice_email || '', amount: settlementAmount(this.summary && this.summary.available_amount) }
      this.dialogVisible = true
      this.$nextTick(() => this.$refs.form && this.$refs.form.clearValidate())
    },
    submit() {
      this.$refs.form.validate(async valid => {
        if (!valid || !this.canRequest || this.saving) return
        const amount = settlementAmount(this.form.amount)
        const cents = BigInt((amount || '0').replace('.', ''))
        if (cents <= 0n || cents > this.maxCents) return this.$message.warning('开票金额须大于零且不超过剩余可开票金额')
        this.saving = true
        try {
          const { data } = await createSalesOrderInvoiceRequest(this.orderId, { ...this.form, amount })
          this.$message.success(data.message || '开票申请已提交')
          this.dialogVisible = false
          this.load()
        } catch (e) {
          this.$message.error(e.userMessage || '提交失败')
        } finally { this.saving = false }
      })
    },
    async withdraw(row) {
      try { await this.$confirm(`撤回开票申请 ${row.request_no}？`, '撤回申请', { type: 'warning' }) } catch { return }
      try {
        await withdrawSalesInvoiceRequest(row.id)
        this.$message.success('已撤回')
        this.load()
      } catch (e) { this.$message.error(e.userMessage || '撤回失败') }
    },
    async openFile(row, file) {
      try {
        const res = await downloadSalesInvoiceFile(row.id, file.id)
        const url = URL.createObjectURL(new Blob([res.data], { type: res.headers && res.headers['content-type'] }))
        const a = document.createElement('a')
        a.href = url
        a.target = '_blank'
        if (!/pdf|image/.test((res.headers && res.headers['content-type']) || '')) a.download = file.original_name
        a.click()
        setTimeout(() => URL.revokeObjectURL(url), 60000)
      } catch (e) { this.$message.error(e.userMessage || '文件打开失败') }
    }
  }
}
</script>

<style scoped>
.sales-invoice-panel,
.invoice-toolbar > div,
.invoice-facts div {
  min-width: 0;
  box-sizing: border-box;
  overflow-wrap: anywhere;
}
.invoice-toolbar { display: flex; flex-wrap: wrap; justify-content: space-between; align-items: center; gap: 12px; margin-bottom: 12px; }
.invoice-toolbar b { margin-right: 10px; }
.muted { color: #8a94a6; font-size: 12px; }
.invoice-facts { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 10px; margin: 12px 0; }
.invoice-facts div { border: 1px solid #e5eaf0; border-radius: 4px; padding: 10px 14px; }
.invoice-facts dt { color: #64748b; font-size: 12px; margin-bottom: 6px; }
.invoice-facts dd { margin: 0; font-size: 18px; font-weight: 600; color: #17233b; }
.green { color: #009b50 !important; }
.orange { color: #f97316 !important; }
.red { color: #dc2626; }
.amount-hint { margin-left: 10px; }
.font-mono { font-family: Menlo, Consolas, monospace; }
.sales-invoice-panel .el-button--text {
  max-width: 100%;
  white-space: normal;
  overflow-wrap: anywhere;
  color: #008b4b;
}
@media (max-width: 1180px) {
  .invoice-facts {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
}
@media (max-width: 760px) { .invoice-facts { grid-template-columns: repeat(2, minmax(0, 1fr)); } .invoice-toolbar { flex-direction: column; align-items: flex-start; } }
</style>
