<template>
  <div class="bom-expand-page">
    <!-- 页面全局头部卡片：白底圆角独立卡片 (100% 对齐主数据中心 / SkuList.vue 风格) -->
    <header class="page-head">
      <div class="head-left">
        <span class="head-icon"><i class="el-icon-cpu" /></span>
        <div class="head-title-wrap">
          <div class="title-row">
            <h1 class="page-title">BOM 展开与用料算量</h1>
            <el-tag size="small" type="success" effect="plain" class="head-tag total-tag">
              虚拟仿真试算
            </el-tag>
          </div>
        </div>
      </div>
      <div class="head-actions">
        <el-button size="small" icon="el-icon-back" class="btn-default" @click="$router.push('/bom/boms')">
          返回 BOM 管理
        </el-button>
        <el-button v-if="$can(['bom.expand', 'bom.manage.view'])" size="small" type="success" icon="el-icon-cpu" class="btn-theme-create" :loading="expanding" @click="expand">
          执行用料算量
        </el-button>
      </div>
    </header>

    <!-- 全局统一页面业务提示条 -->
    <div class="erp-page-tip">
      <i class="el-icon-info" />
      <span>BOM 展开仅执行多级用料需求与库存可用性仿真推算，不扣减实际账面库存，不生成采购需求或生产工单。</span>
    </div>

    <!-- 算量参数配置卡片 -->
    <section class="table-container-card config-card">
      <div class="config-header">
        <div class="section-title">
          <h3><i class="el-icon-setting" /> 算量对象与数量配置</h3>
        </div>
        <div class="mode-select-wrap">
          <el-radio-group v-model="mode" size="small" class="mode-radio-group">
            <el-radio-button label="bom">按 BOM 方案</el-radio-button>
            <el-radio-button label="sku">按 SKU 规格</el-radio-button>
            <el-radio-button label="item">按产出物料</el-radio-button>
          </el-radio-group>
        </div>
      </div>

      <div class="expand-form-grid">
        <div class="form-field-group">
          <label class="field-label">BOM 方案版本</label>
          <paged-record-select
            v-model="form.bom_id"
            clearable
            size="small"
            :disabled="mode !== 'bom'"
            placeholder="请选择 BOM 方案版本"
            class="full-width"
           :request="requestBoms" title="选择BOM方案" :label="bomLabel" :columns="bomColumns" />
        </div>

        <div class="form-field-group">
          <label class="field-label">目标 SKU</label>
          <paged-record-select
            v-model="form.sku_id"
            clearable
            size="small"
            :disabled="mode !== 'sku'"
            placeholder="请选择关联 SKU"
            class="full-width"
           entity="skus" title="选择SKU" category-type="product" />
        </div>

        <div class="form-field-group">
          <label class="field-label">目标产出物料</label>
          <div class="picked-item-box" :class="{ disabled: mode !== 'item' }">
            <span class="picked-name" :title="outputItemLabel">{{ outputItemLabel }}</span>
            <el-button
              :disabled="mode !== 'item'"
              size="mini"
              type="success"
              plain
              class="btn-pick"
              @click="openPicker"
            >
              选择物料
            </el-button>
          </div>
        </div>

        <div class="form-field-group">
          <label class="field-label">计划生产数量</label>
          <el-input-number
            v-model="form.planned_qty"
            size="small"
            :min="0.0001"
            :precision="4"
            controls-position="right"
            class="full-width"
          />
        </div>

      </div>
    </section>

    <!-- 算量计算结果区域 -->
    <section v-if="result" class="table-container-card result-container-card">
      <div class="section-title">
        <h3><i class="el-icon-data-analysis" /> 用料需求与库存对比推算结果</h3>
      </div>

      <!-- 5 维概览指标卡片 -->
      <section class="metric-overview-grid metric-five-cols">
        <div class="metric-card metric-lines">
          <div class="metric-icon-box"><i class="el-icon-document" /></div>
          <div class="metric-info">
            <span class="metric-label">需求物料项数</span>
            <strong class="metric-val code-mono">{{ materialMetrics.required }}</strong>
          </div>
        </div>

        <div class="metric-card metric-tree">
          <div class="metric-icon-box"><i class="el-icon-share" /></div>
          <div class="metric-info">
            <span class="metric-label">多级节点总数</span>
            <strong class="metric-val code-mono">{{ (result.tree_lines || []).length }}</strong>
          </div>
        </div>

        <div class="metric-card metric-demand">
          <div class="metric-icon-box"><i class="el-icon-box" /></div>
          <div class="metric-info">
            <span class="metric-label">库存充足物料项数</span>
            <strong class="metric-val code-mono">{{ materialMetrics.sufficient }}</strong>
          </div>
        </div>

        <div class="metric-card metric-avail">
          <div class="metric-icon-box"><i class="el-icon-circle-check" /></div>
          <div class="metric-info">
            <span class="metric-label">物料项齐套率</span>
            <strong class="metric-val code-mono">{{ materialMetrics.kittingRate }}</strong>
          </div>
        </div>

        <div class="metric-card metric-shortage" :class="{ has_shortage: materialMetrics.shortage > 0 }">
          <div class="metric-icon-box"><i class="el-icon-warning-outline" /></div>
          <div class="metric-info">
            <span class="metric-label">缺料物料项数</span>
            <strong class="metric-val code-mono">{{ materialMetrics.shortage }}</strong>
          </div>
        </div>
      </section>

      <!-- 结果明细标签页 -->
      <el-tabs v-model="activeTab" type="card" class="expand-tabs">
        <el-tab-pane label="物料汇总清单" name="summary">
          <el-table :data="result.lines" border size="small" max-height="480" class="result-table erp-page-table">
            <el-table-column fixed="left" label="物料名称 / 编码" width="184">
              <template slot-scope="{ row }">
                <strong class="item-name">{{ row.component_item_name }}</strong>
                <span class="item-code-chip">{{ row.component_item_code }}</span>
              </template>
            </el-table-column>
            <el-table-column prop="demand_qty" label="汇总需求" width="105" align="right">
              <template slot-scope="{ row }">
                <span class="code-mono fw-bold">{{ row.demand_qty }}</span> {{ row.unit_name }}
                <div v-if="row.item_line_count > 1" class="material-note">同料共需 {{ row.item_total_demand_qty }}</div>
              </template>
            </el-table-column>
            <el-table-column label="缺口数量" width="112" align="right">
              <template slot-scope="{ row }">
                <span v-if="row.shortage_qty > 0" class="shortage-badge">
                  -{{ row.shortage_qty }}
                </span>
                <span v-else-if="row.item_shortage_qty > 0" class="status-pill warning">本行可覆盖</span>
                <span v-else class="status-pill enabled">足额</span>
                <div v-if="row.item_shortage_qty > 0 && (row.item_line_count > 1 || row.shortage_qty <= 0)" class="material-note">同料总缺 {{ row.item_shortage_qty }}</div>
              </template>
            </el-table-column>
            <el-table-column label="来源路径" min-width="192" class-name="source-path">
              <template slot-scope="{ row }">{{ (row.paths || []).join('；') || '-' }}</template>
            </el-table-column>
            <el-table-column prop="quantity_available" label="可用库存" width="95" align="right">
              <template slot-scope="{ row }">
                <span class="code-mono text-success">{{ row.quantity_available }}</span>
              </template>
            </el-table-column>
            <el-table-column prop="quantity_on_hand" label="账面库存" width="95" align="right" class-name="code-mono text-muted" />
            <el-table-column prop="quantity_locked" label="锁定库存" width="95" align="right" class-name="code-mono text-muted" />
            <el-table-column label="下料要求" min-width="152">
              <template slot-scope="{ row }">{{ cutRequirement(row, true) }}</template>
            </el-table-column>
            <el-table-column prop="planned_qty" label="计划数量" width="95" align="right" class-name="code-mono" />
          </el-table>
        </el-tab-pane>

        <el-tab-pane lazy label="多级展开路径明细" name="paths">
          <el-table :data="result.tree_lines || []" border size="small" max-height="480" class="result-table erp-page-table">
            <el-table-column fixed="left" label="物料名称 / 编码" width="184">
              <template slot-scope="{ row }">
                <strong class="item-name">{{ row.component_item_name }}</strong>
                <span class="item-code-chip">{{ row.component_item_code }}</span>
              </template>
            </el-table-column>
            <el-table-column prop="demand_qty" label="本路径需求" width="110" align="right">
              <template slot-scope="{ row }">
                <strong class="code-mono text-success">{{ row.demand_qty }}</strong> {{ row.unit_name }}
              </template>
            </el-table-column>
            <el-table-column prop="path" label="来源路径" min-width="220" class-name="source-path" />
            <el-table-column prop="level" label="层级" width="70" align="center">
              <template slot-scope="{ row }">
                <span class="level-tag">L{{ row.level }}</span>
              </template>
            </el-table-column>
            <el-table-column prop="parent_bom_no" label="父级BOM" width="145" />
            <el-table-column prop="child_bom_no" label="子级BOM" width="145">
              <template slot-scope="{ row }">{{ row.child_bom_no || '-' }}</template>
            </el-table-column>
            <el-table-column label="下料要求" min-width="160">
              <template slot-scope="{ row }">{{ cutRequirement(row, false) }}</template>
            </el-table-column>
            <el-table-column prop="unit_qty" label="单位用量" width="90" align="right" class-name="code-mono" />
            <el-table-column prop="loss_rate" label="损耗率(%)" width="95" align="right" class-name="code-mono" />
            <el-table-column prop="fixed_qty" label="固定用量" width="90" align="right" class-name="code-mono" />
            <el-table-column label="叶子节点" width="85" align="center">
              <template slot-scope="{ row }">
                <span class="status-pill" :class="row.is_leaf ? 'enabled' : 'disabled'">
                  {{ row.is_leaf ? '是' : '否' }}
                </span>
              </template>
            </el-table-column>
          </el-table>
        </el-tab-pane>
      </el-tabs>

      <!-- 智能缺料建议与操作提示卡片 -->
      <div class="suggestion-card">
        <div class="suggestion-header">
          <i class="el-icon-magic-stick" />
          <h4>算量分析与备料建议（仅供参考，不自动生成业务单据）</h4>
        </div>
        <div v-if="!result.suggestions || !result.suggestions.length" class="empty-suggestion">
          <i class="el-icon-circle-check text-success" /> 当前无物料缺口，现有可用库存完全满足计划生产用量要求。
        </div>
        <div v-else class="suggestion-list">
          <div v-for="(s, i) in result.suggestions" :key="i" class="suggestion-item">
            <i class="el-icon-warning text-warning" />
            <span>{{ s.message }}</span>
          </div>
        </div>
      </div>
    </section>

    <bom-item-picker
      master-data
      can-edit
      :picker="picker"
      :current-single-picked-item-id="form.output_item_id"
      @select="selectItem"
    />
  </div>
