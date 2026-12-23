<template>
  <section class="production-page routing-editor" :class="{ 'routing-editor--embedded': embedded }" v-loading="loading">
    <!-- 顶部统一标头 (.page-head) -->
    <header class="page-head">
      <div class="head-left">
        <span class="head-icon"><i class="el-icon-guide" /></span>
        <div class="head-title-wrap">
          <div class="title-row">
            <h1 class="page-title">{{ title }}</h1>
            <el-tag size="small" type="success" effect="plain" class="head-tag">
              {{ form.routing_no }} · V{{ form.version }}
            </el-tag>
            <el-tag size="small" :type="form.status==='active'?'success':form.status==='retired'?'info':'warning'" effect="plain" class="head-tag">
              {{ statusText(form.status) }}
            </el-tag>
            <el-tag v-if="form.is_default" size="small" type="success" effect="plain">默认路线</el-tag>
          </div>
          <div class="sub-row">
            维护工艺路线的工序流转、用料定额、检验规范及流转规则
          </div>
        </div>
      </div>
      <div class="head-actions">
        <el-button v-if="!embedded" size="small" icon="el-icon-back" class="btn-back" @click="$router.push('/production/routings')">
          返回列表
        </el-button>
        <el-button v-else size="small" class="btn-back" :disabled="loading" @click="$emit('cancel')">{{ viewOnly ? '关闭' : '取消' }}</el-button>
        <el-button v-if="canConfigureReports" type="success" size="small" class="btn-theme-create" icon="el-icon-setting" @click="openReportSettings">
          配置现场实耗
        </el-button>
        <el-button v-if="!id && reservationError && !pendingSave" size="small" :disabled="loading" icon="el-icon-refresh" @click="reserve">重新获取编号</el-button>
        <el-button v-if="pendingSave" size="small" :disabled="loading" icon="el-icon-refresh" @click="recoverSave">恢复上次保存</el-button>
        <el-button v-if="!viewOnly" size="small" type="success" plain class="btn-theme-plain" icon="el-icon-document" @click="save(false)">
          保存草稿
        </el-button>
        <el-button v-if="!viewOnly && $can('production.routing.activate')" size="small" type="success" icon="el-icon-check" class="btn-theme-create" @click="save(true)">
          检查并启用
        </el-button>
      </div>
    </header>
    <el-alert v-if="pendingSave || reservationError" class="reservation-alert" type="warning" :closable="false" show-icon
      :title="pendingSave ? '上次保存结果尚未确认，请点击“恢复上次保存”核对原提交结果。' : reservationError" />

    <el-form ref="form" :model="form" :rules="rules" label-position="top" size="small">
      <!-- 基础信息卡片 -->
      <section class="form-card metadata">
        <div class="card-head">
          <div class="card-title">工艺路线基础信息</div>
        </div>
        <p v-if="embedded && initialItemsApplied && !viewOnly" class="initial-items-hint">已默认带入当前 BOM 产出物料，可按需增减或改选适用类目/SKU</p>
        <div class="form-grid">
          <el-form-item label="路线名称" prop="routing_name"><el-input v-model="form.routing_name" :disabled="viewOnly" placeholder="请输入路线名称" /></el-form-item>
          <el-form-item label="适用方式" class="scope-mode">
            <el-radio-group :value="applicabilityMode" :disabled="viewOnly" @input="changeApplicabilityMode">
              <el-radio label="general">通用适用</el-radio>
              <el-radio label="sku">限定特定 SKU</el-radio>
            </el-radio-group>
            <p v-if="!viewOnly" class="field-help">切换适用方式会清空另一方式的已选对象。</p>
          </el-form-item>
          <template v-if="applicabilityMode==='general'">
            <el-form-item label="适用物料">
              <div class="selector-field">
                <el-input :value="form.applicable_items.map(item => item.item_name).join('、')" readonly :disabled="viewOnly" suffix-icon="el-icon-search" placeholder="多选物料；与适用类目至少选一项" @click.native="openItems('shared')" />
                <el-button v-if="!viewOnly && form.applicable_items.length" type="text" @click="form.applicable_items=[]">清空</el-button>
              </div>
            </el-form-item>
            <el-form-item label="适用类目">
              <el-cascader v-model="form.applicable_category_ids" :options="categoryTree" :props="{ multiple: true, checkStrictly: true, emitPath: false, value: 'id', label: 'category_name', children: 'children' }" :disabled="viewOnly" clearable filterable collapse-tags placeholder="多选类目，含下级物料" />
            </el-form-item>
          </template>
          <el-form-item v-else label="适用 SKU" required class="sku-scope">
            <div class="selector-field">
              <el-input :value="form.sku && (form.sku.sku_name || form.sku.sku_code)" readonly :disabled="viewOnly" suffix-icon="el-icon-search" placeholder="选择具体 SKU" @click.native="!viewOnly && $refs.productPicker.openGlobalSku()" />
              <el-button v-if="!viewOnly && form.sku_id" type="text" @click="clearSku">清空</el-button>
            </div>
            <div v-if="form.sku_id" class="scope-summary">
              <span>关联产品：{{ form.product && form.product.product_name || '—' }}</span>
              <span>默认物料：{{ skuDefaultItemName || '未配置当前默认物料' }}</span>
            </div>
          </el-form-item>
          <el-form-item label="备注" class="metadata-remark"><el-input v-model="form.remark" :disabled="viewOnly" type="textarea" :rows="1" :autosize="{ minRows: 1, maxRows: 3 }" /></el-form-item>
        </div>
      </section>

      <!-- 路线工序卡片 -->
      <section ref="operationCard" class="form-card operation-card">
        <div class="card-head sub-heading">
          <div class="card-title">
            路线工序清单
          </div>
          <div class="catalog-actions">
            <el-button
              v-if="viewOnly && form.operations.length > 1"
              size="small"
              type="success"
              plain
              class="btn-theme-plain"
              :icon="allOperationsExpanded ? 'el-icon-arrow-up' : 'el-icon-arrow-down'"
              @click="toggleAllOperations"
            >
              {{ allOperationsExpanded ? '收起全部工序' : '展开全部工序' }}
            </el-button>
            <template v-if="!viewOnly">
              <el-button size="small" type="success" plain class="btn-theme-plain" icon="el-icon-collection-tag" @click="openCatalog('stages')">维护生产阶段</el-button>
              <el-button size="small" type="success" plain class="btn-theme-plain" icon="el-icon-box" @click="openCatalog('packaging-schemes')">维护包装方案</el-button>
            </template>
          </div>
        </div>
        <div v-if="materialRatioSummary.length" class="material-ratio-summary" role="status" aria-live="polite">
          <strong>跨工序物料占比</strong>
          <span v-for="item in materialRatioSummary" :key="item.id" :class="item.valid ? 'ratio-valid' : 'ratio-invalid'">
            {{ item.name }}：{{ item.percent }}%<template v-if="!item.valid">，必须等于 100%</template><i v-else class="el-icon-check" />
          </span>
        </div>
        <section v-for="group in operationGroups" :key="group.context" class="operation-group">
          <header class="operation-group-head">
            <h3>{{ group.title }} <small>{{ group.rows.length }} 道</small></h3>
            <el-button v-if="!viewOnly" size="small" type="success" plain icon="el-icon-plus" @click="addOperation(group.context)">{{ group.context==='production'?'添加生产工序':'添加发货作业' }}</el-button>
          </header>
          <el-table :data="group.rows" border row-key="key" :expand-row-keys="expanded" :row-class-name="tableRowClassName" @expand-change="onExpand" @row-click="onOperationRowClick">
            <template slot="empty"><div class="empty-routing-op">{{ group.context==='production'?'暂无生产制造工序':'未配置发货作业，可按需添加' }}</div></template>
          <el-table-column type="expand" width="1" class-name="native-expand">
            <template slot-scope="s">
              <div class="operation-settings" :key="s.row.key">
                <!-- 顶部专属工序指引条 -->
                <div class="op-panel-head">
                  <div class="op-panel-meta">
                    <span class="op-seq-pill">第 {{ form.operations.indexOf(s.row) + 1 }} 道工序</span>
                    <span class="op-panel-title">
                      {{ operationName(s.row) ? operationName(s.row) : '未指定工序（请点击选择）' }}
                    </span>
                    <el-tag size="mini" :type="s.row.execution_context==='shipment'?'warning':'success'" effect="plain">
                      {{ s.row.execution_context==='shipment'?'发货作业':'生产工序' }}
                    </el-tag>
                    <el-tag v-if="operationIsPublic(s.row)" size="mini" type="success" effect="plain">
                      公共工序
                    </el-tag>
                    <span class="op-panel-tip">
                      <i class="el-icon-info" /> {{ viewOnly ? '查看该道工序的参数及用料规则' : '配置该道工序的参数及用料规则' }}
                    </span>
                  </div>
                </div>

                <section class="settings-group">
                  <h3>工序信息</h3>
                  <label>
                    <span>所属阶段</span>
                    <div class="selector-field">
                      <el-input :value="catalogName('stages',s.row.production_stage_id)" readonly :disabled="viewOnly" suffix-icon="el-icon-search" placeholder="选择阶段（可选）" @click.native="openCatalog('stages',s.row)" />
                      <el-button v-if="!viewOnly && s.row.production_stage_id" type="text" style="color: #008b4b" @click="s.row.production_stage_id=null">清除</el-button>
                    </div>
                  </label>
                  <label v-if="s.row.execution_context==='shipment'">
                    <span>发货作业类型</span>
                    <el-select :value="s.row.shipment_operation_type" :disabled="viewOnly" @change="changeShipmentType(s.row,$event)">
                      <el-option label="试水" value="water_test" />
                      <el-option label="打包" value="packing" />
                      <el-option label="装车 / 提货" value="loading" />
                    </el-select>
                  </label>
                  <label v-if="s.row.execution_context==='production'">
                    <span>完成去向</span>
                    <el-select v-model="s.row.output_mode" :disabled="viewOnly" @change="setOutputMode(s.row)">
                      <el-option v-for="(label,value) in outputModes" :key="value" :label="value==='flow_only'?label:`${label}（产出本物料）`" :value="value" :disabled="value!=='flow_only'&&!isLastProduction(s.row)" />
                    </el-select>
                  </label>
                  <label v-if="s.row.execution_context==='shipment'">
                    <span>检验要求</span>
                    <el-select v-model="s.row.quality_mode" :disabled="viewOnly">
                      <el-option label="无" value="none" />
                      <el-option label="必须检验" value="required" />
                    </el-select>
                  </label>
                </section>

                <section class="settings-group parameter-group">
                  <h3>参数</h3>
                  <p class="setting-note">标准工时和提成在使用这条路线的 BOM 里分别维护。</p>
                  <label>
                    <span>必要参数</span>
                    <el-input v-model="s.row.parameters_text" type="textarea" :rows="2" :disabled="viewOnly" placeholder="填写该工序的加工工艺参数、公差等" />
                  </label>
                </section>

                <section class="settings-group material-group">
                  <div class="material-group-head">
                    <div class="material-group-title">
                      <h3>{{ s.row.execution_context==='shipment'?'发货作业':'用料规则' }}</h3>
                      <el-tag
                        v-if="s.row.execution_context!=='shipment' || s.row.shipment_operation_type==='packing'"
                        size="mini"
                        type="info"
                        effect="plain"
                        class="material-count-tag"
                      >
                        共 {{ operationMaterialCount(s.row) }} 项
                      </el-tag>
                    </div>
                    <div class="material-group-tools">
                      <el-input
                        v-if="operationMaterialCount(s.row) > 4"
                        :value="getMaterialKeyword(s.row)"
                        size="mini"
                        clearable
                        prefix-icon="el-icon-search"
                        placeholder="筛选本工序物料"
                        class="material-filter-input"
                        @input="setMaterialKeyword(s.row, $event)"
                      />
                      <el-button
                        v-if="operationMaterialCount(s.row) > 5"
                        type="text"
                        size="mini"
                        class="material-expand-btn"
                        @click="toggleMaterialTableTall(s.row)"
                      >
                        {{ isMaterialTableTall(s.row) ? '紧凑滚动' : '展开更多' }}
                      </el-button>
                      <el-button
                        v-if="!viewOnly && (s.row.execution_context!=='shipment'||s.row.shipment_operation_type==='packing')"
                        type="success"
                        plain
                        size="mini"
                        icon="el-icon-plus"
                        class="btn-theme-plain"
                        @click="openItems(s.row.execution_context==='shipment'?'packaging':'materials',s.row)"
                      >
                        {{ s.row.execution_context==='shipment'?'添加包装用料':'添加用料' }}
                      </el-button>
                    </div>
                  </div>
                  <template v-if="s.row.execution_context==='shipment'">
                    <template v-if="s.row.shipment_operation_type==='packing'">
                      <label>
                        <span>包装方案</span>
                        <div class="selector-field">
                          <el-input :value="catalogName('packaging-schemes',s.row.packaging_scheme_id)" readonly :disabled="viewOnly" suffix-icon="el-icon-search" placeholder="请选择包装方案" @click.native="openCatalog('packaging-schemes',s.row)" />
                          <el-button v-if="!viewOnly && s.row.packaging_scheme_id" type="text" style="color: #008b4b" @click="s.row.packaging_scheme_id=null">清除</el-button>
                        </div>
                      </label>
                      <p class="setting-note">发货作业排在生产工序之后；包装用料填写每件产出的基础单位数量。</p>
                      <el-table :data="filteredPackagingMaterials(s.row)" border size="mini" :max-height="isMaterialTableTall(s.row) ? 460 : 240" class="compact-material-table">
                        <el-table-column label="包装物料" min-width="140"><template slot-scope="r">{{ itemName(r.row.component_item_id) }}</template></el-table-column>
                        <el-table-column label="每件用量" min-width="120"><template slot-scope="r"><el-input v-model="r.row.base_qty_per_output_unit" :disabled="viewOnly" size="mini" placeholder="请填写数量" /></template></el-table-column>
                        <el-table-column label="基础单位" min-width="80"><template slot-scope="r">{{ itemUnit(r.row.component_item_id) }}</template></el-table-column>
                        <el-table-column v-if="!viewOnly" label="操作" width="56"><template slot-scope="r"><el-button type="text" style="color: #ef4444" @click="removePackagingMaterial(s.row,r.row)">删除</el-button></template></el-table-column>
                      </el-table>
                    </template>
                    <p v-else class="setting-note">本工序无需包装方案或包装用料。</p>
                  </template>
                  <el-table v-else :data="filteredIncomingRules(s.row)" border size="mini" :max-height="isMaterialTableTall(s.row) ? 460 : 240" class="compact-material-table">
                    <el-table-column label="物料名称" min-width="110"><template slot-scope="r">{{ itemName(r.row.component_item_id) }}</template></el-table-column>
                    <el-table-column label="BOM 用量占比" min-width="130"><template slot-scope="r"><el-input-number v-model="r.row.percent" :disabled="viewOnly" :controls="false" :min="0.0001" :max="100" :precision="4" size="mini" /><span>%</span></template></el-table-column>
                    <el-table-column label="供应方式" min-width="130"><template slot-scope="r"><el-select v-model="r.row.supply_mode" :disabled="viewOnly" size="mini" @change="changeSupplyMode(r.row)"><el-option v-for="(label,value) in supplyModes" :key="value" :label="label" :value="value" /></el-select></template></el-table-column>
                    <el-table-column label="参与齐套" min-width="120">
                      <template slot-scope="r">
                        <el-switch :value="!exemptFromKitting(r.row) && r.row.participates_in_kitting" :disabled="viewOnly || exemptFromKitting(r.row)" active-color="#008b4b" aria-label="参与齐套" @change="$set(r.row, 'participates_in_kitting', $event)" />
                        <div v-if="exemptFromKitting(r.row)" class="setting-note">免逐单齐套</div>
                      </template>
                    </el-table-column>
                    <el-table-column v-if="!viewOnly" label="操作" width="56"><template slot-scope="r"><el-button type="text" style="color: #ef4444" @click="removeMaterial(r.row)">删除</el-button></template></el-table-column>
                  </el-table>
                </section>

                <production-routing-actual-materials
                  v-if="s.row.execution_context === 'production'" v-model="s.row.actualReport"
                  :view-only="viewOnly" :groups="reportCategoryGroups" :labels="categoryLabels"
                  :load-error="categoryLoadError" @retry="loadCategories"
                />
              </div>
            </template>
          </el-table-column>

          <el-table-column label="顺序" :width="compactRows ? 60 : 80" align="center">
            <template slot-scope="s">
              <span class="seq-num-badge">{{ s.row.sequence }}</span>
            </template>
          </el-table-column>
          <el-table-column label="工序名称" min-width="160">
            <template slot-scope="s">
              <div class="operation-select-field">
                <el-input :value="operationName(s.row)" :disabled="viewOnly" readonly suffix-icon="el-icon-search" placeholder="点击选择工序" size="small" @click.native="openOperationPicker(s.row)" @keydown.enter.native.prevent="openOperationPicker(s.row)" />
                <el-tag v-if="operationIsPublic(s.row)" size="mini" type="success" class="selected-operation-tag">公共工序</el-tag>
                <span v-if="compactRows" class="setting-note">{{ catalogName('stages',s.row.production_stage_id) || '未设置阶段' }} · {{ group.context === 'shipment' ? '发货作业' : '生产工序' }}</span>
                <div v-if="operationIssue(s.row)" class="operation-issue"><i class="el-icon-warning-outline" /> {{ operationIssue(s.row) }}</div>
              </div>
            </template>
          </el-table-column>
          <el-table-column v-if="!compactRows" key="stage" label="阶段 / 场景" min-width="125">
            <template slot-scope="s">
              {{ catalogName('stages',s.row.production_stage_id) || '未设置阶段' }}
              <div class="setting-note">{{ s.row.execution_context==='shipment'?'发货作业':'生产工序' }}</div>
            </template>
          </el-table-column>
          <el-table-column v-if="!compactRows" key="materials" label="工序用料" min-width="85">
            <template slot-scope="s">
              {{ s.row.execution_context==='shipment'?s.row.packaging_materials.length:incomingRules(s.row).length }} 种物料
            </template>
          </el-table-column>
          <el-table-column key="output" :label="compactRows ? '去向 / 用料' : '完成去向'" min-width="110">
            <template slot-scope="s">
              {{ s.row.execution_context==='shipment'?shipmentTypeText(s.row.shipment_operation_type):outputModes[s.row.output_mode] }}
              <div v-if="compactRows" class="setting-note">{{ operationMaterialCount(s.row) }} 种物料</div>
            </template>
          </el-table-column>
          <el-table-column label="操作" :width="viewOnly ? 115 : 280" align="center">
            <template slot-scope="s">
              <div v-if="viewOnly" class="row-actions">
                <el-button type="text" @click.stop="toggleOperation(s.row)">
                  <i :class="expanded.includes(s.row.key) ? 'el-icon-arrow-up' : 'el-icon-arrow-down'" />
                  {{ expanded.includes(s.row.key) ? '收起详情' : '查看详情' }}
                </el-button>
              </div>
              <div v-else class="row-actions">
                <el-button type="text" icon="el-icon-edit" @click.stop="toggleOperation(s.row)">
                  {{ expanded.includes(s.row.key) ? '收起配置' : '编辑配置' }}
                </el-button>
                <el-button type="text" icon="el-icon-top" :disabled="!canMove(form.operations.indexOf(s.row),-1)" @click.stop="move(form.operations.indexOf(s.row),-1)">上移</el-button>
                <el-button type="text" icon="el-icon-bottom" :disabled="!canMove(form.operations.indexOf(s.row),1)" @click.stop="move(form.operations.indexOf(s.row),1)">下移</el-button>
                <el-button type="text" icon="el-icon-delete" class="btn-del" @click.stop="remove(form.operations.indexOf(s.row))">删除</el-button>
              </div>
            </template>
          </el-table-column>
          </el-table>
        </section>
      </section>
    </el-form>
    <el-dialog v-if="canConfigureReports" :visible.sync="reportDialog" :title="'配置现场实耗 · ' + form.routing_no + ' V' + form.version" width="780px" append-to-body
      :close-on-click-modal="false" :close-on-press-escape="!savingReports" :show-close="!savingReports">
      <div v-loading="savingReports">
        <p class="report-impact">保存后，新工单和此前未保存实耗设置的旧工单按本版路线执行。已保存实耗设置的工单保持原设置。</p>
        <el-alert v-if="recoveringReports" title="上次保存结果待确认，请恢复上次提交。" type="warning" :closable="false" />
        <production-routing-actual-materials v-for="row in reportDrafts" :key="row.id"
          v-model="row.config" :title="row.title" :view-only="recoveringReports"
          :groups="reportCategoryGroups" :labels="categoryLabels" :load-error="categoryLoadError" @retry="loadCategories"
        />
      </div>
      <div slot="footer">
        <el-button size="small" :disabled="savingReports" @click="reportDialog=false">取消</el-button>
        <el-button type="success" size="small" class="btn-theme-create" :loading="savingReports" @click="saveReportSettings">
          {{ recoveringReports ? '恢复上次提交' : '保存并生效' }}
        </el-button>
      </div>
    </el-dialog>
    <purchase-item-picker ref="itemPicker" @select="selectItem" @select-multiple="selectMaterials" />
    <product-sku-picker ref="productPicker" @select="selectProduct" />
    <production-process-catalog-panel ref="processCatalog" :launchers="false" @select="selectCatalog" @updated="rememberCatalog" />
    <system-record-picker :visible.sync="operationPickerOpen" type="operations" :multiple="false" :value="operationPickerValue" @confirm="selectOperation" />
  </section>
