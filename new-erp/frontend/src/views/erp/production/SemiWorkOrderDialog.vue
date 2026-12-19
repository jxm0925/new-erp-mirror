<template>
  <el-dialog
    class="semi-order-shell"
    custom-class="semi-order-dialog"
    title="开半成品子工单"
    width="720px"
    append-to-body
    :visible.sync="visible"
    :show-close="!submitting"
    :close-on-click-modal="false"
    :close-on-press-escape="!submitting && !pickerVisible"
    @close="close"
  >
    <div class="semi-form">
      <div class="item-row">
        <div>
          <div class="label required">自制半成品</div>
          <strong v-if="item">{{ item.item_name }}</strong>
          <div v-if="item">{{ [item.item_code, item.specification || [item.model, item.spec].filter(Boolean).join(' / ')].filter(Boolean).join(' · ') }}</div>
        </div>
        <el-button v-if="!materialId" type="success" size="small" icon="el-icon-search" :disabled="submitting" @click="openPicker">
          {{ item ? '更换半成品' : '选择自制半成品' }}
        </el-button>
      </div>
      <div class="fields">
        <div>
          <div class="label required">计划数量{{ item && item.unit_name ? '（' + item.unit_name + '）' : '' }}</div>
          <el-input v-model.trim="quantity" inputmode="decimal" size="small" aria-label="计划数量" placeholder="0.0001 ~ 100000" :disabled="submitting" />
        </div>
        <div>
          <div class="label required">主工单归属工序</div>
          <el-select v-model="operationId" size="small" :disabled="!!materialId || !operations.length || submitting" placeholder="请选择工序">
            <el-option v-for="op in operations" :key="op.id" :value="op.id" :label="op.sequence + ' · ' + op.operation_name" />
          </el-select>
        </div>
        <div>
          <div class="label">子工单工艺路线</div>
          <el-select
            v-model="routingId"
            size="small"
            :disabled="!routes.length || submitting"
            :placeholder="!item ? '请先选择半成品' : loading ? '正在匹配路线' : routes.length ? '请选择生效路线' : '暂无生效路线'"
          >
            <el-option v-for="route in routes" :key="route.id" :value="route.id" :label="routeLabel(route)" />
          </el-select>
        </div>
      </div>
      <div v-if="optionsError" class="error" role="alert">
        {{ optionsError }}
        <el-button type="text" size="mini" @click="loadOptions">重新加载</el-button>
      </div>
      <div v-else-if="item && !loading && !routingId" class="route-note">
        {{ routes.length ? '未匹配到适用路线，可选择通用生效生产路线。' : '暂无生效生产路线，子工单可能停留在计划状态。' }}
      </div>
      <div>
        <div class="label required">加工 / 焊接图纸（必传，1~10 份）</div>
        <work-order-drawing-files v-model="files" :disabled="submitting" />
      </div>
      <div class="hint">如该半成品不在主单原 BOM 中或超出原缺口，系统将自动补进主工单临时 BOM，不会改动标准 BOM</div>
      <div>
        <div class="label">焊接 / 加工备注（选填）</div>
        <el-input v-model="remark" type="textarea" :rows="2" resize="none" maxlength="500" show-word-limit :disabled="submitting" placeholder="填写需要车间留意的加工要求" />
      </div>
    </div>
    <div slot="footer" class="semi-footer">
      <el-button size="small" :disabled="submitting" @click="visible = false">取消</el-button>
      <el-button type="success" size="small" :loading="submitting" :disabled="loading || !!optionsError" @click="submit">开半成品子工单</el-button>
    </div>
    <system-record-picker
      class="semi-picker"
      :visible.sync="pickerVisible"
      :multiple="false"
      :config="{ title: '选择自制半成品', placeholder: '物料编码 / 名称 / 规格' }"
      :categories="categories"
      :request="loadItems"
      :columns="columns"
      :value="item ? [item] : []"
      :label="itemLabel"
      @confirm="selectItem"
    />
  </el-dialog>
</template>

<script>
import SystemRecordPicker from '@/components/system/SystemRecordPicker.vue'
import { getItemCategoryTree } from '@/api/erp/master'
import { createSemiWorkOrder, getSemiWorkOrderOptions } from '@/api/erp/production'
import WorkOrderDrawingFiles from './WorkOrderDrawingFiles.vue'
import { errorText, qty } from './mfg-helpers'

