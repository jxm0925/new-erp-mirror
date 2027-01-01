<template>
  <div class="bom-form-page" v-loading="saving || initializing">
    <!-- 顶部标题与轻量返回入口 (对标物料管理 ItemForm.vue 规范) -->
    <header class="page-head">
      <div class="head-left">
        <span class="head-icon"><i class="el-icon-tickets" /></span>
        <div class="head-title-wrap">
          <div class="title-row">
            <h1 class="page-title">{{ isEdit ? (canEdit ? '编辑' : '查看') : '新增' }}BOM方案</h1>
            <el-tag size="small" type="success" effect="plain" class="head-tag">
              {{ isEdit ? (canEdit ? '编辑模式' : '只读模式') : '录入新BOM' }}
            </el-tag>
            <el-tag size="small" type="success" effect="plain">{{ bomTypeLabel }}</el-tag>
            <span v-if="form.bom_no" class="head-code-chip">
              <i class="el-icon-postcard" />
              <strong class="code-mono">{{ form.bom_no }}</strong>
            </span>
            <el-tag v-if="form.version" size="small" type="info" effect="plain">
              版本 {{ form.version }}
            </el-tag>
            <el-tag size="small" :type="displayStatusType" effect="plain">{{ displayStatusText }}</el-tag>
          </div>
        </div>
      </div>
      <div class="head-actions">
        <el-button size="small" icon="el-icon-back" @click="$router.push('/bom/boms')">返回列表</el-button>
      </div>
    </header>

    <!-- 全局统一页面提示条 (紧凑收纳) -->
    <div class="erp-page-tip">
      <i class="el-icon-info" />
      <span>{{ form.status === 'inactive' && canEdit ? '停用方案可另存草稿，也可保存并重新启用。' : '维护生产装配与半成品 BOM 结构清单、产出物料与关联SKU、版本有效周期及子件物料组成配比。带 * 为必填项。' }}</span>
    </div>

    <div v-if="loadError" class="readonly-alert-banner" role="alert">
      <span class="alert-title">{{ loadError }}</span>
      <el-button type="success" plain size="small" @click="initializePage">重新加载</el-button>
    </div>
    <div v-else-if="!canEdit && !initializing" class="readonly-alert-banner">
      <div class="alert-icon"><i class="el-icon-warning-outline" /></div>
      <div class="alert-content">
        <strong class="alert-title">{{ !hasEditPermission ? '当前账号仅可查看 BOM 方案。' : `当前方案为只读状态（${displayStatusText}）。` }}</strong>
        <span v-if="hasEditPermission && $can('bom.manage.create')" class="alert-desc">如需调整配方定额或下料要求，可在列表中复制新版本后修改。</span>
      </div>
    </div>

    <!-- 按建档顺序分组，切换 Tab 保留未保存内容。 -->
    <div class="form-cards-layout">
      <el-tabs v-model="activeTab" class="bom-form-tabs" @tab-click="syncTabQuery">
        <el-tab-pane name="basic">
          <span slot="label" :class="{ 'tab-needs-attention': validationIssue && validationIssue.tab === 'basic' }">基础与产出</span>
          <!-- 顶部双卡片并列网格 (卡片1与卡片2并列排版，彻底解决右侧大片空白问题) -->
          <div class="bom-top-cards-grid">
            <!-- 卡片 1: 基础属性与版本控制 -->
            <section class="form-card master-card">
              <div class="card-header">
                <div class="header-main">
                  <span class="card-icon-badge"><i class="el-icon-tickets" /></span>
                  <div>
                    <h2 class="card-title">基础属性与版本控制</h2>
                    <span class="card-subtitle">设置 BOM 编号、配方名称、版本号与有效期</span>
                  </div>
                </div>
              </div>
              <div class="card-body">
                <div class="card-fields-grid-2">
                  <div class="form-field-unit required">
                    <label class="field-label">BOM 编号</label>
                    <el-input v-model="form.bom_no" size="small" :placeholder="reserving ? '正在生成编号' : '系统自动预生成'" disabled class="code-mono full-width erp-system-number">
                      <i slot="prefix" :class="reserving ? 'el-icon-loading' : 'el-icon-lock input-lock-icon'" />
                    </el-input>
                    <div v-if="numberError" role="alert" class="number-error">
                      {{ numberError }}
                      <el-button type="text" size="mini" @click="reserveBomNumber">重新获取编号</el-button>
                    </div>
                  </div>
                  <div class="form-field-unit required">
                    <label class="field-label">BOM 名称</label>
                    <el-input v-model.trim="form.bom_name" size="small" :disabled="!canEdit" placeholder="请输入 BOM 方案名称" class="full-width" />
                  </div>
                  <div class="form-field-unit required">
                    <label class="field-label">BOM 类型</label>
                    <el-select v-model="form.bom_type" size="small" :disabled="!canEdit || isTemporaryBom" class="full-width">
                      <el-option label="标准 BOM" value="standard" />
                      <el-option label="定制 BOM" value="custom" />
                      <el-option label="试制 BOM" value="trial" />
                      <el-option v-if="isTemporaryBom" label="临时 BOM" value="temporary" />
                    </el-select>
                  </div>
                  <div class="form-field-unit required">
                    <label class="field-label">版本号</label>
                    <el-input v-model.trim="form.version" size="small" :disabled="!canEdit" placeholder="例如：V1.0" class="code-mono full-width" />
                  </div>
                  <div class="form-field-unit">
                    <label class="field-label">生效日期</label>
                    <el-date-picker v-model="form.effective_date" size="small" value-format="yyyy-MM-dd" :disabled="!canEdit" placeholder="选择生效日期" class="full-width" />
                  </div>
                  <div class="form-field-unit">
                    <label class="field-label">失效日期</label>
                    <el-date-picker v-model="form.expire_date" size="small" value-format="yyyy-MM-dd" :disabled="!canEdit" placeholder="留空长期有效" class="full-width" />
                  </div>
                  <div v-if="isTemporaryBom" class="custom-trace-box col-span-2">
                    <div class="trace-box-title"><i class="el-icon-link" />所属订单 / 工单</div>
                    <div class="trace-text">{{ form.custom_description || '暂无订单说明' }}</div>
                    <div class="trace-text">来源标准 BOM&emsp;{{ form.source_standard_bom ? bomLabel(form.source_standard_bom) : (form.source_standard_bom_id ? 'ID ' + form.source_standard_bom_id : '无') }}</div>
                    <div class="trace-text">临时 BOM 仅供所属工单使用，不参与全局默认匹配。</div>
                  </div>
                  <div v-else class="form-field-unit col-span-2">
                    <label class="field-label">方案描述 / 定制说明</label>
                    <el-input v-model="form.custom_description" size="small" :disabled="!canEdit" placeholder="客户定制需求说明、机型改型设计或补充描述..." class="full-width" />
                  </div>

                  <!-- 定制 BOM 专用来源追溯区块 -->
                  <div v-if="isCustomBom" class="custom-trace-box col-span-2">
                    <div class="trace-box-title">
                      <i class="el-icon-link" />
                      <span>定制来源追溯（定制 BOM 必须关联来源商品、来源 SKU 与来源标准 BOM）</span>
                    </div>
                    <div class="trace-fields-grid">
                      <div class="form-field-unit required">
                        <label class="field-label">来源商品</label>
                        <paged-record-select v-model="form.source_product_id" clearable size="small" :disabled="!canEdit" placeholder="请选择来源商品" class="full-width" entity="products" title="选择来源商品" category-type="product" />
                      </div>
                      <div class="form-field-unit required">
                        <label class="field-label">来源 SKU</label>
                        <paged-record-select v-model="form.source_sku_id" clearable size="small" :disabled="!canEdit" placeholder="请选择来源 SKU" class="full-width" entity="skus" title="选择来源SKU" category-type="product" />
                      </div>
                      <div class="form-field-unit required col-span-2">
                        <label class="field-label">来源标准 BOM</label>
                        <paged-record-select v-model="form.source_standard_bom_id" clearable size="small" :disabled="!canEdit" placeholder="请选择来源标准 BOM" class="full-width" :request="requestBoms" title="选择来源标准BOM" :params="{ bom_type: 'standard' }" :label="bomLabel" :columns="bomColumns" />
                      </div>
                    </div>
                  </div>
                </div>
              </div>
            </section>

            <!-- 卡片 2: 产出对象与单位 -->
            <section class="form-card output-card">
              <div class="card-header">
                <div class="header-main">
                  <span class="card-icon-badge"><i class="el-icon-goods" /></span>
                  <div>
                    <h2 class="card-title">产出对象与单位</h2>
                    <span class="card-subtitle">指定本配方最终产出的物料、关联商品/SKU与计量单位</span>
                  </div>
                </div>
              </div>
              <div class="card-body">
                <div class="card-fields-grid-2">
                  <div class="form-field-unit required col-span-2">
                    <label class="field-label">产出物料（制成品/半成品）</label>
                    <div class="output-picker-trigger full-width" :class="{ disabled: !canEdit || isTemporaryBom }" @click="canEdit && !isTemporaryBom && openPicker('output')">
                      <div class="picker-trigger-content">
                        <i class="el-icon-goods trigger-icon" />
                        <span v-if="form.output_item" class="selected-item-text" :title="`${form.output_item.item_code} ${form.output_item.item_name}`">
                          <strong class="code-mono">{{ form.output_item.item_code }}</strong>
                          <span class="item-name">{{ form.output_item.item_name }}</span>
                          <span v-if="form.output_item.spec" class="item-spec">{{ form.output_item.spec }}</span>
                        </span>
                        <span v-else class="placeholder-text">点击从物料库选择产出物料...</span>
                      </div>
                      <el-button v-if="canEdit && !isTemporaryBom" size="mini" type="success" plain class="trigger-btn">
                        {{ form.output_item ? '更换物料' : '选择物料' }}
                      </el-button>
                    </div>
                  </div>
                  <div class="form-field-unit">
                    <label class="field-label">计量单位（只读带出）</label>
                    <div class="unit-display-box full-width">
                      <span class="unit-name">{{ outputUnitName }}</span>
                      <span class="unit-hint">标准单位</span>
                    </div>
                  </div>
                  <div class="form-field-unit">
                    <label class="field-label" title="可选；须与关联SKU同时填写">归属商品（可选）</label>
                    <paged-record-select v-model="form.product_id" clearable size="small" :disabled="!canEdit || isTemporaryBom || skuLinkLoading" placeholder="与关联SKU成对选填" class="full-width" entity="products" title="选择归属商品" category-type="product" @change="onProductChange" />
                  </div>
                  <div class="form-field-unit">
                    <label class="field-label" title="可选；须与归属商品同时填写">关联 SKU（可选）</label>
                    <paged-record-select v-model="form.sku_id" clearable size="small" :disabled="!canEdit || isTemporaryBom || skuLinkLoading" placeholder="与归属商品成对选填" class="full-width" entity="skus" title="选择关联SKU" category-type="product" :params="{ product_id: form.product_id || undefined }" @change="onSkuChange" />
                  </div>
                  <div class="output-tip-strip col-span-2">
                    <i class="el-icon-info" />
                    <span>产出物料为本配方的入库标的；关联商品/SKU可选，用于销售订单及独立商用型号穿透。</span>
                  </div>
                </div>
              </div>
            </section>
          </div>
        </el-tab-pane>
        <el-tab-pane name="materials">
          <span slot="label" :class="{ 'tab-needs-attention': validationIssue && validationIssue.tab === 'materials' }">物料组成与下料 ({{ form.items.length }})</span>
          <!-- 卡片 3: BOM 组成物料清单明细 -->
          <section class="form-card detail-card">
            <div class="card-header items-card-header">
              <div class="card-header-left">
                <span class="card-icon-badge"><i class="el-icon-share" /></span>
                <div class="header-titles">
                  <h2 class="card-title">BOM 组成物料清单明细</h2>
                  <span class="card-subtitle">管材和板材可留空尺寸直接填用量，尺寸齐全时自动换算。</span>
                </div>
                <el-tag size="small" type="success" effect="plain" class="count-tag">
                  共 {{ form.items.length }} 行物料
                </el-tag>
              </div>
              <div class="card-header-right">
                <el-button :disabled="!canEdit" size="small" type="success" plain icon="el-icon-plus" @click="addLine">添加组成物料</el-button>
              </div>
            </div>

            <div class="table-container">
              <el-table :data="form.items" border size="mini" class="bom-lines-table">
                <el-table-column prop="line_no" label="行号" width="56" align="center" label-class-name="line-number-head">
                  <template slot-scope="{ row }">
                    <span class="line-field-label">行号</span>
                    <span class="line-badge code-mono">{{ row.line_no }}</span>
                  </template>
                </el-table-column>
                <el-table-column label="组成物料" min-width="210">
                  <template slot="header"><span class="required-head">组成物料</span></template>
                  <template slot-scope="{ row, $index }">
                    <span class="line-field-label required-head">组成物料</span>
                    <button type="button" class="cell-item-select" :class="{ empty: !row.component_item_id }" :disabled="!canEdit" @click="openPicker('component', $index)">
                      <div v-if="row.component_item_id" class="item-select-text">
                        <div class="material-title-row">
                          <strong>{{ row.component_item_name }}</strong>
                          <span class="material-code">{{ row.component_item_code }}</span>
                        </div>
                        <div class="material-meta-row">
                          <span>{{ row.component_item_spec || '—' }}</span>
                          <span class="material-mini-tag">{{ itemTypeText(row.component_item && row.component_item.item_type) }}</span>
                          <span class="material-mini-tag">{{ lineUnitName(row) }}</span>
                        </div>
                      </div>
                      <span v-else class="empty-hint">点击选择物料</span>
                      <i class="el-icon-search search-icon" />
                    </button>
                  </template>
                </el-table-column>
                <el-table-column label="下料要求与尺寸" :min-width="hasCuttingLines ? 284 : 90" align="center" class-name="dimensions-cell">
                  <template slot-scope="{ row, $index }">
                    <span class="line-field-label">下料要求与尺寸</span>
                    <div v-if="row.cutting_mode === 'sheet'" class="sheet-cut-fields">
                      <div class="cut-input-group">
                        <el-input-number v-model="row.cut_length_mm" size="mini" :min="0.01" @change="clearCutSnapshot(row)" :precision="2" :disabled="!canEdit" :controls="false" placeholder="长 mm" />
                        <span class="x-sep">×</span>
                        <el-input-number v-model="row.cut_width_mm" size="mini" :min="0.01" @change="clearCutSnapshot(row)" :precision="2" :disabled="!canEdit" :controls="false" placeholder="宽 mm" />
                        <span class="x-sep">×</span>
                        <el-input-number v-model="row.cut_thickness_mm" size="mini" :min="0.01" @change="clearCutSnapshot(row)" :precision="2" :disabled="!canEdit" :controls="false" placeholder="厚 mm" title="厚度（选填）" />
                        <span class="x-sep">×</span>
                        <el-input-number v-model="row.piece_qty" size="mini" :min="1" @change="clearCutSnapshot(row)" :precision="0" :disabled="!canEdit" :controls="false" placeholder="件数" />
                      </div>
                      <div class="cut-options-row">
                        <el-checkbox v-model="row.allow_cut_rotation" @change="clearCutSnapshot(row)" :disabled="!canEdit">允许旋转</el-checkbox>
                        <template v-if="['m2', 'sheet'].includes(cuttingUnit(row))">
                          <span class="stock-label">原板 mm</span>
                          <el-input-number v-model="row.stock_dimensions.length_mm" size="mini" :min="0.01" @change="clearCutSnapshot(row)" :precision="2" :disabled="!canEdit" :controls="false" placeholder="原料长" class="mini-dim" />
                          <span class="x-sep">×</span>
                          <el-input-number v-model="row.stock_dimensions.width_mm" size="mini" :min="0.01" @change="clearCutSnapshot(row)" :precision="2" :disabled="!canEdit" :controls="false" placeholder="原料宽" class="mini-dim" />
                        </template>
                      </div>
                    </div>
                    <div v-else-if="row.cutting_mode === 'length'" class="length-cut-fields">
                      <div class="cut-options-row">
                        <el-select v-model="row.cutting_quantity_basis" size="mini" :disabled="!canEdit" class="cut-basis-select" @change="changeCuttingBasis(row)">
                          <el-option label="按总用量" value="total_length" />
                          <el-option label="按单段尺寸" value="dimensions_pieces" />
                        </el-select>
                        <template v-if="['m', 'root'].includes(cuttingUnit(row))">
                          <span class="stock-label">原长 mm</span>
                          <el-input-number v-model="row.stock_dimensions.length_mm" size="mini" :min="0.01" @change="clearCutSnapshot(row)" :precision="2" :disabled="!canEdit" :controls="false" placeholder="原料长" title="原料标准长度（mm）" class="mini-dim" />
                        </template>
                      </div>
                      <div class="cut-input-group">
                        <template v-if="row.cutting_quantity_basis === 'total_length'">
                          <el-input-number :value="metresValue(row.total_length_mm)" size="mini" :min="0.00001" :max="9999999.99999" :precision="5" :disabled="!canEdit" :controls="false" placeholder="每份总用量" class="length-total-input" @change="setTotalLength(row, $event)" />
                          <span class="unit-text">m / 份</span>
                        </template>
                        <template v-else>
                          <el-input-number v-model="row.cut_length_mm" size="mini" :min="0.01" @change="clearCutSnapshot(row)" :precision="2" :disabled="!canEdit" :controls="false" placeholder="长度" title="每段长度（mm）" />
                          <span class="unit-text">mm ×</span>
                          <el-input-number v-model="row.piece_qty" size="mini" :min="1" @change="clearCutSnapshot(row)" :precision="0" :disabled="!canEdit" :controls="false" placeholder="段数" title="每份段数" />
                          <span class="unit-text">段</span>
                        </template>
                      </div>
                    </div>
                    <span v-else class="ordinary-material-tag">—</span>
                    <small v-for="warning in cutPreviews[$index].warnings" :key="warning" class="cut-warning">{{ warning }}</small>
                  </template>
                </el-table-column>
                <el-table-column label="定额用量" width="145" align="center">
                  <template slot="header">
                    <span class="required-head">定额用量</span>
                  </template>
                  <template slot-scope="{ row, $index }">
                    <span class="line-field-label required-head">定额用量</span>
                    <el-input-number
                      :value="cutPreviews[$index].quantity"
                      size="mini"
                      :min="0"
                      :precision="4"
                      :disabled="!canEdit || !cutPreviews[$index].manual"
                      :controls="false"
                      placeholder="填写用量"
                      class="qty-number-input"
                      @change="row.qty = $event"
                    />
                    <small v-if="isCuttingLine(row)" class="auto-calc-tag">{{ cutPreviews[$index].manual ? '按数量填写' : '按尺寸换算' }}</small>
                    <label class="quantity-extra"><span>损耗 %</span><el-input-number v-model="row.loss_rate" size="mini" :min="0" :max="100" :precision="2" :disabled="!canEdit" :controls="false" /></label>
                    <label class="quantity-extra"><span>固定量</span><el-input-number v-model="row.fixed_qty" size="mini" :min="0" :precision="4" :disabled="!canEdit" :controls="false" /></label>
                  </template>
                </el-table-column>
                <el-table-column label="用料工序" min-width="120" align="center">
                  <template slot-scope="{ row }">
                    <span class="line-field-label">用料工序</span>
                    <el-select v-model="row.operation_id" size="mini" :disabled="!canEdit" clearable filterable :placeholder="form.output_item_id ? '按路线规则' : '先选产出物料'" :no-data-text="form.output_item_id ? '适用工艺路线里没有车间工序' : '请先选择产出物料'">
                      <el-option v-for="op in lineOperationOptions" :key="op.id" :label="op.operation_name" :value="op.id">
                        <span>{{ op.operation_name }}</span>
                        <span class="operation-routing-hint">{{ op.routings.map(r => r.routing_name || r.routing_no).join('、') }}</span>
                      </el-option>
                      <!-- 已保存但已不在适用路线中的工序：只用于显示名称，不作为候选；保存时后端会要求重新选择。 -->
                      <el-option v-if="row.operation_id && !operationValid(row.operation_id)" v-show="false" :key="'selected-' + row.operation_id" :label="operationLabel(row.operation_id) + '（不在适用路线）'" :value="row.operation_id" />
                    </el-select>
                  </template>
                </el-table-column>
                <el-table-column label="子 BOM" min-width="140" align="center">
                  <template slot-scope="{ row }">
                    <span class="line-field-label">子 BOM</span>
                    <paged-record-select
                      v-if="madeComponent(row)"
                      v-model="row.child_bom_id"
                      size="mini"
                      :disabled="!canEdit"
                      clearable
                      placeholder="默认生效子BOM"
                      title="选择子 BOM"
                      :request="requestBoms"
                      :params="{ output_item_id: row.component_item_id, for_expansion: 1 }"
                      :selected-rows="row.child_bom ? [row.child_bom] : []"
                      :label="bomLabel"
                      :columns="bomColumns"
                      @change="posPerfStale = true"
                    />
                    <span v-else class="muted-hint">—</span>
                  </template>
                </el-table-column>
                <el-table-column label="可替代" width="60" align="center">
                  <template slot-scope="{ row }">
                    <span class="line-field-label">可替代</span>
                    <el-checkbox v-model="row.replaceable" :disabled="!canEdit" />
                  </template>
                </el-table-column>
                <el-table-column label="备注" min-width="100">
                  <template slot-scope="{ row }">
                    <span class="line-field-label">备注</span>
                    <el-input v-model="row.remark" size="mini" :disabled="!canEdit" placeholder="工艺备注" />
                  </template>
                </el-table-column>
                <el-table-column label="操作" width="50" align="center" class-name="line-action-cell">
                  <template slot-scope="{ $index }">
                    <span class="line-field-label">操作</span>
                    <el-button :disabled="!canEdit" type="text" size="mini" class="delete-btn-link" @click="removeLine($index)">删除</el-button>
                  </template>
                </el-table-column>
              </el-table>
            </div>

            <div class="table-bottom-bar">
              <div class="bottom-tips">
                <i class="el-icon-info" />
                <span>定额用量为每 1 个产出单位的消耗量。下料尺寸或原料规格不足以换算时，请按库存基本单位填写用量。</span>
              </div>
              <div class="bottom-actions">
                <el-button :disabled="!canEdit" size="small" type="success" plain icon="el-icon-plus" @click="addLine">添加组成物料</el-button>
              </div>
            </div>
          </section>
        </el-tab-pane>
        <el-tab-pane name="rules" lazy>
          <span slot="label" :class="{ 'tab-needs-attention': validationIssue && validationIssue.tab === 'rules' }">
            条件规则 <span class="rules-count">{{ form.condition_rules.length }}</span>
          </span>
          <bom-condition-rules
            v-if="canEdit"
            :bom="form"
            :operations="lineOperationOptions"
            :cut-previews="cutPreviews"
            :nodes="standards.nodes"
            :routing="standardsMeta.routing"
            :performance-permissions="performancePermissions"
            :standards-loading="standardsLoading"
          />
          <bom-detail
            v-else-if="pageReady"
            :bom="form"
            :nodes="standards.nodes"
            :routing="standardsMeta.routing"
            :performance-permissions="performancePermissions"
          />
        </el-tab-pane>
        <el-tab-pane name="routing">
          <span slot="label" :class="{ 'tab-needs-attention': validationIssue && validationIssue.tab === 'routing' }">工艺路线与工时提成</span>
          <!-- 卡片 2.5: 工艺路线与工时提成 -->
          <section class="form-card standards-card">
            <div class="card-header">
              <div class="header-main">
                <span class="card-icon-badge"><i class="el-icon-guide" /></span>
                <div>
                  <h2 class="card-title">工艺路线与工时提成</h2>
                  <span class="card-subtitle">选择工艺路线，按路线每道节点维护准备工时、单件工时与提成方式；空白表示未设，与填 0 区分</span>
                </div>
              </div>
            </div>
            <div class="card-body">
              <div class="routing-select-row">
                <span class="routing-select-label">工艺路线</span>
                <paged-record-select
                  v-model="form.routing_id"
                  size="small"
                  clearable
                  class="routing-select"
                  :disabled="!canEdit || !form.output_item_id || standardsLoading"
                  :placeholder="form.output_item_id ? '只列出适用于产出物料的有效路线' : '请先选择产出物料'"
                  title="选择工艺路线"
                  :request="requestRoutingOptions"
                  :params="{ output_item_id: form.output_item_id }"
                  :selected-rows="standardsMeta.routing ? [standardsMeta.routing] : []"
                  :label="routingLabel"
                  :columns="routingColumns"
                  @change="id => onRoutingChange(id)"
                />
                <el-button v-if="$can('production.routing.view')" size="small" type="text" :disabled="!form.routing_id" @click="openRouting(false)">查看该路线</el-button>
                <el-button v-if="canEdit && $can('production.routing.create')" size="small" type="success" plain icon="el-icon-plus" @click="openRouting(true)">新建路线</el-button>
                <span class="muted-hint">工单默认使用这里选的路线</span>
              </div>
              <div v-if="newerRouting" class="standards-tip warn">
                <i class="el-icon-warning-outline" />
                <span>所选路线已有新版本 V{{ newerRouting.version }}，请重新选择并核对工时提成</span>
              </div>
              <div v-if="form.routing_id" v-loading="standardsLoading">
                <el-table :data="standards.nodes" :span-method="standardSpan" border size="mini" class="standards-table">
                  <el-table-column label="顺序" width="54" align="center">
                    <template slot-scope="{ row }">{{ row.sequence }}</template>
                  </el-table-column>
                  <el-table-column label="工序" min-width="100">
                    <template slot-scope="{ row }">
                      <div class="standard-node-name">
                        <b>{{ row.operation_name }}</b>
                        <small v-if="row.execution_context === 'shipment'" class="capability-note">{{ capabilitySummary(row) }}</small>
                        <el-tag v-if="row.is_default_material_operation" size="mini" type="success" effect="plain">默认接料</el-tag>
                        <el-tag v-if="!row.default_enabled" size="mini" type="info" effect="plain">默认跳过</el-tag>
                      </div>
                    </template>
                  </el-table-column>
                  <el-table-column label="所属阶段" prop="stage_name" min-width="88" align="center">
                    <template slot-scope="{ row }">
                      <span class="stage-name">{{ stageDisplayName(row) }}</span>
                    </template>
                  </el-table-column>
                  <el-table-column label="准备工时（小时/单）" class-name="setup-cell" min-width="150" align="center">
                    <template slot-scope="{ row }">
                      <el-input v-model="row.setup_hours" size="mini" :disabled="!canEdit" placeholder="未设" class="hours-input" />
                    </template>
                  </el-table-column>
                  <el-table-column label="单件工时（小时/台）" class-name="unit-cell" min-width="150" align="center">
                    <template slot-scope="{ row }">
                      <el-input v-model="row.unit_hours" size="mini" :disabled="!canEdit" placeholder="未设" class="hours-input" />
                    </template>
                  </el-table-column>
                  <el-table-column v-if="perfView" label="提成方式" class-name="mode-cell" min-width="188" align="center">
                    <template slot-scope="{ row }">
                      <el-radio-group v-model="row.performance_mode" size="mini" class="perf-mode-group" :disabled="!canEdit || !perfEdit || row.price_locked">
                        <el-radio-button label="inherit">沿用模板</el-radio-button>
                        <el-radio-button label="override">自定义</el-radio-button>
                        <el-radio-button label="zero">不计</el-radio-button>
                      </el-radio-group>
                    </template>
                  </el-table-column>
                  <el-table-column v-if="perfView" label="计酬方式与单价 / 比例" min-width="168" align="center">
                    <template slot-scope="{ row }">
                      <bom-pricing-input v-if="row.performance_mode === 'override'" :row="row" :disabled="!canEdit || !perfEdit" />
                      <span v-else class="rate-static">{{ row.performance_mode === 'zero' ? '0' : '—' }}</span>
                    </template>
                  </el-table-column>
                  <el-table-column v-if="perfView" label="生效结果" min-width="160" align="center">
                    <template slot-scope="{ row }">
                      <span class="std-pill" :class="resolvedDisplay(row).type">{{ resolvedDisplay(row).text }}</span>
                    </template>
                  </el-table-column>
                </el-table>
                <div class="standards-summary">
                  <span>工时：<b>{{ standardsSummary.statusText }}</b></span>
                  <span>每台标准人时 <b>{{ standardsSummary.unitHours }}</b> 小时 + 每张工单准备 <b>{{ standardsSummary.setupHours }}</b> 小时</span>
                  <span v-if="perfView">本级比例合计：<b>{{ standardsSummary.perfTotalRate }}%</b> · 计件 {{ standardsSummary.pieceCount }} 道（{{ standardsSummary.perfConfigured }} / {{ standards.nodes.length }} 道已确定）<template v-if="standardsSummary.perfMissing">，{{ standardsSummary.perfMissing }} 道未确定，合计仅含已确定比例</template></span>
                  <span class="muted-hint">工时未设、提成未配置都不阻止生产，只提示</span>
                </div>
              </div>
              <div v-else class="muted-hint standards-empty">
                {{ form.output_item_id ? (hasMadeComponents ? '未选本级工艺路线（本级不维护工时与提成），下方仍可配置半成品整套提成' : '未选本级工艺路线，本级不维护工时与提成。') : '请先选择产出物料，再选择工艺路线。' }}
              </div>

              <!-- 半成品工序提成（整机整套）：位置来自服务端 position_performance 树 -->
              <div v-if="perfView" class="standards-summary">
                <span>本级比例合计：<b>{{ standardsSummary.perfTotalRate }}%</b></span>
                <span>半成品整套比例合计：<b>{{ posPerfStale ? '待保存刷新' : positionPerformanceSummary.perfTotalRate + '%' }}</b></span>
                <span>比例总计（本级 + 半成品整套）：<b>{{ posPerfStale ? '待保存刷新' : wholePerformanceTotal + '%' }}</b></span>
                  <span v-if="!posPerfStale">固定计件 <b>{{ standardsSummary.pieceCount + positionPerformanceSummary.pieceCount }}</b> 道，按各自有效件数计提</span>
                <span v-if="!posPerfStale && positionPerformanceSummary.perfMissing" class="muted-hint">半成品 {{ positionPerformanceSummary.perfMissing }} 道工序未确定，合计仅含已确定比例</span>
                <span v-if="!posPerfStale && posPerfPositions.some(pos => pos.reason)" class="muted-hint">部分半成品缺少子 BOM 或路线，整套合计尚不完整</span>
              </div>
              <div v-if="perfView && posPerfPositions.length" class="pos-perf">
                <div class="pos-perf-head">
                  <span class="pos-perf-title">半成品工序提成（整机整套）</span>
                  <span class="muted-hint">半成品自己的 BOM 提成只在它单独销售时使用；随整机使用时按这里计算。</span>
                </div>
                <div v-if="posPerfStale" class="muted-hint pos-perf-stale">保存后刷新半成品位置</div>
                <div v-for="pos in posPerfPositions" :key="pos.position_path" class="pos-block" :style="{ marginLeft: (pos.depth * 20) + 'px' }">
                  <div class="pos-head" @click="$set(posPerfExpanded, pos.position_path, posPerfExpanded[pos.position_path] === false)">
                    <i :class="posPerfExpanded[pos.position_path] === false ? 'el-icon-arrow-right' : 'el-icon-arrow-down'" />
                    <span class="pos-name">{{ pos.item_name }}</span>
                    <span class="muted-hint">× {{ pos.qty_per_root }}</span>
                    <el-tag v-if="pos.child_bom" size="mini" type="success" effect="plain" class="pos-bom-tag">{{ pos.child_bom.bom_no }} {{ pos.child_bom.version }}</el-tag>
                    <span v-else class="muted-hint">{{ pos.reason || '无子 BOM' }}</span>
                  </div>
                  <div v-if="posPerfExpanded[pos.position_path] !== false && pos.nodes.length" class="pos-rows">
                    <div v-for="n in pos.nodes" :key="pos.position_path + '|' + n.operation_id + '|' + n.occurrence" class="pos-row">
                      <span class="pos-op-name">{{ stageDisplayName(n) }} · {{ n.operation_name }}</span>
                      <span class="pos-occ muted-hint">第 {{ n.occurrence }} 次</span>
                      <el-radio-group v-model="posPerfEdit(pos, n).performance_mode" size="mini" class="perf-mode-group" :disabled="!canEdit || !perfEdit || posPerfEdit(pos, n).price_locked">
                        <el-radio-button label="inherit">沿用模板</el-radio-button>
                        <el-radio-button label="override">自定义</el-radio-button>
                        <el-radio-button label="zero">不计</el-radio-button>
                      </el-radio-group>
                      <bom-pricing-input v-if="posPerfEdit(pos, n).performance_mode === 'override'" :row="posPerfEdit(pos, n)" :disabled="!canEdit || !perfEdit" />
                      <span v-else class="rate-static">{{ posPerfEdit(pos, n).performance_mode === 'zero' ? '0' : '—' }}</span>
                      <span class="std-pill" :class="resolvedDisplay(posPerfEdit(pos, n)).type">{{ resolvedDisplay(posPerfEdit(pos, n)).text }}</span>
                    </div>
                  </div>
                </div>
              </div>
            </div>
          </section>
        </el-tab-pane>
        <el-tab-pane name="drawings">
          <span slot="label" :class="{ 'tab-needs-attention': validationIssue && validationIssue.tab === 'drawings' }">技术图纸与备注</span>
          <section class="form-card">
            <div class="card-header">
              <div class="header-main">
                <span class="card-icon-badge"><i class="el-icon-document" /></span>
                <h2 class="card-title">技术图纸与备注</h2>
              </div>
            </div>
            <div class="card-body drawing-remark-body">
              <technical-drawing-source-panel
                v-if="form.id"
                :source="{ type: 'bom', id: form.id, version: drawingSourceVersion, position_uid: '' }"
                :source-label="'BOM · ' + form.bom_no"
                :editable="canEdit && ['draft', 'inactive'].includes(form.status) && !form.submitted_at"
              />
              <div v-else class="drawing-save-tip">
                <i class="el-icon-info" />
                <span>先点击底部「保存草稿」即可留在当前页直接上传图纸</span>
              </div>
              <div class="form-field-unit">
                <label class="field-label">补充备注</label>
                <el-input v-model="form.remark" type="textarea" :rows="3" :disabled="!canEdit" placeholder="请输入本 BOM 方案的补充工艺说明、适用产线或其他备注..." class="full-width" />
              </div>
            </div>
          </section>
        </el-tab-pane>
      </el-tabs>
    </div>

    <!-- 底部固定吸底操作栏 (全局唯一持久保存入口，完全对标 ItemForm.vue 规范) -->
    <footer v-if="pageReady" class="footer-bar">
      <div class="footer-left">
        <div class="footer-target-info">
          <span class="footer-icon"><i class="el-icon-tickets" /></span>
          <span class="footer-target-name">{{ form.bom_name || '未命名 BOM 方案' }}</span>
          <span v-if="form.bom_no" class="footer-code-chip">
            <i class="el-icon-postcard" />
            <strong class="code-mono">{{ form.bom_no }}</strong>
          </span>
          <span v-if="form.version" class="footer-version-tag code-mono">
            {{ form.version }}
          </span>
        </div>
        <div role="status" class="footer-status" :class="isFormReady ? 'is-valid' : 'is-pending'">
          <i :class="isFormReady ? 'el-icon-circle-check' : 'el-icon-warning-outline'" />
          <span>{{ formValidationTip }}</span>
        </div>
      </div>
      <div v-if="canEdit" class="footer-actions">
        <div v-if="canSubmit && $can('bom.manage.toggle_status')" class="default-option">
          <el-checkbox v-model="setDefaultOnEnable" :disabled="saving || isTemporaryBom">设为默认版本</el-checkbox>
          <small v-if="isTemporaryBom">临时 BOM 不参与全局默认匹配</small>
        </div>
        <el-button
          size="small"
          icon="el-icon-folder"
          class="btn-save-draft"
          :loading="saving"
          :disabled="reserving || !!numberError"
          @click="save(false)"
        >
          保存草稿
        </el-button>
        <el-button
          v-if="canSubmit"
          type="success"
          size="small"
          icon="el-icon-check"
          class="btn-theme-submit"
          :loading="saving"
          :disabled="reserving || !!numberError"
          @click="save(true)"
        >
          保存并启用
        </el-button>
      </div>
    </footer>

    <bom-item-picker master-data :picker="picker" :can-edit="canEdit" :current-single-picked-item-id="currentSinglePickedItemId" :disabled-reason="itemDisableReason" @select="selectItem" @confirm="confirmPickerItems" />
    <el-dialog
      :visible.sync="routingDialog.visible"
      :title="routingDialog.create ? '新建工艺路线' : '查看工艺路线'"
      append-to-body
      top="4vh"
      width="min(1220px, calc(100vw - 32px))"
      :close-on-click-modal="false"
      custom-class="bom-routing-modal-dialog"
      :before-close="closeRoutingDialog"
    >
      <production-routing-form
        v-if="routingDialog.visible"
        :key="routingDialog.key"
        ref="routingDialogForm"
        embedded
        :routing-id="routingDialog.create ? null : form.routing_id"
        :readonly="!routingDialog.create"
        :initial-applicable-items="routingDialog.create && form.output_item ? [form.output_item] : []"
        @cancel="closeRoutingDialog()"
        @saved="handleRoutingDialogSaved"
      />
    </el-dialog>
  </div>
