<template>
  <section class="mfg-page">
    <div class="mfg-hero">
      <div class="mfg-crumb"><a @click="back">生产管理 / 工单</a> / 新建备货工单</div>
      <div class="mfg-hrow">
        <div>
          <div class="mfg-title">新建备货工单</div>
          <div class="mfg-hero-sub">给库存备货用。订单要生产的，确认订单时会自动生成，不用在这里建</div>
        </div>
        <div class="mfg-actions">
          <el-button class="ghost" :disabled="!!saving" @click="back">取消</el-button>
          <el-button :class="canPublish ? 'ghost' : 'primary'" :type="canPublish ? 'default' : 'success'" :loading="saving === 'plan'" :disabled="!!saving" @click="submit(false)">保存为计划</el-button>
          <el-button v-if="canPublish" type="success" class="primary" :loading="saving === 'release'" :disabled="!!saving || !!blockHint" @click="submit(true)">保存并下达</el-button>
        </div>
      </div>
      <div v-if="blockHint" class="block-hint" role="status">{{ blockHint }}</div>
    </div>
    <div class="mfg-body" v-loading="!!saving">
      <div class="mfg-grid">
        <div>
          <div class="card">
            <h2>做什么、做多少</h2>
            <div class="f-grid">
              <label class="product-field"><span class="req">产品</span>
                <paged-record-select v-model="form.item_id" entity="items" category-type="item" management-scope="factory" :request="requestProductionItems" :selected-rows="selectedItemRows" clearable title="选择生产产品（物料）" placeholder="点击弹窗选择可生产的成品或半成品" @change="onItem" />
              </label>
              <label><span class="req">数量</span><el-input-number v-model="form.planned_qty" :min="1" :max="100000" :step="1" controls-position="right" @change="schedulePreview" /></label>
              <div class="span2 reason-field"><span>为什么备货</span>
                <el-radio-group v-model="form.stock_reason" size="small" aria-label="为什么备货">
                  <el-radio-button v-for="reason in stockReasons" :key="reason.value" :label="reason.value">
                    {{ reason.label }}
                  </el-radio-button>
                </el-radio-group>
              </div>
              <label><span class="req">计划开工</span><el-date-picker v-model="form.planned_start_date" type="date" value-format="yyyy-MM-dd" :clearable="false" /></label>
              <label><span class="req">要求完工</span><el-date-picker v-model="form.planned_finish_date" type="date" value-format="yyyy-MM-dd" :clearable="false" /></label>
              <div class="owner-field"><span>负责人</span>
                <production-person-select ref="owner" v-model="form.owner_legacy_id" />
              </div>
              <label class="warehouse-field"><span>入库仓库</span>
                <paged-record-select v-model="form.warehouse_id" entity="warehouses" :params="{ status: 'enabled' }" title="选择入库仓库" placeholder="默认用物料的默认仓库" size="medium" />
              </label>
              <label class="span4"><span>备注</span><el-input v-model="form.remark" maxlength="500" placeholder="例如：双十一前备货" /></label>
              <label class="span4">
                <span>优先级</span>
                <el-select v-model="form.priority" size="small" :title="priorityRule(form.priority).description">
                  <el-option v-for="p in priorityOptions" :key="p.level" :value="p.level" :label="p.label" />
                </el-select>
                <small class="field-hint">{{ priorityRule(form.priority).description }}</small>
              </label>
            </div>
          </div>

          <div class="card" v-loading="previewLoading">
            <h2>怎么做 <small>按产品自动带出默认版本，可换</small></h2>
            <div v-if="!preview" class="empty">先选产品</div>
            <template v-else>
              <div class="f-grid">
                <label class="span2"><span>BOM</span>
                  <el-select v-model="form.bom_id" clearable placeholder="没有可用 BOM" @change="schedulePreview">
                    <el-option v-for="b in preview.bom_options" :key="b.id" :label="`${bomLabel(b.bom_name, b.bom_no, b.version)}${b.is_default ? '（默认）' : ''}`" :value="b.id" />
                  </el-select>
                </label>
                <label class="span2"><span>工艺路线</span>
                  <el-select v-model="form.routing_id" clearable placeholder="没有生效的工艺路线" @change="schedulePreview">
                    <el-option v-for="r in preview.routing_options" :key="r.id" :label="`${r.routing_name} V${r.version}${r.is_default ? '（默认）' : ''}`" :value="r.id" />
                  </el-select>
                </label>
              </div>
              <div class="ops-line">
                <span class="sub">工序</span>
                <div class="flow">
                  <template v-for="(op, i) in prodOps"><span v-if="i" :key="'a' + i" class="arrow">›</span><span :key="'p' + i" class="chip c-b">{{ op.operation_name }}</span></template>
                  <span v-if="!prodOps.length" class="sub">无车间工序</span>
                  <template v-if="shipOps.length"><span class="sub ship-label">发货时再做：</span><span v-for="(op, i) in shipOps" :key="'s' + i" class="chip c-g">{{ op.operation_name }}{{ op.packaging_scheme_name ? `（${op.packaging_scheme_name}）` : '' }}</span></template>
                </div>
              </div>
            </template>
          </div>

          <div class="card">
            <h2>加工 / 焊接图纸（选填）</h2>
            <p v-if="semiFinished" class="drawing-tip">半成品备货建议同步上传加工/焊接图纸，下达后车间焊接和小程序可直接按图施工</p>
            <work-order-drawing-files v-model="drawings" :disabled="!!saving" />
          </div>

          <div class="card" v-if="preview">
            <h2>料够不够 <small>按 {{ form.planned_qty }} 台、分工序算；不够只提醒，可以照样下达</small></h2>
            <div v-if="preview.bom_selection_error" class="empty">请先选择包含用料的 BOM，再核对齐套情况</div>
            <div v-else-if="!preview.kitting.length" class="empty">没有车间工序或 BOM，算不了齐套</div>
            <div v-else class="kit-grid">
              <div v-for="k in preview.kitting" :key="k.operation_key" :class="['kit', { short: k.status === 'short' }]">
                <h3>{{ k.operation_name }} <span :class="k.status === 'short' ? 'warn' : (k.status === 'ready' ? 'ok' : 'sub')">{{ k.status === 'short' ? `缺 ${k.shortage_count} 项` : (k.status === 'ready' ? '齐套' : '不领料') }}</span></h3>
                <div v-for="m in k.materials" :key="m.component_item_id" class="row">
                  <span>{{ m.component_item_name }}</span>
                  <b v-if="!m.participates_in_kitting" class="sub">辅料</b>
                  <b v-else :class="{ warn: m.shortage_qty > 0 }">{{ qty(m.covered_qty) }} / {{ qty(m.required_qty) }} {{ m.unit_name || '' }}</b>
                </div>
              </div>
            </div>
            <p v-if="shortText" class="warn short-line">{{ shortText }}</p>
          </div>

          <div class="card">
            <h2>序列号 <small>下达时生成，可打印标签贴在设备上</small></h2>
            <span class="sub">保存并下达后按设备生成 {{ form.planned_qty }} 个序列号（前缀按物料设置，没有设置用 SN）。</span>
          </div>
        </div>

        <div>
          <div class="card">
            <h2>预计</h2>
            <div class="kv"><span>标准工时</span><b>{{ preview ? (preview.standard_minutes_per_unit === null || preview.standard_minutes_per_unit === undefined ? '未设' : `每台设备 ${Number((preview.standard_minutes_per_unit / 60).toFixed(2))} 小时`) : '-' }}</b></div>
            <div class="kv" v-if="$can('inventory.amount.view') && preview && preview.estimated_material_cost_per_unit !== null && preview.estimated_material_cost_per_unit !== undefined"><span>预计材料成本</span><b>{{ money(preview.estimated_material_cost_per_unit) }} / 台</b></div>
            <div class="kv"><span>当前库存</span><b>{{ preview ? `${qty(preview.item.stock_qty)} ${preview.item.unit_name || ''}` : '-' }}</b></div>
          </div>
        </div>
      </div>
    </div>
  </section>
