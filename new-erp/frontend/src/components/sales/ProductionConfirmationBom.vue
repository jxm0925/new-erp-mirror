<template>
  <section class="batch-bom" :class="{ 'is-collapsed': bom && !expanded }">
    <div class="bom-head" :class="{ 'is-clickable': bom }" @click="toggle">
      <div class="bom-info">
        <div class="bom-summary">
          <h3 class="bom-title">{{ historical ? '已确认生产BOM' : '本单生产BOM' }}</h3>
          <template v-if="bom">
            <span>共 {{ itemCount }} 项物料</span>
            <strong v-if="!historical && quantity > 0 && !itemCount" class="bom-note">无用料明细</strong>
            <strong v-if="(draft || historical) && (replaced || removed || added)" class="bom-changes">{{ adjustmentSummary }}</strong>
            <span v-else-if="canAdjust && bom.has_standard_bom !== false">· 可{{ operations.length ? '新增、' : '' }}替换或移除本单用料</span>
          </template>
        </div>
        <div class="bom-meta">
          <span v-if="bom && bom.has_standard_bom === false" class="bom-version">暂无标准 BOM{{ canEdit && quantity > 0 ? ' · 可直接添加本单用料' : '' }}</span>
          <span v-else-if="bom" class="bom-version">标准BOM {{ productionVersionLabel(bom.version) }}<small v-if="bom.bom_no"> · {{ bom.bom_no }}</small></span>
          <span v-if="bom && bom.temporary_bom_no" class="bom-version">临时 BOM · {{ bom.temporary_bom_no }}</span>
          <span v-if="batch" class="bom-batch">批次 {{ batch.fulfillment_id }} · {{ batch.confirmed_at || '—' }}</span>
          <span v-if="batch && batch.demand_status === 'superseded'" class="bom-batch">已被后续安排替代</span>
          <strong>{{ historical ? '已确认生产' : '本次生产' }} {{ number(quantity) }} {{ unit }}</strong>
        </div>
      </div>
      <el-button
        v-if="bom"
        class="bom-entry bom-toggle"
        :class="{ 'is-secondary': expanded || !canAdjust }"
        type="success"
        plain
        size="mini"
        :icon="expanded ? 'el-icon-arrow-up' : canAdjust ? 'el-icon-edit' : 'el-icon-view'"
        :aria-expanded="expanded ? 'true' : 'false'"
        @click.stop="toggle"
      >
        {{ expanded ? '收起 BOM' : `${canAdjust ? '调整' : '查看'}本单 BOM (${itemCount}项)` }}
      </el-button>
    </div>
    <div v-if="options.length || rules.length" class="bom-rules">
      <strong>生效选配与命中规则</strong>
      <span v-for="option in options" :key="'option-' + option.code" class="bom-option">{{ option.name }}：{{ option.value }}</span>
      <span v-for="rule in rules" :key="'rule-' + rule.id" class="bom-rule">命中规则：{{ rule.rule_name }}</span>
    </div>
    <div v-if="historical && !bom" class="bom-note">未记录本批BOM</div>
    <div v-if="conflict" class="bom-conflict" role="status">
      <span>{{ conflict }}</span>
      <el-button v-if="editable" type="text" size="mini" @click="$emit('reset')">清除原调整并重新核对</el-button>
    </div>
    <template v-if="expanded && bom">
      <div v-if="bom.block_reason" class="bom-note">{{ bom.block_reason }}</div>
      <div v-if="canEdit && quantity > 0" class="bom-toolbar">
        <el-button
          class="bom-entry"
          type="success"
          plain
          size="mini"
          icon="el-icon-plus"
          :disabled="!!addLimit"
          :title="addLimit"
          @click="$emit('add')"
        >添加物料</el-button>
        <span v-if="addLimit" class="bom-note">{{ addLimit }}</span>
      </div>
      <div v-if="items.length" class="bom-table-wrap">
        <table class="bom-table" :class="{ 'has-additions': added }">
          <thead>
            <tr>
              <th scope="col">序号</th>
              <th scope="col">{{ added ? '物料 / 规格' : '标准物料 / 规格' }}</th>
              <th scope="col" class="material-qty">{{ baseUnit ? `每${baseUnit}用量` : '单位用量' }}</th>
              <th scope="col" class="material-qty">本次用量</th>
              <th scope="col">用料工序</th>
              <th scope="col">本单调整</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="(item, index) in items" :key="item.position_key" :class="{ 'is-removed': item.removed }">
              <td>{{ String(index + 1).padStart(2, '0') }}</td>
              <td>
                <b>{{ item.standard.item_name }}</b><span v-if="item.standard.spec && !item.standard.item_name?.includes(item.standard.spec)"> / {{ item.standard.spec }}</span>
                <span v-if="item.added" class="added-chip">本单新增</span>
                <small v-if="item.standard.item_code" class="bom-code">{{ item.standard.item_code }}</small>
                <small v-if="item.rule_source" class="bom-source">{{ item.rule_source.action_label || '规则' }} · {{ item.rule_source.rule_name }}</small>
              </td>
              <td class="material-qty" :data-label="baseUnit ? `每${baseUnit}用量` : '单位用量'">
                <el-input-number
                  v-if="item.added && canEdit && quantity > 0"
                  :ref="'addition-' + item.addition_key"
                  class="addition-qty"
                  size="mini"
                  :label="item.standard.item_name + '单位用量'"
                  :value="item.qty"
                  :min="0.0001"
                  :max="9999999999.9999"
                  :precision="item.unit_precision"
                  :controls="false"
                  @input.native="previewQuantity(item, $event.target.value)"
                  @blur="quantityPreview = null"
                  @change="commitQuantity(item, $event)"
                />
                <template v-else>{{ number(item.qty) }}</template>
                {{ item.standard.unit_name }}
              </td>
              <td class="material-qty" data-label="本次用量" :title="quantityTitle(item)">
                {{ item.removed ? '0' : number(item.total) }} {{ item.standard.unit_name }}
                <small v-if="item.removed && item.total > 0" class="bom-code">原需 {{ number(item.total) }} {{ item.standard.unit_name }}</small>
              </td>
              <td data-label="用料工序">
                <el-select
                  v-if="item.added && canEdit && quantity > 0"
                  class="addition-operation"
                  size="mini"
                  :aria-label="item.standard.item_name + '用料工序'"
                  :value="item.operation_id"
                  clearable
                  :placeholder="item.standard.default_operation_name || '按路线默认'"
                  :title="item.operation_name || item.standard.default_operation_name || '按路线默认'"
                  @change="$emit('update-addition-operation', { key: item.addition_key, operationId: $event })"
                >
                  <el-option v-for="op in operations" :key="op.routing_operation_id" :label="op.operation_name" :value="op.operation_id" />
                </el-select>
                <template v-else>{{ item.operation_name || (item.added ? item.standard.default_operation_name || '按路线默认' : '—') }}</template>
              </td>
              <td>
                <div class="bom-choice">
                  <template v-if="item.added">
                    <span class="added-chip">{{ pending ? '待核实新增' : '本单新增' }}</span>
                    <button v-if="canEdit" type="button" class="remove-material" @click="$emit('remove-addition', item.addition_key)">移除</button>
                  </template>
                  <template v-else-if="item.removed">
                    <span class="removed-chip">{{ pending ? '待核实移除' : '已移除' }}</span>
                    <el-button v-if="canEdit" type="text" size="mini" @click="$emit('undo-removal', item.position_key)">撤销移除</el-button>
                  </template>
                  <template v-else-if="item.replacement">
                    <span class="original-chip">原：{{ materialLabel(item.standard) }}</span>
                    <button
                      v-if="canChoose(item)"
                      type="button"
                      class="replacement-chip"
                      :aria-label="`重新选择替换物料，当前为${materialLabel(item.replacement)}`"
                      @click="$emit('choose', item.position_key)"
                    >本单：{{ materialLabel(item.replacement) }} <i class="el-icon-arrow-down" /></button>
                    <span v-else class="replacement-chip">本单：{{ materialLabel(item.replacement) }}</span>
                    <span class="replacement-chip">{{ pending ? '待核实' : '已替换' }}</span>
                  </template>
                  <template v-else>
                    <span>沿用标准</span>
                    <small v-if="canEdit && item.replacement_block_reason" class="bom-note">{{ item.removal_block_reason || `不可替换：${item.replacement_block_reason}` }}</small>
                  </template>
                  <div v-if="canEdit && !item.removed && !item.added" class="bom-actions">
                    <el-button v-if="canChoose(item)" type="success" plain size="mini" @click="$emit('choose', item.position_key)">{{ item.replacement ? '重新选择' : '选择替换' }}</el-button>
                    <el-button v-if="item.replacement" class="undo-replacement" type="text" size="mini" @click="$emit('undo', item.position_key)">撤销替换</el-button>
                    <button
                      v-if="item.can_remove && quantity > 0"
                      type="button"
                      class="remove-material"
                      :disabled="!!removeLimit"
                      :title="removeLimit || (item.replacement ? '取消替换并移除此位置' : '仅从本单 BOM 移除')"
                      @click="$emit('remove', item.position_key)"
                    >本单移除</button>
                    <small v-if="item.can_remove && quantity > 0 && removeLimit" class="bom-note">{{ removeLimit }}</small>
                  </div>
                </div>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
      <div v-else-if="!bom.block_reason" class="bom-note">{{ canEdit && quantity <= 0 ? '请先填写工单生产数量' : '暂无BOM物料' }}</div>
      <div v-if="items.length" class="bom-footer">
        <strong>{{ adjustmentSummary }}</strong>
        <span v-if="quantity > 0">{{ historical ? '该批' : '本次' }} {{ number(quantity) }} {{ unit }}按同一份BOM生产</span>
        <span v-else>本次生产量为 0，调整不生效</span>
        <template v-if="replaced || removed || added">
          <el-input
            v-if="canEdit"
            size="mini"
            aria-label="BOM调整原因"
            required
            placeholder="必填，请填写调整原因"
            :value="reason"
            maxlength="500"
            @input="$emit('update-reason', $event)"
          >
            <template slot="prepend"><span class="required-mark">*</span> 调整原因</template>
          </el-input>
          <span v-else-if="reason" class="bom-reason">调整原因：{{ reason }}</span>
        </template>
      </div>
    </template>
  </section>
