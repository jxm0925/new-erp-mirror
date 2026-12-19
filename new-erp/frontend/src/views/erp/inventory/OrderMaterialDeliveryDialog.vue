<template>
  <div class="order-delivery-host">
    <el-dialog
      title="按订单选料配料"
      :visible.sync="visible"
      custom-class="master-style-dialog order-delivery"
      class="order-delivery-shell"
      width="960px"
      append-to-body
      :show-close="!saving"
      :close-on-click-modal="false"
      :close-on-press-escape="!saving"
      @closed="$emit('close')"
    >
      <div v-if="target" class="order-body">
        <div class="order-summary">
          <div>
            <div class="row">
              <span class="source-badge" :data-source="target.source_type">{{ target.source_label }}</span>
              <strong>工单 {{ target.work_order_no }}</strong>
              <span v-if="target.sales_order_no">销售订单 {{ target.sales_order_no }}</span>
              <span v-if="target.customer_name">{{ target.customer_name }}</span>
              <el-tag size="mini" :type="target.bom_type === 'temporary' ? 'warning' : target.has_bom ? 'success' : 'info'">
                {{ bomLabel(target) }} {{ target.bom_no || '' }}
              </el-tag>
            </div>
            <div v-if="target.source_type === 'work_order'" class="row child-info">
              <span>隶属主单 {{ target.parent_work_order_no || '—' }}</span>
              <span><i class="el-icon-document" /> 图纸 {{ target.drawing_count }} 份</span>
            </div>
            <div class="product">{{ productLabel(target) }} · 计划 {{ plannedLabel(target) }}</div>
          </div>
          <el-button size="small" icon="el-icon-refresh" :disabled="saving" @click="targetPicker = true">更换工单</el-button>
        </div>

        <div class="row scope">
          <label for="order-delivery-operation">接收工序</label>
          <el-select id="order-delivery-operation" v-model="operationId" size="small" :disabled="saving || !target.operations.length" placeholder="请选择接收工序" @change="useAllUnits">
            <el-option v-for="op in target.operations" :key="op.id" :value="op.id" :label="operationLabel(op)" />
          </el-select>
          <span class="field-label">设备编号</span>
          <el-button size="small" :class="{ chosen: !units.length }" :disabled="saving || !operationId" @click="useAllUnits">剩余全部设备</el-button>
          <el-button size="small" :class="{ chosen: units.length }" :disabled="saving || !operationId" @click="unitPicker = true">选择具体编号</el-button>
          <span v-if="operationId" class="scope-count">{{ !units.length && !preview ? '预计' : '本次' }} {{ unitCount }} 台</span>
        </div>
        <div v-if="!target.operations.length" class="notice caution">当前工单没有可接收配料的车间工序，请更换工单。</div>
        <div v-if="units.length" class="row selected-units">
          <el-tag v-for="unit in units" :key="unit.id" type="success" size="small">{{ unitLabel(unit) }}</el-tag>
        </div>

        <div class="row section-head">
          <strong>配料明细 <span v-if="items.length">· {{ items.length }} 种</span></strong>
          <el-button size="small" type="success" plain icon="el-icon-plus" :disabled="saving || !operationId" @click="openItems">添加物料</el-button>
        </div>
        <div class="materials">
          <div class="material-grid headings">
            <span>物料信息</span><span>可用库存</span><span>本次配料总数</span><span>折合单台用量</span><span>操作</span>
          </div>
          <div v-if="!items.length" class="empty">点击「添加物料」选择本次要配发的物料，可跨页多选。</div>
          <div v-for="(item, index) in items" :key="item.id" class="material-grid">
            <div class="item-name">
              <b>{{ item.item_name }}</b>
              <small>{{ [item.item_code, item.model, item.spec].filter(Boolean).join(' · ') }}</small>
            </div>
            <span class="available"><span class="narrow-label">可用库存 </span>{{ qty(item.available_qty) }} {{ item.unit_name }}</span>
            <div class="amount">
              <span class="narrow-label">本次配料总数</span>
              <el-input
                v-model="item.qty" type="number" inputmode="decimal" size="small"
                min="0.0001" max="100000000" step="0.0001" placeholder="请输入数量"
                :aria-label="item.item_name + '本次配料总数'" :disabled="saving"
              />
              <small v-if="item.qty && !validQty(item.qty)" class="error">请输入 0.0001 至 1 亿之间的数量，最多 4 位小数</small>
            </div>
            <span class="per-unit">
              <span class="narrow-label">单台用量 </span>
              {{ unitCount && validQty(item.qty) ? qty(Number(item.qty) / unitCount) + ' ' + item.unit_name : '—' }}
            </span>
            <el-button class="remove" size="small" type="text" :disabled="saving" @click="items.splice(index, 1)">移除</el-button>
          </div>
        </div>

        <div class="row section-head">
          <strong>先入先出拣货方案</strong>
          <el-button size="small" icon="el-icon-refresh" :disabled="!canPreview || saving" :loading="previewing" @click="refreshPreview">预览拣货方案</el-button>
        </div>
        <div v-if="previewError" class="notice error" role="alert">{{ previewError }}</div>
        <template v-if="preview">
          <div class="notice sync"><i class="el-icon-circle-check" /> {{ syncMessage }}</div>
          <div v-for="warning in preview.warnings" :key="warning" class="notice caution">{{ warning }}</div>
          <div v-if="preview.short.length" class="notice error" role="alert">库存不足，暂不能提交。{{ preview.short.join('；') }}</div>
          <div class="picking">
            <div v-for="line in preview.lines" :key="line.item_id" class="pick-line">
              <span>
                <b>{{ line.component_item_name }}</b> · {{ qty(line.qty) }} {{ line.unit_name }}
                <small>{{ line.component_item_code }}</small>
              </span>
              <div class="row">
                <span v-for="(pick, i) in line.picks" :key="i" class="pick-pill">
                  <i class="el-icon-location-outline" />
                  {{ [pick.warehouse_name, pick.location_code || pick.location_name].filter(Boolean).join(' / ') }}
                  <template v-if="pick.batch_no"> · 批次 {{ pick.batch_no }}</template>
                  · <b>{{ qty(pick.qty) }} {{ line.unit_name }}</b>
                  <template v-if="pick.serial_nos && pick.serial_nos.length"> · 序列号 {{ pick.serial_nos.join('、') }}</template>
                </span>
                <span v-if="line.short_qty > 0" class="error">缺 {{ qty(line.short_qty) }} {{ line.unit_name }}</span>
              </div>
            </div>
          </div>
        </template>
        <span v-else-if="!previewError" class="muted">{{ canPreview ? '正在核对拣货来源和设备范围…' : '选好工序并填写每种物料的总数后，系统将自动预览。' }}</span>
        <el-input v-model="remark" size="small" maxlength="500" placeholder="配料备注（选填，车间签收可见）" :disabled="saving" />
      </div>
      <div slot="footer" class="row footer">
        <span class="muted">直接发出将按拣货方案扣库存</span>
        <el-button size="small" :disabled="saving" @click="visible = false">取消</el-button>
        <el-button size="small" :loading="submitting === 'prepare'" :disabled="!canSubmit" @click="submit(false)">仅生成配料单</el-button>
        <el-button size="small" type="success" class="btn-theme-create" :loading="submitting === 'dispatch'" :disabled="!canSubmit" @click="submit(true)">配好并直接发出</el-button>
      </div>
    </el-dialog>

    <system-record-picker
      class="delivery-picker" :visible="targetPicker" value-key="work_order_id"
      :request="listMaterialDeliveryOrderTargets" :multiple="false"
      :value="target ? [target] : []" :columns="targetColumns" :label="targetLabel"
      :config="{ title: '按订单选料配料 · 选择销售订单 / 工单', placeholder: '搜索销售订单号、客户、主单号、工单号、产品或 SKU' }"
      @confirm="applyTarget" @update:visible="toggleTargetPicker"
    >
      <template #cell-source_label="{ row }">
        <span class="source-badge" :data-source="row.source_type">{{ row.source_label }}</span>
        <small v-if="row.source_type === 'work_order'">图纸 {{ row.drawing_count }} 份</small>
      </template>
      <template #cell-work_order_no="{ row }">
        <b>{{ row.work_order_no }}</b>
        <small v-if="row.source_type === 'work_order'">隶属主单 {{ row.parent_work_order_no || '—' }}</small>
      </template>
      <template #cell-sales_order_no="{ row }">
        {{ row.sales_order_no || '—' }}
        <small v-if="row.customer_name">{{ row.customer_name }}</small>
      </template>
    </system-record-picker>
    <system-record-picker
      class="delivery-picker" :visible.sync="unitPicker" :request="loadUnits"
      :value="units" :columns="unitColumns" :label="unitLabel" :max-count="1000"
      :config="{ title: '选择本次配料的设备编号', placeholder: '搜索设备编号 / 子件编号' }"
      @confirm="applyUnits"
    />
    <system-record-picker
      class="delivery-picker" :visible.sync="itemPicker" :request="listMaterialDeliveryItemOptions"
      :params="{ exclude_item_id: target && target.item_id }" :categories="categories"
      :value="items" :columns="itemColumns" :label="itemLabel" :max-count="100" :multiple="true"
      :config="{ title: '选择配料物料', placeholder: '搜索物料编码、名称、型号或规格' }"
      @confirm="applyItems"
    />
  </div>
