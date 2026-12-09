<template>
<el-table v-if="type === 'request'"
          :data="form.items"
          size="small"
          border
          stripe
          class="items-table"
          @selection-change="handleRequestSelectionChange"
        >
          <el-table-column type="selection" width="48" align="center" />
          <el-table-column type="index" label="#" width="45" align="center" />
          <el-table-column label="物料信息" min-width="225">
            <template slot-scope="{row}">
              <div v-if="row.item_id" class="item-cell-box">
                <div class="item-cell-info">
                  <span class="code-badge">{{ itemCode(row.item_id) }}</span>
                  <strong class="item-name-bold" :title="itemNameOnly(row.item_id)">{{ itemNameOnly(row.item_id) }}</strong>
                </div>
                <el-button type="text" size="mini" class="theme-link-btn" icon="el-icon-refresh" @click.stop="openItemPicker(row)">更换</el-button>
              </div>
              <div v-else class="empty-item-cell">
                <el-button size="mini" plain type="success" icon="el-icon-search" @click.stop="openItemPicker(row)">选择物料</el-button>
              </div>
            </template>
          </el-table-column>
          <el-table-column label="规格型号" min-width="150">
            <template slot-scope="{row}">
              <el-input
                v-model="row.spec_model"
                size="small"
                placeholder="规格型号"
                :disabled="!row.item_id"
              />
            </template>
          </el-table-column>
          <el-table-column label="采购数量" width="128">
            <template slot-scope="{row}">
              <el-input-number :key="`${row.item_id || 'empty'}:${row.purchase_unit_id || 'unit'}`" v-model="row.purchase_quantity" :min="purchaseStep(row)" :step="purchaseStep(row)" :disabled="!row.item_id" @change="refreshPlanning(row)" size="small" controls-position="right" style="width: 100%" />
            </template>
          </el-table-column>
          <el-table-column label="采购单位" width="178">
            <template slot-scope="{row}">
              <paged-record-select v-model="row.purchase_unit_id" size="small" placeholder="选择采购单位" :disabled="!row.item_id" style="width: 100%" @change="refreshPlanning(row)" :key="'purchase-unit-' + row.item_id" :params="{ item_id: row.item_id }" :request="params => purchaseConversions(row, params)" value-key="purchase_unit_id" :selected-rows.sync="row._conversionOptions" :local-rows="localConversionOptions(row)" :label="purchaseOptionLabel" :columns="[{ prop: 'purchase_unit.unit_name', label: '采购单位' }, { prop: 'factor', label: '换算比例' }, { prop: 'base_unit.unit_name', label: '基本单位' }]" title="选择采购单位" />
            </template>
          </el-table-column>
          <el-table-column label="折合库存" width="136">
            <template slot-scope="{row}">
              <div v-if="row.item_id" class="stock-conversion-cell">
                <span v-if="row._planningPending" class="planning-calc-hint"><i class="el-icon-loading" /> 计算中</span>
                <!-- 换算问题直接写在格内（含建议数量），不用再悬停查看。 -->
                <span v-else-if="row._planningError" class="planning-error-inline"><i class="el-icon-warning-outline" /> {{ row._planningError }}</span>
                <div v-else class="stock-qty-badge">
                  <strong class="stock-num">{{ plannedBaseQty(row) }}</strong>
                  <span class="stock-unit-label">{{ plannedBaseUnit(row) }}</span>
                  <el-tooltip
                    v-if="isConvertedUnit(row)"
                    :content="conversionFormulaTip(row)"
                    placement="top"
                  >
                    <i class="el-icon-info stock-info-icon" />
                  </el-tooltip>
                </div>
              </div>
              <span v-else class="cell-empty-dash">-</span>
            </template>
          </el-table-column>
          <el-table-column label="期望到货" width="155">
            <template slot-scope="{row}">
              <el-date-picker v-model="row.expected_date" value-format="yyyy-MM-dd" placeholder="选择交期" size="small" style="width: 100%" />
            </template>
          </el-table-column>
          <el-table-column label="目标仓库" width="160">
            <template slot-scope="{row}">
              <paged-record-select v-model="row.warehouse_id" clearable placeholder="请选择仓库" size="small" style="width: 100%" entity="warehouses" :params="{ management_scope: form.management_scope, statuses: ['enabled', 'active'] }" :selected-rows="warehouses" @update:selected-rows="$emit('update:warehouses', $event)" title="选择仓库" />
            </template>
          </el-table-column>
          <el-table-column label="优先级" width="118" align="center">
            <template slot-scope="{row}">
              <div :class="['priority-select-wrap', 'priority-' + (row.priority || 'normal')]">
                <span class="priority-dot"></span>
                <el-select v-model="row.priority" size="small" style="width: 100%">
                  <el-option label="紧急" value="urgent" />
                  <el-option label="高" value="high" />
                  <el-option label="中" value="normal" />
                  <el-option label="低" value="low" />
                </el-select>
              </div>
            </template>
          </el-table-column>
          <el-table-column label="备注" min-width="140">
            <template slot-scope="{row}">
              <el-input v-model="row.remark" placeholder="选填行备注" size="small" />
            </template>
          </el-table-column>
          <el-table-column label="操作" width="76" align="center">
            <template slot-scope="{$index}">
              <el-button type="text" class="danger-link" icon="el-icon-delete" @click="removeRequestLine($index)">删除</el-button>
            </template>
          </el-table-column>
        </el-table>