export default {
  name: 'SemiWorkOrderDialog',
  components: { SystemRecordPicker, WorkOrderDrawingFiles },
  props: { wo: Object },
  data: () => ({
    visible: false,
    pickerVisible: false,
    loading: false,
    submitting: false,
    requestSerial: 0,
    optionsError: '',
    categories: [],
    operations: [],
    routes: [],
    item: null,
    materialId: null,
    operationId: null,
    routingId: null,
    quantity: '',
    files: [],
    remark: '',
    columns: [
      { prop: 'item_code', label: '编码', width: 96 },
      { prop: 'item_name', label: '名称', width: 110 },
      { prop: 'spec', label: '型号 / 规格', width: 102, format: row => [row.model, row.spec].filter(Boolean).join(' / ') || '—' },
      { prop: 'available_qty', label: '可用库存', width: 84, format: row => qty(row.available_qty) + (row.unit_name || '') },
      { prop: 'has_default_bom', label: '默认 BOM', width: 88, format: row => row.has_default_bom ? '有' : '无' },
      { prop: 'default_routing_name', label: '默认路线', width: 102, format: row => row.default_routing_name || '—' }
    ]
  }),
  watch: {
    'wo.id'() { this.visible = false }
  },
  methods: {
    open(row) {
      if (this.submitting || !this.wo?.can_create_semi_order) return
      if (row && (!row.can_order || !row.id || !row.component_item_id || !/^o\d+$/.test(row.operation_key))) {
        return this.$message.warning('当前用料行不可开单，请刷新工单后重试。')
      }
      this.item = row ? {
        id: row.component_item_id,
        item_code: row.component_item_code,
        item_name: row.component_item_name,
        specification: row.specification,
        unit_name: row.unit_name
      } : null
      this.materialId = row ? row.id : null
      this.operationId = row ? Number(row.operation_key.slice(1)) : null
      this.quantity = row && row.make_qty > 0 ? qty(row.make_qty) : '1'
      this.optionsError = ''
      this.files = []
      this.routes = []
      this.operations = []
      this.routingId = null
      this.remark = ''
      this.visible = true
      if (row) this.loadOptions()
    },
    close() {
      this.requestSerial++
      this.loading = false
      this.pickerVisible = false
      this.files = []
    },
    itemLabel(row) { return [row.item_code, row.item_name].filter(Boolean).join(' · ') },
    routeLabel(route) {
      return [route.routing_name, route.version ? 'V' + route.version : '', route.applicable ? '（适用）' : ''].filter(Boolean).join(' ')
    },
    async openPicker() {
      this.pickerVisible = true
      if (this.categories.length) return
      try {
        const { data } = await getItemCategoryTree({ management_scope: 'factory' })
        this.categories = data.data || []
      } catch (e) {
        if (this.pickerVisible) this.$message.warning('分类暂不可用，可继续搜索半成品。')
      }
    },
    loadItems(params) {
      return getSemiWorkOrderOptions(this.wo.id, { ...params, per_page: 10 })
    },
    selectItem([item]) {
      if (!item || this.item?.id === item.id) return
      if (this.item && this.files.length) this.$message.warning('已更换半成品，请核对所选图纸是否仍然适用。')
      this.item = item
      this.loadOptions()
    },
    async loadOptions() {
      const serial = ++this.requestSerial
      this.loading = true
      this.optionsError = ''
      this.routes = []
      this.routingId = null
      this.operations = []
      try {
        const { data } = await getSemiWorkOrderOptions(this.wo.id, { component_item_id: this.item.id, per_page: 10 })
        // 更换物料或重开弹窗时，上一份响应中的路线不能套到本次子工单。
        if (serial !== this.requestSerial || !this.visible) return
        if (Number(data.routing_item_id) !== Number(this.item.id)) {
          this.optionsError = '工艺路线与所选半成品不匹配。'
          return
        }
        this.operations = data.operations || []
        if (!this.materialId) this.operationId = data.default_operation_id
        if (!this.operations.some(op => op.id === this.operationId)) {
          this.optionsError = '主工单归属工序不可用，请核对工单。'
          return
        }
        this.routes = data.routing_options || []
        this.routingId = this.routes.find(route => route.applicable)?.id || null
      } catch (e) {
        if (serial === this.requestSerial) this.optionsError = errorText(e, '工序和工艺路线加载失败。')
      } finally {
        if (serial === this.requestSerial) this.loading = false
      }
    },
    async submit() {
      if (!this.visible || this.pickerVisible || this.submitting || this.loading || this.optionsError) return
      if (!this.wo?.can_create_semi_order) return this.$message.warning('当前工单暂不可开半成品子工单。')
      if (!this.item) return this.$message.warning('请先选择自制半成品。')
      if (!/^\d+(\.\d{1,4})?$/.test(this.quantity) || Number(this.quantity) < 0.0001 || Number(this.quantity) > 100000) {
        return this.$message.warning('计划数量应在 0.0001 至 100000 之间，最多 4 位小数。')
      }
      if (!this.operationId) return this.$message.warning('请选择主工单归属工序。')
      if (!this.files.length) return this.$message.warning('请先上传加工/焊接图纸，方便车间焊接师傅按图施工')
      const payload = new FormData()
      payload.append('component_item_id', this.item.id)
      payload.append('qty', this.quantity)
      payload.append('operation_id', this.operationId)
      if (this.materialId) payload.append('material_id', this.materialId)
      if (this.routingId) payload.append('routing_id', this.routingId)
      if (this.remark.trim()) payload.append('remark', this.remark.trim())
      this.files.forEach(file => payload.append('drawings[]', file))
      this.submitting = true
      const workOrderId = this.wo.id
      try {
        const { data } = await createSemiWorkOrder(workOrderId, payload)
        this.visible = false
        // 后端区分已下达与停在计划，保留接口返回的具体阻断原因。
        const bom = data.temporary_bom
        const message = data.message || `半成品子工单 ${data.child_work_order_no} 已开，请在关联工单中查看下达状态。`
        this.$message.success(message + (bom ? '已增补主工单临时 BOM ' + bom.bom_no + '。' : ''))
        if (this.wo?.id === workOrderId) this.$emit('created', data)
      } catch (e) {
        // 服务端开单成功后仍可能在回读详情时中断，此接口没有可重试的幂等键。
        const uncertain = !e.response || e.response.status >= 500
        const reason = e.response?.status === 413 ? '图纸超出服务器上传限制。' : errorText(e, '开半成品子工单失败。')
        this.$message.error(reason + (uncertain ? ' 请刷新并核对关联工单，避免重复开单。' : ''))
      } finally {
        this.submitting = false
      }
    }
  }
}
</script>