</template>

<script>
import SystemRecordPicker from '@/components/system/SystemRecordPicker.vue'
import { listMaterialDeliveryOrderTargets, listMaterialDeliveryItemOptions, previewAdHocMaterialDelivery, createAdHocMaterialDelivery, getOperationSerialOptions } from '@/api/erp/production'
import { getItemCategoryTree } from '@/api/erp/master'
import { qty, errorText } from '../production/mfg-helpers'

const productLabel = row => [row.product_name || row.item_name, row.sku_name].filter(Boolean).join(' / ')
const plannedLabel = row => qty(row.planned_qty) + ' ' + (row.unit_name || '台')
const bomLabel = row => !row.has_bom ? '暂无 BOM' : ({ temporary: '临时 BOM', custom: '定制 BOM', trial: '试制 BOM' }[row.bom_type] || '标准 BOM')
const validQty = value => /^\d+(\.\d{1,4})?$/.test(value) && Number(value) > 0 && Number(value) <= 100000000

export default {
  name: 'OrderMaterialDeliveryDialog',
  components: { SystemRecordPicker },
  data: () => ({
    visible: false,
    targetPicker: false,
    itemPicker: false,
    unitPicker: false,
    target: null,
    operationId: null,
    units: [],
    items: [],
    categories: [],
    remark: '',
    preview: null,
    previewing: false,
    previewError: '',
    previewVersion: 0,
    timer: null,
    submitting: '',
    targetColumns: [
      { prop: 'source_label', label: '工单来源', width: 102 },
      { prop: 'work_order_no', label: '工单号', width: 174 },
      { prop: 'sales_order_no', label: '销售订单号 / 客户', width: 148 },
      { prop: 'product_name', label: '产品 / SKU', width: 149, format: productLabel },
      { prop: 'planned_qty', label: '计划数量', width: 86, format: plannedLabel },
      { prop: 'bom_type', label: 'BOM 状态', width: 95, format: bomLabel }
    ],
    unitColumns: [
      { prop: 'serial_no', label: '设备 / 子件编号' },
      { prop: 'unit_no', label: '序号', width: 80 }
    ],
    itemColumns: [
      { prop: 'item_code', label: '物料编码', width: 100 },
      { prop: 'item_name', label: '物料名称', width: 125 },
      { prop: 'spec', label: '型号 / 规格', width: 124, format: row => [row.model, row.spec].filter(Boolean).join(' / ') || '—' },
      { prop: 'unit_name', label: '单位', width: 56 },
      { prop: 'available_qty', label: '可用库存', width: 96, format: row => qty(row.available_qty) }
    ]
  }),
  computed: {
    saving() { return !!this.submitting },
    unitCount() { return this.units.length || this.preview?.target_units || Number(this.target?.planned_qty || 0) },
    plan() {
      return {
        lines: this.items.map(item => ({ item_id: item.id, qty: Number(item.qty) })),
        unit_ids: this.units.length ? this.units.map(unit => unit.id) : undefined
      }
    },
    canPreview() {
      return this.visible && !!this.operationId && this.items.length > 0 && this.items.every(item => validQty(item.qty))
    },
    canSubmit() {
      return this.canPreview && !this.saving && !this.previewing && !!this.preview?.source_revision &&
        this.preview.lines.length === this.items.length && !this.preview.short.length
    },
    syncMessage() {
      const bom = this.preview.temporary_bom
      const owner = this.target.source_type === 'sales_order' ? '该订单' : '该工单'
      return bom.action === 'updated'
        ? `提交后将更新${owner}临时 BOM ${bom.bom_no}，不会改动标准 BOM。`
        : `提交后将为${owner}新建临时 BOM，不会改动标准 BOM。`
    }
  },
  watch: {
    // 工序变化也要作废预览，即使新旧工序的物料数量和台号相同。
    operationId: 'schedulePreview',
    plan: 'schedulePreview',
    visible(open) { if (!open) this.invalidatePreview() }
  },
  mounted() {
    this.targetPicker = true
  },
  beforeDestroy() {
    this.invalidatePreview()
  },
  methods: {
    qty,
    validQty,
    productLabel,
    plannedLabel,
    bomLabel,
    listMaterialDeliveryOrderTargets,
    listMaterialDeliveryItemOptions,
    targetLabel(row) { return [row.source_label, row.work_order_no, row.sales_order_no].filter(Boolean).join(' / ') },
    unitLabel(unit) { return unit.serial_no || `第${unit.unit_no}个` },
    itemLabel(item) { return [item.item_code, item.item_name].filter(Boolean).join(' · ') },
    operationLabel(op) { return `${op.sequence} · ${op.operation_name}${op.status === 'done' ? '（已完工）' : ''}` },
    toggleTargetPicker(open) {
      this.targetPicker = open
      if (!open && !this.target) this.$emit('close')
    },
    applyTarget([row]) {
      if (this.target?.work_order_id === row.work_order_id) return
      this.target = row
      this.operationId = (row.operations.find(op => op.status !== 'done') || row.operations[0])?.id || null
      this.items = []
      this.units = []
      this.remark = ''
      this.visible = true
    },
    loadUnits(params) {
      // 编号接口已排除取消、报废等不可用设备。selectable 仅表示原 BOM 还欠料，
      // 无 BOM 时也可新增用料，具体台号由按订单预览与提交再次校验。
      return getOperationSerialOptions(this.target.work_order_id, this.operationId, { ...params, scope: 'units' })
    },
    applyUnits(rows) {
      if (!rows.length) return this.$message.warning('未更改设备范围。请至少选择一个编号，或点击「剩余全部设备」。')
      this.units = rows
    },
    useAllUnits() { this.units = [] },
    async openItems() {
      this.itemPicker = true
      if (this.categories.length) return
      try {
        const { data } = await getItemCategoryTree({ management_scope: 'factory' })
        this.categories = data.data || []
      } catch (e) {
        this.$message.warning('分类暂不可用，可继续搜索物料。')
      }
    },
    applyItems(rows) {
      const previous = new Map(this.items.map(item => [item.id, item.qty]))
      this.items = rows.map(row => ({ ...row, qty: previous.get(row.id) || '' }))
    },
    invalidatePreview() {
      clearTimeout(this.timer)
      this.previewVersion++
      this.preview = null
      this.previewError = ''
      this.previewing = false
    },
    schedulePreview() {
      this.invalidatePreview()
      if (this.canPreview) this.timer = setTimeout(this.refreshPreview, 450)
    },
    async refreshPreview() {
      this.invalidatePreview()
      if (!this.canPreview || this.saving) return
      const version = this.previewVersion
      this.previewing = true
      try {
        const { data } = await previewAdHocMaterialDelivery(this.target.work_order_id, this.operationId, this.plan)
        // 旧请求可能在改量、切换工序或关闭弹窗后返回，不能覆盖正在核对的新来源。
        if (version !== this.previewVersion) return
        this.preview = data.data
        const stock = new Map(this.preview.lines.map(line => [line.item_id, line.available_qty]))
        this.items.forEach(item => { item.available_qty = stock.get(item.id) })
      } catch (e) {
        if (version === this.previewVersion) this.previewError = errorText(e, '拣货方案预览失败，请重新预览。')
      } finally {
        if (version === this.previewVersion) this.previewing = false
      }
    },
    async submit(dispatch) {
      if (!this.canSubmit) return
      this.submitting = dispatch ? 'dispatch' : 'prepare'
      try {
        const { data } = await createAdHocMaterialDelivery(this.target.work_order_id, this.operationId, {
          ...this.plan,
          expected_source_revision: this.preview.source_revision,
          remark: this.remark.trim() || undefined,
          dispatch
        })
        this.$message.success({ message: data.message, duration: 6000, showClose: true })
        this.visible = false
        this.$emit('created')
      } catch (e) {
        this.submitting = ''
        if (e.response?.status === 409 || e.errorCode === 'stock_short') {
          // 只重新读取方案，不自动重试会生成配料单或扣库存的提交。
          this.$message.warning(errorText(e, '拣货来源已变化。') + ' 已重新请求预览，请核对后再提交。')
          await this.refreshPreview()
        } else {
          this.invalidatePreview()
          this.previewError = errorText(e, '配料失败。') + (e.response ? '' : ' 请先核对配料单列表，避免重复生成。')
        }
      }
    }
  }
}
</script>