</template>
<script>
import cachedPageRoute from '@/utils/cachedPageRoute'
import { safeUuid as uuid } from '@/utils/id'
import { getProductionRouting, createProductionRouting, updateProductionRouting } from '../../../api/erp/production'
import { getItemCategoryTree } from '../../../api/erp/master'
import { reserveForCreatePage, clearCreatePageReservation } from '../../../utils/documentNumberReservation'
import { createIdempotentCommand } from '../../../utils/idempotentCommand'
import PurchaseItemPicker from '@/components/purchase/PurchaseItemPicker.vue'
import ProductSkuPicker from '@/components/sales/ProductSkuPicker.vue'
import ProductionProcessCatalogPanel from './ProductionProcessCatalogPanel.vue'
import ProductionRoutingActualMaterials from './ProductionRoutingActualMaterials.vue'
import SystemRecordPicker from '@/components/system/SystemRecordPicker.vue'
import { executeProductionDecision, pendingProductionDecision } from '../../../api/erp/production-decisions'
const emptyPercent = value => value === '' || value === null || value === undefined
const percentFromRate = value => emptyPercent(value) ? '' : String(Number((Number(value) * 100).toFixed(4)))
const validPercent = value => emptyPercent(value) || (/^\d{1,3}(?:\.\d{1,4})?$/.test(String(value)) && Number(value) <= 100)
const asBoolean = value => value === true || value === 1 || value === '1'
const actualReport = config => {
  const enabled = asBoolean(config?.enabled)
  return {
    enabled,
    category_ids: enabled ? (config.category_ids || []).map(Number) : [],
    required_before_complete: enabled && asBoolean(config.required_before_complete)
  }
}
const routingCommandStorage = createIdempotentCommand('erp_pending_production')

