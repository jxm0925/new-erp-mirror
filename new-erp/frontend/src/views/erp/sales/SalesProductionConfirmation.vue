<template>
  <div class="prod-confirm-page" v-loading="loading || submitting">
    <!-- 顶部统一标头 (.page-head) -->
    <header class="page-head" v-if="order">
      <div class="head-left">
        <el-button size="small" icon="el-icon-back" class="btn-back" @click="returnToOrder">
          {{ returnToProduction ? '返回待确认列表' : '返回销售订单' }}
        </el-button>
        <span class="head-icon"><i class="el-icon-s-operation" /></span>
        <div class="head-title-wrap">
          <div class="title-row">
            <h1 class="page-title">订单生产确认</h1>
            <span class="mono-code order-no-tag">{{ order.sales_order_no }}</span>
            <span class="customer-tag">{{ order.customer_name || '未填写客户' }}</span>
            <el-tag size="small" :type="confirmed ? 'success' : 'warning'" effect="plain">
              {{ confirmationLabel }}
            </el-tag>
            <el-tag v-if="order.is_urgent" size="small" type="danger" effect="dark" class="urgent-tag">
              加急订单
            </el-tag>
          </div>
          <div class="sub-row">
            <span>订单总额：<b class="text-success">{{ money(order.total_amount) }}</b></span>
            <span>订单日期：<b>{{ date(order.order_time || order.channel_ordered_at || order.order_date || order.created_at) }}</b></span>
            <span>交付要求：<b>{{ date(order.required_delivery_date) }}</b></span>
            <span>销售人员：<b>{{ (order.sales_user && order.sales_user.display_name) || (order.sales_user_legacy_id ? `账号 ${order.sales_user_legacy_id}` : '-') }}</b></span>
            <span v-if="order.creator">创建者：<b>{{ order.creator.display_name || (order.created_by_legacy_id ? `账号 ${order.created_by_legacy_id}` : '-') }}</b></span>
            <span>付款条件：<b>{{ funding ? (funding.policy_name || '标准收款') : '-' }}</b></span>
            <span v-if="funding">
              发货款项：<b :class="funding.shipment_funds_satisfied ? 'text-success font-medium' : 'text-warning font-medium'">{{ shipmentFundingText }}</b>
            </span>
          </div>
        </div>
      </div>
      <div v-if="editable || pending" class="head-actions">
        <span v-if="submitIssue && !loading && !submitting" class="submit-issue" role="status">
          <i class="el-icon-warning" /> {{ submitIssue }}
        </span>
        <el-button v-if="editable" size="small" icon="el-icon-refresh" class="btn-refresh" :disabled="submitting" :loading="loading" @click="recalculate">
          重新计算
        </el-button>
        <el-button
          size="small"
          type="success"
          icon="el-icon-check"
          class="btn-theme-create"
          :disabled="!canSubmit"
          :loading="submitting"
          @click="submit"
        >
          {{ submitting ? '正在提交' : pending ? '重试原确认' : '提交生产确认' }}
        </el-button>
      </div>
    </header>

    <div class="page-body">
      <!-- 提示警告横条 -->
      <el-alert
        v-if="pending && !submitting && !loading"
        class="custom-alert"
        type="warning"
        :closable="false"
        show-icon
        title="上次确认结果待核实。请点击“重试原确认”。核实前，分配数量及本单BOM均为只读。"
      />

      <!-- 双栏布局 -->
      <div v-if="order" class="layout-grid">
        <!-- 左侧：明细与备货策略 -->
        <div class="main-column">
          <div class="content-card">
            <div class="card-title-bar">
              <h2 class="section-title">
                销售明细备货策略配置
                <small class="text-muted">{{ editable ? '系统已根据实时可用库存智能推荐备货分配；手工调整数量须填写调整原因' : (confirmed ? '已确认备货方案（只读模式）' : '备货方案（只读模式）') }}</small>
              </h2>
            </div>

            <!-- 明细行列表 -->
            <div
              v-for="row in lines"
              :key="row.sales_order_line_id"
              :class="['line-box', { 'is-svc': isService(row) || isNoDelivery(row), 'is-blocked': lineBlocked(row) }]"
            >
              <!-- 行名称与标签 -->
              <div class="line-prod-col">
                <b class="prod-title">{{ row.product_name || row.item_name || '-' }}</b>
                <div class="text-muted prod-meta">
                  × {{ number(row.order_qty) }} {{ row.sales_unit || '' }}
                  <template v-if="row.sku_name"> · {{ row.sku_name }}</template>
                </div>
                <div class="line-pricing">
                  <span>单价 <b>{{ money(row.unit_price) }}</b></span>
                  <span>行金额 <b>{{ money(row.amount_incl_tax ?? row.amount) }}</b></span>
                </div>
                <div class="prod-tags">
                  <span v-for="t in lineTags(row)" :key="t.text" :class="['chip', t.cls]">{{ t.text }}</span>
                </div>
              </div>

              <!-- 工艺与路线准备 -->
              <div class="line-route-col">
                <template v-if="isService(row)">
                  <span class="text-muted">虚拟服务项目，不占用车间产能与发货包装</span>
                </template>
                <template v-else-if="isNoDelivery(row)">
                  <span class="text-muted">无需物理发货，不产生制造作业</span>
                </template>
                <template v-else>
                  <div v-if="row.production_qty > 0 && hasProductionRoute(row)" class="route-flow">
                    <span class="flow-label">制造工序</span>
                    <template v-for="(op, i) in row.routing_summary.production_operations">
                      <span v-if="i" :key="'a' + i" class="flow-arrow">›</span>
                      <span :key="'p' + i" class="chip chip-step">{{ op }}</span>
                    </template>
                  </div>
                  <div class="route-flow">
                    <span class="flow-label">发货包装</span>
                    <template v-if="row.routing_summary && row.routing_summary.shipment_operations.length">
                      <template v-for="(op, i) in row.routing_summary.shipment_operations">
                        <span v-if="i" :key="'s' + i" class="flow-arrow">›</span>
                        <span :key="'o' + i" class="chip chip-pack">{{ op }}</span>
                      </template>
                    </template>
                    <span v-else class="chip chip-muted">无独立发货包装</span>
                  </div>
                  <div class="route-flow readiness-flow">
                    <span v-if="row.production_qty > 0" :class="['chip', bomReadiness(row).ready ? 'chip-ready' : 'chip-muted']">
                      {{ bomReadiness(row).text }}
                    </span>
                    <template v-if="row.bom_detail && bomEditable(row)">
                      <el-button
                        class="bom-entry"
                        type="success"
                        plain
                        size="mini"
                        icon="el-icon-edit"
                        @click="openCurrentBom(row)"
                      >调整本单 BOM ({{ currentBomCount(row) }}项)</el-button>
                      <span v-if="row.bom_draft && !bomConflict(row)" class="chip chip-adjusted">
                        已调整 {{ Object.keys(row.bom_draft.replacements).length + row.bom_draft.removals.length + row.bom_draft.additions.length }} 项
                      </span>
                    </template>
                    <span v-if="row.routing_summary && (!row.production_qty || hasProductionRoute(row))" class="chip chip-ready">
                      {{ row.routing_summary.routing_name }} {{ productionVersionLabel(row.routing_summary.version) }} ✓
                    </span>
                    <template v-else>
                      <span class="chip chip-missing">{{ row.routing_summary ? '路线缺少车间工序' : '未配置工艺路线' }}</span>
                      <span v-if="$can('production.routing.create')" class="action-link-theme" @click="$router.push('/production/routings/new')">去配置路线</span>
                    </template>
                    <span v-if="row.data_readiness && row.data_readiness.drawing === 'ready'" class="chip chip-ready">图纸就绪 ✓</span>
                    <span v-if="row.data_readiness && row.data_readiness.drawing === 'missing'" class="chip chip-warning">缺少定制图纸</span>
                  </div>
                  <div v-if="needsMaterials(row)" class="material-warning" role="status">
                    <strong><i class="el-icon-warning" /> {{ row.is_customized || row.is_special_customized ? '定制产品 · ' : '' }}无 BOM 明细</strong>
                    <span>请先核对图纸并补齐本单用料。若继续建单，需在车间配料时补录用料。</span>
                    <el-button v-if="bomEditable(row) && row.bom_detail && (row.bom_detail.available_operations || []).length && !bomConflict(row)"
                      type="text" size="mini" icon="el-icon-plus" @click="addFirstMaterial(row)">添加本单物料</el-button>
                    <span v-else-if="!hasProductionRoute(row)">请先维护车间工序，才能添加物料。</span>
                  </div>
                  <div v-if="!row.routing_summary" class="text-muted small route-tip">
                    {{ row.production_qty > 0 ? '缺少工艺路线的工单将保持计划状态，待路线补齐后由生产主管下达' : '无独立发货作业，交付时随主机打包发货' }}
                  </div>
                </template>
              </div>

              <!-- 备货数量分配 -->
              <div class="line-qty-col">
                <div v-if="row.is_customized || row.is_special_customized" class="custom-requirement">
                  <span class="chip chip-warning">{{ row.is_special_customized ? '特殊定制' : '定制' }}</span>
                  <p v-if="row.customization_description">{{ row.customization_description }}</p>
                  <button v-for="file in (preview.production_files || {})[row.sales_order_line_id]" :key="file.id"
                    type="button" class="sales-file" @click="$refs.filePreview.open({ file, src: file.url, downloadUrl: file.url })">
                    <i class="el-icon-paperclip" /> {{ file.name }}
                  </button>
                  <router-link v-if="$can('sales_order.view') && !returnToProduction" class="action-link-theme"
                    :to="`/sales/orders/${order.id}/detail`">查看销售订单与图纸</router-link>
                </div>
                <el-radio-group v-if="row.can_choose_custom_production" v-model="row.custom_fulfillment_choice" class="custom-fulfillment-choice" size="mini" :disabled="!editable || row.plan_locked" @change="changeCustomFulfillment(row)">
                  <el-radio label="purchase">供应商定制（转采购）</el-radio>
                  <el-radio label="production">本厂车间定制（转生产）</el-radio>
                </el-radio-group>
                <div v-if="isService(row)" class="svc-status-box">
                  <el-checkbox v-model="row.service_completed" :disabled="!editable || row.plan_locked">服务已完成</el-checkbox>
                  <span class="text-muted small">（默认勾选已履约）</span>
                </div>
                <template v-else>
                  <div class="qty-grid" :class="{ 'qty-grid-four': isPhysical(row) && (row.remaining_confirm_qty !== row.order_qty || !editable) }">
                    <label v-if="row.remaining_confirm_qty !== row.order_qty || !editable" class="qty-cell">
                      <span class="qty-cell-title">{{ confirmed ? '已确认' : '本次确认' }}</span>
                      <el-input-number
                        v-if="editable && !row.plan_locked"
                        v-model="row.confirm_qty"
                        size="mini"
                        :min="0"
                        :max="row.remaining_confirm_qty"
                        :precision="salesPrecision(row)"
                        :controls="false"
                        @change="changeConfirmQuantity(row)"
                      />
                      <b v-else class="qty-val">{{ number(row.confirm_qty) }}</b>
                    </label>
                    <template v-if="isPhysical(row)">
                      <label class="qty-cell">
                        <span class="qty-cell-title">库存调拨</span>
                        <el-input-number
                          v-if="editable && !row.plan_locked"
                          v-model="row.inventory_qty"
                          size="mini"
                          :min="0"
                          :max="Math.min(Number(row.confirm_qty || 0), Number(row.available_sales_qty || 0))"
                          :precision="salesPrecision(row)"
                          :controls="false"
                        />
                        <b v-else class="qty-val">{{ number(row.inventory_qty) }}</b>
                      </label>
                      <label class="qty-cell">
                        <span class="qty-cell-title">工单生产</span>
                        <el-input-number
                          v-if="editable && !row.plan_locked && (!row.is_purchase_fulfilled || row.can_choose_custom_production)"
                          v-model="row.production_qty"
                          :disabled="row.can_choose_custom_production && row.custom_fulfillment_choice !== 'production'"
                          size="mini"
                          :min="0"
                          :max="row.confirm_qty"
                          :precision="salesPrecision(row)"
                          :controls="false"
                        />
                        <b v-else class="qty-val">{{ row.is_purchase_fulfilled && !row.can_choose_custom_production ? '—' : number(row.production_qty) }}</b>
                      </label>
                      <label class="qty-cell">
                        <span class="qty-cell-title">采购外购</span>
                        <el-input-number
                          v-if="editable && !row.plan_locked && row.is_purchase_fulfilled"
                          v-model="row.purchase_qty"
                          :disabled="row.can_choose_custom_production && row.custom_fulfillment_choice !== 'purchase'"
                          size="mini"
                          :min="0"
                          :max="row.confirm_qty"
                          :precision="salesPrecision(row)"
                          :controls="false"
                        />
                        <b v-else class="qty-val">{{ row.is_purchase_fulfilled ? number(row.purchase_qty) : '—' }}</b>
                      </label>
                    </template>
                    <label v-else class="qty-cell">
                      <span class="qty-cell-title">无需交付</span>
                      <el-input-number
                        v-if="editable && !row.plan_locked"
                        v-model="row.no_delivery_qty"
                        size="mini"
                        :min="0"
                        :max="row.confirm_qty"
                        :precision="salesPrecision(row)"
                        :controls="false"
                      />
                      <b v-else class="qty-val">{{ number(row.no_delivery_qty) }}</b>
                    </label>
                  </div>
                  <div v-if="isPhysical(row)" class="avail-stock-text">
                    当前可用库存：<b>{{ number(row.available_sales_qty) }}</b> {{ row.sales_unit || '' }}
                  </div>
                </template>
                <div :class="['result-badge', lineBlocked(row) ? 'text-danger font-medium' : 'text-success']">
                  {{ lineBlocked(row) ? blockingReason(row) : lineResult(row) }}
                </div>
                <div v-if="editable && !row.plan_locked && lineAdjusted(row)" class="text-warning small adjusted-tip">
                  已偏离系统推荐方案，提交须注明原因
                </div>
                <div v-if="bomInputProblem(row)" class="text-danger small">{{ bomInputProblem(row) }}</div>
              </div>

              <section v-if="isPhysical(row) && row.editable_operations.length" class="operation-notes">
                <div class="operation-notes-head">
                  <b>工序备注（车间做到这道工序时显示）</b>
                  <el-button type="text" size="mini" :aria-expanded="row.notes_expanded ? 'true' : 'false'" @click="row.notes_expanded = !row.notes_expanded">
                    {{ row.notes_expanded ? '收起' : `展开 · 已填 ${filledOperationNotes(row)} 条` }}
                  </el-button>
                </div>
                <template v-if="row.notes_expanded">
                  <div v-for="op in row.editable_operations" :key="op.operation_key" class="operation-note-row">
                    <span>{{ op.operation_name }}</span>
                    <div>
                      <el-input v-model="op.content" size="small" type="textarea" :autosize="{ minRows: 1, maxRows: 4 }" maxlength="1000" :aria-label="`${op.operation_name}工序备注`" placeholder="选填，如有特殊要求写这里" :disabled="!editable || submitting || loading || op.editable === false" />
                      <small v-if="op.editable === false" class="text-muted">已完工，不可修改</small>
                    </div>
                  </div>
                  <p class="operation-note-tip">不填的工序车间不显示；订单备注和物流要求全程显示</p>
                </template>
              </section>

              <production-confirmation-bom
                v-if="!row.plan_locked && !confirmed && (row.bom_detail || bomConflict(row))"
                key="current-bom"
                :ref="'currentBom-' + row.sales_order_line_id"
                :bom="pending && bomConflict(row) ? null : row.bom_detail"
                :draft="displayBomDraft(row)"
                :quantity="productionBaseQty(row)"
                :production-base-qty="productionBaseQty(row)"
                :unit="row.base_unit || row.sales_unit || ''"
                :base-unit="row.base_unit || ''"
                :editable="bomEditable(row)"
                :conflict="bomConflict(row)"
                :pending="!!pending"
                @choose="chooseBomMaterial(row, $event)"
                @undo="undoBomReplacement(row, $event)"
                @remove="removeBomMaterial(row, $event)"
                @undo-removal="undoBomRemoval(row, $event)"
                @add="openBomAddCandidate(row)"
                @update-addition-qty="updateBomAdditionQty(row, $event.key, $event.qty)"
                @update-addition-operation="updateBomAdditionOperation(row, $event.key, $event.operationId)"
                @remove-addition="removeBomAddition(row, $event)"
                @reset="resetBomDraft(row)"
                @update-reason="updateBomReason(row, $event)"
              />
              <production-confirmation-bom
                v-for="batch in row.confirmed_production_batches || []"
                :key="'bom-batch-' + batch.fulfillment_id"
                :bom="batch.bom_detail"
                :batch="batch"
                :quantity="Number(batch.production_base_qty ?? batch.production_qty ?? 0)"
                :production-base-qty="Number(batch.production_base_qty || 0)"
                :unit="batch.base_unit || batch.sales_unit || ''"
                :base-unit="batch.base_unit || ''"
                historical
              />
            </div>

            <!-- 调整原因表单 -->
            <div v-if="editable && (hasManualAdjustment || hasExistingNoteChanges)" class="adjust-reason-box">
              <span class="font-medium text-main">业务调整原因 <em class="req-star">*</em></span>
              <el-input
                v-model.trim="adjustmentReason"
                type="textarea"
                :rows="2"
                maxlength="500"
                show-word-limit
                placeholder="请说明备货数量调整或既有工序备注修改的原因"
              />
            </div>
            <div v-if="editable" class="note-box">
              说明：若手动调整系统推荐备货数量，请务必规范填写业务调整原因。
            </div>
          </div>
        </div>

        <!-- 右侧：决策汇总与流转规则 -->
        <div class="side-column">
          <!-- 卡片 1：备货决策联动汇总 -->
          <div class="content-card">
            <div class="card-title-bar">
              <h2 class="section-title">{{ confirmed ? '生产备货确认结果' : '备货决策联动汇总' }}</h2>
            </div>
            <div class="summary-item">
              <span class="text-secondary">{{ confirmed ? '有效生产工单' : '本次生成生产工单' }}</span>
              <b class="sum-number text-primary">{{ confirmed ? workOrders.filter(wo => wo.status !== 'cancelled').length : summary.production }}</b>
            </div>
            <div class="summary-item">
              <span class="text-secondary">锁定在库可用库存</span>
              <b class="sum-number">{{ summary.inventory }} <small class="text-muted">行</small></b>
            </div>
            <div class="summary-item">
              <span class="text-secondary">外购缺口转采购</span>
              <b class="sum-number text-warning">{{ summary.purchase }}</b>
            </div>
            <div class="summary-item">
              <span class="text-secondary">服务履约项</span>
              <b class="sum-number text-success">{{ serviceDone }}</b>
            </div>
          </div>

          <!-- 卡片 2：已生成的生产工单 -->
          <div v-if="workOrders.length" class="content-card">
            <div class="card-title-bar">
              <h2 class="section-title">已生成的生产工单</h2>
            </div>
            <div v-for="wo in workOrders" :key="wo.id" class="wo-item">
              <router-link v-if="$can('production.work_order.view')" class="mono-code action-link-theme font-medium" :to="`/production/work-orders/${wo.id}`">{{ wo.work_order_no }}</router-link>
              <span v-else class="mono-code font-medium">{{ wo.work_order_no }}</span>
              <span class="text-secondary">{{ wo.item_name }} × {{ number(wo.planned_qty) }}</span>
              <el-tag size="mini" type="success" effect="plain">{{ wo.status_label }}</el-tag>
            </div>
          </div>

          <!-- 卡片 3：生产流转联动规则 -->
          <div class="content-card">
            <div class="card-title-bar">
              <h2 class="section-title">生产流转联动规则</h2>
            </div>
            <ul class="rule-bullets">
              <li>已有生效车间工艺路线时，确认后自动下达工单并生成产品序列号（SN）</li>
              <li>实物产品同步下达到发货端备货，实际发出时确定批次</li>
              <li>仓储部门依据工艺工序齐套发料，车间班组核实签收</li>
              <li>生产主管可在工单管理中调整负责人、完工交期与优先级</li>
              <li>{{ funding && funding.credit_shipment_enabled ? '达到约定的收款门槛即可账期发货，尾款继续跟进' : '发运前须收齐款项或确认平台付款' }}</li>
            </ul>
          </div>

          <!-- 卡片 4：前置校验与风险提醒 -->
          <div v-if="attention.length" class="content-card">
            <div class="card-title-bar">
              <h2 class="section-title">前置校验与风险提醒 <small class="text-warning">{{ attention.length }} 项</small></h2>
            </div>
            <div v-for="(a, i) in attention" :key="i" class="attention-item">
              <b :class="a.block ? 'text-danger' : 'text-warning'"><i class="el-icon-warning" /> {{ a.title }}</b>
              <div class="text-muted small" style="margin-top: 2px;">{{ a.text }}</div>
            </div>
          </div>
        </div>
      </div>

      <el-empty v-if="!order && !loading" description="未找到订单生产确认数据" />
    </div>
    <file-preview-dialog ref="filePreview" />
    <purchase-item-picker
      ref="bomPicker"
      @select="applyBomMaterial"
      @page-error="bomPickerError"
      @close="bomTarget = null"
    />
  </div>
