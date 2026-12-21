<template>
  <section v-if="$can(['bom.manage.view', 'bom.manage'])" class="rule-preview">
    <header>
      <h2><i class="el-icon-view" />试算预览</h2>
      <el-button type="success" size="small" icon="el-icon-cpu" :loading="loading" @click="preview">试算最终用料</el-button>
    </header>
    <div v-if="options.length" class="option-grid">
      <label v-for="(option, index) in options" :key="index">
        <span><b v-if="option.is_required">*</b>{{ option.option_name || '未命名条件' }}</span>
        <el-select v-model="selection[index]" size="small" clearable :placeholder="option.default_value ? '默认 · ' + option.default_value : '请选择'">
          <el-option v-for="value in option.option_values" :key="value" :label="value" :value="value" />
        </el-select>
      </label>
    </div>

    <div v-if="result" class="result">
      <div class="matches">
        <strong>命中规则（{{ result.matched_rules.length }}）</strong>
        <el-tag v-for="rule in result.matched_rules" :key="rule.id" type="success" size="small">{{ rule.rule_name }}</el-tag>
        <span v-if="!result.matched_rules.length">沿用原用料清单</span>
      </div>
      <div class="line-grid line-head">
        <span>最终用料（{{ result.lines.length }}）</span>
        <span class="number">用量</span>
        <span class="number">损耗 / 固定量</span>
        <span>用料变化</span>
      </div>
      <div v-for="(row, index) in rows" :key="index" class="line-grid" :class="{ removed: row.removed }">
        <span class="material">{{ row.line.component_item_name }}<small>{{ row.line.component_item_code }}</small></span>
        <span class="number">{{ row.removed ? '—' : amount(row.line) }}</span>
        <span class="number">{{ row.removed ? '—' : Number(row.line.loss_rate || 0) + '% / ' + Number(row.line.fixed_qty || 0) }}</span>
        <div class="changes">
          <span v-if="!row.diffs.length" class="unchanged">无变化</span>
          <div v-for="(diff, di) in row.diffs" :key="di" class="change">
            <el-tag :type="labels[diff.type].type" size="mini">{{ labels[diff.type].text }}</el-tag>
            <span>{{ changeDescription(diff) }}</span>
            <small>{{ diff.rule_name }}</small>
          </div>
        </div>
      </div>
      <p v-if="!result.lines.length">当前选配下无剩余用料</p>
    </div>
  </section>
</template>

<script>
import { previewBomRules } from '@/api/erp/bom'
import { rulePayload, ruleIssue } from './conditionRules'