</template>

<script>
import { capabilitySummary } from '@/utils/shipmentCapabilities'
import { stageDisplayName, stageSpanMethod } from '@/utils/operationStages'
import cachedPageRoute from '@/utils/cachedPageRoute'
import { safeUuid } from '@/utils/id'
import BomConditionRules from '@/components/bom/BomConditionRules.vue'
import BomPricingInput from '@/components/bom/BomPricingInput.vue'
import { isPieceRate, pricingInputs, pricingPayload, pricingText } from '@/utils/performance-pricing'
import { rulePayload, ruleIssue, isOperationAction, standardInputs, standardPayload, standardIssue, pricingIssue } from '@/components/bom/conditionRules'
import BomDetail from './BomDetail.vue'
import PagedRecordSelect from '@/components/common/PagedRecordSelect.vue'
import BomItemPicker, { createBomItemPicker } from '@/components/bom/BomItemPicker.vue'
import ProductionRoutingForm from '@/views/erp/production/ProductionRoutingForm.vue'
import TechnicalDrawingSourcePanel from '@/components/technical-drawings/TechnicalDrawingSourcePanel.vue'
import { listEntity } from '@/api/erp/master'
import { listBoms, getBom, saveBom, getBomOperationOptions } from '@/api/erp/bom'
import { listProductionRoutings, getProductionRouting } from '@/api/erp/production'
import { clearCreatePageReservation, reserveForCreatePage } from '@/utils/documentNumberReservation'
import { cuttingUnitKind, cuttingQuantityBasis, previewCuttingQuantity, sheetDimensions, totalLengthMetres, totalLengthMillimetres } from '@/utils/cutting-quantity.mjs'
import { executeProductionDecision, pendingProductionDecision } from '@/api/erp/production-decisions'