</template>

<script>
import { formatMoney as displayMoney } from '../../../utils/money.js'
import { erpDateTime } from '../../../utils/dateTime'
import cachedPageRoute from '@/utils/cachedPageRoute'
import { confirmProduction, getProductionPreview, getProductionBomMaterials } from '@/api/erp/sales'
import ProductionConfirmationBom from '@/components/sales/ProductionConfirmationBom.vue'
import PurchaseItemPicker from '@/components/purchase/PurchaseItemPicker.vue'
import FilePreviewDialog from '@/components/common/FilePreviewDialog.vue'
import { confirmationQuantityKeys, confirmationAllocationSum, currentConfirmationSuggestion, confirmationIsAdjusted, bomAdjustmentProblem, retainedBomIds, buildSalesProductionConfirmation, productionVersionLabel } from '../../../utils/sales-production-confirmation.mjs'

function hasBomAdjustments (line) {
  return !!(line.bom_replacements?.length || line.bom_removals?.length || line.bom_additions?.length)
}

function sameAddition (addition, itemId, operationId) {
  return Number(addition.item.id) === Number(itemId) && Number(addition.operation_id || 0) === Number(operationId || 0)
}

// 保存的原请求供断网后重放。另一个标签可能已经开始了下一批，旧响应只能清理自己的命令。
function readPending (key) {
  try { return JSON.parse(localStorage.getItem(key) || 'null') } catch { return null }
}