export default {
  mixins: [cachedPageRoute],
  name:'ProductionRoutingForm', components:{PurchaseItemPicker,ProductSkuPicker,ProductionProcessCatalogPanel,ProductionRoutingActualMaterials,SystemRecordPicker},
  props: {
    embedded: { type: Boolean, default: false },
    routingId: { type: [Number, String], default: null },
    readonly: { type: Boolean, default: false },
    initialApplicableItems: { type: Array, default: () => [] }
  },
  data:()=>({loading:false,sessionId:'',reservationToken:'',reservation:null,savedId:null,operations:[],operationPickerOpen:false,operationPickerTarget:null,operationPickerValue:[],items:{},catalogs:{stages:{},'packaging-schemes':{}},expanded:[],pickerTarget:null,catalogTarget:null,
    compactRows:false,categoryLoadError:false,
    reportDialog:false,reportDrafts:[],savingReports:false,recoveringReports:false,
    materialKeywordByOp:{},materialTallByOp:{},applicabilityMode:'general',initialItemsApplied:false,initialItemsInitialized:false,reservationError:'',pendingSave:false,
    outputModes:{flow_only:'直接交接',warehouse_optional:'可选入库',warehouse_required:'合格后入库'},
    supplyModes:{dedicated_delivery:'专单配送',workstation_stock:'工位库存',no_per_order_delivery:'无需逐单配送'},
    form:{routing_no:'正在生成…',routing_name:'',product_id:null,sku_id:null,product:null,sku:null,version:1,status:'draft',is_default:false,remark:'',business_version:1,operations:[],applicable_items:[],applicable_category_ids:[]},categoryTree:[],
    rules:{routing_name:[{required:true,message:'请输入路线名称',trigger:'blur'}]}}),
  computed: {
    id() { return this.savedId || (this.embedded ? this.routingId : this.pageRoute.params.id) },
    viewOnly() { return (this.embedded ? Boolean(this.readonly) : (Boolean(this.pageRoute.params.id) && !this.pageRoute.path.endsWith('/edit'))) || this.form.status !== 'draft' },
    canConfigureReports() {
      return !this.embedded && this.form.status === 'active' && this.operationGroups[0].rows.length > 0 &&
        this.$can('production.routing.edit') && this.$can('production.routing.activate')
    },
    title() { return this.id ? (this.viewOnly ? '查看工艺路线' : '编辑工艺路线') : '新增工艺路线' },
    allOperationsExpanded() { return this.form.operations.length > 0 && this.form.operations.every(row => this.expanded.includes(row.key)) },
    reportCategoryGroups() {
      const flatten = node => [node, ...(node.children || []).flatMap(flatten)]
      return this.categoryTree.map(root => ({ id: root.id, category_name: root.category_name, options: flatten(root) }))
    },
    categoryLabels() {
      const labels = {}
      this.reportCategoryGroups.forEach(group => group.options.forEach(node => {
        labels[node.id] = (node.full_path || node.category_name) + (node.status === 'enabled' ? '' : '（已停用）')
      }))
      return labels
    },
    operationGroups() {
      return [
        { context: 'production', title: '① 生产制造工序', rows: this.form.operations.filter(row => row.execution_context === 'production') },
        { context: 'shipment', title: '② 发货作业工序（可选）', rows: this.form.operations.filter(row => row.execution_context === 'shipment') }
      ]
    },
    skuDefaultItemName() {
      return this.form.sku?.default_item_name || this.form.applicable_items.map(item => item.item_name).join('、')
    },
    materialRatioSummary() {
      const totals = new Map()
      this.form.operations.forEach(row => row.material_supply_rules.forEach(rule => {
        const id = Number(rule.component_item_id)
        if (!id) return
        const current = totals.get(id) || { id, name: this.itemName(id), units: 0 }
        // 百分比以万分位累计，避免多个小数相加产生展示误差。
        current.units += Math.round((Number(rule.percent) || 0) * 10000)
        totals.set(id, current)
      }))
      return Array.from(totals.values()).map(item => ({ ...item, percent: item.units / 10000, valid: item.units === 1000000 }))
    }
  },
  watch: {
    'form.applicable_items.length'(length) {
      if (!length) this.initialItemsApplied = false
    },
    applicabilityMode(mode) {
      if (mode === 'sku') this.initialItemsApplied = false
    }
  },
  async created(){this.loadCategories();if(this.id)await this.load();else await this.reserve()},
  mounted(){
    // 页面和嵌入弹窗的可用宽度不同。窄表合并展示次要字段，给操作按钮和展开面板留足空间。
    const initialWidth = this.$refs.operationCard?.clientWidth
    if (initialWidth && initialWidth < 860) this.compactRows = true
    this._cardFrame = null
    this._cardObserver = new ResizeObserver(([entry]) => {
      const { width } = entry.contentRect
      if (this._cardFrame !== null) cancelAnimationFrame(this._cardFrame)
      // 下一帧再增删表格列，避免同帧触发尺寸回调。分开切换阈值，防止临界宽度下反复切列。
      this._cardFrame = requestAnimationFrame(() => {
        this._cardFrame = null
        if (!width) return
        const next = this.compactRows ? width <= 880 : width < 840
        if (next !== this.compactRows) this.compactRows = next
      })
    })
    this._cardObserver.observe(this.$refs.operationCard)
  },
  beforeDestroy(){
    this._cardObserver?.disconnect()
    if (this._cardFrame !== null) cancelAnimationFrame(this._cardFrame)
    this._cardFrame = null
  },
  methods:{
    statusText(v){return({draft:'草稿',active:'已生效',retired:'已退役',disabled:'已退役'})[v]||v},
    shipmentTypeText(v){return({water_test:'试水',packing:'发货打包',loading:'装车 / 提货'})[v]||'发货作业'},
    isPublic(value){return asBoolean(value)},
    operationName(row){return this.operations.find(operation=>Number(operation.id)===Number(row.operation_id))?.operation_name||''},
    operationIsPublic(row){const operation=this.operations.find(candidate=>Number(candidate.id)===Number(row.operation_id));return asBoolean(operation&&operation.is_public!==undefined?operation.is_public:row.is_public??row.operation?.is_public)},
    itemName(id){const item=this.items[id];return item?item.item_name:(id?`物料 ${id}`:'')},
    itemUnit(id){const item=this.items[id]||{};const unit=item.unit?.standard_unit||item.unit?.standardUnit||item.unit||item.inventory_unit;return unit?.symbol||unit?.unit_name||unit?.unit_code||item.base_unit_name||'—'},
    rememberItem(item){if(item&&item.id)this.$set(this.items,item.id,item)},
    rememberCatalog({type,row}){if(row&&row.id&&this.catalogs[type])this.$set(this.catalogs[type],row.id,row)},
    catalogName(type,id){return (this.catalogs[type][id]||{}).name||(id?`档案 ${id}`:'')},
    openCatalog(type,row=null){if(this.viewOnly)return;this.catalogTarget=row?{type,row}:null;this.$refs.processCatalog.open(type,{mode:row?'select':'manage',selected:row?(this.catalogs[type][type==='stages'?row.production_stage_id:row.packaging_scheme_id]||null):null})},
    selectCatalog({type,row}){
      this.rememberCatalog({type,row})
      if(!this.catalogTarget||this.catalogTarget.type!==type||!this.form.operations.includes(this.catalogTarget.row))return
      const operation=this.catalogTarget.row
      this.$set(operation,type==='stages'?'production_stage_id':'packaging_scheme_id',row.id)
      if(type==='packaging-schemes'&&operation.execution_context==='shipment'&&operation.shipment_operation_type==='packing')this.applyStandardPackagingMaterials(operation,row)
      this.catalogTarget=null
    },
    applyStandardPackagingMaterials(operation,scheme){
      // 仅响应主动选方案；加载存量路线时保留当时保存的用料和人工数量。
      ;(scheme.items||[]).forEach(line=>{
        this.rememberItem(line.item)
        const existing=operation.packaging_materials.find(material=>Number(material.component_item_id)===Number(line.item_id))
        if(existing)this.$set(existing,'base_qty_per_output_unit',line.qty_per_unit)
        else operation.packaging_materials.push({component_item_id:line.item_id,base_qty_per_output_unit:line.qty_per_unit})
      })
    },
    openOperationPicker(row){if(this.viewOnly||!this.form.operations.includes(row))return;this.operationPickerTarget=row;const current=this.operations.find(operation=>Number(operation.id)===Number(row.operation_id));this.operationPickerValue=current?[current]:[];this.operationPickerOpen=true},
    selectOperation(rows){const row=this.operationPickerTarget;if(this.viewOnly||!this.form.operations.includes(row)||rows.length!==1)return;const operation=rows[0];const index=this.operations.findIndex(current=>Number(current.id)===Number(operation.id));if(index<0)this.operations.push(operation);else this.$set(this.operations,index,operation);row.operation_id=operation.id},
    reservationSession(){
      // 失败响应没有预占对象，仍按编号工具的账号/环境键定位旧会话。
      const user=JSON.parse(localStorage.getItem('erp_user')||'{}')
      const page=this.embedded?'/bom/routing-dialog':this.pageRoute.path
      const key=`erp:number-session:v2:${encodeURIComponent(process.env.VUE_APP_BASE_API||'')}:${Number(user.legacy_id||user.id||0)}:routing:${page}`
      return {storage_key:key,creation_session_id:sessionStorage.getItem(key)}
    },
    invalidReservation(error){
      const errors=error.response?.data?.errors||{}
      const details=['creation_session_id','reservation_token'].flatMap(key=>errors[key]?[key,...[].concat(errors[key])]:[])
      const text=[error.userMessage,error.response?.data?.message,...details].filter(Boolean).join(' ')
      return /(?:预占|编号|会话).*(?:过期|失效|无效|不匹配)|(?:reservation_token|creation_session_id).*(?:invalid|expired|valid UUID)/i.test(text)
    },
    async reserve(){
      if(this.loading||this.id)return
      this.loading=true
      this.reservationError=''
      try{
        for(let attempt=0;attempt<2;attempt++){
          const cached=this.reservationSession()
          this.sessionId=cached.creation_session_id||''
          this.pendingSave=Boolean(this.sessionId&&pendingProductionDecision('routing_save_'+this.sessionId))
          try{
            this.reservation=await reserveForCreatePage('routing',this.embedded?'/bom/routing-dialog':this.pageRoute.path)
            if(this.reservation.status==='reserved'&&this.reservation.expires_at&&Date.parse(this.reservation.expires_at)<=Date.now())throw {userMessage:'该预占编号已过期'}
            break
          }catch(e){
            if(attempt||this.pendingSave||!this.invalidReservation(e))throw e
            clearCreatePageReservation(cached)
            this.reservation=null
            this.reservationToken=''
          }
        }
        this.sessionId=this.reservation.creation_session_id
        this.form.routing_no=this.reservation.document_no
        this.reservationToken=this.reservation.reservation_token
        this.pendingSave=Boolean(pendingProductionDecision('routing_save_'+this.sessionId))
        if(!this.form.operations.length)this.doAddOperation({silent:true})
        if(this.embedded&&!this.initialItemsInitialized&&this.initialApplicableItems.length){
          this.form.applicable_items=this.initialApplicableItems.map(item=>({...item}))
          this.form.applicable_items.forEach(item=>this.rememberItem(item))
          this.applicabilityMode='general'
          this.initialItemsInitialized=true
          this.initialItemsApplied=true
        }
      }catch(e){
        this.reservationToken=''
        this.reservationError=e.userMessage||'编号生成失败，请点击“重新获取编号”重试'
        this.$message.error(this.reservationError)
      }finally{this.loading=false}
    },
    async load(){this.loading=true;try{const r=await getProductionRouting(this.id);this.applyData(r.data.data);this.pendingSave=Boolean(pendingProductionDecision('routing_save_'+this.id))}catch(e){this.$message.error(e.userMessage||'路线加载失败')}finally{this.loading=false}},
    async loadCategories(){
      try {
        const r = await getItemCategoryTree({ management_scope: 'factory' })
        this.categoryTree = r.data.data || []
        this.categoryLoadError = false
      } catch (e) {
        this.categoryLoadError = true
      }
    },
    openReportSettings() {
      if (!this.canConfigureReports || this.loading) return
      const pending = pendingProductionDecision('routing_actual_' + this.id)
      this.recoveringReports = Boolean(pending)
      this.reportDrafts = this.operationGroups[0].rows.map((row, index) => {
        const previous = pending?.actual_material_reports.find(line => line.routing_operation_id === row.id)
        return { id: row.id, title: '第 ' + (index + 1) + ' 道 · ' + this.operationName(row), original: row.actualReport, config: actualReport(previous || row.actualReport) }
      })
      this.reportDialog = true
    },
    async saveReportSettings() {
      if (!this.canConfigureReports || this.savingReports) return
      const invalid = this.reportDrafts.find(row => row.config.enabled && !row.config.category_ids.length)
      if (invalid && !this.recoveringReports) return this.$message.warning(invalid.title + ' 请至少选择 1 个允许申报的物料分类')
      const id = this.id
      const key = 'routing_actual_' + id
      const changes = this.reportDrafts.filter(row => JSON.stringify(actualReport(row.config)) !== JSON.stringify(row.original))
      if (!this.recoveringReports && !changes.length) return this.$message.info('现场实耗配置没有变化')
      const pending = pendingProductionDecision(key)
      if (this.recoveringReports !== Boolean(pending)) {
        this.reportDialog = false
        this.$message.warning('上次提交状态已变化，请重新打开配置')
        return this.load()
      }
      const data = {
        expected_version: this.form.business_version,
        actual_material_reports: changes.map(row => ({ routing_operation_id: row.id, ...actualReport(row.config) }))
      }
      this.savingReports = true
      try {
        // 断网后沿用原命令号和原配置，避免在另一个版本上重复发起保存。
        await executeProductionDecision(key, data, payload => updateProductionRouting(id, payload))
        this.reportDialog = false
        this.$message.success('现场实耗配置已生效')
        await this.load()
      } catch (e) {
        // 同一命令若已成功会直接回放。恢复时收到确定的业务拒绝才清理原命令，允许修正后重试。
        if (pending && e.response?.status === 422 && !e.response.data?.errors?.client_command_id &&
          pendingProductionDecision(key)?.client_command_id === pending.client_command_id) {
          localStorage.removeItem(routingCommandStorage.key(key))
          e.pendingCommand = false
        }
        this.recoveringReports = Boolean(e.pendingCommand)
        this.showSaveError(e)
        if (e.response?.data?.errors?.expected_version) {
          this.reportDialog = false
          await this.load()
        }
      } finally {
        this.savingReports = false
      }
    },
    applyData(data){
      const scopes=data.applicabilities||[]
      data.applicable_items=scopes.filter(x=>x.scope_type==='item'&&x.item).map(x=>x.item)
      data.applicable_category_ids=scopes.filter(x=>x.scope_type==='category').map(x=>Number(x.item_category_id))
      data.applicable_items.forEach(item=>this.rememberItem(item))
      ;(data.packaging_material_items||[]).forEach(item=>this.rememberItem(item))
      const byId=new Map((data.operations||[]).map(x=>[Number(x.id),`op-${x.id}`]))
      const rows=(data.operations||[]).map(x=>{
        if(x.operation){const index=this.operations.findIndex(o=>Number(o.id)===Number(x.operation.id));const operation={...x.operation,is_public:asBoolean(x.is_public??x.operation.is_public)};if(index<0)this.operations.push(operation);else this.$set(this.operations,index,{...this.operations[index],...operation})}
        this.rememberCatalog({type:'stages',row:x.stage||{id:x.production_stage_id,name:x.stage_name,code:x.stage_code}})
        this.rememberCatalog({type:'packaging-schemes',row:x.packaging_scheme||{id:x.packaging_scheme_id,name:x.packaging_scheme_name,code:x.packaging_scheme_code}})
        const ordinary={...x,actualReport:actualReport(x.parameters?.actual_material_report)}
        return {...ordinary,key:byId.get(Number(x.id)),production_stage_id:x.production_stage_id||null,execution_context:x.execution_context||'production',shipment_operation_type:x.shipment_operation_type||'packing',packaging_scheme_id:x.packaging_scheme_id||null,packaging_materials:(x.packaging_materials||[]).map(material=>{this.rememberItem(material.component_item);return {...material}}),parameters_text:x.parameters&&x.parameters.text||'',material_supply_rules:(x.material_supply_rules||[]).map(rule=>{this.rememberItem(rule.component_item);return {...rule,target_key:byId.get(Number(rule.target_routing_operation_id)),percent:Number(percentFromRate(rule.required_qty_ratio))}})}
      })
      this.form={...this.form,...data,operations:rows};this.expanded=rows.length?[rows[0].key]:[]
      this.applicabilityMode=data.sku_id?'sku':'general'
      if(!data.sku_id){this.form.product_id=null;this.form.product=null}
    },
    tableRowClassName({ row }){
      const classes=[]
      if(this.expanded.includes(row.key))classes.push('row-is-expanded')
      if(this.viewOnly)classes.push('row-view-clickable')
      return classes.join(' ')
    },
    operationMaterialCount(row){
      if(!row)return 0
      return row.execution_context==='shipment'?(row.packaging_materials||[]).length:this.incomingRules(row).length
    },
    getMaterialKeyword(row){
      return (row&&this.materialKeywordByOp[row.key])||''
    },
    setMaterialKeyword(row,val){
      if(!row)return
      this.$set(this.materialKeywordByOp,row.key,val)
    },
    isMaterialTableTall(row){
      return Boolean(row&&this.materialTallByOp[row.key])
    },
    toggleMaterialTableTall(row){
      if(!row)return
      this.$set(this.materialTallByOp,row.key,!this.isMaterialTableTall(row))
    },
    filteredIncomingRules(row){
      const list=this.incomingRules(row)
      const kw=String(this.getMaterialKeyword(row)||'').trim().toLowerCase()
      if(!kw)return list
      return list.filter(rule=>{
        const item=this.items[rule.component_item_id]||{}
        const name=String(this.itemName(rule.component_item_id)||'').toLowerCase()
        const code=String(item.item_code||'').toLowerCase()
        return name.includes(kw)||code.includes(kw)
      })
    },
    filteredPackagingMaterials(row){
      const list=(row&&row.packaging_materials)||[]
      const kw=String(this.getMaterialKeyword(row)||'').trim().toLowerCase()
      if(!kw)return list
      return list.filter(material=>{
        const item=this.items[material.component_item_id]||{}
        const name=String(this.itemName(material.component_item_id)||'').toLowerCase()
        const code=String(item.item_code||'').toLowerCase()
        return name.includes(kw)||code.includes(kw)
      })
    },
    toggleAllOperations(){
      if(this.allOperationsExpanded){
        this.expanded=[]
      }else{
        this.expanded=this.form.operations.map(row=>row.key)
      }
    },
    onOperationRowClick(row, column, event){
      if(event?.target?.closest('button, .el-input, .el-select, .el-input-number, .el-switch, .el-radio, .el-checkbox, .el-table__expanded-cell'))return
      if(row&&this.form.operations.includes(row)){
        this.toggleOperation(row)
      }
    },
    doAddOperation(options = {}){
      const defaultContext=options.context||'production';
      const usedShipmentTypes=this.form.operations.filter(r=>r.execution_context==='shipment').map(r=>r.shipment_operation_type);
      const defaultShipmentType=!usedShipmentTypes.includes('water_test')?'water_test':(!usedShipmentTypes.includes('packing')?'packing':'loading');
      const nextSeq=(this.form.operations.length+1)*10;
      const row={id:null,key:uuid(),operation_id:null,production_stage_id:null,execution_context:defaultContext,shipment_operation_type:defaultShipmentType,packaging_scheme_id:null,packaging_materials:[],sequence:nextSeq,is_key_operation:false,parameters:null,parameters_text:'',remark:'',output_mode:'flow_only',quality_mode:'none',work_mode:'manual',allow_continue_without_warehouse:true,material_supply_rules:[]};
      row.actualReport = actualReport()
      this.form.operations.push(row);
      this.orderContexts();
      this.expanded=[row.key];
      const opIndex=this.form.operations.indexOf(row)+1;
      if(!options.silent){
        this.$message.success(`已添加第 ${opIndex} 道工序，请选择工序名称并配置参数`)
      }
    },
    addOperation(context = 'production'){
      if(this.viewOnly)return
      this.doAddOperation({context})
    },
    changeShipmentType(row,type){if(this.viewOnly||row.shipment_operation_type===type)return;if(type!=='packing'&&(row.packaging_scheme_id||row.packaging_materials.length)){this.$message.warning('请先移除包装方案和包装用料，再更改发货作业类型');return}row.shipment_operation_type=type},
    incomingRules(row){return this.form.operations.flatMap(x=>x.material_supply_rules).filter(r=>r.target_key===row.key)},
    exemptFromKitting(rule){return ['workstation_stock','no_per_order_delivery'].includes(rule.supply_mode)},
    changeSupplyMode(rule){if(this.exemptFromKitting(rule))this.$set(rule,'participates_in_kitting',false)},
    removeMaterial(rule){this.form.operations.forEach(row=>{row.material_supply_rules=row.material_supply_rules.filter(r=>r!==rule)})},
    removePackagingMaterial(row,material){row.packaging_materials=row.packaging_materials.filter(current=>current!==material)},
    remove(index){
      const row=this.form.operations[index];
      const opIndex=this.form.operations.indexOf(row)+1;
      const name=this.operationName(row)||`第 ${opIndex} 道工序`;
      this.$confirm(`确定要移除工序【${name}】吗？`,'移除工序提示',{confirmButtonText:'确定移除',cancelButtonText:'取消',type:'warning'}).then(()=>{
        this.form.operations.splice(index,1);
        this.form.operations.forEach(x=>{x.material_supply_rules=x.material_supply_rules.filter(r=>r.target_key!==row.key)});
        this.renumber();
        this.normalizeProductionOutputModes();
        this.expanded=this.expanded.filter(k=>k!==row.key);
        this.$message.success(`已移除工序【${name}】`);
      }).catch(()=>{})
    },
    canMove(index,delta){const next=index+delta;return next>=0&&next<this.form.operations.length&&this.form.operations[index].execution_context===this.form.operations[next].execution_context},
    move(index,delta){if(!this.canMove(index,delta))return;const row=this.form.operations.splice(index,1)[0];this.form.operations.splice(index+delta,0,row);this.renumber();this.normalizeProductionOutputModes()},
    orderContexts(){this.form.operations=[...this.form.operations.filter(row=>row.execution_context!=='shipment'),...this.form.operations.filter(row=>row.execution_context==='shipment')];this.renumber();this.normalizeProductionOutputModes()},
    renumber(){this.form.operations.forEach((r,i)=>{r.sequence=(i+1)*10})},
    normalizeProductionOutputModes(){const prodOps=this.form.operations.filter(op=>op.execution_context==='production');if(prodOps.length<=1)return;const lastProd=prodOps[prodOps.length-1];let carried=null;prodOps.slice(0,-1).forEach(op=>{if(op.output_mode&&op.output_mode!=='flow_only'){carried=op.output_mode;op.output_mode='flow_only';op.allow_continue_without_warehouse=true}});if(carried&&lastProd.output_mode==='flow_only'){lastProd.output_mode=carried;lastProd.allow_continue_without_warehouse=carried!=='warehouse_required'}},
    onExpand(row, rows){
      const opened=rows.some(current=>current.key===row.key)
      if(this.viewOnly)this.expanded=opened?[...new Set([...this.expanded,row.key])]:this.expanded.filter(key=>key!==row.key)
      else this.expanded=opened?[row.key]:[]
    },
    toggleOperation(row){
      if(this.expanded.includes(row.key))this.expanded=this.expanded.filter(key=>key!==row.key)
      else this.expanded=this.viewOnly?[...this.expanded,row.key]:[row.key]
    },
    setOutputMode(row){
      row.allow_continue_without_warehouse=row.output_mode!=='warehouse_required';
    },
    // 入库只能放在最后一道车间工序，入库的就是工单本身的物料；中间工序只做流转，半成品请用多级 BOM 单独开工单。
    isLastProduction(row){const production=this.form.operations.filter(op=>op.execution_context==='production');return production.length>0&&production.reduce((a,b)=>Number(b.sequence)>Number(a.sequence)?b:a)===row},
    openItems(mode,row=null){if(this.viewOnly)return;this.pickerTarget={mode,row};const multiple=['materials','packaging','shared'].includes(mode);const materials=mode==='packaging'?row.packaging_materials:(mode==='materials'?this.incomingRules(row):(mode==='shared'?this.form.applicable_items.map(item=>({component_item_id:item.id,item})):[]));const selected=materials.map(material=>material.item||this.items[material.component_item_id]||{id:material.component_item_id,item_name:this.itemName(material.component_item_id)});this.$refs.itemPicker.open({currentId:null,multiple,selected,params:{management_scope:'factory',is_purchase_item:undefined},title:mode==='packaging'?'选择包装用料':mode==='materials'?'选择工序用料':mode==='shared'?'选择适用物料':'选择物料'})},
    selectItem(item){if(!this.pickerTarget||this.viewOnly)return;this.rememberItem(item)},
    selectMaterials(items){if(this.pickerTarget&&this.pickerTarget.mode==='shared'){items.forEach(item=>this.rememberItem(item));this.form.applicable_items=items.map(item=>({id:item.id,item_code:item.item_code,item_name:item.item_name,item_type:item.item_type,management_scope:item.management_scope}));return}if(!this.pickerTarget||!this.form.operations.includes(this.pickerTarget.row))return;const {row,mode}=this.pickerTarget;items.forEach(item=>{this.rememberItem(item);if(mode==='packaging'){if(!row.packaging_materials.some(material=>Number(material.component_item_id)===Number(item.id)))row.packaging_materials.push({component_item_id:item.id,base_qty_per_output_unit:''})}else if(!this.incomingRules(row).some(r=>Number(r.component_item_id)===Number(item.id)))row.material_supply_rules.push({component_item_id:item.id,target_key:row.key,percent:100,supply_mode:'dedicated_delivery',participates_in_kitting:true,allow_partial_delivery:false,delivery_location_type:'operation_station'})})},
    changeApplicabilityMode(mode){
      if(this.viewOnly||this.applicabilityMode===mode)return
      this.clearSku()
      this.form.applicable_items=[]
      this.form.applicable_category_ids=[]
      this.applicabilityMode=mode
      this.$message.info(mode==='sku'?'已清空通用适用范围，请选择具体 SKU':'已清空限定 SKU，请选择适用物料或类目')
    },
    clearSku(){
      this.form.sku_id=null
      this.form.sku=null
      this.form.product_id=null
      this.form.product=null
      this.form.applicable_items=[]
    },
    selectProduct({mode,row}){
      if(this.viewOnly||this.applicabilityMode!=='sku'||mode==='product')return
      this.form.sku_id=row.id
      this.form.sku=row
      this.form.product_id=row.product_id
      this.form.product=row.product||{product_name:row.product_name||''}
      this.form.applicable_items=[]
      this.form.applicable_category_ids=[]
    },
    operationIssue(row){
      if(!row.operation_id)return '请选择工序名称'
      if(row.execution_context==='production' && row.actualReport.enabled && !row.actualReport.category_ids.length)return '请至少选择 1 个允许申报的物料分类'
      if(row.execution_context!=='shipment'&&row.output_mode!=='flow_only'&&!this.isLastProduction(row))return '入库只能设在最后一道生产工序'
      if(row.execution_context==='shipment'){
        if(row.shipment_operation_type==='packing'&&!row.packaging_scheme_id)return '打包工序须选择包装方案'
        if(row.shipment_operation_type!=='packing'&&(row.packaging_scheme_id||row.packaging_materials.length))return '试水或装车工序不能配置包装方案或包装用料'
        if(row.material_supply_rules.length||this.incomingRules(row).length)return '发货作业不能使用生产 BOM 用料规则'
        if(row.packaging_materials.some(material=>!/^\d{1,10}(?:\.\d{1,8})?$/.test(String(material.base_qty_per_output_unit))||Number(material.base_qty_per_output_unit)<=0))return '包装用量须大于 0，最多 10 位整数、8 位小数'
      }else if(row.material_supply_rules.some(rule=>!validPercent(rule.percent)||emptyPercent(rule.percent)||Number(rule.percent)<=0||!this.form.operations.some(target=>target.key===rule.target_key&&target.execution_context==='production')))return '用料须分配到生产工序，占比须大于 0 且不超过 100%'
      return ''
    },
    validateOperation(row){
      const issue=this.operationIssue(row)
      if(issue){
        this.expanded=[row.key]
        this.$message.warning('第 '+(this.form.operations.indexOf(row)+1)+' 道工序：'+issue)
        return false
      }
      return true
    },
    payload(){
      return {routing_name:this.form.routing_name,product_id:this.form.product_id,sku_id:this.form.sku_id,remark:this.form.remark,
        applicable_item_ids:this.form.sku_id?[]:this.form.applicable_items.map(item=>item.id),applicable_category_ids:this.form.sku_id?[]:this.form.applicable_category_ids,
        operations:this.form.operations.map(row=>{
          const operation={operation_id:row.operation_id,production_stage_id:row.production_stage_id||null,execution_context:row.execution_context,sequence:row.sequence,is_key_operation:row.is_key_operation,
            parameters:{...(row.parameters||{}),text:row.parameters_text},remark:row.remark||null,
            output_mode:row.output_mode,quality_mode:row.quality_mode||'none',work_mode:row.work_mode||'manual',allow_continue_without_warehouse:row.allow_continue_without_warehouse}
          // 已有节点原地更新，保留 BOM 工时与提成；新行不传 ID。
          if(Number(row.id)>0)operation.id=Number(row.id)
          if(row.execution_context==='shipment'){
            delete operation.parameters.actual_material_report
            operation.shipment_operation_type=row.shipment_operation_type
            operation.packaging_scheme_id=row.packaging_scheme_id
            operation.packaging_materials=row.packaging_materials.map(material=>({component_item_id:material.component_item_id,base_qty_per_output_unit:String(material.base_qty_per_output_unit)}))
          }else{
            operation.parameters.actual_material_report = actualReport(row.actualReport)
            operation.material_supply_rules=row.material_supply_rules.map(rule=>({component_item_id:rule.component_item_id,target_sequence:(this.form.operations.find(target=>target.key===rule.target_key)||{}).sequence,required_qty_ratio:Number(rule.percent)/100,
              supply_mode:rule.supply_mode,requires_delivery:rule.supply_mode==='dedicated_delivery',participates_in_kitting:!this.exemptFromKitting(rule)&&rule.participates_in_kitting,allow_partial_delivery:rule.allow_partial_delivery,delivery_location_type:rule.delivery_location_type}))
          }
          return operation
        })}
    },
    async save(activate){
      if(this.loading||this.viewOnly)return
      if(!this.id&&(!this.reservationToken||!this.sessionId)){
        this.reservationError='编号尚未生成，请重试或重新打开弹窗'
        return this.$message.warning(this.reservationError)
      }
      if(!await this.$refs.form.validate().catch(()=>false))return
      if(this.applicabilityMode==='sku'&&!this.form.sku_id)return this.$message.warning('请选择具体 SKU，或切换为通用适用')
      if(!this.form.sku_id&&!this.form.applicable_items.length&&!(this.form.applicable_category_ids||[]).length)return this.$message.warning('请至少选择一个适用物料或适用类目')
      if(!this.form.operations.length)return this.$message.warning('请至少添加一道工序')
      if(!this.form.operations.every(this.validateOperation))return
      if(activate){
        const invalid=this.materialRatioSummary.filter(item=>!item.valid)
        if(invalid.length)return this.$message.warning(invalid.map(item=>'物料 '+item.name+' 的工序用量占比合计为 '+item.percent+'%，必须等于 100%').join('；'))
      }
      this.orderContexts()
      const common={...this.payload(),activate_after_save:Boolean(activate)}
      this.loading=true
      try{
        const id=this.id
        const savePayload=id?{...common,expected_version:this.form.business_version}:{...common,creation_session_id:this.sessionId,reservation_token:this.reservationToken}
        const decisionKey='routing_save_'+(id||this.sessionId)
        const pending=pendingProductionDecision(decisionKey)
        if(pending){
          const previous={...pending};delete previous.client_command_id
          this.pendingSave=true
          if(JSON.stringify(previous)!==JSON.stringify(savePayload))return this.$message.warning('上次保存结果尚未确认，请点击“恢复上次保存”核对原提交结果，再继续修改。')
        }
        await this.persistRouting(id,savePayload)
      }catch(e){this.showSaveError(e)}finally{this.loading=false}
    },
    async recoverSave(){
      if(this.loading)return
      const id=this.id
      const pending=pendingProductionDecision('routing_save_'+(id||this.sessionId))
      if(!pending){this.pendingSave=false;return}
      this.loading=true
      try{
        // 沿用原请求及命令号确认结果，超时后不能换号重复创建。
        const payload={...pending};delete payload.client_command_id
        await this.persistRouting(id,payload)
      }catch(e){this.showSaveError(e)}finally{this.loading=false}
    },
    async persistRouting(id,savePayload){
        const decisionKey='routing_save_'+(id||this.sessionId)
        const storageKey=routingCommandStorage.key(decisionKey)
        const token=localStorage.getItem('erp_token')
        let r
        try{
          r=await executeProductionDecision(decisionKey,savePayload,payload=>id?updateProductionRouting(id,payload):createProductionRouting(payload))
        }catch(e){
          // 编号校验在服务端同一事务内拒绝，确认失败后才可清理原命令和会话。
          if(!id&&Number(e.response?.status)===422&&this.invalidReservation(e)&&!e.response?.data?.errors?.client_command_id
            &&token===localStorage.getItem('erp_token')&&storageKey===routingCommandStorage.key(decisionKey)){
            localStorage.removeItem(storageKey)
            clearCreatePageReservation(this.reservation||this.reservationSession())
            this.reservation=null;this.reservationToken='';this.sessionId=''
            this.reservationError='编号已失效，请点击“重新获取编号”后保存，已填内容会保留。'
            this.pendingSave=false
          }else this.pendingSave=Boolean(e.pendingCommand)
          throw e
        }
        this.pendingSave=false
        this.reservationError=''
        if(!id)clearCreatePageReservation(this.reservation)
        this.savedId=r.data.data.id;this.form.business_version=r.data.data.business_version;this.form.status=r.data.data.status
        if(this.embedded){
          clearCreatePageReservation(this.reservation)
          this.$emit('saved',r.data.data)
          return
        }
        const active=this.form.status==='active'
        this.$message.success(active?'工艺路线已启用':'工艺路线草稿已保存');const path=`/production/routings/${this.id}${active?'':'/edit'}`;if(this.pageRoute.path!==path)await this.$router.replace(path);await this.load()
    },
    showSaveError(e){this.$message.error(e.userMessage||e.response&&e.response.data&&e.response.data.message||'保存失败')}
  }
}
</script>
<style scoped src="./production-master.css"></style>
<style scoped>
.routing-editor {
  padding: 16px 20px 30px;
  background: #f8fafc;
  min-height: calc(100vh - 52px);
  box-sizing: border-box;
}
.routing-editor--embedded {
  min-height: 0;
  padding: 0 16px 16px;
}
.routing-editor--embedded .page-head {
  position: sticky;
  top: 0;
  z-index: 5;
}
.initial-items-hint {
  margin: 0 0 12px;
  padding: 8px 12px;
  border-radius: 6px;
  background: #f0fdf4;
  color: #00763f;
  font-size: 12px;
  line-height: 1.5;
}
.report-impact {
  margin: 0 0 12px;
  color: #475569;
  font-size: 13px;
  line-height: 1.6;
}