const formTabs = ['basic', 'materials', 'rules', 'routing', 'drawings']

const emptyLine = i => ({
  line_no: i + 1,
  component_item_id: null,
  component_item_code: '',
  component_item_name: '',
  component_item_spec: '',
  is_length_cut_material: false,
  cutting_mode: 'none',
  cutting_quantity_basis: 'dimensions_pieces',
  total_length_mm: null,
  standard_stock_length_mm: null,
  stock_dimensions: { length_mm: undefined, width_mm: undefined },
  cut_length_mm: undefined,
  cut_width_mm: undefined,
  cut_thickness_mm: undefined,
  allow_cut_rotation: false,
  piece_qty: undefined,
  qty: 1,
  unit_id: null,
  loss_rate: 0,
  fixed_qty: 0,
  replaceable: false,
  remark: '',
  operation_id: null,
  child_bom_id: null
})

export default {
  mixins: [cachedPageRoute],
  components: { BomPricingInput, PagedRecordSelect, BomItemPicker, TechnicalDrawingSourcePanel, ProductionRoutingForm, BomConditionRules, BomDetail },
  name: 'BomForm',
  data: () => ({
    activeTab: 'basic',
    pendingPicker: false,
    routingDialog: { visible: false, create: true, key: 0 },
    initializing: false,
    loadError: '',
    reserving: false,
    numberError: '',
    pageReady: false,
    hydratingDetail: false,
    pageLoadSeq: 0,
    routingLoadSeq: 0,
    skuLinkSeq: 0,
    skuLinkLoading: false,
    selectedSku: null,
    drawingSourceVersion: null,
    operationOptions: [],
    operationNames: {},
    operationOptionsSeq: 0,
    posPerf: [],
    posPerfEdits: {},
    posPerfExpanded: {},
    posPerfStale: false,
    form: {
      bom_no: '',
      bom_name: '',
      product_id: null,
      sku_id: null,
      output_item_id: null,
      output_item: null,
      routing_id: null,
      bom_type: 'standard',
      version: 'V1.0',
      effective_date: '',
      expire_date: '',
      source_product_id: null,
      source_sku_id: null,
      source_standard_bom_id: null,
      custom_description: '',
      remark: '',
      status: 'draft',
      submitted_at: null,
      option_definitions: [],
      condition_rules: [],
      items: [emptyLine(0)]
    },
    units: [],
    routingCheckSeq: 0,
    routingColumns: [{ prop: 'routing_no', label: '路线编码' }, { prop: 'routing_name', label: '路线名称' }, { prop: 'version', label: '版本' }, { prop: 'status', label: '状态', format: row => ({ draft: '草稿', active: '已生效', retired: '已退役' })[row.status] || row.status }],
    lastRoutingId: null,
    standardsLoading: false,
    standards: { nodes: [] },
    standardsMeta: { routing: null, newer_routing: null },
    savedStandards: { routing_id: null, nodes: [], newer_routing: null },
    performancePermissions: { view: false, edit: false },
    bomColumns: [{ prop: 'bom_no', label: 'BOM编码' }, { prop: 'bom_name', label: 'BOM名称' }, { prop: 'version', label: '版本' }],
    numberReservation: null,
    setDefaultOnEnable: false,
    saving: false,
    pickerMode: 'component',
    pickers: { output: createBomItemPicker('output'), component: createBomItemPicker('component') }
  }),
  watch: {
    // 每张 BOM 独立缓存，只有本页显式改变的有效 tab 才能覆盖用户当前的页签。
    'pageRoute.query.tab'(tab, previous) {
      if (tab !== previous && formTabs.includes(tab)) this.activeTab = tab
    },
    // 用料工序候选来自产出物料的适用工艺路线；换产出物料时，原绑定不在新路线里的行改回按路线规则。
    'form.output_item_id'(value, oldValue) {
      if (this.hydratingDetail || this.initializing) return
      this.loadOperationOptions({ clearInvalid: Boolean(oldValue) && Number(value) !== Number(oldValue) })
      this.onOutputItemForRouting(value, oldValue)
    }
  },
  computed: {
    standardSpan() { return stageSpanMethod(this.standards.nodes) },
    isEdit() {
      return Boolean(this.form.id || this.pageRoute.params.id)
    },
    hasEditPermission() { return this.$can(this.isEdit ? 'bom.manage.edit' : 'bom.manage.create') },
    canEdit() {
      if (this.initializing || !this.pageReady) return false
      if (!this.isEdit) return this.$can('bom.manage.create')
      return this.$can('bom.manage.edit') && !this.form.deleted_at && ['draft', 'inactive'].includes(this.form.status)
    },
    canSubmit() {
      return this.canEdit && this.$can('bom.manage.edit')
    },
    isCustomBom() {
      return this.form.bom_type === 'custom'
    },
    isTemporaryBom() {
      return this.form.bom_type === 'temporary'
    },
    currentPosPerfRoots() {
      return this.posPerf.filter(pos => this.form.items.some(row => this.madeComponent(row) && (
        row.position_uid ? row.position_uid === pos.position_path.split('/')[0]
          : !Object.prototype.hasOwnProperty.call(row, 'position_uid') && Number(row.id || row.bom_item_id) === Number(pos.bom_item_id) && Number(row.component_item_id) === Number(pos.item_id)
      )))
    },
    posPerfPositions() {
      const out = []
      const walk = (list, depth) => (list || []).forEach(pos => {
        out.push({ ...pos, depth })
        walk(pos.children, depth + 1)
      })
      walk(this.currentPosPerfRoots, 0)
      return out
    },
    bomTypeLabel() {
      const map = { standard: '标准 BOM', custom: '定制 BOM', trial: '试制 BOM', temporary: '临时 BOM' }
      return map[this.form.bom_type] || '标准 BOM'
    },
    isFormReady() {
      return this.canEdit && !this.reserving && !this.validationIssue
    },
    hasCuttingLines() {
      return this.form.items.some(row => this.isCuttingLine(row))
    },
    cutPreviews() {
      return this.form.items.map(row => {
        if (!this.isCuttingLine(row)) return { manual: true, quantity: row.qty, warnings: [] }
        const result = previewCuttingQuantity(row, this.rowUnit(row))
        const snapshot = row.cutting_quantity_snapshot
        const warnings = new Set([...(result.warnings || []), ...(snapshot?.warnings || [])])
        // 工单追加配料或拆分工序后，原尺寸仍可追溯，但实际用量不能被旧尺寸反算覆盖。
        if (snapshot?.quantity_source === 'manual' && !result.manual) {
          warnings.add('已按实际配料记录用量，修改尺寸后将重新换算。')
          return { manual: true, keepActual: true, quantity: row.qty, warnings: [...warnings] }
        }
        return { ...result, warnings: [...warnings] }
      })
    },
    hasMadeComponents() {
      return this.posPerfPositions.length > 0 || this.form.items.some(row => row.component_item_id && this.madeComponent(row))
    },
    validationIssue() {
      const issue = (tab, text) => ({ tab, text })
      if (this.numberError) return issue('basic', '请在基础与产出中重新获取 BOM 编号')
      if (!String(this.form.bom_name || '').trim()) return issue('basic', '请填写 BOM 方案名称')
      if (!this.form.bom_type) return issue('basic', '请选择 BOM 类型')
      if (!String(this.form.version || '').trim()) return issue('basic', '请填写版本号')
      if (!this.form.output_item_id) return issue('basic', '请选择最终产出物料')
      if (this.skuLinkLoading) return issue('basic', '正在核对 SKU 默认产出物料')
      if (Boolean(this.form.product_id) !== Boolean(this.form.sku_id)) return issue('basic', '归属商品和关联 SKU 必须同时填写，或同时留空')
      if (this.form.sku_id) {
        const sku = this.selectedSku
        if (!sku || Number(sku.id) !== Number(this.form.sku_id)) return issue('basic', '请重新选择关联 SKU 以核对归属商品')
        if (Number(sku.product_id || (sku.product && sku.product.id)) !== Number(this.form.product_id)) return issue('basic', '关联 SKU 不属于所选归属商品，请重新选择')
        if (Array.isArray(sku.item_relations) && !sku.item_relations.some(relation => relation.status === 'active' && relation.is_primary && Number(relation.item_id) === Number(this.form.output_item_id))) return issue('basic', '产出物料不是关联 SKU 的有效主物料，请重新选择')
      }
      if (this.isCustomBom && (!this.form.source_product_id || !this.form.source_sku_id || !this.form.source_standard_bom_id)) return issue('basic', '定制 BOM 请补齐来源商品、来源 SKU 和来源标准 BOM')
      if (!this.form.items.length) return issue('materials', '请至少添加 1 行组成物料')
      for (const [index, row] of this.form.items.entries()) {
        const prefix = `第 ${index + 1} 行${row.component_item_name ? '「' + row.component_item_name + '」' : ''}`
        if (!row.component_item_id) return issue('materials', `${prefix}尚未选择物料`)
        if (Number(row.component_item_id) === Number(this.form.output_item_id)) return issue('materials', `${prefix}不能与产出物料相同`)
        const { quantity, error } = this.cutPreviews[index]
        if (error) return issue('materials', `${prefix}：${error}`)
        if (!Number.isFinite(Number(quantity)) || !(Number(quantity) > 0)) return issue('materials', `${prefix}定额用量必须大于 0`)
        if (Number(quantity) > 9999999999.9999) return issue('materials', `${prefix}定额用量超出可记录范围`)
      }
      if (this.standardsLoading) return issue('routing', '正在加载工艺路线节点，请稍候保存')
      const ruleError = ruleIssue(this.form, this.lineOperationOptions, this.standards.nodes, this.perfEdit)
      if (ruleError) return issue('rules', ruleError)
      const standardsError = this.standardsValidationError()
      return standardsError ? issue('routing', standardsError) : null
    },
    perfView() {
      return Boolean(this.performancePermissions.view)
    },
    perfEdit() {
      return this.perfView && Boolean(this.performancePermissions.edit)
    },
    newerRouting() {
      return this.form.routing_id && this.standardsMeta.newer_routing ? this.standardsMeta.newer_routing : null
    },
    // 明细行的用料工序候选：已选路线时只留该路线生产节点对应的工序，未选路线时保持全部适用工序。
    lineOperationOptions() {
      if (!this.form.routing_id || this.standardsLoading) return this.operationOptions
      const ids = new Set(this.standards.nodes.filter(node => node.execution_context !== 'shipment').map(node => Number(node.operation_id)))
      return this.operationOptions.filter(op => ids.has(Number(op.id)))
    },
    standardsSummary() {
      const nodes = this.standards.nodes
      const total = nodes.length
      const unset = nodes.filter(row => String(row.setup_hours).trim() === '' || String(row.unit_hours).trim() === '').length
      const statusText = !total ? '未设' : (unset === 0 ? '完整' : (unset === total ? '未设' : `部分设置（${unset} 道未设）`))
      const unitHours = Number(nodes.reduce((sum, row) => sum + (Number(row.unit_hours) || 0), 0).toFixed(4))
      const setupHours = Number(nodes.reduce((sum, row) => sum + (Number(row.setup_hours) || 0), 0).toFixed(4))
      return { statusText, unitHours, setupHours, ...this.summarizePerformance(nodes) }
    },
    positionPerformanceSummary() {
      return this.summarizePerformance(this.posPerfPositions.flatMap(pos => (pos.nodes || []).map(node => this.posPerfEdit(pos, node))))
    },
    wholePerformanceTotal() {
      return Number((this.standardsSummary.perfTotalRate + this.positionPerformanceSummary.perfTotalRate).toFixed(4))
    },
    formValidationTip() {
      if (!this.canEdit) return '当前方案只读'
      if (this.reserving && !this.validationIssue) return '请等待 BOM 编号生成后保存'
      return this.validationIssue ? this.validationIssue.text : '可保存草稿或保存并启用'
    },
    outputItemLabel() {
      return this.form.output_item ? [this.form.output_item.item_code, this.form.output_item.item_name, this.form.output_item.spec].filter(Boolean).join('　') : '请选择产出物料'
    },
    outputUnitName() {
      if (!this.form.output_item || !this.form.output_item.unit) return '—'
      const unit = this.form.output_item.unit.standard_unit || this.form.output_item.unit.standardUnit || this.form.output_item.unit
      return `${unit.unit_code || ''} ${unit.unit_name || ''}`.trim() || '—'
    },
    displayStatusText() {
      return this.statusText(this.form.status || 'draft')
    },
    displayStatusType() {
      return ({ active: 'success', inactive: 'info', archived: 'info', draft: 'warning' })[this.form.status] || 'info'
    },
    todayDate() {
      const now = new Date()
      const y = now.getFullYear()
      const m = String(now.getMonth() + 1).padStart(2, '0')
      const d = String(now.getDate()).padStart(2, '0')
      return `${y}-${m}-${d}`
    },
    picker() { return this.pickers[this.pickerMode] },
    currentSinglePickedItemId() {
      if (this.picker.multiple) return null
      if (this.picker.mode === 'output') return this.form.output_item_id || null
      const row = this.form.items[this.picker.index]
      return (row && row.component_item_id) || null
    }
  },
  created() {
    this.initializePage()
  },
  activated() {
    if (this.pendingPicker) this.openRoutePicker()
  },
  beforeDestroy() {
    this.pageLoadSeq += 1
    this.routingLoadSeq += 1
    this.routingCheckSeq += 1
    this.operationOptionsSeq += 1
    this.skuLinkSeq += 1
  },
  methods: {
    capabilitySummary,
    stageDisplayName,
    async initializePage() {
      if (this.initializing) return
      const seq = ++this.pageLoadSeq
      this.initializing = true
      this.loadError = ''
      try {
        const { params, query } = this.pageRoute
        this.activeTab = formTabs.includes(query.tab) ? query.tab : 'basic'
        this.performancePermissions = { view: this.$can('master.bom.performance.view'), edit: this.$can('master.bom.performance.edit') }
        if (params.id) await this.loadDetail(params.id)
        // 新建表单已有本地初值。预占编号只影响保存，不能阻塞录入或把加载状态当成表单校验结果。
        else if (this.hasEditPermission) this.reserveBomNumber()
        if (seq === this.pageLoadSeq) this.pageReady = true
      } catch (error) {
        if (seq === this.pageLoadSeq) this.loadError = error.userMessage || 'BOM 资料加载失败，请重试'
        return
      } finally {
        if (seq === this.pageLoadSeq) this.initializing = false
      }
      if (seq !== this.pageLoadSeq) return
      // 编号或详情返回时可能已切走，避免在其他标签上弹出选料窗口。
      if (this.pageRoute.query.openPicker && this.canEdit) this.$nextTick(this.openRoutePicker)
    },
    openRoutePicker() {
      this.pendingPicker = !this.isPageRouteActive
      const { query } = this.pageRoute
      if (this.pendingPicker || !query.openPicker) return
      this.openPicker(query.pickerMode === 'output' ? 'output' : 'component', Number(query.pickerIndex || 0), query)
    },
    syncTabQuery() {
      if (!this.isPageRouteActive || this.pageRoute.query.tab === this.activeTab) return
      this.$router.replace({ path: this.pageRoute.path, query: { ...this.pageRoute.query, tab: this.activeTab } })
    },
    showValidationTab() {
      if (!this.canEdit || !this.validationIssue) return
      this.activeTab = this.validationIssue.tab
      this.syncTabQuery()
    },
    openRouting(create) {
      if (create ? !this.canEdit || !this.$can('production.routing.create') : !this.form.routing_id || !this.$can('production.routing.view')) return
      this.routingDialog = { visible: true, create, key: this.routingDialog.key + 1 }
    },
    closeRoutingDialog(done) {
      if (this.$refs.routingDialogForm && this.$refs.routingDialogForm.loading) return
      this.routingDialog.visible = false
      if (typeof done === 'function') done()
    },
    async handleRoutingDialogSaved(routing) {
      this.routingDialog.visible = false
      const outputItemId = this.form.output_item_id
      if (!outputItemId) {
        this.$message.info('工艺路线已保存，请在「基础与产出」选择产出物料后再选择该路线')
        return
      }
      if (!routing || !Number.isSafeInteger(Number(routing.id)) || Number(routing.id) <= 0) {
        await this.loadOperationOptions()
        this.$message.warning('工艺路线已保存，但未返回有效路线编号，请重新选择路线')
        return
      }
      const pageSeq = this.pageLoadSeq
      const dialogKey = this.routingDialog.key
      const previousRoutingId = this.form.routing_id
      try {
        const { data } = await listProductionRoutings({ ids: [routing.id], output_item_id: outputItemId, for_bom: 1 })
        // 弹窗关闭后仍可操作 BOM，迟到的核验结果不能覆盖后来选择或另一张单据。
        if (pageSeq !== this.pageLoadSeq || dialogKey !== this.routingDialog.key) return
        if (outputItemId !== this.form.output_item_id || previousRoutingId !== this.form.routing_id || !this.canEdit) {
          await this.loadOperationOptions()
          this.$message.info('工艺路线已保存，当前 BOM 选择已变更，请手动选择该路线')
          return
        }
        const applicable = (data.data || []).some(row => Number(row.id) === Number(routing.id))
        if (applicable) {
          this.form.routing_id = Number(routing.id)
          await this.onRoutingChange(routing.id)
        }
        if (pageSeq !== this.pageLoadSeq || dialogKey !== this.routingDialog.key) return
        await this.loadOperationOptions()
        if (pageSeq !== this.pageLoadSeq || dialogKey !== this.routingDialog.key || outputItemId !== this.form.output_item_id) return
        if (!applicable) this.$message.info('工艺路线已保存，但适用范围未包含当前产出物料，未自动回选')
        else if (Number(this.form.routing_id) === Number(routing.id) && this.lastRoutingId === Number(routing.id)) this.$message.success('已自动回选新建工艺路线，并加载工时与提成节点')
      } catch (error) {
        if (pageSeq !== this.pageLoadSeq || dialogKey !== this.routingDialog.key) return
        await this.loadOperationOptions()
        this.$message.warning(error.userMessage || '工艺路线已保存，但适用范围核验失败，请重新选择路线')
      }
    },
    onProductChange(id) {
      this.skuLinkSeq += 1
      this.skuLinkLoading = false
      const skuProductId = this.selectedSku && (this.selectedSku.product_id || (this.selectedSku.product && this.selectedSku.product.id))
      if (!id || Number(skuProductId) !== Number(id)) {
        this.form.sku_id = null
        this.selectedSku = null
      }
    },
    async onSkuChange(id, rows) {
      const seq = ++this.skuLinkSeq
      this.skuLinkLoading = false
      this.selectedSku = (rows || [])[0] || null
      if (!id || !this.selectedSku) return
      const sku = this.selectedSku
      const productId = sku.product_id || (sku.product && sku.product.id)
      if (productId) this.form.product_id = Number(productId)
      this.skuLinkLoading = true
      try {
        const candidates = this.activePrimaryRelations(sku).map(relation => relation.item).filter(candidate => this.isProductionOutput(candidate))
        let item = candidates.length === 1 ? candidates[0] : null
        if (sku.default_item_id) {
          const { data } = await listEntity('items', { ids: [sku.default_item_id], management_scope: 'factory', status: 'enabled', is_production_item: 1 })
          item = (data.data || []).find(candidate => this.isProductionOutput(candidate)) || item
        }
        if (seq !== this.skuLinkSeq || Number(id) !== Number(this.form.sku_id) || !this.canEdit || !item) return
        const previousOutputId = this.form.output_item_id
        if (previousOutputId && Number(previousOutputId) !== Number(item.id)) {
          try {
            await this.$confirm(`该 SKU 的默认产出物料为「${item.item_name}」，是否更换当前产出物料？`, '关联产出物料', { type: 'warning', confirmButtonText: '更换产出物料', cancelButtonText: '保留当前物料' })
          } catch { return }
        }
        if (seq !== this.skuLinkSeq || Number(id) !== Number(this.form.sku_id) || this.form.output_item_id !== previousOutputId || !this.canEdit) return
        this.form.output_item_id = item.id
        this.form.output_item = { ...item }
      } catch (error) {
        if (seq === this.skuLinkSeq) this.$message.error(error.userMessage || 'SKU 默认产出物料加载失败，请手动选择产出物料')
      } finally {
        if (seq === this.skuLinkSeq) this.skuLinkLoading = false
      }
    },
    isProductionOutput(item) {
      return Boolean(item && item.status === 'enabled' && item.is_production_item && ['finished_product', 'semi_finished'].includes(item.item_type) && (!item.management_scope || item.management_scope === 'factory'))
    },
    activePrimaryRelations(sku) {
      const now = Date.now()
      return (sku.item_relations || []).filter(relation => relation.status === 'active' && relation.is_primary &&
        (!relation.effective_at || Date.parse(relation.effective_at) <= now) && (!relation.expired_at || Date.parse(relation.expired_at) > now))
    },
    itemTypeText(value) {
      return ({ finished_product: '成品', semi_finished: '半成品', raw_material: '原材料', packaging: '包材', service: '服务' })[value] || value || '未分类'
    },
    async loadOperationOptions({ clearInvalid = false } = {}) {
      const itemId = this.form.output_item_id
      const seq = ++this.operationOptionsSeq
      if (!itemId) { this.operationOptions = []; return }
      try {
        const { data } = await getBomOperationOptions({ output_item_id: itemId })
        if (seq !== this.operationOptionsSeq) return
        this.operationOptions = (data.data || []).map(op => ({ ...op, id: Number(op.id) }))
        this.rememberOperations(this.operationOptions)
        if (!clearInvalid) return
        const cleared = this.form.items.filter(row => row.operation_id && !this.operationValid(row.operation_id))
        cleared.forEach(row => { row.operation_id = null })
        if (cleared.length) this.$message.warning(`产出物料已更换，${cleared.map(row => row.component_item_name || '物料').join('、')} 原指定的用料工序不在新物料的适用路线中，已改回按路线规则`)
      } catch (e) {
        if (seq === this.operationOptionsSeq) this.$message.error(e.userMessage || '用料工序候选加载失败')
      }
    },
    operationValid(id) {
      return this.lineOperationOptions.some(op => Number(op.id) === Number(id))
    },
    // 已选工序名称单独保存，候选被搜索结果替换后仍能显示名称。
    rememberOperations(rows) {
      rows.filter(op => op && op.id).forEach(op => this.$set(this.operationNames, Number(op.id), op.operation_name))
    },
    operationLabel(id) {
      return this.operationNames[Number(id)] || `工序 ${id}`
    },
    requestRoutingOptions(params) {
      // 已选记录单独回显，退役路线仍可读；候选始终由服务端限定适用范围及草稿/生效状态。
      return listProductionRoutings(params.ids ? { ids: params.ids } : { ...params, for_bom: 1, per_page: params.per_page || 10 })
    },
    routingLabel(row) { return `${row.routing_no} V${row.version} · ${row.routing_name}` },
    async onOutputItemForRouting(value, oldValue) {
      const seq = ++this.routingCheckSeq
      const changed = Boolean(oldValue) && Number(value) !== Number(oldValue)
      const routingId = this.form.routing_id
      if (!changed || !routingId) return
      try {
        const { data } = await listProductionRoutings({ ids: [routingId], output_item_id: value, for_bom: 1 })
        if (seq !== this.routingCheckSeq || routingId !== this.form.routing_id) return
        if (value && (data.data || []).length) return
      } catch (e) {
        if (seq === this.routingCheckSeq) this.$message.error(e.userMessage || '工艺路线适用范围核对失败，请重新选择路线')
        return
      }
      this.form.routing_id = null
      await this.onRoutingChange(null)
      this.$message.warning('产出物料已更换，原工艺路线不适用于新物料，已清除路线与工时提成设置')
    },
    warnStaleRuleNodes() {
      // 不按名称或工序主键猜测新路线上的对应节点，同一工序可能在不同顺序出现多次。
      const ids = new Set(this.standards.nodes.map(node => node.routing_operation_id))
      const affected = this.form.condition_rules.filter(rule => rule.actions_json.some(action =>
        isOperationAction(action.type) && action.routing_operation_id && !ids.has(Number(action.routing_operation_id))))
      if (affected.length) this.$message.warning(`路线已变更，${affected.length} 条条件规则仍引用原路线工序，请在「条件规则」中重新选择`)
    },
    async onRoutingChange(id, isRevert = false) {
      const seq = ++this.routingLoadSeq
      const previous = this.lastRoutingId
      this.standardsLoading = false
      if (!id) {
        this.standards = { nodes: [] }
        this.standardsMeta = { routing: null, newer_routing: null }
        this.lastRoutingId = null
        this.warnStaleRuleNodes()
        return
      }
      this.standardsMeta = { routing: null, newer_routing: null }
      // 选回本 BOM 已保存的路线时还原已存设置，不把未保存的节点值带到其他路线。
      if (Number(id) === Number(this.savedStandards.routing_id)) {
        this.standards = { nodes: this.buildStandardRows(this.savedStandards.nodes) }
        this.standardsMeta.routing = this.savedStandards.routing
        this.standardsMeta.newer_routing = this.savedStandards.newer_routing
        this.lastRoutingId = Number(id)
        this.warnStaleRuleNodes()
        return
      }
      this.standardsLoading = true
      try {
        const r = await getProductionRouting(id)
        if (seq !== this.routingLoadSeq) return
        this.standardsMeta.routing = r.data.data
        const nodes = (r.data.data.operations || [])
          .slice()
          .sort((a, b) => Number(a.sequence) - Number(b.sequence))
          .map(op => ({
            routing_operation_id: op.id,
            operation_id: op.operation_id,
            operation_name: (op.operation && op.operation.operation_name) || '',
            sequence: op.sequence,
            production_stage_id: op.production_stage_id,
            stage_name: op.stage_name || op.stage?.name,
            stage_code: op.stage_code || op.stage?.code,
            capabilities: op.capabilities ?? op.parameters?.capabilities,
            execution_context: op.execution_context || 'production',
            parameters: op.parameters,
            output_mode: op.output_mode,
            shipment_operation_type: op.shipment_operation_type || null
          }))
        this.standards = { nodes: this.buildStandardRows(nodes) }
        this.lastRoutingId = Number(id)
        this.warnStaleRuleNodes()
      } catch (e) {
        if (seq !== this.routingLoadSeq) return
        this.$message.error(e.userMessage || '工艺路线节点加载失败')
        // 节点拉不到就退回原选择：留下空表又保存会把已存工时提成全部清掉。
        if (isRevert) {
          this.standards = { nodes: [] }
        } else {
          this.form.routing_id = previous
          await this.onRoutingChange(previous, true)
        }
      } finally {
        if (seq === this.routingLoadSeq) this.standardsLoading = false
      }
    },
    // 页面按小时录入、按百分数录入比例；服务端分别存分钟与小数比例，空串与 0 要区分。
    buildStandardRows(nodes) {
      return (nodes || []).map(node => {
        const mode = node.performance_mode || 'inherit'
        return {
          routing_operation_id: Number(node.routing_operation_id),
          operation_id: Number(node.operation_id),
          operation_name: node.operation_name || `工序 ${node.operation_id || ''}`,
          sequence: node.sequence,
          production_stage_id: node.production_stage_id,
          stage_name: node.stage_name,
          stage_code: node.stage_code,
          capabilities: node.capabilities ?? node.parameters?.capabilities,
          execution_context: node.execution_context || 'production',
          shipment_operation_type: node.shipment_operation_type || null,
          default_enabled: (node.default_enabled ?? node.parameters?.default_enabled) !== false,
          is_default_material_operation: Boolean(node.is_default_material_operation ?? node.parameters?.is_default_material_operation),
          output_mode: node.output_mode || 'flow_only',
          ...standardInputs(node),
          performance_mode: mode,
          resolved: node.resolved || null,
          saved_mode: mode
        }
      })
    },
    posPerfEdit(pos, node) {
      const key = pos.position_path + '|' + node.operation_id + '|' + node.occurrence
      return this.posPerfEdits[key] || { performance_mode: 'inherit', ...pricingInputs(node), saved_mode: 'inherit', resolved: null }
    },
    initPosPerf(tree) {
      this.posPerf = (tree && tree.positions) || []
      this.posPerfStale = false
      const edits = {}
      const walk = list => (list || []).forEach(pos => {
        (pos.nodes || []).forEach(node => {
          const mode = node.mode || 'inherit'
          edits[pos.position_path + '|' + node.operation_id + '|' + node.occurrence] = {
            performance_mode: mode,
            ...pricingInputs(node),
            resolved: node.resolved || null,
            saved_mode: mode
          }
        })
        walk(pos.children)
      })
      walk(this.posPerf)
      this.posPerfEdits = edits
    },
    flattenPosPerf() {
      const rows = []
      const walk = list => (list || []).forEach(pos => {
        (pos.nodes || []).forEach(node => {
          const edit = this.posPerfEdit(pos, node)
          rows.push({
            position_path: pos.position_path,
            operation_id: node.operation_id,
            occurrence: node.occurrence,
            ...pricingPayload(edit)
          })
        })
        walk(pos.children)
      })
      walk(this.currentPosPerfRoots)
      return rows
    },
    madeComponent(row) {
      if (!row.component_item_id || !row.component_item || row.component_item.manufacturing_strategy === 'purchase') return false
      const type = row.component_item && row.component_item.item_type
      return !type || ['semi_finished', 'finished_product'].includes(type)
    },
    summarizePerformance(rows) {
      let total = 0
      let perfMissing = 0
      let pieceCount = 0
      for (const row of rows) {
        if (row.performance_mode === 'zero') continue
        const override = row.performance_mode === 'override'
        const price = override ? row : row.saved_mode === 'inherit' && row.resolved
        if (!price || price.source === 'missing' || (override && pricingIssue(row))) {
          perfMissing++
        } else if (isPieceRate(price)) {
          pieceCount++
        } else if (override) {
          total += Math.round(Number(price.performance_percent) * 10000)
        } else if (price.rate != null) {
          total += Math.round(Number(price.rate) * 1000000)
        } else {
          perfMissing++
        }
      }
      // 整套比例按位置汇总，固定计件取实际消耗数量，不把单价和比例混加。
      return { perfTotalRate: total / 10000, perfConfigured: rows.length - perfMissing, perfMissing, pieceCount }
    },
    resolvedDisplay(row) {
      if (row.performance_mode === 'override') {
        const issue = pricingIssue(row)
        if (issue) return { type: 'warn', text: isPieceRate(row) ? '请填写有效单价' : '请填写有效比例' }
        return { type: 'ok', text: pricingText(pricingPayload(row)) }
      }
      if (row.performance_mode === 'zero') return { type: 'zero', text: '明确不计' }
      // 由自定义切回模板时，旧的解析值仍然对应已保存的自定义方案。
      if (row.saved_mode !== 'inherit' || !row.resolved) return { type: 'muted', text: '保存后显示' }
      const resolved = row.resolved
      const text = pricingText(resolved)
      if (text === '未配置') return { type: 'warn', text }
      const template = resolved.template?.template_name || ''
      const source = { category: '分类模板「' + template + '」', default: '默认模板「' + template + '」', bom: '本 BOM' }[resolved.source]
      return { type: 'ok', text: source ? text + ' · ' + source : text }
    },
    standardsValidationError() {
      for (const [index, row] of (this.form.routing_id ? this.standards.nodes : []).entries()) {
        const issue = standardIssue(row, this.perfEdit)
        if (issue) return `第 ${index + 1} 道节点「${row.operation_name}」的${issue}`
      }
      if (this.perfEdit) {
        for (const pos of this.posPerfPositions) {
          for (const node of pos.nodes || []) {
            const edit = this.posPerfEdit(pos, node)
            const issue = pricingIssue(edit)
            if (issue) return `半成品「${pos.item_name}」工序「${node.operation_name}」（第 ${node.occurrence} 次）的${issue}`
          }
        }
      }
      return ''
    },
    async reserveBomNumber() {
      if (this.isEdit || this.reserving || this.numberReservation || !this.hasEditPermission) return
      const seq = this.pageLoadSeq
      this.reserving = true
      this.numberError = ''
      try {
        const reservation = await reserveForCreatePage('bom', '/bom/create')
        if (seq !== this.pageLoadSeq) return
        if (!reservation.document_no || !reservation.reservation_token) throw new Error('缺少 BOM 预占编号')
        this.numberReservation = reservation
        this.form.bom_no = this.numberReservation.document_no
      } catch (e) {
        if (seq === this.pageLoadSeq) this.numberError = e.userMessage || 'BOM 编号生成失败'
      } finally {
        if (seq === this.pageLoadSeq) this.reserving = false
      }
    },
    requestBoms: listBoms,
    bomLabel(row) { return [row.bom_no, row.bom_name, row.version].filter(Boolean).join(' / ') },
    async loadDetail(id = this.form.id || this.pageRoute.params.id) {
      const seq = this.pageLoadSeq
      const { data } = await getBom(id)
      if (seq !== this.pageLoadSeq) return
      await this.applyDetail(data)
      if (seq === this.pageLoadSeq) await this.loadOperationOptions()
    },
    async applyDetail(data) {
      const seq = this.pageLoadSeq
      this.hydratingDetail = true
      this.selectedSku = data.sku || null
      this.drawingSourceVersion = data.version
      this.rememberOperations((data.items || []).map(item => item.operation_binding && item.operation_binding.operation).filter(Boolean))
      this.form = {
        ...data,
        option_definitions: data.option_definitions || [],
        condition_rules: (data.condition_rules || []).map(rule => ({
          ...rule,
          actions_json: rule.actions_json.map(action => action.type === 'set_operation_standard' ? { ...action, ...standardInputs(action) } : action)
        })),
        items: (data.items || []).map((item, index) => ({
          ...item,
          position_uid: item.position_uid || safeUuid(),
          operation_id: item.operation_binding ? Number(item.operation_binding.operation_id) : null,
          component_item_spec: (item.component_item && item.component_item.spec) || '',
          line_no: index + 1,
          qty: Number(item.qty),
          loss_rate: Number(item.loss_rate),
          fixed_qty: Number(item.fixed_qty),
          is_length_cut_material: Boolean(item.component_item && item.component_item.is_length_cut_material),
          cutting_mode: (item.component_item && item.component_item.cutting_mode) || (item.component_item && item.component_item.is_length_cut_material ? 'length' : 'none'),
          cutting_quantity_basis: cuttingQuantityBasis(item),
          total_length_mm: item.cutting_quantity_snapshot?.total_length_mm ?? item.total_length_mm ?? null,
          standard_stock_length_mm: Number(item.component_item?.standard_stock_length_mm) || null,
          stock_dimensions: this.stockDimensions(item.component_item, item.cutting_quantity_snapshot?.stock_dimensions),
          cut_length_mm: Number(item.cut_length_mm) || undefined,
          cut_width_mm: Number(item.cut_width_mm) || undefined,
          cut_thickness_mm: Number(item.cut_thickness_mm) || undefined,
          allow_cut_rotation: Boolean(item.allow_cut_rotation),
          piece_qty: Number(item.piece_qty) || undefined,
          replaceable: Boolean(item.replaceable)
        }))
      }
      const standardsData = data.operation_standards || {}
      this.standards = { nodes: this.buildStandardRows(standardsData.nodes || []) }
      this.initPosPerf(data.position_performance || {})
      this.standardsMeta = { routing: standardsData.routing || null, newer_routing: standardsData.newer_routing || null }
      // 深拷贝已存节点，用户改选其他路线再选回时按这份还原，不用重新拉详情。
      this.savedStandards = {
        routing: standardsData.routing || null,
        routing_id: this.form.routing_id || null,
        nodes: JSON.parse(JSON.stringify(standardsData.nodes || [])),
        newer_routing: standardsData.newer_routing || null
      }
      this.lastRoutingId = this.form.routing_id || null
      if (data.performance_permissions) {
        this.performancePermissions = {
          view: Boolean(data.performance_permissions.view),
          edit: Boolean(data.performance_permissions.edit)
        }
      }
      await this.$nextTick()
      if (seq === this.pageLoadSeq) this.hydratingDetail = false
    },
    addLine() {
      if (!this.canEdit) return
      this.openPicker('component', this.form.items.findIndex(row => !row.component_item_id))
    },
    removeLine(index) {
      if (!this.canEdit || !this.form.items[index]) return
      if (this.form.items.length === 1) return this.$message.warning('至少保留一行物料明细')
      this.clearRuleTarget(this.form.items[index].position_uid)
      this.form.items.splice(index, 1)
      this.posPerfStale = true
      this.form.items.forEach((line, idx) => { line.line_no = idx + 1 })
    },
    openPicker(mode, index = -1, query = null) {
      if (!this.canEdit || (mode === 'output' && this.isTemporaryBom)) return
      // 两个用途各自保留筛选；只有重新打开时才清空本次选择，翻页和重置筛选均不丢勾选。
      this.pickerMode = mode
      const target = this.form.items[index]
      Object.assign(this.picker, {
        visible: true, index, multiple: mode === 'component' && (!target || !target.component_item_id),
        selected: [], rows: [], total: 0, page: 1, perPage: 10
      })
      if (query) {
        this.picker.keyword = query.pickerKeyword || ''
        this.picker.item_type = query.pickerType || ''
        this.picker.page = Number(query.pickerPage || 1)
        if (mode === 'output' && !['finished_product', 'semi_finished'].includes(this.picker.item_type)) this.picker.item_type = ''
      }
    },
    isItemDisabled(item) {
      return Boolean(this.itemDisableReason(item))
    },
    itemDisableReason(item) {
      if (this.picker.mode === 'component' && Number(item.id) === Number(this.form.output_item_id)) return '产出物料不能作为组成物料'
      if (['disabled', 'inactive'].includes(item.status)) return '停用物料不能选择'
      if (this.picker.mode === 'output' && !this.isProductionOutput(item)) return '请选择启用且可生产的成品或半成品'
      return ''
    },
    selectItem(item) {
      if (!this.canEdit) return
      if (this.isItemDisabled(item)) return this.$message.warning(this.itemDisableReason(item))
      if (this.picker.mode === 'output') {
        this.$set(this.form, 'output_item_id', item.id)
        this.$set(this.form, 'output_item', { ...item })
      } else {
        const row = this.form.items[this.picker.index]
        if (!row) return this.$message.error('请重新选择 BOM 明细行')
        this.applyComponentItem(row, item)
      }
      this.picker.visible = false
    },
    confirmPickerItems() {
      if (!this.canEdit || !this.picker.multiple || !this.picker.selected.length) return
      if (this.picker.selected.some(item => this.isItemDisabled(item))) return this.$message.warning('请移除不可选择的组成物料')
      const target = this.form.items[this.picker.index]
      if (this.picker.index >= 0 && (!target || target.component_item_id)) return this.$message.warning('明细行已变化，请重新选择组成物料')
      this.picker.selected.forEach((item, index) => {
        let row = index === 0 ? target : null
        if (!row) {
          row = emptyLine(this.form.items.length)
          this.form.items.push(row)
        }
        this.applyComponentItem(row, item)
      })
      this.picker.visible = false
    },
    clearRuleTarget(uid) {
      if (!uid) return
      // 换料和删除都会使原位置失效，不能让规则悄悄作用在同一行号的新物料上。
      const affected = this.form.condition_rules.flatMap(rule => rule.actions_json).filter(action => action.target_position_uid === uid)
      affected.forEach(action => { action.target_position_uid = null })
      if (affected.length) this.$message.warning(`原用料关联了 ${affected.length} 个动作，请在条件规则中重选用料行`)
    },
    stockDimensions(item, snapshot) {
      // 编辑已保存的 BOM 时保留当时采用的原板尺寸。数字框接收 null 会自动抬到最小值。
      const sheet = item?.cutting_mode === 'sheet'
      const defaults = sheet ? sheetDimensions(item) : { length_mm: item?.standard_stock_length_mm }
      const source = sheet && (snapshot?.length_mm || snapshot?.width_mm) ? snapshot : defaults
      return {
        ...snapshot,
        length_mm: Number(snapshot?.length_mm || source.length_mm) || undefined,
        width_mm: Number(snapshot?.width_mm || source.width_mm) || undefined,
        thickness_mm: Number(snapshot?.thickness_mm || defaults.thickness_mm) || undefined
      }
    },
    applyComponentItem(row, item) {
      const wasEmpty = !row.component_item_id
      if (Number(row.component_item_id) !== Number(item.id)) {
        this.clearRuleTarget(row.position_uid)
        this.$set(row, 'position_uid', safeUuid())
      }
      this.$set(row, 'component_item_id', item.id)
      this.$set(row, 'component_item', item)
      this.$set(row, 'child_bom_id', null)
      this.posPerfStale = true
      this.$set(row, 'component_item_code', item.item_code)
      this.$set(row, 'component_item_name', item.item_name)
      this.$set(row, 'component_item_spec', item.spec || '')
      this.$set(row, 'is_length_cut_material', Boolean(item.is_length_cut_material))
      this.$set(row, 'cutting_mode', item.cutting_mode || (item.is_length_cut_material ? 'length' : 'none'))
      this.$set(row, 'cutting_quantity_basis', 'dimensions_pieces')
      this.$set(row, 'total_length_mm', null)
      this.$set(row, 'standard_stock_length_mm', Number(item.standard_stock_length_mm) || null)
      this.$set(row, 'stock_dimensions', this.stockDimensions(item))
      this.$set(row, 'allow_cut_rotation', false)
      this.changeCuttingBasis(row)
      if (wasEmpty && this.isCuttingLine(row)) this.$set(row, 'qty', undefined)
      this.$set(row, 'unit_id', item.unit_id)
      this.$set(row, 'unit', item.unit ? { ...item.unit } : null)
    },
    async save(andSubmit = false) {
      if (this.saving || !this.canEdit || (andSubmit && !this.canSubmit)) return
      if (this.validationIssue) {
        this.showValidationTab()
        return this.$message.error(this.validationIssue.text)
      }
      const fields = ['id', 'bom_no', 'bom_name', 'product_id', 'sku_id', 'output_item_id', 'routing_id', 'bom_type', 'version', 'effective_date', 'expire_date', 'source_product_id', 'source_sku_id', 'source_standard_bom_id', 'custom_description', 'remark']
      const payload = {
        ...Object.fromEntries(fields.map(field => [field, this.form[field]])),
        ...rulePayload(this.form, this.perfEdit),
        submit_after_save: Boolean(andSubmit),
        set_default: Boolean(andSubmit && !this.isTemporaryBom && this.setDefaultOnEnable && this.$can('bom.manage.toggle_status')),
        items: this.form.items.map((line, index) => {
          const preview = this.cutPreviews[index]
          return {
            ...line,
            cutting_quantity_snapshot: undefined,
            qty: preview.quantity,
            piece_qty: preview.keepActual ? null : line.piece_qty,
            total_length_mm: preview.keepActual ? null : line.total_length_mm,
            child_bom_id: line.child_bom_id || null,
            line_no: (index + 1) * 10,
            stock_dimensions: Object.fromEntries(Object.entries(line.stock_dimensions || {}).filter(([, value]) => value != null && value !== ''))
          }
        })
      }
      // 详情返回的 operation_standards 是展示结构，保存时必须转成服务端要求的节点数组；无提成编辑权限时不提交比例字段，服务端保留原值。
      payload.operation_standards = this.form.routing_id ? this.standards.nodes.map(row => standardPayload(row, this.perfEdit)) : []
      if (this.perfEdit) payload.position_performance = this.flattenPosPerf()
      if (!this.isEdit) {
        if (!this.numberReservation) return this.$message.error('BOM 编号尚未生成，请刷新页面后重试')
        payload.reservation_token = this.numberReservation.reservation_token
        payload.creation_session_id = this.numberReservation.creation_session_id
      }
      if (!this.isCustomBom && !this.isTemporaryBom) {
        payload.source_product_id = null
        payload.source_sku_id = null
        payload.source_standard_bom_id = null
      }
      this.saving = true
      const pageSeq = this.pageLoadSeq
      const reservation = this.numberReservation
      try {
        // 服务端按完整的尺寸和件数重新计算。既有手填快照包含旧尺寸时，需用户明确确认保留实际量。
        const actualLines = this.cutPreviews.flatMap((preview, i) => preview.keepActual ? [i + 1] : [])
        if (actualLines.length) {
          try {
            await this.$confirm(`第 ${actualLines.join('、')} 行的实际配料量已单独记录。保存将保留该用量并清空原件数或总长度，避免按原尺寸重新计算。是否继续？`, '保留实际用量', { type: 'warning', confirmButtonText: '保留实际用量', cancelButtonText: '返回编辑' })
          } catch { return }
          if (pageSeq !== this.pageLoadSeq) return
        }
        const decisionKey = 'bom_save_' + (this.form.id || this.numberReservation.creation_session_id)
        const pending = pendingProductionDecision(decisionKey)
        if (pending) {
          const previous = { ...pending }
          delete previous.client_command_id
          if (JSON.stringify(previous) !== JSON.stringify(payload)) return this.$message.warning('上次保存结果尚未确认，请先刷新核对 BOM 状态；继续重试时须保持上次内容和操作一致。')
        }
        const { data } = await executeProductionDecision(decisionKey, payload, saveBom)
        const wasNew = !payload.id
        const savedId = data.data.id
        if (wasNew) clearCreatePageReservation(reservation)
        if (pageSeq !== this.pageLoadSeq) return
        this.$message.success(data.message || 'BOM 草稿已保存')
        if (andSubmit) {
          if (!this.isPageRouteActive) return this.$emit('form-finished', this.$vnode.key)
          this.$router.push({ path: '/bom/boms', query: { view_id: savedId } })
          return
        }
        // 先接纳保存成功的身份和完整响应；随后刷新失败也不能再次创建或误报保存失败。
        await this.applyDetail(data.data)
        if (pageSeq !== this.pageLoadSeq) return
        try {
          // 新建转编辑后由新路径实例读取详情，原地保存才在本实例刷新。
          if (wasNew) {
            if (!this.isPageRouteActive) return this.$emit('form-finished', this.$vnode.key)
            await this.$router.replace({ path: `/bom/${savedId}/edit`, query: { tab: this.activeTab } })
          } else await this.loadDetail(savedId)
        } catch (error) {
          if (pageSeq === this.pageLoadSeq) this.$message.warning(error.userMessage || '草稿已保存，最新详情刷新失败，请刷新当前页重试')
        }
      } catch (error) {
        if (pageSeq === this.pageLoadSeq) this.$message.error(error.userMessage || 'BOM 保存失败，请稍后重试')
      } finally {
        if (pageSeq === this.pageLoadSeq) this.saving = false
      }
    },

    rowUnit(row) {
      const unit = row.unit || row.component_item?.unit || this.units.find(unit => Number(unit.id) === Number(row.unit_id)) || (row.component_item?.cutting_measure_role && row.component_item)
      return unit && unit.is_legacy && unit.standard_unit ? unit.standard_unit : unit
    },
    isCuttingLine(row) {
      return ['length', 'sheet'].includes(row.cutting_mode)
    },
    cuttingUnit(row) {
      return cuttingUnitKind(this.rowUnit(row))
    },
    metresValue(value) { const text = totalLengthMetres(value); return text === '' ? undefined : Number(text) },
    setTotalLength(row, value) {
      this.clearCutSnapshot(row)
      this.$set(row, 'total_length_mm', totalLengthMillimetres(value))
    },
    changeCuttingBasis(row) {
      this.clearCutSnapshot(row)
      this.$set(row, 'total_length_mm', null)
      for (const key of ['cut_length_mm', 'cut_width_mm', 'cut_thickness_mm', 'piece_qty']) this.$set(row, key, undefined)
      this.$set(row, 'allow_cut_rotation', false)
    },
    clearCutSnapshot(row) {
      if (row.cutting_quantity_snapshot) this.$set(row, 'cutting_quantity_snapshot', null)
    },
    lineUnitName(row) {
      const unit = this.rowUnit(row)
      return unit ? `${unit.unit_name}${unit.unit_symbol ? `（${unit.unit_symbol}）` : ''}` : '-'
    },
    statusText(value) {
      return ({ draft: '草稿', active: '启用', inactive: '已停用', archived: '已归档' })[value] || value
    }
  }
}
</script>