function clearCommand (key, command, draftKey) {
  try {
    if (!command || readPending(key)?.client_command_id !== command.client_command_id) return
    localStorage.removeItem(key)
    if (draftKey) localStorage.removeItem(draftKey)
  } catch { /* 服务端成功后即以回执为准，残留的本地记录下次预览再核对。 */ }
}

export default {
  mixins: [cachedPageRoute],
  name: 'SalesProductionConfirmation',
  components: { ProductionConfirmationBom, PurchaseItemPicker, FilePreviewDialog },
  data () { return {
    loading: false,
    submitting: false,
    refreshRequired: false,
    preview: {},
    order: null,
    lines: [],
    adjustmentReason: '',
    pending: null,
    storageKey: '',
    bomDraftKey: '',
    bomTarget: null,
    loadSequence: 0
  } },
  computed: {
    confirmationOrderId () { return this.pageRoute.params.id },
    returnToProduction () {
      const path = this.pageRoute.path || ''
      if (path.startsWith('/production/order-confirmations/')) return true
      if (path.startsWith('/sales/orders/')) return false
      return this.$can('production.order_confirm') || !this.$can('sales_order.view')
    },
    confirmationLabel () {
      const status = { cancelled: '订单已取消', closed: '订单已关闭', draft: '订单草稿' }[this.order.order_status]
      return status || { confirmed: '已生产确认', blocked: '资料待补齐', not_required: '无需生产确认' }[this.order.production_confirm_status] || '待生产确认'
    },
    canConfirm () {
      return this.$can('sales_order.production_confirm') && this.order?.order_status === 'confirmed' && this.preview.can_confirm !== false
    },
    editable () {
      return !this.pending && this.canConfirm && ['pending', 'blocked'].includes(this.order.production_confirm_status)
    },
    submitIssue () {
      if (this.refreshRequired) return '已提交成功，请重新计算以获取最新批次'
      if (this.pending) return ''
      if (!this.lines.some(row => Number(row.confirm_qty) > 0)) return '请至少填写一行本次确认数量'
      for (const row of this.lines) {
        const issue = this.lineBlocked(row) ? this.blockingReason(row) : this.bomInputProblem(row)
        if (issue) return `第 ${row.line_no} 行 · ${issue}`
      }
      return (this.hasManualAdjustment || this.hasExistingNoteChanges) && !this.adjustmentReason.trim()
        ? '请在明细下方填写业务调整原因' : ''
    },
    canSubmit () {
      return this.canConfirm && !this.loading && !this.submitIssue && (!!this.pending || this.editable)
    },
    hasManualAdjustment () {
      return this.lines.some(row => this.lineAdjusted(row))
    },
    hasExistingNoteChanges () {
      return this.lines.some(row => this.changedOperationNotes(row).some(op => op.note))
    },
    baseGroups () {
      return this.preview.base_unit_groups || []
    },
    summary () {
      return {
        total: this.lines.length,
        inventory: this.lines.filter(row => row.inventory_qty > 0).length,
        production: this.lines.filter(row => row.production_qty > 0).length,
        purchase: this.lines.filter(row => row.purchase_qty > 0).length,
        service: this.lines.filter(row => row.service_qty > 0).length,
        no_delivery: this.lines.filter(row => row.no_delivery_qty > 0).length
      }
    },
    confirmed () {
      return !!this.order && this.order.production_confirm_status === 'confirmed'
    },
    funding () {
      return this.preview.funding_status || null
    },
    workOrders () {
      return this.preview.work_orders || []
    },
    serviceDone () {
      return this.lines.filter(row => this.isService(row) && row.service_completed !== false && Number(row.service_qty || 0) > 0).length
    },
    shipmentFundingText () {
      const f = this.funding
      if (f.platform_payment) return '平台已付，满足发货款项要求'
      if (f.platform_payment_required) return f.platform_payment_eligible ? '待录单人核对平台付款' : '待补齐平台订单信息'
      if (f.full_payment_settled ?? (f.payment_status === 'paid')) return '款项已结清'
      if (f.shipment_funds_satisfied) return f.outstanding_amount == null ? '允许账期发货，待回款' : `允许账期发货，尚欠回款 ${this.money(f.outstanding_amount)}`
      if (f.credit_shipment_enabled || f.outstanding_amount === undefined) return f.shipment_block_message || '未达到发货条件'
      // 未收金额包含尚未到账的定金时拆开显示，避免把全部未收款当成尾款。
      if (Number(f.deposit_outstanding_amount || 0) > 0 && f.balance_outstanding_amount !== undefined) {
        return `未收 ${this.money(f.outstanding_amount)}（定金 ${this.money(f.deposit_outstanding_amount)} + 尾款 ${this.money(f.balance_outstanding_amount)}）`
      }
      return `待付尾款 ${this.money(f.outstanding_amount)}`
    },
    attention () {
      const list = []
      this.lines.forEach(row => {
        if (this.lineBlocked(row)) list.push({ block: true, title: `第 ${row.line_no} 行：${this.blockingReason(row)}`, text: '请核准分配数量后再行提交' })
        if (!this.isPhysical(row)) return
        if (!row.routing_summary || (row.production_qty > 0 && !this.hasProductionRoute(row))) list.push({ title: `${row.product_name || row.item_name}未配置有效车间工艺路线`, text: row.production_qty > 0 ? '工单将保持计划状态，待工艺路线维护完毕后由生产主管下达' : '仅作前置提醒，不影响当前备货确认' })
        if (!row.plan_locked && row.production_qty > 0 && row.bom_block_reason) list.push({ title: `${row.product_name || row.item_name}的 BOM 需要核对`, text: row.bom_block_reason })
      })
      return list
    }
  },
  created () { this.load() },
  activated () {
    if (this.loading || this.submitting) return
    if (this.pending || this.refreshRequired) return this.load()
    // 另一位生产人员可能已办结。回切时更新预览，但不能重置尚未提交的分配或工序备注。
    if (this.editable && (this.adjustmentReason || this.lines.some((row, index) => {
      const original = this.preview.lines[index]
      return row.bom_draft || this.changedOperationNotes(row).length || row.service_completed !== (original.service_completed !== false)
        || ['confirm_qty', ...confirmationQuantityKeys].some(key => row[key] !== Number(original[key] || 0))
    }))) return
    this.load()
  },
  deactivated () { this.closeBomPicker() },
  beforeDestroy () { this.loadSequence += 1; this.closeBomPicker() },
  watch: {
    confirmationOrderId () { this.load() }
  },
  methods: {
    returnToOrder () {
      if (this.returnToProduction) return this.$router.push('/production/order-confirmations')
      return this.$router.push(`/sales/orders/${this.order.id}/detail`)
    },
    async load (notify = false) {
      const sequence = ++this.loadSequence
      const orderId = this.confirmationOrderId
      const noteDrafts = Number(this.order?.id) === Number(orderId)
        ? Object.fromEntries(this.lines.map(row => [row.sales_order_line_id, row])) : {}
      const noteReason = Object.keys(noteDrafts).length ? this.adjustmentReason : ''
      this.closeBomPicker()
      const drafts = Object.fromEntries(this.lines.filter(row => row.bom_draft).map(row => [row.sales_order_line_id, row.bom_draft]))
      if (Number(this.order?.id) !== Number(orderId)) {
        this.order = null; this.lines = []; this.preview = {}; this.pending = null; this.storageKey = ''; this.bomDraftKey = ''
        this.refreshRequired = false
      }
      this.loading = true
      try {
        let actor = 0
        try {
          const user = JSON.parse(localStorage.getItem('erp_user') || '{}')
          actor = user.legacy_id || user.id || 0
        } catch { /* Unavailable local profile. */ }
        const storageKey = `erp_pending_sales_production_${actor}_${orderId}`
        const draftKey = `erp_sales_production_bom_draft_${actor}_${orderId}`
        const previous = readPending(storageKey)
        const { data } = await getProductionPreview(orderId, previous?.client_command_id)
        if (sequence !== this.loadSequence) return
        this.preview = data || {}; this.order = data.order || null
        const accepted = previous?.client_command_id && previous.client_command_id === data.confirmed_command_id
        if (accepted || (this.confirmed && this.canConfirm)) clearCommand(storageKey, previous, draftKey)
        const resetEdits = accepted || this.confirmed || this.refreshRequired
        this.refreshRequired = false
        let storedDrafts = {}
        try { storedDrafts = JSON.parse(localStorage.getItem(draftKey) || '{}') || {} } catch { /* Unavailable draft storage. */ }
        const availableDrafts = resetEdits ? {} : this.bomDraftKey === draftKey ? { ...storedDrafts, ...drafts } : storedDrafts
        this.storageKey = storageKey
        this.bomDraftKey = draftKey
        // 共享只读或代班结束后，不用本地待重试请求、BOM 和备注草稿覆盖服务器预览。
        this.pending = this.canConfirm && !this.confirmed && !accepted ? readPending(storageKey) : null
        // 原请求可能已经成功，只在相同订单版本上还原待核实数量，防止覆盖后续批次。
        const pendingLines = Number(this.pending?.expected_version) === Number(this.order?.business_version)
          ? Object.fromEntries((this.pending?.lines || []).map(row => [row.sales_order_line_id, row]))
          : {}
        this.lines = (data.lines || []).map(row => ({
          ...row,
          inventory_qty: Number(row.inventory_qty || 0),
          production_qty: Number(row.production_qty || 0),
          purchase_qty: Number(row.purchase_qty || 0),
          service_qty: Number(row.service_qty || 0),
          no_delivery_qty: Number(row.no_delivery_qty || 0),
          undetermined_qty: Number(row.undetermined_qty || 0),
          confirm_qty: Number(row.confirm_qty || 0),
          remaining_confirm_qty: Number(row.remaining_confirm_qty ?? row.confirm_qty ?? 0),
          available_sales_qty: Number(row.available_sales_qty || 0),
          system_suggested_inventory_qty: Number(row.system_suggested_inventory_qty || 0),
          system_suggested_production_qty: Number(row.system_suggested_production_qty || 0),
          system_suggested_purchase_qty: Number(row.system_suggested_purchase_qty || 0),
          service_completed: row.service_completed !== false,
          ...pendingLines[row.sales_order_line_id],
          custom_fulfillment_choice: Number((pendingLines[row.sales_order_line_id] || row).production_qty || 0) > 0 ? 'production' : 'purchase',
          bom_draft: !this.canConfirm || row.plan_locked ? null : this.restoreBomDraft(availableDrafts[row.sales_order_line_id]),
          ...this.operationNotesDraft(row, pendingLines[row.sales_order_line_id], this.canConfirm && !resetEdits ? noteDrafts[row.sales_order_line_id] : null)
        }))
        this.adjustmentReason = this.canConfirm && !resetEdits ? (this.pending?.adjustment_reason || noteReason) : ''
        if (notify) this.$message.success('已按当前真实可用库存重新计算备货方案')
      } catch (error) {
        if (sequence !== this.loadSequence) return
        this.$message.error(error.userMessage || '订单生产确认数据加载失败')
        if ([403, 404].includes(error.response?.status)) {
          this.order = null
          this.lines = []
          this.preview = {}
          this.pending = null
          if (this.isPageRouteActive) this.$router.replace(this.returnToProduction ? '/production/order-confirmations' : '/sales/orders')
        }
      } finally {
        if (sequence === this.loadSequence) this.loading = false
      }
    },
    recalculate () { return this.load(true) },
    operationNotesDraft (row, pendingLine, previousRow) {
      const pendingNotes = pendingLine?.operation_notes || []
      const edits = this.pending ? [] : this.changedOperationNotes(previousRow)
      const operations = (row.editable_operations || []).map(op => {
        const draft = pendingNotes.find(note => note.operation_key === op.operation_key)
          || (op.editable !== false && edits.find(note => note.operation_key === op.operation_key))
        return { ...op, content: draft ? draft.content : (op.note?.content || '') }
      })
      return {
        editable_operations: operations,
        notes_expanded: previousRow?.notes_expanded || operations.some(op => op.content.trim())
      }
    },
    changedOperationNotes (row) {
      return (row?.editable_operations || []).filter(op => op.editable !== false && op.content.trim() !== (op.note?.content || '').trim())
    },
    filledOperationNotes (row) { return row.editable_operations.filter(op => op.content.trim()).length },
    productionBaseQty (row) {
      return Number((Number(row.production_qty || 0) * Number(row.fulfillment_factor || 0)).toFixed(8))
    },
    hasProductionRoute (row) {
      // 切换外购定制的履约方式后，初次预览的 data_readiness 可能仍是无需生产。仅发货路线不能下达车间工单。
      return !!row.routing_summary?.production_operations?.length
    },
    productionVersionLabel,
    bomReadiness (row) {
      if (row.plan_locked) {
        const recorded = (row.confirmed_production_batches || []).filter(batch => batch.demand_status !== 'superseded')
        const ready = recorded.length > 0 && recorded.every(batch => batch.bom_detail)
        return { ready, text: ready ? '本批BOM已冻结 ✓' : '未记录本批BOM' }
      }
      if (row.bom_block_reason) return { ready: false, text: 'BOM 待核对' }
      return { ready: !!row.bom_summary, text: row.bom_summary ? `BOM ${productionVersionLabel(row.bom_summary.version)} ✓` : '暂无标准 BOM' }
    },
    bomEditable (row) {
      return !!this.editable && !this.loading && !this.submitting && !row.plan_locked
    },
    currentBomCount (row) {
      const draft = this.bomConflict(row) ? null : row.bom_draft
      return (row.bom_detail?.items.length || 0) - (draft?.removals.length || 0) + (draft?.additions.length || 0)
    },
    needsMaterials (row) {
      return this.editable && !row.plan_locked && this.isPhysical(row) && row.production_qty > 0 && !this.currentBomCount(row)
    },
    addFirstMaterial (row) {
      this.openCurrentBom(row)
      this.openBomAddCandidate(row)
    },
    openCurrentBom (row) {
      const [panel] = this.$refs['currentBom-' + row.sales_order_line_id] || []
      panel?.expandAndScroll()
    },
    confirmedBatchKey (row) {
      const batchIds = (row.confirmed_production_batches || []).map(batch => batch.fulfillment_id).sort()
      return JSON.stringify([row.confirmed_allocated_qty, ...batchIds])
    },
    restoreBomDraft (draft) {
      if (!draft) return null
      const replacements = draft.replacements || {}
      const removals = Array.isArray(draft.removals) ? [...new Set(draft.removals)] : []
      const additions = Array.isArray(draft.additions) ? draft.additions : []
      if (!Object.keys(replacements).length && !removals.length && !additions.length) return null
      return { ...draft, replacements, removals, additions, reason: draft.reason || '' }
    },
    pendingBomLine (row) {
      return this.pending?.lines.find(line => Number(line.sales_order_line_id) === Number(row.sales_order_line_id) && hasBomAdjustments(line))
    },
    bomDraftSummary (draft) {
      const changes = []
      const names = Object.values(draft.replacements).map(item => item.item_name)
      if (names.length) changes.push(`替换为${names.join('、')}`)
      if (draft.removals.length) changes.push(`移除 ${draft.removals.length} 项物料`)
      if (draft.additions.length) changes.push('新增' + draft.additions.map(a =>
        `${a.item.item_name} × ${a.qty ?? '未填'}${a.item.unit_name || ''}（${a.operation_name || '按路线默认'}）`
      ).join('、'))
      return `${changes.join('，')}。调整原因：${draft.reason || '未填写'}。`
    },
    bomConflict (row) {
      if (this.pending) {
        const line = this.pendingBomLine(row)
        if (line && (line.bom_revision !== row.bom_detail?.revision || Number(this.pending.expected_version) !== Number(this.order?.business_version))) {
          return `待核实的原确认调整：${this.bomDraftSummary(this.pendingBomDraft(row, line))}`
        }
        return ''
      }
      const draft = row.bom_draft
      if (!draft || row.plan_locked) return ''
      const positions = new Map((row.bom_detail?.items || []).map(item => [item.position_key, item]))
      const operations = row.bom_detail?.available_operations || []
      if (draft.revision !== row.bom_detail?.revision || draft.batchKey !== this.confirmedBatchKey(row)
        || Object.keys(draft.replacements).some(key => !positions.get(key)?.can_replace)
        || draft.removals.some(key => !positions.get(key)?.can_remove || draft.replacements[key])
        || draft.additions.some(a => !operations.length || (a.operation_id && !operations.some(op => op.operation_id === a.operation_id)))) {
        return `BOM、工艺路线、生产批次或调整位置有冲突，请重新核对。原调整：${this.bomDraftSummary(draft)}`
      }
      return ''
    },
    pendingBomDraft (row, line) {
      // 按原请求回显待核实的调整，不能把当前草稿中的新改动带入幂等重试。
      return {
        revision: line.bom_revision,
        reason: line.bom_adjustment_reason,
        removals: line.bom_removals || [],
        additions: (line.bom_additions || []).map(({ component_item_id, qty, operation_id }, index) => {
          const saved = row.bom_draft?.revision === line.bom_revision
            ? row.bom_draft.additions.find(a => sameAddition(a, component_item_id, operation_id)) : null
          const operation = row.bom_detail?.revision === line.bom_revision
            ? row.bom_detail.available_operations?.find(op => op.operation_id === operation_id) : null
          return {
            key: `pending-${index}`, qty, operation_id,
            item: saved?.item || { id: component_item_id, item_name: `物料编号 ${component_item_id}` },
            operation_name: saved?.operation_name || operation?.operation_name || (operation_id ? `工序编号 ${operation_id}` : '')
          }
        }),
        replacements: Object.fromEntries((line.bom_replacements || []).map(({ position_key, replacement_item_id }) => {
          const saved = row.bom_draft?.replacements[position_key]
          const item = row.bom_draft?.revision === line.bom_revision && Number(saved?.id) === Number(replacement_item_id)
            ? saved : { id: replacement_item_id, item_name: `物料编号 ${replacement_item_id}` }
          return [position_key, item]
        }))
      }
    },
    displayBomDraft (row) {
      if (this.bomConflict(row)) return null
      if (!this.pending) return row.bom_draft
      const line = this.pendingBomLine(row)
      return line ? this.pendingBomDraft(row, line) : null
    },
    bomInputProblem (row) {
      if (this.pending || row.plan_locked || !row.bom_draft) return ''
      if (this.bomConflict(row)) return '请先重新核对本单BOM'
      return bomAdjustmentProblem(row)
    },
    saveBomDrafts () {
      const drafts = Object.fromEntries(this.lines.filter(row => row.bom_draft).map(row => [row.sales_order_line_id, row.bom_draft]))
      try {
        if (Object.keys(drafts).length) localStorage.setItem(this.bomDraftKey, JSON.stringify(drafts))
        else localStorage.removeItem(this.bomDraftKey)
      } catch { /* Keep the in-page draft when browser storage is unavailable. */ }
    },
    closeBomPicker () {
      this.bomTarget = null
      if (this.$refs.bomPicker) this.$refs.bomPicker.visible = false
    },
    chooseBomMaterial (row, positionKey) {
      const item = row.bom_detail?.items.find(item => item.position_key === positionKey && item.can_replace)
      if (!item || row.bom_draft?.removals.includes(positionKey)) return
      this.openBomPicker(row, 'replace', item)
    },
    openBomAddCandidate (row) {
      if (!row.bom_detail?.available_operations?.length || row.bom_draft?.additions.length >= 100) return
      this.openBomPicker(row, 'add')
    },
    openBomPicker (row, mode, item) {
      if (!this.bomEditable(row) || !(row.production_qty > 0) || this.bomConflict(row)) return
      const positionKey = item?.position_key
      const target = this.bomTarget = { row, mode, positionKey, revision: row.bom_detail.revision }
      const orderId = this.order.id
      this.$refs.bomPicker.open({
        title: mode === 'add' ? '添加本单 BOM 物料' : `选择替换物料 · ${item.component_item_name}`,
        currentId: mode === 'add' ? null : row.bom_draft?.replacements[positionKey]?.id,
        requestPage: params => getProductionBomMaterials(orderId, {
          ...params, mode, sales_order_line_id: row.sales_order_line_id, bom_revision: target.revision, position_key: positionKey
        })
      })
    },
    applyBomMaterial (item) {
      const target = this.bomTarget
      if (!target || !this.isPageRouteActive || !this.lines.includes(target.row)) return
      const { row, mode, positionKey, revision } = target
      if (!this.bomEditable(row) || !(row.production_qty > 0) || this.bomConflict(row) || row.bom_detail?.revision !== revision) return
      if (mode === 'add') {
        const additions = row.bom_draft?.additions || []
        if (additions.length >= 100) return this.$message.warning('每行本单 BOM 最多新增 100 项物料')
        if (retainedBomIds(row).has(Number(item.id))) return this.$message.warning(`「${item.item_name}」已在本单 BOM 中，请勿重复添加`)
        const existing = additions.find(a => Number(a.item.id) === Number(item.id))
        const key = existing?.key || `${Date.now()}-${Math.random().toString(36).slice(2)}`
        if (existing) this.$message.warning('该物料已在本单中，请直接调整已有用量')
        else this.saveBomChange(row, { additions: [...additions, { key, item, qty: 1, operation_id: null, operation_name: '' }] })
        // 清单较长时，直接定位到表尾新增项或重复项，避免用户找不到刚选的物料。
        this.$nextTick(() => this.$refs['currentBom-' + row.sales_order_line_id]?.[0]?.focusAddition(key))
        return
      }
      if (row.bom_draft?.removals.includes(positionKey)) return
      this.setBomPosition(row, positionKey, { replacement: item })
    },
    saveBomChange (row, change) {
      row.bom_draft = this.restoreBomDraft({
        revision: row.bom_detail.revision, batchKey: this.confirmedBatchKey(row), ...row.bom_draft, ...change
      })
      this.saveBomDrafts()
    },
    updateBomAdditionQty (row, key, qty) {
      if (!this.bomEditable(row) || this.bomConflict(row)) return
      const addition = row.bom_draft?.additions.find(a => a.key === key)
      if (!addition) return
      this.$set(addition, 'qty', qty)
      this.saveBomDrafts()
    },
    updateBomAdditionOperation (row, key, operationId) {
      if (!this.bomEditable(row) || this.bomConflict(row)) return
      const additions = row.bom_draft?.additions || []
      const addition = additions.find(a => a.key === key)
      if (!addition) return
      const operation = row.bom_detail.available_operations.find(op => op.operation_id === operationId)
      if (operationId && !operation) return
      if (additions.some(a => a.key !== key && sameAddition(a, addition.item.id, operationId))) {
        return this.$message.warning('同一工序已添加该物料，请合并用量')
      }
      addition.operation_id = operation?.operation_id || null
      addition.operation_name = operation?.operation_name || ''
      this.saveBomDrafts()
    },
    removeBomAddition (row, key) {
      if (!this.bomEditable(row) || this.bomConflict(row) || !row.bom_draft) return
      this.saveBomChange(row, { additions: row.bom_draft.additions.filter(a => a.key !== key) })
    },
    setBomPosition (row, positionKey, { replacement, remove } = {}) {
      if (!this.bomEditable(row) || this.bomConflict(row)) return
      const previous = row.bom_draft
      const materialId = replacement?.id || row.bom_detail.items.find(item => item.position_key === positionKey)?.component_item_id
      if (!remove && previous?.additions.some(a => Number(a.item.id) === Number(materialId))) {
        return this.$message.warning('该物料已在本单新增项中，请先移除重复的新增项')
      }
      // 每个位置只保留一种调整。替换转为移除后，撤销移除恢复标准物料。
      const replacements = { ...previous?.replacements }
      const removals = (previous?.removals || []).filter(key => key !== positionKey)
      if (replacement) replacements[positionKey] = replacement
      else delete replacements[positionKey]
      if (remove) removals.push(positionKey)
      this.saveBomChange(row, { replacements, removals })
    },
    bomPickerError (error) {
      if (!this.bomTarget) return
      this.$message.error(error.userMessage || '候选物料加载失败')
      if (error.errorCode === 'bom_revision_conflict') this.load()
    },
    undoBomReplacement (row, positionKey) {
      if (row.bom_draft?.replacements[positionKey]) this.setBomPosition(row, positionKey)
    },
    removeBomMaterial (row, positionKey) {
      if (!this.bomEditable(row) || !(row.production_qty > 0) || this.bomConflict(row)) return
      const items = row.bom_detail?.items || []
      const removals = row.bom_draft?.removals || []
      if (!items.some(item => item.position_key === positionKey && item.can_remove) || removals.includes(positionKey)) return
      if (items.length - removals.length + (row.bom_draft?.additions.length || 0) <= 1) return this.$message.warning('本单 BOM 至少保留 1 项物料，不能全部移除')
      if (removals.length >= 100) return this.$message.warning('每行本单 BOM 最多移除 100 项物料')
      this.setBomPosition(row, positionKey, { remove: true })
    },
    undoBomRemoval (row, positionKey) {
      if (row.bom_draft?.removals.includes(positionKey)) this.setBomPosition(row, positionKey)
    },
    resetBomDraft (row) {
      if (!this.bomEditable(row)) return
      row.bom_draft = null
      this.saveBomDrafts()
    },
    updateBomReason (row, value) {
      if (!this.bomEditable(row) || !row.bom_draft || this.bomConflict(row)) return
      row.bom_draft.reason = value
      this.saveBomDrafts()
    },
    lineTags (row) {
      const tags = []
      if (this.isService(row)) tags.push({ text: '服务', cls: 'chip-muted' })
      else if (this.isNoDelivery(row)) tags.push({ text: '无需交付', cls: 'chip-muted' })
      else tags.push(row.is_purchase_fulfilled ? { text: '采购外购', cls: 'chip-purple' } : { text: '自主制造', cls: 'chip-green' })
      if (row.commercial_role === 'gift') tags.push({ text: '赠品', cls: 'chip-warning' })
      if (row.delivery_inspection_required) tags.push({ text: '交付前检验', cls: 'chip-warning' })
      return tags
    },
    lineResult (row) {
      if (!this.confirmed && row.plan_locked) return '→ 已确认备货，保留原生产和交付安排，本次不重复生成'
      if (this.confirmed && this.isPhysical(row)) return '→ 已确认备货，沿用既有生产和交付安排'
      if (this.isService(row)) return row.service_completed !== false ? '→ 确认服务已履约完成' : '→ 服务待完成'
      if (this.isNoDelivery(row)) return '→ 无需物理发货交付'
      const parts = []
      if (row.production_qty > 0) {
        parts.push(this.hasProductionRoute(row) && !row.bom_block_reason ? '安排生产工单 1 张（自动下达）' : '安排生产工单 1 张（资料待补齐）')
        if (!row.bom_summary && !row.bom_block_reason) {
          parts.push(this.displayBomDraft(row)?.additions.length ? '按本单新增用料生成临时 BOM' : '暂无标准 BOM，可在生产配料时按订单选料生成临时 BOM')
        }
      }
      if (row.inventory_qty > 0) parts.push(`调拨库存 ${this.number(row.inventory_qty)}`)
      if (row.purchase_qty > 0) parts.push(`采购外购 ${this.number(row.purchase_qty)}（到货后自动锁定）`)
      if (row.commercial_role === 'gift') parts.push('成本计入销售费用')
      if (this.remainingUndetermined(row) > 0) parts.push(`待配置 ${this.number(this.remainingUndetermined(row))}`)
      return parts.length ? '→ ' + parts.join(' · ') : '→ 本次暂不确认'
    },
    money (value) {
      const amount = displayMoney(value)
      if (amount === '—') return amount
      const currency = this.order?.currency || 'CNY'
      const prefix = currency === 'CNY' ? '¥' : currency + ' '
      return amount.startsWith('-') ? '-' + prefix + amount.slice(1) : prefix + amount
    },
    async submit () {
      if (this.submitting || this.loading || !this.canConfirm || !this.order?.id
        || Number(this.confirmationOrderId) !== Number(this.order.id)) return
      const orderId = this.order.id
      const storageKey = this.storageKey
      const draftKey = this.bomDraftKey
      const contextSequence = this.loadSequence
      let payload = this.pending
      let posted = false
      this.submitting = true
      try {
        if (!payload) {
          if (!this.canSubmit) return this.$message.warning(this.submitIssue || '当前订单无法提交，请重新核对')
          payload = buildSalesProductionConfirmation(this.order, this.lines, this.adjustmentReason,
            `sales-production-${orderId}-${Date.now()}-${Math.random().toString(36).slice(2, 12)}`)
          payload.lines.forEach(line => {
            const row = this.lines.find(row => row.sales_order_line_id === line.sales_order_line_id)
            const notes = this.changedOperationNotes(row)
            if (!notes.length) return
            line.operation_notes = notes.map(op => ({ operation_key: op.operation_key, content: op.content.trim() }))
            line.operation_note_reason = this.adjustmentReason.trim() || null
          })
          const actions = []
          const emptyLines = this.lines.filter(row => this.needsMaterials(row)).map(row => row.line_no)
          const warning = emptyLines.length
            ? `第 ${emptyLines.join('、')} 行没有 BOM 明细。如需先维护用料，请返回添加物料。继续将按现场后续配料建单，路线齐备时会直接下达。` : ''
          const bomNotice = payload.lines.some(hasBomAdjustments) ? '本单调整将生成订单专属临时 BOM，不影响标准 BOM。' : ''
          if (this.summary.production) actions.push(`按订单生成 ${this.summary.production} 张生产工单`)
          if (this.summary.production || this.summary.inventory || this.summary.purchase) actions.push('通知发货端按订单备货')
          await this.$confirm(
            actions.length ? `${warning}提交后将${actions.join('，并')}。${bomNotice}确认提交？` : '确认保存当前销售订单的备货分配方案？',
            warning ? '确认按后续配料建单' : '提交生产备货确认',
            { type: 'warning', confirmButtonText: warning ? '按后续配料建单' : '确认提交', cancelButtonText: warning ? '返回核对用料' : '取消' }
          )
          if (!this.isPageRouteActive || contextSequence !== this.loadSequence || Number(this.confirmationOrderId) !== Number(orderId)) return
          if (readPending(storageKey)) {
            await this.load()
            return
          }
          // 请求在途时仅持久化用于恢复的副本，不能把正常提交展示为“上次结果待核实”。
          localStorage.setItem(storageKey, JSON.stringify(payload))
        }
        posted = true
        const { data } = await confirmProduction(orderId, payload)
        posted = false
        clearCommand(storageKey, payload, draftKey)
        window.dispatchEvent(new Event('erp:production-confirmed'))
        if (contextSequence === this.loadSequence && Number(this.confirmationOrderId) === Number(orderId)) {
          this.pending = null
          this.refreshRequired = true
          this.adjustmentReason = ''
          this.lines.forEach(row => { row.bom_draft = null })
          const shipmentNo = data.data?.confirmation_command_result?.shipment_no
          this.$message.success(shipmentNo ? '订单已下达，待发单 ' + shipmentNo : '订单生产确认已成功提交')
          await this.load()
        }
      } catch (error) {
        if (error === 'cancel' || error === 'close') return
        const status = Number(error.response?.status || 0)
        const rejected = [400, 403, 404, 409, 422].includes(status) && !['command_processing', 'command_recovery_required', 'recovery_required'].includes(error.errorCode)
        if (posted && rejected) clearCommand(storageKey, payload)
        if (contextSequence !== this.loadSequence || Number(this.confirmationOrderId) !== Number(orderId)) return
        if (posted) {
          this.pending = rejected ? null : payload
          // 网关超时也可能已经落账。先只读核对命令，未确认前只允许使用原命令号重试。
          if (!rejected || [403, 404, 409].includes(status)) await this.load()
          if (!rejected && this.preview.confirmed_command_id === payload.client_command_id) {
            window.dispatchEvent(new Event('erp:production-confirmed'))
            return this.$message.success('已核实本次生产确认成功')
          }
        }
        if (Number(this.confirmationOrderId) === Number(orderId)) {
          if (posted && !rejected && this.confirmed) return this.$message.info('订单已完成生产确认，请查看最新备货结果')
          this.$message.error(error.userMessage || error.message || (this.pending ? '未收到确认结果，请重试原确认' : '订单生产确认未提交'))
        }
      } finally {
        this.submitting = false
      }
    },
    normalizeAllocation (row) { row.undetermined_qty = this.remainingUndetermined(row) },
    changeConfirmQuantity (row) {
      Object.assign(row, currentConfirmationSuggestion(row))
      if (row.can_choose_custom_production) this.changeCustomFulfillment(row)
      this.normalizeAllocation(row)
    },
    changeCustomFulfillment (row) {
      if (!this.editable || row.plan_locked) return
      row.inventory_qty = 0
      row.purchase_qty = row.custom_fulfillment_choice === 'purchase' ? Number(row.confirm_qty || 0) : 0
      row.production_qty = row.custom_fulfillment_choice === 'production' ? Number(row.confirm_qty || 0) : 0
      this.normalizeAllocation(row)
    },
    allocationSum (row) { return row ? confirmationAllocationSum(row) : 0 },
    allocationValid (row) { return !!row && Math.abs(this.allocationSum(row) - Number(row.confirm_qty || 0)) < 0.00000001 },
    lineAdjusted (row) { return this.isPhysical(row) && confirmationIsAdjusted(row) },
    currentSuggestion (row) { return currentConfirmationSuggestion(row) },
    salesPrecision (row) { return Number(row.sales_unit_precision || 0) },
    remainingUndetermined (row) {
      return Math.max(0, Number(row.remaining_confirm_qty ?? row.remaining_sales_qty ?? 0) - Number(row.confirm_qty || 0))
    },
    lineBlocked (row) {
      return !this.allocationValid(row) || Number(row.inventory_qty || 0) > Number(row.available_sales_qty || 0) + 0.00000001
    },
    blockingReason (row) {
      if (!this.allocationValid(row)) return '各项分配数量之和与本次确认数量不一致'
      if (Number(row.inventory_qty || 0) > Number(row.available_sales_qty || 0) + 0.00000001) return '调拨库存数量超过当前真实可用库存'
      return '校验通过'
    },
    isService (row) { return row.line_type === 'service' },
    isNoDelivery (row) { return ['no_delivery', 'fee', 'auxiliary', 'deduction'].includes(row.line_type) },
    isPhysical (row) { return !this.isService(row) && !this.isNoDelivery(row) },
    number (value) { return Number(value || 0).toLocaleString('zh-CN', { maximumFractionDigits: 6 }) },
    date (value) { return value ? erpDateTime(value, 10) : '-' }
  }
}
</script>