</template>

<script>
import { bomAdditionPrecision, productionVersionLabel } from '@/utils/sales-production-confirmation.mjs'

export default {
  name: 'ProductionConfirmationBom',
  props: {
    bom: { type: Object, default: null },
    batch: { type: Object, default: null },
    draft: { type: Object, default: null },
    quantity: { type: Number, required: true },
    productionBaseQty: { type: Number, required: true },
    unit: { type: String, default: '' },
    baseUnit: { type: String, default: '' },
    editable: Boolean,
    historical: Boolean,
    pending: Boolean,
    conflict: { type: String, default: '' }
  },
  data () {
    return { expanded: !!this.draft || this.pending, quantityPreview: null }
  },
  computed: {
    options () {
      const labels = this.bom?.bom_option_labels || {}
      return Object.entries(this.bom?.resolved_bom_options || {}).map(([code, value]) => ({
        code, value, name: labels[code] || code
      }))
    },
    rules () {
      return this.bom?.applied_rules || []
    },
    operations () {
      return this.bom?.available_operations || []
    },
    canEdit () {
      return this.editable && !this.historical && !this.pending && !this.conflict
    },
    canAdjust () {
      return this.canEdit && (this.itemCount > 0 || this.operations.length > 0)
    },
    itemCount () {
      // 普通折叠行直接取数量，历史批次还要计入单独存放的已移除位置。
      return this.standardItemCount - this.removed + this.added
    },
    standardItemCount () {
      const items = this.bom?.items || []
      return this.historical ? items.filter(item => !item.added).length + this.removed : items.length
    },
    items () {
      const rows = [...(this.bom?.items || [])]
      if (this.historical && this.bom?.removed_items?.length) {
        // 按确认时的展开顺序展示，避免相同物料在多个位置时历史行号错位。
        rows.push(...this.bom.removed_items.map(item => ({ ...item, removed: true })))
        rows.sort((a, b) => a.position_index - b.position_index)
      }
      const removals = new Set(this.draft?.removals)
      const positions = rows.map(item => {
        const effective = { id: item.component_item_id, item_name: item.component_item_name, item_code: item.component_item_code, spec: item.spec, unit_name: item.unit_name }
        const removed = this.historical ? !!item.removed : removals.has(item.position_key)
        return {
          ...item,
          removed,
          standard: item.original_component || effective,
          replacement: removed ? null : (item.original_component ? effective : this.draft?.replacements?.[item.position_key]),
          total: this.totalQuantity(item)
        }
      })
      if (!this.historical) {
        for (const addition of this.draft?.additions || []) {
          const { key, item, qty, operation_id, operation_name } = addition
          const value = this.quantityPreview?.key === key ? this.quantityPreview.value : qty
          positions.push({
            position_key: 'added:' + key, addition_key: key, added: true, standard: item,
            qty, operation_id, operation_name, unit_precision: bomAdditionPrecision(item),
            total: (this.productionBaseQty * Number(value || 0)).toFixed(4)
          })
        }
      }
      return positions
    },
    replaced () {
      return this.items.filter(item => item.replacement).length
    },
    removed () {
      if (this.historical) return this.bom?.removed_items?.length || 0
      return this.items.filter(item => item.removed).length
    },
    added () {
      return this.historical ? this.items.filter(item => item.added).length : this.draft?.additions?.length || 0
    },
    adjustmentSummary () {
      return this.pending
        ? `待核实：替换 ${this.replaced} · 移除 ${this.removed} · 新增 ${this.added}`
        : `已替换 ${this.replaced} · 已移除 ${this.removed} · 已新增 ${this.added}`
    },
    addLimit () {
      if (!this.operations.length) return '请先配置有效的车间工序'
      return this.added >= 100 ? '最多新增 100 项物料' : ''
    },
    removeLimit () {
      if (this.standardItemCount - this.removed + this.added <= 1) return '至少保留 1 项物料'
      return this.removed >= 100 ? '最多移除 100 项物料' : ''
    },
    reason () {
      return this.historical ? this.bom?.adjustment_reason : this.draft?.reason
    }
  },
  methods: {
    productionVersionLabel,
    focusAddition (key) {
      const input = this.$refs['addition-' + key]?.[0]
      input?.$el.scrollIntoView({ block: 'center' })
      input?.select()
    },
    previewQuantity (item, value) {
      // 输入框失焦才提交舍入后的值，键入期间只联动本次用量，不覆盖尚未输完的小数。
      const qty = Number(value)
      this.quantityPreview = { key: item.addition_key, value: Number.isFinite(qty) && qty > 0 ? qty : 0 }
    },
    commitQuantity (item, qty) {
      this.quantityPreview = null
      // 整件输入 0 时 Element 会将内部值截到 min=0.0001，按显示精度还原后再联动总量和提交校验。
      const value = qty == null ? undefined : Number(qty.toFixed(item.unit_precision))
      this.$emit('update-addition-qty', { key: item.addition_key, qty: value })
    },
    toggle () {
      if (this.bom) this.expanded = !this.expanded
    },
    expandAndScroll () {
      this.expanded = true
      this.$nextTick(() => {
        this.$el.scrollIntoView({ behavior: 'smooth', block: 'start' })
      })
    },
    materialLabel (item) {
      return item.spec && !item.item_name?.includes(item.spec) ? `${item.item_name} / ${item.spec}` : item.item_name
    },
    canChoose (item) {
      return this.canEdit && this.quantity > 0 && item.can_replace
    },
    number (value) {
      return Number(value || 0).toLocaleString('zh-CN', { maximumFractionDigits: 8 })
    },
    quantityTitle (item) {
      if (!Number(item.loss_rate) && !Number(item.fixed_qty)) return ''
      return `按生产数量和单位用量计算，含损耗 ${this.number(item.loss_rate)}% 和本批固定用量 ${this.number(item.fixed_qty)} ${item.standard.unit_name || ''}`
    },
    totalQuantity (item) {
      if (this.historical || this.productionBaseQty === Number(this.bom.production_base_qty)) return item.total_required_qty
      if (this.productionBaseQty <= 0) return 0
      return (this.productionBaseQty * Number(item.qty) * (1 + Number(item.loss_rate || 0) / 100) + Number(item.fixed_qty || 0)).toFixed(4)
    }
  }
}
</script>