<style scoped>
.bom-form-page ::v-deep .el-loading-spinner .path {
  stroke: #008b4b;
}
.bom-form-page ::v-deep .el-icon-loading,
.bom-form-page ::v-deep .el-loading-text,
.number-error .el-button {
  color: #008b4b;
}
.number-error {
  color: #b45309;
  font-size: 12px;
  overflow-wrap: anywhere;
}
.bom-form-page ::v-deep .el-checkbox__input.is-checked .el-checkbox__inner,
.bom-form-page ::v-deep .el-checkbox__input.is-indeterminate .el-checkbox__inner {
  background-color: #008b4b;
  border-color: #008b4b;
}
.bom-form-page ::v-deep .el-checkbox__input.is-checked + .el-checkbox__label {
  color: #008b4b;
}
.bom-form-page ::v-deep .el-checkbox__inner:hover,
.bom-form-page ::v-deep .el-checkbox__input.is-focus .el-checkbox__inner {
  border-color: #008b4b;
}
.bom-form-page {
  min-width: 0;
  max-width: 100%;
  min-height: calc(100vh - 54px);
  padding: 14px 20px 80px;
  background: #f5f7fa;
  color: #1f2937;
  font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "PingFang SC", "Hiragino Sans GB", "Microsoft YaHei", sans-serif;
  box-sizing: border-box;
}

