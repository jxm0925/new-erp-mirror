<template>
  <div class="bom-rules">
    <section class="rule-section">
      <header class="section-head">
        <h2><i class="el-icon-set-up" />选配条件定义</h2>
        <div class="tool-group">
          <el-button
            v-for="preset in presets" :key="preset.code" size="small" plain type="success" icon="el-icon-plus"
            :disabled="options.some(option => option.option_code.toLowerCase() === preset.code)"
            @click="addOption(preset)"
          >{{ preset.name }} ({{ preset.values.join('/') }})</el-button>
          <el-button size="small" icon="el-icon-plus" @click="addOption()">自定义条件</el-button>
        </div>
      </header>
      <div v-if="!options.length" class="empty-state">尚未定义选配条件</div>
      <div v-for="(option, index) in options" :key="index" class="option-row">
        <label>条件名
          <el-input v-model.trim="option.option_name" size="small" maxlength="100" placeholder="条件名称" />
        </label>
        <label>编码
          <el-input v-model.trim="option.option_code" size="small" maxlength="64" placeholder="唯一编码" @focus="oldCode = option.option_code" @change="renameCode(option)" />
        </label>
        <div class="values-field">
          <span>可选值</span>
          <div class="tool-group">
            <el-tag v-for="value in option.option_values" :key="value" size="small" type="success" closable @close="removeValue(option, value)">{{ value }}</el-tag>
            <el-input
              v-model.trim="option.nextValue" class="value-input" size="mini" maxlength="100" placeholder="输入可选值"
              @keyup.enter.native.prevent="addValue(option)" @blur="addValue(option)"
            >
              <el-button slot="append" icon="el-icon-plus" aria-label="添加可选值" @mousedown.native.prevent @click="addValue(option)" />
            </el-input>
          </div>
        </div>
        <label>默认值
          <el-select v-model="option.default_value" size="small" clearable placeholder="无默认值">
            <el-option v-for="value in option.option_values" :key="value" :label="value" :value="value" />
          </el-select>
        </label>
        <div class="tool-group option-buttons">
          <el-switch v-model="option.is_required" active-color="#008b4b" active-text="必填" />
          <el-button size="small" type="text" icon="el-icon-delete" class="danger-link" @click="removeOption(option, index)">删除</el-button>
        </div>
      </div>
    </section>

    <section class="rule-section">
      <header class="section-head">
        <h2><i class="el-icon-connection" />用料与工序规则</h2>
        <el-button size="small" type="success" icon="el-icon-plus" @click="addRule">新增规则</el-button>
      </header>
      <div v-if="!rules.length" class="empty-state">尚未配置规则，将沿用 BOM 用料与路线默认工序</div>
      <article v-for="(rule, index) in rules" :key="index" class="rule-card">
        <div class="rule-head">
          <el-input v-model.trim="rule.rule_name" size="small" maxlength="160" placeholder="规则名称" aria-label="规则名称" />
          <label class="priority">优先级
            <el-input-number v-model="rule.priority" size="small" :min="0" :max="4294967295" :precision="0" controls-position="right" title="数值越小越先执行" />
          </label>
          <div class="tool-group">
            <el-switch v-model="rule.enabled" active-color="#008b4b" active-text="启用" />
            <el-button class="danger-link" type="text" size="small" icon="el-icon-delete" :disabled="rule.actions_json.some(rateLocked)" @click="rules.splice(index, 1)">删除规则</el-button>
          </div>
        </div>
        <div class="rule-body">
          <div class="section-head">
            <strong>满足以下全部条件</strong>
            <el-button class="add-link" size="small" type="text" icon="el-icon-plus" @click="rule.conditions_json.push(newCondition())">添加「且」条件</el-button>
          </div>
          <div v-for="(condition, ci) in rule.conditions_json" :key="'condition-' + ci" class="condition-row">
            <span class="condition-prefix">{{ ci ? '且' : '当' }}</span>
            <el-select v-model="condition.option_code" size="small" placeholder="选择选配项" @change="clearValue(condition)">
              <el-option v-for="(option, oi) in options" :key="oi" :label="option.option_name || option.option_code" :value="option.option_code" :disabled="!option.option_code" />
            </el-select>
            <el-select v-model="condition.operator" size="small" placeholder="判断方式" @change="clearValue(condition)">
              <el-option v-for="(name, operator) in operatorNames" :key="operator" :label="name" :value="operator" />
            </el-select>
            <el-select :key="condition.operator" v-model="condition.value" :multiple="condition.operator === 'in'" size="small" placeholder="选择条件值">
              <el-option v-for="val in valuesFor(condition.option_code)" :key="val" :label="val" :value="val" />
            </el-select>
            <el-button class="danger-link" size="small" type="text" icon="el-icon-delete" :disabled="rule.conditions_json.length === 1" @click="rule.conditions_json.splice(ci, 1)">删除</el-button>
          </div>
          <div class="section-head action-heading">
            <strong>执行动作</strong>
            <el-button class="add-link" size="small" type="text" icon="el-icon-plus" @click="rule.actions_json.push(newAction())">添加动作</el-button>
          </div>
          <div v-for="(action, ai) in rule.actions_json" :key="'action-' + ai" class="action-row">
            <el-select :value="action.type" size="small" placeholder="选择动作" :disabled="rateLocked(action)" @change="rule.actions_json.splice(ai, 1, newAction($event, action))">
              <el-option-group v-for="group in actionGroups" :key="group.label" :label="group.label">
                <el-option v-for="type in group.types" :key="type" :label="actionName(type, perfView)" :value="type" />
              </el-option-group>
            </el-select>
            <div v-if="isOperationAction(action.type)" class="action-fields">
              <el-alert v-if="!bom.routing_id" type="warning" show-icon :closable="false" title="请先在「工艺路线与工时提成」中选定工艺路线" />
              <template v-else>
                <el-select
                  v-model="action.routing_operation_id" size="small" filterable placeholder="选择车间生产工序"
                  :disabled="standardsLoading || rateLocked(action)" no-data-text="当前路线没有车间生产工序"
                >
                  <el-option
                    v-for="node in productionNodes" :key="node.routing_operation_id"
                    :value="node.routing_operation_id" :label="nodeLabel(node, action.type)"
                    :disabled="action.type === 'exclude_operation' && node.output_mode !== 'flow_only'"
                  />
                  <el-option
                    v-if="staleNode(action)" disabled :value="action.routing_operation_id"
                    :label="(action.operation_name || '原路线工序') + '（请重新选择）'"
                  />
                </el-select>
                <span v-if="staleNode(action)" class="remove-hint">该工序已不在所选路线中</span>
                <span v-if="rateLocked(action)" class="readonly-rate">提成只读，可调整工时</span>
                <div v-if="action.type === 'set_operation_standard'" class="extra-fields standard-fields">
                  <label>准备工时（小时/单）
                    <el-input v-model.trim="action.setup_hours" size="small" placeholder="留空沿用基准" />
                  </label>
                  <label>单件工时（小时/台）
                    <el-input v-model.trim="action.unit_hours" size="small" placeholder="留空沿用基准" />
                  </label>
                  <div v-if="perfView" class="mode-field">
                    <span>提成方式
                      <el-button v-if="perfEdit && action.performance_mode && !action.price_locked" type="text" class="add-link" @click="action.performance_mode = ''">取消调整</el-button>
                      <small v-else-if="!action.performance_mode">（不调整）</small>
                    </span>
                    <el-radio-group v-model="action.performance_mode" size="small" :disabled="!perfEdit || action.price_locked" class="perf-mode-group">
                      <el-radio-button label="inherit">沿用基准</el-radio-button>
                      <el-radio-button label="override">自定义</el-radio-button>
                      <el-radio-button label="zero">不计</el-radio-button>
                    </el-radio-group>
                  </div>
                  <div v-if="perfView && action.performance_mode === 'override'" class="mode-field">
                    <span>计酬方式与单价 / 比例</span>
                    <bom-pricing-input :row="action" :disabled="!perfEdit" />
                  </div>
                </div>
              </template>
            </div>
            <div v-else class="action-fields">
              <el-select v-if="action.type !== 'add_item'" v-model="action.target_position_uid" size="small" filterable placeholder="选择原 BOM 用料行" no-data-text="请先添加组成物料">
                <el-option v-for="line in baseOptions" :key="line.uid" :label="line.label" :value="line.uid" />
              </el-select>
              <button v-if="['replace_item', 'add_item'].includes(action.type)" type="button" class="material-btn" @click="pick(action)">
                <i class="el-icon-search" />
                <span>{{ materialLabel(action) || (action.type === 'replace_item' ? '选择替换物料' : '选择新增物料') }}</span>
                <small v-if="action.unit_name">{{ action.unit_name }}</small>
              </button>
              <label v-if="action.type !== 'remove_item'" class="qty-field">
                <span v-if="action.type === 'set_qty' && action.qty != null && action.qty <= 0" class="remove-hint">将移除该行</span>
                <span v-else>{{ action.type === 'replace_item' ? '数量（可留空）' : '数量' }}</span>
                <el-input-number
                  :value="action.qty == null ? undefined : Number(action.qty)" size="small" :controls="false"
                  :min="action.type === 'set_qty' ? undefined : 0" :precision="4"
                  :placeholder="action.type === 'replace_item' ? '沿用原数量' : '用量'"
                  @input="$set(action, 'qty', $event)"
                />
              </label>
              <div v-if="['add_item', 'replace_item'].includes(action.type)" class="extra-fields">
                <label v-if="action.type === 'add_item'">损耗 %
                  <el-input-number v-model="action.loss_rate" size="small" :min="0" :max="100" :precision="4" :controls="false" />
                </label>
                <label v-if="action.type === 'add_item'">固定量
                  <el-input-number v-model="action.fixed_qty" size="small" :min="0" :precision="4" :controls="false" />
                </label>
                <label :class="{ 'replace-operation': action.type === 'replace_item' }">
                  {{ action.type === 'replace_item' ? '用料工序（留空按路线规则）' : '用料工序' }}
                  <el-select v-model="action.operation_id" size="small" clearable filterable :placeholder="action.type === 'replace_item' ? '按路线规则重新匹配' : '按路线规则'">
                    <el-option v-for="op in operations" :key="op.id" :label="op.operation_name" :value="op.id" />
                    <el-option v-if="action.operation_id && !operations.some(op => op.id === action.operation_id)" disabled :label="(action.operation_name || '工序 ' + action.operation_id) + '（不在适用路线）'" :value="action.operation_id" />
                  </el-select>
                </label>
                <label v-if="action.type === 'add_item'">用料备注
                  <el-input v-model.trim="action.remark" size="small" maxlength="500" placeholder="可留空" />
                </label>
              </div>
            </div>
            <el-button class="danger-link" size="small" type="text" icon="el-icon-delete" :disabled="rule.actions_json.length === 1 || rateLocked(action)" @click="rule.actions_json.splice(ai, 1)">删除</el-button>
          </div>
          <el-input v-model.trim="rule.remark" class="rule-remark" size="small" maxlength="500" placeholder="规则备注（可选）" />
        </div>
      </article>
    </section>

    <bom-rule-preview
      :bom="bom" :cut-previews="cutPreviews" :operations="operations" :nodes="nodes"
      :routing="routing" :performance-permissions="performancePermissions" :standards-loading="standardsLoading"
    />
    <bom-item-picker master-data :picker="picker" can-edit :current-single-picked-item-id="target && target.component_item_id" :disabled-reason="disabledReason" @select="selectItem" />
  </div>