<style scoped>
.batch-bom {
  grid-column: 1 / -1;
  /* 快捷定位时为固定页头、标签栏和间距留出空间，长清单也能直接看到添加按钮。 */
  scroll-margin-top: 102px;
  box-sizing: border-box;
  min-width: 0;
  padding: 8px;
  border: 1px solid #b9ddcb;
  border-left: 4px solid #008b4b;
  border-radius: 6px;
  background: linear-gradient(180deg, #f4fbf7 0%, #fbfdfc 58%);
  font-size: 12px;
  overflow-wrap: anywhere;
}
.batch-bom.is-collapsed {
  border-color: #008b4b;
  background: #f0fdf4;
}
.batch-bom * {
  box-sizing: border-box;
  min-width: 0;
}
.batch-bom .el-button--text {
  color: #00763f;
}
.batch-bom .el-button--text:hover {
  color: #006334;
  text-decoration: underline;
}
.bom-head,
.bom-summary,
.bom-meta {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 5px 10px;
}
.bom-head {
  padding: 3px 5px;
}
.bom-head.is-clickable {
  cursor: pointer;
}
.bom-info {
  flex: 1 1 280px;
}
.bom-summary {
  color: #475569;
  line-height: 1.5;
}
.bom-title {
  margin: 0;
  font-size: 14px;
  color: #1e293b;
}
.bom-changes {
  color: #00763f;
}
.bom-meta {
  margin-top: 4px;
}
.bom-version,
.replacement-chip {
  padding: 3px 7px;
  border-radius: 4px;
  background: #e8f8ee;
  color: #006334;
  font-weight: 600;
}
button.replacement-chip {
  border: 0;
  cursor: pointer;
  font: inherit;
  font-weight: 600;
}
button.replacement-chip:hover {
  background: #d3f1de;
}
.bom-toggle {
  margin-left: auto;
}
.bom-head ::v-deep .bom-toggle.el-button.is-secondary:not(:hover):not(:focus) {
  border-color: #b9ddcb;
  background: #fff;
  font-weight: 500;
}
.bom-rules {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 5px 7px;
  padding: 0 5px 8px;
  color: #475569;
  line-height: 1.5;
}
.bom-rules span {
  max-width: 100%;
  padding: 2px 8px;
  border-radius: 10px;
}
.bom-option {
  color: #006334;
  background: #e8f8ee;
}
.bom-rule {
  color: #92400e;
  background: #fef3d9;
}
.bom-source {
  display: block;
  margin-top: 2px;
  color: #00763f;
  font-size: 11px;
  line-height: 1.4;
}
.bom-table-wrap {
  container-type: inline-size;
  overflow-x: auto;
}
.bom-toolbar {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 6px 10px;
  padding: 5px 5px 8px;
}
.bom-toolbar .bom-entry.el-button.is-plain.is-disabled {
  border-color: #e2e8f0;
  background: #f8fafc;
  color: #64748b;
}
.added-chip {
  display: inline-block;
  padding: 2px 6px;
  border-radius: 10px;
  color: #00763f;
  background: #dcfce7;
  font-size: 11px;
  font-weight: 600;
  white-space: nowrap;
}
.bom-table b ~ .added-chip {
  margin-left: 4px;
}
.bom-table .addition-qty {
  width: 70px;
  max-width: 100%;
}
.bom-table .addition-qty ::v-deep .el-input__inner {
  padding: 0 5px;
  text-align: right;
}
.bom-table .addition-operation {
  width: 106px;
  max-width: 100%;
}
.addition-operation ::v-deep .el-input__inner {
  padding-left: 8px;
  padding-right: 28px;
}
.bom-table ::v-deep .el-input__inner:focus,
.bom-table ::v-deep .el-select .el-input.is-focus .el-input__inner {
  border-color: #008b4b;
}
.bom-table {
  width: 100%;
  border-collapse: separate;
  border-spacing: 0;
  text-align: left;
}
.bom-table th,
.bom-table td {
  padding: 7px 8px;
  border-bottom: 1px solid #e2e8f0;
}
.bom-table th {
  background: #eaf0f1;
  white-space: nowrap;
}
.bom-table th:first-child {
  border-radius: 5px 0 0 5px;
}
.bom-table th:last-child {
  border-radius: 0 5px 5px 0;
  width: 42%;
}
.bom-table td:first-child,
.material-qty {
  white-space: nowrap;
  font-variant-numeric: tabular-nums;
}
.material-qty {
  text-align: right;
}
.bom-choice,
.bom-actions,
.bom-footer {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 6px 8px;
}
.bom-actions:empty {
  display: none;
}
.bom-actions {
  column-gap: 5px;
}
.bom-actions > * {
  flex: none;
}
.bom-table .is-removed {
  background: #f8fafc;
  color: #64748b;
}
.is-removed b {
  text-decoration: line-through;
  text-decoration-color: #94a3b8;
}
.removed-chip {
  padding: 3px 9px;
  border-radius: 12px;
  background: #ffedd5;
  color: #9a3412;
  font-weight: 600;
}
.required-mark {
  color: #b42318;
}
.remove-material {
  border: 1px solid #f2c5bf;
  border-radius: 3px;
  padding: 5px 8px;
  color: #ab3529;
  background: #fff;
  font: inherit;
  line-height: 1;
  cursor: pointer;
}
.remove-material:hover:not(:disabled) {
  background: #fef2f2;
  border-color: #e9a099;
}
.remove-material:disabled {
  border-color: #e2e8f0;
  background: #f8fafc;
  color: #64748b;
  cursor: not-allowed;
}
.bom-choice .el-button + .el-button {
  margin-left: 0;
}
.bom-choice .el-button--mini {
  padding: 5px 8px;
}
.bom-choice .bom-actions .el-button--text {
  padding-inline: 0;
}
.original-chip {
  padding: 3px 7px;
  border-radius: 4px;
  background: #f1f5f9;
  color: #334155;
}
.bom-choice .undo-replacement {
  color: #334155;
}
.bom-code {
  display: block;
  color: #64748b;
  overflow-wrap: anywhere;
}
.bom-footer {
  margin-top: 8px;
  padding: 7px 10px;
  border-radius: 5px;
  background: #edfaf2;
  color: #006334;
}
.bom-footer .el-input {
  flex: 1 1 230px;
  width: auto;
  min-width: 0;
}
.bom-batch,
.bom-note {
  color: #64748b;
}
div.bom-note,
.bom-conflict {
  padding: 6px 10px;
}
.bom-conflict {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 4px 8px;
  background: #fffbeb;
  color: #92400e;
}
.bom-reason {
  overflow-wrap: anywhere;
}
@container (min-width: 681px) {
  .bom-table.has-additions {
    table-layout: fixed;
  }
  .has-additions th:first-child {
    width: 42px;
  }
  .has-additions th:nth-child(3) {
    width: 108px;
  }
  .has-additions th:nth-child(4) {
    width: 72px;
  }
  .has-additions th:nth-child(5) {
    width: 122px;
  }
  .bom-table.has-additions th:last-child {
    width: 222px;
  }
  .has-additions td.material-qty {
    white-space: normal;
  }
}
@container (max-width: 680px) {
  .bom-table,
  .bom-table tbody {
    display: block;
  }
  .bom-table thead {
    position: absolute;
    clip-path: inset(50%);
    width: 1px;
    height: 1px;
    overflow: hidden;
  }
  .bom-table tbody tr {
    display: grid;
    grid-template-columns: auto minmax(0, 1fr);
    align-items: baseline;
    padding: 7px 4px;
    border-bottom: 1px solid #e2e8f0;
  }
  .bom-table td {
    padding: 3px 4px;
    border: 0;
  }
  .bom-table td:nth-child(n+3) {
    grid-column: 1 / -1;
  }
  .bom-table td[data-label] {
    text-align: right;
    white-space: normal;
  }
  .bom-table td[data-label]::before {
    content: attr(data-label);
    float: left;
    margin-right: 6px;
    color: #64748b;
  }
}
</style>
