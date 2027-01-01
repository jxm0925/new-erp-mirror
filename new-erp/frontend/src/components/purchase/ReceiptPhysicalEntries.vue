<template>
  <section class="physical-entries">
    <div class="entry-heading">
      <strong>{{ mode === 'length' ? '管材实测长度' : '板材实测尺寸' }}（mm）</strong>
      <span v-if="measured">{{ entries.length }} {{ countUnit }} · {{ measuredQuantity }} / {{ quantity }} {{ baseName }}</span>
      <span v-else>{{ entries.length }} / {{ quantity }} {{ countUnit }}</span>
    </div>
    <div v-if="metricFactor" class="entry-conversion">1 {{ baseName }} = {{ metricFactor }} {{ mode === 'length' ? 'm' : 'm²' }}</div>
    <div class="batch-fields">
      <el-input v-model="batch.length_mm" size="mini" placeholder="实际长度" />
      <el-input v-if="mode !== 'length'" v-model="batch.width_mm" size="mini" placeholder="实际宽度" />
      <el-input v-if="mode !== 'length'" v-model="batch.thickness_mm" size="mini" placeholder="实际厚度" />
      <el-input v-if="mode !== 'length'" v-model="batch.nominal_thickness_mm" size="mini" placeholder="公称厚度（选填）" />
      <label v-if="measured">本次添加（{{ countUnit }}）<el-input-number v-model="appendQty" size="mini" :min="1" :max="500" :precision="0" :step="1" step-strictly controls-position="right" /></label>
    </div>
    <el-button size="mini" :disabled="!validUnit" @click="append">{{ measured ? '按以上尺寸添加 ' + appendQty + ' ' + countUnit : '按以上尺寸补齐件数' }}</el-button>
    <span v-if="!validUnit" class="entry-warning">请核对库存单位的下料物理角色及换算因子</span>
    <div v-for="(entry,index) in entries" :key="index" class="physical-entry">
      <div class="entry-heading"><span>第 {{ index + 1 }} {{ countUnit }}</span><el-button type="text" size="mini" @click="remove(index)">删除</el-button></div>
      <div class="batch-fields">
        <label>实际长<el-input v-model="entry.dimensions.length_mm" size="mini" /></label>
        <label v-if="mode !== 'length'">实际宽<el-input v-model="entry.dimensions.width_mm" size="mini" /></label>
        <label v-if="mode !== 'length'">实际厚<el-input v-model="entry.dimensions.thickness_mm" size="mini" /></label>
        <label v-if="mode !== 'length'">公称厚（选填）<el-input v-model="entry.dimensions.nominal_thickness_mm" size="mini" /></label>
      </div>
    </div>
  </section>
</template>

<script>
import { cuttingMetricFactor, cuttingUnitRole, physicalInventoryQuantity, sheetDimensions } from '@/utils/cutting-quantity.mjs'

export default {
  props: {
    entries: { type: Array, required: true },
    quantity: { type: Number, required: true },
    mode: { type: String, required: true },
    unit: { type: Object, required: true },
    countUnit: { type: String, default: '件' },
    material: { type: Object, required: true }
  },
  data() {
    const size = this.mode === 'length'
      ? { length_mm: Number(this.material.standard_stock_length_mm || this.material.standard_length_mm) }
      : sheetDimensions(this.material)
    return {
      batch: {
        length_mm: String(size.length_mm || ''),
        width_mm: String(size.width_mm || ''),
        thickness_mm: String(size.thickness_mm || ''),
        nominal_thickness_mm: ''
      },
      appendQty: 1
    }
  },
  computed: {
    measured() { return ['length_measure', 'area_measure'].includes(cuttingUnitRole(this.unit)) },
    metricFactor() { return cuttingMetricFactor(this.unit) },
    baseName() { return this.unit.unit_name || this.unit.unit_code || '库存单位' },
    measuredQuantity() { return physicalInventoryQuantity(this.entries, this.mode, this.unit) },
    validUnit() { return this.measuredQuantity !== null }
  },
  methods: {
    append() {
      if (this.measured ? !Number.isInteger(this.appendQty) || this.appendQty < 1 || this.entries.length + this.appendQty > 500 : !Number.isInteger(this.quantity) || this.quantity < 1 || this.quantity > 500) return this.$message.error('每个库位最多登记 500 件实物，按件计量须为整数')
      const valid = value => /^\d+(\.\d{1,2})?$/.test(String(value)) && Number(value) > 0
      const validThickness = value => /^\d+(\.\d{1,3})?$/.test(String(value)) && Number(value) > 0
      if (!valid(this.batch.length_mm) || (this.mode !== 'length' && !valid(this.batch.width_mm))) return this.$message.error('长宽须为正数，最多保留两位小数')
      if (this.mode !== 'length' && (!validThickness(this.batch.thickness_mm) || (this.batch.nominal_thickness_mm && !validThickness(this.batch.nominal_thickness_mm)))) return this.$message.error('厚度须为正数，最多保留三位小数')
      const rows = this.entries.slice()
      const count = this.measured ? rows.length + this.appendQty : this.quantity
      while (rows.length < count) rows.push({ dimensions: this.mode === 'length' ? { length_mm: this.batch.length_mm } : { ...this.batch } })
      this.$emit('change', rows)
    },
    remove(index) { this.$emit('change', this.entries.filter((entry, position) => position !== index)) }
  }
}
</script>

<style scoped>
.physical-entries {
  min-width: 0;
  display: grid;
  gap: 8px;
}
.entry-heading {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  flex-wrap: wrap;
  font-size: 12px;
}
.entry-conversion,
.entry-warning {
  color: #64748b;
  font-size: 12px;
  overflow-wrap: anywhere;
}
.entry-warning {
  color: #b45309;
}
.batch-fields {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 8px;
}
.batch-fields label {
  min-width: 0;
  font-size: 11px;
  display: grid;
  gap: 4px;
}
.batch-fields .el-input-number {
  max-width: 100%;
}
.physical-entry {
  border-top: 1px solid #edf0f2;
  padding-top: 6px;
}
.physical-entries > .el-button {
  justify-self: start;
  max-width: 100%;
  white-space: normal;
}
</style>