.bom-form-page *,
.bom-form-page *::before,
.bom-form-page *::after {
  box-sizing: border-box;
}

.bom-form-tabs,
.form-card,
.card-body,
.header-main {
  min-width: 0;
}

.bom-form-tabs ::v-deep .el-tabs__header {
  margin: 0 0 12px;
  padding: 0 16px;
  background: #ffffff;
  border-radius: 8px;
}

.bom-form-tabs ::v-deep .el-tabs__item.is-active,
.bom-form-tabs ::v-deep .el-tabs__item:hover,
.routing-select-row ::v-deep .el-button--text {
  color: #008b4b;
}

.bom-form-tabs ::v-deep .el-tabs__active-bar {
  background: #008b4b;
}

.rules-count {
  display: inline-block;
  padding: 0 6px;
  border-radius: 10px;
  background: #f0fdf4;
  color: #00763f;
  font-size: 12px;
  line-height: 18px;
}

.bom-form-tabs ::v-deep .el-tabs__nav-wrap::after {
  height: 1px;
  background: #e2e8f0;
}

.tab-needs-attention::after {
  content: '';
  display: inline-block;
  width: 6px;
  height: 6px;
  margin-left: 5px;
  border-radius: 50%;
  background: #f59e0b;
  vertical-align: middle;
}