<el-table v-else-if="type === 'plan'"
          ref="planTable"
          :data="form.items"
          size="small"
          border
          stripe
          row-key="_rowKey"
          class="items-table plan-items-table"
          @selection-change="handlePlanSelectionChange"
        >

          <el-table-column type="selection" width="48" align="center" />
          <el-table-column type="index" label="#" width="45" align="center" />
          <el-table-column label="物料信息" min-width="215">
            <template slot-scope="{row}">
              <div v-if="row.item_id" class="item-cell-box">
                <div class="item-cell-info">
                  <span class="code-badge">{{ itemCode(row.item_id) }}</span>
                  <strong class="item-name-bold" :title="itemNameOnly(row.item_id)">{{ itemNameOnly(row.item_id) }}</strong>
                </div>
                <el-button type="text" size="mini" class="theme-link-btn" icon="el-icon-refresh" @click.stop="openItemPicker(row)">更换</el-button>
              </div>
              <div v-else class="empty-item-cell">
                <el-button size="mini" plain type="success" icon="el-icon-search" @click.stop="openItemPicker(row)">选择物料</el-button>
              </div>
            </template>
          </el-table-column>
          <el-table-column label="规格型号" min-width="140">
            <template slot-scope="{row}">
              <el-input
                v-model="row.spec_model"
                size="small"
                placeholder="规格型号"
                :disabled="!row.item_id"
              />
            </template>
          </el-table-column>
          <el-table-column label="计划采购量" width="128">
            <template slot-scope="{row}">
              <el-input-number :key="`${row.item_id || 'empty'}:${row.purchase_unit_id || 'unit'}`" v-model="row.purchase_quantity" :min="purchaseStep(row)" :step="purchaseStep(row)" :disabled="!row.item_id" size="small" controls-position="right" style="width: 100%" @change="refreshPlanning(row)" />
            </template>
          </el-table-column>
          <el-table-column label="采购单位" width="178">
            <template slot-scope="{row}">
              <paged-record-select v-model="row.purchase_unit_id" size="small" placeholder="选择采购单位" :disabled="!row.item_id" style="width: 100%" @change="changePlanUnit(row)" :key="'purchase-unit-' + row.item_id" :params="{ item_id: row.item_id }" :request="params => purchaseConversions(row, params)" value-key="purchase_unit_id" :selected-rows.sync="row._conversionOptions" :local-rows="localConversionOptions(row)" :label="purchaseOptionLabel" :columns="[{ prop: 'purchase_unit.unit_name', label: '采购单位' }, { prop: 'factor', label: '换算比例' }, { prop: 'base_unit.unit_name', label: '基本单位' }]" title="选择采购单位" />
            </template>
          </el-table-column>
          <el-table-column label="折合库存" width="136">
            <template slot-scope="{row}">
              <div v-if="row.item_id" class="stock-conversion-cell">
                <span v-if="row._planningPending" class="planning-calc-hint"><i class="el-icon-loading" /> 计算中</span>
                <span v-else-if="row._planningError" class="planning-error-inline"><i class="el-icon-warning-outline" /> {{ row._planningError }}</span>
                <div v-else class="stock-qty-badge">
                  <strong class="stock-num">{{ plannedBaseQty(row) }}</strong>
                  <span class="stock-unit-label">{{ plannedBaseUnit(row) }}</span>
                  <el-tooltip v-if="isConvertedUnit(row)" :content="conversionFormulaTip(row)" placement="top">
                    <i class="el-icon-info stock-info-icon" />
                  </el-tooltip>
                </div>
              </div>
              <span v-else class="cell-empty-dash">-</span>
            </template>
          </el-table-column>
          <el-table-column label="期望交期" width="142">
            <template slot-scope="{row}">
              <el-date-picker v-model="row.expected_date" value-format="yyyy-MM-dd" placeholder="选择交期" size="small" style="width: 100%" />
            </template>
          </el-table-column>
          <el-table-column label="供应商分配及报价" min-width="290">
            <template slot-scope="{row, $index}">
              <div
                v-if="hasAllocatedSupplier(row)"
                class="plan-split-cell-card clickable"
                @click.stop="openSupplierSplitDialog(row, $index)"
              >
                <!-- 顶部配平状态与操作栏 -->
                <div class="split-card-header">
                  <div class="header-status-group">
                    <el-tag size="mini" :type="allocationTag(row)" effect="light" class="alloc-tag">
                      <i :class="isPlanBalanced(row) ? 'el-icon-check' : 'el-icon-warning-outline'" />
                      {{ allocationLabel(row) }}
                    </el-tag>
                    <span class="split-count-badge">{{ allocatedSuppliersCount(row) }} 家供应商</span>
                    <el-tag v-if="hasUnassignedSplit(row)" size="mini" type="danger" effect="plain" class="missing-supplier-tag">未定供应商</el-tag>
                  </div>
                  <span class="split-edit-btn" title="点击修改供应商分配">
                    <i class="el-icon-edit" /> 调整
                  </span>
                </div>

                <!-- 供应商拆分列表 -->
                <div class="split-card-list">
                  <div
                    v-for="(split, splitIndex) in row.splits"
                    :key="split.id || splitIndex"
                    class="split-card-row"
                  >
                    <div class="supplier-info" :title="split.supplier_id ? supplierName(split.supplier_id) : '待选供应商'">
                      <i class="el-icon-office-building supplier-ico" />
                      <span :class="['supplier-name-txt', !split.supplier_id ? 'text-warning-bold text-danger' : '']">
                        {{ split.supplier_id ? supplierName(split.supplier_id) : '【未选供应商】' }}
                      </span>
                    </div>
                    <div class="split-qty-price-pill">
                      <span class="pill-qty">{{ split.purchase_quantity }} {{ planningUnitName(split) }}</span>
                      <span class="pill-dot">·</span>
                      <span class="pill-price">¥{{ purchasePrice(split.purchase_unit_price) }} · 成交 ¥{{ money(splitAmount(split)) }}</span>
                    </div>
                  </div>
                </div>
              </div>

              <div v-else class="plan-split-empty-card clickable" @click.stop="openSupplierSplitDialog(row, $index)">
                <div class="empty-main-info">
                  <el-tag size="mini" type="danger" effect="plain" class="empty-unallocated-tag">
                    <i class="el-icon-warning" /> 未分配供应商
                  </el-tag>
                  <span class="empty-subtext">尚未选定供货商与价格</span>
                </div>
                <span class="empty-action-pill"><i class="el-icon-circle-plus-outline" /> 分配供应商</span>
              </div>
            </template>
          </el-table-column>
          <el-table-column label="预计金额" width="118" align="right">
            <template slot-scope="{row}">
              <strong class="text-money">¥{{ money(lineTotalAmount(row)) }}</strong>
            </template>
          </el-table-column>
          <el-table-column label="操作" width="140" align="center">
            <template slot-scope="{row, $index}">
              <el-button
                type="text"
                :class="hasAllocatedSupplier(row) ? 'action-link-theme' : 'action-link-theme highlight-alloc-action'"
                :icon="hasAllocatedSupplier(row) ? 'el-icon-setting' : 'el-icon-circle-plus-outline'"
                @click.stop="openSupplierSplitDialog(row, $index)"
              >
                {{ hasAllocatedSupplier(row) ? '调整供应商' : '分配供应商' }}
              </el-button>
              <el-button type="text" class="danger-link" icon="el-icon-delete" @click="removePlanItem($index)">删除</el-button>
            </template>
          </el-table-column>
        </el-table>