<style scoped>
.prod-confirm-page {
  min-width: 0;
  min-height: calc(100vh - 52px);
  padding: 16px 20px 30px;
  background: #f8fafc;
  color: #1e293b;
  box-sizing: border-box;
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
  flex: 1 1 560px;
  min-width: 0;
  overflow-wrap: anywhere;
  display: flex;
  align-items: center;
  gap: 12px;
  flex-wrap: wrap;
}
.btn-back {
  border-color: #cbd5e1 !important;
  color: #475569 !important;
}
.btn-back:hover {
  border-color: #008b4b !important;
  color: #008b4b !important;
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
  flex: 1 1 300px;
  min-width: 0;
  display: flex;
  flex-direction: column;
  gap: 4px;
}
.title-row {
  display: flex;
  align-items: center;
  gap: 8px;
  flex-wrap: wrap;
}
.page-title {
  margin: 0;
  font-size: 18px;
  font-weight: 700;
  color: #0f172a;
}
.mono-code {
  font-family: "DejaVu Sans Mono", Menlo, Consolas, monospace;
}
.order-no-tag {
  font-size: 13px;
  color: #008b4b;
  font-weight: 600;
}
.customer-tag {
  font-size: 13px;
  color: #334155;
  font-weight: 500;
}
.urgent-tag {
  margin-left: 2px;
}
.sub-row {
  display: flex;
  gap: 4px 14px;
  font-size: 12px;
  color: #64748b;
  flex-wrap: wrap;
}
.sub-row b {
  color: #1e293b;
}
.head-actions {
  display: flex;
  flex-wrap: wrap;
  min-width: 0;
  max-width: 100%;
  align-items: center;
  gap: 10px;
}
.submit-issue, .material-warning {
  box-sizing: border-box;
  max-width: 100%;
  padding: 6px 10px;
  color: #92400e;
  background: #fffbeb;
  font-size: 13px;
  line-height: 1.6;
  border-radius: 4px;
  overflow-wrap: anywhere;
}
.submit-issue {
  flex: 1 1 210px;
}
.material-warning {
  display: flex;
  flex-direction: column;
  align-items: flex-start;
  margin-top: 6px;
}
.material-warning .el-button, .sales-file {
  color: #008b4b;
}
.sales-file {
  display: block;
  max-width: 100%;
  text-align: left;
  overflow-wrap: anywhere;
  background: transparent;
  border: 0;
  padding: 3px 0;
  cursor: pointer;
}
.btn-refresh {
  border-color: #cbd5e1 !important;
  color: #475569 !important;
}
.btn-refresh:hover {
  border-color: #008b4b !important;
  color: #008b4b !important;
}
.btn-theme-create {
  background: #008b4b !important;
  border-color: #008b4b !important;
  color: #ffffff !important;
  font-weight: 500;
}
.btn-theme-create:hover {
  background: #00763f !important;
  border-color: #00763f !important;
}