.drawing-remark-body {
  display: flex;
  flex-direction: column;
  gap: 20px;
}

.drawing-save-tip {
  display: flex;
  align-items: center;
  gap: 8px;
  padding: 14px;
  border-radius: 6px;
  color: #64748b;
  background: #f8fafc;
  font-size: 13px;
}

/* 高清等宽数字与编码字体规范 */
.code-mono {
  font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "PingFang SC", "Microsoft YaHei", sans-serif !important;
  font-variant-numeric: tabular-nums;
  font-weight: 600;
  letter-spacing: 0.5px;
}

/* 顶部轻量头部 (对标 ItemForm.vue 规范) */
.page-head {
  display: flex;
  flex-wrap: wrap;
  gap: 10px;
  justify-content: space-between;
  align-items: center;
  margin-bottom: 10px;
}

.head-left {
  display: flex;
  align-items: center;
  gap: 12px;
  min-width: 0;
  max-width: 100%;
  flex: 1;
}

.head-icon {
  width: 38px;
  height: 38px;
  border-radius: 8px;
  background: #f0fdf4;
  color: #008b4b;
  display: grid;
  place-items: center;
  font-size: 20px;
  border: 1px solid #bbf7d0;
  flex-shrink: 0;
}

.head-title-wrap {
  display: flex;
  flex-direction: column;
  min-width: 0;
  flex: 1;
}