/* 顶部页面标头 (.page-head) */
.page-head {
  display: flex;
  justify-content: space-between;
  align-items: center;
  gap: 12px;
  flex-wrap: wrap;
  padding: 16px 20px;
  background: #ffffff;
  border: 1px solid #e2e8f0;
  border-radius: 8px;
  margin-bottom: 14px;
  box-shadow: 0 1px 3px rgba(0, 0, 0, 0.03);
}
.head-left {
  display: flex;
  align-items: center;
  gap: 12px;
}
.head-icon {
  width: 38px;
  height: 38px;
  border-radius: 8px;
  background: #f0fdf4;
  color: #008b4b;
  display: flex;
  align-items: center;
  justify-content: center;
  font-size: 20px;
  flex-shrink: 0;
}
.head-title-wrap {
  display: flex;
  flex-direction: column;
  gap: 4px;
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
  color: #0f172a;
}
.head-tag {
  border-radius: 4px;
  font-weight: 500;
}
.sub-row {
  font-size: 13px;
  color: #64748b;
}
.head-actions {
  display: flex;
  align-items: center;
  gap: 10px;
  flex-wrap: wrap;
  max-width: 100%;
}
.reservation-alert {
  margin-bottom: 14px;
}
.btn-back {
  border-color: #cbd5e1 !important;
  color: #475569 !important;
}
.btn-back:hover {
  border-color: #008b4b !important;
  color: #008b4b !important;
}
.btn-theme-plain {
  border-color: #008b4b !important;
  color: #008b4b !important;
  background: #ffffff !important;
}
.btn-theme-plain:hover {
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

.routing-editor *,
.operation-group {
  box-sizing: border-box;
}
.scope-mode .el-radio-group {
  display: flex;
  gap: 16px;
  flex-wrap: wrap;
}
.scope-mode .el-radio {
  margin: 0;
  line-height: 32px;
}
.sku-scope {
  grid-column: span 2;
}
.metadata-remark {
  grid-column: 1 / -1;
}
.scope-summary {
  display: flex;
  flex-wrap: wrap;
  gap: 4px 20px;
  color: #64748b;
  font-size: 12px;
}
.field-help {
  margin: 4px 0 0;
  color: #64748b;
  font-size: 12px;
  line-height: 1.4;
}
.metadata .el-cascader {
  width: 100%;
}
.metadata .el-button--text {
  color: #008b4b;
  white-space: nowrap;
}
.metadata ::v-deep .el-radio__input.is-checked .el-radio__inner {
  border-color: #008b4b;
  background: #008b4b;
}
.metadata ::v-deep .el-radio__input.is-checked + .el-radio__label {
  color: #008b4b;
}
.operation-group {
  min-width: 0;
  margin-top: 16px;
}
.operation-group-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  flex-wrap: wrap;
  gap: 12px;
  padding: 10px 0;
}
.operation-group-head h3 {
  margin: 0;
  font-size: 15px;
  color: #1e293b;
}
.operation-group-head small {
  margin-left: 8px;
  font-size: 12px;
  color: #64748b;
  font-weight: 400;
}
.material-ratio-summary {
  display: flex;
  flex-wrap: wrap;
  gap: 8px 20px;
  padding: 12px 16px;
  background: #f8fafc;
  border-radius: 6px;
  font-size: 13px;
}
.ratio-valid {
  color: #008b4b;
}
.ratio-invalid,
.operation-issue {
  color: #ef4444;
}
.operation-issue {
  font-size: 12px;
  line-height: 1.5;
}
.metadata .el-form-item,
.head-left,
.head-title-wrap,
.form-grid > * {
  min-width: 0;
}
/* 卡片容器 */
.routing-editor .form-card {
  background: #ffffff;
  border: 1px solid #e2e8f0;
  box-shadow: 0 1px 3px rgba(0, 0, 0, 0.03);
  padding: 18px 20px;
}
.metadata {
  border-radius: 8px 8px 0 0;
}
.operation-card {
  border-top: 0;
  border-radius: 0 0 8px 8px;
}
.card-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding-bottom: 12px;
  margin-bottom: 16px;
  border-bottom: 1px solid #e2e8f0;
}
.card-title {
  display: flex;
  align-items: center;
  gap: 8px;
  font-size: 15px;
  font-weight: 700;
  color: #0f172a;
}
.card-title::before {
  content: "";
  display: inline-block;
  width: 3px;
  height: 14px;
  background: #008b4b;
  border-radius: 2px;
}
.seq-num-badge {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  min-width: 28px;
  height: 22px;
  padding: 0 6px;
  border-radius: 4px;
  background: #f1f5f9;
  color: #334155;
  font-weight: 700;
  font-size: 12px;
  transition: all 0.2s ease;
}
.routing-editor ::v-deep .el-table .row-is-expanded td {
  background-color: #f0fdf4 !important;
}
.routing-editor ::v-deep .el-table .row-is-expanded .seq-num-badge {
  background: #008b4b;
  color: #ffffff;
}
.routing-editor ::v-deep .el-table .row-view-clickable {
  cursor: pointer;
}