/* 提示条 */
.custom-alert {
  margin-bottom: 14px;
}

/* 布局网格 */
.page-body {
  box-sizing: border-box;
}
.layout-grid {
  display: grid;
  grid-template-columns: minmax(0, 1fr) 320px;
  gap: 16px;
  align-items: start;
}
.main-column, .side-column {
  min-width: 0;
  display: flex;
  flex-direction: column;
  gap: 14px;
}

/* 内容卡片 */
.content-card {
  background: #ffffff;
  border: 1px solid #e2e8f0;
  border-radius: 8px;
  padding: 16px 20px;
  box-shadow: 0 1px 3px rgba(0, 0, 0, 0.03);
}
.card-title-bar {
  display: flex;
  align-items: center;
  justify-content: space-between;
  margin-bottom: 14px;
  gap: 8px;
}
.section-title {
  margin: 0;
  font-size: 15px;
  font-weight: 700;
  color: #1e293b;
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 8px;
  padding-left: 10px;
  border-left: 3px solid #008b4b;
}
.section-title small {
  font-size: 12px;
  color: #64748b;
  font-weight: 400;
}

/* 明细行卡片 */
.line-box {
  display: grid;
  grid-template-columns: minmax(0, 1fr) minmax(0, 1.5fr) minmax(0, 1.3fr);
  gap: 14px;
  border: 1px solid #e2e8f0;
  border-radius: 8px;
  padding: 14px;
  margin-bottom: 12px;
  background: #ffffff;
  transition: all 0.2s;
}
.line-box > div {
  min-width: 0;
  box-sizing: border-box;
  overflow-wrap: anywhere;
}
.custom-requirement p {
  margin: 6px 0;
  color: #92400e;
  white-space: pre-wrap;
  line-height: 1.5;
}
.custom-fulfillment-choice {
  display: flex;
  flex-wrap: wrap;
  gap: 10px;
  margin: 8px 0;
}
.custom-fulfillment-choice .el-radio {
  display: flex;
  align-items: center;
  max-width: 100%;
  margin-right: 0;
  white-space: normal;
  line-height: 1.5;
}
.custom-fulfillment-choice ::v-deep .el-radio__input.is-checked .el-radio__inner {
  background: #008b4b;
  border-color: #008b4b;
}
.custom-fulfillment-choice ::v-deep .el-radio__input.is-checked + .el-radio__label {
  color: #008b4b;
}
.custom-fulfillment-choice ::v-deep .el-radio__inner:hover {
  border-color: #008b4b;
}
.custom-fulfillment-choice ::v-deep .el-radio:focus:not(.is-focus):not(:active):not(.is-disabled) .el-radio__inner {
  box-shadow: 0 0 2px 2px #bbf7d0;
}
.line-box:hover {
  border-color: #cbd5e1;
}
.line-box.is-svc {
  background: #f8fafc;
}
.line-box.is-blocked {
  border-color: #fecaca;
  background: #fef2f2;
}

