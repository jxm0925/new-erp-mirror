<template>
  <div v-if="bom" class="bom-rule-detail">
    <section class="rule-summary">
      <h2><i class="el-icon-set-up" />选配条件与用料规则</h2>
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
      <p v-if="!rules.length">未配置用料规则，沿用原用料清单</p>
      <article v-for="rule in rules" :key="rule.id" class="rule-info">
        <header>
          <strong>{{ rule.rule_name }}</strong>
          <el-tag size="mini" :type="rule.enabled ? 'success' : 'info'">{{ rule.enabled ? '启用' : '停用' }}</el-tag>
          <span>优先级 {{ rule.priority }}</span>
        </header>
        <div class="condition-text">{{ rule.conditions_json.map(conditionText).join(' 且 ') }}</div>
        <div v-for="(action, index) in rule.actions_json" :key="index" class="action-line">
          <span>{{ actionNames[action.type] }}</span>
          <div>
            {{ actionText(action) }}
            <small v-if="action.type === 'add_item'">
              损耗 {{ Number(action.loss_rate || 0) }}% · 固定量 {{ Number(action.fixed_qty || 0) }} · {{ operationText(action) }}
              {{ action.remark ? ' · ' + action.remark : '' }}
            </small>
          </div>
        </div>
        <small v-if="rule.remark">备注　{{ rule.remark }}</small>
      </article>
    </section>
    <bom-rule-preview :bom="bom" />
  </div>
  <div v-else class="bom-detail-redirect" v-loading="true">
    <p>正在载入 BOM 方案详情...</p>
  </div>
</template>

<script>
import BomRulePreview from '@/components/bom/BomRulePreview.vue'
import { actionNames, operatorNames, materialLabel } from '@/components/bom/conditionRules'

export default {
  name: 'BomDetail',
  components: { BomRulePreview },
  props: { bom: { type: Object, default: null } },
  data: () => ({ actionNames }),
  computed: {
    options() { return this.bom.option_definitions || [] },
    rules() { return this.bom.condition_rules || [] },
    positions() {
      return new Map(this.bom.items.map((line, i) => [line.position_uid, `第 ${i + 1} 行 · ${materialLabel(line)} × ${Number(line.qty)}`]))
    }
  },
  created() {
    // 列表内直接渲染详情页签。通过旧地址进入时继续在列表弹窗打开同一张 BOM。
    if (this.bom) return
    const id = this.$route.params.id
    const query = { view_id: id }
    if (this.$route.query.deleted === 'only') query.deleted = 'only'
    this.$router.replace({ path: '/bom/boms', query })
  },
  methods: {
    conditionText(condition) {
      const name = this.options.find(option => option.option_code === condition.option_code)?.option_name || condition.option_code
      const value = Array.isArray(condition.value) ? condition.value.join('、') : condition.value
      return `${name} ${operatorNames[condition.operator]} ${value}`
    },
    actionText(action) {
      const original = this.positions.get(action.target_position_uid) || '原用料行已失效'
      if (action.type === 'remove_item') return original
      if (action.type === 'set_qty') return `${original} → ${Number(action.qty) <= 0 ? '移除' : Number(action.qty)}`
      const target = materialLabel(action) || `物料 ${action.component_item_id}（已失效）`
      const qty = action.qty == null ? '沿用原数量' : `× ${Number(action.qty)} ${action.unit_name || ''}`
      return (action.type === 'replace_item' ? original + ' → ' : '') + target + ' ' + qty
    },
    operationText(action) {
      if (!action.operation_id) return '按路线规则'
      const node = this.bom.operation_standards?.nodes?.find(op => Number(op.operation_id) === Number(action.operation_id))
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
  grid-template-columns: 68px minmax(0, 1fr);
  align-items: start;
  padding: 6px 10px;
}
@media (max-width: 780px) {
  .option-line {
    grid-template-columns: minmax(0, 1fr);
    gap: 6px;
  }
  .rule-summary {
    padding: 12px;
  }
}
.bom-detail-redirect {
  display: flex;
  justify-content: center;
  align-items: center;
  height: calc(100vh - 60px);
  color: #64748b;
  font-size: 14px;
}
</style>