</template>

<script>
import salesRulesMixin from '@/components/sales/salesRulesMixin'
import { searchProductionOptions, previewWorkOrder, createWorkOrder } from '../../../api/erp/production'
import PagedRecordSelect from '@/components/common/PagedRecordSelect.vue'
import WorkOrderDrawingFiles from './WorkOrderDrawingFiles.vue'
import { safeUuid } from '@/utils/id'
import ProductionPersonSelect from './ProductionPersonSelect.vue'
import { qty, money, bomLabel, errorText, CREATABLE_STOCK_REASONS } from './mfg-helpers'

const day = offset => { const d = new Date(); d.setDate(d.getDate() + offset); return d.toISOString().slice(0, 10) }

export default {
  mixins: [salesRulesMixin],
  name: 'WorkOrderForm',
  components: { PagedRecordSelect, WorkOrderDrawingFiles, ProductionPersonSelect },
  data: () => ({
    clientCommandId: safeUuid(),
    drawings: [],
    form: { item_id: null, planned_qty: 1, stock_reason: 'alert', planned_start_date: day(0), planned_finish_date: day(7), owner_legacy_id: null, warehouse_id: null, bom_id: null, routing_id: null, remark: '', priority: 3 },
    selectedItemRows: [], preview: null, previewLoading: false, previewCurrent: false, saving: '', timer: null, previewSeq: 0
  }),
  computed: {
    stockReasons() {
      return this.preview?.creatable_stock_reason_options || CREATABLE_STOCK_REASONS
    },
    semiFinished() {
      // 部分工单预览只返回规格，物料类型可从同一条选择记录读取。
      const selected = this.selectedItemRows.find(row => Number(row.id) === Number(this.form.item_id))
      return (this.preview?.item?.item_type || selected?.item_type) === 'semi_finished'
    },
    stockIntent() { return `${Number(this.form.item_id)}:${Number(this.form.planned_qty)}` },
    canPublish() { return this.$can('production.work_order.publish') },
    blockHint() {
      if (!this.previewCurrent || !this.preview) return ''
      if (this.preview.bom_selection_error) return this.preview.bom_selection_error
      const reasons = this.preview.block_reasons || []
      return reasons.length ? `暂不能下达，可先保存为计划。${reasons.join('；')}` : ''
    },
    prodOps() { return this.preview ? this.preview.operations.filter(o => o.execution_context === 'production') : [] },
    shipOps() { return this.preview ? this.preview.operations.filter(o => o.execution_context !== 'production') : [] },
    shortText() {
      if (!this.preview) return ''
      const list = []
      this.preview.kitting.forEach(k => k.materials.forEach(m => { if (m.shortage_qty > 0) list.push(`${m.component_item_name}缺 ${qty(m.shortage_qty)}${m.unit_name || ''}`) }))
      return list.length ? list.join('、') + '，请采购跟进。' : ''
    }
  },
  watch: {
    // 同一表单的超时、断网或回显失败都要带原键重试，其他参数变更交给服务端核对。
    stockIntent() { this.clientCommandId = safeUuid() }
  },
  beforeDestroy() { clearTimeout(this.timer) },
  methods: {
    qty, money, bomLabel,
    back() { this.$router.push('/production/work-orders') },
    requestProductionItems(params = {}) { return searchProductionOptions('items', { per_page: 10, ...params }) },
    onItem(itemId, rows = []) {
      if (this.drawings.length && this.selectedItemRows.length && Number(this.selectedItemRows[0].id) !== Number(itemId)) {
        this.$message.warning('产品已变更，请核对所选图纸是否仍然适用。')
      }
      this.selectedItemRows = rows
      clearTimeout(this.timer)
      this.previewSeq++
      this.previewLoading = false
      this.previewCurrent = false
      this.form.bom_id = null
      this.form.routing_id = null
      this.preview = null
      if (itemId) this.loadPreview(true)
    },
    schedulePreview() {
      clearTimeout(this.timer)
      // 变更参数时立即作废旧预览，避免防抖期间的迟到响应或新请求失败后仍按旧原因阻止下达。
      this.previewSeq++
      this.previewCurrent = false
      if (this.form.item_id) this.timer = setTimeout(() => this.loadPreview(!this.preview), 300)
    },
    async loadPreview(pickDefaults) {
      const seq = ++this.previewSeq
      this.previewLoading = true
      try {
        const params = { item_id: this.form.item_id, planned_qty: this.form.planned_qty || 1 }
        if (this.form.bom_id) params.bom_id = this.form.bom_id
        if (this.form.routing_id) params.routing_id = this.form.routing_id
        const { data } = await previewWorkOrder(params)
        if (seq !== this.previewSeq) return
        this.preview = data.data
        this.previewCurrent = true
        if (this.preview.bom_selection_error && this.form.bom_id === params.bom_id) this.form.bom_id = null
        if (pickDefaults) {
          this.form.bom_id = this.preview.bom ? (this.preview.bom.bom_id || this.preview.bom.id) : null
          this.form.routing_id = this.preview.routing ? this.preview.routing.id : null
          if (!this.form.warehouse_id && this.preview.item.default_warehouse_id) this.form.warehouse_id = this.preview.item.default_warehouse_id
        }
      } catch (e) {
        if (seq === this.previewSeq) this.$message.error(errorText(e, '预览失败'))
      } finally {
        if (seq === this.previewSeq) this.previewLoading = false
      }
    },
    async submit(release) {
      if (this.saving) return
      if (!this.$refs.owner.validateOwner()) return
      const f = this.form
      if (!f.item_id) return this.$message.warning('请选择产品')
      if (this.previewCurrent && this.preview?.bom_selection_error && !f.bom_id) return this.$message.warning(this.preview.bom_selection_error)
      if (!f.planned_qty || f.planned_qty <= 0) return this.$message.warning('请填写数量')
      if (!f.planned_start_date || !f.planned_finish_date) return this.$message.warning('请填写计划开工和要求完工')
      if (f.planned_finish_date < f.planned_start_date) return this.$message.warning('要求完工不能早于计划开工')
      if (release && this.blockHint) return this.$message.warning(this.blockHint)
      // 提交后迟到的预览不能重选默认版本或仓库，否则原样重试也会撞上参数冲突。
      clearTimeout(this.timer)
      this.previewSeq++
      this.previewLoading = false
      let payload = { ...f, client_command_id: this.clientCommandId, release }
      Object.keys(payload).forEach(k => { if (payload[k] === null || payload[k] === '') delete payload[k] })
      if (this.drawings.length) {
        const formData = new FormData()
        Object.entries(payload).forEach(([key, value]) => {
          if (value !== undefined) formData.append(key, key === 'release' ? Number(release) : value)
        })
        this.drawings.forEach(file => formData.append('drawings[]', file))
        payload = formData
      }
      this.saving = release ? 'release' : 'plan'
      try {
        const { data } = await createWorkOrder(payload)
        this.$message.success(data.message || '备货工单已保存')
        this.$router.replace(`/production/work-orders/${data.data.id}`)
      } catch (e) {
        if (!e.response || e.response.status >= 500) {
          this.$message.warning('暂未收到建单结果，请保留原参数，点击原保存按钮重试，系统会找回已创建的工单。')
        } else this.$message.error(errorText(e, '保存失败'))
      } finally {
        this.saving = ''
      }
    }
  }
}
</script>

