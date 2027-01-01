<template>
  <div v-if="hasCutting" class="cutting-panel">
    <el-button type="text" size="small" icon="el-icon-scissors" @click="open">开料</el-button>
    <el-dialog title="开料" :visible.sync="visible" append-to-body top="5vh" width="min(1080px, calc(100vw - 32px))" custom-class="mfg-cutting-dialog mfg-cutting-plan-dialog" :close-on-click-modal="false" :close-on-press-escape="!busy" :show-close="!busy" @close="close">
      <div v-loading="loading">
        <div class="cutting-summary">
          <div><strong>{{ workOrder.item_name || workOrder.product_name }}</strong><p>{{ workOrder.work_order_no }}</p></div>
          <el-tag size="small">{{ workOrder.status_label }}</el-tag>
        </div>
        <el-alert v-if="error" :title="error" type="error" show-icon :closable="false" />
        <template v-if="context">
          <div class="cutting-form">
            <label>加工工序<el-select v-model="operationId" size="small" :disabled="locked" @change="changeOperation"><el-option v-for="op in cuttingOperations" :key="op.id" :value="op.id" :label="op.operation_name" /></el-select></label>
            <label>本次加工编号<el-button size="small" :disabled="locked || !remainingUnits" @click="unitPicker={visible:true,mode:'issue'}">选择具体编号（已选 {{ unitQty }} 套）</el-button></label>
          </div>
          <div><el-tag v-for="unit in selectedUnits" :key="unit.id" size="small" style="margin:0 6px 6px 0">{{ unit.serial_no || ('第' + unit.unit_no + '个') }}</el-tag></div>
          <h4>下料要求</h4>
          <el-alert v-if="requirementWarnings.length" class="cutting-notice" :title="requirementWarnings.join(' ')" type="warning" show-icon :closable="false" />
          <el-table :data="displayRequirements" border size="small">
            <el-table-column prop="item_name" label="原材料" min-width="130" />
            <el-table-column prop="part_name" label="板件 / 管件" min-width="130" />
            <el-table-column label="尺寸 / 单套用量" min-width="190"><template slot-scope="{ row }">{{ requirementText(row) }}</template></el-table-column>
            <el-table-column label="本次加工量" min-width="110"><template slot-scope="{ row }">{{ requiredAmount(row) }}</template></el-table-column>
          </el-table>
          <template v-if="canExecute && context.can_issue && remainingUnits > 0">
            <div class="cutting-section-head"><h4>实际投入来源</h4><el-button size="small" type="success" plain :disabled="locked || !unitQty" @click="openSources">选择实际原料</el-button></div>
            <el-table :data="selectedSources" border size="small">
              <el-table-column label="实物 / 批次" min-width="180"><template slot-scope="{ row }">{{ row.physical_no || row.batch_no }}</template></el-table-column>
              <el-table-column prop="item_name" label="原材料" min-width="130" />
              <el-table-column label="尺寸 / 面积 / 长度" min-width="170"><template slot-scope="{ row }"><span :class="{ 'cutting-measure': row.mode === 'length' }">{{ sourceSize(row) }}</span></template></el-table-column>
              <el-table-column label="来源" min-width="140"><template slot-scope="{ row }">{{ row.warehouse_name }} / {{ row.location_name }}</template></el-table-column>
              <el-table-column label="投入" width="120">
                <template slot-scope="{ row }">
                  {{ row.qty }} {{ sourceUnit(row) }}
                  <div v-if="showMeasure(row)" class="cutting-measure">= {{ qty(Number(row.qty) * Number(row.measure_qty)) }} {{ measureUnit(row.measure_unit) }}</div>
                </template>
              </el-table-column>
            </el-table>
            <div class="cutting-actions"><el-button size="small" :disabled="locked || !selectedSources.length" :loading="previewLoading" @click="calculate(false)">计算建议方案</el-button></div>
            <el-alert v-if="planWarnings.length" class="cutting-notice" :title="planWarnings.join(' ')" type="warning" show-icon :closable="false" />
            <template v-if="preview">
              <h4>逐来源加工方案</h4>
              <div v-for="summary in preview.summaries" :key="summary.source_key" class="cutting-source-plan">
                <div class="cutting-section-head"><strong>{{ sourceName(summary.source_key) }}</strong><span>投入 {{ qty(summary.input_measure) }} {{ measureUnit(summary.measure_unit) }} · 建议余料 {{ qty(summary.suggested_remnant) }} {{ measureUnit(summary.measure_unit) }}</span></div>
                <el-table :data="sourceAssignments(summary.source_key)" border size="mini">
                  <el-table-column label="板件 / 管件" min-width="160"><template slot-scope="{ row }">{{ partName(row.part_key) }}</template></el-table-column>
                  <el-table-column label="本来源加工量" width="190"><template slot-scope="{ row }"><el-input v-model="row.qty" size="small" inputmode="decimal" :disabled="locked" @input="planChecked = false"><template slot="append">{{ partUnit(row.part_key) }}</template></el-input></template></el-table-column>
                </el-table>
              </div>
              <div class="cutting-actions"><el-button size="small" :disabled="locked" :loading="previewLoading" @click="calculate(true)">校验加工方案</el-button><el-checkbox v-model="planConfirmed" :disabled="locked">已核对实际来源与各板件加工量</el-checkbox></div>
            </template>
          </template>
          <div class="cutting-section-head"><h4>实际用料批次</h4><el-button size="mini" icon="el-icon-refresh" :disabled="busy" @click="load">刷新</el-button></div>
          <el-table :data="batches.data || []" border size="small">
            <el-table-column label="批次" min-width="170">
              <template slot-scope="{ row }">
                {{ row.batch_no }}
                <div v-if="row.warnings && row.warnings.length" class="cutting-notice">{{ row.warnings.join(' ') }}</div>
              </template>
            </el-table-column>
            <el-table-column prop="unit_qty" label="安排套数" width="95" />
            <el-table-column prop="completed_unit_qty" label="实际套数" width="95" />
            <el-table-column label="状态" width="100"><template slot-scope="{ row }"><el-tag size="mini" :type="row.status === 'settled' ? 'success' : 'warning'">{{ row.status === 'settled' ? '已结算' : '待登记结算' }}</el-tag></template></el-table-column>
            <el-table-column label="操作" width="125"><template slot-scope="{ row }"><el-button type="text" :disabled="busy" @click="openBatch(row)">{{ canExecute && (row.status === 'issued' || row.can_resubmit) ? '登记产出与余料' : '查看用料结果' }}</el-button></template></el-table-column>
          </el-table>
          <div class="cutting-pager"><el-pagination background small :current-page="page" :page-size="10" :total="Number(batches.total || 0)" layout="total, prev, pager, next" @current-change="changePage" /></div>
        </template>
      </div>
      <span slot="footer">
        <el-button size="small" :disabled="busy" @click="visible = false">关闭</el-button>
        <el-button v-if="canExecute && (pendingIssue || context && context.can_issue && preview)" size="small" type="success" :loading="busy" :disabled="!pendingIssue && (!planConfirmed || !planChecked)" @click="issue">{{ pendingIssue ? '重试原领料操作' : '确认方案并领入加工' }}</el-button>
      </span>
    </el-dialog>

    <el-dialog title="选择实际原料" :visible.sync="sourceOpen" append-to-body top="5vh" width="min(1080px, calc(100vw - 32px))" custom-class="mfg-cutting-dialog mfg-cutting-source-dialog" :close-on-click-modal="false">
      <div class="cutting-picker">
        <aside><el-tree :data="categoryTree" node-key="id" :props="{ label: 'category_name', children: 'children' }" default-expand-all @node-click="selectCategory" /></aside>
        <section>
          <div class="cutting-search">
            <paged-record-select :key="`${workOrder.id}:${operationId}`" v-model="sourceQuery.item_id" value-key="item_id" :clearable="false" :request="requestSourceRequirementItems" :selected-rows="sourceItems" :columns="sourceItemColumns" :label="sourceRequirementItemLabel" title="选择本工序待开料原料" placeholder="选择原材料" @change="searchSources" />
            <el-input v-model.trim="sourceQuery.keyword" size="small" clearable placeholder="实物编号 / 批次 / 编码 / 名称 / 规格" @keyup.enter.native="searchSources" @clear="searchSources" />
            <el-button type="success" size="small" icon="el-icon-search" @click="searchSources">查询</el-button>
          </div>
          <el-alert v-if="sourceError" :title="sourceError" type="error" :closable="false" />
          <el-table v-loading="sourceLoading" :data="sourceRows" border size="small">
            <el-table-column label="选择" width="55"><template slot-scope="{ row }"><el-checkbox :value="Boolean(sourceSelected[row.source_key])" @change="toggleSource(row, $event)" /></template></el-table-column>
            <el-table-column label="物料 / 规格" min-width="130"><template slot-scope="{ row }">{{ row.item_code }} / {{ row.item_name }}<div>{{ row.specification }}</div></template></el-table-column>
            <el-table-column label="实物 / 来源" min-width="145"><template slot-scope="{ row }">{{ row.physical_no || row.batch_no }}<div>{{ row.warehouse_name }} / {{ row.location_name }}</div></template></el-table-column>
            <el-table-column label="尺寸 / 面积 / 长度" min-width="135">
              <template slot-scope="{ row }">
                <span :class="{ 'cutting-measure': row.mode === 'length' }">{{ sourceSize(row) }}</span>
                <div v-if="row.warnings && row.warnings.length" class="cutting-notice">{{ row.warnings.join(' ') }}</div>
              </template>
            </el-table-column>
            <el-table-column label="可用" width="120">
              <template slot-scope="{ row }">
                {{ qty(row.physical_material_id ? Number(row.available_qty) * Number(row.inventory_qty || 1) : (row.inventory_available_qty ?? row.available_qty)) }} {{ row.inventory_unit_name || row.inventory_unit_code || sourceUnit(row) }}
                <div v-if="['m', 'm2'].includes(row.inventory_unit_kind) && ['sheet', 'root'].includes(row.unit_kind)">可领 {{ qty(row.available_qty) }} {{ sourceUnit(row) }}</div>
                <div v-if="showMeasure(row)" class="cutting-measure">共 {{ qty(Number(row.available_qty) * Number(row.measure_qty)) }} {{ measureUnit(row.measure_unit) }}</div>
              </template>
            </el-table-column>
            <el-table-column label="本次投入" width="170"><template slot-scope="{ row }"><div v-if="sourceSelected[row.source_key]" class="cutting-source-quantity"><el-input-number v-model="sourceSelected[row.source_key].qty" size="mini" :min="['m', 'm2'].includes(row.unit_kind) ? 0.0001 : 1" :max="row.physical_material_id ? 1 : Number(row.available_qty)" :step="['m', 'm2'].includes(row.unit_kind) ? 0.01 : 1" :precision="['m', 'm2'].includes(row.unit_kind) ? 4 : 0" :step-strictly="!['m', 'm2'].includes(row.unit_kind)" :controls="false" /><span>{{ sourceUnit(row) }}</span></div></template></el-table-column>
          </el-table>
          <div class="cutting-pager"><el-pagination background :current-page="sourceQuery.page" :page-size="10" :total="sourceTotal" layout="total, prev, pager, next" @current-change="sourcePage" /></div>
        </section>
      </div>
      <div class="cutting-selected"><span>已选 {{ Object.keys(sourceSelected).length }} 项来源</span><el-tag v-for="row in Object.values(sourceSelected)" :key="row.source_key" closable @close="$delete(sourceSelected, row.source_key)">{{ row.physical_no || row.batch_no }} · {{ row.qty }} {{ sourceUnit(row) }}</el-tag></div>
      <span slot="footer"><el-button size="small" @click="sourceOpen = false">取消</el-button><el-button size="small" type="success" :disabled="sourceLoading || !Object.keys(sourceSelected).length" @click="confirmSources">确认选择</el-button></span>
    </el-dialog>

    <el-dialog :title="batchEditable ? '登记产出与余料' : '用料结果'" :visible.sync="batchOpen" append-to-body top="5vh" width="min(960px, calc(100vw - 32px))" custom-class="mfg-cutting-dialog mfg-cutting-result-dialog" :close-on-click-modal="false" :show-close="!busy" :close-on-press-escape="!busy">
      <div class="cutting-summary"><strong>{{ batch.batch_no }}</strong><el-tag size="small">{{ batch.status === 'settled' ? '已结算' : batch.status === 'awaiting_confirm' ? '待登记结算' : '待登记结果' }}</el-tag></div>
      <el-alert v-if="batch.waiting_reason" :title="batch.waiting_reason" type="warning" :closable="false" />
      <el-alert v-if="batch.warnings && batch.warnings.length" class="cutting-notice" :title="batch.warnings.join(' ')" type="warning" show-icon :closable="false" />
      <el-button v-if="batch.remnant_receipt && batch.remnant_receipt.id" size="small" type="text" @click="$router.push({ path: '/inventory/inbound-confirmations', query: { kind: 'cutting_remnant', id: batch.remnant_receipt.id } })">查看历史余料申请</el-button>
      <el-alert v-if="batchError" :title="batchError" type="error" show-icon :closable="false" />
      <template v-if="(batch.unit_ids || []).length">
        <p>本批原加工编号：{{ (batch.units || []).map(unitLabel).join('、') }}</p>
        <div class="cutting-form"><label>本次实际完成编号<el-button size="small" :disabled="batchLocked || batch.status !== 'issued'" @click="unitPicker={visible:true,mode:'completed'}">选择已完成编号（{{ actualUnits }} 套）</el-button></label></div>
        <div><el-tag v-for="unit in completedUnits" :key="unit.id" size="small" style="margin:0 6px 6px 0">{{ unitLabel(unit) }}</el-tag></div>
      </template>
      <template v-else><p>旧批次未区分设备编号，保留原套数记录。</p><div class="cutting-form"><label>实际加工套数<el-input-number v-model="actualUnits" size="small" :min="0" :max="Number(batch.unit_qty || 1)" :step="1" step-strictly :disabled="batchLocked || batch.status !== 'issued'" @change="batchConfirmed = false" /></label></div></template>
      <div v-if="batchEditable && batch.status === 'issued'" class="cutting-actions">
        <el-button size="small" :disabled="batchLocked" @click="zeroOutput(false)">零合格产出</el-button>
        <el-button size="small" :disabled="batchLocked" @click="zeroOutput(true)">误领未切，全额退回</el-button>
      </div>
      <h4>本批加工结果</h4>
      <el-table :data="actualAssignments" border size="small">
        <el-table-column label="实际来源" min-width="170"><template slot-scope="{ row }">{{ batchSourceName(row.source_key) }}</template></el-table-column>
        <el-table-column label="板件 / 管件" min-width="160"><template slot-scope="{ row }">{{ partName(row.part_key) }}</template></el-table-column>
        <el-table-column label="实际产出量" width="170"><template slot-scope="{ row }"><el-input v-model="row.qty" size="small" inputmode="decimal" :disabled="batchLocked || batch.status !== 'issued'" @input="suggestActualRemnants"><template slot="append">{{ partUnit(row.part_key) }}</template></el-input></template></el-table-column>
      </el-table>
      <h4>余料人工确认</h4>
      <div v-for="row in remnants" :key="row.source_key" class="cutting-remnant">
        <strong>{{ batchSourceName(row.source_key) }}</strong>
        <div class="cutting-form">
          <label>确认余料（{{ measureUnit(row.measure_unit) }}）<el-input v-model="row.measure_qty" size="small" inputmode="decimal" :disabled="batchLocked" @input="batchConfirmed = false" /></label>
          <label v-if="Number(row.measure_qty) > 0">回库仓库<el-button size="small" class="cutting-locator" :disabled="batchLocked" @click="openLocator(row, 'warehouses')">{{ row.warehouse_name || '选择仓库' }}<i class="el-icon-search" /></el-button></label>
          <label v-if="Number(row.measure_qty) > 0">回库库位<el-button size="small" class="cutting-locator" :disabled="batchLocked || !row.warehouse_id" @click="openLocator(row, 'locations')">{{ row.location_name || '选择库位' }}<i class="el-icon-search" /></el-button></label>
        </div>
      </div>
      <el-input v-if="batchEditable" v-model.trim="batchRemark" type="textarea" :rows="2" maxlength="500" :disabled="batchLocked" :placeholder="actualUnits === 0 ? '零合格产出有净耗时，请填写切废或损耗原因；全退请核对原料与回库位置' : '现场说明（选填）'" />
      <div v-if="batchEditable" class="cutting-actions"><el-checkbox v-model="batchConfirmed" :disabled="batchLocked">已核对实际产出和余料；板材余料按面积确认</el-checkbox></div>
      <span slot="footer"><el-button size="small" :disabled="busy" @click="batchOpen = false">关闭</el-button><el-button v-if="batchEditable" type="success" size="small" :loading="busy" :disabled="!pendingSettle && !batchConfirmed" @click="settle">{{ pendingSettle ? '核对上次登记结果' : '确认登记结算' }}</el-button></span>
    </el-dialog>
    <system-record-picker :visible.sync="locator.visible" :type="locator.type" :multiple="false" :value="locatorValue" :warehouse-id="locator.row ? Number(locator.row.warehouse_id || 0) : 0" :location-purposes="['general']" :management-scope="workOrder.management_scope || 'factory'" @confirm="selectLocator" />
    <system-record-picker :visible.sync="unitPicker.visible" :request="loadUnitOptions" :params="{ mode: unitPicker.mode, operation_id: unitPicker.mode === 'completed' ? batch.work_order_operation_id : operationId, batch_id: unitPicker.mode === 'completed' ? batch.id : undefined }" :value="unitPicker.mode === 'completed' ? completedUnits : selectedUnits" :columns="unitColumns" :config="{title: unitPicker.mode === 'completed' ? '选择本批实际做完的编号' : '选择本次开料的设备 / 子件', placeholder: '搜索设备编号 / 子件编号'}" :label="unitLabel" :selectable="unitSelectable" :multiple="true" @confirm="applyUnits" />
  </div>
