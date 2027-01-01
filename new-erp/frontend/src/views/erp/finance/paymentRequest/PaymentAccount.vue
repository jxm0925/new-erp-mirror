<template>
  <div class="payment-account">
    <el-input v-if="manual" ref="manual" :value="value.name" :disabled="disabled" maxlength="160" clearable
      placeholder="输入账户名称，如公司支付宝" @input="name => update(null, name)" />
    <el-select v-else :value="value.id" filterable remote clearable :disabled="disabled"
      :remote-method="search" :loading="loading" placeholder="选择或搜索资金账户"
      no-data-text="暂无启用账户" no-match-text="未找到匹配账户" popper-class="pr-account-options"
      @visible-change="toggleMenu" @change="choose">
      <el-option v-if="offPage" v-show="false" :value="value.id" :label="offPage" disabled />
      <el-option v-if="offPage && !accounts.length" value="" disabled label="未找到匹配账户" />
      <el-option v-for="item in accounts" :key="item.id" :value="item.id" :label="item.account_name">
        {{ item.account_name }} · {{ item.account_no }} · {{ item.currency }}
      </el-option>
      <div v-if="accounts.length && pages > 1" class="account-pages" @mousedown.prevent @click.stop>
        <el-button type="text" size="mini" icon="el-icon-arrow-left" aria-label="上一页"
          :disabled="page === 1" @click="load(page - 1)" />
        {{ page }} / {{ pages }}
        <el-button type="text" size="mini" icon="el-icon-arrow-right" aria-label="下一页"
          :disabled="page >= pages" @click="load(page + 1)" />
      </div>
    </el-select>
    <el-button v-if="allowManual" type="text" :disabled="disabled" @click="switchMode">
      {{ manual ? '选择账户' : '手动输入' }}
    </el-button>
  </div>
</template>

<script>
import { getPaymentRequestMeta } from '@/api/erp/paymentRequests'

export default {
  name: 'PaymentAccount',
  props: {
    meta: { type: Object, required: true },
    value: { type: Object, required: true },
    currency: String,
    allCurrencies: Boolean,
    allowManual: { type: Boolean, default: true },
    disabled: Boolean
  },
  data() {
    return {
      manual: this.allowManual && !this.value.id && (!!this.value.name || !this.meta.accounts.length),
      page: 1, total: this.meta.pagination.accounts.total, rows: this.meta.accounts,
      keyword: '', loading: false, serial: 0
    }
  },
  computed: {
    accountCurrency() { return this.allCurrencies ? undefined : this.currency || this.meta.base_currency },
    accounts() { return this.rows.filter(item => !this.accountCurrency || item.currency === this.accountCurrency) },
    pages() { return Math.ceil(this.total / 10) },
    offPage() {
      if (!this.value.id || this.accounts.some(item => item.id === this.value.id)) return ''
      const known = this.meta.accounts.find(item => item.id === this.value.id)
      return this.value.name || known?.account_name || '资金账户 #' + this.value.id
    }
  },
  watch: {
    manual: { immediate: true, handler(value) { this.$emit('manual', value) } },
    accountCurrency() {
      this.update(null, '')
      this.search('')
    }
  },
  methods: {
    update(id, name) {
      this.$emit('input', { id, name })
    },
    switchMode() {
      // 手填和选档案互斥，保留旧 ID 会让服务端优先采纳之前选中的账户。
      this.manual = !this.manual
      this.update(null, '')
      if (this.manual) this.$nextTick(() => this.$refs.manual?.focus())
    },
    choose(id) {
      const account = this.accounts.find(item => item.id === id)
      this.update(account?.id || null, account?.account_name || '')
    },
    toggleMenu(open) {
      if (!open) {
        this.serial++
        this.loading = false
      } else {
        this.search('')
      }
    },
    search(keyword) {
      this.keyword = keyword.trim()
      this.load(1)
    },
    async load(page) {
      const serial = ++this.serial
      this.loading = true
      try {
        const { data } = await getPaymentRequestMeta({
          account_page: page, account_keyword: this.keyword, account_currency: this.accountCurrency, per_page: 10
        })
        if (serial !== this.serial) return
        this.page = page
        this.rows = data.data.accounts
        this.total = data.data.pagination.accounts.total
      } catch (error) {
        if (serial === this.serial) {
          this.rows = []
          this.$message.error(error.userMessage || '查询资金账户失败')
        }
      } finally {
        if (serial === this.serial) this.loading = false
      }
    }
  }
}
</script>

<style scoped>
.payment-account {
  display: flex;
  align-items: center;
  gap: 8px;
}
.payment-account > .el-input,
.payment-account > .el-select {
  flex: 1;
  min-width: 0;
}
.payment-account > .el-button {
  flex-shrink: 0;
}
.account-pages {
  display: flex;
  align-items: center;
  justify-content: space-evenly;
  position: sticky;
  bottom: 0;
  color: #64748b;
  font-size: 12px;
  background: #fff;
  border-top: 1px solid #edf1f5;
}
.account-pages .el-button:not(.is-disabled) {
  color: #008b4b;
}
</style>

<style>
.pr-account-options.el-select-dropdown {
  max-width: calc(100vw - 32px);
}
.pr-account-options .el-select-dropdown__item {
  height: auto;
  white-space: normal;
  overflow-wrap: anywhere;
  padding: 7px 14px;
  line-height: 1.5;
}
.pr-account-options .el-select-dropdown__item.selected {
  color: #008b4b;
}
</style>
