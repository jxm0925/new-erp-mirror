<template>
  <div class="pending-allocations">
    <el-table :key="compact" :data="rows" border size="small" empty-text="尚未选择待核销业务，可保留为预收或预付款">
      <el-table-column v-if="!compact" label="来源类型" min-width="125">
        <template slot-scope="{ row }">{{ sourceLabel(row.source_business_type) }}</template>
      </el-table-column>
      <el-table-column :label="compact ? '业务来源 / 单号' : '业务单号'" :min-width="compact ? 133 : 145">
        <template slot-scope="{ row }">
          <div v-if="compact">{{ sourceLabel(row.source_business_type) }}</div>
          {{ row.source_document_no || row.source_document_id }}
          <small v-if="row.source_error" class="source-error">{{ row.source_error }}</small>
        </template>
      </el-table-column>
      <el-table-column v-if="compact" label="结算明细" min-width="152" align="right">
        <template slot-scope="{ row }">
          <div v-for="item in amounts" :key="item.field" class="amount-row">
            <span>{{ item.label }}</span>{{ amount(row[item.field]) }}
          </div>
        </template>
      </el-table-column>
      <template v-else>
        <el-table-column v-for="item in amounts" :key="item.field" :label="item.label" min-width="105" align="right">
          <template slot-scope="{ row }">{{ amount(row[item.field]) }}</template>
        </el-table-column>
      </template>
      <el-table-column label="本次核销" :min-width="compact ? 113 : 130" align="right">
        <template slot-scope="{ row, $index }">
          <el-input v-model.trim="row.allocated_amount" @blur="row.allocated_amount = settlementAmount(row.allocated_amount)" :disabled="!editable" size="small" />
          <el-button v-if="compact && editable" type="text" class="danger" @click="$emit('remove', $index)">移除</el-button>
        </template>
      </el-table-column>
      <el-table-column v-if="!compact && editable" label="操作" width="68">
        <template slot-scope="{ $index }"><el-button type="text" class="danger" @click="$emit('remove', $index)">移除</el-button></template>
      </el-table-column>
    </el-table>
  </div>
</template>
<script>
import { settlementAmount } from '../../utils/money.js'
import { money, sourceLabel } from '../../utils/financeCashAllocation'
export default {
  props: { rows: { type: Array, default: () => [] }, editable: Boolean },
  data: () => ({
    compact: true,
    amounts: [
      { field: 'source_amount', label: '业务金额' },
      { field: 'source_allocated_amount', label: '已结算' },
      { field: 'source_remaining_amount', label: '待结算' }
    ]
  }),
  mounted() {
    if (typeof ResizeObserver === 'undefined') return
    // 同一张表也用于全宽核销窗口，按可用宽度而非视口判断。换列导致的高度变化留到下一帧。
    this._observer = new ResizeObserver(([entry]) => {
      cancelAnimationFrame(this._frame)
      const width = entry.contentRect.width
      if (width) this._frame = requestAnimationFrame(() => { this.compact = width < 790 })
    })
    this._observer.observe(this.$el)
  },
  beforeDestroy() {
    this._observer?.disconnect()
    cancelAnimationFrame(this._frame)
  },
  methods: {
    sourceLabel, settlementAmount,
    amount(value) { return value == null ? '—' : money(value) }
  },
}
</script>
<style scoped>
.pending-allocations {
  min-width: 0;
}
.pending-allocations ::v-deep .cell {
  padding-inline: 7px;
  overflow-wrap: anywhere;
}
.pending-allocations ::v-deep .el-table__empty-text {
  width: 90%;
  line-height: 1.6;
}
.amount-row {
  display: flex;
  justify-content: space-between;
  gap: 6px;
  font-variant-numeric: tabular-nums;
}
.amount-row span {
  flex-shrink: 0;
  color: #64748b;
}
.source-error {
  display: block;
  line-height: 1.5;
  color: #b45309;
  word-break: break-word;
}
.danger {
  color: #ef4444;
}
</style>