.sequence-control {
  display: flex;
  align-items: center;
  gap: 8px;
}
.sequence-control .el-button {
  width: 22px;
  height: 22px;
  padding: 0;
  flex-shrink: 0;
}
.sequence-control .el-input {
  min-width: 0;
}
.routing-editor ::v-deep .native-expand {
  padding: 0;
  border-right: 0;
}
.routing-editor ::v-deep .native-expand .cell {
  padding: 0;
  width: 0;
  overflow: hidden;
}
.settings-group ::v-deep .el-input__inner {
  height: 32px;
  line-height: 32px;
}
.settings-group ::v-deep .el-input__icon {
  line-height: 32px;
}
.material-group .el-input-number {
  width: 94px !important;
}
.material-group ::v-deep .el-input-number .el-input__inner {
  padding: 0 5px;
}
.material-group-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  flex-wrap: wrap;
  margin-bottom: 10px;
}
.material-group-title {
  display: flex;
  align-items: center;
  gap: 8px;
}
.material-group-title h3 {
  margin: 0 !important;
}
.material-count-tag {
  font-weight: 600;
}
.material-group-tools {
  display: flex;
  align-items: center;
  gap: 8px;
  flex-wrap: wrap;
}
.material-filter-input {
  width: 150px;
}
.material-filter-input ::v-deep .el-input__inner {
  height: 28px !important;
  line-height: 28px !important;
}
.material-filter-input ::v-deep .el-input__icon {
  line-height: 28px !important;
}
.material-expand-btn {
  padding: 0 4px !important;
  color: #008b4b !important;
}
.compact-material-table ::v-deep th,
.compact-material-table ::v-deep td {
  padding: 5px 0 !important;
  height: 34px !important;
}
.catalog-actions {
  display: flex;
  gap: 8px;
  flex-wrap: wrap;
  justify-content: flex-end;
}
.catalog-actions .el-button {
  margin: 0;
}
.selector-field {
  display: flex;
  gap: 6px;
  align-items: center;
  min-width: 0;
}
.selector-field .el-input {
  min-width: 0;
  flex: 1;
}
.setting-note {
  color: #64748b;
  font-size: 12px;
  line-height: 1.5;
  margin: 4px 0 10px;
}

