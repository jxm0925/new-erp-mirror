<template>
  <span :class="{ 'sample-badge': code === 'sample' }">{{ label }}</span>
</template>

<script>
import { STOCK_REASONS } from './mfg-helpers'

export default {
  name: 'WorkOrderStockReason',
  props: { order: { type: Object, required: true } },
  computed: {
    code() { return this.order.stock_reason_code || this.order.stock_reason },
    label() {
      return this.order.stock_reason_label || STOCK_REASONS.find(reason => reason.value === this.code)?.label || '常规备货'
    }
  }
}
</script>

<style scoped>
.sample-badge {
  display: inline-block;
  box-sizing: border-box;
  padding: 0 7px;
  border-radius: 10px;
  background: #fffbeb;
  color: #b45309;
  font-size: 12px;
  line-height: 20px;
  font-weight: 600;
  white-space: nowrap;
}
</style>
