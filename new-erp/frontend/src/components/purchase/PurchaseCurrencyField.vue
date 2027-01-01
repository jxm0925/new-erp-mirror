<template>
  <div class="purchase-currency">
    <el-select :value="value" size="small" :loading="loading" placeholder="请选择结算币种"
      @change="$emit('input', $event)" @visible-change="refreshOptions">
      <el-option v-for="row in currencies" :key="row.currency_code" :value="row.currency_code"
        :label="row.currency_code + ' · ' + row.currency_name" />
    </el-select>
    <small v-if="failed" class="missing-rate">币种及汇率加载失败，请重新展开选择框</small>
    <template v-else-if="date && value && base && value !== base && !loading">
      <small v-if="Number(rate) > 0">参考汇率 1 {{ value }} = {{ rate }} {{ base }} <span>（{{ selected.exchange_rate_date }}）</span></small>
      <small v-else class="missing-rate">请先在汇率管理维护 {{ value }} → {{ base }} 的业务汇率</small>
    </template>
  </div>
</template>

<script>
import { listPurchase } from '@/api/erp/purchase'

export default {
  props: { value: String, date: String },
  data: () => ({ currencies: [], base: '', loading: false, failed: false, revision: 0 }),
  computed: {
    selected() { return this.currencies.find(row => row.currency_code === this.value) },
    rate() { return String(this.selected?.business_exchange_rate || '').replace(/(\.\d*?[1-9])0+$|\.0+$/, '$1') }
  },
  watch: {
    date: { immediate: true, handler() { this.load() } }
  },
  methods: {
    refreshOptions(open) {
      if (open && !this.loading) this.load()
    },
    async load() {
      const revision = ++this.revision
      this.loading = true
      try {
        const { data } = await listPurchase('currencies', { date: this.date || undefined })
        if (revision !== this.revision || this._isDestroyed) return
        this.currencies = data.data.currencies
        this.base = data.data.base_currency
        if (!this.value) this.$emit('input', this.base)
        this.failed = false
      } catch {
        if (revision === this.revision) this.failed = true
      } finally {
        if (revision === this.revision) this.loading = false
      }
    }
  }
}
</script>

<style scoped>
.purchase-currency,
.purchase-currency .el-select {
  width: 100%;
  min-width: 0;
}
.purchase-currency small {
  display: block;
  margin-top: 4px;
  font-size: 12px;
  line-height: 1.5;
  color: #008b4b;
  overflow-wrap: anywhere;
}
.purchase-currency small span {
  display: inline-block;
  white-space: nowrap;
}
.purchase-currency .missing-rate {
  color: #a15c07;
}
</style>
