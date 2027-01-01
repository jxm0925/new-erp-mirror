<template>
  <el-dialog class="crm-dialog" :title="form.id ? '编辑商机' : '新建商机'" :visible.sync="visible" width="920px" append-to-body :close-on-click-modal="false" :before-close="close">
    <el-alert v-if="error" :title="error" type="error" :closable="false" show-icon />
    <el-form v-loading="loading || customerLoading" label-width="110px" size="small" :disabled="saving || loading || customerLoading || !!error">
      <div class="crm-form-grid">
        <el-form-item label="客户" required><div class="crm-picker-inline"><el-input :value="customer.customer_name" readonly placeholder="请选择客户" /><el-button v-if="!form.id && !sourceLocked && canPickCustomer" @click="$refs.customerPicker.open()">选择</el-button></div></el-form-item>
        <el-form-item label="来源线索"><el-input v-if="form.id || sourceLocked" :value="sourceRows.length ? leadLabel(sourceRows[0]) : '—'" disabled /><paged-record-select v-else v-model="form.source_lead_id" :key="'source-' + session" :request="loadLeads" :params="{ customer_id: form.customer_id, convertible: 1 }" :selected-rows="sourceRows" :columns="leadColumns" :label="leadLabel" title="选择来源线索" placeholder="可选：本客户未转商机的线索（不建线索也可直接新建）" :disabled="!form.customer_id || ($can && !$can('crm.lead.view'))" @select="selectLead" /></el-form-item>
        <el-form-item label="采购需求" class="crm-span-all" :required="demandRequired">
          <el-input v-model.trim="form.demand_summary" type="textarea" :rows="2" maxlength="5000" placeholder="请填写采购需求，或直接粘贴客户微信/淘宝聊天记录（如：开洗浴中心想装软化水、定制550L压力罐）；填完后由 AI 自动提炼「场景 + 产品」" @blur="onContextFieldChange" />
        </el-form-item>
        <el-form-item label="商机名称" class="crm-span-all name-field">
          <div class="name-preview">
            <el-input :value="form.name" :title="form.name" readonly placeholder="由 AI 按「场景 + 产品」自动提炼，无需手动填写" />
            <el-button type="success" class="name-button" :loading="previewPending" @click="suggestName">AI 重新提炼</el-button>
          </div>
          <small class="crm-sub" role="status">{{ nameHint }}</small>
        </el-form-item>
        <el-form-item label="对接人"><el-select v-model="form.contact_id" clearable popper-class="crm-select-popper"><el-option v-for="row in contacts" :key="row.id" :value="row.id" :label="[row.contact_name,row.position].filter(Boolean).join(' / ')" /></el-select></el-form-item>
        <el-form-item label="负责人" required><el-input v-if="ownerLocked" :value="ownerLabel(owner)" disabled /><paged-record-select v-else v-model="form.owner_legacy_id" :key="'owner-' + session" :request="loadOwners" :selected-rows="ownerRows" :columns="ownerColumns" :label="ownerLabel" title="选择负责销售" placeholder="请选择负责销售" :clearable="false" @select="selectOwner" /><small v-if="ownerLocked" class="crm-sub">代班办理，负责人保持原销售</small></el-form-item>
        <el-form-item label="部门"><el-input :value="owner.department_name || ''" disabled /><small class="crm-sub">随负责人带出</small></el-form-item>
        <el-form-item label="业务线"><el-select v-model="form.business_line" clearable filterable popper-class="crm-select-popper" @change="businessLineEdited = true; onContextFieldChange()"><el-option v-for="item in businessLineOptions" :key="item" :value="item" :label="item" /></el-select></el-form-item>
        <el-form-item :label="form.id ? '当前阶段' : '初始阶段'"><el-input :value="(stages.find(item => item.value === form.stage) || {}).label || form.stage_label || ''" disabled /></el-form-item>
        <el-form-item label="客户池"><el-select v-model="form.customer_pool" clearable popper-class="crm-select-popper" @change="poolEdited = true"><el-option v-for="item in pools" :key="item" :value="item" :label="item" /></el-select></el-form-item>
        <el-form-item label="贸易类型"><el-select v-model="form.trade_type" clearable popper-class="crm-select-popper" @change="onContextFieldChange"><el-option v-for="item in metadata.trade_types || []" :key="item" :value="item" :label="item" /></el-select></el-form-item>
        <el-form-item label="币种"><el-select v-model="form.currency" popper-class="crm-select-popper"><el-option v-for="item in currencies" :key="item" :value="item" :label="item" /></el-select></el-form-item>
        <el-form-item label="预计金额"><erp-money-input v-model="form.expected_amount" placeholder="未填写"><template slot="prepend">{{ form.currency }}</template></erp-money-input></el-form-item>
        <el-form-item label="预计成交日期"><el-date-picker v-model="form.expected_close_date" type="date" value-format="yyyy-MM-dd" popper-class="crm-date-popper" /></el-form-item>
        <el-form-item label="下次跟进"><el-date-picker v-model="form.next_contact_at" type="datetime" value-format="yyyy-MM-dd HH:mm:ss" popper-class="crm-date-popper" /></el-form-item>
        <el-form-item v-if="!form.id && (metadata.abilities || {}).file" label="客户来图 / 需求" class="crm-span-all"><crm-attachments ref="attachments" v-model="attachments" @busy="uploading = $event" /></el-form-item>
        <el-form-item v-if="form.id" label="修改说明" required class="crm-span-all"><el-input v-model.trim="form.reason" type="textarea" :rows="2" maxlength="500" /></el-form-item>
      </div>
    </el-form>
    <span slot="footer"><el-button size="small" :disabled="saving" @click="close">取消</el-button><el-button size="small" type="success" :loading="saving" :disabled="loading || customerLoading || uploading || !!error" @click="save">保存商机</el-button></span>
    <customer-picker v-if="visible && !form.id && !sourceLocked && canPickCustomer" :key="session" ref="customerPicker" scene="opportunity_create" @select="selectCustomer" />
  </el-dialog>
