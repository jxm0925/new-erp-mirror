<template>
  <div v-if="bom" class="bom-rule-detail">
    <section class="rule-summary">
      <h2><i class="el-icon-set-up" />选配条件与执行规则</h2>
      <p v-if="!options.length">未配置选配条件</p>
      <div v-for="option in options" :key="option.option_code" class="option-line">
        <div>
          <strong>{{ option.option_name }}</strong>
          <small>{{ option.option_code }}</small>
        </div>
        <div class="values">
          <el-tag v-for="value in option.option_values" :key="value" size="small" :type="option.default_value === value ? 'success' : 'info'">
            {{ value }}{{ option.default_value === value ? '（默认）' : '' }}
          </el-tag>
        </div>
        <span>{{ option.is_required ? '必填' : '可选' }}</span>
      </div>
      <p v-if="!rules.length">未配置条件规则，沿用 BOM 用料与路线默认工序</p>
      <article v-for="rule in rules" :key="rule.id" class="rule-info">
        <header>
          <strong>{{ rule.rule_name }}</strong>
          <el-tag size="mini" :type="rule.enabled ? 'success' : 'info'">{{ rule.enabled ? '启用' : '停用' }}</el-tag>
          <span>优先级 {{ rule.priority }}</span>
        </header>
        <div class="condition-text">{{ rule.conditions_json.map(conditionText).join(' 且 ') }}</div>
        <div v-for="(action, index) in rule.actions_json" :key="index" class="action-line">
          <span>{{ actionName(action.type, permissions.view) }}</span>
          <div>
            {{ actionText(action) }}
            <small v-if="action.type === 'add_item'">
              损耗 {{ Number(action.loss_rate || 0) }}% · 固定量 {{ Number(action.fixed_qty || 0) }} · {{ operationText(action) }}
              {{ action.remark ? ' · ' + action.remark : '' }}
            </small>
            <small v-else-if="action.type === 'replace_item'">用料工序 · {{ operationText(action) }}</small>
          </div>
        </div>
        <small v-if="rule.remark">备注&emsp;{{ rule.remark }}</small>
      </article>
    </section>
    <bom-rule-preview :bom="bom" :nodes="routeNodes" :routing="routeInfo" :performance-permissions="permissions" />
  </div>
</template>

<script>
import BomRulePreview from '@/components/bom/BomRulePreview.vue'
import { pricingText } from '@/utils/performance-pricing'
import { actionName, isOperationAction, operatorNames, materialLabel, hoursText } from '@/components/bom/conditionRules'

export default {
  name: 'BomDetail',
  components: { BomRulePreview },
  props: {
    bom: { type: Object, required: true },
    nodes: { type: Array, default: null },
    routing: { type: Object, default: null },
    performancePermissions: { type: Object, default: null }
  },
  computed: {
    // 列表详情直接读取服务端的只读结构，表单只读模式复用已加载的路线节点。
    routeNodes() { return this.nodes || this.bom.operation_standards?.nodes || [] },
    routeInfo() { return this.routing || this.bom.operation_standards?.routing || null },
    permissions() { return this.performancePermissions || this.bom.performance_permissions || {} },
    options() { return this.bom.option_definitions || [] },
    rules() { return this.bom.condition_rules || [] },
    positions() {
      return new Map(this.bom.items.map((line, i) => [line.position_uid, `第 ${i + 1} 行 · ${materialLabel(line)} × ${Number(line.qty)}`]))
    }
  },
  methods: {
    actionName,
    conditionText(condition) {
      const name = this.options.find(option => option.option_code === condition.option_code)?.option_name || condition.option_code
      const value = Array.isArray(condition.value) ? condition.value.join('、') : condition.value
      return `${name} ${operatorNames[condition.operator]} ${value}`
    },
    actionText(action) {
      if (isOperationAction(action.type)) {
        const node = this.routeNodes.find(row => Number(row.routing_operation_id) === Number(action.routing_operation_id))
        const parts = [node ? node.sequence + '. ' + node.operation_name : (action.operation_name || '原路线工序') + '（已失效）']
        if (action.type === 'set_operation_standard') {
          if (action.setup_minutes != null) parts.push('准备 ' + hoursText(action.setup_minutes) + ' 小时/单')
          if (action.unit_minutes != null) parts.push('单件 ' + hoursText(action.unit_minutes) + ' 小时/台')
          if (this.permissions.view && action.performance_mode) {
            const rate = { inherit: '沿用基准', override: pricingText(action), zero: '不计' }
            parts.push('提成 ' + rate[action.performance_mode])
          }
        }
        return parts.join(' · ')
      }
      const original = this.positions.get(action.target_position_uid) || '原用料行已失效'
      if (action.type === 'remove_item') return original
      if (action.type === 'set_qty') return `${original} → ${Number(action.qty) <= 0 ? '移除' : Number(action.qty)}`
      const target = materialLabel(action) || `物料 ${action.component_item_id}（已失效）`
      const qty = action.qty == null ? '沿用原数量' : `× ${Number(action.qty)} ${action.unit_name || ''}`
      return (action.type === 'replace_item' ? original + ' → ' : '') + target + ' ' + qty
    },
    operationText(action) {
      if (!action.operation_id) return '按路线规则'
      const node = this.routeNodes.find(op => Number(op.operation_id) === Number(action.operation_id))
      return action.operation_name || node?.operation_name || `工序 ${action.operation_id}`
    }
  }
}
</script>

<style scoped>
.bom-rule-detail,
.bom-rule-detail * {
  box-sizing: border-box;
  min-width: 0;
}
.bom-rule-detail {
  display: grid;
  gap: 14px;
  font-size: 13px;
  line-height: 1.55;
  overflow-wrap: anywhere;
  color: #475569;
}
.rule-summary {
  background: #fff;
  border-radius: 8px;
  padding: 16px 18px;
}
h2,
header,
.values {
  display: flex;
  align-items: center;
  gap: 8px;
  flex-wrap: wrap;
}
h2 {
  color: #1e293b;
  font-size: 16px;
  margin: 0 0 8px;
}
h2 i,
.action-line > span {
  color: #008b4b;
}
.option-line,
.action-line {
  display: grid;
  gap: 12px;
  grid-template-columns: minmax(0, 1fr) minmax(0, 2.3fr) auto;
  padding: 10px 0;
  align-items: center;
  border-bottom: 1px solid #f1f5f9;
}
.values .el-tag {
  max-width: 100%;
  height: auto;
  white-space: normal;
}
.rule-info {
  padding-top: 16px;
}
strong {
  color: #1e293b;
  font-size: 14px;
}
small {
  display: block;
  color: #64748b;
  font-size: 12px;
}
.condition-text {
  background: #f8fafc;
  border-radius: 4px;
  padding: 8px 10px;
  margin: 8px 0 4px;
}
.action-line {
  grid-template-columns: 120px minmax(0, 1fr);
  align-items: start;
  padding: 6px 10px;
}
@media (max-width: 780px) {
  .option-line,
  .action-line {
    grid-template-columns: minmax(0, 1fr);
    gap: 6px;
  }
  .rule-summary {
    padding: 12px;
  }
}
</style>
