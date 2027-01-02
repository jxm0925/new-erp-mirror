<template>
  <div class="ding-settings">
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
            :loading="loading" :disabled="busy || !dingtalkEnabled" @click="loadTemplates(true)">
            {{ templates ? '刷新审批模板' : '从钉钉拉取审批模板' }}
          </el-button>
        </div>
        <span v-if="!dingtalkEnabled" class="pr-hint">请先在「系统配置 → 第三方服务」中启用钉钉企业应用，再拉取模板。</span>
        <div v-if="templateError" class="notice" role="alert">{{ templateError }}</div>
        <div v-if="selectedCodes.length" class="selected-grid" aria-label="已选模板">
          <article v-for="item in selectedTemplates" :key="item.code" class="selected-card"
            :class="{ unmatched: unmatchedCodes.includes(item.code) }">
            <div>
              <strong>{{ item.name || item.code }}</strong>
              <code v-if="item.name && item.name !== item.code">{{ item.code }}</code>
              <small v-if="item.name">修改于 {{ item.updatedAt || '暂无记录' }}</small>
              <small v-if="unmatchedCodes.includes(item.code)" class="warning">
                {{ item.invalid ? '非标准审批模板编码，请核对' : '当前应用中未找到此模板' }}
              </small>
            </div>
            <button type="button" class="remove" :disabled="busy" :aria-label="'移除' + (item.name || item.code)"
              @click="toggleCode(item.code, false)">移除</button>
          </article>
        </div>
        <span v-else class="pr-hint">尚未选择模板，请在下方勾选钉钉报销或付款审批模板</span>
        <ding-talk-template-picker v-if="templates && dingtalkEnabled" :templates="filteredTemplates"
          :selected-codes="selectedCodes" :limit="50" :disabled="busy || loading"
          :empty-text="financeOnly && templates.length ? '未找到财务相关模板，请切换到全部模板查看' : '未找到可见的企业审批模板'"
          @pick="toggleCode($event, !selectedCodes.includes($event))">
          <div class="template-switch">
            <button type="button" :aria-pressed="String(financeOnly)" @click="financeOnly = true">仅财务相关</button>
            <button type="button" :aria-pressed="String(!financeOnly)" @click="financeOnly = false">全部模板</button>
          </div>
        </ding-talk-template-picker>
      </section>
      <div class="pr-field pr-wide">
        默认出款账户
        <payment-account v-model="account" :meta="meta" all-currencies :allow-manual="false" :disabled="busy" />
        <span class="pr-hint">审批通过后按同币种账户和过账开关登记流水，未选择账户时仅登记付款台账。</span>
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
  </div>
</template>

<script>
import { listPaymentDingTalkTemplates } from '@/api/erp/paymentRequests'
import PaymentAccount from './PaymentAccount.vue'
import DingTalkTemplatePicker from '@/components/system/DingTalkTemplatePicker.vue'

const standardCode = code => /^PROC-[A-Z0-9-]+$/i.test(code)

