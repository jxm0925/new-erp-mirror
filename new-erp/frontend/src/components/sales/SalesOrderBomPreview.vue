<template>
  <div class="bom-changes" role="status" :aria-busy="String(loading)">
    <strong>标准 BOM 用料变化</strong>
    <span v-if="missing">请先选择{{ missing.option_name }}</span>
    <span v-else-if="loading"><i class="el-icon-loading" /> 正在试算…</span>
    <span v-else-if="error" class="preview-error">
      {{ error }}
      <el-button type="text" size="mini" @click="refresh">重新试算</el-button>
    </span>
    <span v-else-if="!diffs.length">沿用标准 BOM 用料</span>
    <template v-else>
      <span v-for="(diff, index) in visibleDiffs" :key="index" class="material-change">
        <b>{{ labels[diff.type] }}</b>
        {{ describe(diff.before) }}{{ diff.before && diff.after ? ' → ' : '' }}{{ describe(diff.after, diff.type === 'set_qty') }}
      </span>
      <el-button v-if="diffs.length > 4" type="text" size="mini" :aria-expanded="String(expanded)" @click="expanded = !expanded">
        {{ expanded ? '收起' : '查看全部 ' + diffs.length + ' 项' }}
      </el-button>
    </template>
  </div>
</template>

<script>
import { previewSalesOrderBomOptions } from '@/api/erp/sales'
import { bomOptionValue } from './orderLineOptions'

export default {
  name: 'SalesOrderBomPreview',
  props: {
    line: { type: Object, required: true },
    orderId: { type: [Number, String], default: null }
  },
  data: () => ({
    labels: { added: '新增', replaced: '替换', removed: '移除', set_qty: '改量' },
    timer: null,
    sequence: 0,
    expanded: false,
    loading: false,
    error: '',
    diffs: []
  }),
  computed: {
    visibleDiffs() {
      if (this.expanded || this.diffs.length <= 4) return this.diffs
      // 多项变化先展示每类的首个实例，展开仍按规则原顺序查看。
      return Object.keys(this.labels).map(type => this.diffs.find(diff => diff.type === type)).filter(Boolean)
    },
    missing() {
      return this.line.bom_option_definitions_preview.find(option =>
        option.is_required && !option.default_value && !bomOptionValue(this.line, option))
    },
    query() {
      const line = this.line
      const entries = line.bom_option_definitions_preview.map(option => [option.option_code, bomOptionValue(line, option)])
      return {
        order_id: this.orderId,
        line_id: this.orderId && line.item_id ? line.id : null,
        sku_id: line.sku_id,
        selected_options: Object.fromEntries(entries.filter(([, value]) => value !== ''))
      }
    }
  },
  watch: {
    query: { immediate: true, handler: 'refresh' }
  },
  beforeDestroy() {
    clearTimeout(this.timer)
    this.sequence += 1
  },
  methods: {
    describe(row, quantityOnly = false) {
      if (!row) return ''
      const label = [row.component_item_name, row.component_item_code].filter(Boolean).join(' · ')
      return (quantityOnly ? '' : label + ' × ') + Number(row.qty) + (row.unit_name || '')
    },
    refresh() {
      // 用户可能快速切换多个选项，旧响应不能覆盖当前规格和选配。试算状态不写入销售行。
      clearTimeout(this.timer)
      const sequence = ++this.sequence
      this.expanded = false
      this.diffs = []
      this.error = ''
      this.loading = !this.missing
      if (this.missing) return
      this.timer = setTimeout(async () => {
        try {
          const { data } = await previewSalesOrderBomOptions(this.query)
          if (sequence === this.sequence) this.diffs = data.diffs
        } catch (error) {
          if (sequence === this.sequence) this.error = error.userMessage || '选配试算失败'
        } finally {
          if (sequence === this.sequence) this.loading = false
        }
      }, 250)
    }
  }
}
</script>

<style scoped>
.bom-changes {
  display: flex;
  align-items: baseline;
  flex-wrap: wrap;
  gap: 4px 14px;
  margin-top: 10px;
  color: #475569;
  font-size: 12px;
  line-height: 1.6;
}
.bom-changes,
.bom-changes > * {
  box-sizing: border-box;
  min-width: 0;
  overflow-wrap: anywhere;
}
.material-change b {
  color: #00763f;
}
.preview-error {
  color: #b45309;
}
</style>