<style scoped>
.semi-order-shell,
.semi-order-shell ::v-deep .el-dialog.semi-order-dialog:not(.is-fullscreen),
.semi-picker ::v-deep .el-dialog.paged-record-picker:not(.is-fullscreen),
.semi-form,
.semi-form *,
.semi-footer {
  min-width: 0;
  box-sizing: border-box;
}
.semi-order-shell ::v-deep .el-dialog.semi-order-dialog:not(.is-fullscreen),
.semi-picker ::v-deep .el-dialog.paged-record-picker:not(.is-fullscreen) {
  max-width: calc(100vw - 32px);
  max-height: 85vh;
  border-radius: 10px;
}
.semi-order-shell ::v-deep .semi-order-dialog > .el-dialog__body {
  padding: 14px 22px;
  overflow-y: auto;
}
.semi-form {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: 16px;
  font-size: 13px;
  line-height: 1.55;
  color: #475569;
  overflow-wrap: anywhere;
}
.item-row {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 10px;
  padding: 12px 14px;
  background: #f8fafc;
  border-radius: 8px;
}
.item-row > div {
  flex: 1 1 250px;
}
.item-row strong {
  color: #1e293b;
  font-size: 15px;
}
.label {
  font-weight: 600;
}
.label:not(:last-child) {
  margin-bottom: 6px;
}
.required::before {
  content: '*';
  color: #dc2626;
  margin-right: 4px;
}
.fields {
  display: grid;
  grid-template-columns: minmax(0, 1fr) minmax(0, 1.15fr) minmax(0, 1.7fr);
  gap: 12px;
}
.fields .el-select {
  width: 100%;
}
.hint {
  padding: 9px 12px;
  background: #f0fdf4;
  color: #00763f;
  border-radius: 6px;
}
.route-note,
.error {
  margin-top: -8px;
  color: #92400e;
}
.error {
  color: #b91c1c;
}
.semi-footer {
  display: flex;
  flex-wrap: wrap;
  justify-content: flex-end;
  gap: 10px;
}
.semi-footer .el-button {
  margin: 0;
}
.semi-order-shell ::v-deep .el-button--success:not(.is-disabled) {
  border-color: #008b4b;
  background: #008b4b;
}
.semi-order-shell ::v-deep .el-button--success:not(.is-disabled):hover {
  background: #00763f;
}
.semi-picker ::v-deep .selected-records .el-tag {
  max-width: 100%;
  height: auto;
  white-space: normal;
  overflow-wrap: anywhere;
}
.semi-picker ::v-deep .el-tree-node__content {
  height: auto;
  min-height: 28px;
}
.semi-picker ::v-deep .el-tree-node__label {
  min-width: 0;
  white-space: normal;
  overflow-wrap: anywhere;
}
@media (max-width: 1000px) {
  .semi-picker ::v-deep .record-picker-body.with-categories {
    grid-template-columns: 164px minmax(0, 1fr);
  }
}
@media (max-width: 780px) {
  .fields,
  .semi-picker ::v-deep .record-picker-body.with-categories {
    grid-template-columns: minmax(0, 1fr);
  }
  .semi-picker ::v-deep .record-picker-categories {
    max-height: 120px;
  }
  .semi-order-shell ::v-deep .semi-order-dialog > .el-dialog__body {
    padding: 12px;
  }
}
</style>