.operation-select-field {
  display: flex;
  flex-direction: column;
  align-items: flex-start;
  gap: 4px;
  min-width: 0;
}
.operation-select-field .el-input {
  width: 100%;
  min-width: 0;
}
.selected-operation-tag {
  flex-shrink: 0;
}

.routing-editor .form-grid {
  grid-template-columns: repeat(4, minmax(0, 1fr));
  gap: 12px 24px;
}
.row-actions {
  display: flex;
  align-items: center;
  flex-shrink: 0;
  justify-content: center;
  gap: 12px;
  flex-wrap: nowrap;
  white-space: nowrap;
}
.row-actions .el-button {
  padding: 0;
  margin: 0;
  font-size: 12px;
  color: #008b4b;
}
.row-actions .el-button:hover {
  color: #00763f;
}
.btn-del {
  color: #ef4444 !important;
}
.btn-del:hover {
  color: #dc2626 !important;
}

.empty-routing-op {
  padding: 30px 0;
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
}

.operation-settings {
  display: grid;
  grid-template-columns: minmax(0, 1fr) minmax(0, 0.85fr) minmax(0, 1.4fr);
  align-items: start;
  margin: -12px -16px;
  background: #ffffff;
  border: 1px solid #bbf7d0;
  border-radius: 6px;
  box-shadow: 0 2px 8px rgba(0, 139, 75, 0.05);
  overflow: hidden;
}

