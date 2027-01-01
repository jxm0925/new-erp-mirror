<template>
  <div class="pr-grid">
    <div class="pr-tools-line pr-wide">
      <span>启用钉钉报销 / 付款同步</span>
      <el-switch v-model="enabled" active-color="#008b4b" :disabled="busy" />
    </div>
    <section class="pr-field pr-wide templates">
      <div class="pr-tools-line template-head">
        <strong>报销 / 付款审批模板 <b v-if="enabled">*</b></strong>
        <span class="pr-pill green">已选 {{ selectedCodes.length }} / 50</span>
        <el-button type="success" size="small" :icon="templates ? 'el-icon-refresh' : 'el-icon-download'"
          :loading="loading" :disabled="busy || !dingtalkEnabled" @click="loadTemplates">
          {{ templates ? '刷新审批模板' : '从钉钉拉取审批模板' }}
        </el-button>
      </div>
      <span v-if="!dingtalkEnabled" class="pr-hint">请先在「系统配置 → 第三方服务」中启用钉钉企业应用，再拉取模板。</span>
      <div v-if="templateError" class="notice" role="alert">{{ templateError }}</div>
      <div v-if="unmatchedCodes.length" class="notice">
        <strong>非标准 PROC- 编码或未在企业模板中匹配</strong>
        <div v-for="code in unmatchedCodes" :key="code" class="pr-tools-line unmatched">
          <span>{{ code }}</span>
          <el-button type="text" size="mini" :disabled="busy" @click="toggleCode(code, false)">移除</el-button>
        </div>
      </div>
      <div v-if="templates" class="template-panel">
        <div class="pr-tools-line template-filters">
          <el-input v-model="keyword" size="small" prefix-icon="el-icon-search" clearable
            placeholder="搜索模板名称或 PROC- 编码" @input="page = 1" />
          <div class="template-switch">
            <button type="button" :aria-pressed="!financeOnly" @click="filterFinance(false)">全部模板</button>
            <button type="button" :aria-pressed="financeOnly" @click="filterFinance(true)">仅财务相关</button>
          </div>
        </div>
        <div v-if="filteredTemplates.length" class="template-grid">
          <el-checkbox v-for="item in visibleTemplates" :key="item.process_code" class="template-option"
            :value="selectedCodes.includes(item.process_code)"
            :disabled="busy || loading || (selectedCodes.length >= 50 && !selectedCodes.includes(item.process_code))"
            @change="toggleCode(item.process_code, $event)">
            <strong>{{ item.name || '未命名模板' }}</strong>
            <span>{{ item.process_code }}</span>
            <span>最近修改 {{ item.updated_at || '暂无记录' }}</span>
          </el-checkbox>
        </div>
        <div v-else class="pr-tools-empty">{{ templates.length ? '没有符合条件的模板' : '未找到可见的企业审批模板' }}</div>
        <el-pagination v-if="filteredTemplates.length > pageSize" class="pr-tools-pager" background
          layout="total, prev, pager, next" :pager-count="5" :total="filteredTemplates.length"
          :page-size="pageSize" :current-page.sync="page" />
      </div>
      <label class="pr-field">
        <span>审批模板编码 <span class="pr-hint">可直接编辑，多个编码用逗号或换行分隔</span></span>
        <el-input v-model="codes" type="textarea" :rows="3" :disabled="busy" placeholder="勾选模板或粘贴审批模板编码" />
      </label>
    </section>
    <div class="pr-field pr-wide">
      默认出款账户
      <payment-account v-model="account" :meta="meta" all-currencies :allow-manual="false" :disabled="busy" />
      <span class="pr-hint">选定默认账户后，仅同步同币种审批。未选账户时不记入资金流水。</span>
    </div>
    <div class="pr-field">
      <span>默认付款主体 <b>*</b></span>
      <el-select v-model="entity" :disabled="busy" filterable placeholder="请选择付款主体">
        <el-option v-for="item in meta.payment_entities" :key="item" :label="item" :value="item" />
      </el-select>
      <span class="notice" v-if="!meta.payment_entities.includes(entity)">原主体已停用或更名，请重新选择。</span>
    </div>
    <div class="pr-field">
      <span>默认费用类别 <b>*</b></span>
      <el-select v-model="category" :disabled="busy" filterable allow-create default-first-option placeholder="选择或输入费用类别">
        <el-option v-for="item in expenseOptions" :key="item" :label="item" :value="item" />
      </el-select>
    </div>
  </div>
</template>

<script>
import { listPaymentDingTalkTemplates } from '@/api/erp/paymentRequests'
import PaymentAccount from './PaymentAccount.vue'

