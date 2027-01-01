<template>
  <span v-if="row.price_locked">固定计件</span>
  <div v-else class="bom-pricing-input">
    <el-select v-model="row.pricing_mode" size="mini" :disabled="disabled" aria-label="计酬方式">
      <el-option value="sales_ratio" label="按销售比例" />
      <el-option v-if="$can(['sales_order.amount.view', 'production.performance.manage'])" value="fixed_piece_rate" label="固定计件单价" />
    </el-select>
    <el-input v-if="row.pricing_mode === 'fixed_piece_rate'" key="fixed" v-model.trim="row.fixed_unit_price" size="mini" :disabled="disabled" placeholder="输入单价" aria-label="固定计件单价">
      <template slot="append">元/件</template>
    </el-input>
    <el-input v-else key="percent" v-model.trim="row.performance_percent" size="mini" :disabled="disabled" placeholder="输入比例" aria-label="销售比例">
      <template slot="append">%</template>
    </el-input>
  </div>
</template>

<script>
export default {
  name: 'BomPricingInput',
  props: {
    row: { type: Object, required: true },
    disabled: Boolean
  }
}
</script>

<style scoped>
.bom-pricing-input {
  display: grid;
  gap: 4px;
  width: 100%;
  max-width: 172px;
  min-width: 0;
  margin: 0 auto;
}
.bom-pricing-input > * {
  min-width: 0;
  width: 100%;
}
.bom-pricing-input ::v-deep .el-input-group__append {
  padding: 0 6px;
}
.bom-pricing-input ::v-deep .el-input-group .el-input__inner {
  padding: 0 5px;
  text-align: right;
}
</style>