<el-table v-else class="items-table purchase-lines-table" :data="form.items" size="small" border stripe highlight-current-row @row-click="selectLine">
          <el-table-column type="index" label="#" width="45" align="center" />
          <el-table-column label="物料信息" min-width="230">
            <template slot-scope="{row}">
              <div v-if="row.item_id" class="item-cell-box">
                <div class="item-cell-info">
                  <span class="code-badge">{{ itemCode(row.item_id) }}</span>
                  <strong class="item-name-bold" :title="itemNameOnly(row.item_id)">{{ itemNameOnly(row.item_id) }}</strong>
                </div>
                <el-button v-if="!(type==='order' && Boolean(form.plan_id))" type="text" size="mini" class="theme-link-btn" icon="el-icon-refresh" @click.stop="openItemPicker(row)">更换</el-button>
              </div>
              <div v-else class="empty-item-cell">
                <el-button size="mini" plain type="success" icon="el-icon-search" :disabled="type==='order' && Boolean(form.plan_id)" @click.stop="openItemPicker(row)">选择物料</el-button>
              </div>
            </template>
          </el-table-column>
          <el-table-column label="规格型号" min-width="135" show-overflow-tooltip>
            <template slot-scope="{row}">
              <span class="item-spec-sub">{{ row.spec_model || itemSpec(row.item_id) || '-' }}</span>
            </template>
          </el-table-column>
          <el-table-column label="采购包装数量" width="128"><template slot-scope="{row}"><el-input v-model.number="row.qty" size="small" type="number" min="0.0001" :step="purchaseStep(row)" :disabled="type==='order' && Boolean(form.plan_id)" @input="handleOrderQuantityChange(row)" /></template></el-table-column>
          <el-table-column width="200">
            <template slot="header"><span>采购单位 <el-tooltip content="来自当前物料已生效的采购换算；库存基本单位按 1:1 补充" placement="top"><i class="el-icon-question unit-source-help" /></el-tooltip></span></template>
            <template slot-scope="{row}"><paged-record-select v-if="type==='order'" v-model="row.purchase_unit_id" size="small" :disabled="Boolean(form.plan_id)" placeholder="请选择采购单位" no-data-text="当前物料未维护有效采购换算" @change="changePurchaseUnit(row)" :key="'purchase-unit-' + row.item_id" :params="{ item_id: row.item_id }" :request="params => purchaseConversions(row, params)" value-key="purchase_unit_id" :selected-rows.sync="row._conversionOptions" :local-rows="localConversionOptions(row)" :label="purchaseOptionLabel" :columns="[{ prop: 'purchase_unit.unit_name', label: '采购单位' }, { prop: 'factor', label: '换算比例' }, { prop: 'base_unit.unit_name', label: '基本单位' }]" title="选择采购单位" /></template>
          </el-table-column>
          <el-table-column label="换算因子" width="86" align="right"><template slot-scope="{row}">{{ conversionFactor(row) }}</template></el-table-column>
          <el-table-column label="计划基本数量" width="136">
            <template slot-scope="{row}">
              <div v-if="row.item_id" class="stock-qty-badge">
                <strong class="stock-num">{{ standardBaseQty(row) }}</strong>
                <span class="stock-unit-label">{{ baseUnitName(row) }}</span>
              </div>
              <span v-else class="cell-empty-dash">-</span>
            </template>
          </el-table-column>
          <el-table-column :label="form.tax_mode === 'tax_excluded' ? '包装单价（未税）' : '包装单价（含税）'" width="168"><template slot-scope="{row}"><erp-money-input unit-price type="number" step="0.00000001" min="0" class="line-number-input" v-model="row.unit_price" size="small" @change="handleOrderPriceChange(row)" /><div v-if="row._priceHint" class="price-hint">{{ row._priceHint }}</div></template></el-table-column>
          <el-table-column v-if="type==='order'" :label="form.tax_mode === 'tax_excluded' ? '成交总额（未税）' : '成交总额（含税）'" width="168"><template slot-scope="{row}"><erp-money-input type="number" min="0" step="0.01" class="line-number-input" v-model="row.amount" size="small" @change="handleOrderAmountChange(row)" /></template></el-table-column>
          <el-table-column v-if="type==='order'" label="基本单位单价" width="120" align="right"><template slot-scope="{row}">{{ baseUnitPrice(row) }}</template></el-table-column>
          <el-table-column v-if="type==='order'" label="税率（%）" width="126"><template slot-scope="{row}"><el-input-number class="line-number-input" v-model="row.tax_rate" size="small" :min="0" :max="100" controls-position="right" /></template></el-table-column>
          <el-table-column label="预计到货" width="156"><template slot-scope="{row}"><el-date-picker v-model="row.expected_arrival_date" size="small" value-format="yyyy-MM-dd" placeholder="选择日期" /></template></el-table-column>
          <el-table-column label="备注" width="147"><template slot-scope="{row}"><el-input v-model="row.remark" size="small" placeholder="选填备注" /></template></el-table-column>
          <el-table-column label="操作" width="116" align="center">
            <template slot-scope="{$index}">
              <el-button v-if="type==='order'" type="text" size="mini" class="theme-link-btn" :disabled="Boolean(form.plan_id)" @click.stop="duplicateOrderLine($index)">复制</el-button>
              <el-button type="text" size="mini" class="danger-link" icon="el-icon-delete" :disabled="type==='order' && Boolean(form.plan_id)" @click.stop="removeOrderLine($index)">删除</el-button>
            </template>
          </el-table-column>
        </el-table>