.op-panel-head {
  grid-column: 1 / -1;
  display: flex;
  justify-content: space-between;
  align-items: center;
  flex-wrap: wrap;
  gap: 10px;
  padding: 10px 16px;
  background: #f0fdf4;
  border-bottom: 1px solid #bbf7d0;
  border-radius: 6px 6px 0 0;
}
.op-panel-meta {
  display: flex;
  align-items: center;
  gap: 8px;
  flex-wrap: wrap;
}
.op-seq-pill {
  display: inline-flex;
  align-items: center;
  padding: 2px 10px;
  border-radius: 12px;
  background: #008b4b;
  color: #ffffff;
  font-size: 12px;
  font-weight: 600;
}
.op-panel-title {
  font-size: 14px;
  font-weight: 700;
  color: #0f172a;
}
.op-panel-tip {
  font-size: 12px;
  color: #008b4b;
  margin-left: 4px;
}
.settings-group {
  padding: 16px;
  border-right: 1px solid #e2e8f0;
  min-width: 0;
  align-self: stretch;
}
.settings-group.material-group {
  border: 0;
}
.settings-group h3 {
  margin: 0 0 12px;
  font-size: 13px;
  font-weight: 600;
  color: #0f172a;
}
.settings-group > label {
  display: grid;
  grid-template-columns: 80px minmax(0, 1fr);
  align-items: center;
  gap: 10px;
  margin-bottom: 12px;
  font-size: 12px;
  color: #475569;
}
.settings-group .el-select {
  width: 100%;
  min-width: 0;
}
.routing-editor ::v-deep .el-table th {
  background: #f8fafc;
  color: #334155;
  font-weight: 600;
}
.routing-editor ::v-deep .el-table .cell {
  word-break: break-word;
  white-space: normal;
}
.routing-editor ::v-deep .el-table__expanded-cell {
  padding: 12px 16px;
  background: #f1f5f9;
}
.routing-editor ::v-deep .el-input.is-disabled .el-input__inner {
  color: #475569;
  background: #f8fafc;
}
.routing-editor ::v-deep .el-input-group__append {
  padding: 0 10px;
}
.routing-editor ::v-deep .el-form-item__label {
  font-size: 12px;
  padding-bottom: 4px;
  line-height: 18px;
  color: #475569;
  font-weight: 600;
}
.routing-editor ::v-deep .el-form-item {
  margin-bottom: 14px;
}