</template>
<script>
import { getCrmOpportunityMetadata, getCrmOpportunity, suggestCrmOpportunityName, saveCrmOpportunity, listCrmOpportunityOwners, listCrmLeads, crmError } from '@/api/erp/crm'
import { getSalesCustomer } from '@/api/erp/sales'
import { poolNames, defaultCustomerPool, crmCurrencyOptions, businessLineOptions, inferTradeType, stageOptions } from '@/utils/crmProgress'
import { erpDateTime } from '@/utils/dateTime'
import CustomerPicker from '@/components/sales/CustomerPicker.vue'
import PagedRecordSelect from '@/components/common/PagedRecordSelect.vue'
import CrmAttachments from './CrmAttachments.vue'
import '@/styles/crm.css'
const blank = (currency = '') => ({ id: null, version: null, customer_id: null, source_lead_id: null, source_lead_version: null, name: '', contact_id: null, owner_legacy_id: null, department_legacy_id: null, business_line: '', customer_pool: '', stage: '', trade_type: '', currency, expected_amount: null, expected_close_date: null, demand_summary: '', next_contact_at: null, next_plan: '', reason: '', request_key: `opportunity-${Date.now()}-${Math.random().toString(36).slice(2)}` })
const blankNaming = () => ({ fingerprint: '', source: '', model_name: '', pending: '', failed: '', request: null })
export default {
  name: 'CrmOpportunityFormDialog',
  components: { CustomerPicker, PagedRecordSelect, CrmAttachments },
  data: () => ({ visible: false, loading: false, customerLoading: false, saving: false, uploading: false, session: 0, customerSequence: 0, nameSequence: 0, naming: blankNaming(), error: '', metadata: {}, form: blank(), customer: {}, owner: {}, contacts: [], sourceLocked: false, sourceRows: [], leadPrefill: null, ownerRows: [], attachments: [], savedSelection: {}, poolEdited: false, businessLineEdited: false, automaticBusinessLine: '', leadColumns: [{ prop: 'lead_no', label: '线索编号' }, { prop: 'demand_summary', label: '需求' }, { prop: 'owner_name', label: '负责人' }], ownerColumns: [{ prop: 'name', label: '负责销售' }, { prop: 'department_name', label: '部门' }] }),
  computed: {
    demandRequired() { return !this.form.name },
    nameFingerprint() {
      const { customer_id, source_lead_id, business_line, demand_summary, trade_type } = this.form
      return JSON.stringify([customer_id, source_lead_id, business_line || '', demand_summary || '', trade_type || ''])
    },
    previewPending() { return this.naming.pending === this.nameFingerprint },
    nameHint() {
      if (this.previewPending) return '正在由 AI 提炼商机名称…'
      if (this.naming.failed === this.nameFingerprint) return '暂时无法预览，保存时将自动提炼'
      if (this.naming.fingerprint !== this.nameFingerprint) return this.form.name ? '资料已变更，保存时将重新提炼' : '由 AI 按「场景 + 产品」自动提炼（无场景默认「通用」，无产品默认「咨询」）'
      if (this.naming.source === 'ai') return this.naming.model_name ? `AI 自动提炼（${this.naming.model_name}）· 场景 + 产品` : 'AI 自动提炼 · 场景 + 产品'
      if (this.naming.source === 'rule') return '规则兜底提炼（AI 暂不可用时自动切换）· 场景 + 产品'
      return '当前商机名称 · 可按「场景 + 产品」重新提炼'
    },
    department() { return this.form.department_legacy_id || this.owner.department_legacy_id || null },
    currencies() { return crmCurrencyOptions(this.metadata, this.savedSelection.currency) },
    pools() { return poolNames(this.metadata, 'opportunity', this.savedSelection.customer_pool, this.department) },
    stages() { return stageOptions(this.metadata, 'opportunity', this.form, this.form.stage, this.form.stage_label) },
    defaultOwner() {
      const actor = this.metadata.current_user || {}
      return actor.is_sales === false ? {} : actor
    },
    canViewCustomers() { return this.$can(['sales.customer', 'sales.customer.view']) },
    canPickCustomer() { return this.canViewCustomers && this.$can('crm.opportunity.create') },
    delegatedCustomer() {
      const abilities = this.customer.abilities || {}
      return this.customer.relation === 'delegate' || abilities.relation === 'delegate' ||
        (!this.form.id && !this.sourceLocked && abilities.opportunity_create_relation === 'delegate')
    },
    ownerLocked() { return !!this.form.delegated || !!(this.sourceRows[0] && this.sourceRows[0].delegated) || this.delegatedCustomer },
    sourceBusinessLines() {
      const normalize = rows => [...new Set((Array.isArray(rows) ? rows : []).filter(item => typeof item === 'string').map(item => item.trim()).filter(Boolean))]
      const leadLines = normalize((this.sourceRows[0] || {}).customer_business_lines)
      return leadLines.length ? leadLines : normalize(this.customer.business_lines)
    },
    businessLineOptions() { return businessLineOptions(this.metadata, this.department, this.savedSelection.business_line) }
  },
  watch: {
    'form.demand_summary'(value) {
      if (!value && !this.form.id && !this.form.source_lead_id) this.resetNaming()
    }
  },
  deactivated() { if (this.visible && !this.uploading) this.close() },
  beforeDestroy() { this.session += 1 },
  methods: {
    loadLeads: listCrmLeads,
    loadOwners: listCrmOpportunityOwners,
    leadLabel(row) { return [row.lead_no,row.demand_summary].filter(Boolean).join(' / ') },
    ownerLabel(row) { return [row.name,row.department_name].filter(Boolean).join(' / ') },
    async open({ id = null, customer = null, lead = null } = {}) {
      if (!id && !lead && !this.canPickCustomer) return this.$message.warning('直接新建商机需要商机创建和客户查看权限')
      const session = ++this.session
      if (this.$refs.attachments) this.$refs.attachments.reset()
      this.visible = true
      this.loading = true
      this.customerLoading = false
      this.saving = false
      this.uploading = false
      this.error = ''
      this.form = blank()
      this.metadata = {}
      this.naming = blankNaming()
      this.savedSelection = {}
      this.poolEdited = false
      this.businessLineEdited = false
      this.automaticBusinessLine = ''
      this.customer = {}
      this.owner = {}
      this.contacts = []
      this.sourceRows = []
      this.leadPrefill = null
      this.ownerRows = []
      this.attachments = []
      this.sourceLocked = !!lead
      try {
        const [meta, detail] = await Promise.all([getCrmOpportunityMetadata(), id ? getCrmOpportunity(id) : Promise.resolve(null)])
        if (session !== this.session || !this.visible) return
        this.metadata = meta.data.data || meta.data
        if (detail) {
          this.form = { ...blank(), ...(detail.data.data || detail.data), reason: '' }
          this.form.currency = this.form.currency || this.metadata.base_currency
          this.savedSelection = { customer_pool: this.form.customer_pool, business_line: this.form.business_line, currency: this.form.currency }
          this.owner = this.form.delegated_owner || { id: this.form.owner_legacy_id, name: this.form.owner_name, department_legacy_id: this.form.department_legacy_id, department_name: this.form.department_name }
          this.ownerRows = [this.owner]
          if (this.form.source_lead) this.sourceRows = [this.form.source_lead]
          if (this.form.delegated || !this.canViewCustomers) {
            this.customer = this.form.customer || { id: this.form.customer_id, customer_name: this.form.customer_name }
            this.contacts = this.form.contacts || []
          } else await this.selectCustomer(this.form.customer || { id: this.form.customer_id, customer_name: this.form.customer_name }, true)
        } else {
          this.form.currency = this.metadata.base_currency
          this.selectOwner(this.defaultOwner)
          if (lead && (lead.delegated || !this.canViewCustomers || (lead.customer && lead.customer.visible === false))) {
            this.form.customer_id = lead.customer_id
            this.customer = { ...lead.customer, id: lead.customer_id, customer_name: lead.customer_name }
            this.contacts = lead.contact_id ? [{ id: lead.contact_id, contact_name: lead.contact_name }] : []
          } else if (customer || lead) await this.selectCustomer(customer || { ...lead.customer, id: lead.customer_id, customer_name: lead.customer_name }, true)
          if (session !== this.session || !this.visible) return
          if (lead) this.selectLead(lead)
        }
        if (session === this.session) {
          if (id) this.naming.fingerprint = this.nameFingerprint
          this.initialStage()
          this.form.next_contact_at = erpDateTime(this.form.next_contact_at) || null
          this.form.expected_close_date = erpDateTime(this.form.expected_close_date, 10) || null
        }
      } catch (error) { if (session === this.session) this.error = crmError(error, '商机资料加载失败') }
      finally { if (session === this.session) this.loading = false }
    },
    async selectCustomer(row, preserve = false) {
      if (!row) return
      const session = this.session
      const sequence = ++this.customerSequence
      const changedCustomer = !preserve && !this.form.id && String(this.form.customer_id) !== String(row.id)
      const wasDelegated = this.delegatedCustomer
      this.customerLoading = true
      this.customer = row
      this.form.customer_id = row.id
      this.contacts = []
      if (changedCustomer) {
        // 先同步解除来源，客户详情加载失败也不能把旧线索和旧联系人提交给新客户。
        if (wasDelegated) this.selectOwner(this.defaultOwner)
        this.selectLead(null)
        this.form.contact_id = null
      } else this.prefillBusinessLine()
      try {
        const { data } = await getSalesCustomer(row.id)
        if (session !== this.session || sequence !== this.customerSequence || !this.visible) return
        if (!this.form.id && !this.sourceLocked && !(data.abilities || {}).opportunity_create_relation) {
          this.clearDirectCustomer()
          return this.$message.warning('该客户已不可直接新建商机，请重新选择')
        }
        this.customer = data
        this.contacts = (data.contacts || []).filter(item => item.status !== 'disabled')
        this.prefillBusinessLine()
        if (this.delegatedCustomer && !this.form.id) {
          this.selectOwner({ id: data.owner_legacy_id, name: data.owner_name, department_legacy_id: data.owner_department_legacy_id || data.department_legacy_id, department_name: data.owner_department_name })
        }
        // 先填需求再选客户时，等客户类型、业务线和代班归属就绪后再提炼，避免沿用无客户时的预览。
        if (!preserve && !this.form.id && !this.form.source_lead_id && this.form.demand_summary) this.suggestName()
      } catch (error) {
        if (session !== this.session || sequence !== this.customerSequence || !this.visible) return
        if (!this.form.id && !this.sourceLocked) this.clearDirectCustomer()
        this.$message.error(crmError(error, '客户联系人加载失败'))
      } finally { if (session === this.session && sequence === this.customerSequence) this.customerLoading = false }
    },
    clearDirectCustomer() {
      const delegated = this.delegatedCustomer
      this.customer = {}
      this.form.customer_id = null
      this.selectLead(null)
      this.form.contact_id = null
      if (delegated) this.selectOwner(this.defaultOwner)
    },
    resetNaming() {
      this.nameSequence += 1
      this.naming = blankNaming()
      this.form.name = ''
    },
    selectLead(row) {
      this.resetNaming()
      if (this.leadPrefill) {
        const { values, owner, previousOwner } = this.leadPrefill
        if (this.owner === owner) this.setOwner(previousOwner)
        const defaults = blank(this.metadata.base_currency)
        defaults.trade_type = inferTradeType(this.owner, this.metadata)
        // 只撤回仍等于线索带入值的字段。人工改过金额时须保留它对应的币种。
        const amountEdited = this.form.expected_amount !== values.expected_amount && this.form.expected_amount != null && this.form.expected_amount !== ''
        for (const [key, value] of Object.entries(values)) {
          if (this.form[key] === value && !(key === 'currency' && amountEdited)) this.form[key] = defaults[key]
        }
        this.leadPrefill = null
      }
      this.form.source_lead_id = row ? row.id : null
      this.form.source_lead_version = row ? row.version : null
      this.sourceRows = row ? [row] : []
      this.prefillBusinessLine()
      if (!row) return
      const values = {
        demand_summary: row.demand_summary || '',
        contact_id: row.contact_id || null,
        expected_amount: row.expected_amount ?? null,
        currency: row.currency || this.metadata.base_currency,
        trade_type: row.trade_type || inferTradeType(row, this.metadata),
        next_contact_at: erpDateTime(row.next_contact_at) || null,
        next_plan: row.next_plan || ''
      }
      const previousOwner = this.owner
      // 来源线索的历史金额不能直接套用其他币种，须由录入人重新确认。
      if (!this.currencies.includes(values.currency)) {
        this.$message.warning(`线索币种 ${values.currency} 已停用，请重新选择币种并填写预计金额`)
        values.currency = ''
        values.expected_amount = null
      }
      if (row.owner_legacy_id) this.setOwner({ id: row.owner_legacy_id, name: row.owner_name, department_legacy_id: row.department_legacy_id, department_name: row.department_name, trade_type: row.trade_type })
      Object.assign(this.form, values)
      this.leadPrefill = { values, owner: this.owner, previousOwner }
      this.suggestName()
    },
    onContextFieldChange() {
      if (!this.saving && !this.loading && !this.customerLoading && this.form.demand_summary && this.nameFingerprint !== this.naming.fingerprint) {
        this.suggestName()
      }
    },
    suggestName() {
      if (this.saving || this.previewPending) return
      const { id, customer_id, source_lead_id, business_line, trade_type, demand_summary } = this.form
      if (!id && !source_lead_id && !demand_summary) return this.$message.warning('请先填写采购需求，再提炼商机名称')
      // 仅传当前入口对象，关联线索与客户由后端按登记关系和销售可见范围补充。
      const subject = id ? { opportunity_id: id } : source_lead_id ? { source_lead_id } : { customer_id }
      const session = this.session
      const sequence = ++this.nameSequence
      const fingerprint = this.nameFingerprint
      const current = () => this.visible && session === this.session && sequence === this.nameSequence
      this.naming.pending = fingerprint
      this.naming.failed = ''
      this.naming.request = suggestCrmOpportunityName({ ...subject, business_line, trade_type, demand_summary })
        .then(({ data }) => {
          if (!current() || fingerprint !== this.nameFingerprint) return
          const result = data.data || data
          if (!result.name || !['ai', 'rule'].includes(result.source)) {
            this.naming.failed = fingerprint
            return
          }
          this.form.name = result.name
          this.naming.fingerprint = fingerprint
          this.naming.source = result.source
          this.naming.model_name = result.model_name || ''
        })
        .catch(() => { if (current() && fingerprint === this.nameFingerprint) this.naming.failed = fingerprint })
        .finally(() => { if (current()) this.naming.pending = '' })
    },
    prefillBusinessLine() {
      if (this.form.id || this.businessLineEdited) return
      // 切换来源只替换自动带入值，人工选择和主动清空始终保留。
      if (this.automaticBusinessLine && this.form.business_line === this.automaticBusinessLine) this.form.business_line = ''
      this.automaticBusinessLine = ''
      if (this.form.business_line) return
      if (this.sourceBusinessLines.length === 1 && this.businessLineOptions.includes(this.sourceBusinessLines[0])) {
        this.form.business_line = this.sourceBusinessLines[0]
        this.automaticBusinessLine = this.sourceBusinessLines[0]
      }
    },
    setOwner(row) {
      this.owner = row
      this.ownerRows = row.id ? [row] : []
      this.form.owner_legacy_id = row.id || null
      this.form.department_legacy_id = row.department_legacy_id || null
      // 手选、来源线索和代班客户都会设置负责人，在同一入口核对归属部门。
      if (!this.form.id && !this.poolEdited) {
        this.form.customer_pool = defaultCustomerPool(this.metadata, 'opportunity', this.department, this.pools)
      } else if (!this.pools.includes(this.form.customer_pool)) this.form.customer_pool = ''
      if (!this.businessLineOptions.includes(this.form.business_line)) this.form.business_line = ''
      this.prefillBusinessLine()
      this.initialStage()
    },
    selectOwner(row) {
      if (!row) return
      this.setOwner(row)
      this.form.trade_type = inferTradeType(row, this.metadata)
    },
    initialStage() { if (!this.form.id) this.form.stage = (stageOptions(this.metadata, 'opportunity', this.form)[0] || {}).value || '' },
    close() { if (this.saving) return; this.session += 1; this.visible = false; if (this.$refs.attachments) this.$refs.attachments.reset() },
    async save() {
      if (this.saving || this.loading || this.customerLoading || this.uploading || this.error) return
      const form = { ...this.form }
      if (!form.id && !form.source_lead_id && !this.canPickCustomer) return this.$message.warning('直接新建商机需要商机创建和客户查看权限')
      if (!form.customer_id || !form.owner_legacy_id || (form.id && !form.reason)) return this.$message.warning(form.id ? '请填写客户、负责人及修改说明' : '请填写客户和负责人')
      if (!form.currency || !this.currencies.includes(form.currency)) return this.$message.warning('请选择可用币种')
      if (form.expected_amount !== null && form.expected_amount !== '' && (!Number.isFinite(Number(form.expected_amount)) || Number(form.expected_amount) < 0)) return this.$message.warning('预计金额须为不小于零的数字')
      form.expected_amount = form.expected_amount === '' ? null : form.expected_amount
      form.files = this.attachments.map(file => ({ attachment_id: file.id, category: 'requirement', status: 'current' }))
      if (form.id) { delete form.source_lead_id; delete form.stage }
      if (!form.source_lead_id) delete form.source_lead_version
      const session = this.session
      this.saving = true
      try {
        // 同一份输入只等待已发出的预览。需求变更时直接交给保存接口，不能沿用旧标题。
        if (this.previewPending) await this.naming.request
        if (session !== this.session) return
        if (!form.demand_summary && (!this.form.name || (!form.id && !form.source_lead_id))) {
          return this.$message.warning('请填写采购需求，以便自动提炼商机名称')
        }
        form.regenerate_name = !this.form.name || this.naming.fingerprint !== this.nameFingerprint || this.naming.failed === this.nameFingerprint
        if (!form.regenerate_name && this.naming.source) {
          form.name = this.form.name
          if (form.id) form.name_previewed = true
        } else delete form.name
        const { data } = await saveCrmOpportunity(form)
        if (session !== this.session) return
        this.visible = false
        this.$message.success('商机已保存')
        this.$emit('saved', data.data || data)
      } catch (error) { if (session === this.session) this.$message.error(crmError(error, '商机保存失败')) }
      finally { if (session === this.session) this.saving = false }
    }
  }
}
</script>

<style scoped>
.name-field,
.name-preview,
.name-preview .el-input {
  min-width: 0;
}
.name-preview {
  display: grid;
  grid-template-columns: minmax(0, 1fr) auto;
  gap: 8px;
  align-items: center;
}
.name-field .crm-sub {
  overflow-wrap: anywhere;
}
.name-preview .name-button {
  background-color: #008b4b;
  border-color: #008b4b;
  color: #fff;
}
.name-button:not(.is-disabled):hover,
.name-button:not(.is-disabled):focus {
  background-color: #00763f;
  border-color: #00763f;
}
.name-button.is-disabled {
  opacity: 0.6;
}
@media (max-width: 640px) {
  .name-preview {
    grid-template-columns: minmax(0, 1fr);
  }
  .name-preview .name-button {
    justify-self: end;
  }
}
.crm-picker-inline {
  display: flex;
  align-items: center;
  gap: 8px;
  flex-wrap: nowrap;
}
.crm-picker-inline .el-input {
  flex: 1;
  min-width: 0;
}
.crm-picker-inline .el-button {
  flex-shrink: 0;
}
</style>