</template>

<script>
import PagedRecordSelect from '@/components/common/PagedRecordSelect.vue'
import BomItemPicker, { createBomItemPicker } from '@/components/bom/BomItemPicker.vue'
import { listBoms, expandBom } from '@/api/erp/bom'
import { cuttingQuantityBasis, totalLengthMetres } from '@/utils/cutting-quantity.mjs'

export default {
  components: { PagedRecordSelect, BomItemPicker },
  name: 'BomExpand',
  data: () => ({
    mode: 'bom',
    expanding: false,
    form: { bom_id: null, sku_id: null, output_item_id: null, planned_qty: 1 },
    outputItem: null,
    bomColumns: [{ prop: 'bom_no', label: 'BOM编码' }, { prop: 'bom_name', label: 'BOM名称' }, { prop: 'version', label: '版本' }],
    result: null,
    activeTab: 'summary',
    picker: createBomItemPicker('output')
  }),
  computed: {
    materialMetrics() {
      const items = new Map()
      const lines = (this.result && this.result.lines) || []
      lines.forEach((line, index) => {
        const key = line.component_item_id ? `item:${line.component_item_id}` : `line:${index}`
        const item = items.get(key) || { demand: 0, shortage: 0, itemShortage: null }
        item.demand += Number(line.demand_qty) || 0
        item.shortage += Number(line.shortage_qty) || 0
        if (line.item_shortage_qty != null) item.itemShortage = Number(line.item_shortage_qty)
        items.set(key, item)
      })
      const requiredItems = Array.from(items.values()).filter(item => item.demand > 0)
      const required = requiredItems.length
      const shortage = requiredItems.filter(item => (item.itemShortage ?? item.shortage) > 0).length
      const sufficient = required - shortage
      return { required, shortage, sufficient, kittingRate: required ? `${Number((sufficient / required * 100).toFixed(2))}%` : '—' }
    },
    outputItemLabel() {
      return this.outputItem ? `${this.outputItem.item_code} / ${this.outputItem.item_name}` : '请选择物料'
    }
  },
  async created() {
    this.form.bom_id = this.$route.query.bom_id ? Number(this.$route.query.bom_id) : null
    this.form.planned_qty = this.$route.query.planned_qty ? Number(this.$route.query.planned_qty) : this.form.planned_qty
    if (this.form.bom_id) this.mode = 'bom'
    if (this.form.bom_id) this.expand()
  },
  methods: {
    requestBoms(params) { return listBoms({ ...params, for_expansion: 1 }) },
    bomLabel(row) { return [row.bom_no, row.bom_name, row.version].filter(Boolean).join(' / ') },
    cutRequirement(row, aggregate) {
      if (cuttingQuantityBasis(row) === 'total_length') {
        const length = totalLengthMetres(aggregate ? row.required_total_length_mm : (row.total_length_mm ?? row.cutting_quantity_snapshot?.total_length_mm))
        return length ? `${aggregate ? '所需总用量' : '每份总用量'} ${length} m` : '总用量未提供'
      }
      if (row.cut_length_mm === null || row.cut_length_mm === undefined) return '无需下料'
      const pieces = aggregate ? row.required_piece_qty : row.piece_qty
      const dimensions = [row.cut_length_mm, row.cut_width_mm, row.cut_thickness_mm]
        .filter(value => value != null)
        .map(value => Number(value).toLocaleString('zh-CN'))
        .join(' × ')
      return `${dimensions} mm × ${Number(pieces).toLocaleString('zh-CN')}${row.cut_width_mm != null ? '件' : '段'}`
    },
    requestPayload() {
      return {
        bom_id: this.mode === 'bom' ? this.form.bom_id : null,
        sku_id: this.mode === 'sku' ? this.form.sku_id : null,
        output_item_id: this.mode === 'item' ? this.form.output_item_id : null,
        planned_qty: this.form.planned_qty
      }
    },
    async expand() {
      if (this.expanding || !this.$can(['bom.expand', 'bom.manage.view'])) return
      const payload = this.requestPayload()
      if (!payload.bom_id && !payload.sku_id && !payload.output_item_id) {
        return this.$message.error('请选择需要展开算量的 BOM 方案、SKU 或产出物料')
      }
      this.expanding = true
      try {
        const { data } = await expandBom(payload)
        this.result = data
        this.activeTab = 'summary'
        this.$message.success('BOM 展开计算完成，库存未被修改')
      } catch (error) {
        this.$message.error(error.userMessage || 'BOM 展开算量失败')
      } finally {
        this.expanding = false
      }
    },
    openPicker() {
      if (this.mode !== 'item') return
      Object.assign(this.picker, { visible: true, page: 1, rows: [], total: 0 })
    },
    selectItem(row) {
      this.outputItem = row
      this.form.output_item_id = row.id
      this.picker.visible = false
    }
  }
}
</script>