.routing-editor--embedded .operation-settings {
  grid-template-columns: repeat(2, minmax(0, 1fr));
}
.routing-editor--embedded .settings-group.parameter-group {
  border-right: 0;
}
.routing-editor--embedded .settings-group.material-group {
  grid-column: 1 / -1;
  border-top: 1px solid #e2e8f0;
}
@media (max-width: 1500px) {
  .operation-settings {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
  .material-group {
    grid-column: 1 / -1;
  }
  .settings-group.parameter-group {
    border-right: 0;
  }
  .settings-group.material-group {
    border-top: 1px solid #e2e8f0;
  }
}
@media (max-width: 1100px) {
  .routing-editor .form-grid {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
}
@media (max-width: 767px) {
  .sku-scope {
    grid-column: auto;
  }
  .routing-editor .form-grid,
  .routing-editor--embedded .operation-settings,
  .operation-settings {
    grid-template-columns: minmax(0, 1fr);
  }
  .routing-editor {
    padding: 12px;
  }
  .settings-group {
    border-right: 0;
    border-bottom: 1px solid #e2e8f0;
  }
  .head-actions {
    width: 100%;
    flex-wrap: wrap;
    gap: 8px;
  }
  .head-actions .el-button {
    margin: 0;
  }
  .settings-group > label {
    grid-template-columns: 72px minmax(0, 1fr);
  }
  .material-filter-input {
    width: 100%;
  }
}
</style>