export default {
  name: 'PaymentDingTalkSettings',
  components: { PaymentAccount, DingTalkTemplatePicker },
  props: {
    active: { type: Boolean, default: true },
    connectionVersion: { type: Number, required: true },
    meta: { type: Object, required: true },
    settings: { type: Object, required: true },
    dingtalkEnabled: Boolean,
    busy: Boolean
  },
  data() {
    const options = this.settings
    return {
      enabled: options.enabled,
      selectedCodes: [...new Set(options.process_codes)],
      templates: null,
      loading: false,
      templateError: '',
      financeOnly: true,
      account: { id: options.default_pay_account_id, name: '' },
      entity: options.default_payment_entity || this.meta.default_payment_entity || '',
      category: options.default_expense_category || this.meta.default_expense_category || ''
    }
  },
  computed: {
    expenseOptions() {
      return [...new Set([...this.meta.expense_categories, this.settings.default_expense_category].filter(Boolean))]
    },
    loadVersion() {
      return this.active && this.dingtalkEnabled && !this.busy ? this.connectionVersion : null
    },
    selectedTemplates() {
      // 用完整可见列表回显，切换财务筛选、搜索或翻页都不改变选中项。
      const byCode = new Map((this.templates || []).map(item => [item.process_code, item]))
      return this.selectedCodes.map(code => {
        const item = byCode.get(code)
        return { code, name: item?.name, updatedAt: item?.updated_at, invalid: !standardCode(code), missing: this.templates && !item }
      })
    },
    unmatchedCodes() {
      return this.selectedTemplates.filter(item => item.invalid || item.missing).map(item => item.code)
    },
    filteredTemplates() {
      const templates = this.templates || []
      return this.financeOnly ? templates.filter(item => item.is_finance_hint) : templates
    },
    dirty() {
      const saved = this.settings
      return this.enabled !== saved.enabled || this.selectedCodes.length !== saved.process_codes.length ||
        this.selectedCodes.some(code => !saved.process_codes.includes(code)) ||
        this.account.id !== saved.default_pay_account_id ||
        this.entity !== (saved.default_payment_entity || this.meta.default_payment_entity || '') ||
        this.category !== (saved.default_expense_category || this.meta.default_expense_category || '')
    }
  },
  mounted() {
    // 付款申请弹窗初始停在预览页，先取模板，切入同步配置时直接回显名称。
    if (!this.active && this.dingtalkEnabled && this.templates === null) this.loadTemplates()
  },
  watch: {
    dirty: {
      immediate: true,
      handler(value) { this.$emit('dirty', value) }
    },
    connectionVersion() {
      this.templates = null
      this.loading = false
      this.templateError = ''
    },
    loadVersion: {
      immediate: true,
      handler(version) {
        if (version !== null && this.templates === null) this.loadTemplates()
      }
    }
  },
  methods: {
    async loadTemplates(refresh = false) {
      if (this.loading || !this.dingtalkEnabled || this.busy) return
      const connection = this.connectionVersion
      this.loading = true
      this.templateError = ''
      try {
        const { data } = await listPaymentDingTalkTemplates(refresh ? { refresh: 1 } : {})
        if (this._isDestroyed || connection !== this.connectionVersion) return
        // 接口已按财务相关性、修改时间排序。勾选时不重排，避免条目在页面间跳动。
        this.templates = data.data.items
        this.$emit('templates-loaded')
      } catch (error) {
        if (connection === this.connectionVersion) this.templateError = error.userMessage || '拉取审批模板失败，请稍后重试'
      } finally {
        if (connection === this.connectionVersion) this.loading = false
      }
    },
    toggleCode(code, checked) {
      if (this.busy) return
      if (!checked) {
        this.selectedCodes = this.selectedCodes.filter(value => value !== code)
      } else if (!this.loading && this.selectedCodes.length < 50 && !this.selectedCodes.includes(code)) {
        this.selectedCodes.push(code)
      }
    },
    payload(warn = this.warn) {
      const codes = [...this.selectedCodes]
      if (this.enabled && !codes.length) return warn('启用同步前请勾选审批模板')
      if (codes.length > 50 || codes.some(code => !/^[!-~]{1,128}$/.test(code) || code.includes(','))) {
        return warn('最多可选择 50 个模板，请移除编码无效的模板后重新选择')
      }
      if (!this.meta.payment_entities.includes(this.entity)) return warn('请选择已启用的默认付款主体')
      if (!this.category.trim()) return warn('请填写默认费用类别')
      if (Array.from(this.entity.trim()).length > 160) return warn('默认付款主体不能超过 160 个字符')
      if (Array.from(this.category.trim()).length > 80) return warn('默认费用类别不能超过 80 个字符')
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
.ding-settings {
  container: ding-settings / inline-size;
  width: 100%;
  font-size: 13px;
  line-height: 1.55;
  color: #334155;
  overflow-wrap: anywhere;
}
.ding-settings, .ding-settings * {
  box-sizing: border-box;
  min-width: 0;
}
.pr-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 14px;
}
.pr-tools-line {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 10px;
}
.pr-wide {
  grid-column: 1 / -1;
}
.pr-field {
  display: flex;
  flex-direction: column;
  gap: 6px;
}
.pr-field > .el-select {
  width: 100%;
}
.pr-hint {
  color: #64748b;
  font-size: 12px;
}
.template-head .pr-pill {
  background: #f0fdf4;
  color: #00763f;
  border: 1px solid #bbf7d0;
  padding: 2px 8px;
  border-radius: 6px;
  font-size: 12px;
}
.template-head .el-button--success:not(.is-disabled) {
  background: #008b4b;
  border-color: #008b4b;
}
.template-head .el-button--success:not(.is-disabled):hover {
  background: #00763f;
  border-color: #00763f;
}
.pr-field b {
  color: #dc3d43;
}
.pr-field.templates {
  gap: 10px;
}
.templates .template-head > .el-button {
  margin-left: auto;
}
.selected-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 8px;
}
.selected-card {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: 8px;
  padding: 10px 12px;
  border: 1px solid #bbf7d0;
  border-radius: 8px;
  color: #006334;
  background: #f0fdf4;
}
.selected-card code,
.selected-card small {
  display: block;
  margin-top: 2px;
  font-size: 12px;
  color: #64748b;
}
.selected-card .remove {
  flex: none;
  border: 0;
  border-radius: 4px;
  padding: 2px 5px;
  background: transparent;
  color: #b91c1c;
  font: inherit;
  cursor: pointer;
}
.remove:enabled:hover {
  background: #fef2f2;
}
.remove:disabled {
  opacity: .55;
  cursor: not-allowed;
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
.selected-card.unmatched,
.notice {
  padding: 9px 12px;
  background: #fffbeb;
  border: 1px solid #fde68a;
  border-radius: 7px;
  font-size: 12px;
  color: #92400e;
  overflow-wrap: anywhere;
}
.selected-card .warning {
  color: #92400e;
}
@container ding-settings (max-width: 780px) {
  .ding-settings > .pr-grid {
    grid-template-columns: minmax(0, 1fr);
  }
  .pr-field.templates .selected-grid {
    grid-template-columns: minmax(0, 1fr);
  }
}
@container ding-settings (max-width: 480px) {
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