.title-row {
  display: flex;
  align-items: center;
  gap: 8px;
  flex-wrap: wrap;
}

.title-row .el-tag {
  max-width: 100%;
  overflow: hidden;
  text-overflow: ellipsis;
  box-sizing: border-box;
}

.page-title {
  margin: 0;
  font-size: 18px;
  font-weight: 700;
  color: #111827;
}

.head-tag {
  font-weight: 500;
}

.head-code-chip {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  background: #f0fdf4;
  border: 1px solid #bbf7d0;
  padding: 2px 8px;
  border-radius: 4px;
  color: #00763f;
  font-size: 13px;
  max-width: 100%;
  min-width: 0;
  box-sizing: border-box;
}

.head-code-chip strong {
  min-width: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.bom-form-page ::v-deep .line-number-head .cell {
  white-space: nowrap;
}

.head-actions {
  display: flex;
  flex-wrap: wrap;
  min-width: 0;
  align-items: center;
  gap: 10px;
}

.btn-save-draft {
  background: #f0fdf4;
  border-color: #86efac;
  color: #15803d;
  font-weight: 600;
}
.btn-save-draft:hover {
  background: #dcfce7;
  border-color: #4ade80;
  color: #166534;
}

.btn-theme-submit {
  background-color: #008b4b !important;
  border-color: #008b4b !important;
  color: #ffffff !important;
  font-weight: 600;
  box-shadow: 0 1px 2px rgba(0, 139, 75, 0.2);
}
.btn-theme-submit:hover,
.btn-theme-submit:focus {
  background-color: #00763f !important;
  border-color: #00763f !important;
}

/* 全局统一页面提示条 */
.erp-page-tip {
  display: flex;
  align-items: center;
  gap: 8px;
  padding: 8px 12px;
  background: #f0fdf4;
  border: 1px solid #bbf7d0;
  border-radius: 6px;
  color: #00763f;
  font-size: 12px;
  line-height: 1.4;
  margin-bottom: 12px;
}

.erp-page-tip i {
  font-size: 15px;
  color: #008b4b;
  flex-shrink: 0;
}

/* 只读状态警告横幅 */
.readonly-alert-banner {
  display: flex;
  align-items: center;
  gap: 12px;
  background: #fffbeb;
  border: 1px solid #fde68a;
  border-left: 4px solid #d97706;
  border-radius: 6px;
  padding: 10px 14px;
  margin-bottom: 12px;
}
.alert-icon {
  font-size: 20px;
  color: #d97706;
  flex-shrink: 0;
}
.alert-content {
  display: flex;
  flex-direction: column;
  gap: 2px;
  flex: 1;
}
.alert-title {
  font-size: 13px;
  color: #92400e;
}
.alert-desc {
  font-size: 12px;
  color: #b45309;
  line-height: 1.4;
}

/* 表单卡片容器 */
.form-cards-layout {
  display: flex;
  flex-direction: column;
  gap: 14px;
}

/* 顶部卡片并列双栏网格 (解决用户反馈的右侧大片空白问题) */
.bom-top-cards-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 14px;
}

.form-card {
  background: #ffffff;
  border: 1px solid #e5e7eb;
  border-radius: 8px;
  box-shadow: 0 1px 3px rgba(0, 0, 0, 0.03);
  overflow: hidden;
  box-sizing: border-box;
}

.card-header {
  padding: 11px 16px;
  background: #fafbfc;
  border-bottom: 1px solid #edf1f5;
  display: flex;
  align-items: center;
  justify-content: space-between;
}

.header-main {
  display: flex;
  align-items: center;
  gap: 8px;
  flex-wrap: wrap;
}

.card-icon-badge {
  width: 28px;
  height: 28px;
  border-radius: 6px;
  background: #f0fdf4;
  color: #008b4b;
  display: grid;
  place-items: center;
  font-size: 15px;
  flex-shrink: 0;
}

.card-title {
  margin: 0;
  font-size: 14px;
  font-weight: 700;
  color: #111827;
  line-height: 1.3;
}

.card-subtitle {
  font-size: 12px;
  color: #6b7280;
}

.header-titles {
  display: flex;
  flex-direction: column;
  gap: 2px;
}

.items-card-header {
  justify-content: space-between;
  flex-wrap: wrap;
  gap: 8px;
}

.card-header-left {
  display: flex;
  align-items: center;
  gap: 8px;
  min-width: 0;
  flex-wrap: wrap;
}

.card-header-right {
  display: flex;
  gap: 8px;
  flex-shrink: 0;
}

.count-tag {
  background: #f0fdf4;
  border-color: #bbf7d0;
  color: #008b4b;
  font-weight: 600;
}

.card-body {
  padding: 16px;
}

/* 卡片内部 2 列紧凑字段网格 */
.card-fields-grid-2 {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 12px 16px;
}

.col-span-2 {
  grid-column: span 2;
}

.full-width {
  width: 100% !important;
  box-sizing: border-box;
}

.form-field-unit {
  display: flex;
  flex-direction: column;
  gap: 4px;
  min-width: 0;
}

.field-label {
  font-size: 12px;
  font-weight: 600;
  color: #374151;
  display: flex;
  align-items: center;
  line-height: 1.3;
}

.form-field-unit.required .field-label::before,
.required-head::before {
  content: '*';
  color: #ef4444;
  margin-right: 4px;
  font-weight: 700;
}

.input-lock-icon {
  color: #94a3b8;
  line-height: 32px;
}

/* 规范宽度控制类 */
.w-auto {
  width: auto;
}
.w-100 {
  width: 100%;
}
.flex-1 {
  flex: 1;
}

/* 单位展示框 */
.unit-display-box {
  display: flex;
  align-items: center;
  justify-content: space-between;
  height: 32px;
  padding: 0 10px;
  background: #f8fafc;
  border: 1px solid #e2e8f0;
  border-radius: 4px;
  box-sizing: border-box;
}

.unit-name {
  font-size: 13px;
  font-weight: 600;
  color: #1e293b;
}

.unit-hint {
  font-size: 11px;
  color: #64748b;
  background: #f1f5f9;
  padding: 1px 6px;
  border-radius: 3px;
}

.output-tip-strip {
  display: flex;
  align-items: center;
  gap: 6px;
  background: #f8fafc;
  border: 1px dashed #cbd5e1;
  border-radius: 6px;
  padding: 8px 12px;
  color: #64748b;
  font-size: 12px;
  line-height: 1.4;
}

.output-tip-strip i {
  color: #008b4b;
  font-size: 14px;
  flex-shrink: 0;
}

/* 定制 BOM 追溯子区块 */
.trace-text {
  min-width: 0;
  margin-top: 6px;
  line-height: 1.6;
  font-size: 13px;
  color: #334155;
  overflow-wrap: anywhere;
}
.custom-trace-box {
  background: #f0fdf4;
  border: 1px dashed #86efac;
  border-radius: 6px;
  padding: 10px 14px;
}

.trace-box-title {
  display: flex;
  align-items: center;
  gap: 6px;
  font-size: 12px;
  font-weight: 600;
  color: #166534;
  margin-bottom: 8px;
}

.trace-fields-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 10px 14px;
}

/* 产出物料选择卡片触发器 */
.output-picker-trigger {
  height: 32px;
  border: 1px solid #dcdfe6;
  border-radius: 4px;
  background: #fff;
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: 0 10px;
  cursor: pointer;
  transition: all 0.2s;
  box-sizing: border-box;
}

.output-picker-trigger:hover:not(.disabled) {
  border-color: #008b4b;
}

.output-picker-trigger.disabled {
  background: #f8fafc;
  cursor: not-allowed;
}

.picker-trigger-content {
  display: flex;
  align-items: center;
  gap: 8px;
  flex: 1;
  overflow: hidden;
  min-width: 0;
}

.trigger-icon {
  color: #008b4b;
  font-size: 15px;
  flex-shrink: 0;
}

.selected-item-text {
  display: flex;
  align-items: center;
  gap: 8px;
  font-size: 13px;
  color: #0f172a;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  min-width: 0;
}

