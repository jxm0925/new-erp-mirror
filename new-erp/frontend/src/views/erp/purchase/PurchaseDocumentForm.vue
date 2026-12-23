<template>
<el-result v-if="accessIssue || documentIssue" icon="warning" :title="accessIssue || documentIssue">
  <el-button slot="extra" size="small" @click="$router.back()">返回</el-button>
</el-result>
<section v-else v-loading="loadingExisting" class="purchase-form-page">
  <header class="page-head">
    <div class="head-left">
      <el-button size="small" icon="el-icon-arrow-left" circle @click="$router.back()" />
      <div class="head-text">
        <div class="title-row">
          <h1>{{ title }}</h1>
          <el-tag size="mini" :type="currentStatusTag" effect="light">{{ currentStatusLabel }}</el-tag>
          <el-tag size="mini" :type="form.management_scope === 'office' ? 'info' : 'success'">{{ scopeLabel(form.management_scope) }}</el-tag>
          <span class="doc-no-pill" :title="currentDocumentNo">{{ currentDocumentNo }}</span>
          <el-tag v-if="pageRoute.params.id" size="mini" type="info">ID: {{ pageRoute.params.id }}</el-tag>
        </div>
      </div>
    </div>

    <div class="purchase-flow-steps" aria-label="采购业务流程">
      <template v-for="(step, idx) in flowSteps">
        <div
          :key="step.key"
          :class="['flow-step-item', { 'is-active': idx === activeFlowIndex, 'is-done': idx < activeFlowIndex }]"
        >
          <span class="flow-step-dot">
            <i v-if="idx < activeFlowIndex" class="el-icon-check" />
            <span v-else>{{ idx + 1 }}</span>
          </span>
          <span class="flow-step-label">{{ step.label }}</span>
        </div>
        <i v-if="idx < flowSteps.length - 1" :key="step.key + '-sep'" class="el-icon-arrow-right flow-step-arrow" />
      </template>
    </div>

    <div class="head-actions">
      <el-button size="small" @click="$router.back()">取消返回</el-button>
      <el-button size="small" :disabled="saveDisabled" @click="save(false)">保存草稿</el-button>
      <el-button v-if="canSubmitDocument" size="small" type="success" icon="el-icon-check" :disabled="saveDisabled" @click="save(true)">{{ submitActionText }}</el-button>
    </div>
  </header>

  <el-alert v-if="scopeIssue" :title="scopeIssue" type="warning" :closable="false" show-icon class="form-alert-banner" />
  <el-alert v-if="orderConflict" :title="orderConflict" type="warning" :closable="false" show-icon class="form-alert-banner" />

  <!-- 全局统一页面提示条 (对齐主数据中心规范) -->
  <div v-if="type==='request' && form.id && form.request_status!=='draft'" class="erp-page-tip">
    <i class="el-icon-info" />
    <span>此需求尚未转计划。保存修改后回到草稿，需要重新确认后才能转采购计划。</span>
  </div>
  <div v-if="type==='order' && form.plan_id" class="erp-page-tip">
    <i class="el-icon-info" />
    <span>本采购订单由采购计划拆单生成：管理类型、供应商、物料及数量受计划约束已锁定，可调整交付口径、单价与整单优惠。</span>
  </div>

  <div :class="['form-layout', {'request-layout': ['request', 'plan'].includes(type)}]">
    <section class="form-card basic-info-card">
      <div class="card-head-row">
        <div class="card-head-title">
          <span class="bar-accent"></span>
          <h3>基础信息</h3>
        </div>
        <span class="card-head-hint">带 * 为必填项，系统单号在保存前自动预占</span>
      </div>
      <!-- 必填项带星号，离开字段即校验，不用等到保存才提示。 -->
      <el-form ref="headerForm" :model="form" :rules="headerRules" label-position="top" size="small" class="compact-header-form">
        <div class="grid-4" v-if="type==='request'">
          <el-form-item label="需求单号">
            <el-input v-model="form.request_no" disabled class="erp-system-number" placeholder="系统预占生成">
              <template slot="append">系统预占</template>
            </el-input>
          </el-form-item>
          <el-form-item label="管理类型" required>
            <el-select :value="form.management_scope" :disabled="scopeLocked" placeholder="请选择管理类型" @change="changeManagementScope">
              <el-option v-for="scope in scopeOptions" :key="scope.value" :label="scope.label" :value="scope.value" />
            </el-select>
          </el-form-item>
          <el-form-item label="需求日期" required>
            <el-date-picker v-model="form.request_date" value-format="yyyy-MM-dd" placeholder="选择需求日期" />
          </el-form-item>
          <el-form-item label="来源类型">
            <el-select v-model="form.source_type" :disabled="Boolean(form.id)" placeholder="请选择来源类型" @change="changeRequestSource">
              <el-option label="手工创建" value="manual" />
              <el-option v-if="form.management_scope === 'factory'" label="生产需求" value="production" />
              <el-option v-if="form.management_scope === 'factory'" label="销售订单" value="sales" />
              <el-option v-if="form.source_type === 'production_shortage'" label="生产缺料" value="production_shortage" />
              <el-option v-if="form.source_type === 'inventory_alert'" label="库存预警" value="inventory_alert" />
            </el-select>
          </el-form-item>
          <el-form-item :label="form.source_type === 'sales' ? '销售订单' : '来源单号'" prop="source_id" :required="form.source_type === 'sales' && !legacySalesSource">
            <paged-record-select v-if="form.source_type === 'sales'" v-model="form.source_id" :request="listPurchaseSalesCandidates" :columns="salesCandidateColumns" :label="salesCandidateLabel" title="选择销售订单" placeholder="选择销售订单" :disabled="saving" @select="selectSourceSalesOrder" />
            <paged-record-select v-else-if="form.source_type === 'production' && !form.id" v-model="form.source_id" :request="listPurchaseWorkOrderCandidates" :columns="workOrderCandidateColumns" :label="workOrderCandidateLabel" title="选择生产工单" placeholder="选择已有生产工单" @select="selectSourceWorkOrder" />
            <el-input v-else v-model="form.source_no" :disabled="form.source_type !== 'manual'" placeholder="选填，关联外部单号" />
          </el-form-item>
          <el-form-item>
            <template slot="label">
              <span class="label-action-row">
                <span>默认目标仓库</span>
                <button v-if="defaultWarehouseId && form.items.length" type="button" class="field-sync-link" @click="syncDefaultWarehouseToLines">同步到明细</button>
              </span>
            </template>
            <paged-record-select v-model="defaultWarehouseId" clearable placeholder="选填，用于新增行默认仓库" entity="warehouses" :params="{ management_scope: form.management_scope, statuses: ['enabled', 'active'] }" :selected-rows.sync="warehouses" title="选择默认目标仓库" @change="onHeaderDefaultWarehouseChange" />
          </el-form-item>
          <el-form-item prop="required_date">
            <template slot="label">
              <span class="label-action-row">
                <span>采购交期</span>
                <button v-if="form.required_date && form.items.length" type="button" class="field-sync-link" @click="syncDefaultDateToLines">同步到明细</button>
              </span>
            </template>
            <el-date-picker v-model="form.required_date" value-format="yyyy-MM-dd" placeholder="请选择采购交期" @change="onHeaderDefaultDateChange" />
          </el-form-item>
          <el-form-item label="单据状态">
            <div class="readonly-status-box">
              <el-tag size="small" :type="currentStatusTag" effect="light">{{ currentStatusLabel }}</el-tag>
            </div>
          </el-form-item>
          <el-form-item label="备注说明" class="remark-span-4">
            <el-input v-model="form.remark" placeholder="选填，请输入需求补充说明、技术规格要求或交期备注..." />
          </el-form-item>
        </div>
        <div class="grid-4" v-if="type==='plan'">
          <el-form-item label="计划单号">
            <el-input v-model="form.plan_no" disabled class="erp-system-number" placeholder="系统预占生成">
              <template slot="append">系统预占</template>
            </el-input>
          </el-form-item>
          <el-form-item label="管理类型" required>
            <el-select :value="form.management_scope" :disabled="scopeLocked" placeholder="请选择管理类型" @change="changeManagementScope">
              <el-option v-for="scope in scopeOptions" :key="scope.value" :label="scope.label" :value="scope.value" />
            </el-select>
          </el-form-item>
          <el-form-item label="计划日期" required>
            <el-date-picker v-model="form.plan_date" value-format="yyyy-MM-dd" placeholder="选择计划日期" />
          </el-form-item>
          <el-form-item label="需求来源">
            <el-input :value="planSourceText" disabled placeholder="手工创建" />
          </el-form-item>
          <el-form-item>
            <template slot="label">
              <span class="label-action-row">
                <span>默认期望交期</span>
                <button v-if="defaultExpectedDate && form.items.length" type="button" class="field-sync-link" @click="syncDefaultDateToLines">同步到明细</button>
              </span>
            </template>
            <el-date-picker v-model="defaultExpectedDate" value-format="yyyy-MM-dd" placeholder="选填，用于新增行默认交期" @change="onHeaderDefaultDateChange" />
          </el-form-item>
          <el-form-item label="单据状态">
            <div class="readonly-status-box">
              <el-tag size="small" :type="planStatusTag" effect="light">{{ planStatusLabel }}</el-tag>
            </div>
          </el-form-item>
          <el-form-item label="备注说明" class="remark-span-2">
            <el-input v-model="form.remark" placeholder="选填，请输入计划补充说明、询价与拆单要求..." />
          </el-form-item>
        </div>
        <div class="grid-3" v-if="type==='order'">
          <el-form-item label="采购订单号"><el-input v-model="form.purchase_order_no" disabled class="erp-system-number" placeholder="系统预占生成"><template slot="append">系统预占</template></el-input></el-form-item>
          <el-form-item label="管理类型" required>
            <el-select :value="form.management_scope" :disabled="scopeLocked" placeholder="请选择管理类型" @change="changeManagementScope">
              <el-option v-for="scope in scopeOptions" :key="scope.value" :label="scope.label" :value="scope.value" />
            </el-select>
          </el-form-item>
          <el-form-item label="供应商" prop="supplier_id"><paged-record-select v-model="form.supplier_id" :disabled="type==='order' && Boolean(form.plan_id)" placeholder="请选择供应商" style="width: 100%" entity="suppliers" :params="{ purchase_available: 1 }" :selected-rows.sync="suppliers" title="选择供应商" /></el-form-item>
          <el-form-item label="订单日期" prop="order_date"><el-date-picker v-model="form.order_date" value-format="yyyy-MM-dd" style="width: 100%" /></el-form-item>
          <el-form-item prop="expected_arrival_date">
            <template slot="label">
              <span class="label-action-row">
                <span>预计到货</span>
                <button v-if="form.expected_arrival_date && form.items.length" type="button" class="field-sync-link" @click="syncOrderArrivalDateToLines">同步到明细</button>
              </span>
            </template>
            <el-date-picker v-model="form.expected_arrival_date" value-format="yyyy-MM-dd" placeholder="提交订单前必填" style="width: 100%" />
          </el-form-item>
          <el-form-item label="税率口径"><el-select v-model="form.tax_mode" style="width: 100%"><el-option label="含税" value="tax_included" /><el-option label="未税" value="tax_excluded" /></el-select></el-form-item>
          <el-form-item label="币种"><el-input v-model="form.currency" placeholder="默认 CNY" /></el-form-item>
          <el-form-item label="结算方式"><el-input v-model="form.settlement_method" placeholder="如：月结30天、货到付款" /></el-form-item>
          <el-form-item label="交付方式"><el-input v-model="form.delivery_method" placeholder="如：送货上门、物流自提" /></el-form-item>
          <el-form-item label="运费"><el-input-number v-model="form.freight_amount" :min="0" :precision="2" controls-position="right" style="width: 100%" /></el-form-item>
          <el-form-item :label="form.tax_mode === 'tax_excluded' ? '整单优惠（未税）' : '整单优惠（含税）'"><el-input-number v-model="form.discount_amount" :min="0" :max="Number(subtotalAmount)" :precision="2" controls-position="right" style="width: 100%" /></el-form-item>
          <el-form-item label="单据状态">
            <div class="readonly-status-box">
              <el-tag size="small" :type="currentStatusTag" effect="light">{{ currentStatusLabel }}</el-tag>
            </div>
          </el-form-item>
          <el-form-item label="备注说明" class="remark-span-3">
            <el-input v-model="form.remark" placeholder="选填，请输入合同条款、对账要求或物流备注..." />
          </el-form-item>
        </div>
      </el-form>
    </section>

    <section class="detail-workspace">
      <purchase-sales-custom-context :rows="salesCustomContext" />
      <section v-if="type==='request'" class="form-card items-card">
        <div class="section-title">
          <div class="title-with-bar">
            <span class="bar-accent"></span>
            <h3>需求物料明细</h3>
            <el-tag size="mini" type="success">共 {{ form.items.length }} 行物料</el-tag>
          </div>
          <div class="line-actions">
            <el-button size="small" type="success" icon="el-icon-plus" @click="openBatchItemPicker">选择物料 (多选)</el-button>
            <el-button size="small" icon="el-icon-circle-plus-outline" @click="addRequestLine">添加空白行</el-button>
            <el-button size="small" type="danger" plain icon="el-icon-delete" :disabled="!selectedRequestRows.length" @click="removeSelectedLines">批量删除</el-button>
            <el-button v-if="form.items.length > 0" size="small" type="text" class="danger-link" @click="clearAllLines">清空明细</el-button>
          </div>
        </div>

        <div class="batch-toolbar-strip">
          <div class="batch-strip-left">
            <span class="batch-check-indicator">
              <i :class="selectedRequestRows.length ? 'el-icon-success text-green' : 'el-icon-info'" />
              <template v-if="selectedRequestRows.length">已勾选 <strong>{{ selectedRequestRows.length }}</strong> 行</template>
              <template v-else>勾选左侧复选框后可批量设置交期、仓库与优先级</template>
            </span>
          </div>
          <div class="batch-strip-controls">
            <el-button size="mini" plain icon="el-icon-date" :disabled="!selectedRequestRows.length" @click="batchSetDeliveryDate">批量设交期</el-button>
            <paged-record-select :value="null" size="mini" :disabled="!selectedRequestRows.length" entity="warehouses" :params="{ management_scope: form.management_scope, statuses: ['enabled', 'active'] }" :selected-rows.sync="warehouses" title="批量设仓库" placeholder="批量设仓库" :clearable="false" style="width:148px" @change="batchSetWarehouse" />
            <div class="batch-priority-group">
              <el-select v-model="batchPriorityTemp" size="mini" :disabled="!selectedRequestRows.length" placeholder="优先级" style="width:88px">
                <el-option label="紧急" value="urgent" />
                <el-option label="高" value="high" />
                <el-option label="中" value="normal" />
                <el-option label="低" value="low" />
              </el-select>
              <el-button size="mini" plain :disabled="!selectedRequestRows.length" @click="batchSetPriority(batchPriorityTemp)">应用优先级</el-button>
            </div>
          </div>
        </div>

        <purchase-document-lines
            ref="linesTable"
            :type="type"
            :form="form"
            :items="items"
            :suppliers="suppliers"
            :warehouses.sync="warehouses"
            :document-revision="documentRevision"
            @request-selection-change="handleRequestSelectionChange"
            @plan-selection-change="handlePlanSelectionChange"
            @remove-request-line="removeRequestLine"
            @duplicate-order-line="duplicateOrderLine"
            @remove-order-line="removeOrderLine"
            @remove-plan-item="removePlanItem"
            @pick-item="openItemPicker"
            @select-line="selectLine"
            @supplier-split="openSupplierSplitDialog"
          />

        <!-- 需求表格底部统计栏 -->
        <div class="table-summary-bar">
          <div class="summary-left-tip">
            <i class="el-icon-circle-check text-green" />
            <span>已填有效物料行：<strong>{{ form.items.filter(i => i.item_id).length }}</strong> / {{ form.items.length }} 行</span>
          </div>
          <div class="summary-metrics">
            <div class="metric-item">
              <span class="metric-label">物料品种：</span>
              <strong class="metric-val">{{ form.items.filter(i => i.item_id).length }} 种</strong>
            </div>
            <div class="metric-item">
              <span class="metric-label">采购总数量：</span>
              <strong class="metric-val highlight-green">{{ quantitySummary }}</strong>
            </div>
            <div class="metric-item" v-if="hasConversionDifference">
              <span class="metric-label">折合库存总量：</span>
              <strong class="metric-val base-stock-val">{{ baseQuantitySummary }}</strong>
            </div>
          </div>
        </div>
      </section>

      <section v-if="type==='plan'" class="form-card items-card">
        <div class="section-title">
          <div class="title-with-bar">
            <span class="bar-accent"></span>
            <h3>计划物料明细及供应商拆分</h3>
            <el-tag size="mini" type="success">共 {{ form.items.length }} 行物料</el-tag>
            <el-tag v-if="unallocatedSupplierItemsCount > 0" size="mini" type="warning" effect="plain">{{ unallocatedSupplierItemsCount }} 项未分配供应商</el-tag>
            <el-tag v-else-if="form.items.some(i => i.item_id)" size="mini" type="success" effect="plain">供应商已全部分配</el-tag>
          </div>
          <div class="line-actions">
            <el-button size="small" type="success" icon="el-icon-plus" @click="openBatchItemPicker">选择物料 (多选)</el-button>
            <el-button size="small" icon="el-icon-circle-plus-outline" @click="addPlanItem">添加空白物料</el-button>
            <el-button size="small" type="danger" plain icon="el-icon-delete" :disabled="!selectedPlanRows.length" @click="removeSelectedPlanLines">批量删除</el-button>
            <el-button v-if="form.items.length > 0" size="small" type="text" class="danger-link" @click="clearAllPlanLines">清空明细</el-button>
          </div>
        </div>

        <div class="batch-toolbar-strip">
          <div class="batch-strip-left">
            <span class="batch-check-indicator">
              <i :class="selectedPlanRows.length ? 'el-icon-success text-green' : 'el-icon-info'" />
              <template v-if="selectedPlanRows.length">已勾选 <strong>{{ selectedPlanRows.length }}</strong> 行</template>
              <template v-else>勾选明细可批量设交期；点击右侧卡片可按供应商拆分数量与报价</template>
            </span>
          </div>
          <div class="batch-strip-controls">
            <el-button size="mini" plain icon="el-icon-date" :disabled="!selectedPlanRows.length" @click="batchSetPlanDeliveryDate">批量设交期</el-button>
            <span class="plan-balance-pill" :class="planAllocationComplete ? 'is-complete' : 'is-pending'">
              <i :class="planAllocationComplete ? 'el-icon-circle-check' : 'el-icon-warning-outline'" />
              {{ planAllocationComplete ? `已全额配平 · 预计 ${expectedOrderCount} 张订单` : `尚有 ${unallocatedPlanItemsCount} 项待配平` }}
            </span>
          </div>
        </div>

        <purchase-document-lines
            ref="linesTable"
            :type="type"
            :form="form"
            :items="items"
            :suppliers="suppliers"
            :warehouses.sync="warehouses"
            :document-revision="documentRevision"
            @request-selection-change="handleRequestSelectionChange"
            @plan-selection-change="handlePlanSelectionChange"
            @remove-request-line="removeRequestLine"
            @duplicate-order-line="duplicateOrderLine"
            @remove-order-line="removeOrderLine"
            @remove-plan-item="removePlanItem"
            @pick-item="openItemPicker"
            @select-line="selectLine"
            @supplier-split="openSupplierSplitDialog"
          />

        <!-- 计划表格底部统计栏 -->
        <div class="table-summary-bar">
          <div class="summary-left-tip">
            <span class="metric-item">
              <span class="metric-label">供应商分配：</span>
              <strong class="metric-val" :class="unallocatedSupplierItemsCount === 0 ? 'text-success' : 'text-danger'">
                <i :class="unallocatedSupplierItemsCount === 0 ? 'el-icon-circle-check' : 'el-icon-warning'" />
                {{ unallocatedSupplierItemsCount === 0 ? `全部已分配 (${uniqueAllocatedSuppliersCount}家)` : `${unallocatedSupplierItemsCount} 项未分配供应商` }}
              </strong>
            </span>
            <span class="metric-divider">|</span>
            <span class="metric-item">
              <span class="metric-label">采购量配平：</span>
              <strong class="metric-val" :class="planAllocationComplete ? 'text-success' : 'text-warning'">
                {{ planAllocationComplete ? '全部已配平' : `${unallocatedPlanItemsCount} 项待配平` }}
              </strong>
            </span>
          </div>
          <div class="summary-metrics">
            <div class="metric-item">
              <span class="metric-label">物料品种：</span>
              <strong class="metric-val">{{ form.items.filter(i => i.item_id).length }} 种</strong>
            </div>
            <div class="metric-item">
              <span class="metric-label">采购总数量：</span>
              <strong class="metric-val highlight-green">{{ quantitySummary }}</strong>
            </div>
            <div class="metric-item" v-if="hasConversionDifference">
              <span class="metric-label">折合库存总量：</span>
              <strong class="metric-val base-stock-val">{{ baseQuantitySummary }}</strong>
            </div>
            <div class="metric-item">
              <span class="metric-label">预计生成订单：</span>
              <strong class="metric-val">{{ expectedOrderCount }} 张</strong>
            </div>
            <div class="metric-item">
              <span class="metric-label">预计总金额：</span>
              <strong class="metric-val highlight-green">¥{{ money(totalAmount) }}</strong>
            </div>
          </div>
        </div>
      </section>

      <section v-if="type==='order'" class="form-card items-card">
        <div class="section-title">
          <div class="title-with-bar">
            <span class="bar-accent"></span>
            <h3>采购明细</h3>
            <el-tag size="mini" type="success">共 {{ form.items.length }} 行物料</el-tag>
          </div>
          <div class="line-actions">
            <template v-if="type==='order'">
              <el-button size="small" type="success" icon="el-icon-plus" :disabled="Boolean(form.plan_id)" @click="openBatchItemPicker">选择物料 (多选)</el-button>
              <el-button size="small" icon="el-icon-circle-plus-outline" :disabled="Boolean(form.plan_id)" @click="addLine">添加空白行</el-button>
              <el-button v-if="canViewRecommendations()" size="small" plain type="success" icon="el-icon-magic-stick" @click="toggleOrderRecommendPanel">{{ showOrderRecommend ? '收起供应商推荐' : '展开供应商推荐' }}</el-button>
            </template>
          </div>
        </div>
        <div v-if="type==='order' && canViewRecommendations() && showOrderRecommend" class="recommend-card">
          <div class="section-title">
            <div><h3>当前行供应商推荐</h3><span>点击采购明细行后查询；按统一权重综合价格、质量、交付、退货和合作表现</span></div>
            <el-button size="mini" :loading="recommendLoading" @click="loadRecommendations">刷新推荐</el-button>
          </div>
          <el-table :data="recommendations" size="mini" border empty-text="请选择一行采购物料后获取推荐">
            <el-table-column prop="supplier_name" label="供应商" min-width="130" show-overflow-tooltip />
            <el-table-column label="能力" width="82"><template slot-scope="{row}">{{ capabilityText(row.capability_level) }}</template></el-table-column>
            <el-table-column label="基本单位可比价" width="130"><template slot-scope="{row}">{{ row.comparable_price == null ? '-' : purchasePrice(row.comparable_price) }}</template></el-table-column>
            <el-table-column label="综合评分" width="82" align="right"><template slot-scope="{row}">{{ row.recommendation_score == null ? '-' : row.recommendation_score }}</template></el-table-column>
            <el-table-column label="推荐依据" min-width="150"><template slot-scope="{row}"><el-tooltip :content="row.recommendation_explanation || basisText(row.recommendation_basis)" placement="top"><el-tag size="mini" :type="row.recommended ? 'success' : 'info'">{{ basisText(row.recommendation_basis) }}</el-tag></el-tooltip></template></el-table-column>
            <el-table-column label="操作" width="76"><template slot-scope="{row}"><el-button type="text" size="mini" :disabled="!row.auto_selectable || Boolean(form.plan_id)" @click="chooseRecommendation(row)">选用</el-button></template></el-table-column>
          </el-table>
        </div>
        <purchase-document-lines
            ref="linesTable"
            :type="type"
            :form="form"
            :items="items"
            :suppliers="suppliers"
            :warehouses.sync="warehouses"
            :document-revision="documentRevision"
            @request-selection-change="handleRequestSelectionChange"
            @plan-selection-change="handlePlanSelectionChange"
            @remove-request-line="removeRequestLine"
            @duplicate-order-line="duplicateOrderLine"
            @remove-order-line="removeOrderLine"
            @remove-plan-item="removePlanItem"
            @pick-item="openItemPicker"
            @select-line="selectLine"
            @supplier-split="openSupplierSplitDialog"
          />

        <div class="table-summary-bar">
          <div class="summary-left-tip">
            <i class="el-icon-circle-check text-green" />
            <span>物料行数：<strong>{{ form.items.filter(i => i.item_id).length }}</strong> / {{ form.items.length }} 行</span>
          </div>
          <div class="summary-metrics">
            <div class="metric-item">
              <span class="metric-label">数量汇总：</span>
              <strong class="metric-val highlight-green">{{ quantitySummary }}</strong>
            </div>
            <template v-if="type==='order'">
              <div class="metric-item">
                <span class="metric-label">{{ form.tax_mode === 'tax_excluded' ? '成交总额（未税）：' : '成交总额（含税）：' }}</span>
                <strong class="metric-val">¥{{ money(subtotalAmount) }}</strong>
              </div>
              <div class="metric-item">
                <span class="metric-label">未税金额：</span>
                <strong class="metric-val">¥{{ money(untaxedAmount) }}</strong>
              </div>
              <div class="metric-item">
                <span class="metric-label">税额：</span>
                <strong class="metric-val">¥{{ money(taxAmount) }}</strong>
              </div>
              <div class="metric-item">
                <span class="metric-label">含税金额：</span>
                <strong class="metric-val highlight-green">¥{{ money(totalAmount) }}</strong>
              </div>
            </template>
          </div>
        </div>
      </section>
    </section>

    <aside v-if="!['request', 'plan'].includes(type)">
      <section class="form-card summary-card">
        <div class="card-head-title">
          <span class="bar-accent"></span>
          <h3>金额 / 数量合计</h3>
        </div>
        <dl class="stat-dl">
          <dt>物料行数</dt><dd>{{ form.items.length }} 行</dd>
          <dt>数量汇总</dt><dd class="green-text">{{ quantitySummary }}</dd>
          <template v-if="type==='order'">
            <dt>{{ form.tax_mode === 'tax_excluded' ? '成交总额（未税）' : '成交总额（含税）' }}</dt><dd>¥{{ money(subtotalAmount) }}</dd>
            <dt>整单优惠</dt><dd>¥{{ money(form.discount_amount) }}</dd>
            <dt>运费</dt><dd>¥{{ money(form.freight_amount) }}</dd>
          </template>
          <template v-if="type!=='request'">
            <dt>未税金额</dt><dd>¥{{ money(untaxedAmount) }}</dd>
            <dt>税额</dt><dd>¥{{ money(taxAmount) }}</dd>
            <dt>含税金额</dt><dd class="grand-total">¥{{ money(totalAmount) }}</dd>
          </template>
          <dt v-if="type==='plan'">预计订单数</dt><dd v-if="type==='plan'">{{ expectedOrderCount }} 张</dd>
        </dl>
      </section>
    </aside>
  </div>

  <purchase-attachment-panel
    v-if="type==='order'"
    :key="documentRevision"
    title="采购附件"
    document-type="order"
    :document-id="form.id || pageRoute.params.id || null"
    :draft-token="attachmentDraftToken"
    :initial-attachments="form.attachments"
    :editable="canSaveDraft"
    :can-delete="canDeleteAttachment"
    :disabled="saving || loadingExisting"
    @uploading-change="attachmentUploading = $event"
    @change="$set(form, 'attachments', $event)"
  />

  <purchase-supplier-override-dialog ref="recommendationOverrides" />

  <!-- 采购计划：供应商分配与报价模态弹窗 -->
  <el-dialog
    :visible.sync="supplierDialogVisible"
    title="分配供应商及报价"
    width="1120px"
    top="5vh"
    append-to-body
    custom-class="supplier-split-dialog"
    :close-on-click-modal="false"
  >
    <div v-if="activeSplitRow" class="split-dialog-content">
      <!-- 1. 当前物料信息条 -->
      <div class="split-mat-card">
        <div class="mat-card-header">
          <div class="mat-title-area">
            <span class="mat-order-badge">第 {{ activeSplitValidIndex + 1 }} 项</span>
            <span class="code-badge">{{ itemCode(activeSplitRow.item_id) }}</span>
            <strong class="mat-name-txt">{{ itemNameOnly(activeSplitRow.item_id) }}</strong>
            <span class="mat-spec-pill">规格型号：{{ activeSplitRow.spec_model || itemSpec(activeSplitRow.item_id) || '无规格' }}</span>
          </div>
          <div class="mat-qty-pills">
            <span class="plan-pill">计划采购量：<strong>{{ activeSplitRow.purchase_quantity }} {{ planningUnitName(activeSplitRow) }}</strong></span>
            <span class="stock-pill">折合库存：<strong>{{ plannedBaseQty(activeSplitRow) }} {{ plannedBaseUnit(activeSplitRow) }}</strong></span>
          </div>
        </div>

        <!-- 配平进度与差额 -->
        <div class="mat-balance-banner">
          <div class="balance-labels">
            <span>计划折合库存: <strong>{{ plannedBaseQty(activeSplitRow) }} {{ plannedBaseUnit(activeSplitRow) }}</strong></span>
            <span class="divider">/</span>
            <span>已分配: <strong class="text-green">{{ allocated(activeSplitRow) }} {{ plannedBaseUnit(activeSplitRow) }}</strong></span>
            <span class="divider">/</span>
            <span>{{ allocationState(activeSplitRow).delta < 0 ? '超出计划' : '未分配差额' }}: <strong :class="allocationState(activeSplitRow).delta !== 0 ? 'text-danger' : 'text-muted'">{{ Math.abs(allocationState(activeSplitRow).delta) }} {{ plannedBaseUnit(activeSplitRow) }}</strong></span>
            <el-tag size="mini" :type="allocationTag(activeSplitRow)" style="margin-left: 10px;">
              <i :class="isPlanBalanced(activeSplitRow) ? 'el-icon-check' : 'el-icon-warning-outline'"></i>
              {{ allocationLabel(activeSplitRow) }}
            </el-tag>
          </div>
          <div class="progress-bar-track">
            <div
              class="progress-bar-fill"
              :style="{
                width: allocationState(activeSplitRow).percent + '%',
                backgroundColor: isPlanBalanced(activeSplitRow) ? '#008b4b' : (allocationState(activeSplitRow).delta < 0 ? '#ef4444' : '#f59e0b')
              }"
            ></div>
          </div>
        </div>
      </div>

      <!-- 2. 供应商列表工具栏与智能推荐 -->
      <div class="split-table-toolbar">
        <div class="toolbar-title">
          <strong>供应商分配与供货确认</strong>
          <span class="hint-text">（可分配多家供应商共同供货，单价与交期分别配置）</span>
        </div>
        <div class="toolbar-btns">
          <el-button size="mini" type="success" icon="el-icon-plus" @click="addSplitToActiveRow">添加供应商</el-button>
          <el-button v-if="canViewRecommendations()" size="mini" plain type="success" icon="el-icon-magic-stick" @click="toggleRecommendInDialog">
            {{ showRecommendInDialog ? '收起推荐' : '智能推荐供应商' }}
          </el-button>
        </div>
      </div>

      <!-- 推荐面板 -->
      <div v-if="showRecommendInDialog && canViewRecommendations()" class="dialog-recommend-box">
        <div class="recommend-head">
          <span><i class="el-icon-magic-stick"></i> 系统智能推荐供应商候选（基于历史采购、质量评分与交付率）</span>
          <el-button size="mini" type="text" :loading="recommendLoading" @click="loadRecommendations">刷新推荐</el-button>
        </div>
        <el-table :data="recommendations" size="mini" border stripe empty-text="暂无历史推荐数据">
          <el-table-column prop="supplier_name" label="供应商名称" min-width="150" show-overflow-tooltip />
          <el-table-column label="能力级别" width="85">
            <template slot-scope="scope">{{ capabilityText(scope.row.capability_level) }}</template>
          </el-table-column>
          <el-table-column label="基本单位可比价" width="130" align="right">
            <template slot-scope="scope">{{ scope.row.comparable_price == null ? '-' : '¥' + purchasePrice(scope.row.comparable_price) }}</template>
          </el-table-column>
          <el-table-column label="综合评分" width="80" align="right">
            <template slot-scope="scope">{{ scope.row.recommendation_score == null ? '-' : scope.row.recommendation_score }}</template>
          </el-table-column>
          <el-table-column label="推荐依据" min-width="130">
            <template slot-scope="scope">
              <el-tag size="mini" :type="scope.row.recommended ? 'success' : 'info'">{{ basisText(scope.row.recommendation_basis) }}</el-tag>
            </template>
          </el-table-column>
          <el-table-column label="操作" width="76" align="center">
            <template slot-scope="scope">
              <el-button type="text" size="mini" :disabled="!scope.row.auto_selectable" @click="chooseRecommendationInDialog(scope.row)">
                选用
              </el-button>
            </template>
          </el-table-column>
        </el-table>
      </div>

      <!-- 供应商拆分表格 -->
      <el-table :data="activeSplitRow.splits || []" size="small" border stripe class="dialog-splits-table" empty-text="暂未分配供应商，请点击上方「添加供应商」">
        <el-table-column type="index" label="#" width="45" align="center" />
        <el-table-column label="供应商 *" min-width="210">
          <template slot-scope="scope">
            <paged-record-select
              v-model="scope.row.supplier_id"
              size="small"
              placeholder="请选择供应商"
              style="width: 100%"
              @change="handleDialogSplitSupplierChange(activeSplitRow, scope.row)"
             entity="suppliers" :params="{ purchase_available: 1 }" :selected-rows.sync="suppliers" title="选择供应商" />
          </template>
        </el-table-column>
        <el-table-column label="采购单位" width="160">
          <template slot-scope="scope">
            <div class="table-cell-unit-wrapper">
              <paged-record-select
                v-model="scope.row.purchase_unit_id"
                size="small"
                style="width: 100%"
                :loading="Boolean(scope.row._planningPending)"
                @change="handleDialogSplitUnitChange(activeSplitRow, scope.row)"
               :key="'purchase-unit-' + activeSplitRow.item_id" :params="{ item_id: activeSplitRow.item_id }" :request="params => purchaseConversions(activeSplitRow, params)" value-key="purchase_unit_id" :selected-rows.sync="scope.row._conversionOptions" :local-rows="localConversionOptions(scope.row)" :label="purchaseOptionLabel" :columns="[{ prop: 'purchase_unit.unit_name', label: '采购单位' }, { prop: 'factor', label: '换算比例' }, { prop: 'base_unit.unit_name', label: '基本单位' }]" title="选择采购单位" />
              <el-tooltip v-if="scope.row._planningError" :content="scope.row._planningError" placement="top">
                <i class="el-icon-warning text-danger unit-cell-error-icon" />
              </el-tooltip>
            </div>
          </template>
        </el-table-column>
        <el-table-column label="分配采购量 *" width="125">
          <template slot-scope="scope">
            <el-input-number
              v-model="scope.row.purchase_quantity"
              :min="purchaseStep(scope.row)"
              :step="purchaseStep(scope.row)"
              size="small"
              controls-position="right"
              style="width: 100%"
              @change="handleDialogSplitQuantityChange(activeSplitRow, scope.row)"
            />
          </template>
        </el-table-column>
        <el-table-column label="采购单价（含税）" width="162">
          <template slot-scope="scope">
            <erp-money-input unit-price type="number" step="0.00000001" min="0"
              v-model="scope.row.purchase_unit_price"
              size="small"
              style="width: 100%"
              @change="handleDialogSplitPriceChange(scope.row)"
            />
          </template>
        </el-table-column>
        <el-table-column label="税率 (%)" width="85">
          <template slot-scope="scope">
            <el-input-number
              v-model="scope.row.tax_rate"
              :min="0"
              :max="100"
              size="small"
              controls-position="right"
              style="width: 100%"
            />
          </template>
        </el-table-column>
        <el-table-column label="成交总额（含税）" width="155" align="right">
          <template slot-scope="scope">
            <erp-money-input type="number" min="0" step="0.01" v-model="scope.row.amount" size="small" style="width: 100%" @change="handleDialogSplitAmountChange(scope.row)" />
          </template>
        </el-table-column>
        <el-table-column label="期望交期" width="135">
          <template slot-scope="scope">
            <el-date-picker
              v-model="scope.row.expected_date"
              value-format="yyyy-MM-dd"
              size="small"
              placeholder="选择交期"
              style="width: 100%"
            />
          </template>
        </el-table-column>
        <el-table-column label="操作" width="60" align="center">
          <template slot-scope="scope">
            <el-button type="text" class="danger-link" icon="el-icon-delete" @click="activeSplitRow.splits.splice(scope.$index, 1)" />
          </template>
        </el-table-column>
      </el-table>
    </div>

    <!-- 弹窗底部操作与无缝物料切换 -->
    <div slot="footer" class="dialog-split-footer">
      <div class="footer-nav">
        <el-button
          size="small"
          plain
          icon="el-icon-arrow-left"
          :disabled="activeSplitValidIndex <= 0"
          @click="navigateSplitMaterial(-1)"
        >
          上一项物料
        </el-button>
        <span class="nav-indicator">{{ activeSplitValidIndex + 1 }} / {{ validPlanItems.length }}</span>
        <el-button
          size="small"
          plain
          :disabled="activeSplitValidIndex >= validPlanItems.length - 1"
          @click="navigateSplitMaterial(1)"
        >
          下一项物料 <i class="el-icon-arrow-right" />
        </el-button>
      </div>
      <div class="footer-actions">
        <el-button size="small" type="success" @click="closeSupplierSplitDialog">确定并返回</el-button>
      </div>
    </div>
  </el-dialog>


  <purchase-item-picker ref="itemPicker" @select="applyPickedItem" @select-multiple="applyPickedMultipleItems" />

  <footer class="bottom-actions">
    <div class="bottom-actions-left">
      <span class="doc-no-pill">{{ currentDocumentNo }}</span>
      <span class="bottom-summary-meta">共 {{ form.items.length }} 行物料<template v-if="type==='order'"> · 含税总额 <strong class="green-text">¥{{ money(totalAmount) }}</strong></template><template v-else-if="type==='plan'"> · 预计金额 <strong class="green-text">¥{{ money(totalAmount) }}</strong></template></span>
    </div>
    <div class="bottom-actions-right">
      <el-button size="small" @click="$router.back()">取消返回</el-button>
      <el-button size="small" :disabled="saveDisabled" @click="save(false)">保存草稿</el-button>
      <el-button v-if="canSubmitDocument" size="small" type="success" icon="el-icon-check" :disabled="saveDisabled" @click="save(true)">{{ submitActionText }}</el-button>
    </div>
  </footer>