export default {
  name: 'BomRulePreview',
  props: {
    bom: { type: Object, required: true },
    operations: { type: Array, default: null },
    cutPreviews: { type: Array, default: null }
  },
  data: () => ({
    selection: [],
    loading: false,
    sequence: 0,
    result: null,
    labels: {
      set_qty: { text: '数量调整', type: 'warning' },
      removed: { text: '已移除', type: 'danger' },
      replaced: { text: '已替换', type: 'warning' },
      added: { text: '规则新增', type: 'success' }
    }
  }),
  computed: {
    options() { return this.bom.option_definitions || [] },
    payload() {
      const selected_options = Object.fromEntries(this.options.map((option, i) => [option.option_code, this.selection[i]]).filter(([, value]) => value))
      // 详情由服务端读取已存版本。编辑时按下料栏当前换算用量试算，不依赖上一次保存的快照。
      if (!this.cutPreviews && this.bom.id && !this.bom.deleted_at) return { bom_id: this.bom.id, selected_options }
      const items = this.bom.items.map((row, index) => ({
        position_uid: row.position_uid, line_no: index + 1, component_item_id: row.component_item_id,
        qty: this.cutPreviews ? this.cutPreviews[index].quantity : row.qty,
        loss_rate: row.loss_rate, fixed_qty: row.fixed_qty, remark: row.remark,
        operation_id: this.cutPreviews ? (row.operation_id || null) : row.operation_binding?.operation_id
      }))
      return { output_item_id: this.bom.output_item_id, routing_id: this.bom.routing_id, items, ...rulePayload(this.bom), selected_options }
    },
    rows() {
      const byUid = new Map()
      const removed = []
      this.result.diffs.forEach(diff => {
        const uid = diff.position_uid
        if (!byUid.has(uid)) byUid.set(uid, [])
        byUid.get(uid).push(diff)
        if (diff.type === 'removed') removed.push({ line: diff.before, removed: true, diffs: byUid.get(uid) })
      })
      // 移除行只参与差异展示，不计入最终用料数。连续动作按执行顺序完整列出。
      return this.result.lines.map(line => ({ line, diffs: byUid.get(line.position_uid) || [] })).concat(removed)
    }
  },
  watch: {
    options: {
      deep: true,
      handler() { this.selection = [] }
    },
    payload: {
      deep: true,
      handler() {
        this.sequence += 1
        this.loading = false
        this.result = null
      }
    }
  },
  beforeDestroy() { this.sequence += 1 },
  methods: {
    amount(line) {
      return [Number(line.qty), line.unit_name].filter(value => value != null).join(' ')
    },
    changeDescription(diff) {
      if (diff.type === 'set_qty') return `${this.amount(diff.before)} → ${this.amount(diff.after)}`
      if (diff.type === 'replaced') return `${diff.before.component_item_name} × ${this.amount(diff.before)} → ${diff.after.component_item_name} × ${this.amount(diff.after)}`
      return diff.type === 'removed' ? '原用量 ' + this.amount(diff.before) : ''
    },
    async preview() {
      if (this.loading) return
      const issue = ruleIssue(this.bom, this.operations)
      if (issue) return this.$message.warning(issue)
      if (this.cutPreviews && this.payload.items.some((item, i) => !item.component_item_id || this.cutPreviews[i].error || !(Number(item.qty) > 0))) {
        return this.$message.warning('请先补齐组成物料和有效用量')
      }
      const missing = this.options.find((option, i) => option.is_required && !option.default_value && !this.selection[i])
      if (missing) return this.$message.warning(`请选择${missing.option_name}`)
      const seq = ++this.sequence
      this.loading = true
      this.result = null
      try {
        const { data } = await previewBomRules(this.payload)
        if (seq === this.sequence) this.result = data.data
      } catch (error) {
        if (seq === this.sequence) this.$message.error(error.userMessage || '试算失败，请稍后再试')
      } finally {
        if (seq === this.sequence) this.loading = false
      }
    }
  }
}
</script>

<style scoped>
.rule-preview,
.rule-preview * {
  min-width: 0;
  box-sizing: border-box;
}
.rule-preview {
  padding: 16px 18px;
  background: #fff;
  color: #1e293b;
  border-radius: 8px;
  font-size: 13px;
  overflow-wrap: anywhere;
}
header,
h2,
.matches,
.change {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 8px;
}
header {
  justify-content: space-between;
}
h2 {
  margin: 0;
  font-size: 16px;
}
h2 i {
  color: #008b4b;
}
.rule-preview ::v-deep .el-button--success {
  background: #008b4b;
  border-color: #008b4b;
}
.rule-preview ::v-deep .el-button--success:hover {
  background: #00763f;
  border-color: #00763f;
}
.rule-preview ::v-deep .el-select .is-focus .el-input__inner {
  border-color: #008b4b;
}
.option-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(min(180px, 100%), 1fr));
  margin-top: 14px;
  gap: 12px;
}
label {
  display: grid;
  gap: 6px;
  color: #475569;
}
label b {
  margin-right: 4px;
  color: #ef4444;
}
.matches {
  margin: 18px 0 12px;
}
.matches .el-tag {
  max-width: 100%;
  height: auto;
  white-space: normal;
}
.line-grid {
  display: grid;
  grid-template-columns: minmax(0, 1.3fr) minmax(0, 0.65fr) minmax(0, 0.75fr) minmax(0, 1.7fr);
  gap: 14px;
  align-items: center;
  padding: 10px;
  line-height: 1.5;
  border-bottom: 1px solid #f1f5f9;
}
.line-head {
  color: #475569;
  background: #f8fafc;
  font-weight: 600;
}
.number {
  text-align: right;
  font-variant-numeric: tabular-nums;
}
.material small,
.unchanged,
.change small {
  display: block;
  color: #64748b;
  font-size: 12px;
}
.removed .material {
  text-decoration: line-through;
  color: #64748b;
}
.change + .change {
  margin-top: 5px;
}
@media (max-width: 780px) {
  .rule-preview {
    padding: 12px;
  }
  .option-grid {
    grid-template-columns: minmax(0, 1fr);
  }
  .line-grid {
    grid-template-columns: minmax(0, 1fr) minmax(0, 0.6fr) minmax(0, 0.7fr);
    gap: 6px;
  }
  .changes {
    grid-column: 1 / -1;
  }
  .line-head span:last-child {
    display: none;
  }
}
</style>