</template>

<script>
import BomItemPicker, { createBomItemPicker } from './BomItemPicker.vue'
import BomRulePreview from './BomRulePreview.vue'
import BomPricingInput from './BomPricingInput.vue'
import { actionGroups, actionName, isOperationAction, operatorNames, materialLabel, standardInputs } from './conditionRules'

export default {
  name: 'BomConditionRules',
  components: { BomPricingInput, BomItemPicker, BomRulePreview },
  props: {
    bom: { type: Object, required: true },
    operations: { type: Array, required: true },
    nodes: { type: Array, required: true },
    routing: { type: Object, default: null },
    standardsLoading: Boolean,
    performancePermissions: { type: Object, required: true },
    cutPreviews: { type: Array, required: true }
  },
  data: () => ({
    picker: createBomItemPicker('component'),
    target: null,
    oldCode: '',
    actionGroups,
    operatorNames,
    presets: [
      { name: '工作电压', code: 'electric', values: ['220V', '380V'] },
      { name: '原水泵控制', code: 'need_pump', values: ['不需要', '需要'] },
      { name: '阻垢剂', code: 'antiscalant', values: ['无', '有'] }
    ]
  }),
  computed: {
    perfView() { return Boolean(this.performancePermissions.view) },
    perfEdit() { return this.perfView && Boolean(this.performancePermissions.edit) },
    productionNodes() { return this.nodes.filter(node => node.execution_context === 'production') },
    options() { return this.bom.option_definitions },
    rules() { return this.bom.condition_rules },
    conditions() { return this.rules.flatMap(rule => rule.conditions_json) },
    baseOptions() {
      return this.bom.items.map((row, index) => ({
        uid: row.position_uid,
        label: `第 ${index + 1} 行 · ${materialLabel(row)} × ${this.cutPreviews[index].quantity || '—'}`
      })).filter(line => line.uid)
    }
  },
  deactivated() {
    this.picker.visible = false
  },
  methods: {
    actionName,
    isOperationAction,
    rateLocked(action) {
      return this.perfView && (!this.perfEdit || action.price_locked) && action.type === 'set_operation_standard' && Boolean(action.performance_mode)
    },
    nodeLabel(node, actionType) {
      const labels = [node.sequence + '. ' + node.operation_name]
      if (node.is_default_material_operation) labels.push('默认接料')
      if (!node.default_enabled) labels.push('默认跳过')
      if (actionType === 'exclude_operation' && node.output_mode !== 'flow_only') labels.push('入库工序不可跳过')
      return labels.join(' · ')
    },
    staleNode(action) {
      return action.routing_operation_id && !this.productionNodes.some(node => node.routing_operation_id === Number(action.routing_operation_id))
    },
    materialLabel,
    addOption({ name = '', code = '', values = [] } = {}) {
      const sortOrder = this.options.reduce((max, option) => Math.max(max, Number(option.sort_order)), 0)
      this.options.push({
        option_name: name, option_code: code, option_values: [...values],
        default_value: null, is_required: false, sort_order: Math.min(4294967295, sortOrder + 10)
      })
    },
    renameCode(option) {
      if (this.options.some(other => other !== option && other.option_code && other.option_code.toLowerCase() === option.option_code.toLowerCase())) {
        option.option_code = this.oldCode
        return this.$message.warning('选配编码不能重复')
      }
      if (!this.oldCode) return
      const refs = this.conditions.filter(condition => condition.option_code === this.oldCode)
      if (!option.option_code && refs.length) {
        option.option_code = this.oldCode
        return this.$message.warning('规则已引用该选配项，请填写新编码')
      }
      refs.forEach(condition => { condition.option_code = option.option_code })
    },
    addValue(option) {
      const value = option.nextValue
      if (!value) return
      option.nextValue = ''
      if (option.option_values.includes(value)) return this.$message.warning('可选值已存在')
      option.option_values.push(value)
    },
    removeValue(option, value) {
      const used = this.conditions.some(condition => condition.option_code === option.option_code &&
        (Array.isArray(condition.value) ? condition.value.includes(value) : condition.value === value))
      if (used) return this.$message.warning('该值已被规则引用，请先调整规则条件')
      option.option_values.splice(option.option_values.indexOf(value), 1)
      if (option.default_value === value) option.default_value = null
    },
    removeOption(option, index) {
      if (option.option_code && this.conditions.some(condition => condition.option_code === option.option_code)) {
        return this.$message.warning('该选配项已被规则引用，请先调整规则条件')
      }
      this.options.splice(index, 1)
    },
    valuesFor(code) {
      return this.options.find(option => option.option_code === code)?.option_values || []
    },
    clearValue(condition) {
      condition.value = condition.operator === 'in' ? [] : ''
    },
    newCondition() {
      return { option_code: this.options.length === 1 ? this.options[0].option_code : '', operator: 'eq', value: '' }
    },
    newAction(type = 'set_qty', old = {}) {
      const action = { type }
      if (isOperationAction(type)) {
        const node = this.productionNodes.find(row => row.routing_operation_id === old.routing_operation_id)
        action.routing_operation_id = node && (type !== 'exclude_operation' || node.output_mode === 'flow_only') ? node.routing_operation_id : null
        if (type === 'set_operation_standard') Object.assign(action, standardInputs({}))
        return action
      }
      if (type !== 'add_item') action.target_position_uid = old.target_position_uid || null
      if (type === 'replace_item') action.operation_id = null
      if (type === 'add_item') Object.assign(action, { qty: 1, loss_rate: 0, fixed_qty: 0, operation_id: null, remark: '' })
      return action
    },
    addRule() {
      const last = this.rules.reduce((max, rule) => Math.max(max, Number(rule.priority || 0)), 0)
      this.rules.push({
        rule_name: '', priority: Math.min(4294967295, last + 10), enabled: true, remark: '',
        conditions_json: [this.newCondition()], actions_json: [this.newAction()]
      })
    },
    pick(action) {
      this.target = action
      Object.assign(this.picker, { visible: true, rows: [], page: 1, total: 0, perPage: 10 })
    },
    disabledReason(item) {
      if (Number(item.id) === Number(this.bom.output_item_id)) return '不能选择产出物料'
      return item.status === 'enabled' ? '' : '停用物料不可选'
    },
    selectItem(item) {
      if (!this.target || this.disabledReason(item)) return
      const unit = item.unit?.standard_unit || item.unit
      const fields = {
        component_item_id: item.id, component_item_name: item.item_name, component_item_code: item.item_code,
        component_item_spec: item.spec, unit_name: unit?.unit_name
      }
      Object.entries(fields).forEach(([key, value]) => this.$set(this.target, key, value))
      this.picker.visible = false
    }
  }
}
</script>