</template>

<script>
import { getWorkOrderCutting, listWorkOrderCuttingSources, previewWorkOrderCutting, issueWorkOrderCutting, settleWorkOrderCutting } from '@/api/erp/production'
import { executeProductionDecision, pendingProductionDecision } from '@/api/erp/production-decisions'
import { pendingWarehouseCommand } from '@/api/erp/warehouse'
import SystemRecordPicker from '@/components/system/SystemRecordPicker.vue'
import PagedRecordSelect from '@/components/common/PagedRecordSelect.vue'
import { errorText } from './mfg-helpers'
import { sheetDimensions } from '@/utils/cutting-quantity.mjs'

const uuid = () => window.crypto && window.crypto.randomUUID ? window.crypto.randomUUID() : 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, c => {
  const r = Math.random() * 16 | 0
  return (c === 'x' ? r : (r & 3 | 8)).toString(16)
})
const clone = value => JSON.parse(JSON.stringify(value))

export default {
  name: 'WorkOrderCuttingPanel',
  components: { SystemRecordPicker, PagedRecordSelect },
  props: { workOrder: { type: Object, required: true } },
  data: () => ({
    visible: false, loading: false, busy: false, error: '', context: null, operationId: null, unitQty: 0, page: 1,
    selectedUnits: [], completedUnits: [], unitPicker: { visible: false, mode: 'issue' },
    unitColumns: [{ prop: 'serial_no', label: '设备 / 子件编号', width: 160 }, { prop: 'unit_no', label: '序号', width: 70 }, { prop: 'status_label', label: '当前进度', width: 110 }, { prop: 'disabled_reason', label: '不可选择原因', width: 160 }],
    selectedSources: [], sourceSelected: {}, preview: null, previewLoading: false, planChecked: false, planConfirmed: false, pendingIssue: false,
    sourceOpen: false, sourceLoading: false, sourceError: '', sourceRows: [], sourceTotal: 0, categories: [],
    sourceQuery: { item_id: null, keyword: '', category_id: null, page: 1 }, sourceRequest: 0,
    sourceItemColumns: [{ prop: 'item_code', label: '物料编码' }, { prop: 'item_name', label: '物料名称' }, { prop: 'specification', label: '规格型号' }],
    batchOpen: false, batch: {}, batchError: '', actualUnits: 1, actualAssignments: [], remnants: [], batchConfirmed: false, batchRemark: '', pendingSettle: false,
    locator: { visible: false, type: 'warehouses', row: null }
  }),
  computed: {
    // 随单开料沿冻结需求展示；集中开料的实际来源由下料人在小程序登记。
    hasCutting() { return (this.workOrder.kitting || []).some(op => (op.materials || []).some(row => ['sheet', 'length'].includes(row.cutting_mode))) },
    canExecute() { return this.$can('production.work_order.edit') || this.$can('production.task.execute') },
    locked() { return this.busy || this.previewLoading || this.pendingIssue || !this.canExecute },
    batchEditable() { return this.canExecute && (this.batch.status === 'issued' || Boolean(this.batch.can_resubmit)) },
    batchLocked() { return this.busy || this.pendingSettle || !this.batchEditable },
    batches() { return this.context && this.context.batches || {} },
    cuttingOperations() { return (this.context && this.context.operations || []).filter(op => this.context.requirements.some(row => Number(row.operation_id) === Number(op.id))) },
    operationRequirements() { return (this.context && this.context.requirements || []).filter(row => Number(row.operation_id) === Number(this.operationId)) },
    // 预览会按选中台号扣除已配送部分，不能再用整单需求补回已满足的行。
    displayRequirements() { return this.preview && this.preview.requirements || this.operationRequirements },
    requirementWarnings() {
      return [...new Set(this.displayRequirements.flatMap(row => row.warnings || []))]
    },
    planWarnings() {
      // 超出理论尺寸只做提示。实际库存、编号和分配量仍以服务端校验结果为准。
      const warnings = this.planChecked && this.preview ? this.preview.warnings || [] : this.selectedSources.flatMap(row => row.warnings || [])
      return [...new Set(warnings)].filter(message => !this.requirementWarnings.includes(message))
    },
    remainingUnits() { return Number(this.context && this.context.remaining_unit_qty_by_operation && this.context.remaining_unit_qty_by_operation[this.operationId] || 0) },
    sourceItems() { return Object.values(Object.fromEntries(this.operationRequirements.map(row => [row.item_id, row]))) },
    categoryTree() {
      const rows = this.categories.map(row => ({ ...row, children: [] }))
      const byId = Object.fromEntries(rows.map(row => [row.id, row]))
      const roots = []
      rows.forEach(row => { const parent = byId[row.parent_id]; if (parent && parent !== row) parent.children.push(row); else roots.push(row) })
      return [{ id: 0, category_name: '全部分类', children: roots }]
    },
    locatorValue() {
      const row = this.locator.row
      if (!row) return []
      return this.locator.type === 'warehouses' ? (row.warehouse_id ? [{ id: row.warehouse_id, warehouse_name: row.warehouse_name }] : []) : (row.location_id ? [{ id: row.location_id, location_name: row.location_name }] : [])
    }
  },
  watch: { 'workOrder.id'() { this.visible = false; this.close() } },
  methods: {
    qty(value) { return Number(value || 0).toLocaleString('zh-CN', { maximumFractionDigits: 12 }) },
    remnantValue(value, source) {
      // 原建议直接回传。只有人工更改产出才按后端冻结的库存/实物共同步长重算。
      if (typeof value === 'string') return value
      if (source.remnant_step) {
        if (!Number.isFinite(value)) return ''
        if (value >= Number(source.input_measure)) return String(source.input_measure)
        const amount = BigInt(value.toFixed(12).replace('.', ''))
        const [units, fraction = ''] = String(source.remnant_step).split('.')
        const step = BigInt(units + fraction.padEnd(12, '0'))
        const digits = String(amount - amount % step).padStart(13, '0')
        return (digits.slice(0, -12) + '.' + digits.slice(-12)).replace(/\.?0+$/, '')
      }
      const metric = Number(source.unit_metric_factor || source.cutting_metric_factor || 1)
      const places = metric !== 1 ? (source.mode === 'length' ? 5 : 8)
        : source.mode === 'length' && !['m', 'm2'].includes(source.inventory_unit_kind || source.unit_kind) ? 5 : 4
      const rounded = Number(value || 0).toFixed(places)
      return Number(rounded) >= Number(source.input_measure) ? String(source.input_measure) : rounded
    },
    measureUnit(value) { return value === 'm2' ? 'm²' : value },
    sourceUnit(row) { return row.unit_name || row.unit_code || (['sheet', 'root'].includes(row.unit_kind) ? '件' : this.measureUnit(row.unit_kind)) },
    showMeasure(row) { return ['sheet', 'root'].includes(row.unit_kind) || (row.measure_unit && Number(row.measure_qty) !== 1) },
    partUnit(key) {
      const part = (this.context && this.context.requirements || []).find(row => row.part_key === key)
      if (part && part.quantity_basis === 'quantity') return part.unit_name || this.sourceUnit(part) || '库存单位'
      return part && part.quantity_basis === 'total_length' ? 'm' : '件'
    },
    async open() { this.visible = true; this.page = 1; const pending = pendingProductionDecision('cutting_issue_' + this.workOrder.id); this.pendingIssue = Boolean(pending); if (pending) { this.operationId = pending.operation_id || this.operationId; this.selectedUnits = (this.workOrder.units || []).filter(unit => (pending.unit_ids || []).includes(unit.id)); this.unitQty = this.selectedUnits.length } await this.load() },
    close() { this.sourceRequest++; this.sourceOpen = false; this.batchOpen = false; this.locator.visible = false; this.unitPicker.visible = false; this.selectedUnits = []; this.unitQty = 0; this.resetPlan() },
    async load() {
      const id = this.workOrder.id
      this.loading = true; this.error = ''
      try {
        const { data } = await getWorkOrderCutting(id, { page: this.page, per_page: 10 })
        if (!this.visible || id !== this.workOrder.id) return
        this.context = data.data
        if (!this.cuttingOperations.some(row => row.id === this.operationId)) this.operationId = this.cuttingOperations[0] && this.cuttingOperations[0].id
      } catch (e) { if (this.visible && id === this.workOrder.id) this.error = errorText(e, '开料资料加载失败') }
      finally { this.loading = false }
    },
    changePage(page) { this.page = page; this.load() },
    changeOperation() { this.selectedUnits = []; this.unitQty = 0; this.resetPlan() },
    unitLabel(unit) { return unit.serial_no || `第${unit.unit_no}个` },
    unitSelectable(unit) { return unit.selectable !== false },
    loadUnitOptions(params) { return getWorkOrderCutting(this.workOrder.id, { ...params, scope: 'units' }) },
    applyUnits(rows) {
      if (this.unitPicker.mode === 'completed') { this.completedUnits = rows; this.actualUnits = rows.length; this.batchConfirmed = false }
      else { this.selectedUnits = rows; this.unitQty = rows.length; this.resetPlan() }
    },
    resetPlan() { this.preview = null; this.selectedSources = []; this.planChecked = false; this.planConfirmed = false },
    requirementText(row) {
      if (row.quantity_basis === 'quantity') return this.qty(row.per_unit_measure) + ' ' + this.partUnit(row.part_key) + ' / 套'
      return row.mode === 'sheet' ? [row.length_mm, row.width_mm, row.thickness_mm].filter(value => value !== null && value !== undefined).join(' × ') + ' mm' : this.qty(row.per_unit_measure) + ' m / 套'
    },
    requiredAmount(row) {
      const demand = row.demand_by_unit && Object.values(row.demand_by_unit)
      const units = demand ? demand.length : this.unitQty
      if (row.quantity_basis === 'quantity') {
        const amount = demand ? demand.reduce((sum, value) => sum + Number(value), 0) : Number(row.per_unit_measure) * units
        return this.qty(amount) + ' ' + this.partUnit(row.part_key)
      }
      return row.mode === 'sheet' ? this.qty(Number(row.per_unit_piece_qty) * units) + ' 件' : this.qty(Number(row.per_unit_measure) * units) + ' m'
    },
    sourceSize(row) {
      let d = row.dimensions || {}
      // 余料只有面积时不能借用标准板长宽。仅整板可用档案补充缺失的原板信息。
      if (row.mode === 'sheet' && row.material_form !== 'REMNANT' && !row.physical_material_id && row.unit_kind === 'sheet' && !d.length_mm && !d.area_m2) {
        d = sheetDimensions({ ...row, spec: row.specification })
      }
      if (String(row.shape).toUpperCase() === 'AREA_ONLY') return '面积 ' + this.qty(d.area_m2 || row.measure_qty) + ' m²' + (d.thickness_mm ? ' · 厚 ' + d.thickness_mm + ' mm' : '')
      if (row.mode === 'length' && row.unit_kind === 'root') return (row.material_form === 'REMNANT' ? '余料 · ' : '') + '每' + this.sourceUnit(row) + ' ' + this.meters(row.measure_qty)
      if (!Number(d.length_mm)) return '按库存数量折算'
      if (row.mode === 'length') return '剩余 ' + this.meters(Number(d.length_mm) / 1000)
      return [d.length_mm, d.width_mm, d.thickness_mm].filter(value => value !== null && value !== undefined).join(' × ') + ' mm'
    },
    meters(value) { return this.qty(value) + ' m' },
    sourceName(key) { const row = (this.preview && this.preview.sources || this.selectedSources).find(row => row.source_key === key); return row ? row.physical_no || row.batch_no || key : key },
    batchSourceName(key) { const row = (this.batch.input_lines || []).find(row => row.source_key === key); return row ? (row.physical_no || row.batch_no || key) + (row.qty != null ? ' · ' + this.qty(row.qty) + ' ' + this.sourceUnit(row) + '（' + this.qty(row.input_measure) + ' ' + this.measureUnit(row.measure_unit) + '）' : '') : key },
    partName(key) { const row = (this.context && this.context.requirements || []).find(row => row.part_key === key); return row ? row.part_name + ' · ' + this.requirementText(row) : key },
    sourceAssignments(key) { return this.preview.assignments.filter(row => row.source_key === key) },
    sourceRequirementItemLabel(row) { return [row.item_code, row.item_name, row.specification].filter(Boolean).join(' · ') },
    requestSourceRequirementItems(params = {}) {
      const keyword = String(params.keyword || '').trim().toLowerCase()
      const ids = Array.isArray(params.ids) ? params.ids.map(String) : null
      const rows = this.sourceItems.filter(row => (!ids || ids.includes(String(row.item_id))) && (!keyword || this.sourceRequirementItemLabel(row).toLowerCase().includes(keyword)))
      const perPage = ids ? Math.max(1, ids.length) : Math.max(1, Number(params.per_page) || 10)
      const page = Math.max(1, Number(params.page) || 1)
      return Promise.resolve({ data: { data: rows.slice((page - 1) * perPage, page * perPage), total: rows.length } })
    },
    openSources() {
      this.sourceSelected = {}
      this.selectedSources.forEach(row => {
        const key = row.original_source_key || row.source_key
        if (this.sourceSelected[key]) this.sourceSelected[key].qty += Number(row.qty)
        else this.$set(this.sourceSelected, key, { ...row, source_key: key, qty: Number(row.qty) })
      })
      this.sourceQuery = { item_id: this.sourceItems[0] && this.sourceItems[0].item_id, keyword: '', category_id: null, page: 1 }
      this.sourceOpen = true; this.loadSources()
    },
    async loadSources() {
      const request = ++this.sourceRequest
      this.sourceLoading = true; this.sourceError = ''
      try {
        const { data } = await listWorkOrderCuttingSources(this.workOrder.id, { ...this.sourceQuery, category_id: this.sourceQuery.category_id || undefined, per_page: 10 })
        if (request !== this.sourceRequest || !this.sourceOpen) return
        this.sourceRows = data.data || []; this.sourceTotal = Number(data.total || 0); this.categories = data.categories || []
      } catch (e) { if (request === this.sourceRequest) this.sourceError = errorText(e, '库存来源加载失败') }
      finally { if (request === this.sourceRequest) this.sourceLoading = false }
    },
    searchSources() { this.sourceQuery.page = 1; this.loadSources() },
    sourcePage(page) { this.sourceQuery.page = page; this.loadSources() },
    selectCategory(row) { this.sourceQuery.category_id = row.id; this.searchSources() },
    toggleSource(row, selected) { if (selected) this.$set(this.sourceSelected, row.source_key, { ...row, qty: ['m', 'm2'].includes(row.unit_kind) ? Number(row.available_qty) : Math.min(1, Number(row.available_qty)) }); else this.$delete(this.sourceSelected, row.source_key) },
    confirmSources() {
      const sources = []
      for (const row of Object.values(this.sourceSelected)) {
        const count = Number(row.qty)
        if (!Number.isFinite(count) || count <= 0 || (!['m', 'm2'].includes(row.unit_kind) && !Number.isInteger(count)) || count > (row.physical_material_id ? 1 : Number(row.available_qty))) return this.$message.warning('请核对本次投入数量，整料按整件领用，余料按实际面积或长度领用')
        const split = !row.physical_material_id && ['root', 'sheet'].includes(row.unit_kind)
        if (sources.length + (split ? count : 1) > 1000) return this.$message.warning('单次最多选用 1000 条来源，请分批开料')
        if (split) {
          for (let i = 0; i < count; i++) sources.push({ ...row, original_source_key: row.source_key, source_key: row.source_key + ':' + (i + 1), qty: '1' })
        } else sources.push({ ...row, original_source_key: row.source_key, qty: String(count) })
      }
      this.selectedSources = sources; this.preview = null; this.planChecked = false; this.planConfirmed = false; this.sourceOpen = false
    },
    planPayload(assignments) {
      return { operation_id: this.operationId, unit_qty: this.unitQty, unit_ids: this.selectedUnits.map(unit => unit.id), sources: this.selectedSources.map(row => ({ source_key: row.source_key, item_id: row.item_id, inventory_balance_id: row.inventory_balance_id, physical_material_id: row.physical_material_id || null, source_version: row.source_version, qty: String(row.qty) })),
        ...(assignments ? { assignments: assignments.map(row => ({ source_key: row.source_key, part_key: row.part_key, qty: String(row.qty) })) } : {}) }
    },
    async calculate(retain) {
      if (this.locked) return
      if (!this.unitQty) return this.$message.warning('请先选择本次开料的具体编号')
      const id = this.workOrder.id
      this.previewLoading = true; this.error = ''; this.planConfirmed = false; this.planChecked = false
      try {
        const { data } = await previewWorkOrderCutting(id, this.planPayload(retain && this.preview ? this.preview.assignments : null))
        if (!this.visible || id !== this.workOrder.id) return
        this.preview = data.data
        for (const source of this.preview.sources) {
          for (const part of this.displayRequirements.filter(row => Number(row.item_id) === Number(source.item_id))) {
            if (!this.preview.assignments.some(row => row.source_key === source.source_key && row.part_key === part.part_key)) this.preview.assignments.push({ source_key: source.source_key, part_key: part.part_key, qty: '0' })
          }
        }
        this.planChecked = true
      } catch (e) { this.error = errorText(e, '加工方案校验失败') }
      finally { this.previewLoading = false }
    },
    async issue() {
      if (this.busy || !this.pendingIssue && (!this.preview || !this.planChecked || !this.planConfirmed)) return
      const id = this.workOrder.id
      this.busy = true; this.error = ''
      try {
        await executeProductionDecision('cutting_issue_' + id, { ...this.planPayload(this.preview && this.preview.assignments), expected_version: this.context.business_version, idempotency_key: uuid() }, payload => issueWorkOrderCutting(id, payload))
        this.pendingIssue = false; this.selectedUnits = []; this.unitQty = 0; this.resetPlan(); this.$message.success('原料已正式领入加工'); await this.load(); this.$emit('refresh')
      } catch (e) { this.pendingIssue = Boolean(e.pendingCommand); this.error = errorText(e, '开料领料失败') }
      finally { this.busy = false }
    },
    openBatch(row) {
      const registered = ['settled', 'awaiting_confirm'].includes(row.status)
      this.batch = clone(row); this.batchError = ''; this.batchOpen = true; this.actualUnits = Number(registered ? row.completed_unit_qty : row.unit_qty)
      const completed = registered ? row.completed_unit_ids || [] : row.unit_ids || []
      this.completedUnits = (row.units || []).filter(unit => completed.includes(unit.id))
      if ((row.unit_ids || []).length) this.actualUnits = this.completedUnits.length
      this.actualAssignments = clone(['settled', 'awaiting_confirm'].includes(row.status) ? row.actual_outputs || [] : row.planned_outputs || [])
      this.batchConfirmed = false; this.batchRemark = row.remark || ''; this.pendingSettle = Boolean(pendingWarehouseCommand('cutting_batch.request', row.id))
      if (['settled', 'awaiting_confirm'].includes(row.status)) { this.remnants = clone((row.remnants || []).length ? row.remnants : row.remnant_receipt?.requested_lines || []); return }
      this.remnants = (row.summaries || row.input_lines || []).map(summary => {
        const source = row.input_lines.find(line => line.source_key === summary.source_key)
        return { source_key: summary.source_key, measure_unit: summary.measure_unit, measure_qty: this.remnantValue(summary.suggested_remnant, source), warehouse_id: source.warehouse_id, warehouse_name: source.warehouse_name, location_id: source.location_id, location_name: source.location_name }
      })
    },
    openLocator(row, type) { this.locator = { visible: true, type, row } },
    zeroOutput(returnAll) {
      if (this.batchLocked || this.batch.status !== 'issued') return
      this.actualUnits = 0; this.completedUnits = []; this.batchConfirmed = false
      this.actualAssignments.forEach(row => { row.qty = '0' })
      if (returnAll) {
        this.remnants.forEach(row => { row.measure_qty = String(this.batch.input_lines.find(source => source.source_key === row.source_key).input_measure) })
        this.batchRemark = '误领未切，原料全额退回'
      }
    },
    suggestActualRemnants() {
      this.batchConfirmed = false
      for (const remnant of this.remnants) {
        const source = this.batch.input_lines.find(row => row.source_key === remnant.source_key)
        let output = 0
        for (const actual of this.actualAssignments.filter(row => row.source_key === remnant.source_key)) {
          const planned = this.batch.planned_outputs.find(row => row.source_key === actual.source_key && row.part_key === actual.part_key)
          const part = this.context.requirements.find(row => row.part_key === actual.part_key)
          const measure = planned && planned.per_piece_measure !== undefined ? Number(planned.per_piece_measure) : (part && part.mode === 'sheet' ? Number(part.length_mm) * Number(part.width_mm) / 1000000 : 1)
          output += Number(actual.qty || 0) * measure
        }
        remnant.measure_qty = this.remnantValue(Math.max(0, Number(source.input_measure) - output), source)
      }
    },
    selectLocator(rows) {
      const selected = rows[0]; const row = this.locator.row
      if (!selected || !row) return
      if (this.locator.type === 'warehouses') { if (row.warehouse_id !== selected.id) { row.location_id = null; row.location_name = '' }; row.warehouse_id = selected.id; row.warehouse_name = selected.warehouse_name }
      else { row.location_id = selected.id; row.location_name = [selected.location_code, selected.location_name].filter(Boolean).join(' ') }
      this.batchConfirmed = false
    },
    async settle() {
      if (this.busy || !this.batchEditable || !this.pendingSettle && (!this.batchConfirmed || !this.remnants.length)) return
      const batch = this.batch
      if (!this.pendingSettle && this.actualUnits === 0 && !this.batchRemark.trim() && this.remnants.some(row => Number(row.measure_qty) + 1e-8 < Number(batch.input_lines.find(source => source.source_key === row.source_key).input_measure))) return this.$message.warning('零合格产出且有净耗，请填写切废或损耗原因')
      if (!this.pendingSettle && this.remnants.some(row => !/^\d+(?:\.\d+)?$/.test(String(row.measure_qty)) || Number(row.measure_qty) > 0 && (!row.warehouse_id || !row.location_id))) return this.$message.warning('请填写非负余料数量及余料回库位置')
      this.busy = true; this.batchError = ''
      try {
        await settleWorkOrderCutting(batch.id, { expected_version: batch.business_version, unit_qty: this.actualUnits, ...((batch.unit_ids || []).length ? { completed_unit_ids: this.completedUnits.map(unit => unit.id) } : {}), assignments: this.actualAssignments.map(row => ({ source_key: row.source_key, part_key: row.part_key, qty: String(row.qty) })), remnants: this.remnants.map(row => ({ source_key: row.source_key, measure_qty: String(row.measure_qty), warehouse_id: row.warehouse_id, location_id: row.location_id })), confirmed: true, remark: this.batchRemark || undefined })
        this.pendingSettle = false; this.batchOpen = false; this.$message.success('实际产出与余料已登记结算'); await this.load(); this.$emit('refresh')
      } catch (e) { this.pendingSettle = Boolean(e.pendingCommand); this.batchError = errorText(e, '用料结果确认失败') }
      finally { this.busy = false }
    }
  }
}
</script>