</section>
</template>

<script>
import cachedPageRoute from '@/utils/cachedPageRoute'
import { purchaseLineAmount, purchaseTaxParts, purchaseCents, amountFromCents, purchaseDecimal, purchasePriceText, purchasePriceRatio, purchasePriceProduct } from '@/utils/purchaseLineAmount'
import PagedRecordSelect from '@/components/common/PagedRecordSelect.vue'
import { erpDateTime } from '@/utils/dateTime'
import { listEntity } from '@/api/erp/master'
import { priceCheckText, priceWarnings } from '@/utils/purchasePriceCheck'
import { roundInvoiceAmount, sumInvoiceAmounts } from '@/utils/financeInvoiceAmount'
import { listPurchaseSalesDemands, listPurchaseSalesCandidates, listPurchaseWorkOrderCandidates, checkPurchasePrices, listPriceHistories, batchPreviewPurchaseConversions, getPurchase, getSupplierRecommendations, savePurchaseRequest, savePurchasePlan, savePurchaseOrder, submitRequest, submitPlan, submitOrder } from '@/api/erp/purchase'
import { reserveForCreatePage, clearCreatePageReservation } from '@/utils/documentNumberReservation'
import PurchaseItemPicker from '@/components/purchase/PurchaseItemPicker.vue'
import PurchaseAttachmentPanel from '@/components/purchase/PurchaseAttachmentPanel.vue'
import PurchaseSalesCustomContext from '@/components/purchase/PurchaseSalesCustomContext.vue'
import { purchaseScopes, purchaseScopeLabel, purchaseScopeIssue, purchaseSourceLocked, purchaseScopeMatches, validPurchaseScope } from '@/utils/purchaseManagementScope.mjs'
import { planAllocation } from '@/utils/purchasePlanAllocation'
import PurchaseDocumentLines from '@/components/purchase/PurchaseDocumentLines.vue'
import PurchaseSupplierOverrideDialog from '@/components/purchase/PurchaseSupplierOverrideDialog.vue'
import purchaseDocumentLineMethods from '@/components/purchase/purchaseDocumentLineMethods'

