<template>
  <div class="pr-grid">
    <div class="pr-tools-line pr-wide">
      <span>启用钉钉报销同步</span>
      <el-switch v-model="enabled" active-color="#008b4b" :disabled="busy" />
    </div>
    <label class="pr-field pr-wide">
      <span>报销 / 付款审批模板编码 <b v-if="enabled">*</b></span>
      <el-input v-model="codes" type="textarea" :rows="4" :disabled="busy"
        placeholder="多个模板编码用逗号或换行分隔" />
    </label>
    <div class="pr-field pr-wide">
      默认出款账户
      <payment-account v-model="account" :meta="meta" :allow-manual="false" :disabled="busy" />
    </div>
    <div class="pr-field">
      <span>默认付款主体 <b>*</b></span>
      <el-select v-model="entity" :disabled="busy" filterable allow-create default-first-option placeholder="选择或输入付款主体">
        <el-option v-for="item in meta.payment_entities" :key="item" :label="item" :value="item" />
      </el-select>
    </div>
    <div class="pr-field">
      <span>默认费用类别 <b>*</b></span>
      <el-select v-model="category" :disabled="busy" filterable allow-create default-first-option placeholder="选择或输入费用类别">
        <el-option v-for="item in meta.expense_categories" :key="item" :label="item" :value="item" />
      </el-select>
    </div>
  </div>
</template>

<script>
import PaymentAccount from './PaymentAccount.vue'

export default {
  name: 'PaymentDingTalkSettings',
  components: { PaymentAccount },
  props: {
    meta: { type: Object, required: true },
    settings: { type: Object, required: true },
    busy: Boolean
  },
  data() {
    const options = this.settings
    return {
      enabled: options.enabled,
      codes: options.process_codes.join('\n'),
      account: { id: options.default_pay_account_id, name: '' },
      entity: options.default_payment_entity,
      category: options.default_expense_category
    }
  },
  computed: {
    dirty() {
      const saved = this.settings
      return this.enabled !== saved.enabled || this.codes !== saved.process_codes.join('\n') ||
        this.account.id !== saved.default_pay_account_id || this.entity !== saved.default_payment_entity ||
        this.category !== saved.default_expense_category
    }
  },
  methods: {
    payload() {
      const codes = [...new Set(this.codes.split(/[\r\n,，]/).map(code => code.trim()).filter(Boolean))]
      if (this.enabled && !codes.length) return this.warn('启用同步前请填写审批模板编码')
      if (codes.length > 50 || codes.some(code => !/^[!-~]{1,128}$/.test(code))) {
        return this.warn('最多可填 50 个模板编码，每个限 128 个英文字符、数字或半角符号，不能含空格')
      }
      if (!this.entity.trim() || !this.category.trim()) return this.warn('请填写默认付款主体和费用类别')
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
</style>