<style scoped>
.expand-tabs ::v-deep .el-tabs__item.is-active,
.expand-tabs ::v-deep .el-tabs__item:hover {
  color: #008b4b;
}
.expand-tabs ::v-deep .el-tabs__item:focus.is-active.is-focus:not(:active) {
  box-shadow: 0 0 2px 2px #008b4b inset;
}
.expand-tabs ::v-deep .el-tabs__active-bar {
  background-color: #008b4b;
}
.bom-expand-page {
  padding: 16px 20px 24px;
  background: #f8fafc;
  min-height: calc(100vh - 54px);
  min-width: 0;
  max-width: 100%;
  box-sizing: border-box;
}

/* 顶部标头卡片 (100% 对齐主数据中心 / SkuList.vue 风格) */
.page-head {
  display: flex;
  flex-wrap: wrap;
  gap: 12px;
  justify-content: space-between;
  align-items: center;
  background: #ffffff;
  padding: 16px 20px;
  border-radius: 8px;
  box-shadow: 0 1px 3px rgba(0, 0, 0, 0.05);
  margin-bottom: 12px;
}
.head-left {
  display: flex;
  min-width: 0;
  align-items: center;
  gap: 12px;
}
.head-icon {
  width: 40px;
  height: 40px;
  background: linear-gradient(135deg, #e8f5e9 0%, #c8e6c9 100%);
  color: #008b4b;
  border-radius: 8px;
  display: flex;
  align-items: center;
  justify-content: center;
  font-size: 22px;
  flex-shrink: 0;
}
.head-title-wrap {
  display: flex;
  flex-direction: column;
}
.title-row {
  display: flex;
  align-items: center;
  gap: 10px;
  flex-wrap: wrap;
}
.page-title {
  margin: 0;
  font-size: 18px;
  font-weight: 700;
  color: #1e293b;
  line-height: 1.2;
}
.head-tag {
  font-size: 12px;
  border-radius: 4px;
  height: 24px;
  line-height: 22px;
  padding: 0 8px;
}
.total-tag {
  background: #f0fdf4 !important;
  border-color: #bbf7d0 !important;
  color: #008b4b !important;
  font-weight: 600;
}
.head-actions {
  display: flex;
  flex-wrap: wrap;
  min-width: 0;
  align-items: center;
  gap: 10px;
}
.btn-default {
  background: #ffffff !important;
  border: 1px solid #dcdfe6 !important;
  color: #374151 !important;
}
.btn-default:hover {
  color: #008b4b !important;
  border-color: #bbf7d0 !important;
  background: #f0fdf4 !important;
}
.btn-theme-create {
  background: #008b4b !important;
  border-color: #008b4b !important;
  color: #ffffff !important;
}
.btn-theme-create:hover {
  background: #00763f !important;
  border-color: #00763f !important;
}

/* 全局统一提示条 */
.erp-page-tip {
  display: flex;
  align-items: center;
  gap: 8px;
  background: #f0fdf4;
  border: 1px solid #bbf7d0;
  color: #008b4b;
  padding: 10px 14px;
  border-radius: 6px;
  font-size: 13px;
  margin-bottom: 14px;
}
.erp-page-tip i {
  font-size: 15px;
  flex-shrink: 0;
}

/* 白底卡片容器 */
.table-container-card {
  min-width: 0;
  max-width: 100%;
  box-sizing: border-box;
  background: #ffffff;
  border-radius: 8px;
  padding: 16px 20px;
  box-shadow: 0 1px 3px rgba(0, 0, 0, 0.05);
  border: 1px solid #e2e8f0;
  margin-bottom: 14px;
}
.config-header {
  display: flex;
  justify-content: space-between;
  align-items: center;
  border-bottom: 1px solid #f1f5f9;
  padding-bottom: 14px;
  margin-bottom: 16px;
  flex-wrap: wrap;
  gap: 12px;
}
.section-title h3 {
  margin: 0;
  font-size: 15px;
  font-weight: 700;
  color: #1e293b;
  display: flex;
  align-items: center;
  gap: 6px;
}
.section-title h3 i {
  color: #008b4b;
}

.mode-radio-group ::v-deep .el-radio-button__orig-radio:checked + .el-radio-button__inner {
  background-color: #008b4b;
  border-color: #008b4b;
  box-shadow: -1px 0 0 0 #008b4b;
}

/* 参数表单栅格 */
.expand-form-grid {
  display: grid;
  grid-template-columns: repeat(4, minmax(0, 1fr));
  gap: 14px;
  align-items: end;
}
.form-field-group {
  min-width: 0;
  display: flex;
  flex-direction: column;
  gap: 6px;
}
.field-label {
  font-size: 13px;
  font-weight: 500;
  color: #475569;
}
.full-width {
  width: 100%;
}
.picked-item-box {
  height: 32px;
  display: flex;
  justify-content: space-between;
  align-items: center;
  border: 1px solid #dcdfe6;
  border-radius: 4px;
  padding: 0 8px;
  background: #ffffff;
  box-sizing: border-box;
}
.picked-item-box.disabled {
  background: #f8fafc;
  border-color: #e2e8f0;
}
.picked-name {
  font-size: 13px;
  color: #1e293b;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
.picked-item-box.disabled .picked-name {
  color: #94a3b8;
}
.btn-pick {
  flex-shrink: 0;
}

/* 5 维概览指标卡片 */
.metric-overview-grid {
  display: grid;
  grid-template-columns: repeat(5, minmax(0, 1fr));
  gap: 14px;
  margin: 16px 0;
}
.metric-card {
  min-width: 0;
  box-sizing: border-box;
  background: #ffffff;
  border-radius: 8px;
  padding: 14px 18px;
  display: flex;
  align-items: center;
  gap: 14px;
  border: 1px solid #e2e8f0;
  box-shadow: 0 1px 3px rgba(0, 0, 0, 0.04);
}
.metric-icon-box {
  width: 44px;
  height: 44px;
  border-radius: 8px;
  display: flex;
  align-items: center;
  justify-content: center;
  font-size: 22px;
  flex-shrink: 0;
}
.metric-lines .metric-icon-box {
  background: #f1f5f9;
  color: #475569;
}
.metric-tree .metric-icon-box {
  background: #f0fdf4;
  color: #008b4b;
}
.metric-demand .metric-icon-box {
  background: #e8f5e9;
  color: #008b4b;
}
.metric-avail .metric-icon-box {
  background: #dcfce7;
  color: #16a34a;
}
.metric-shortage .metric-icon-box {
  background: #f1f5f9;
  color: #64748b;
}
.metric-shortage.has_shortage .metric-icon-box {
  background: #fef2f2;
  color: #ef4444;
}

.metric-info {
  min-width: 0;
  overflow-wrap: anywhere;
  display: flex;
  flex-direction: column;
  gap: 2px;
}
.metric-label {
  font-size: 13px;
  color: #64748b;
}
.metric-val {
  font-size: 22px;
  font-weight: 700;
  color: #1e293b;
  line-height: 1.2;
}
.has_shortage .metric-val {
  color: #ef4444;
}
.code-mono {
  font-family: Consolas, Monaco, "Courier New", monospace;
}
.fw-bold {
  font-weight: 700;
}

/* 结果明细表格 */
.expand-tabs,
.result-table {
  min-width: 0;
  width: 100%;
  box-sizing: border-box;
}
.result-table ::v-deep .el-table__body-wrapper {
  overscroll-behavior-x: contain;
}
.result-table ::v-deep .source-path .cell {
  white-space: normal;
  word-break: normal;
  overflow-wrap: anywhere;
}
.result-table ::v-deep th {
  background: #f8fafc !important;
  color: #334155 !important;
  font-weight: 600;
  font-size: 13px;
}
.item-name {
  display: block;
  overflow-wrap: anywhere;
  margin-bottom: 4px;
}
.item-code-chip,
.shortage-badge {
  max-width: 100%;
  box-sizing: border-box;
  overflow-wrap: anywhere;
}
.item-code-chip {
  display: inline-block;
  padding: 2px 8px;
  background: #f1f5f9;
  color: #0f172a;
  border-radius: 4px;
  font-family: Consolas, Monaco, monospace;
  font-size: 12px;
  font-weight: 600;
  border: 1px solid #e2e8f0;
}
.text-muted {
  color: #94a3b8;
}
.material-note {
  margin-top: 3px;
  color: #94a3b8;
  font-size: 11px;
  line-height: 1.4;
  overflow-wrap: anywhere;
}
.text-success {
  color: #008b4b;
  font-weight: 600;
}
.shortage-badge {
  display: inline-block;
  padding: 2px 8px;
  background: #fef2f2;
  color: #ef4444;
  border: 1px solid #fecaca;
  border-radius: 12px;
  font-weight: 700;
  font-family: Consolas, monospace;
}
.status-pill {
  display: inline-block;
  padding: 2px 8px;
  border-radius: 12px;
  font-size: 12px;
  font-weight: 500;
}
.status-pill.enabled {
  background: #f0fdf4;
  color: #008b4b;
  border: 1px solid #bbf7d0;
}
.status-pill.disabled {
  background: #f1f5f9;
  color: #94a3b8;
  border: 1px solid #e2e8f0;
}
.status-pill.warning {
  background: #fffbeb;
  color: #b45309;
  border: 1px solid #fde68a;
}
.level-tag {
  display: inline-block;
  padding: 1px 6px;
  background: #f0fdf4;
  color: #008b4b;
  border-radius: 3px;
  font-family: Consolas, monospace;
  font-size: 12px;
  font-weight: 600;
}

/* 建议卡片 */
.suggestion-card {
  margin-top: 16px;
  padding: 14px 18px;
  background: #fffbeb;
  border: 1px solid #fde68a;
  border-radius: 8px;
}
.suggestion-header {
  display: flex;
  align-items: center;
  gap: 8px;
  margin-bottom: 8px;
  color: #b45309;
}
.suggestion-header h4 {
  margin: 0;
  font-size: 14px;
  font-weight: 700;
}
.empty-suggestion {
  font-size: 13px;
  color: #047857;
  display: flex;
  align-items: center;
  gap: 6px;
}
.suggestion-list {
  display: flex;
  flex-direction: column;
  gap: 6px;
}
.suggestion-item {
  display: flex;
  align-items: center;
  gap: 8px;
  min-width: 0;
  overflow-wrap: anywhere;
  font-size: 13px;
  color: #92400e;
}
.text-warning {
  color: #d97706;
}

/* 响应式断点 */
@media (max-width: 1380px) {
  .expand-form-grid {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
  .metric-overview-grid {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
}
@media (max-width: 768px) {
  .bom-expand-page {
    padding: 12px;
  }
  .page-head {
    flex-direction: column;
    align-items: flex-start;
    gap: 12px;
  }
  .head-actions {
    width: 100%;
    justify-content: flex-end;
  }
  .expand-form-grid {
    grid-template-columns: minmax(0, 1fr);
  }
  .metric-overview-grid {
    grid-template-columns: minmax(0, 1fr);
  }
}
</style>