<style scoped src="./mfg-v2.css"></style>
<style scoped>
.block-hint {
  margin-top: 10px;
  color: #fde68a;
  font-size: 13px;
  line-height: 1.6;
  overflow-wrap: anywhere;
}
.mfg-body,
.mfg-hrow,
.mfg-hrow > *,
.mfg-grid,
.mfg-grid > *,
.card,
.f-grid,
.f-grid > * {
  box-sizing: border-box;
  min-width: 0;
}
.drawing-tip {
  margin: 0 0 10px;
  padding: 8px 12px;
  border-radius: 6px;
  background: #fffbeb;
  color: #92400e;
  font-size: 13px;
  line-height: 1.6;
  overflow-wrap: anywhere;
}
.f-grid { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 14px 16px; }
.f-grid label > span,
.reason-field > span,
.owner-field > span {
  display: block;
  color: #5b6780;
  font-size: 12px;
  margin-bottom: 6px;
}
.f-grid .req:before { content: '*'; color: #d92d20; margin-right: 3px; }
.f-grid .span2 { grid-column: span 2; }
.f-grid .span4 { grid-column: 1 / -1; }
@media (min-width: 1181px) {
  .product-field { grid-column: span 3; }
  .owner-field,
  .warehouse-field { grid-column: span 2; }
}
.reason-field .el-radio-group {
  display: flex;
  flex-wrap: wrap;
  width: 100%;
  min-width: 0;
  box-sizing: border-box;
}
.reason-field .el-radio-button {
  flex: 1 0 62px;
  min-width: 0;
}
.reason-field ::v-deep .el-radio-button__inner {
  width: 100%;
  box-sizing: border-box;
  padding: 10px 4px;
  white-space: normal;
  overflow-wrap: anywhere;
}
.f-grid .el-select, .f-grid .el-date-editor, .f-grid .el-input-number { width: 100%; }
.ops-line { display: flex; gap: 12px; align-items: center; margin-top: 14px; flex-wrap: wrap; }
.ship-label { margin-left: 12px; }
.flow,
.kit,
.kit .row > * {
  min-width: 0;
  overflow-wrap: anywhere;
}
.flow .chip,
.kit .row b {
  white-space: normal;
}
.short-line { margin: 10px 0 0; font-size: 12px; }
@media (max-width: 1180px) {
  .mfg-hrow { flex-wrap: wrap; }
  .f-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
}
@media (max-width: 780px) {
  .f-grid { grid-template-columns: minmax(0, 1fr); }
  .f-grid .span2, .f-grid .span4 { grid-column: auto; }
}
</style>