export default {
  mixins: [cachedPageRoute],
  components: { PagedRecordSelect, PurchaseItemPicker, PurchaseAttachmentPanel, PurchaseSalesCustomContext, PurchaseDocumentLines, PurchaseSupplierOverrideDialog },
  props: { type: { type: String, required: true } },
  data: () => ({
    form: { management_scope: 'factory', items: [] },
    documentRevision: 0,
    savedSalesOrderId: null,
    salesPreviewRows: null,
    salesPreviewRevision: 0,
    salesDemandOrigin: null,
    warehouseRevision: 0,
    scopeChanging: false,
    saving: false,
    documentIssue: '',
    orderConflict: '',
    attachmentUploading: false,
    items: [],
    suppliers: [],
    warehouses: [],
    activeIndex: 0,
    reservation: null,
    recommendations: [],
    recommendLoading: false,
    recommendationRevision: 0,
    pickerTarget: null,
    attachmentDraftToken: '',
    selectedRequestRows: [],
    salesCandidateColumns: [{ prop: 'sales_order_no', label: '销售订单' }, { prop: 'customer_name', label: '客户' }],
    workOrderCandidateColumns: [{ prop: 'work_order_no', label: '工单编号' }, { prop: 'item_name', label: '物料' }, { prop: 'product_name', label: '产品' }],
    selectedPlanRows: [],
    supplierDialogVisible: false,
    loadingExisting: false,
    activeSplitRow: null,
    activeSplitIndex: 0,
    showRecommendInDialog: false,
    isPlanAllExpanded: false,
    defaultWarehouseId: null,
    defaultExpectedDate: '',
    batchPriorityTemp: 'normal',
    showOrderRecommend: true
  }),
  computed: {
    salesDemandChanged() {
      const source = this.salesDemandOrigin
      return !!source && (this.form.source_type !== 'sales' || Number(this.form.source_id) !== source.orderId
        || !this.form.items.includes(source.line) || Number(source.line.item_id) !== source.itemId)
    },
    salesPreviewOrderId() {
      if (this.type !== 'request' || this.form.source_type !== 'sales' || !this.form.source_id) return null
      const id = Number(this.form.source_id)
      // 保存过的单据自带本单资料。新增、换单或补入新物料时才按来源订单读取，避免受待采列表分页影响。
      return id !== this.savedSalesOrderId || this.form.items.some(line => line.item_id && !line.id) ? id : null
    },
    salesCustomContext() {
      const savedRows = this.form.sales_custom_context || []
      const materialIds = new Set(this.form.items.map(line => Number(line.item_id)).filter(Boolean))
      if (this.salesPreviewOrderId) {
        // 待采入口已有当前行的资料，整单查询返回前可直接查看。换单或换料后不再沿用。
        const source = this.salesDemandOrigin
        const fallback = source && !this.salesDemandChanged ? [source.demand] : savedRows
        return (this.salesPreviewRows || fallback).filter(row => Number(row.sales_order_id) === this.salesPreviewOrderId
          && (!materialIds.size || materialIds.has(Number(row.item_id))))
      }
      if (this.savedSalesOrderId && !this.form.source_id) return []
      const lineIds = new Set(this.form.items.map(line => Number(line.id)).filter(Boolean))
      return savedRows.filter(row => {
        const sources = row[`${this.type}_item_ids`]
        return materialIds.has(Number(row.item_id)) && (!sources?.length || sources.some(id => lineIds.has(Number(id))))
      })
    },
    accessIssue() {
      if (!this.pageRoute.params.id) return this.$can(`purchase.${this.type}.create`) ? '' : '没有该采购单据的创建权限'
      return this.canEditDocument() ? '' : '编辑该采购单据需要同时具备查看和编辑权限'
    },
    canSaveDraft() {
      if (this.documentIssue || this.accessIssue) return false
      if (this.pageRoute.params.id && Number(this.pageRoute.params.id) !== Number(this.form.id)) return false
      return !this.form.id || (this.canEditDocument() && this.editableState(this.form))
    },
    canSubmitDocument() {
      return this.canSaveDraft && this.hasSubmitPermission()
    },
    canDeleteAttachment() {
      if (this.type !== 'order' || !this.$can('purchase.order.view')
        || !this.$can(['purchase.order.edit', 'purchase.order.delete'])) return false
      if (!this.form.id) return !this.pageRoute.params.id && !!this.attachmentDraftToken
      return this.form.purchase_status === 'draft' && (!this.pageRoute.params.id || Number(this.pageRoute.params.id) === Number(this.form.id))
    },
    saveDisabled() { return !this.canSaveDraft || !!this.scopeIssue || this.scopeChanging || this.saving || this.attachmentUploading || this.loadingExisting },
    flowSteps() {
      return [
        { key: 'request', label: '采购需求' },
        { key: 'plan', label: '采购计划' },
        { key: 'order', label: '采购订单' },
        { key: 'receipt', label: '到货验收' }
      ]
    },
    activeFlowIndex() {
      return ['request', 'plan', 'order'].indexOf(this.type)
    },
    currentDocumentNo() {
      if (this.type === 'request') return this.form.request_no || '系统预占生成'
      if (this.type === 'plan') return this.form.plan_no || '系统预占生成'
      return this.form.purchase_order_no || '系统预占生成'
    },
    currentStatusLabel() {
      if (this.type === 'request') {
        const map = { draft: '草稿', confirmed: '已确认', closed: '已关闭', cancelled: '已取消', partially_planned: '部分转计划', planned: '已转计划' }
        return this.form.id ? (map[this.form.request_status] || this.form.request_status || '草稿') : '草稿'
      }
      if (this.type === 'plan') return this.planStatusLabel
      if (this.type === 'order') {
        const map = { draft: '草稿', submitted: '已提交', approved: '已审核', confirmed: '已确认', partially_received: '部分到货', received: '已到货', closed: '已关闭', cancelled: '已取消' }
        return map[this.form.purchase_status] || this.form.purchase_status || '草稿'
      }
      return '草稿'
    },
    currentStatusTag() {
      if (this.type === 'request') {
        const status = this.form.request_status || 'draft'
        return ['confirmed', 'partially_planned', 'planned'].includes(status) ? 'success' : status === 'cancelled' ? 'danger' : 'info'
      }
      if (this.type === 'plan') return this.planStatusTag
      if (this.type === 'order') {
        const status = this.form.purchase_status || 'draft'
        return ['approved', 'confirmed', 'received'].includes(status) ? 'success' : status === 'cancelled' ? 'danger' : ['submitted', 'partially_received'].includes(status) ? 'warning' : 'info'
      }
      return 'info'
    },
    submitActionText() {
      return this.type === 'request' ? '确认需求' : this.type === 'order' ? '提交订单' : '提交计划'
    },
    scopeOptions() { return purchaseScopes },
    legacySalesSource() { return Boolean(this.form.id && !this.form.source_id && (this.form.items || []).some(row => (row.sales_allocations || []).length)) },
    scopeIssue() { return purchaseScopeIssue(this.form, this.items) },
    scopeLocked() { return this.scopeChanging || this.saving || purchaseSourceLocked(this.form) || (this.type === 'request' && ['production', 'sales', 'production_shortage'].includes(this.form.source_type)) },
    scopedWarehouses() { return this.warehouses.filter(row => purchaseScopeMatches(row, this.form.management_scope)) },
    validPlanItems() {
      return (this.form.items || []).filter(i => i.item_id)
    },
    activeSplitValidIndex() {
      if (!this.activeSplitRow) return 0
      return this.validPlanItems.indexOf(this.activeSplitRow)
    },
    title() { return `${this.pageRoute.params.id ? '编辑' : '新增'}${this.type === 'request' ? '采购需求' : this.type === 'plan' ? '采购计划' : '采购订单'}` },
    validSuppliers() {
      return this.suppliers.filter(s => s.supplier_name && s.status === 'enabled' &&
        (s.approval_status || 'approved') === 'approved' && !s.is_blacklisted &&
        (s.cooperation_status || 'normal') === 'normal' && !s.purchase_restricted &&
        (s.quality_status || 'normal') !== 'frozen')
    },
    activeLine() { return this.form.items[this.activeIndex] },
    headerRules() {
      const required = message => [{ required: true, message, trigger: ['change', 'blur'] }]
      if (this.type === 'order') return { supplier_id: required('请选择供应商'), order_date: required('请选择订单日期'), expected_arrival_date: required('提交订单前请填写预计到货日期') }
      if (this.type === 'request') {
        const rules = { required_date: required('请选择采购交期') }
        if (this.form.source_type === 'sales' && !this.legacySalesSource) rules.source_id = required('请选择需求所属的销售订单')
        return rules
      }
      return {}
    },
    planSourceText() {
      if (this.form.source_type === 'purchase_request' || this.form.data_source === 'purchase_request') {
        return `采购需求转入 (${this.form.source_no || ''})`
      }
      // 计划没有单独来源字段：明细关联了采购需求即为需求转入，并显示需求单号。
      const requestNos = [...new Set((this.form.items || []).map(row => row.request && row.request.request_no).filter(Boolean))]
      if (requestNos.length) return `采购需求转入（${requestNos.join('、')}）`
      if ((this.form.items || []).some(row => row.request_id || row.request_item_id)) return '采购需求转入'
      if (this.form.remark && this.form.remark.includes('采购需求')) {
        return '采购需求转入'
      }
      return '手工创建'
    },
    planStatusLabel() {
      const map = { draft: '草稿', submitted: '已提交', approved: '已审核', rejected: '已驳回', closed: '已关闭', cancelled: '已取消' }
      return map[this.form.plan_status] || this.form.plan_status || '草稿'
    },
    planStatusTag() {
      const status = this.form.plan_status || 'draft'
      return ['approved', 'confirmed'].includes(status) ? 'success' : ['rejected', 'cancelled'].includes(status) ? 'danger' : ['submitted', 'pending'].includes(status) ? 'warning' : 'info'
    },
    unallocatedPlanItemsCount() {
      if (this.type !== 'plan') return 0
      return (this.form.items || []).filter(line => !this.isPlanBalanced(line)).length
    },
    unallocatedSupplierItemsCount() {
      if (this.type !== 'plan') return 0
      return (this.form.items || []).filter(line => line.item_id && !this.hasAllocatedSupplier(line)).length
    },
    uniqueAllocatedSuppliersCount() {
      if (this.type !== 'plan') return 0
      const set = new Set()
      ;(this.form.items || []).forEach(line => {
        ;(line.splits || []).forEach(s => {
          if (s.supplier_id) set.add(s.supplier_id)
        })
      })
      return set.size
    },
    planAllocationComplete() {
      return this.type === 'plan' && (this.form.items || []).length > 0 && this.unallocatedPlanItemsCount === 0 && this.unallocatedSupplierItemsCount === 0
    },
    quantitySummary() {
      const groups = new Map()
      const rows = this.form.items || []
      rows.forEach(line => {
        const quantity = ['request', 'plan'].includes(this.type) ? line.purchase_quantity : line.qty
        const unit = this.type === 'order' ? this.conversionUnitName(line) : this.planningUnitName(line)
        if (!line.item_id || !Number(quantity)) return
        groups.set(unit, Number(groups.get(unit) || 0) + Number(quantity))
      })
      return groups.size ? [...groups.entries()].map(([unit, quantity]) => `${Number(quantity).toLocaleString('zh-CN', { maximumFractionDigits: 6 })} ${unit}`).join('；') : '0'
    },
    baseQuantitySummary() {
      const groups = new Map()
      const rows = this.form.items || []
      rows.forEach(line => {
        const snap = line._planningPreview || line.purchase_conversion_snapshot
        const quantity = snap ? Number(snap.planned_base_qty || 0) : (['request', 'plan'].includes(this.type) ? Number(line.purchase_quantity || 0) : Number(line.qty || 0))
        const unit = snap?.base_unit_name_snapshot || this.itemUnitName(line.item_id)
        if (!line.item_id || !quantity) return
        groups.set(unit, Number(groups.get(unit) || 0) + quantity)
      })
      return groups.size ? [...groups.entries()].map(([unit, quantity]) => `${Number(quantity).toLocaleString('zh-CN', { maximumFractionDigits: 6 })} ${unit}`).join('；') : '0'
    },
    hasConversionDifference() {
      return this.quantitySummary !== this.baseQuantitySummary && this.baseQuantitySummary !== '0'
    },
    subtotalAmount() {
      const rows = this.type === 'plan' ? this.form.items.flatMap(line => line.splits || []) : this.form.items
      return sumInvoiceAmounts(rows.map(line => this.dealAmount(line, this.type === 'plan')))
    },
    lineTotals() {
      return this.linesForAmount().map(line => purchaseTaxParts(line.amount, line.tax, this.form.tax_mode))
    },
    untaxedAmount() {
      const freight = this.type === 'order' ? this.form.freight_amount : 0
      return sumInvoiceAmounts([...this.lineTotals.map(line => line.excl), freight])
    },
    taxAmount() { return sumInvoiceAmounts(this.lineTotals.map(line => line.tax)) },
    totalAmount() { return sumInvoiceAmounts([this.untaxedAmount, this.taxAmount]) },
    expectedOrderCount() { return new Set(this.form.items.flatMap(i => (i.splits || []).map(s => s.supplier_id).filter(Boolean))).size }
  },
  watch: {
    salesDemandChanged(changed) {
      if (!changed) return
      // 换客户或换料时不能把原销售行的定制说明写入新单，只清理本次带入且未人工修改的备注。
      const { line, remark } = this.salesDemandOrigin
      if (this.form.remark === remark) this.form.remark = ''
      if (line.remark === remark) line.remark = ''
      this.salesDemandOrigin = null
    },
    async salesPreviewOrderId(id) {
      const revision = ++this.salesPreviewRevision
      this.salesPreviewRows = null
      if (!id) return
      const current = () => !this._isDestroyed && revision === this.salesPreviewRevision && id === this.salesPreviewOrderId
      try {
        const { data } = await listPurchaseSalesDemands({ sales_order_id: id })
        if (current()) this.salesPreviewRows = data.sales_custom_context || []
      } catch (error) {
        if (current()) this.$message.error(error.userMessage || '关联销售图纸与定制要求加载失败，请清空后重新选择销售订单')
      }
    },
    type(newType, oldType) {
      if (newType !== oldType) this.initializeDocument()
    },
    // 采购订单换供应商后，为未填单价的明细带出该供应商最近一次采购价。
    'form.supplier_id'(value, old) {
      if (this.loadingExisting || this.type !== 'order' || !value || value === old) return
      ;(this.form.items || []).forEach(line => this.fillReferencePrice(line))
    }
  },
  async mounted() { await this.initializeDocument() },
  beforeDestroy() { ++this.documentRevision; ++this.warehouseRevision; this.$refs.recommendationOverrides?.cancel() },
  methods: {
    ...purchaseDocumentLineMethods,
    canEditDocument() {
      const permission = `purchase.${this.type}`
      return this.$can(`${permission}.view`) && this.$can(`${permission}.edit`)
    },
    hasSubmitPermission() {
      return this.$can({ request: 'purchase.request.submit', plan: 'purchase.plan.edit', order: 'purchase.order.edit' }[this.type])
    },
    editableState(row) {
      if (row.deleted_at) return false
      if (this.type === 'request') return row.can_edit === true
      if (this.type === 'plan') return row.plan_status === 'draft'
      return row.purchase_status === 'draft'
    },
    canViewRecommendations() { return this.$can('purchase.supplier_recommendation.view') },
    listPurchaseSalesCandidates,
    listPurchaseWorkOrderCandidates,
    salesCandidateLabel(row) { return [row.sales_order_no, row.customer_name].filter(Boolean).join(' · ') },
    selectSourceSalesOrder(row) { this.$set(this.form, 'source_no', row?.sales_order_no || '') },
    workOrderCandidateLabel(row) { return [row.work_order_no, row.product_name || row.item_name].filter(Boolean).join(' · ') },
    selectSourceWorkOrder(row) { this.$set(this.form, 'source_no', row?.work_order_no || '') },
    changeRequestSource() {
      this.$set(this.form, 'source_no', '')
      this.$set(this.form, 'source_id', null)
    },
    scopeLabel(scope) { return purchaseScopeLabel(scope) },
    async loadScopedWarehouses() {
      const revision = ++this.warehouseRevision
      const scope = this.form.management_scope
      this.warehouses = []
      if (!validPurchaseScope(scope)) return
      const rows = (this.form.items || []).flatMap(line => [line, ...(line._allocations || line.allocations || [])])
      const warehouseIds = [...new Set(rows.map(row => row.warehouse_id).filter(Boolean))]
      try {
        const warehouses = warehouseIds.length
          ? await listEntity('warehouses', { management_scope: scope, statuses: ['enabled', 'active'], ids: warehouseIds, per_page: warehouseIds.length }) : null
        if (revision !== this.warehouseRevision || scope !== this.form.management_scope) return
        this.warehouses = warehouses?.data.data || []
      } catch (error) { if (revision === this.warehouseRevision) this.$message.error(error.userMessage || '仓库加载失败') }
    },
    async changeManagementScope(scope) {
      if (scope === this.form.management_scope || !validPurchaseScope(scope) || this.scopeLocked) return
      this.scopeChanging = true
      const document = this.form
      try {
        if (document.items.some(row => row.item_id || row.warehouse_id)) await this.$confirm('切换管理类型将清空全部采购明细、供应商分配及目标仓库，是否继续？', '切换管理类型', { type: 'warning', confirmButtonText: '清空并切换' })
        if (this.form !== document) return
        this.documentRevision++
        this.recommendationRevision++
        this.pickerTarget = null
        if (this.$refs.itemPicker) this.$refs.itemPicker.visible = false
        this.supplierDialogVisible = false
        this.activeSplitRow = null
        this.selectedPlanRows = []
        this.selectedRequestRows = []
        this.defaultWarehouseId = null
        this.defaultExpectedDate = ''
        this.batchPriorityTemp = 'normal'
        this.recommendations = []
        this.recommendLoading = false
        this.$set(document, 'management_scope', scope)
        this.$set(document, 'items', [])
        if (this.type === 'request') {
          this.$set(document, 'required_date', '')
          this.addRequestLine()
        } else if (this.type === 'plan') this.addPlanItem()
        else this.addLine()
        this.activeIndex = 0
        await this.loadScopedWarehouses()
      } catch (error) { if (error !== 'cancel' && error !== 'close') this.$message.error(error.userMessage || '管理类型切换失败') }
      finally { this.scopeChanging = false }
    },
    canPickScope(items) {
      if (!validPurchaseScope(this.form.management_scope) || items.some(item => !purchaseScopeMatches(item, this.form.management_scope))) {
        this.$message.warning('请选择与单据管理类型一致的物料')
        return false
      }
      return true
    },
    async initializeMissingPlanningLines() {
      await Promise.all(this.form.items.filter(line => line.item_id && !line.purchase_unit_id).map(line => this.loadLineConversions(line)))
    },
    currentSelectedItems() {
      return (this.form.items || [])
        .filter(row => row.item_id)
        .map(row => {
          const item = this.getItem(row.item_id)
          return item || {
            id: row.item_id,
            item_code: this.itemCode(row.item_id),
            item_name: this.itemNameOnly(row.item_id),
            unit: { symbol: this.itemUnitName(row.item_id) }
          }
        })
    },
    handleRequestSelectionChange(rows) {
      this.selectedRequestRows = rows
    },
    async removeSelectedLines() {
      if (!this.selectedRequestRows.length) return
      try {
        await this.$confirm(`确定删除选中的 ${this.selectedRequestRows.length} 行物料吗？`, '提示', { type: 'warning' })
        this.form.items = this.form.items.filter(item => !this.selectedRequestRows.includes(item))
        this.selectedRequestRows = []
        if (!this.form.items.length) {
          this.addRequestLine()
        }
        this.$message.success('已批量删除所选行')
      } catch (e) {
        // cancel
      }
    },
    async clearAllLines() {
      try {
        await this.$confirm('确定清空所有物料明细吗？', '提示', { type: 'warning' })
        this.form.items = []
        this.addRequestLine()
        this.selectedRequestRows = []
        this.$message.success('已清空物料明细')
      } catch (e) {
        // cancel
      }
    },
    batchSetPriority(priority) {
      if (!this.selectedRequestRows.length) return this.$message.warning('请先勾选需要设置优先级的物料行')
      const nextPriority = priority || this.batchPriorityTemp || 'normal'
      this.selectedRequestRows.forEach(row => {
        this.$set(row, 'priority', nextPriority)
      })
      const labelMap = { urgent: '紧急', high: '高', normal: '中', low: '低' }
      this.$message.success(`已为 ${this.selectedRequestRows.length} 行设置优先级：${labelMap[nextPriority] || nextPriority}`)
    },
    onHeaderDefaultWarehouseChange(warehouseId) {
      if (!warehouseId) return
      let filled = 0
      this.form.items.forEach(row => {
        if (!row.warehouse_id) {
          this.$set(row, 'warehouse_id', warehouseId)
          filled++
        }
      })
      if (filled > 0) this.$message.success(`已为 ${filled} 行空白仓库明细填入默认目标仓库`)
    },
    syncDefaultWarehouseToLines() {
      if (!this.defaultWarehouseId) return this.$message.warning('请先在基础信息中选择默认目标仓库')
      if (this.warehouses.some(r => Number(r.id) === Number(this.defaultWarehouseId)) && !this.scopedWarehouses.some(r => Number(r.id) === Number(this.defaultWarehouseId))) {
        return this.$message.warning('默认仓库与当前单据管理类型不一致，请重新选择')
      }
      this.form.items.forEach(row => {
        this.$set(row, 'warehouse_id', this.defaultWarehouseId)
      })
      this.$message.success(`已同步目标仓库到全部 ${this.form.items.length} 行明细`)
    },
    onHeaderDefaultDateChange(value) {
      if (!value) return
      let filled = 0
      this.form.items.forEach(row => {
        if (!row.expected_date) {
          this.$set(row, 'expected_date', value)
          filled++
        }
      })
      const label = this.type === 'request' ? '采购交期' : '默认期望交期'
      if (filled > 0) this.$message.success(`已为 ${filled} 行空白交期明细填入${label}：${value}`)
    },
    syncDefaultDateToLines() {
      const isRequest = this.type === 'request'
      const date = isRequest ? this.form.required_date : this.defaultExpectedDate
      if (!date) return this.$message.warning(isRequest ? '请先在基础信息中选择采购交期' : '请先在基础信息中选择默认期望交期')
      this.form.items.forEach(row => {
        this.$set(row, 'expected_date', date)
        if (this.type === 'plan') {
          ;(row.splits || []).forEach(split => {
            if (!split.expected_date) this.$set(split, 'expected_date', date)
          })
        }
      })
      this.$message.success(`已同步${isRequest ? '采购交期' : '期望交期'}（${date}）到全部 ${this.form.items.length} 行明细`)
    },
    syncOrderArrivalDateToLines() {
      if (!this.form.expected_arrival_date) return this.$message.warning('请先在基础信息中填写预计到货日期')
      this.form.items.forEach(row => {
        this.$set(row, 'expected_arrival_date', this.form.expected_arrival_date)
      })
      this.$message.success(`已同步预计到货日期（${this.form.expected_arrival_date}）到全部 ${this.form.items.length} 行明细`)
    },
    removeRequestLine(index) {
      const target = this.form.items[index]
      this.form.items.splice(index, 1)
      if (target) this.selectedRequestRows = this.selectedRequestRows.filter(r => r !== target)
      if (!this.form.items.length) this.addRequestLine()
    },
    duplicateOrderLine(index) {
      if (this.type === 'order' && this.form.plan_id) return this.$message.warning('计划生成订单须保留计划明细')
      const source = this.form.items[index]
      if (!source) return
      const copy = {
        ...source,
        _conversionOptions: [...(source._conversionOptions || [])]
      }
      ;['id', 'order_item_id', 'plan_item_id', 'plan_split_id', '_priceHint', 'recommended_supplier_id_snapshot', 'recommended_price_snapshot', 'recommendation_basis_snapshot', 'recommendation_time', 'supplier_override_reason', 'supplier_override_remark'].forEach(k => delete copy[k])
      this.form.items.splice(index + 1, 0, copy)
      this.activeIndex = index + 1
    },
    removeOrderLine(index) {
      if (this.type === 'order' && this.form.plan_id) return this.$message.warning('计划生成订单须保留计划明细')
      this.form.items.splice(index, 1)
      if (!this.form.items.length) this.addLine()
      if (this.activeIndex >= this.form.items.length) this.activeIndex = Math.max(0, this.form.items.length - 1)
    },
    toggleOrderRecommendPanel() {
      this.showOrderRecommend = !this.showOrderRecommend
      if (this.showOrderRecommend && !this.recommendations.length && this.activeLine && this.activeLine.item_id) {
        this.loadRecommendations()
      }
    },
    async batchSetDeliveryDate() {
      if (!this.selectedRequestRows.length) return this.$message.warning('请先勾选需要设置交期的物料行')
      try {
        const { value } = await this.$prompt('请输入统一采购交期 (YYYY-MM-DD)', '批量设置采购交期', {
          inputType: 'date',
          inputValue: new Date().toISOString().slice(0, 10),
          confirmButtonText: '应用到所选行'
        })
        if (value) {
          this.selectedRequestRows.forEach(row => {
            this.$set(row, 'expected_date', value)
          })
          this.$message.success(`已为 ${this.selectedRequestRows.length} 行设置采购交期：${value}`)
        }
      } catch (e) {
        // cancel
      }
    },
    batchSetWarehouse(warehouseId) {
      if (!this.scopedWarehouses.some(row => Number(row.id) === Number(warehouseId))) return this.$message.warning('只能选择当前管理类型的仓库')
      if (!this.selectedRequestRows.length) return this.$message.warning('请先勾选物料行')
      this.selectedRequestRows.forEach(row => {
        this.$set(row, 'warehouse_id', warehouseId)
      })
      this.$message.success(`已为 ${this.selectedRequestRows.length} 行更新目标仓库`)
    },
    async initializeDocument() {
      const revision = ++this.documentRevision
      this.salesPreviewRevision++
      this.salesPreviewRows = null
      this.savedSalesOrderId = null
      this.salesDemandOrigin = null
      this.documentIssue = ''
      this.attachmentDraftToken = ''
      this.attachmentUploading = false
      this.orderConflict = ''
      this.$refs.recommendationOverrides?.cancel()
      this.warehouseRevision++
      this.pickerTarget = null
      this.items = []
      this.warehouses = []
      if (this.$refs.itemPicker) this.$refs.itemPicker.visible = false
      this.supplierDialogVisible = false
      this.activeSplitRow = null
      this.selectedPlanRows = []
      this.selectedRequestRows = []
      this.defaultWarehouseId = null
      this.defaultExpectedDate = ''
      this.batchPriorityTemp = 'normal'
      this.recommendationRevision++
      this.recommendLoading = false
      this.activeIndex = 0
      this.recommendations = []
      this.reservation = null
      if (this.accessIssue) return
      if (this.pageRoute.params.id) {
        this.loadingExisting = true
        this.form = { management_scope: 'factory', items: [] }
        try { await this.loadExisting() }
        catch (error) {
          if (revision === this.documentRevision) this.documentIssue = error.userMessage || '采购单据加载失败，请刷新后重试'
          return
        }
        finally { if (revision === this.documentRevision) this.loadingExisting = false }
      }
      else {
        this.loadingExisting = false
        this.initBlank()
        if (this.type === 'request' && this.pageRoute.query.sales_demand_id) {
          this.loadingExisting = true
          try { await this.applySalesDemand(revision) }
          catch (error) {
            if (revision === this.documentRevision) {
              this.form.items = []
              this.$message.error(error.userMessage || error.message || '销售待采需求带入失败')
            }
            return
          } finally { if (revision === this.documentRevision) this.loadingExisting = false }
        }
        if (revision === this.documentRevision && this.type === 'request') {
          // 初始化替换表单会触发 Element 自动校验，首次展示只标必填。
          this.$nextTick(() => this.$refs.headerForm?.clearValidate('required_date'))
        }
        if (revision === this.documentRevision) await this.reserveNumber()
      }
      if (revision === this.documentRevision && !this.documentIssue) await this.loadScopedWarehouses()
    },
    async applySalesDemand(revision) {
      const fulfillmentId = this.pageRoute.query.sales_demand_id
      const { data } = await listPurchaseSalesDemands({ fulfillment_id: fulfillmentId, per_page: 10 })
      if (revision !== this.documentRevision) return
      const demand = (data.data || []).find(row => Number(row.fulfillment_id) === Number(fulfillmentId))
      const pendingQty = Number(demand?.pending_base_qty)
      if (!demand?.item || !Number.isFinite(pendingQty) || pendingQty <= 0) throw new Error('该销售需求已变化或已不在待采范围，请返回列表刷新')
      const remark = `${demand.sales_order_no} 第 ${demand.line_no} 行${demand.is_special_customized ? ' · 特殊定制：' + (demand.customization_description || '') : ''}`
      const line = {
        item_id: demand.item_id, item: demand.item, spec_model: demand.spec || '',
        purchase_unit_id: demand.base_unit_id, purchase_quantity: pendingQty,
        expected_date: String(demand.required_delivery_date || '').slice(0, 10),
        warehouse_id: null, priority: 'normal', remark, _conversionOptions: []
      }
      this.form = { ...this.form, management_scope: 'factory', source_type: 'sales', required_date: line.expected_date,
        source_id: demand.sales_order_id, source_no: demand.sales_order_no, remark, items: [line] }
      this.salesDemandOrigin = { orderId: Number(demand.sales_order_id), itemId: Number(demand.item_id), line, remark, demand }
      this.rememberItem(demand.item)
      // 待采量按销售冻结的基本单位带入，不能把销售单位数量误当采购单位数量。
      await this.loadLineConversions(line, false)
    },
    initBlank() {
      const today = new Date().toISOString().slice(0, 10)
      this.attachmentDraftToken = this.newDraftToken()
      const scope = this.pageRoute.query.management_scope
      const managementScope = validPurchaseScope(scope) ? scope : 'factory'
      if (this.type === 'request') this.form = { management_scope: managementScope, request_no: '', request_date: today, required_date: '', source_type: 'manual', items: [{ item_id: null, spec_model: '', purchase_quantity: 1, expected_date: '', warehouse_id: this.defaultWarehouseId || null, priority: 'normal' }] }
      if (this.type === 'plan') this.form = { management_scope: managementScope, plan_no: '', plan_date: today, items: [{ _rowKey: Date.now(), item_id: null, spec_model: '', unit_id: null, purchase_quantity: 1, expected_date: this.defaultExpectedDate || '', splits: [] }] }
      if (this.type === 'order') this.form = { management_scope: managementScope, purchase_order_no: '', supplier_id: null, order_date: today, expected_arrival_date: '', currency: 'CNY', tax_mode: 'tax_included', freight_amount: 0, discount_amount: 0, items: [{ item_id: null, spec_model: '', qty: 1, unit_price: 0, amount: 0, tax_rate: 13, expected_arrival_date: '' }] }
    },
    async reserveNumber() {
      const revision = this.documentRevision
      const type = this.type
      const path = this.pageRoute.path
      const documentTypes = { request: 'purchase_request', plan: 'purchase_plan', order: 'purchase_order' }
      const fields = { request: 'request_no', plan: 'plan_no', order: 'purchase_order_no' }
      try {
        const reservation = await reserveForCreatePage(documentTypes[type], path)
        if (revision !== this.documentRevision || path !== this.pageRoute.path) return
        this.reservation = reservation
        this.$set(this.form, fields[type], reservation.document_no)
      } catch (e) {
        this.$message.error(e.userMessage || '单据编号预生成失败，请重新打开新增页面')
      }
    },
    async loadExisting() {
      const revision = this.documentRevision
      const map = { request: 'requests', plan: 'plans', order: 'orders' }
      const res = await getPurchase(map[this.type], this.pageRoute.params.id)
      if (revision !== this.documentRevision) return
      const data = res.data
      if (this.type === 'request' && data.source_type === 'sales') this.savedSalesOrderId = Number(data.source_id)
      if (!this.editableState(data)) {
        this.documentIssue = this.type === 'request' ? '当前采购需求已不可编辑' : '只有草稿状态的采购计划或订单可以编辑'
        return
      }
      if (data.supplier) this.suppliers = [data.supplier]
      this.attachmentDraftToken = ''
      ;(data.items || []).forEach(line => this.rememberItem(line.item))
      let document
      if (this.type === 'request') document = {
        ...data,
        required_date: String(data.required_date || data.items?.find(i => i.expected_date)?.expected_date || '').slice(0, 10),
        items: (data.items || []).map(i => ({ ...i, spec_model: i.spec_model || i.item?.spec_model || i.item?.spec || i.item?.model || '', purchase_quantity: Number(i.purchase_conversion_snapshot?.purchase_qty ?? i.request_qty), purchase_unit_id: i.purchase_conversion_snapshot?.purchase_unit_id || i.unit_id }))
      }
      if (this.type === 'plan') document = { ...data, items: (data.items || []).map(i => ({ _rowKey: i.id || (Date.now() + Math.random()), ...i, spec_model: i.spec_model || i.item?.spec_model || i.item?.spec || i.item?.model || '', purchase_quantity: Number(i.purchase_conversion_snapshot?.purchase_qty ?? i.required_qty ?? i.plan_qty), purchase_unit_id: i.purchase_conversion_snapshot?.purchase_unit_id || i.unit_id, splits: (i.splits || []).map(s => ({ ...s, purchase_quantity: Number(s.purchase_conversion_snapshot?.purchase_qty ?? s.purchase_qty), purchase_unit_id: s.purchase_conversion_snapshot?.purchase_unit_id || i.unit_id, purchase_unit_price: purchasePriceText(s.purchase_conversion_snapshot?.purchase_unit_price ?? s.unit_price), unit_price: purchasePriceText(s.unit_price), tax_rate: Number(s.tax_rate) })) })) }
      if (this.type === 'order') document = { ...data, discount_amount: Number(data.discount_amount || 0), freight_amount: Number(data.freight_amount || 0), items: (data.items || []).map(i => ({ ...i, spec_model: i.spec_model || i.item?.spec_model || i.item?.spec || i.item?.model || '', qty: Number(i.purchase_qty || i.order_qty), unit_price: purchasePriceText(i.purchase_unit_price ?? i.unit_price), amount: roundInvoiceAmount(i.amount ?? purchaseLineAmount(i.purchase_qty || i.order_qty, i.purchase_unit_price ?? i.unit_price)), tax_rate: Number(i.tax_rate), _conversionOptions: [] })) }
      const lines = document.items
      const { data: conversionData } = await batchPreviewPurchaseConversions({
        item_ids: [...new Set(lines.map(line => line.item_id).filter(Boolean))],
        selections: lines.flatMap(line => [line, ...(line.splits || [])].map(row => ({
          item_id: line.item_id, unit_id: row.purchase_conversion_snapshot?.purchase_unit_id || row.purchase_unit_id || null
        })))
      })
      if (revision !== this.documentRevision) return
      const jobs = []
      for (const line of lines) {
        const snap = line.purchase_conversion_snapshot
        if (snap) this.$set(line, 'purchase_unit_id', snap.purchase_unit_id)
        this.applyLineConversionOptions(line, conversionData.data.options[line.item_id] || [], false)
        if (['request', 'plan'].includes(this.type)) jobs.push({ line, target: line, payload: this.planningPreviewPayload(line, null, document.id) })
        else this.applyConversion(line, false)
        if (this.type === 'plan') {
          for (const split of line.splits || []) {
            await this.initializeSplit(line, split, false)
            jobs.push({ line, target: split, payload: this.planningPreviewPayload(line, split, document.id) })
          }
        }
      }
      if (revision !== this.documentRevision) return
      if (!jobs.length) {
        this.form = document
        return
      }
      jobs.forEach(job => {
        job.revision = Number(job.target._planningRevision || 0) + 1
        this.$set(job.target, '_planningRevision', job.revision)
        this.$set(job.target, '_planningPending', true)
        this.$set(job.target, '_planningError', '')
      })
      const current = job => revision === this.documentRevision && job.target._planningRevision === job.revision
      try {
        const { data: result } = await batchPreviewPurchaseConversions({ lines: jobs.map(job => job.payload) })
        jobs.forEach((job, index) => {
          if (!current(job)) return
          const preview = result.data.previews[index]
          if (preview?.data) this.applyPlanningPreview(job.line, job.target, preview.data)
          else this.$set(job.target, '_planningError', preview?.error || '采购换算计算失败')
        })
      } catch (error) {
        jobs.filter(current).forEach(job => this.$set(job.target, '_planningError', error.userMessage || '采购换算计算失败'))
      } finally {
        jobs.filter(current).forEach(job => this.$set(job.target, '_planningPending', false))
        // 初始化完成后才挂载行选择器，避免其 immediate watcher 再逐行解析已选单位。
        if (revision === this.documentRevision) this.form = document
      }
    },
    addPlanItem() {
      const defaultDate = this.defaultExpectedDate || this.form.items[0]?.expected_date || ''
      this.form.items.push({ _rowKey: Date.now() + Math.random(), item_id: null, spec_model: '', unit_id: null, purchase_quantity: 1, expected_date: defaultDate, splits: [] })
      this.activeIndex = this.form.items.length - 1
      this.recommendations = []
    },
    removePlanItem(index) {
      const target = this.form.items[index]
      this.form.items.splice(index, 1)
      if (target) this.selectedPlanRows = this.selectedPlanRows.filter(r => r !== target)
      if (!this.form.items.length) this.addPlanItem()
      if (this.activeIndex >= this.form.items.length) this.activeIndex = Math.max(0, this.form.items.length - 1)
    },
    addRequestLine() {
      const defaultDate = this.form.required_date || this.form.items.find(r => r.expected_date)?.expected_date || ''
      const defaultWarehouse = this.defaultWarehouseId || this.form.items.find(r => r.warehouse_id)?.warehouse_id || null
      this.form.items.push({ item_id: null, spec_model: '', purchase_quantity: 1, expected_date: defaultDate, warehouse_id: defaultWarehouse, priority: 'normal' })
    },
    async addSplit() {
      if (!this.activeLine.item_id) return this.$message.warning('请先选择物料')
      const split = { supplier_id: null, purchase_unit_id: this.activeLine.purchase_unit_id, purchase_quantity: this.remainingPurchaseQuantity(this.activeLine), purchase_unit_price: 0, tax_rate: 13 }
      this.activeLine.splits.push(split)
      await this.initializeSplit(this.activeLine, split)
    },
    addLine() {
      if (this.type === 'order' && this.form.plan_id) return this.$message.warning('计划生成订单须保留计划明细')
      this.form.items.push({ item_id: null, spec_model: '', qty: 1, unit_price: 0, amount: 0, tax_rate: 13, expected_arrival_date: this.form.expected_arrival_date || '', purchase_unit_id: null, _conversionOptions: [] })
      this.activeIndex = this.form.items.length - 1
      this.recommendations = []
    },
    openItemPicker(line) {
      if (!validPurchaseScope(this.form.management_scope)) return this.$message.warning('请先明确单据管理类型')
      if (purchaseSourceLocked(this.form)) return this.$message.warning('来源单据物料已锁定，请保留原来源明细')
      this.pickerTarget = line
      this.$refs.itemPicker.open({
        currentId: line && line.item_id,
        multiple: false,
        selected: line && line.item_id ? [this.getItem(line.item_id)].filter(Boolean) : [],
        title: '选择采购物料',
        params: { status: 'enabled', is_purchase_item: 1, management_scope: this.form.management_scope }
      })
    },
    async applyPickedItem(item) {
      const line = this.pickerTarget
      if (!line || !item || !this.form.items.includes(line) || !this.canPickScope([item])) return
      const changed = Number(line.item_id || 0) !== Number(item.id)
      if (changed && ['request', 'plan'].includes(this.type) && this.form.items.some(row => row !== line && Number(row.item_id) === Number(item.id))) return this.$message.warning('所选物料已在其他明细行中，不能重复添加')
      this.rememberItem(item)
      this.pickerTarget = null
      if (!changed) return
      this.$set(line, 'item_id', item.id)
      this.$set(line, 'spec_model', item.spec_model || item.spec || item.model || '')
      this.$set(line, 'unit_id', item.unit_id || item.unit?.id || null)
      // 旧物料的换算响应不能覆盖更换后的数量和单位，重选原物料则保留人工输入与快照。
      this.$set(line, '_planningRevision', Number(line._planningRevision || 0) + 1)
      ;[
        'id', 'item', 'sales_allocations', 'material_policy_snapshot', 'management_scope_snapshot', 'is_stock_item_snapshot',
        'purchase_conversion_snapshot', 'conversion_factor_snapshot', 'purchase_unit_name_snapshot', 'base_unit_name_snapshot', 'base_unit_id', 'allow_actual_conversion_snapshot',
        'conversion_factor_preview', 'purchase_unit_name_preview', 'base_unit_name_preview', 'allow_actual_conversion_preview', 'allow_actual_conversion', 'standard_base_qty',
        '_effectiveConversionFactor', '_planningPreview', '_priceHint'
      ].forEach(key => this.$delete(line, key))
      if (this.type === 'plan') this.$set(line, 'splits', [])
      this.$set(line, 'purchase_unit_id', null)
      this.$set(line, '_conversionOptions', [])
      this.$set(line, '_planningError', '')
      this.$set(line, '_planningPending', ['request', 'plan'].includes(this.type))
      this.recommendations = []
      const documentRevision = this.documentRevision
      try {
        await this.loadLineConversions(line, true)
        if (line.item_id !== item.id || documentRevision !== this.documentRevision || !this.form.items.includes(line)) return
        await this.fillReferencePrice(line)
      } catch (error) {
        if (line.item_id === item.id && documentRevision === this.documentRevision) {
          this.$set(line, '_planningError', error.userMessage || '采购单位加载失败，请重新选择采购单位')
          this.$set(line, '_planningPending', false)
          this.$message.error(line._planningError)
        }
      }
    },
    async priceWarningsForSubmit() {
      try {
        const lines = this.form.items.filter(line => line.item_id && Number(line.unit_price) > 0).map((line, index) => {
          const factor = this.effectiveConversionFactor(line) || 1
          return { line_key: index, item_id: line.item_id, base_unit_price: purchasePriceRatio(line.unit_price, factor) }
        })
        if (!lines.length) return []
        const res = await checkPurchasePrices({ supplier_id: this.form.supplier_id || null, exclude_order_id: this.pageRoute.params.id ? Number(this.pageRoute.params.id) : null, lines })
        return priceWarnings(res.data.data)
      } catch (e) { return [] }
    },
    async latestSupplierPrice(supplierId, itemId) {
      if (!supplierId || !itemId || !this.$can(['purchase.order.view', 'purchase.plan.view', 'master.supplier.view'])) return null
      try {
        const res = await listPriceHistories({ supplier_id: supplierId, item_id: itemId, per_page: 1 })
        return (res.data.data || [])[0] || null
      } catch (e) { return null }
    },
    priceForUnit(history, unitId, factor) {
      if (!history) return 0
      if (unitId && Number(history.unit_id) === Number(unitId)) return purchasePriceText(history.price || 0)
      const base = Number(history.base_unit_price) > 0 ? history.base_unit_price : purchasePriceRatio(history.price || 0, history.conversion_factor_snapshot)
      return purchasePriceProduct(base, factor)
    },
    async fillReferencePrice(line) {
      if (this.type !== 'order' || !line || !line.item_id || Number(line.unit_price || 0) > 0) return
      const history = await this.latestSupplierPrice(this.form.supplier_id, line.item_id)
      if (!history || Number(line.unit_price || 0) > 0) return
      const price = this.priceForUnit(history, line.purchase_unit_id, this.effectiveConversionFactor(line))
      if (!(price > 0)) return
      this.$set(line, 'unit_price', price)
      this.handleOrderPriceChange(line)
      this.$set(line, '_priceHint', `已带出 ${String(history.effective_date || '').slice(0, 10)} 采购价`)
    },
    openBatchItemPicker() {
      if (!validPurchaseScope(this.form.management_scope)) return this.$message.warning('请先明确单据管理类型')
      if (purchaseSourceLocked(this.form)) return this.$message.warning('来源单据物料已锁定，请保留原来源明细')
      this.pickerTarget = null
      this.$refs.itemPicker.open({
        multiple: true,
        selected: this.currentSelectedItems(),
        title: '选择采购物料 (支持多选)',
        params: { status: 'enabled', is_purchase_item: 1, management_scope: this.form.management_scope }
      })
    },
    async applyPickedMultipleItems(items) {
      if (!items || !items.length || !this.canPickScope(items)) return

      // 从主按钮“选择物料 (多选)”触发
      const existingItemIds = new Set(this.form.items.filter(row => row.item_id).map(row => Number(row.item_id)))
      const newItems = items.filter(item => !existingItemIds.has(Number(item.id)))

      if (!newItems.length) {
        return this.$message.info('所选物料均已在当前明细中，未添加重复行')
      }

      const defaultDate = (this.type === 'request' ? this.form.required_date : this.defaultExpectedDate) || this.form.items.find(r => r.expected_date)?.expected_date || ''
      const defaultWarehouse = this.defaultWarehouseId || this.form.items.find(r => r.warehouse_id)?.warehouse_id || null
      const defaultOrderArrivalDate = this.form.expected_arrival_date || ''
      const addedOrderLines = []

      newItems.forEach(item => {
        this.rememberItem(item)
        const emptyRow = this.form.items.find(row => !row.item_id)
        if (emptyRow) {
          this.$set(emptyRow, 'item_id', item.id)
          this.$set(emptyRow, 'spec_model', item.spec_model || item.spec || item.model || '')
          if (this.type === 'order') {
            if (!emptyRow.expected_arrival_date && defaultOrderArrivalDate) this.$set(emptyRow, 'expected_arrival_date', defaultOrderArrivalDate)
            this.$set(emptyRow, 'purchase_unit_id', null)
            this.$set(emptyRow, '_conversionOptions', [])
            addedOrderLines.push(emptyRow)
          } else {
            this.$set(emptyRow, 'unit_id', item.unit_id || item.unit?.id || null)
            if (!emptyRow.expected_date && defaultDate) this.$set(emptyRow, 'expected_date', defaultDate)
            if (this.type === 'request' && !emptyRow.warehouse_id && defaultWarehouse) this.$set(emptyRow, 'warehouse_id', defaultWarehouse)
          }
        } else if (this.type === 'order') {
          const newLine = {
            item_id: item.id,
            spec_model: item.spec_model || item.spec || item.model || '',
            qty: 1,
            unit_price: 0,
            amount: 0,
            tax_rate: 13,
            expected_arrival_date: defaultOrderArrivalDate,
            purchase_unit_id: null,
            _conversionOptions: []
          }
          this.form.items.push(newLine)
          addedOrderLines.push(newLine)
        } else {
          this.form.items.push(this.type === 'plan' ? {
            _rowKey: Date.now() + Math.random(),
            item_id: item.id,
            spec_model: item.spec_model || item.spec || item.model || '',
            unit_id: item.unit_id || item.unit?.id || null,
            purchase_quantity: 1,
            expected_date: defaultDate,
            splits: []
          } : {
            item_id: item.id,
            spec_model: item.spec_model || item.spec || item.model || '',
            purchase_quantity: 1,
            expected_date: defaultDate,
            priority: 'normal',
            warehouse_id: defaultWarehouse,
            remark: ''
          })
        }
      })

      if (this.type === 'order') {
        const documentRevision = this.documentRevision
        await Promise.all(addedOrderLines.map(async line => {
          try {
            await this.loadLineConversions(line, true)
            if (documentRevision !== this.documentRevision || !this.form.items.includes(line)) return
            await this.fillReferencePrice(line)
          } catch (e) { /* keep manual unit selectable */ }
        }))
        this.activeIndex = Math.max(0, this.form.items.length - 1)
      } else {
        await this.initializeMissingPlanningLines()
      }
      this.$message.success(`已添加 ${newItems.length} 个新物料明细`)
    },
    conversionUnitName(line) { const c = this.selectedConversion(line); return line.purchase_unit_name_preview || (c && c.purchase_unit && c.purchase_unit.unit_name) || '-' },
    selectLine(row) {
      const index = this.form.items.indexOf(row)
      if (index >= 0) this.activeIndex = index
      if (this.type === 'order' && this.canViewRecommendations()) this.loadRecommendations()
    },
    linesForAmount() {
      const rows = this.type === 'plan' ? this.form.items.flatMap(line => line.splits || []) : this.form.items
      const amounts = rows.map(line => this.dealAmount(line, this.type === 'plan'))
      if (!['order', 'plan'].includes(this.type)) return rows.map((line, index) => ({ amount: amounts[index], tax: line.tax_rate || 0 }))
      const weights = amounts.map(purchaseCents)
      let remainingWeight = weights.reduce((sum, weight) => sum + weight, 0n)
      const discount = this.type === 'order' ? purchaseCents(this.form.discount_amount) : 0n
      let remainingDiscount = discount < remainingWeight ? discount : remainingWeight
      return rows.map((line, index) => {
        const weight = weights[index]
        // 与服务端一致按剩余金额分摊，最后一个非零金额行收尾。
        const share = remainingWeight > 0n ? (remainingDiscount * weight + remainingWeight / 2n) / remainingWeight : 0n
        remainingDiscount -= share
        remainingWeight -= weight
        return { amount: amountFromCents(weight - share), tax: line.tax_rate || 0 }
      })
    },
    async loadRecommendations() {
      const revision = ++this.recommendationRevision
      this.recommendations = []
      this.recommendLoading = false
      if (!this.canViewRecommendations()) return
      const line = this.activeLine
      if (!line || !line.item_id) return this.$message.warning('请先选择当前采购物料')
      const item = this.items.find(row => Number(row.id) === Number(line.item_id))
      const quantity = this.type === 'plan' ? Number(line.purchase_quantity || 0) : Number(line.qty || 0)
      const unitId = Number(line.purchase_unit_id || line.unit_id || item?.unit_id || 0)
      if (!quantity || !unitId) return this.$message.warning('请先填写数量并确认采购单位')
      this.recommendLoading = true
      try {
        const response = await getSupplierRecommendations(line.item_id, {
          quantity,
          unit_id: unitId,
          required_date: this.type === 'plan' ? line.expected_date : line.expected_arrival_date,
          currency: this.form.currency || 'CNY',
          tax_mode: this.form.tax_mode || 'tax_included'
        })
        if (revision !== this.recommendationRevision || this.activeLine !== line) return
        this.recommendations = response.data.data.candidates || []
        // 供应商推荐是采购决策参考，不是采购订单的前置强约束。
        // 空候选只显示空态，避免用户调整数量或单价时被重复的警告打断。
      } catch (e) {
        if (revision !== this.recommendationRevision || this.activeLine !== line) return
        this.recommendations = []
        this.$message.error(e.userMessage || '供应商推荐加载失败')
      } finally {
        if (revision === this.recommendationRevision) this.recommendLoading = false
      }
    },
    handlePlanSelectionChange(rows) {
      this.selectedPlanRows = rows
    },
    async removeSelectedPlanLines() {
      if (!this.selectedPlanRows.length) return
      try {
        await this.$confirm(`确定删除选中的 ${this.selectedPlanRows.length} 行物料吗？`, '提示', { type: 'warning' })
        this.form.items = this.form.items.filter(item => !this.selectedPlanRows.includes(item))
        this.selectedPlanRows = []
        if (!this.form.items.length) {
          this.addPlanItem()
        }
        this.$message.success('已批量删除所选物料行')
      } catch (e) {}
    },
    async clearAllPlanLines() {
      try {
        await this.$confirm('确定清空所有计划物料明细吗？', '提示', { type: 'warning' })
        this.form.items = []
        this.addPlanItem()
        this.selectedPlanRows = []
        this.$message.success('已清空计划物料明细')
      } catch (e) {}
    },
    togglePlanExpandAll() {
      this.isPlanAllExpanded = !this.isPlanAllExpanded
      this.$refs.linesTable?.setExpanded(this.isPlanAllExpanded)
    },
    openSupplierSplitDialog(row, index) {
      if (!row.item_id) return this.$message.warning('请先选择物料')
      // 物料选择后单位与换算异步载入；此时不能用缺省精度生成供应商采购量。
      if (row._planningPending || !row.purchase_unit_id || !row._planningPreview) {
        return this.$message.warning(row._planningError || '采购单位和数量尚未计算完成，请稍后再分配')
      }
      this.activeSplitRow = row
      this.activeSplitIndex = typeof index === 'number' ? index : this.form.items.indexOf(row)
      if (!row.splits) this.$set(row, 'splits', [])
      if (row.splits.length === 0) {
        const rem = this.remainingPurchaseQuantity(row)
        const split = {
          supplier_id: null,
          purchase_unit_id: row.purchase_unit_id,
          purchase_quantity: rem > 0 ? rem : (row.purchase_quantity || 1),
          purchase_unit_price: 0,
          tax_rate: 13,
          expected_date: row.expected_date || ''
        }
        row.splits.push(split)
        this.initializeSplit(row, split)
      }
      this.activeIndex = this.form.items.indexOf(row)
      this.showRecommendInDialog = false
      this.supplierDialogVisible = true
      if (this.canViewRecommendations()) this.loadRecommendations()
    },
    addSplitToActiveRow() {
      if (!this.activeSplitRow) return
      this.addSplitToLine(this.activeSplitRow)
    },
    toggleRecommendInDialog() {
      this.showRecommendInDialog = !this.showRecommendInDialog
      if (this.showRecommendInDialog) {
        this.loadRecommendations()
      }
    },
    chooseRecommendationInDialog(candidate) {
      if (!candidate.auto_selectable || !this.activeSplitRow) return
      this.chooseRecommendationForLine(candidate, this.activeSplitRow)
    },
    navigateSplitMaterial(delta) {
      const items = this.validPlanItems
      const cur = items.indexOf(this.activeSplitRow)
      const next = cur + delta
      if (next >= 0 && next < items.length) {
        this.openSupplierSplitDialog(items[next], this.form.items.indexOf(items[next]))
      }
    },
    closeSupplierSplitDialog() {
      this.supplierDialogVisible = false
    },
    async handleDialogSplitSupplierChange(row, split) {
      if (split && !split.purchase_unit_id) {
        this.$set(split, 'purchase_unit_id', row.purchase_unit_id)
      }
      await this.refreshPlanning(row, split)
      // 选定供应商后带出该供应商最近一次采购价（仅单价为空时）。
      if (!split || !split.supplier_id || purchasePriceText(split.purchase_unit_price || 0) > 0) return
      const history = await this.latestSupplierPrice(split.supplier_id, row.item_id)
      const factor = Number(split._planningPreview?.conversion_factor_snapshot || row._planningPreview?.conversion_factor_snapshot || 0)
      const price = this.priceForUnit(history, split.purchase_unit_id, factor)
      if (!(price > 0) || purchasePriceText(split.purchase_unit_price || 0) > 0) return
      this.$set(split, 'purchase_unit_price', price)
      this.handleDialogSplitPriceChange(split)
      this.$message.info(`已带出 ${this.supplierName(split.supplier_id)} ${String(history.effective_date || '').slice(0, 10)} 的采购价 ¥${this.purchasePrice(price)}，可修改`)
    },
    handleDialogSplitUnitChange(row, split) {
      this.refreshPlanning(row, split)
    },
    allocationState: planAllocation,
    async addSplitToLine(line) {
      if (!line.item_id) return this.$message.warning('请先选择物料')
      line.splits = line.splits || []
      const rem = this.remainingPurchaseQuantity(line)
      let quantity = rem
      if (!(rem > 0)) {
        // 已全部分配时，从分配量最大的供应商挪出一个最小单位给新供应商，保持配平，
        // 避免新行默认 1 造成“超出计划”，用户再按实际情况调整两家的数量。
        const step = this.purchaseStep(line) || 1
        const donor = line.splits.filter(s => Number(s.purchase_unit_id) === Number(line.purchase_unit_id)).sort((a, b) => Number(b.purchase_quantity) - Number(a.purchase_quantity))[0]
        if (donor && Number(donor.purchase_quantity) > step) {
          donor.purchase_quantity = Number(donor.purchase_quantity) - step
          this.handleDialogSplitQuantityChange(line, donor)
          this.$message.info('已从原供应商调出 ' + step + ' 给新供应商，请按实际分配调整数量')
        }
        quantity = step
      }
      const split = {
        supplier_id: null,
        purchase_unit_id: line.purchase_unit_id,
        purchase_quantity: quantity,
        purchase_unit_price: 0,
        tax_rate: 13,
        expected_date: line.expected_date || ''
      }
      line.splits.push(split)
      await this.initializeSplit(line, split)
      this.$refs.linesTable?.toggleRowExpansion(line, true)
    },
    async toggleRecommendForLine(line) {
      this.$set(line, '_showRecommend', !line._showRecommend)
      if (line._showRecommend) {
        this.activeIndex = this.form.items.indexOf(line)
        await this.loadRecommendations()
      }
    },
    recommendedUnitPrice(candidate, line, split) {
      if (!line) return null
      const unitId = (split || line).purchase_unit_id
      const sameQuote = candidate.price_source !== 'purchase_history_base_unit' && Number(unitId) === Number(candidate.quote_unit_id)
        && candidate.currency === (this.form.currency || 'CNY') && candidate.tax_mode === (this.form.tax_mode || 'tax_included')
      if (sameQuote && candidate.quote_price != null) return purchasePriceText(candidate.quote_price)
      if (candidate.comparable_price == null) return null
      const factor = this.type === 'order' ? this.effectiveConversionFactor(line) : this.getLineConversionFactor(line, split)
      return factor > 0 ? purchasePriceProduct(candidate.comparable_price, factor) : null
    },
    chooseRecommendationForLine(candidate, line) {
      if (!candidate.auto_selectable) return
      line.splits = line.splits || []
      const snapshot = {
        recommended_supplier_id_snapshot: candidate.recommended ? candidate.supplier_id : (this.recommendations.find(row => row.recommended)?.supplier_id || null),
        recommended_price_snapshot: candidate.comparable_price,
        recommendation_basis_snapshot: candidate.recommendation_basis,
        recommendation_time: erpDateTime(new Date().toISOString(), 19)
      }
      const existing = line.splits.find(row => Number(row.supplier_id) === Number(candidate.supplier_id)) || line.splits.find(row => !row.supplier_id)
      // 推荐单价按物料行的采购单位比较，不能直接覆盖不同单位拆分行的单价。
      if (existing && Number(existing.purchase_unit_id) !== Number(line.purchase_unit_id)) {
        return this.$message.warning('该分配行的采购单位与推荐报价单位不同，请先统一采购单位后再选用')
      }
      const split = existing || {
        supplier_id: candidate.supplier_id,
        purchase_quantity: this.remainingPurchaseQuantity(line),
        purchase_unit_id: line.purchase_unit_id,
        tax_rate: candidate.tax_rate || 0,
        expected_date: line.expected_date || ''
      }
      this.$set(split, 'supplier_id', candidate.supplier_id)
      Object.assign(split, snapshot)
      if (candidate.comparable_price != null) split.unit_price = candidate.comparable_price
      if (!existing) line.splits.push(split)
      const price = this.recommendedUnitPrice(candidate, line, split)
      if (price != null) {
        this.$set(split, 'purchase_unit_price', price)
        this.handleDialogSplitPriceChange(split)
      }
      this.refreshPlanning(line, split)
      this.$refs.linesTable?.toggleRowExpansion(line, true)
      this.$message.success(`已选用 ${candidate.supplier_name}，推荐依据和价格已留存快照`)
    },
    async batchSetPlanDeliveryDate() {
      if (!this.selectedPlanRows.length) return this.$message.warning('请先勾选需要设置交期的物料行')
      try {
        const { value } = await this.$prompt('请输入统一期望交期 (YYYY-MM-DD)', '批量设置期望交期', {
          inputType: 'date',
          inputValue: new Date().toISOString().slice(0, 10),
          confirmButtonText: '应用到所选行'
        })
        if (value) {
          this.selectedPlanRows.forEach(row => {
            this.$set(row, 'expected_date', value)
            ;(row.splits || []).forEach(split => {
              if (!split.expected_date) this.$set(split, 'expected_date', value)
            })
          })
          this.$message.success(`已为 ${this.selectedPlanRows.length} 行设置期望交期：${value}`)
        }
      } catch (e) {}
    },
    chooseRecommendation(candidate) {
      if (!candidate.auto_selectable) return
      const snapshot = {
        recommended_supplier_id_snapshot: candidate.recommended ? candidate.supplier_id : (this.recommendations.find(row => row.recommended)?.supplier_id || null),
        recommended_price_snapshot: candidate.comparable_price,
        recommendation_basis_snapshot: candidate.recommendation_basis,
        recommendation_time: erpDateTime(new Date().toISOString(), 19)
      }
      if (this.type === 'plan') {
        const existing = (this.activeLine.splits || []).find(row => Number(row.supplier_id) === Number(candidate.supplier_id))
        const split = existing || { supplier_id: candidate.supplier_id, purchase_quantity: this.remainingPurchaseQuantity(this.activeLine), purchase_unit_id: this.activeLine.purchase_unit_id, tax_rate: candidate.tax_rate || 0 }
        Object.assign(split, snapshot)
        if (candidate.comparable_price != null) split.unit_price = candidate.comparable_price
        if (!existing) this.activeLine.splits.push(split)
        const price = this.recommendedUnitPrice(candidate, this.activeLine, split)
        if (price != null) {
          this.$set(split, 'purchase_unit_price', price)
          this.handleDialogSplitPriceChange(split)
        }
        this.initializeSplit(this.activeLine, split)
      } else if (this.type === 'order') {
        this.form.supplier_id = candidate.supplier_id
        Object.assign(this.activeLine, snapshot)
        const price = this.recommendedUnitPrice(candidate, this.activeLine)
        if (price != null) {
          this.activeLine.unit_price = price
          this.handleOrderPriceChange(this.activeLine)
        }
      }
      this.$message.success(`已选用 ${candidate.supplier_name}，推荐依据和价格已留存快照`)
    },
    capabilityText(v) { return ({ confirmed_item: '具体物料', quotation: '有效报价', purchase_history: '采购历史', item_default: '物料默认', category_candidate: '品类候选' })[v] || v || '-' },
    basisText(v) {
      return ({
        VALID_QUOTE_BEST_PRICE: '有效报价优价', RECENT_PURCHASE_BEST_PRICE: '近期采购优价',
        DEFAULT_SUPPLIER: '默认供应商', LAST_SUCCESSFUL_SUPPLIER: '最近成功供应商',
        CATEGORY_CANDIDATE: '品类候选', CONFIRMED_CAPABILITY: '已确认能力'
      })[v] || v || '-'
    },
    async ensureRecommendationOverrides() {
      const revision = this.documentRevision
      const rows = this.type === 'plan' ? this.form.items.flatMap(item => (item.splits || []).map(row => ({ item, row })))
        : (this.type === 'order' ? this.form.items.map(row => ({ item: row, row })) : [])
      const deviations = rows.filter(({ row }) => {
        const actual = this.type === 'plan' ? row.supplier_id : this.form.supplier_id
        return row.recommended_supplier_id_snapshot && Number(row.recommended_supplier_id_snapshot) !== Number(actual)
      })
      if (!deviations.length) return true
      const supplierIds = [...new Set(deviations.flatMap(({ row }) => [row.recommended_supplier_id_snapshot, this.type === 'plan' ? row.supplier_id : this.form.supplier_id]).filter(Boolean).map(Number))]
        .filter(id => !this.suppliers.some(supplier => Number(supplier.id) === Number(id)))
      if (supplierIds.length) {
        const { data } = await listEntity('suppliers', { ids: supplierIds, per_page: supplierIds.length })
        if (revision !== this.documentRevision) return false
        this.suppliers.push(...(data.data || []))
      }
      const name = id => this.suppliers.find(supplier => Number(supplier.id) === Number(id))?.supplier_name || `供应商 #${id}`
      const rowsToConfirm = deviations.map(({ item, row }) => ({
        target: row, itemName: this.itemName(item.item_id), recommendedName: name(row.recommended_supplier_id_snapshot),
        actualName: name(this.type === 'plan' ? row.supplier_id : this.form.supplier_id), remark: row.supplier_override_remark || ''
      }))
      return this.isPageRouteActive && this.$refs.recommendationOverrides.open(rowsToConfirm)
    },
    payload() {
      let payload
      if (this.type === 'request') payload = { ...this.form, required_date: this.form.required_date, items: this.form.items.map(i => {
        const line = { ...i, expected_date: i.expected_date || this.form.required_date, purchase_quantity: purchaseDecimal(i.purchase_quantity), expected_conversion_fingerprint: i._planningPreview?.conversion_fingerprint }
        delete line.sales_allocations
        return line
      }) }
      else if (this.type === 'plan') payload = { ...this.form, items: this.form.items.map(i => ({ ...i, purchase_quantity: purchaseDecimal(i.purchase_quantity), expected_conversion_fingerprint: i._planningPreview?.conversion_fingerprint, splits: (i.splits || []).map(split => ({ ...split, purchase_quantity: purchaseDecimal(split.purchase_quantity), purchase_unit_price: purchaseDecimal(split.purchase_unit_price), expected_conversion_fingerprint: split._planningPreview?.conversion_fingerprint })) })) }
      else if (this.type === 'order') payload = { ...this.form, items: this.form.items.map(i => ({ ...i, order_qty: purchaseDecimal(i.qty), unit_price: purchaseDecimal(i.unit_price), expected_conversion_factor: this.effectiveConversionFactor(i) })) }
      delete payload.sales_custom_context
      if (!this.pageRoute.params.id && this.reservation) {
        payload.reservation_token = this.reservation.reservation_token
        payload.creation_session_id = this.reservation.creation_session_id
      }
      if (this.type === 'order') {
        payload.attachment_draft_token = this.attachmentDraftToken
        if (this.form.id) payload.expected_version = this.form.expected_version
      }
      return payload
    },
    showOrderConflict(error, prefix = '') {
      if (this.type !== 'order' || error.response?.status !== 409) return false
      // 保留原版本和输入，不能用冲突响应中的最新版本无条件重试整单覆盖。
      this.orderConflict = prefix + (error.userMessage || '采购订单已变更，请核对最新单据。') + '本页填写的内容已保留。'
      this.$message.warning(this.orderConflict)
      return true
    },
    newDraftToken() { return window.crypto && window.crypto.randomUUID ? window.crypto.randomUUID() : `purchase-${Date.now()}-${Math.random().toString(16).slice(2)}` },
    async save(submit) {
      if (this.scopeChanging || this.saving || this.loadingExisting) return
      if (!this.canSaveDraft || (submit && !this.canSubmitDocument)) return
      if (this.type === 'request' && !this.form.required_date) {
        this.$refs.headerForm && this.$refs.headerForm.validateField('required_date')
        return this.$message.error('请选择采购交期')
      }
      if (this.attachmentUploading) return this.$message.warning('附件正在上传，请稍后保存')
      const revision = this.documentRevision
      const document = this.form
      if (this.scopeIssue) return this.$message.error(this.scopeIssue)
      if (this.form.items.some(line => line.warehouse_id && !this.scopedWarehouses.some(row => Number(row.id) === Number(line.warehouse_id)))) return this.$message.error('目标仓库与单据管理类型不一致或不可用，请重新选择')
      if (!this.form.items.length) return this.$message.error('请至少添加一行采购物料')
      if (this.type === 'order' && purchaseCents(this.form.discount_amount) > purchaseCents(this.subtotalAmount)) return this.$message.error('整单优惠不能超过成交总额')
      if (this.type === 'plan' && this.form.items.some(line => (line.splits || []).some(split => !split.supplier_id))) return this.$message.error('请为每条供应商分配选择供应商，或删除空白分配行')
      if (!['plan', 'request'].includes(this.type) && !this.form.supplier_id) { this.$refs.headerForm && this.$refs.headerForm.validateField('supplier_id'); return this.$message.error('供应商不能为空') }
      // 交期跟踪：提交订单前必须填写预计到货（订单头未填时，明细都填了也可以）。
      if (submit && this.type === 'order' && !this.form.expected_arrival_date && !this.form.items.every(line => line.expected_arrival_date)) {
        this.$refs.headerForm && this.$refs.headerForm.validateField('expected_arrival_date')
        return this.$message.error('提交订单前请填写预计到货日期')
      }
      if (this.type === 'plan' && this.form.items.some(i => this.allocated(i) > Number(i._planningPreview?.planned_base_qty || 0) + 0.00000001 || (submit && this.remaining(i) > 0.00000001))) return this.$message.error('供应商采购数量不正确，请核对计划采购数量与已分配数量')
      if (this.form.items.some(line => !line.item_id)) return this.$message.error('每一行都必须选择采购物料')
      if (this.type === 'order' && this.form.items.some(line => !line.purchase_unit_id)) return this.$message.error('每一行都必须选择有效采购单位')
      if (['request', 'plan'].includes(this.type)) {
        const rows = this.form.items.flatMap(line => [line, ...(line.splits || [])])
        if (rows.some(row => row._planningPending)) return this.$message.warning('采购换算正在计算，请稍候保存')
        if (rows.some(row => row._planningError || !row._planningPreview)) return this.$message.error('请先完成采购单位及数量换算')
      }
      if (this.type === 'request' && this.form.source_type === 'sales' && !this.form.source_id && !this.legacySalesSource) {
        this.$refs.headerForm && this.$refs.headerForm.validateField('source_id')
        return this.$message.error('请选择需求所属的销售订单')
      }
      if (this.type === 'request' && this.form.source_type === 'production' && !this.form.source_id) return this.$message.error('请选择需求来源的生产工单')
      if (submit) {
        // 提交后单据锁定，确认框写清对象和金额，避免误提交。
        const label = { request: '确认采购需求', plan: '提交采购计划', order: '提交采购订单' }[this.type]
        const supplier = this.type === 'order' ? ((this.suppliers.find(row => Number(row.id) === Number(this.form.supplier_id)) || {}).supplier_name || '') : ''
        const amount = this.type === 'order' ? `，含税金额 ¥${this.money(this.totalAmount)}` : ''
        // 采购价格预警：单价比历史采购价高出预警比例时，在确认框里逐项列出。
        const warnings = this.type === 'order' ? await this.priceWarningsForSubmit() : []
        if (revision !== this.documentRevision || !this.isPageRouteActive) return
        const escape = value => String(value).replace(/[&<>"']/g, char => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[char]))
        const approvalTip = this.type === 'order' ? '匹配已发布审核流程时进入审核，否则直接确认待到货。' : this.type === 'plan' ? '匹配已发布审核流程时进入审核，否则直接通过，可生成采购订单。' : ''
        const summary = `${supplier ? '供应商：' + supplier + '；' : ''}明细 ${this.form.items.length} 行${amount}。${approvalTip}提交后不能直接修改，是否继续？`
        const warningHtml = warnings.length ? `<div style="margin-top:8px;padding:8px 10px;border-radius:4px;background:#fff1f2;color:#c0392b;font-size:12px;line-height:1.6"><b>价格预警：</b><br>${warnings.map(line => escape(priceCheckText(line))).join('<br>')}</div>` : ''
        try {
          await this.$confirm(`<p>${escape(summary)}</p>${warningHtml}`, warnings.length ? `${label}（有价格预警）` : label, { type: 'warning', dangerouslyUseHTMLString: true, confirmButtonText: warnings.length ? '确认价格无误并提交' : label, cancelButtonText: '再检查一下' })
        } catch (e) { return }
      }
      if (revision !== this.documentRevision || !this.isPageRouteActive || document !== this.form || this.saving || this.attachmentUploading) return
      this.saving = true
      try {
        try {
          if (!await this.ensureRecommendationOverrides()) return
        } catch (e) {
          this.$message.error(e.userMessage || '供应商调整信息加载失败')
          return
        }
        if (revision !== this.documentRevision || !this.isPageRouteActive || document !== this.form || this.scopeIssue) return
        // 确认价格或供应商调整期间权限可能变化，保存前复核两个请求，避免只完成第一步。
        const writable = document.id ? this.canEditDocument() : this.$can(`purchase.${this.type}.create`)
        if (!writable || (submit && !this.hasSubmitPermission())) return this.$message.warning('当前操作权限已变化，请刷新页面')
        const api = this.type === 'request' ? savePurchaseRequest : this.type === 'plan' ? savePurchasePlan : savePurchaseOrder
        // 若用户先切回列表再收到保存响应，列表已激活，不会再触发 activated。
        // 只通知当前可见的看板重新查询，表单仍在前台时沿用原来的路由返回刷新。
        const notifyBoard = () => {
          if (this.$route.path !== this.pageRoute.path) window.dispatchEvent(new CustomEvent('erp:purchase-saved', { detail: this.type }))
        }
        const orderLines = this.type === 'order' ? document.items.slice() : []
        let res
        try {
          res = await api(this.payload())
        } catch (e) {
          if (revision === this.documentRevision && !this.showOrderConflict(e)) this.$message.error(e.userMessage || '保存失败')
          return
        }
        if (revision !== this.documentRevision || document !== this.form) return notifyBoard()
        const saved = res.data.data
        const savedId = saved.id
        const numberField = { request: 'request_no', plan: 'plan_no', order: 'purchase_order_no' }[this.type]
        const savedNumber = saved[numberField] || document[numberField] || `ID ${savedId}`
        const created = !document.id
        this.$set(document, 'id', savedId)
        if (saved[numberField]) this.$set(document, numberField, saved[numberField])
        if (this.type === 'request') {
          this.$set(document, 'request_status', saved.request_status)
          this.$set(document, 'can_edit', saved.can_edit)
        }
        if (this.type === 'order') {
          // 保存成功、提交失败时仍在本页，按请求顺序回填新行身份，重试不能删除刚落库的行。
          orderLines.forEach((line, index) => {
            const id = saved.saved_item_ids?.[index]
            if (!line.id && id && document.items.includes(line)) this.$set(line, 'id', id)
          })
          this.$set(document, 'expected_version', saved.expected_version)
          this.$set(document, 'purchase_status', saved.purchase_status)
          if (created && document.attachments) {
            this.$set(document, 'attachments', document.attachments.map(row => ({ ...row, document_id: savedId })))
          }
          this.attachmentDraftToken = ''
          this.orderConflict = ''
        }
        if (created) {
          clearCreatePageReservation(this.reservation)
          this.reservation = null
        }
        try {
          if (submit && this.type === 'request') await submitRequest(savedId)
          if (submit && this.type === 'plan') res = await submitPlan(savedId)
          if (submit && this.type === 'order') res = await submitOrder(savedId, document.expected_version)
        } catch (e) {
          if (revision !== this.documentRevision) return
          // 超时或网关中断时提交可能已经完成，不把未收到响应误报为明确失败。
          const prefix = !e.response || e.response.status >= 500
            ? `${savedNumber} 已存草稿，提交结果未确认，请先核对最新状态。`
            : `${savedNumber} 已存草稿，尚未提交。`
          const message = prefix + (e.userMessage || '提交失败，请核对单据最新状态')
          // 保存后已是现有单据。保留版本冲突现场，其他失败只进入当前账号能读取的页面。
          if (created && !this.canEditDocument()) {
            this.$message.error(message)
            if (this.$can(`purchase.${this.type}.view`)) await this.openSavedDocument(savedId, 'detail')
            else this.documentIssue = message
            return
          }
          if (this.showOrderConflict(e, prefix)) return
          this.$message.error(message)
          if (created) await this.openSavedDocument(savedId, 'edit')
          return
        } finally {
          // 即使确认失败，草稿也已保存，仍然影响待采量。
          notifyBoard()
        }
        if (revision !== this.documentRevision) return
        this.$message.success(submit && this.type === 'request' ? '需求已确认，已锁定需求，可转采购计划' : submit && ['plan', 'order'].includes(this.type) ? res.data.message || '单据已提交' : '保存成功')
        if (!this.isPageRouteActive) return this.$emit('form-finished', this.$vnode.key)
        this.$router.push(this.type === 'request' ? '/purchase/requests' : this.type === 'plan' ? '/purchase/plans' : '/purchase/orders')
      } finally { this.saving = false }
    },
    openSavedDocument(id, action) {
      if (!this.isPageRouteActive) return this.$emit('form-finished', this.$vnode.key)
      return this.$router.replace(`/purchase/${this.type}s/${id}/${action}`)
    }
  }
}
</script>

<style scoped src="@/components/purchase/purchase-document-base.css"></style>
<style scoped src="./purchase-form-shared.css"></style>
<style scoped src="@/components/purchase/purchase-document-detail.css"></style>
<style scoped>
.detail-workspace > .purchase-sales-context {
  margin-top: 0;
}
.purchase-form-page ::v-deep .el-loading-spinner .path,
.purchase-item-picker ::v-deep .el-loading-spinner .path {
  stroke: #008b4b;
}
.form-layout,
.summary-metrics,
.metric-item,
.line-actions {
  min-width: 0;
  overflow-wrap: anywhere;
}
.compact-header-form .remark-span-4 {
  grid-column: 1 / -1;
}
.purchase-form-page ::v-deep .plan-items-table td:last-child .cell {
  display: flex;
  justify-content: center;
  padding: 0 2px;
  gap: 12px;
}
.purchase-form-page ::v-deep .plan-items-table td:last-child .el-button {
  margin-left: 0;
  border: 0;
  font-size: 12px;
}
.purchase-form-page ::v-deep .el-input-number:hover .el-input__inner:not([disabled]),
::v-deep .supplier-split-dialog .el-input-number:hover .el-input__inner:not([disabled]) {
  border-color: #008b4b !important;
}
::v-deep .supplier-split-dialog .el-input-number__increase:hover:not(.is-disabled),
::v-deep .supplier-split-dialog .el-input-number__decrease:hover:not(.is-disabled) {
  color: #008b4b;
}
.doc-no-pill,
.bottom-actions-right,
::v-deep .supplier-split-dialog .mat-title-area {
  min-width: 0;
  max-width: 100%;
  overflow-wrap: anywhere;
  box-sizing: border-box;
}
.bottom-actions-right {
  flex-wrap: wrap;
}
/* 供应商分配弹窗挂到 body，使用弹窗根节点的作用域限制样式。 */
::v-deep .supplier-split-dialog {
  box-sizing: border-box;
  max-width: calc(100% - 32px);
  max-height: 90vh;
  display: flex;
  flex-direction: column;
  border-radius: 10px;
  overflow: hidden;
  box-shadow: 0 20px 25px -5px rgba(0, 0, 0, 0.1), 0 10px 10px -5px rgba(0, 0, 0, 0.04);
}
::v-deep .supplier-split-dialog .el-dialog__header {
  padding: 18px 24px;
  background: #f8fafc;
  border-bottom: 1px solid #e2e8f0;
}
::v-deep .supplier-split-dialog .el-dialog__title {
  font-size: 17px;
  font-weight: 700;
  color: #0f172a;
}
::v-deep .supplier-split-dialog .el-dialog__body {
  min-height: 0;
  overflow-y: auto;
  padding: 20px 24px;
  background: #fff;
}
::v-deep .supplier-split-dialog .split-mat-card {
  background: #f8fafc;
  border: 1px solid #e2e8f0;
  border-radius: 8px;
  padding: 16px 20px;
  margin-bottom: 18px;
}
::v-deep .supplier-split-dialog .mat-card-header {
  display: flex;
  justify-content: space-between;
  align-items: center;
  flex-wrap: wrap;
  gap: 12px;
  margin-bottom: 14px;
}
::v-deep .supplier-split-dialog .mat-title-area {
  display: flex;
  align-items: center;
  gap: 10px;
  flex-wrap: wrap;
}
::v-deep .supplier-split-dialog .mat-order-badge {
  background: #008b4b;
  color: #fff;
  font-size: 12px;
  font-weight: 700;
  padding: 2px 8px;
  border-radius: 4px;
}
::v-deep .supplier-split-dialog .mat-title-area .code-badge {
  background: #f0fdf4;
  color: #166534;
  border: 1px solid #bbf7d0;
  font-family: monospace;
  font-size: 13px;
  padding: 2px 6px;
  border-radius: 4px;
}
::v-deep .supplier-split-dialog .mat-name-txt {
  font-size: 16px;
  color: #1e293b;
}
::v-deep .supplier-split-dialog .mat-spec-pill {
  background: #e2e8f0;
  color: #334155;
  font-size: 12px;
  font-weight: 600;
  padding: 3px 10px;
  border-radius: 4px;
}
::v-deep .supplier-split-dialog .mat-qty-pills {
  display: flex;
  flex-wrap: wrap;
  gap: 14px;
  font-size: 13px;
  color: #64748b;
}
::v-deep .supplier-split-dialog .mat-qty-pills strong {
  white-space: nowrap;
  color: #0f172a;
  font-size: 14px;
}
::v-deep .supplier-split-dialog .mat-balance-banner {
  background: #fff;
  border: 1px solid #cbd5e1;
  border-radius: 6px;
  padding: 12px 16px;
}
::v-deep .supplier-split-dialog .balance-labels {
  display: flex;
  align-items: center;
  gap: 12px;
  font-size: 13px;
  color: #64748b;
  margin-bottom: 10px;
  flex-wrap: wrap;
}
::v-deep .supplier-split-dialog .balance-labels strong {
  font-size: 14px;
}
::v-deep .supplier-split-dialog .text-green {
  color: #008b4b !important;
}
::v-deep .supplier-split-dialog .text-danger {
  color: #ef4444 !important;
}
::v-deep .supplier-split-dialog .progress-bar-track {
  width: 100%;
  height: 8px;
  background: #f1f5f9;
  border-radius: 4px;
  overflow: hidden;
}
::v-deep .supplier-split-dialog .progress-bar-fill {
  height: 100%;
  transition: width 0.3s ease, background-color 0.3s ease;
}
::v-deep .supplier-split-dialog .split-table-toolbar {
  display: flex;
  flex-wrap: wrap;
  gap: 12px;
  justify-content: space-between;
  align-items: center;
  margin-bottom: 12px;
}
::v-deep .supplier-split-dialog .toolbar-title {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
}
::v-deep .supplier-split-dialog .toolbar-title strong {
  font-size: 14px;
  color: #1e293b;
}
::v-deep .supplier-split-dialog .hint-text {
  font-size: 12px;
  color: #94a3b8;
}
::v-deep .supplier-split-dialog .dialog-recommend-box {
  background: #f0fdf4;
  border: 1px solid #bbf7d0;
  border-radius: 6px;
  padding: 12px;
  margin-bottom: 14px;
}
::v-deep .supplier-split-dialog .recommend-head {
  display: flex;
  justify-content: space-between;
  align-items: center;
  margin-bottom: 8px;
  font-size: 13px;
  color: #166534;
  font-weight: 600;
}
::v-deep .supplier-split-dialog .dialog-splits-table th {
  background: #f8fafc !important;
  color: #475569;
  font-weight: 600;
}
::v-deep .supplier-split-dialog .el-input-number.is-controls-right .el-input__inner {
  padding-left: 6px;
  padding-right: 34px;
}
::v-deep .supplier-split-dialog .el-input-number.is-controls-right .el-input-number__increase,
::v-deep .supplier-split-dialog .el-input-number.is-controls-right .el-input-number__decrease {
  width: 28px;
}
::v-deep .supplier-split-dialog .dialog-split-footer {
  display: flex;
  flex-wrap: wrap;
  gap: 12px;
  justify-content: space-between;
  align-items: center;
  padding: 12px 10px 6px;
}
::v-deep .supplier-split-dialog .footer-nav {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 12px;
}
::v-deep .supplier-split-dialog .nav-indicator {
  font-size: 13px;
  color: #64748b;
  font-weight: 600;
}
</style>
