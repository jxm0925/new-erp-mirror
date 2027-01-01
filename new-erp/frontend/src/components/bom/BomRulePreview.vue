<template>
  <section v-if="$can(['bom.manage.view', 'bom.manage'])" class="rule-preview">
    <header>
      <h2><i class="el-icon-view" />试算预览</h2>
      <el-button type="success" size="small" icon="el-icon-cpu" :loading="loading" :disabled="standardsLoading" @click="preview">试算最终用料与工序</el-button>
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
      <el-alert
        v-if="result.block_reasons && result.block_reasons.length" title="当前选配无法生成工单" type="error"
        :closable="false" show-icon class="block-alert"
      >
        <div v-for="(reason, index) in result.block_reasons" :key="index">{{ reason }}</div>
      </el-alert>
      <div class="matches">
        <strong>命中规则（{{ result.matched_rules.length }}）</strong>
        <el-tag v-for="(rule, index) in result.matched_rules" :key="index" type="success" size="small">{{ rule.rule_name }}</el-tag>
        <span v-if="!result.matched_rules.length">沿用原用料清单{{ result.routing ? '与路线默认工序' : '' }}</span>
      </div>
      <section v-if="result.routing">
        <header class="section-heading">
          <h3>最终工序与工时</h3>
          <span>{{ routingLabel }}</span>
        </header>
        <div v-for="group in operationStages" :key="group.index" class="material-group">
          <h4>{{ group.name }}</h4>
          <div v-for="op in group.operations" :key="op.routing_operation_id" class="operation" :class="{ skipped: skipped(op) }">
            <div class="operation-label">
              <strong>{{ op.sequence }}. {{ op.operation_name }}</strong>
              <small v-if="op.execution_context === 'shipment'">{{ capabilitySummary(op) }}</small>
              <el-tag v-else size="mini" :type="skipped(op) ? 'info' : 'success'">{{ statuses[op.status] }}</el-tag>
              <el-tag v-if="op.is_default_material_operation" size="mini" type="success" effect="plain">默认接料</el-tag>
            </div>
            <div class="metrics">
              <span v-for="metric in metrics(op)" :key="metric.label">
                {{ metric.label }}
                <template v-if="metric.before !== metric.after"><s>{{ metric.before }}</s> → </template>
                <b :class="{ changed: metric.before !== metric.after }">{{ metric.after }}</b>
              </span>
            </div>
            <small v-if="op.rule_names && op.rule_names.length">命中 {{ op.rule_names.join('、') }}</small>
          </div>
        </div>
      </section>
      <header class="section-heading">
        <h3>最终用料（{{ result.lines.length }}）</h3>
        <el-radio-group v-if="result.routing" v-model="grouped" size="small">
          <el-radio-button :label="true">按工序分组</el-radio-button>
          <el-radio-button :label="false">平铺清单</el-radio-button>
        </el-radio-group>
      </header>
      <section v-for="group in groups" :key="group.id" class="material-group">
        <h4 v-if="grouped">{{ group.name }} <small>{{ group.rows.length }} 项</small></h4>
        <div class="line-grid line-head">
          <span>物料 / 归属工序</span>
          <span class="number">用量</span>
          <span class="number">损耗 / 固定量</span>
          <span>用料变化</span>
        </div>
        <div v-for="(row, index) in group.rows" :key="index" class="line-grid" :class="{ removed: row.removed }">
          <div class="material">
            {{ row.line.component_item_name }}<small>{{ row.line.component_item_code }}</small>
            <div v-if="!row.removed && (result.routing || row.line.assigned_operation_name)" class="assignment">
              {{ row.line.assigned_operation_name || '未分配' }}
              <el-tag v-if="row.line.assignment_source_label" type="info" effect="plain" size="mini">{{ row.line.assignment_source_label }}</el-tag>
              <small v-if="row.line.qty_ratio > 0 && row.line.qty_ratio < 1">分配 {{ percentText(row.line.qty_ratio) }}%</small>
            </div>
          </div>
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
      </section>
      <p v-if="!result.lines.length">当前选配下无剩余用料</p>
    </div>
  </section>