<style scoped>
.order-delivery-host,
.order-delivery-shell,
.order-delivery-shell ::v-deep .order-delivery,
.order-delivery-shell ::v-deep .order-delivery > .el-dialog__body,
.delivery-picker {
  box-sizing: border-box;
  min-width: 0;
}
.order-delivery-shell ::v-deep .el-dialog.order-delivery:not(.is-fullscreen) {
  max-width: calc(100vw - 32px);
  max-height: 85vh;
}
.order-delivery-shell ::v-deep .order-delivery > .el-dialog__body {
  padding: 14px 22px;
}
.order-body,
.order-body *,
.footer {
  box-sizing: border-box;
  min-width: 0;
}
.order-body {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: 12px;
  font-size: 13px;
  line-height: 1.6;
  color: #475569;
  overflow-wrap: anywhere;
}
.row,
.order-summary {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px 12px;
}
.order-summary,
.section-head {
  justify-content: space-between;
}
.order-summary {
  background: #f8fafc;
  border: 1px solid #e2e8f0;
  padding: 12px 14px;
  border-radius: 8px;
}
.order-summary > div {
  flex: 1 1 440px;
}
.source-badge {
  display: inline-block;
  box-sizing: border-box;
  min-width: 0;
  max-width: 100%;
  padding: 1px 7px;
  border-radius: 6px;
  font-size: 12px;
  line-height: 20px;
  font-weight: 600;
  background: #f1f5f9;
  color: #475569;
  overflow-wrap: anywhere;
}
.source-badge[data-source="sales_order"] {
  background: #f0fdf4;
  color: #008b4b;
}
.source-badge[data-source="work_order"] {
  background: #fef3c7;
  color: #92400e;
}
.child-info {
  margin-top: 4px;
  color: #92400e;
}
.delivery-picker ::v-deep .el-table .cell {
  white-space: normal;
  overflow-wrap: anywhere;
}
.order-body strong {
  font-size: 14px;
  color: #1e293b;
}
.product {
  margin-top: 4px;
}
.scope label,
.field-label {
  color: #334155;
  font-weight: 600;
}
.scope .el-select {
  width: min(100%, 220px);
}
.row .el-button {
  margin: 0;
}
.scope-count,
.pick-pill b {
  color: #008b4b;
  font-weight: 600;
}
.order-body .chosen,
.section-head .el-button--success:not(.is-disabled) {
  color: #008b4b;
  background: #f0fdf4;
  border-color: #bbf7d0;
}
.section-head .el-button--success:not(.is-disabled):hover,
.footer .btn-theme-create:not(.is-disabled) {
  background: #008b4b;
  border-color: #008b4b;
  color: white;
}
.footer .btn-theme-create:not(.is-disabled):hover {
  background: #00763f;
  border-color: #00763f;
}
.selected-units {
  max-height: 96px;
  overflow: auto;
}
.materials {
  border: 1px solid #e2e8f0;
  border-radius: 8px;
}
.material-grid {
  display: grid;
  grid-template-columns: minmax(0, 2fr) minmax(0, 1fr) minmax(0, 1.2fr) minmax(0, 1fr) 48px;
  gap: 8px 16px;
  align-items: center;
  padding: 8px 12px;
  font-variant-numeric: tabular-nums;
}
.material-grid + .material-grid,
.pick-line + .pick-line {
  border-top: 1px solid #edf1f5;
}
.headings {
  background: #f8fafc;
  border-radius: 8px 8px 0 0;
  font-weight: 600;
}
.empty {
  text-align: center;
  padding: 20px 12px;
}
.item-name b,
.pick-line b {
  color: #1e293b;
}
small,
.muted,
.empty {
  font-size: 12px;
  color: #64748b;
}
small {
  display: block;
}
.amount ::v-deep .el-input__inner {
  padding: 0 8px;
}
.remove:not(.is-disabled),
.error {
  color: #b91c1c;
}
.notice {
  padding: 8px 12px;
  border-radius: 6px;
}
.notice.error {
  background: #fef2f2;
}
.caution {
  color: #92400e;
  background: #fffbeb;
}
.sync {
  color: #00763f;
  background: #f0fdf4;
}
.pick-line {
  display: grid;
  grid-template-columns: minmax(0, 1fr) minmax(0, 3fr);
  align-items: center;
  gap: 6px 14px;
  padding: 8px 0;
}
.pick-pill {
  background: #f8fafc;
  border: 1px solid #e2e8f0;
  padding: 3px 8px;
  border-radius: 4px;
  font-size: 12px;
}
.footer {
  justify-content: flex-end;
}
.footer .muted {
  margin-right: auto;
}
.narrow-label {
  display: none;
}
.delivery-picker ::v-deep .selected-records .el-tag,
.order-body .el-tag {
  max-width: 100%;
  height: auto;
  white-space: normal;
  overflow-wrap: anywhere;
}
@media (max-width: 780px) {
  .order-delivery-shell ::v-deep .order-delivery > .el-dialog__body {
    padding: 12px;
  }
  .scope .el-select {
    flex: 1;
  }
  .field-label,
  .footer .muted {
    flex-basis: 100%;
    text-align: left;
  }
  .material-grid {
    grid-template-columns: minmax(0, 1fr) minmax(0, 1fr) 42px;
    gap: 6px 10px;
  }
  .headings {
    display: none;
  }
  .item-name,
  .amount {
    grid-column: span 2;
  }
  .available {
    grid-row: 3;
    grid-column: 1 / 3;
  }
  .per-unit {
    grid-column: span 2;
  }
  .remove {
    grid-column: 3;
    grid-row: 1;
  }
  .narrow-label {
    display: inline;
    color: #64748b;
  }
  .pick-line {
    grid-template-columns: minmax(0, 1fr);
  }
}
</style>