.line-prod-col .prod-title {
  font-size: 14px;
  color: #0f172a;
}
.prod-meta {
  font-size: 12px;
  margin-top: 3px;
}
.line-pricing {
  display: grid;
  gap: 3px;
  margin-top: 8px;
  color: #64748b;
  font-size: 12px;
  font-variant-numeric: tabular-nums;
}
.line-pricing span {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  gap: 2px 6px;
}
.line-pricing b {
  min-width: 0;
  margin-left: auto;
  color: #1e293b;
  text-align: right;
}
.prod-tags {
  display: flex;
  gap: 4px;
  flex-wrap: wrap;
  margin-top: 6px;
}

/* 芯片标签样式 */
.chip {
  display: inline-block;
  font-size: 11px;
  padding: 1px 7px;
  border-radius: 4px;
  font-weight: 600;
  line-height: 18px;
}
.chip-muted   { background: #f1f5f9; color: #64748b; }
.chip-green    { background: #f0fdf4; color: #008b4b; }
.chip-purple  { background: #faf5ff; color: #7e22ce; }
.chip-warning { background: #fffbeb; color: #b45309; }
.chip-ready   { background: #f0fdf4; color: #15803d; border: 1px solid #bbf7d0; }
.chip-missing { background: #fef2f2; color: #b91c1c; border: 1px solid #fecaca; }
.chip-step    { background: #f0fdf4; color: #008b4b; }
.chip-pack    { background: #ecfdf5; color: #059669; }

/* 路线流程 */
.line-route-col {
  display: flex;
  flex-direction: column;
  gap: 6px;
}
.route-flow {
  display: flex;
  align-items: center;
  gap: 6px;
  flex-wrap: wrap;
}
.flow-label {
  font-size: 11px;
  color: #64748b;
  width: 48px;
  flex-shrink: 0;
}
.flow-arrow {
  color: #94a3b8;
  font-size: 11px;
}
.readiness-flow {
  margin-top: 2px;
}
.readiness-flow .chip-adjusted {
  flex: none;
  background: #008b4b;
  color: #fff;
  white-space: nowrap;
}
.prod-confirm-page ::v-deep .bom-entry.el-button.is-plain {
  box-sizing: border-box;
  flex: none;
  padding: 7px 10px;
  border-color: #008b4b;
  background: #f0fdf4;
  color: #00763f;
  font-weight: 600;
  white-space: nowrap;
}
.prod-confirm-page ::v-deep .bom-entry.el-button.is-plain:hover,
.prod-confirm-page ::v-deep .bom-entry.el-button.is-plain:focus {
  border-color: #00763f;
  background: #00763f;
  color: #fff;
}
.prod-confirm-page ::v-deep .bom-entry.el-button.is-plain:active {
  border-color: #006334;
  background: #006334;
}
.route-tip {
  margin-top: 2px;
}

/* 数量分配单元格 */
.line-qty-col {
  display: flex;
  flex-direction: column;
  gap: 4px;
}
.qty-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(min(72px, 100%), 1fr));
  gap: 6px;
}
.qty-cell {
  background: #f8fafc;
  border: 1px solid #e2e8f0;
  border-radius: 6px;
  padding: 6px;
  text-align: center;
  font-size: 11px;
  color: #64748b;
  display: flex;
  flex-direction: column;
  gap: 4px;
}
.qty-cell-title {
  white-space: nowrap;
}
.qty-val {
  color: #0f172a;
  font-size: 14px;
}
.qty-cell .el-input-number {
  width: 100%;
}
.qty-cell ::v-deep .el-input__inner {
  text-align: center;
  font-weight: 600;
  padding: 0 4px;
}
.avail-stock-text {
  font-size: 11px;
  color: #64748b;
  margin-top: 4px;
}
.avail-stock-text b {
  color: #008b4b;
}
.result-badge {
  font-size: 12px;
  line-height: 1.6;
  margin-top: 4px;
}
.adjusted-tip {
  margin-top: 2px;
}
.svc-status-box {
  display: flex;
  align-items: center;
  gap: 6px;
  min-height: 40px;
}

/* 调整原因与说明 */
.operation-notes {
  grid-column: 1 / -1;
  min-width: 0;
  box-sizing: border-box;
  padding: 10px 12px;
  border: 1px solid #e2e8f0;
  border-radius: 8px;
  background: #fcfcfd;
}
.operation-notes-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  flex-wrap: wrap;
  font-size: 13px;
}
.operation-notes-head .el-button--text {
  color: #008b4b;
}
.operation-note-row {
  display: grid;
  grid-template-columns: 70px minmax(0, 1fr);
  align-items: start;
  gap: 10px;
  margin-top: 8px;
  font-size: 12px;
}
.operation-notes * {
  min-width: 0;
  box-sizing: border-box;
}
.operation-note-row > span {
  padding-top: 6px;
  text-align: right;
  overflow-wrap: anywhere;
}
.operation-note-tip {
  margin: 8px 0 0;
  font-size: 12px;
  color: #94a3b8;
}
.adjust-reason-box {
  display: flex;
  flex-direction: column;
  gap: 6px;
  margin: 10px 0;
}
.req-star {
  color: #ef4444;
  font-style: normal;
}
.note-box {
  background: #f0fdf4;
  border: 1px solid #bbf7d0;
  border-radius: 6px;
  padding: 8px 12px;
  font-size: 12px;
  color: #00763f;
}

/* 侧边汇总 */
.summary-item {
  display: flex;
  justify-content: space-between;
  align-items: center;
  padding: 10px 0;
  border-bottom: 1px solid #f1f5f9;
  font-size: 13px;
}
.summary-item:last-child {
  border-bottom: 0;
}
.sum-number {
  font-size: 18px;
}
.sum-number small {
  font-size: 12px;
  font-weight: 400;
}

/* 规则列表 */
.rule-bullets {
  margin: 0;
  padding-left: 18px;
  color: #475569;
  font-size: 12px;
  line-height: 2;
}

/* 工单列表 */
.wo-item {
  display: grid;
  grid-template-columns: fit-content(50%) minmax(0, 1fr) auto;
  min-width: 0;
  overflow-wrap: anywhere;
  gap: 8px;
  align-items: center;
  padding: 7px 0;
  border-bottom: 1px solid #f1f5f9;
  font-size: 12px;
}

/* 风险提醒 */
.attention-item {
  overflow-wrap: anywhere;
  padding: 6px 0;
  border-bottom: 1px solid #f1f5f9;
  font-size: 12px;
  line-height: 1.5;
}
.attention-item:last-child {
  border-bottom: 0;
}

/* 通用文字与链接颜色 */
.text-main { color: #0f172a !important; }
.text-secondary { color: #475569 !important; }
.text-muted { color: #64748b !important; }
.text-success { color: #008b4b !important; }
.text-warning { color: #f59e0b !important; }
.text-danger { color: #ef4444 !important; }
.font-medium { font-weight: 500 !important; }
.action-link-theme {
  color: #008b4b;
  cursor: pointer;
  text-decoration: none;
}
.action-link-theme:hover {
  color: #00763f;
  text-decoration: underline;
}

@media (min-width: 1181px) and (max-width: 1600px) {
  .line-box {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
  .line-qty-col {
    grid-column: 1 / -1;
  }
  .qty-grid-four {
    grid-template-columns: repeat(4, minmax(0, 1fr));
  }
}
@media (max-width: 1180px) {
  .layout-grid { grid-template-columns: minmax(0, 1fr); }
  .line-box { grid-template-columns: repeat(2, minmax(0, 1fr)); }
  .line-qty-col { grid-column: 1 / -1; }
}
@media (max-width: 767px) {
  .line-box { grid-template-columns: minmax(0, 1fr); }
  .page-head { padding: 12px 14px; }
  .title-row { flex-direction: column; align-items: flex-start; }
}
</style>