</template>

<script>
import { previewBomRules } from '@/api/erp/bom'
import { capabilitySummary } from '@/utils/shipmentCapabilities'
import { operationStageGroups } from '@/utils/operationStages'
import { pricingText, basePricingText } from '@/utils/performance-pricing'
import { hoursText, percentText, rulePayload, ruleIssue, standardIssue, standardPayload } from './conditionRules'

export default {
  name: 'BomRulePreview',
  props: {
    bom: { type: Object, required: true },
    operations: { type: Array, default: null },
    nodes: { type: Array, required: true },
    routing: { type: Object, default: null },
    performancePermissions: { type: Object, required: true },
    standardsLoading: Boolean,
    cutPreviews: { type: Array, default: null }
  },
  data: () => ({
    selection: [],
    loading: false,
    sequence: 0,
    result: null,
    grouped: false,
    statuses: { active: '参与生产', rule_included: '规则启用', default_skipped: '默认跳过', rule_excluded: '规则跳过' },
    labels: {
      set_qty: { text: '数量调整', type: 'warning' },
      removed: { text: '已移除', type: 'danger' },
      replaced: { text: '已替换', type: 'warning' },
      added: { text: '规则新增', type: 'success' }
    }
  }),
  computed: {
    operationStages() { return operationStageGroups(this.result?.final_operations) },
    perfEdit() { return this.performancePermissions.view && this.performancePermissions.edit },
    routingLabel() {
      const route = this.result.routing || this.routing
      return [route.routing_no, route.routing_name, route.version ? 'V' + route.version : ''].filter(Boolean).join(' · ')
    },
    options() { return this.bom.option_definitions || [] },
    payload() {
      const selected_options = Object.fromEntries(this.options.map((option, i) => [option.option_code, this.selection[i]]).filter(([, value]) => value))
      // 详情由服务端读取已存版本。编辑时按下料栏当前换算用量试算，不依赖上一次保存的快照。
      if (!this.cutPreviews && this.bom.id) return { bom_id: this.bom.id, deleted: this.bom.deleted_at ? 'only' : undefined, selected_options }
      const items = this.bom.items.map((row, index) => ({
        position_uid: row.position_uid, line_no: index + 1, component_item_id: row.component_item_id, child_bom_id: row.child_bom_id || null,
        qty: this.cutPreviews ? this.cutPreviews[index].quantity : row.qty,
        loss_rate: row.loss_rate, fixed_qty: row.fixed_qty, remark: row.remark,
        operation_id: this.cutPreviews ? (row.operation_id || null) : row.operation_binding?.operation_id
      }))
      return {
        bom_id: this.bom.id,
        product_id: this.bom.product_id, output_item_id: this.bom.output_item_id, routing_id: this.bom.routing_id || null,
        operation_standards: this.bom.routing_id ? this.nodes.map(row => standardPayload(row, this.perfEdit)) : [],
        items, ...rulePayload(this.bom, this.perfEdit), selected_options
      }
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
      return this.result.lines.map(line => ({
        line, diffs: byUid.get(line.position_path?.split('/')[0] || line.position_uid) || []
      })).concat(removed)
    },
    groups() {
      if (!this.grouped) return [{ id: 'flat', rows: this.rows }]
      // 同名工序可能出现多次，单料也可跨工序拆分。按节点 ID 而非名称或物料位置归组。
      const groups = new Map(this.result.final_operations.map(node => [
        Number(node.routing_operation_id), { id: node.routing_operation_id, name: node.sequence + '. ' + node.operation_name, rows: [] }
      ]))
      groups.set('unassigned', { id: 'unassigned', name: '未分配工序', rows: [] })
      groups.set('removed', { id: 'removed', name: '已移除用料', rows: [] })
      for (const row of this.rows) {
        const key = row.removed ? 'removed' : Number(row.line.assigned_routing_operation_id)
        const group = groups.get(key) || groups.get('unassigned')
        group.rows.push(row)
      }
      return [...groups.values()].filter(group => group.rows.length)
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
    capabilitySummary,
    percentText,
    skipped(op) { return ['default_skipped', 'rule_excluded'].includes(op.status) },
    metrics(op) {
      const hours = value => value == null ? '未设' : hoursText(value) + 'h'
      const rows = [
        { label: '准备', before: hours(op.base_setup_minutes), after: hours(op.setup_minutes) },
        { label: '单件', before: hours(op.base_unit_minutes), after: hours(op.unit_minutes) }
      ]
      if (this.performancePermissions.view && 'performance_rate' in op) {
        rows.push({ label: '计酬', before: basePricingText(op), after: pricingText(op.resolved_performance || op) })
      }
      return rows
    },
    amount(line) {
      return [Number(line.qty), line.unit_name].filter(value => value != null).join(' ')
    },
    changeDescription(diff) {
      if (diff.type === 'set_qty') return `${this.amount(diff.before)} → ${this.amount(diff.after)}`
      if (diff.type === 'replaced') return `${diff.before.component_item_name} × ${this.amount(diff.before)} → ${diff.after.component_item_name} × ${this.amount(diff.after)}`
      return diff.type === 'removed' ? '原用量 ' + this.amount(diff.before) : ''
    },
    async preview() {
      if (this.loading || this.standardsLoading) return
      if (this.cutPreviews) {
        const issue = ruleIssue(this.bom, this.operations, this.nodes, this.perfEdit)
        if (issue) return this.$message.warning(issue)
        for (const node of this.nodes) {
          const invalid = standardIssue(node, this.perfEdit)
          if (invalid) return this.$message.warning(`工序「${node.operation_name}」的${invalid}`)
        }
      }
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
        if (seq === this.sequence) {
          this.result = data.data
          this.grouped = Boolean(this.result.routing)
        }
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
.operation-label,
.metrics,
.assignment,
.change {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 8px;
}
header {
  justify-content: space-between;
}
h2,
h3,
h4 {
  margin: 0;
}
h2 {
  font-size: 16px;
}
h2 i,
.changed,
.rule-preview ::v-deep .el-radio-button__inner:hover {
  color: #008b4b;
}
.rule-preview ::v-deep .el-radio-button__orig-radio:checked + .el-radio-button__inner {
  color: #fff;
  background: #008b4b;
  border-color: #008b4b;
  box-shadow: -1px 0 0 #008b4b;
}
.block-alert {
  margin-top: 14px;
  line-height: 1.65;
}
.section-heading {
  margin: 16px 0 10px;
}
.section-heading span,
.operation small,
h4 small {
  color: #64748b;
  font-size: 12px;
  font-weight: normal;
}
.operation {
  display: grid;
  grid-template-columns: minmax(0, 1fr) minmax(0, 1.8fr);
  align-items: center;
  padding: 9px 10px;
  gap: 6px 14px;
  line-height: 1.6;
  border-bottom: 1px solid #f1f5f9;
}
.operation-label .el-tag {
  flex: none;
}
.operation-label .el-tag--success,
.matches .el-tag--success {
  border-color: #bbf7d0;
  color: #00763f;
  background: #f0fdf4;
}
.operation-label .el-tag--plain {
  background: #fff;
}
.operation small {
  grid-column: 1 / -1;
}
.skipped,
.metrics s {
  color: #64748b;
}
.skipped strong {
  text-decoration: line-through;
}
.metrics {
  column-gap: 18px;
  font-variant-numeric: tabular-nums;
}
.metrics b {
  font-weight: 600;
}
.material-group h4 {
  padding: 12px 10px 8px;
  color: #00763f;
}
.material-group h4 small {
  margin-left: 5px;
}
.assignment {
  gap: 4px;
  color: #475569;
  margin-top: 4px;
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
  grid-template-columns: minmax(0, 1.6fr) minmax(0, 0.65fr) minmax(0, 0.8fr) minmax(0, 1.7fr);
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
@media (max-width: 1180px) {
  .operation {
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
@media (max-width: 780px) {
  .rule-preview {
    padding: 12px;
  }
  .option-grid {
    grid-template-columns: minmax(0, 1fr);
  }
}
</style>