export default {
  name: 'PaymentDingTalkSettings',
  components: { PaymentAccount },
  props: {
    meta: { type: Object, required: true },
    settings: { type: Object, required: true },
    dingtalkEnabled: Boolean,
    busy: Boolean
  },
  data() {
    const options = this.settings
    return {
      enabled: options.enabled,
      codes: options.process_codes.join('\n'),
      templates: null,
      loading: false,
      templateError: '',
      keyword: '',
      financeOnly: false,
      page: 1,
      pageSize: 10,
      account: { id: options.default_pay_account_id, name: '' },
      entity: options.default_payment_entity || this.meta.default_payment_entity || '',
      category: options.default_expense_category || this.meta.default_expense_category || ''
    }
  },
  computed: {
    expenseOptions() {
      return [...new Set([...this.meta.expense_categories, this.settings.default_expense_category].filter(Boolean))]
    },
    selectedCodes() {
      return [...new Set(this.codes.split(/[\r\n,，]/).map(code => code.trim()).filter(Boolean))]
    },
    unmatchedCodes() {
      const found = new Set((this.templates || []).map(item => item.process_code))
      return this.selectedCodes.filter(code => !/^PROC-[A-Z0-9-]+$/i.test(code) || (this.templates && !found.has(code)))
    },
    filteredTemplates() {
      const query = this.keyword.trim().toLowerCase()
      return (this.templates || []).filter(item => (!this.financeOnly || item.is_finance_hint) &&
        (!query || item.process_code.toLowerCase().includes(query) || (item.name || '').toLowerCase().includes(query)))
    },
    visibleTemplates() {
      const start = (this.page - 1) * this.pageSize
      return this.filteredTemplates.slice(start, start + this.pageSize)
    },
    dirty() {
      const saved = this.settings
      return this.enabled !== saved.enabled || this.codes !== saved.process_codes.join('\n') ||
        this.account.id !== saved.default_pay_account_id || this.entity !== saved.default_payment_entity ||
        this.category !== saved.default_expense_category
    }
  },
  methods: {
    async loadTemplates() {
      if (this.busy || this.loading || !this.dingtalkEnabled) return
      this.loading = true
      this.templateError = ''
      try {
        const { data } = await listPaymentDingTalkTemplates(this.templates ? { refresh: 1 } : {})
        // 接口已按财务相关性、修改时间排序。勾选时不重排，避免条目在页面间跳动。
        this.templates = data.data.items
        this.page = 1
      } catch (error) {
        this.templateError = error.userMessage || '拉取审批模板失败，请稍后重试'
      } finally {
        this.loading = false
      }
    },
    filterFinance(financeOnly) {
      this.financeOnly = financeOnly
      this.page = 1
    },
    toggleCode(code, checked) {
      const codes = this.selectedCodes.filter(value => value !== code)
      if (checked) codes.push(code)
      this.codes = codes.join('\n')
    },
    payload() {
      const codes = this.selectedCodes
      if (this.enabled && !codes.length) return this.warn('启用同步前请勾选模板或填写审批模板编码')
      if (codes.length > 50 || codes.some(code => !/^[!-~]{1,128}$/.test(code))) {
        return this.warn('最多可填 50 个模板编码，每个限 128 个英文字符、数字或半角符号，不能含空格')
      }
      if (!this.meta.payment_entities.includes(this.entity)) return this.warn('请选择已启用的默认付款主体')
      if (!this.category.trim()) return this.warn('请填写默认费用类别')
      return {
        enabled: this.enabled,
        process_codes: codes,
        default_pay_account_id: this.account.id,
        default_payment_entity: this.entity.trim(),
        default_expense_category: this.category.trim()
      }
    },
    warn(message) {
      this.$message.warning(message)
      return null
    }
  }
}
</script>

<style scoped>
.pr-field b {
  color: #dc2626;
}
.templates, .templates * {
  box-sizing: border-box;
  min-width: 0;
}
.pr-field.templates {
  gap: 10px;
}
.template-head .el-button {
  margin-left: auto;
}
.template-panel {
  padding: 12px;
  border: 1px solid #e2e8f0;
  border-radius: 9px;
  background: #f8fafc;
}
.template-filters > .el-input {
  flex: 1 1 240px;
}
.template-switch {
  display: flex;
  background: #fff;
  border-radius: 6px;
  border: 1px solid #e2e8f0;
  padding: 2px;
}
.template-switch button {
  border: 0;
  border-radius: 4px;
  background: transparent;
  color: #475569;
  font: inherit;
  padding: 3px 12px;
  cursor: pointer;
}
.template-switch button[aria-pressed="true"] {
  background: #008b4b;
  color: #fff;
}
.template-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 8px;
  margin-top: 10px;
}
.template-option.el-checkbox {
  display: flex;
  align-items: flex-start;
  padding: 9px 12px;
  border: 1px solid #e2e8f0;
  border-radius: 7px;
  background: #fff;
}
.template-option:hover, .template-option.is-checked {
  border-color: #008b4b;
}
.template-option.is-checked {
  background: #f0fdf4;
}
.template-option ::v-deep .el-checkbox__input {
  flex: none;
  margin-top: 3px;
}
.template-option ::v-deep .el-checkbox__label {
  min-width: 0;
  white-space: normal;
  overflow-wrap: anywhere;
}
.template-option span {
  display: block;
  font-size: 12px;
  font-weight: 400;
  line-height: 1.5;
  color: #64748b;
}
.notice {
  padding: 9px 12px;
  background: #fffbeb;
  border: 1px solid #fde68a;
  border-radius: 7px;
  font-size: 12px;
  color: #92400e;
  overflow-wrap: anywhere;
}
.unmatched span {
  flex: 1;
}
@container pr-dialog (max-width: 780px) {
  .pr-field.templates .template-grid {
    grid-template-columns: minmax(0, 1fr);
  }
  .pr-field.templates .template-panel {
    padding: 9px;
  }
}
@container pr-dialog (max-width: 480px) {
  .pr-field.templates .template-head .el-button,
  .pr-field.templates .template-switch {
    width: 100%;
  }
  .pr-field.templates .template-switch button {
    flex: 1;
    padding-inline: 4px;
  }
}
</style>