<style scoped>
.bom-rules,
.bom-rules * {
  box-sizing: border-box;
  min-width: 0;
}
.bom-rules {
  display: grid;
  gap: 14px;
  color: #1e293b;
  font-size: 13px;
}
.rule-section {
  padding: 16px 18px;
  background: #fff;
  border-radius: 8px;
}
.section-head,
.tool-group,
.rule-head,
.priority,
.qty-field,
.action-fields,
.material-btn,
h2 {
  display: flex;
  align-items: center;
  gap: 10px;
}
.section-head,
.tool-group,
.action-fields,
.rule-head {
  flex-wrap: wrap;
}
.section-head {
  justify-content: space-between;
}
h2 {
  margin: 0;
  font-size: 16px;
  line-height: 32px;
}
h2 i,
.add-link,
.material-btn i,
.bom-rules ::v-deep .el-switch__label.is-active {
  color: #008b4b;
}
.tool-group .el-button + .el-button {
  margin-left: 0;
}
.tool-group {
  gap: 8px;
}
.empty-state {
  color: #64748b;
  padding: 18px 0 6px;
  text-align: center;
}
.option-row,
.condition-row,
.action-row,
.extra-fields {
  display: grid;
  align-items: center;
  gap: 12px;
}
.option-row {
  grid-template-columns: minmax(0, 1fr) minmax(0, 1fr) minmax(0, 2.4fr) minmax(0, 1fr) auto;
  margin-top: 14px;
  padding-top: 14px;
  border-top: 1px solid #edf1f5;
}
.option-row label,
.values-field,
.mode-field,
.extra-fields label {
  display: grid;
  color: #475569;
  gap: 6px;
  font-size: 12px;
}
.values-field .tool-group {
  min-height: 32px;
}
.values-field .el-tag {
  max-width: 100%;
  white-space: normal;
  overflow-wrap: anywhere;
  height: auto;
}
.value-input {
  width: 142px;
  max-width: 100%;
}
.value-input ::v-deep .el-input-group__append {
  padding: 0 10px;
  color: #008b4b;
}
.option-buttons {
  margin-top: 22px;
  gap: 14px;
}
.danger-link:not(.is-disabled) {
  color: #ef4444;
}
.rule-card {
  margin-top: 14px;
  border: 1px solid #e2e8f0;
  border-radius: 8px;
}
.rule-head {
  background: #f8fafc;
  padding: 10px 14px;
  gap: 18px;
  border-radius: 8px 8px 0 0;
}
.rule-head > .el-input {
  flex: 1 1 180px;
}
.priority .el-input-number {
  width: 116px;
}
.rule-head .tool-group {
  gap: 16px;
}
.rule-body {
  padding: 6px 14px 14px;
}
.condition-row {
  grid-template-columns: auto minmax(0, 1fr) minmax(150px, 0.5fr) minmax(0, 1.25fr) auto;
  margin-top: 6px;
}
.condition-prefix {
  font-weight: 600;
  color: #00763f;
}
.action-heading {
  margin-top: 14px;
  padding-top: 6px;
  border-top: 1px solid #edf1f5;
}
.action-row {
  grid-template-columns: 170px minmax(0, 1fr) auto;
  align-items: start;
  margin-top: 8px;
}
.action-fields > .el-select,
.material-btn {
  flex: 1 1 185px;
}
.material-btn {
  cursor: pointer;
  min-height: 32px;
  padding: 5px 10px;
  border-radius: 4px;
  background: #f0fdf4;
  color: #00763f;
  border: 1px solid #bbf7d0;
  font-size: 13px;
  text-align: left;
  overflow-wrap: anywhere;
}
.material-btn:hover {
  border-color: #008b4b;
}
.material-btn small {
  flex-shrink: 0;
  margin-left: auto;
}
.qty-field {
  font-size: 12px;
}
.remove-hint {
  color: #b45309;
}
.readonly-rate {
  color: #64748b;
  font-size: 12px;
}
.qty-field .el-input-number {
  width: 116px;
}
.extra-fields {
  flex: 1 0 100%;
  grid-template-columns: minmax(0, 1fr) minmax(0, 1fr) minmax(0, 1.4fr) minmax(0, 2fr);
}
.replace-operation {
  grid-column: span 2;
}
.standard-fields {
  grid-template-columns: minmax(0, 1fr) minmax(0, 1fr) minmax(210px, 1.3fr) minmax(0, 0.9fr);
}
.standard-fields ::v-deep .el-input-group__append {
  padding: 0 8px;
}
.mode-field .add-link {
  font-size: 12px;
  padding: 0;
  margin-left: 6px;
}
.mode-field ::v-deep .el-radio-button__inner {
  padding: 9px 7px;
}
.mode-field ::v-deep .el-radio-button__inner:hover {
  color: #008b4b;
}
.mode-field ::v-deep .el-radio-button__orig-radio:checked + .el-radio-button__inner {
  color: #fff;
  background: #008b4b;
  border-color: #008b4b;
  box-shadow: -1px 0 0 #008b4b;
}
.extra-fields .el-input-number,
.bom-rules .el-select {
  width: 100%;
}
.rule-remark {
  margin-top: 14px;
}
.bom-rules ::v-deep .el-input__inner:focus,
.bom-rules ::v-deep .el-input-number__increase:hover ~ .el-input .el-input__inner,
.bom-rules ::v-deep .el-input-number__decrease:hover ~ .el-input .el-input__inner,
.bom-rules ::v-deep .el-select .is-focus .el-input__inner {
  border-color: #008b4b;
}
.bom-rules ::v-deep .el-input-number__increase:hover,
.bom-rules ::v-deep .el-input-number__decrease:hover {
  color: #008b4b;
}
.bom-rules ::v-deep .el-button--success:not(.is-plain) {
  background: #008b4b;
  border-color: #008b4b;
}
.bom-rules ::v-deep .el-button--success.is-plain:not(.is-disabled) {
  color: #008b4b;
  background: #f0fdf4;
  border-color: #bbf7d0;
}
.bom-rules ::v-deep .el-button--success:not(.is-disabled):hover {
  background: #00763f;
  border-color: #00763f;
  color: #fff;
}
@media (max-width: 1180px) {
  .option-row {
    grid-template-columns: repeat(3, minmax(0, 1fr));
  }
  .values-field {
    grid-column: 1 / 3;
    grid-row: 2;
  }
  .option-buttons {
    margin-top: 0;
  }
  .extra-fields {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
  .standard-fields .mode-field {
    grid-column: 1 / -1;
  }
}
@media (max-width: 780px) {
  .rule-section,
  .rule-head,
  .rule-body {
    padding: 12px;
  }
  .condition-row,
  .option-row,
  .action-row,
  .extra-fields {
    grid-template-columns: minmax(0, 1fr);
    gap: 8px;
  }
  .values-field {
    grid-area: auto;
  }
  .replace-operation {
    grid-column: 1;
  }
  .action-row > .el-button,
  .condition-row > .el-button {
    justify-self: end;
  }
  .action-fields > .el-select,
  .material-btn {
    flex-basis: 100%;
  }
}
</style>