.item-name {
  color: #334155;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.item-spec {
  color: #64748b;
  font-size: 12px;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.placeholder-text {
  color: #94a3b8;
  font-size: 12px;
}

.trigger-btn {
  margin-left: 8px;
  flex-shrink: 0;
}

/* BOM 组成物料明细表格 */
.table-container {
  padding: 0 16px;
  min-width: 0;
  container-type: inline-size;
}

.bom-lines-table ::v-deep th {
  background: #f8fafc !important;
  color: #1e293b;
  font-weight: 700;
}

.line-badge {
  background: #e2e8f0;
  color: #334155;
  padding: 1px 5px;
  border-radius: 3px;
  font-size: 11px;
}

.cell-item-select {
  width: 100%;
  min-height: 44px;
  border: 1px solid #dcdfe6;
  border-radius: 4px;
  background: #fff;
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: 5px 7px;
  gap: 5px;
  text-align: left;
  font: inherit;
  cursor: pointer;
  transition: all 0.2s;
}

.cell-item-select:hover:not(:disabled),
.cell-item-select:focus-visible {
  border-color: #008b4b;
}

.cell-item-select:disabled {
  background: #f8fafc;
  cursor: not-allowed;
  color: #475569;
}

.item-select-text {
  min-width: 0;
  flex: 1;
}

.material-title-row,
.material-meta-row {
  display: flex;
  align-items: center;
  gap: 4px 6px;
  flex-wrap: wrap;
  overflow-wrap: anywhere;
}

.material-title-row {
  color: #1e293b;
}

.material-meta-row {
  margin-top: 4px;
  color: #64748b;
  font-size: 11px;
}

.material-code {
  padding: 0 4px;
  border-radius: 3px;
  background: #f1f5f9;
  color: #475569;
  font-family: Consolas, Monaco, monospace;
  font-size: 11px;
}

.material-mini-tag {
  padding: 0 4px;
  border-radius: 3px;
  background: #f0fdf4;
  color: #00763f;
}

.quantity-extra {
  display: flex;
  align-items: center;
  gap: 4px;
  margin-top: 4px;
  font-size: 11px;
  color: #64748b;
}

.quantity-extra > span {
  flex: 0 0 40px;
}

.quantity-extra ::v-deep .el-input-number {
  flex: 1;
  width: 0;
  min-width: 0;
}

.cell-item-select.empty {
  border-style: dashed;
}

.empty-hint {
  color: #94a3b8;
  font-size: 12px;
}

.search-icon {
  color: #94a3b8;
  font-size: 13px;
}

.sheet-cut-fields {
  display: flex;
  flex-direction: column;
  gap: 4px;
  padding: 2px 0;
}

.cut-input-group {
  display: flex;
  align-items: center;
  justify-content: center;
  gap: 3px;
}

.cut-input-group ::v-deep .el-input-number--mini {
  flex: 1;
  width: 0;
  min-width: 0;
}

.cut-input-group ::v-deep .el-input__inner,
.cut-options-row ::v-deep .el-input__inner,
.length-cut-fields ::v-deep .el-input__inner {
  padding: 0 3px;
}

.x-sep {
  color: #94a3b8;
  font-size: 11px;
}

.cut-options-row {
  display: flex;
  align-items: center;
  justify-content: center;
  gap: 4px;
  flex-wrap: wrap;
  font-size: 11px;
}

.cut-options-row ::v-deep .el-checkbox__label {
  padding-left: 3px;
  font-size: 11px;
}

.stock-label {
  color: #64748b;
  font-size: 11px;
}

.mini-dim {
  width: 62px !important;
}

.length-cut-fields {
  display: flex;
  flex-direction: column;
  gap: 4px;
}

.length-cut-fields .cut-basis-select {
  flex: 1;
  width: 0;
  min-width: 100px;
}

.unit-text {
  font-size: 12px;
  color: #64748b;
}

.ordinary-material-tag {
  color: #94a3b8;
  font-size: 12px;
}

.cut-warning {
  display: block;
  border-radius: 4px;
  margin-top: 4px;
  padding: 4px 6px;
  background: #fffbeb;
  color: #92400e;
  white-space: normal;
  font-size: 12px;
  line-height: 1.5;
  overflow-wrap: anywhere;
}
.qty-number-input {
  width: 100%;
}

.auto-calc-tag {
  color: #008b4b;
  font-size: 10px;
  display: block;
  line-height: 12px;
  margin-top: 1px;
}

.unit-badge {
  color: #008b4b;
  background: #f0fdf4;
  padding: 1px 6px;
  border-radius: 4px;
  font-size: 12px;
  font-weight: 600;
}

.delete-btn-link {
  color: #ef4444;
}

.delete-btn-link:hover {
  color: #dc2626;
}

.line-field-label {
  display: none;
}

/* 按实际可用宽度折行，沿用同一套输入控件，避免固定列在窄屏遮住用量。 */
@container (max-width: 1190px) {
  .bom-lines-table ::v-deep .el-table__header-wrapper,
  .bom-lines-table ::v-deep colgroup {
    display: none;
  }
  .bom-lines-table ::v-deep .el-table__body,
  .bom-lines-table ::v-deep tbody,
  .bom-lines-table ::v-deep .el-table__empty-block {
    display: block;
    width: 100% !important;
  }
  .bom-lines-table ::v-deep .el-table__row {
    display: grid;
    grid-template-columns: 42px minmax(0, 1.08fr) minmax(0, 1fr) minmax(0, 0.8fr) minmax(0, 0.95fr) 50px;
    border-bottom: 1px solid #e2e8f0;
  }
  .bom-lines-table ::v-deep .el-table__row td {
    min-width: 0;
    border: 0;
  }
  .bom-lines-table ::v-deep .el-table__row .cell {
    padding: 0 5px;
  }
  .bom-lines-table ::v-deep .dimensions-cell {
    grid-column: span 2;
  }
  .bom-lines-table ::v-deep .el-table__row td:first-child {
    grid-row: 1 / 3;
    background: #f8fafc;
  }
  .bom-lines-table ::v-deep .line-action-cell {
    grid-area: 1 / -2 / 3 / -1;
  }
  .line-field-label {
    display: block;
    font-weight: 600;
    color: #475569;
    margin-bottom: 4px;
  }
}

@container (max-width: 640px) {
  .bom-lines-table ::v-deep .el-table__row {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
  .bom-lines-table ::v-deep .el-table__row td:first-child,
  .bom-lines-table ::v-deep .line-action-cell {
    grid-row: 1;
    background: #f8fafc;
  }
  .bom-lines-table ::v-deep .el-table__row td:nth-child(2) {
    grid-column: 1 / -1;
  }
}

.table-bottom-bar {
  display: flex;
  justify-content: space-between;
  align-items: center;
  padding: 10px 16px;
  border-top: 1px solid #f1f5f9;
  background: #fafafa;
}

.bottom-tips {
  display: flex;
  align-items: center;
  gap: 6px;
  font-size: 12px;
  color: #64748b;
}

.bottom-tips i {
  color: #008b4b;
}

/* 底部固定吸底操作栏 (全局唯一持久保存入口，完全对标 ItemForm.vue 规范) */
.footer-bar {
  position: sticky;
  bottom: 0;
  z-index: 100;
  background: #ffffff;
  border-top: 1px solid #e5e7eb;
  box-shadow: 0 -4px 12px rgba(0, 0, 0, 0.05);
  padding: 10px 20px;
  display: flex;
  flex-wrap: wrap;
  gap: 10px;
  align-items: center;
  justify-content: space-between;
  margin-top: 14px;
  box-sizing: border-box;
}

.footer-left {
  display: flex;
  align-items: center;
  gap: 14px;
  flex-wrap: wrap;
  min-width: 0;
  max-width: 100%;
}

.footer-target-info {
  display: flex;
  align-items: center;
  gap: 8px;
  min-width: 0;
  max-width: 100%;
  flex-wrap: wrap;
}

.footer-icon {
  color: #008b4b;
  font-size: 16px;
}

.footer-target-name {
  font-size: 13px;
  font-weight: 700;
  color: #111827;
  min-width: 0;
  max-width: 100%;
  overflow-wrap: anywhere;
}

.footer-code-chip {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  background: #f0fdf4;
  border: 1px solid #bbf7d0;
  padding: 2px 7px;
  border-radius: 4px;
  color: #00763f;
  font-size: 12px;
}

.footer-version-tag {
  background: #f8fafc;
  border: 1px solid #cbd5e1;
  padding: 1px 6px;
  border-radius: 4px;
  color: #475569;
  font-size: 11px;
  font-weight: 700;
}

.footer-status {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  min-width: 0;
  padding: 4px 8px;
  border-radius: 4px;
  font-size: 12px;
  font-weight: 500;
  overflow-wrap: anywhere;
}

.footer-status.is-valid,
.footer-status.is-pending {
  background: #f0fdf4;
  color: #008b4b;
  border: 1px solid #bbf7d0;
}

.footer-actions {
  display: flex;
  align-items: center;
  gap: 10px;
  flex-wrap: wrap;
  min-width: 0;
  max-width: 100%;
  margin-left: auto;
}
.footer-actions .el-button + .el-button {
  margin-left: 0;
}
.default-option {
  display: flex;
  flex-direction: column;
  gap: 4px;
  color: #64748b;
}

/* 响应式自适应适配 (2026-09-08 锁定规范) */
@media (max-width: 1180px) {
  .bom-top-cards-grid {
    grid-template-columns: minmax(0, 1fr);
  }
}

@media (max-width: 768px) {
  .bom-form-page {
    padding: 8px 10px 90px;
  }
  .page-head {
    flex-direction: column;
    align-items: flex-start;
    gap: 10px;
  }
  .head-actions {
    width: 100%;
    justify-content: flex-end;
  }
  .card-fields-grid-2 {
    grid-template-columns: 1fr;
  }
  .col-span-2 {
    grid-column: span 1;
  }
  .trace-fields-grid {
    grid-template-columns: 1fr;
  }
  .footer-bar {
    flex-direction: column;
    align-items: stretch;
    gap: 10px;
  }
  .footer-actions {
    justify-content: flex-end;
  }
}
.operation-routing-hint {
  float: right;
  margin-left: 12px;
  color: #909399;
  font-size: 12px;
}

/* 工艺路线与工时提成卡片 */
.standards-card .card-body {
  padding: 14px 16px 16px;
}

.routing-select-row {
  display: flex;
  align-items: center;
  gap: 10px;
  flex-wrap: wrap;
  margin-bottom: 12px;
}

.routing-select-label {
  font-size: 12px;
  font-weight: 600;
  color: #374151;
  flex-shrink: 0;
}

.routing-select {
  width: 340px;
  max-width: 100%;
}

.muted-hint {
  font-size: 12px;
  color: #94a3b8;
}

.standards-empty {
  padding: 4px 0;
}

.standards-tip {
  display: flex;
  align-items: center;
  gap: 6px;
  padding: 8px 12px;
  border-radius: 6px;
  font-size: 12px;
  margin-bottom: 10px;
}

.standards-tip.warn {
  background: #fffbeb;
  border: 1px solid #fde68a;
  color: #92400e;
}

.standards-tip.warn i {
  color: #d97706;
}

.standards-table .hours-input {
  max-width: 110px;
}
.standard-node-name {
  display: flex;
  flex-wrap: wrap;
  gap: 4px 6px;
  align-items: center;
  overflow-wrap: anywhere;
}
.standard-node-name b {
  min-width: 0;
}
.stage-name,
.capability-note {
  display: block;
  min-width: 0;
  overflow-wrap: anywhere;
  color: #008b4b;
}
.capability-note {
  flex: 1 0 100%;
  color: #64748b;
  line-height: 1.4;
}
.standard-node-name .el-tag--success {
  color: #008b4b;
  border-color: #bbf7d0;
}
.bom-form-page ::v-deep .hours-input .el-input__inner {
  text-align: right;
}

.rate-static {
  color: #94a3b8;
}

.bom-form-page ::v-deep .perf-mode-group .el-radio-button__inner {
  padding: 5px 8px;
}

.bom-form-page ::v-deep .perf-mode-group .el-radio-button__orig-radio:checked + .el-radio-button__inner {
  background-color: #008b4b;
  border-color: #008b4b;
  box-shadow: -1px 0 0 0 #008b4b;
}

.std-pill {
  display: inline-block;
  word-break: normal;
  font-size: 11px;
  border-radius: 10px;
  padding: 1px 8px;
  background: #f1f5f9;
  color: #64748b;
  white-space: normal;
  overflow-wrap: anywhere;
}

.std-pill.ok {
  background: #dcfce7;
  color: #15803d;
}

.pos-perf {
  margin-top: 14px;
  border-top: 1px dashed #e4e7ed;
  padding-top: 12px;
}
.pos-perf-head {
  display: flex;
  align-items: baseline;
  gap: 10px;
  margin-bottom: 8px;
  flex-wrap: wrap;
}
.pos-perf-title {
  font-weight: 600;
  color: #303133;
  font-size: 13px;
}
.pos-perf-stale {
  color: #e6a23c;
  margin-bottom: 8px;
}
.pos-block {
  margin-bottom: 4px;
}
.pos-head {
  display: flex;
  align-items: center;
  gap: 8px;
  cursor: pointer;
  padding: 4px 0;
  user-select: none;
}
.pos-head:hover .pos-name {
  color: #008b4b;
}
.pos-name {
  font-weight: 600;
  color: #303133;
}
.pos-bom-tag {
  border-color: #008b4b;
  color: #008b4b;
}
.pos-rows {
  margin: 2px 0 8px 22px;
  display: flex;
  flex-direction: column;
  gap: 6px;
}
.pos-row {
  display: flex;
  align-items: center;
  gap: 10px;
  flex-wrap: wrap;
}
.pos-row .bom-pricing-input {
  margin: 0;
}
.pos-op-name {
  min-width: 90px;
  color: #303133;
}
.pos-occ {
  min-width: 52px;
}
.std-pill.warn {
  background: #fef3c7;
  color: #b45309;
}

.std-pill.zero {
  background: #e2e8f0;
  color: #475569;
}

.standards-summary {
  display: flex;
  gap: 18px;
  flex-wrap: wrap;
  margin-top: 10px;
  font-size: 12px;
  color: #64748b;
}

.standards-summary b {
  color: #1e293b;
}

/* 同一组控件分行展示，计件单价与单位需要比原先的百分数更宽。 */
@media (max-width: 1340px) {
  .standards-table ::v-deep .el-table__header-wrapper,
  .standards-table ::v-deep colgroup {
    display: none;
  }
  .standards-table ::v-deep .el-table__body,
  .standards-table ::v-deep tbody {
    width: 100% !important;
    display: block;
  }
  .standards-table ::v-deep .el-table__row {
    display: grid;
    grid-template-columns: 42px minmax(0, 1fr) minmax(0, 0.8fr) repeat(2, minmax(0, 1.15fr));
    align-items: center;
    padding: 6px;
    border-bottom: 1px solid #e2e8f0;
  }
  .standards-table ::v-deep .el-table__row td {
    min-width: 0;
    border: 0;
  }
  .standards-table ::v-deep .setup-cell {
    grid-column: 4;
  }
  .standards-table ::v-deep .setup-cell::before {
    content: '准备工时（小时/单）';
  }
  .standards-table ::v-deep .unit-cell::before {
    content: '单件工时（小时/台）';
  }
  .standards-table ::v-deep .mode-cell {
    grid-column: 1 / 4;
  }
  .standards-table ::v-deep .perf-mode-group .el-radio-button__inner {
    padding: 5px;
  }
  .pos-head {
    flex-wrap: wrap;
    overflow-wrap: anywhere;
  }
}
@media (max-width: 780px) {
  .standards-table ::v-deep .el-table__row {
    grid-template-columns: 42px minmax(0, 1fr) 62px;
  }
  .standards-table ::v-deep .setup-cell,
  .standards-table ::v-deep .el-table__row td:nth-child(n+4) {
    grid-column: 1 / -1;
  }
}
</style>

<style>
.bom-routing-modal-dialog.el-dialog {
  display: flex;
  flex-direction: column;
  max-height: calc(100vh - 48px);
  margin-bottom: 24px;
  overflow: hidden;
  border-radius: 10px;
  box-sizing: border-box;
}
.bom-routing-modal-dialog .el-dialog__header {
  flex: 0 0 auto;
  padding: 16px 20px;
  border-bottom: 1px solid #e2e8f0;
}
.bom-routing-modal-dialog .el-dialog__title {
  color: #1e293b;
  font-weight: 600;
}
.bom-routing-modal-dialog.el-dialog:not(.is-fullscreen) > .el-dialog__body {
  flex: 1 1 auto;
  min-height: 0;
  max-height: calc(100vh - 48px);
  padding: 0;
  overflow-y: auto;
  background: #f8fafc;
}
.bom-routing-modal-dialog .el-dialog__headerbtn:hover .el-dialog__close,
.bom-routing-modal-dialog .el-dialog__headerbtn:focus .el-dialog__close {
  color: #008b4b;
}
</style>