<style scoped>
.cutting-measure { color: #c45a00; font-weight: 700; }
.cutting-notice {
  box-sizing: border-box;
  min-width: 0;
  max-width: 100%;
  padding: 6px 10px;
  margin: 6px 0;
  border-radius: 6px;
  color: #92400e;
  background: #fffbeb;
  font-size: 12px;
  line-height: 1.6;
  white-space: normal;
  overflow-wrap: anywhere;
}
.cutting-notice ::v-deep .el-alert__title {
  line-height: 1.6;
}
.cutting-panel,
.cutting-panel * {
  box-sizing: border-box;
  min-width: 0;
}
.cutting-summary,
.cutting-section-head,
.cutting-search,
.cutting-actions,
.cutting-selected {
  display: flex;
  align-items: center;
  gap: 12px;
  flex-wrap: wrap;
}
.cutting-summary,
.cutting-section-head {
  justify-content: space-between;
  margin-bottom: 12px;
  overflow-wrap: anywhere;
}
.cutting-summary p {
  margin: 6px 0 0;
  color: #64748b;
}
.cutting-form {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  gap: 14px;
  margin: 14px 0;
}
.cutting-form label {
  display: flex;
  flex-direction: column;
  gap: 7px;
}
.cutting-form .el-select,
.cutting-form .el-input-number {
  width: 100%;
}
.cutting-source-plan,
.cutting-remnant {
  border: 1px solid #e2e8f0;
  border-radius: 6px;
  padding: 14px;
  margin: 12px 0;
}
.cutting-actions,
.cutting-pager {
  margin: 14px 0;
}
.cutting-pager {
  display: flex;
  justify-content: flex-end;
}
.cutting-picker {
  display: grid;
  grid-template-columns: 180px minmax(0, 1fr);
  gap: 16px;
}
.cutting-picker aside {
  max-height: 50vh;
  overflow-y: auto;
  border-right: 1px solid #e2e8f0;
  padding-right: 12px;
}
.cutting-search {
  margin-bottom: 14px;
}
.cutting-search .paged-record-select {
  width: 190px;
  max-width: 100%;
  flex: 0 1 190px;
}
.cutting-search .el-input {
  flex: 1 1 180px;
}
.cutting-selected {
  border-top: 1px solid #e2e8f0;
  padding-top: 14px;
}
.cutting-locator {
  text-align: left;
  white-space: normal;
}
.cutting-locator i {
  margin-left: 8px;
}
.cutting-source-quantity {
  display: flex;
  align-items: center;
  gap: 6px;
}
.cutting-source-quantity .el-input-number {
  width: 120px;
}
@media (max-width: 1120px) {
  .cutting-search .paged-record-select {
    flex: 1 1 160px;
    width: auto;
  }
}
@media (max-width: 1180px) {
  .cutting-picker {
    grid-template-columns: minmax(0, 1fr);
  }
  .cutting-picker aside {
    max-height: 160px;
    border-right: 0;
    border-bottom: 1px solid #e2e8f0;
    padding-bottom: 12px;
  }
}
@media (max-width: 780px) {
  .cutting-form {
    grid-template-columns: minmax(0, 1fr);
  }
}
</style>
<style>
.el-dialog__wrapper .el-dialog.mfg-cutting-dialog:not(.is-fullscreen) {
  max-height: min(85vh, calc(100vh - 48px));
  box-sizing: border-box;
  min-width: 0;
}
.mfg-cutting-plan-dialog *,
.mfg-cutting-source-dialog *,
.mfg-cutting-result-dialog * {
  box-sizing: border-box;
  min-width: 0;
}
.mfg-cutting-dialog .el-dialog__footer {
  border-top: 1px solid #e2e8f0;
}
</style>