</template>

<script>
import PagedRecordSelect from '@/components/common/PagedRecordSelect.vue'
import PurchaseConversionFacts from './PurchaseConversionFacts.vue'
import purchaseDocumentLineMethods from './purchaseDocumentLineMethods'

export default {
  name: 'PurchaseDocumentLines',
  components: { PagedRecordSelect, PurchaseConversionFacts },
  props: {
    type: { type: String, required: true },
    form: { type: Object, required: true },
    items: { type: Array, required: true },
    suppliers: { type: Array, required: true },
    warehouses: { type: Array, required: true },
    documentRevision: { type: Number, required: true }
  },
  methods: {
    ...purchaseDocumentLineMethods,
    toggleRowExpansion(row, expanded) { this.$refs.planTable?.toggleRowExpansion(row, expanded) },
    setExpanded(expanded) {
      this.form.items.forEach(row => this.$refs.planTable?.toggleRowExpansion(row, expanded))
    },
    handleRequestSelectionChange(...args) { this.$emit('request-selection-change', ...args) },
    handlePlanSelectionChange(...args) { this.$emit('plan-selection-change', ...args) },
    removeRequestLine(...args) { this.$emit('remove-request-line', ...args) },
    duplicateOrderLine(...args) { this.$emit('duplicate-order-line', ...args) },
    removeOrderLine(...args) { this.$emit('remove-order-line', ...args) },
    removePlanItem(...args) { this.$emit('remove-plan-item', ...args) },
    openItemPicker(...args) { this.$emit('pick-item', ...args) },
    selectLine(...args) { this.$emit('select-line', ...args) },
    openSupplierSplitDialog(...args) { this.$emit('supplier-split', ...args) }
  }
}
</script>

<style scoped src="./purchase-document-base.css"></style>
<style scoped src="./purchase-document-detail.css"></style>
