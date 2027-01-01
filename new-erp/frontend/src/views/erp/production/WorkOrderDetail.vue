<template>
  <div class="work-order-detail-page" v-loading="loading">
    <template v-if="wo">
      <cancellation-dispositions v-if="$can('production.work_order.view') || $can('production.work_order.edit')" :work-order-id="wo.id" @changed="load" />
      <section v-if="pendingChange" class="pending-change" role="status">
        <i class="el-icon-warning" aria-hidden="true" />
        <div class="pending-change-body">
          <div class="pending-change-row">
            <strong>{{ pendingChange.headline }}</strong>
            <span class="pending-change-pill pending-change-no">{{ pendingChange.candidate_no }}</span>
            <span v-if="pendingChangeSubmission" class="pending-change-submission">{{ pendingChangeSubmission }} 提交</span>
          </div>
          <div class="pending-change-row">
            <span v-for="label in pendingChange.summary_items" :key="label" class="pending-change-pill">{{ label }}</span>
          </div>
          <p>{{ pendingChange.tip }}</p>
        </div>
      </section>
      <!-- 页面全局头部卡片 -->
      <header class="page-head">
        <div class="head-left">
          <el-button
            size="small"
            icon="el-icon-back"
            class="btn-back"
            @click="$router.push('/production/work-orders')"
          >
            返回工单列表
          </el-button>
          <span class="head-icon"><i class="el-icon-s-order" /></span>
          <div class="head-title-wrap">
            <div class="title-row">
              <h1 class="page-title">生产工单详情</h1>
              <span class="code-mono sku-code-tag">
                <i class="el-icon-postcard" />
                {{ wo.work_order_no }}
              </span>
              <el-tag size="small" :type="unitStatusType(wo.status)" effect="plain">
                {{ wo.status_label || wo.status }}
              </el-tag>
              <el-tag v-if="wo.pending_receipt_qty > 0" size="small" type="warning" effect="plain" class="lk-text" @click.native="$router.push({ path: '/inventory/inbound-confirmations', query: { kind: 'mfg_receipt', keyword: wo.work_order_no } })">待仓库确认 {{ qty(wo.pending_receipt_qty) }} {{ wo.unit_name || '台' }} · 查看申请</el-tag>
              <el-tag v-if="showProductionPriority(wo)" size="small" :type="priorityTagType(wo.priority || 2)" effect="dark" class="urgent-tag">
                {{ priorityText(wo) }}
              </el-tag>
            </div>
            <div class="head-sub-row">
              <span class="source-crumb-tag">
                <template v-if="wo.source_type === 'sales_order'">
                  <i class="el-icon-tickets text-success" />
                  关联销售订单：<b class="code-mono" :class="{ 'lk-text': $can('sales_order.view') }" @click="openOrder">{{ wo.sales_order_no }}</b>
                  <template v-if="wo.sales_order_line_no">（第 {{ wo.sales_order_line_no }} 行）</template>
                  · {{ wo.customer_name }}
                </template>
                <template v-else-if="wo.source_type === 'work_order'">
                  <i class="el-icon-box text-muted" />
                  需求来源：{{ wo.rework_of_work_order_id ? '返工（上级工单退回的不良件）' : '自制半成品' }}
                  <template v-if="wo.rework_of_work_order_id">
                    · 原半成品工单 <b class="code-mono lk-text" @click="openWorkOrder(wo.rework_of_work_order_id)">{{ wo.rework_of_work_order_no }}</b>
                  </template>
                  <template v-if="wo.parent_work_order">
                    · 隶属主单 <b class="code-mono lk-text" @click="openWorkOrder(wo.parent_work_order.id)">{{ wo.parent_work_order.work_order_no }}</b>
                  </template>
                </template>
                <template v-else>
                  <i class="el-icon-box text-muted" />
                  需求来源：备货生产 · <work-order-stock-reason :order="wo" />
                </template>
              </span>
            </div>
          </div>
        </div>

        <div class="head-actions">
          <el-button
            size="small"
            icon="el-icon-refresh"
            class="btn-refresh"
            :loading="loading"
            :disabled="drawingBusy"
            @click="load"
          >
            刷新
          </el-button>
          <el-button
            v-if="wo.work_order_no && ($can('production.performance_stats') || $can('production.performance.manage'))"
            size="small"
            icon="el-icon-money"
            class="btn-refresh"
            @click="$router.push({ path: '/production/performance/orders', query: { wo: wo.work_order_no } })"
          >
            产出去向与工时
          </el-button>
          <el-button
            v-if="wo.status === 'planned' && (!wo.tech || wo.tech.status !== 'pending') && $can('production.work_order.publish')"
            size="small"
            type="success"
            icon="el-icon-check"
            class="btn-theme-create"
            :loading="saving"
            @click="release"
          >
            下达工单
          </el-button>
          <el-button
            v-if="canAdjust && $can('production.work_order.edit')"
            size="small"
            icon="el-icon-edit"
            class="btn-action-light"
            @click="openAdjust"
          >
            调整计划
          </el-button>
          <el-button
            v-if="['released', 'in_progress'].includes(wo.status) && $can('production.work_order.edit')"
            size="small"
            type="warning"
            plain
            icon="el-icon-video-pause"
            class="btn-action-light"
            :loading="saving"
            @click="pause"
          >
            暂停生产
          </el-button>
          <el-button
            v-if="wo.status === 'paused' && $can('production.work_order.edit')"
            size="small"
            type="success"
            icon="el-icon-video-play"
            class="btn-theme-create"
            :loading="saving"
            @click="resume"
          >
            恢复生产
          </el-button>
          <el-button
            v-if="canCancel && $can('production.work_order.cancel')"
            size="small"
            type="danger"
            plain
            icon="el-icon-close"
            class="btn-action-light"
            :loading="saving"
            @click="cancel"
          >
            取消工单
          </el-button>
        </div>
      </header>
      <el-alert v-for="(blocker, index) in wo.completion_blockers || []" :key="'completion-' + index" :title="blocker.text" type="warning" :closable="false" show-icon />

      <!-- 双栏响应式主体工作区：左侧文字介绍，右侧进度与执行看板 -->
      <section class="content-grid">
        <!-- 左侧文字介绍栏：工单基础信息、业务需求、工艺图纸、异常告警、材料成本与流转日志 -->
        <aside class="side-column">
          <!-- 卡片 A：工单基础信息 -->
          <section class="detail-card">
            <div class="card-header">
              <div class="header-title">
                <i class="el-icon-info" />
                <h2>工单基础信息</h2>
              </div>
            </div>

            <div class="product-highlight-box">
              <strong class="product-title" :title="productName">{{ productName }}</strong>
              <span class="qty-pill code-mono">{{ qty(wo.planned_qty) }} {{ wo.unit_name || '台' }}</span>
            </div>

            <div class="spec-kv-list">
              <div class="spec-kv-row">
                <span class="kv-label">规格型号 / SKU</span>
                <span class="kv-val" :title="workOrderSpecText">
                  <span>{{ workOrderSpecText }}</span>
                  <span v-if="wo.sku_code" class="code-mono text-muted ml-1">({{ wo.sku_code }})</span>
                </span>
              </div>
              <div class="spec-kv-row">
                <span class="kv-label">工艺路线</span>
                <span class="kv-val" :title="wo.routing ? `${wo.routing.routing_name} V${wo.routing.version}` : '未配置工艺路线'">
                  {{ wo.routing ? `${wo.routing.routing_name} V${wo.routing.version}` : '未配置工艺路线' }}
                </span>
              </div>
              <div class="spec-kv-row">
                <span class="kv-label">制造 BOM</span>
                <span class="kv-val bom-value" :class="{ 'text-muted': !hasBom }">
                  <el-tag v-if="wo.bom_type === 'temporary' || (wo.bom && wo.bom.bom_type === 'temporary')" size="mini" type="success" effect="plain">临时 BOM</el-tag>
                  <span>{{ workOrderBomText }}</span>
                </span>
              </div>
              <div class="spec-kv-row">
                <span class="kv-label">生产负责人</span>
                <span class="kv-val">{{ wo.owner_name || '未指定' }}</span>
              </div>
              <div class="spec-kv-row">
                <span class="kv-label">目标入库仓</span>
                <span class="kv-val">{{ wo.warehouse_name || '物料默认仓库' }}</span>
              </div>
            </div>
          </section>

          <!-- 卡片 B：业务需求与单据关联 -->
          <section class="detail-card">
            <div class="card-header">
              <div class="header-title">
                <i class="el-icon-tickets" />
                <h2>业务需求与单据关联</h2>
              </div>
            </div>

            <div class="spec-kv-list">
              <template v-if="wo.sales_order">
                <div class="spec-kv-row">
                  <span class="kv-label">销售订单号</span>
                  <span class="kv-val code-mono" :class="{ 'lk-text': $can('sales_order.view') }" @click="openOrder">
                    {{ wo.sales_order.sales_order_no }}
                  </span>
                </div>
                <div class="spec-kv-row">
                  <span class="kv-label">采购客户</span>
                  <span class="kv-val font-medium">{{ wo.sales_order.customer_name }}</span>
                </div>
                <div v-if="wo.sales_order.order_qty !== null" class="spec-kv-row">
                  <span class="kv-label">订单行订购数</span>
                  <span class="kv-val code-mono font-medium">
                    {{ qty(wo.sales_order.order_qty) }} {{ wo.sales_order.unit_name || '' }}
                    <span v-if="wo.sales_order.inventory_qty" class="text-muted font-normal ml-1">
                      （占用库存 {{ qty(wo.sales_order.inventory_qty) }}）
                    </span>
                  </span>
                </div>
                <div class="spec-kv-row">
                  <span class="kv-label">约定交付日期</span>
                  <span class="kv-val code-mono">{{ wo.sales_order.required_delivery_date || '—' }}</span>
                </div>
                <div v-if="wo.is_custom || wo.special_requirement" class="spec-kv-row">
                  <span class="kv-label">{{ wo.is_custom ? '定制要求' : '特殊要求' }}</span>
                  <span class="kv-val">{{ wo.special_requirement || customDescription || '未填写定制说明' }}</span>
                </div>
                <div v-if="customDescription && wo.special_requirement && !wo.special_requirement.includes(customDescription)" class="spec-kv-row">
                  <span class="kv-label">销售定制说明</span>
                  <span class="kv-val">{{ customDescription }}</span>
                </div>
                <template v-if="wo.sales_order.funding">
                  <div class="spec-kv-row">
                    <span class="kv-label">收付款政策</span>
                    <span class="kv-val">{{ wo.sales_order.funding.policy_name || '未配置' }}</span>
                  </div>
                  <div v-if="wo.sales_order.funding.net_received_amount !== undefined" class="spec-kv-row">
                    <span class="kv-label">已收金额</span>
                    <span class="kv-val code-mono">{{ money(wo.sales_order.funding.net_received_amount) }}</span>
                  </div>
                </template>
              </template>

              <template v-else>
                <div v-if="wo.source_type === 'stock'" class="spec-kv-row">
                  <span class="kv-label">备货原因</span>
                  <span class="kv-val font-medium"><work-order-stock-reason :order="wo" /></span>
                </div>
                <div class="spec-kv-row">
                  <span class="kv-label">计划开工日期</span>
                  <span class="kv-val code-mono">{{ wo.planned_start_date || '—' }}</span>
                </div>
                <div class="spec-kv-row">
                  <span class="kv-label">计划完工日期</span>
                  <span class="kv-val code-mono">{{ wo.planned_finish_date || '—' }}</span>
                </div>
              </template>

              <template v-if="wo.order_info">
                <div v-if="wo.order_info.changed && wo.order_info.changed.length" class="spec-kv-row">
                  <span class="kv-label text-danger">销售已修改</span>
                  <div class="kv-val text-danger">
                    <div v-for="(c, idx) in wo.order_info.changed" :key="c.key || `${c.field}-${idx}`">
                      {{ c.label }}：{{ c.before }} → <b>{{ c.after }}</b>
                      <small v-if="c.applied_at" class="change-time">{{ c.applied_at.slice(5, 16).replace('T', ' ') }}</small>
                    </div>
                  </div>
                </div>
                <div v-if="!wo.sales_order" class="spec-kv-row">
                  <span class="kv-label">所属订单</span>
                  <span class="kv-val code-mono">{{ wo.order_info.sales_order_no }} · {{ wo.order_info.customer_name || '—' }}</span>
                </div>
                <div class="spec-kv-row">
                  <span class="kv-label">销售员</span>
                  <span class="kv-val font-medium">{{ wo.order_info.salesperson_name || '—' }}</span>
                </div>
                <div class="spec-kv-row">
                  <span class="kv-label">联系人 / 电话</span>
                  <span class="kv-val">{{ wo.order_info.contact_name || '—' }} <span class="code-mono">{{ wo.order_info.contact_phone || '' }}</span></span>
                </div>
                <div v-if="wo.order_info.address" class="spec-kv-row">
                  <span class="kv-label">收货地址</span>
                  <span class="kv-val">{{ wo.order_info.address }}</span>
                </div>
                <div v-if="wo.order_info.order_remark" class="spec-kv-row">
                  <span class="kv-label">订单备注</span>
                  <span class="kv-val font-medium">{{ wo.order_info.order_remark }}</span>
                </div>
                <div v-if="wo.order_info.line_remark" class="spec-kv-row">
                  <span class="kv-label">本行备注</span>
                  <span class="kv-val font-medium">{{ wo.order_info.line_remark }}</span>
                </div>
                <div v-if="wo.order_info.customer_remark" class="spec-kv-row">
                  <span class="kv-label">客户备注</span>
                  <span class="kv-val">{{ wo.order_info.customer_remark }}</span>
                </div>
                <div v-if="wo.order_info.logistics_requirement" class="spec-kv-row">
                  <span class="kv-label">物流要求</span>
                  <span class="kv-val">{{ wo.order_info.logistics_requirement }}</span>
                </div>
              </template>
              <div v-for="r in (wo.shipment_repairs || [])" :key="'sr' + r.id" class="spec-kv-row">
                <span class="kv-label" :class="{ 'text-danger': r.state !== 'returned' }">发货返修</span>
                <span class="kv-val">
                  <div v-if="r.stage_name || r.operation_name">{{ [r.stage_name, r.operation_name].filter(Boolean).join(' · ') }}</div>
                  <span class="code-mono">{{ r.serial_no }}</span> · {{ r.state_label }}
                  <div class="text-muted" style="font-size: 12px;">{{ r.shipment_no }} · {{ r.created_at }} · {{ r.reason }}</div>
                </span>
              </div>

              <div v-if="wo.remark" class="spec-kv-row">
                <span class="kv-label">制令备注</span>
                <span class="kv-val">{{ wo.remark }}</span>
              </div>
              <div class="spec-kv-row">
                <span class="kv-label">制令创建</span>
                <span class="kv-val text-muted">
                  {{ wo.created_by_name || '系统自动' }} · {{ shortDate(wo.created_at) }}
                </span>
              </div>
            </div>
          </section>

          <section :key="'drawings-' + wo.id" class="detail-card order-drawings" v-loading="drawingBusy">
            <div class="card-header">
              <div class="header-title">
                <i class="el-icon-picture-outline" />
                <h2>加工图纸</h2>
              </div>
              <work-order-drawing-files
                v-if="canManageDrawings" compact :disabled="saving"
                @input="uploadDrawings($event)"
              />
            </div>
            <p v-if="wo.source_type === 'work_order'" class="drawing-note">图纸将同步显示在车间看板与小程序对应工序的任务页</p>
            <div v-if="!orderDrawings.length && !salesFiles.length && !(wo.technical_drawings && wo.technical_drawings.length)" class="drawing-empty">暂无工单图纸或销售技术附件</div>
            <div v-for="file in salesFiles" :key="file.id" class="order-drawing">
              <div class="drawing-info">
                <button type="button" class="action-link-theme" @click="openDrawing($event, file)">
                  <i class="el-icon-paperclip" /> {{ file.name }}
                </button>
                <span class="drawing-meta">{{ file.source }}{{ file.version ? ' · V' + file.version : '' }}</span>
              </div>
            </div>
            <div v-for="drawing in orderDrawings" :key="drawing.id" class="order-drawing">
              <div class="drawing-info">
                <button
                  type="button"
                  class="action-link-theme"
                  @click="openDrawing($event, drawing)"
                >
                  <i class="el-icon-document" />
                  {{ drawing.drawing_name || drawing.original_name }} V{{ drawing.version_no }}
                </button>
                <span v-if="drawing.technical_drawing" class="drawing-meta">
                  技术图 {{ drawing.technical_drawing.drawing_no }} V{{ drawing.technical_drawing.version_no }}
                </span>
                <span class="drawing-meta">{{ drawing.uploaded_by || '—' }} · {{ drawing.uploaded_at || '—' }}</span>
              </div>
              <div class="drawing-actions">
                <a v-if="!drawing.technical_drawing && drawing.url" class="action-link-theme" :href="drawing.url" :download="drawing.original_name">下载</a>
                <work-order-drawing-files
                  v-if="canManageDrawings" compact replace :disabled="saving"
                  @input="uploadDrawings($event, drawing.id)"
                />
                <el-button v-if="canDeleteDrawings" size="mini" type="text" class="delete-drawing" :disabled="saving" @click="deleteDrawing(drawing)">删除</el-button>
              </div>
            </div>
          </section>

          <!-- 工单直属图纸已在上方列出，此处保留额外的定制技术资料。 -->
          <section v-if="wo.tech" class="detail-card">
            <div class="card-header">
              <div class="header-title">
                <i class="el-icon-picture-outline" />
                <h2>定制工艺与要求</h2>
              </div>
              <el-tag size="mini" :type="wo.tech.status === 'pending' ? 'warning' : 'success'" effect="plain">
                {{ wo.tech.status_label || wo.tech.status }}
              </el-tag>
            </div>

            <div class="spec-kv-list">
              <div class="spec-kv-row">
                <span class="kv-label">工艺负责人</span>
                <span class="kv-val font-medium">{{ wo.tech.tech_owner_name || '待工艺认领' }}</span>
              </div>
              <div v-if="wo.tech.released_at" class="spec-kv-row">
                <span class="kv-label">工艺图纸下发时间</span>
                <span class="kv-val code-mono">{{ wo.tech.released_at.slice(5, 16) }}</span>
              </div>
              <div v-if="wo.tech.drawings_updated_at" class="alert-notice-box">
                <i class="el-icon-warning text-warning" />
                <span>下发后图纸已更新（{{ wo.tech.drawings_updated_at.slice(5, 16) }}），车间报工终端将提示图纸已更新。</span>
              </div>
              <div v-if="additionalTechDrawings.length" class="spec-kv-row">
                <span class="kv-label">设计图纸附件</span>
                <span class="kv-val">
                  <button
                    v-for="g in additionalTechDrawings"
                    :key="g.id"
                    type="button"
                    class="table-link drawing-link code-mono"
                    @click="openDrawing($event, g)"
                  >
                    <i class="el-icon-document" /> {{ g.technical_drawing ? g.technical_drawing.drawing_no + ' · ' : '' }}{{ g.drawing_name }} V{{ g.technical_drawing ? g.technical_drawing.version_no : g.version_no }}
                  </button>
                </span>
              </div>
              <div v-if="$can(['production.tech', 'production.tech.manage'])" class="spec-kv-row">
                <span class="kv-label">工艺工作台</span>
                <span class="kv-val">
                  <a class="action-link-theme" @click="$router.push({ path: `/production/tech/${wo.id}`, query: { from: 'work-order' } })">前往定制工艺中心 →</a>
                </span>
              </div>
            </div>
          </section>

          <!-- 卡片 D：异常告警与关注事项 -->
          <section class="detail-card">
            <div class="card-header">
              <div class="header-title">
                <i class="el-icon-warning-outline" />
                <h2>异常告警与关注事项</h2>
              </div>
              <el-tag size="mini" :type="wo.attention && wo.attention.length ? 'danger' : 'success'" effect="plain">
                {{ wo.attention && wo.attention.length ? `待处置 ${wo.attention.length} 项` : '正常' }}
              </el-tag>
            </div>

            <div v-if="!wo.attention || !wo.attention.length" class="normal-status-box">
              <i class="el-icon-circle-check text-success" />
              <div class="normal-status-content">
                <strong>制程状态运行正常</strong>
                <p>当前无物料缺料预警、生产暂停或交期延误事项。</p>
              </div>
            </div>

            <div v-else class="attention-list">
              <div
                v-for="(a, i) in wo.attention"
                :key="i"
                class="attention-item"
                :class="a.type === 'danger' ? 'att-danger' : 'att-warning'"
              >
                <div class="att-head">
                  <i :class="a.type === 'danger' ? 'el-icon-error' : 'el-icon-warning'" />
                  <strong>{{ a.title }}</strong>
                </div>
                <p class="att-text">{{ a.text }}</p>
              </div>
            </div>
            <div v-if="wo.scrap_settle_allowed && $can('production.scrap.approve')" class="more-expand-bar">
              <el-button size="mini" type="warning" plain :loading="saving" @click="settleScrap">确认报废设备已处理，结束工单</el-button>
            </div>
          </section>

          <!-- 卡片 E：材料成本归集与定额 -->
          <section class="detail-card">
            <div class="card-header">
              <div class="header-title">
                <i class="el-icon-wallet" />
                <h2>{{ hasActualMaterialCost ? '材料成本归集与定额' : '材料成本预算与定额' }}</h2>
              </div>
              <el-tag size="mini" type="info" effect="plain">{{ hasActualMaterialCost ? (wo.material_cost_collection_complete ? '实际归集 · 未结算' : '部分归集 · 未结算') : '暂估预算 · 未结算' }}</el-tag>
            </div>

            <template v-if="$can('inventory.amount.view') && materialCostPerUnit !== null && materialCostPerUnit !== undefined">
              <div class="cost-stat-box">
                <span class="cost-lbl">{{ hasActualMaterialCost ? '每台已归集材料成本' : '每台材料暂估成本' }}</span>
                <div class="cost-num font-mono text-success">{{ money(materialCostPerUnit) }}</div>
                <div class="cost-total-sub text-muted">{{ hasActualMaterialCost ? '工单已归集材料' : '工单总材料暂估' }}：{{ money(materialCostTotal) }}</div>
              </div>
              <div class="spec-kv-row">
                <span class="kv-label">标准工时</span>
                <span class="kv-val code-mono font-medium">{{ standardMinutesText(wo.standard_minutes_per_unit) }}</span>
              </div>
              <p class="cost-footnote text-muted">
                {{ hasActualMaterialCost ? (wo.material_cost_collection_complete ? '依据正式收料金额与已结算开料净耗汇总；人工、外协及后到费用仍待制造结算。' : '仅汇总已发生的收料与已结算开料净耗，按计划数量折算每台；其余材料及制造费用仍待归集和结算。') : '按现存加权平均成本或物料标准成本、最近采购价估算；实际材料按正式用料归集，人工及其他费用待制造结算。' }}
              </p>
            </template>
            <div v-else class="text-muted p-2">
              当前账号无权查看成本金额数据。标准工时：{{ standardMinutesText(wo.standard_minutes_per_unit) }}。
            </div>
          </section>

          <!-- 卡片 F：操作与流转日志 -->
          <section class="detail-card">
            <div class="card-header">
              <div class="header-title">
                <i class="el-icon-document-copy" />
                <h2>工单操作流转日志</h2>
              </div>
              <span class="header-desc-hint">最近 {{ wo.logs ? wo.logs.slice(0, 8).length : 0 }} 条</span>
            </div>

            <div v-if="!wo.logs || !wo.logs.length" class="text-muted p-2">暂无操作日志记录</div>
            <div v-else class="logs-timeline-list">
              <div v-for="log in wo.logs.slice(0, 8)" :key="log.id" class="log-timeline-row">
                <span class="log-date code-mono text-muted">{{ shortDate(log.created_at) }}</span>
                <div class="log-body">
                  <span class="log-operator font-medium">{{ log.operator_name || '系统自动' }}</span>
                  <span class="log-content">{{ log.content }}</span>
                </div>
              </div>
            </div>
          </section>
        </aside>

        <!-- 右侧主看板列：生命周期进度条与三大核心制程/齐套看板 -->
        <div class="main-column">
          <!-- 顶部紧凑卡片：生命周期状态演进与交期进度 -->
          <section class="detail-card overview-master-card">
            <div class="schedule-stepper-row">
              <div class="stepper-wrap">
                <div class="stepper-title">生命周期状态演进</div>
                <div class="stepper-flow">
                  <div
                    v-for="(s, i) in steps"
                    :key="s.value"
                    class="step-node"
                    :class="{
                      'step-active': s.value === stepValue,
                      'step-completed': i < stepIndex
                    }"
                  >
                    <div class="node-circle font-mono">
                      <i v-if="i < stepIndex" class="el-icon-check" />
                      <span v-else>{{ i + 1 }}</span>
                    </div>
                    <span class="node-label">{{ s.label }}</span>
                    <div v-if="i < steps.length - 1" class="node-divider" />
                  </div>
                </div>
              </div>

              <div class="due-summary-box">
                <div class="due-box-header">
                  <span class="due-box-label">计划完工交期进度</span>
                  <span v-if="dueDiff !== null" :class="['due-diff-tag', dueDiff >= 0 ? 'text-success' : 'text-danger font-medium']">
                    {{ dueDiff >= 0 ? `较约定交期提前 ${dueDiff} 天` : `较约定交期滞后 ${-dueDiff} 天` }}
                  </span>
                </div>
                <div class="due-main-date code-mono">
                  {{ wo.planned_finish_date || '未指定计划完工日' }}
                </div>
                <div class="schedule-progress-bar">
                  <div class="progress-fill" :style="{ width: barPercent + '%' }" />
                </div>
                <div class="schedule-milestones">
                  <span>计划开工：{{ shortDate(wo.planned_start_date) }}</span>
                  <span>当前基准：{{ shortDate(today) }}</span>
                  <span v-if="wo.required_date">合同交期：{{ shortDate(wo.required_date) }}</span>
                </div>
              </div>
            </div>
          </section>
          <!-- 卡片 1：整机序列号在制进度与工序过站看板 -->
          <section class="detail-card">
            <div class="card-header">
              <div class="header-title">
                <i class="el-icon-cpu" />
                <h2>整机序列号在制进度与过站看板</h2>
              </div>
              <div class="unit-status-counters">
                <span class="counter-pill pill-success">已入库 <b class="text-success">{{ unitCount('stored') }}</b></span>
                <span class="counter-pill">待入库 <b>{{ unitCount('completed') }}</b></span>
                <span v-if="wo.pending_receipt_qty > 0" class="counter-pill">待仓库确认 <b>{{ qty(wo.pending_receipt_qty) }}</b></span>
                <span class="counter-pill pill-primary">在制加工 <b class="text-primary">{{ unitCount('in_progress') }}</b></span>
                <span class="counter-pill pill-danger">质量返修 <b class="text-danger">{{ unitCount('rework') }}</b></span>
                <span class="counter-pill">待开工 <b>{{ unitCount('waiting') }}</b></span>
              </div>
            </div>

            <div v-if="!wo.units.length" class="empty-state-notice">
              <i class="el-icon-info" />
              <span>{{ wo.status === 'planned' ? '工单下达后将按设备自动生成整机序列号并开启逐台过站追溯' : '本工单未开启按设备追溯（计划数量非整数或超出逐台跟踪上限）' }}</span>
            </div>

            <div v-else class="unit-table-container">
              <table class="unit-matrix-table">
                <thead>
                  <tr class="table-group-header">
                    <th class="col-sn">产品序列号 (SN)</th>
                    <th v-for="group in matrixStages" :key="group.index" :colspan="group.operations.length"
                        :class="group.context === 'shipment' ? 'col-grp-ship' : 'col-grp-prod'">{{ group.name }}</th>
                  </tr>
                  <tr class="table-col-header">
                    <th class="col-sn-sub">序列号 / 状态 / 绑定部件</th>
                    <th v-for="op in matrixColumns" :key="op.id" class="op-th">
                      {{ op.operation_name }}
                      <small v-if="op.execution_context === 'shipment'" class="capability-note">{{ capabilitySummary(op) }}</small>
                    </th>
                  </tr>
                </thead>
                <tbody>
                  <tr v-for="u in visibleUnits" :key="u.id" class="unit-matrix-row">
                    <td class="unit-sn-cell">
                      <div class="sn-head-line">
                        <div class="sn-text code-mono" @click="openSerial(u.serial_no)">
                          <i class="el-icon-postcard text-success" />
                          {{ u.serial_no || ('第 ' + u.unit_no + ' 台') }}
                        </div>
                        <div class="unit-sub-status">
                          <el-tag v-if="u.disposition_status === 'stock'" size="mini" type="success">继续备货</el-tag>
                          <el-tag v-else-if="['pending', 'postponed', 'terminating'].includes(u.disposition_status)" size="mini" type="warning">订单变更待处理</el-tag>
                          <span :class="u.status === 'rework' ? 'text-danger font-medium' : 'text-muted'">
                            {{ u.status === 'rework' ? `返修第 ${u.rework_count || 1} 次` : u.status_label }}
                          </span>
                          <span v-if="u.current_operation_name && ['in_progress', 'rework'].includes(u.status)" class="cur-op-sub">
                            · {{ u.current_operation_name }}
                          </span>
                          <span v-if="u.rework_count && u.status !== 'rework'" class="rework-history-sub">
                            · 曾返修 {{ u.rework_count }} 次
                          </span>
                        </div>
                      </div>
                      <div v-if="u.components && u.components.length" class="unit-comp-tags">
                        <span v-for="c in u.components" :key="c.id" class="unit-comp-chip">
                          <span class="comp-chip-text">{{ c.component_item_name }} <b class="code-mono">{{ c.component_serial_no }}</b></span>
                          <el-button v-if="canSwap(u)" type="text" size="mini" class="comp-swap-btn" @click="openSwap(u, c)">互换</el-button>
                        </span>
                      </div>
                    </td>
                    <td v-for="op in matrixColumns" :key="op.id" class="matrix-cell-td">
                      <div v-if="op.productionIndex !== null" :class="['matrix-cell', cellState(u, op.productionIndex)]">
                        {{ cellText(u, op.productionIndex) }}
                      </div>
                      <div v-else class="matrix-cell cell-dash">
                        {{ u.status === 'stored' && op.execution_context === 'shipment' ? '随发货单执行' : '—' }}
                      </div>
                    </td>
                  </tr>
                </tbody>
              </table>

              <div v-if="wo.units.length > unitLimit" class="more-expand-bar">
                <el-button type="text" size="small" icon="el-icon-arrow-down" class="action-link-theme" @click="unitLimit = wo.units.length">
                  展开查看全部 {{ wo.units.length }} 台设备序列号
                </el-button>
              </div>
              <div v-if="(wo.unbound_components || []).length" class="unbound-comp-panel">
                <div class="unbound-panel-title">
                  <i class="el-icon-warning-outline text-danger" />
                  <span>待登记装机部件编号（{{ wo.unbound_components.length }} 项）</span>
                </div>
                <div class="unbound-chip-list">
                  <div v-for="c in wo.unbound_components" :key="c.serial_id" class="unbound-chip-item">
                    <span class="text-danger font-medium">待登记编号</span>
                    <span class="text-muted">{{ c.component_item_name }} <b class="code-mono">{{ c.serial_no }}</b>（{{ c.issue_no }}）</span>
                    <el-button v-if="canAssign" type="text" size="mini" @click="openAssign(c)">装到设备</el-button>
                  </div>
                </div>
              </div>
            </div>
          </section>

          <!-- 卡片 2：工序加工与作业工时实时看板 -->
          <section v-if="prodOps.length && wo.status !== 'planned'" class="detail-card">
            <div class="card-header">
              <div class="header-title">
                <i class="el-icon-time" />
                <h2>工序加工与作业工时实时看板</h2>
              </div>
              <span class="header-desc-hint">按过站报工实时汇总工时</span>
            </div>

            <div class="table-wrap">
              <el-table :data="prodOps" size="small" border class="ops-summary-table"
                :style="{ '--action-width': (canDispatch || canEditSupervisorNotes ? operationActionWidth : 0) + 'px' }">
                <el-table-column fixed="left" label="工序" width="126">
                  <template slot-scope="{ row }">
                    <small class="stage-name">{{ stageDisplayName(row) }}</small>
                    <span class="font-medium">{{ row.operation_name }}</span>
                    <el-tag size="mini" :type="opTagType(row)" effect="plain" class="op-status-tag">
                      {{ row.work_status_label || opStatus(row.status) }}
                    </el-tag>
                  </template>
                </el-table-column>
                <el-table-column label="在制 / 滞留" width="108" align="center">
                  <template slot-scope="{ row, column }">
                    <small class="operation-label">{{ column.label }}</small>
                    <span class="code-mono font-medium">{{ row.here_qty || 0 }} {{ wo.unit_name || '台' }}</span>
                    <span v-if="row.rework_qty" class="text-danger ml-1">· 返工 {{ row.rework_qty }}</span>
                  </template>
                </el-table-column>
                <el-table-column label="完工进度" width="116" align="center">
                  <template slot-scope="{ row, column }">
                    <small class="operation-label">{{ column.label }}</small>
                    <span class="code-mono font-medium text-success">{{ qty(row.completed_qty) }}</span>
                    <span class="code-mono text-muted"> / {{ qty(wo.planned_qty) }}</span>
                  </template>
                </el-table-column>
                <el-table-column prop="owner_name" label="工序负责人" width="110" align="center">
                  <template slot-scope="{ row, column }">
                    <small class="operation-label">{{ column.label }}</small>
                    <span v-if="dispatchLanes(row).includes('normal')">{{ row.owner_name || '待指派' }}</span>
                    <div v-if="row.rework_owner_name || dispatchLanes(row).includes('rework')" class="text-danger op-rework-owner">返工：{{ row.rework_owner_name || '待指派' }}</div>
                  </template>
                </el-table-column>
                <el-table-column label="作业人员 / 历史" min-width="200">
                  <template slot-scope="{ row, column }">
                    <small class="operation-label">{{ column.label }}</small>
                    <span v-if="row.timing_names && row.timing_names.length" class="text-primary font-medium">
                      <i class="el-icon-user" /> {{ row.timing_names.join('、') }}
                    </span>
                    <span v-else class="text-muted">—</span>
                    <div v-if="row.collaborator_names && row.collaborator_names.length">协同：{{ row.collaborator_names.join('、') }}</div>
                    <div v-for="(person, index) in (row.participant_history || [])" :key="index" class="text-muted">已退出：{{ person.name }}（{{ person.role === 'owner' ? '原接单人' : '原协同人' }}{{ person.lane === 'rework' ? ' · 返工' : '' }}），{{ person.labor_minutes }} 分钟</div>
                  </template>
                </el-table-column>
                <el-table-column label="累计投入工时" width="130" align="center">
                  <template slot-scope="{ row, column }">
                    <small class="operation-label">{{ column.label }}</small>
                    <span class="code-mono font-medium">{{ (row.normal_minutes != null ? row.normal_minutes : row.labor_minutes) ? hours(row.normal_minutes != null ? row.normal_minutes : row.labor_minutes) : '—' }}</span>
                    <div v-if="row.rework_minutes" class="text-danger op-rework-owner" title="返工工时单独记，不算提成">返工 {{ hours(row.rework_minutes) }}</div>
                  </template>
                </el-table-column>
                <el-table-column label="销售备注" min-width="180">
                  <template slot-scope="{ row, column }">
                    <small class="operation-label">{{ column.label }}</small>
                    <div class="operation-note-content">{{ row.sales_note && row.sales_note.content || '无' }}</div>
                  </template>
                </el-table-column>
                <el-table-column label="主管备注" min-width="180">
                  <template slot-scope="{ row, column }">
                    <small class="operation-label">{{ column.label }}</small>
                    <div class="operation-note-content">{{ row.supervisor_note && row.supervisor_note.content || '无' }}</div>
                  </template>
                </el-table-column>
                <el-table-column v-if="canDispatch || canEditSupervisorNotes" fixed="right" class-name="operation-actions-cell" label="操作" :width="operationActionWidth" align="center">
                  <template slot-scope="{ row }">
                    <div class="operation-note-actions">
                      <template v-if="canDispatch && row.status !== 'done'">
                        <a v-for="lane in dispatchLanes(row)" :key="lane" class="lk-text" @click="openDispatch(row, lane)">
                          {{ dispatchLabel(row, lane) }}
                        </a>
                      </template>
                      <el-button v-if="canEditSupervisorNotes && row.status !== 'done' && row.work_status !== 'done'" type="text" size="mini" icon="el-icon-edit" @click="openSupervisorNote(row)">主管备注</el-button>
                    </div>
                  </template>
                </el-table-column>
              </el-table>
            </div>
          </section>

          <!-- 卡片 3：工序物料齐套分析看板 -->
          <section class="detail-card">
            <div class="card-header">
              <div class="header-left-group">
                <div class="header-title">
                  <i class="el-icon-connection" />
                  <h2>工序物料齐套分析看板</h2>
                </div>
                <span class="header-desc-hint">按工艺路线将 BOM 分解至工序校验物料齐套；缺料提示预警</span>
              </div>
              <div class="card-header-actions">
                <work-order-cutting-panel :work-order="wo" @refresh="load" />
                <el-button
                  v-if="canPurchaseShortage"
                  size="mini"
                  type="warning"
                  plain
                  icon="el-icon-shopping-cart-full"
                  :disabled="saving"
                  @click="shortageDialog = true"
                >
                  缺料转采购
                </el-button>
              </div>
            </div>

            <div v-if="!wo.kitting.length || (!hasBom && !materialKittingOps.length)" class="empty-state-notice">
              <i class="el-icon-box" />
              <span>{{ hasBom ? '暂无工序物料齐套数据' : workOrderBomText }}</span>
            </div>

            <template v-else>
              <!-- 含领料需求工序卡片网格（内部采用紧凑表格对齐，让物料名称与数量紧邻易读） -->
              <div
                v-if="materialKittingOps.length"
                class="kitting-grid-wrap"
                :class="{ 'kitting-grid-single': materialKittingOps.length === 1 }"
              >
                <div
                  v-for="(k, idx) in materialKittingOps"
                  :key="k.operation_key"
                  class="kitting-op-card"
                  :class="{
                    'kitting-shortage': k.status === 'short',
                    'kitting-op-span-full': isFullSpanKittingCard(idx, k)
                  }"
                >
                  <div class="kitting-op-head">
                    <div class="kitting-op-title-group">
                      <span class="op-title font-medium">{{ kittingTitle(k) }}</span>
                      <el-tag
                        size="mini"
                        :type="k.status === 'short' ? 'danger' : (k.status === 'ready' ? 'success' : 'info')"
                        effect="plain"
                      >
                        {{ kitLabel(k) }}
                      </el-tag>
                      <span class="op-mat-count text-muted">共 {{ k.materials.length }} 项物料</span>
                    </div>
                    <div class="kitting-op-actions">
                      <el-button
                        v-if="canReceiveKit(k) && canReceiveMaterials"
                        type="text"
                        size="mini"
                        :disabled="saving"
                        @click="receiveMaterials(k)"
                      >
                        收料
                      </el-button>
                      <el-button
                        v-if="canReceiveKit(k) && canReceiveMaterials && $can('production.serial.assign')"
                        type="text"
                        size="mini"
                        :disabled="saving"
                        @click="openSerialReceive(k)"
                      >
                        指定编号收料
                      </el-button>
                      <el-button
                        v-if="canReturnMaterials && kitIssued(k)"
                        type="text"
                        size="mini"
                        :disabled="saving"
                        @click="openReturn(k)"
                      >
                        退料
                      </el-button>
                    </div>
                  </div>
                  <div class="materials-table-scroll">
                    <table class="kitting-mat-table">
                      <thead>
                        <tr>
                          <th class="col-mat-name">物料名称 / 规格型号</th>
                          <th class="col-mat-qty">齐套 / 需用数量</th>
                          <th class="col-mat-state">状态与提示</th>
                          <th class="col-mat-act">操作</th>
                        </tr>
                      </thead>
                      <tbody>
                        <tr
                          v-for="(m, mIdx) in k.materials"
                          :key="m.id || `${m.component_item_id}-${mIdx}`"
                          :class="{ 'row-shortage': m.participates_in_kitting && m.shortage_qty > 0 }"
                        >
                          <td class="col-mat-name" :title="`${m.component_item_name} ${materialSpecText(m)}`">
                            <div class="mat-name-wrap">
                              <span class="mat-name-text">{{ m.component_item_name }}</span>
                              <span v-if="m.component_item_code" class="mat-code-sub code-mono">{{ m.component_item_code }}</span>
                            </div>
                            <div v-if="materialSpecText(m)" class="mat-spec-sub">
                              <span class="mat-spec-tag">规格型号</span>
                              <span>{{ materialSpecText(m) }}</span>
                            </div>
                          </td>
                          <td class="col-mat-qty">
                            <span v-if="!m.participates_in_kitting" class="text-muted mat-auxiliary">辅料（免齐套）</span>
                            <span v-else class="mat-qty-badge code-mono" :class="m.shortage_qty > 0 ? 'qty-short' : 'qty-ok'">
                              {{ qty(m.covered_qty) }} / {{ qty(m.required_qty) }} {{ m.unit_name || '' }}
                            </span>
                            <div v-if="altQtyText(m.component_item_id, m.required_qty)" class="mat-alt-qty text-muted">{{ altQtyText(m.component_item_id, m.required_qty) }}</div>
                          </td>
                          <td class="col-mat-state">
                            <div class="material-sub-badges">
                              <span v-if="m.in_production_qty > 0" class="mat-sub-tag">在做 {{ qty(m.in_production_qty) }}</span>
                              <span v-if="m.held_qty > 0" class="mat-sub-tag" title="上级工单退回的不良件，入库冻结待处置或正在返工，不算缺口">退回待处置/返工 {{ qty(m.held_qty) }}</span>
                              <span v-if="queueHint(m)" class="text-danger mat-queue-hint">{{ queueHint(m) }}</span>
                              <span v-if="!(m.in_production_qty > 0) && !queueHint(m)" class="text-muted">
                                {{ !m.participates_in_kitting ? '—' : (m.shortage_qty > 0 ? `缺 ${qty(m.shortage_qty)} ${m.unit_name || ''}` : '已齐套') }}
                              </span>
                            </div>
                          </td>
                          <td class="col-mat-act">
                            <el-button
                              v-if="wo.can_create_semi_order && m.can_order"
                              type="text"
                              size="mini"
                              class="btn-make-semi"
                              :disabled="saving"
                              @click="makeSemi(m)"
                            >
                              开半成品工单
                            </el-button>
                            <span v-else class="text-muted">—</span>
                          </td>
                        </tr>
                      </tbody>
                    </table>
                  </div>
                </div>
              </div>

              <!-- 免领料工序紧凑汇总条 -->
              <div v-if="noMaterialKittingOps.length" class="no-mat-ops-bar">
                <span class="no-mat-bar-label">
                  <i class="el-icon-circle-check text-success" />
                  免领料工序（无需领料）：
                </span>
                <div class="no-mat-bar-tags">
                  <span v-for="k in noMaterialKittingOps" :key="k.operation_key" class="no-mat-op-pill">
                    <b>{{ kittingTitle(k) }}</b>
                    <span class="text-muted">· {{ kitLabel(k) }}</span>
                  </span>
                </div>
              </div>
            </template>

            <!-- 关联半成品工单、仓库配送、采购需求、退料记录分组面板 -->
            <div
              v-if="showSemiOrders || (wo.material_deliveries && wo.material_deliveries.length) || (wo.purchase_demands && wo.purchase_demands.length) || (wo.material_returns && wo.material_returns.length)"
              class="kitting-related-docs"
            >
              <div v-if="showSemiOrders" class="related-doc-block semi-orders">
                <div class="related-doc-head">
                  <span class="related-doc-title"><i class="el-icon-s-operation" /> 关联半成品工单（{{ childOrders.length }}）</span>
                  <el-button v-if="wo.can_create_semi_order" class="btn-theme-create" type="success" icon="el-icon-plus" size="mini" :disabled="saving" @click="makeSemi()">开半成品子工单</el-button>
                </div>
                <p v-if="!childOrders.length" class="semi-empty">暂无子工单。选择自制半成品并上传图纸，即可开单。</p>
                <div v-else class="related-doc-list">
                  <div v-for="c in childOrders" :key="c.id" class="related-doc-row">
                    <div class="related-doc-main">
                      <span class="mat-name">
                        {{ c.is_rework ? '返工工单' : '半成品工单' }} <b class="code-mono lk-text" @click="openWorkOrder(c.id)">{{ c.work_order_no }}</b> · {{ c.item_name }}
                        <span v-if="c.specification || c.item_spec" class="text-muted">（{{ c.specification || c.item_spec }}）</span>
                      </span>
                      <span v-if="c.is_rework" class="mat-qty-inline code-mono">返工完 {{ qty(c.completed_qty) }} / {{ qty(c.planned_qty) }} {{ c.unit_name || '' }}</span>
                      <span v-else class="mat-qty-inline code-mono">入库 {{ qty(c.stored_qty) }} / {{ qty(c.planned_qty) }} {{ c.unit_name || '' }}</span>
                    </div>
                    <div class="semi-tags">
                      <el-tag size="mini" :type="c.drawing_count ? 'success' : 'info'" effect="plain">图纸 {{ c.drawing_count || 0 }} 份</el-tag>
                      <el-tag size="mini" :type="!c.has_bom ? 'info' : c.bom_type === 'temporary' ? 'warning' : 'success'" effect="plain">
                        {{ !c.has_bom ? '无 BOM' : c.bom_type === 'temporary' ? '临时 BOM' : '标准 BOM' }}
                      </el-tag>
                      <el-tag size="mini" type="info" effect="plain">{{ c.status_label }}</el-tag>
                    </div>
                  </div>
                </div>
              </div>

              <div v-if="wo.material_deliveries && wo.material_deliveries.length" class="related-doc-block">
                <div class="related-doc-head">
                  <span class="related-doc-title"><i class="el-icon-truck" /> 仓库配送记录（{{ wo.material_deliveries.length }}）</span>
                </div>
                <div class="related-doc-list">
                  <div v-for="d in wo.material_deliveries" :key="'md-' + d.id" class="related-doc-row">
                    <div class="related-doc-main" :title="d.summary + (d.reject_reason ? '；拒收：' + d.reject_reason : '')">
                      <span class="mat-name">
                        仓库配送 <b class="code-mono">{{ d.delivery_no }}</b> · {{ d.operation_name }} · {{ d.summary }}
                      </span>
                    </div>
                    <div class="related-doc-right">
                      <span class="mat-qty code-mono">{{ d.status_label }}{{ d.reject_reason ? '（' + d.reject_reason + '）' : '' }}</span>
                      <template v-if="canReceiveDelivery(d)">
                        <el-button type="text" size="mini" :disabled="saving" @click="signDelivery(d)">签收</el-button>
                        <el-button type="text" size="mini" class="text-danger" :disabled="saving" @click="rejectDelivery(d)">拒收</el-button>
                      </template>
                    </div>
                  </div>
                </div>
              </div>

              <div v-if="wo.purchase_demands && wo.purchase_demands.length" class="related-doc-block">
                <div class="related-doc-head">
                  <span class="related-doc-title"><i class="el-icon-shopping-bag-1" /> 缺料采购需求（{{ wo.purchase_demands.length }}）</span>
                </div>
                <div class="related-doc-list">
                  <div v-for="d in wo.purchase_demands" :key="'pd-' + d.id" class="related-doc-row">
                    <div class="related-doc-main">
                      <span class="mat-name">
                        采购需求 <b class="code-mono" :class="{ 'lk-text': $can('purchase.request') }" @click="openPurchaseRequest(d)">{{ d.request_no }}</b> · {{ d.item_name }}
                      </span>
                      <span class="mat-qty-inline code-mono">数量 {{ qty(d.qty) }}</span>
                    </div>
                    <span class="mat-qty code-mono">{{ d.request_status_label }} · {{ d.created_by_name || '' }}</span>
                  </div>
                </div>
              </div>

              <div v-if="wo.material_returns && wo.material_returns.length" class="related-doc-block">
                <div class="related-doc-head">
                  <span class="related-doc-title"><i class="el-icon-refresh-left" /> 工序退料记录（{{ wo.material_returns.length }}）</span>
                </div>
                <div class="related-doc-list">
                  <div v-for="r in wo.material_returns" :key="'mrt-' + r.id" class="related-doc-row">
                    <div class="related-doc-main" :title="r.summary + (r.reason ? '；' + r.reason : '')">
                      <span class="mat-name">
                        退料 <b class="code-mono">{{ r.return_no }}</b> · {{ r.operation_name }} · {{ r.return_type_label }} · {{ r.summary }}
                      </span>
                    </div>
                    <div class="related-doc-right">
                      <span class="mat-qty code-mono">{{ r.status_label }} · {{ r.requested_by_name || '' }}{{ r.review_remark ? '（' + r.review_remark + '）' : '' }}</span>
                      <el-button v-if="r.status === 'pending' && canCancelReturn(r)" type="text" size="mini" :disabled="saving" @click="cancelReturn(r)">撤回</el-button>
                    </div>
                  </div>
                </div>
              </div>
            </div>
          </section>

          <section v-if="wo.technical_drawings && wo.technical_drawings.length" class="detail-card">
            <technical-drawing-source-panel :source="{type:'work_order',id:wo.id,version:wo.business_version}" :source-label="'工单 · ' + wo.work_order_no" />
          </section>

          <shortage-purchase-dialog :visible.sync="shortageDialog" :work-order-id="wo.id" :work-order-no="wo.work_order_no" @done="load" />
        </div>
      </section>
    </template>

    <!-- 调整工单对话框 (对齐主数据中心规范) -->
    <el-dialog
      title="调整生产工单参数"
      :visible.sync="adjust.visible"
      width="600px"
      custom-class="master-style-dialog work-order-detail-dialog"
      :close-on-click-modal="false"
    >
      <el-form label-position="top" size="small" class="adj-form">
        <el-form-item label="生产负责人">
          <production-person-select v-if="adjust.visible" ref="owner" v-model="adjust.owner_legacy_id" :initial-name="wo.owner_name" />
        </el-form-item>
        <el-form-item label="计划开工日期">
          <el-date-picker v-model="adjust.planned_start_date" type="date" value-format="yyyy-MM-dd" placeholder="选择计划开工日期" />
        </el-form-item>
        <el-form-item label="计划完工日期">
          <el-date-picker v-model="adjust.planned_finish_date" type="date" value-format="yyyy-MM-dd" placeholder="选择计划完工日期" />
        </el-form-item>
        <el-form-item label="优先级">
          <el-select v-model="adjust.priority" size="small" :disabled="priorityLocked" :title="priorityRule(adjust.priority).description">
            <el-option v-for="p in priorityOptions" :key="p.level" :value="p.level" :label="p.label" />
          </el-select>
          <div class="field-hint">{{ priorityRule(adjust.priority).description }}</div>
          <div v-if="priorityLocked" class="field-hint">订单工单跟着订单走，请销售负责人在订单上调整。</div>
        </el-form-item>
        <el-form-item v-if="wo && wo.source_type === 'stock' && wo.status === 'planned'" label="生产计划数量">
          <el-input-number v-model="adjust.planned_qty" :min="0.0001" :max="100000" controls-position="right" />
        </el-form-item>
        <template v-if="wo && !wo.started">
          <el-form-item label="制造 BOM（未开工前可调整更换）">
            <el-select v-model="adjust.bom_id" placeholder="选择适用的 BOM 版本">
              <el-option
                v-for="b in adjust.bomOptions"
                :key="b.id"
                :label="`${bomLabel(b.bom_name, b.bom_no, b.version)}${b.is_default ? '（默认）' : ''}`"
                :value="b.id"
              />
            </el-select>
            <div v-if="returnsToTech" class="field-hint text-warning" role="status">
              换版后工单将退回计划，原定制用料和工时提成将按新 BOM 重建，须由技术重新签认后下发车间。
            </div>
          </el-form-item>
          <el-form-item label="工艺路线（未开工前可调整更换）">
            <el-select v-model="adjust.routing_id" placeholder="选择工艺路线版本">
              <el-option
                v-for="r in adjust.routingOptions"
                :key="r.id"
                :label="`${r.routing_name} V${r.version}${r.is_default ? '（默认）' : ''}`"
                :value="r.id"
              />
            </el-select>
          </el-form-item>
        </template>
        <el-form-item label="工单调整备注" class="full">
          <el-input v-model="adjust.remark" type="textarea" :rows="3" maxlength="500" placeholder="填写本次参数调整的业务原因..." />
        </el-form-item>
      </el-form>
      <p v-if="wo && wo.source_type === 'sales_order'" class="dialog-hint text-muted">
        * 销售订单关联工单的生产数量与销售订单严格绑定，如需修改数量请先发起销售订单变更。
      </p>
      <span slot="footer">
        <el-button size="small" @click="adjust.visible = false">取消</el-button>
        <el-button size="small" type="success" class="btn-theme-create" :loading="saving" @click="saveAdjust">保存调整</el-button>
      </span>
    </el-dialog>

    <el-dialog
      title="选择设备 / 子件并收料"
      :visible.sync="serialReceive.visible"
      width="640px"
      custom-class="master-style-dialog work-order-detail-dialog"
      :close-on-click-modal="false"
    >
      <el-form label-position="top" size="small">
        <el-alert v-if="serialReceive.error" :title="serialReceive.error" type="error" :closable="false" />
        <el-form-item label="本次为哪些设备 / 子件领料">
          <el-button size="small" :disabled="serialReceive.loading || saving" @click="receiveUnitPicker=true">选择具体编号</el-button>
          <span class="text-muted">已选择 {{ serialReceive.unitRows.length }} 个</span>
          <div><el-tag v-for="unit in serialReceive.unitRows" :key="unit.id" size="small" style="margin:6px 6px 0 0">{{ unit.serial_no || ('第' + unit.unit_no + '个') }}</el-tag></div>
        </el-form-item>
        <el-form-item
          v-for="row in serialReceive.rows"
          :key="row.material_id"
          :label="`${row.component_item_name}${row.specification ? ' [' + row.specification + ']' : ''}（每台 ${qty(row.per_unit_qty)}，未收 ${qty(row.remaining_qty)} ${row.unit_name || ''}）`"
        >
          <el-select v-model="serialReceive.picked[row.material_id]" multiple filterable placeholder="按装配顺序选择编号，不选由系统分配">
            <el-option
              v-for="s in row.serials"
              :key="s.id"
              :label="`${s.serial_no} · ${s.warehouse_name || ''} ${s.location_code || ''}`"
              :value="s.id"
            />
          </el-select>
        </el-form-item>
      </el-form>
      <p class="dialog-hint text-muted">只领取本次勾选编号的材料，其余设备保持原安排。</p>
      <p v-if="serialReceive.rows.length" class="dialog-hint text-muted">* 所选材料编号只分配给本次勾选的设备，数量须与本次应收数量一致；未指定的物料由系统按先入先用分配。</p>
      <span slot="footer">
        <el-button size="small" @click="serialReceive.visible = false">取消</el-button>
        <el-button size="small" type="success" class="btn-theme-create" :loading="saving" :disabled="serialReceive.loading || !!serialReceive.error || !serialReceive.unitRows.length" @click="submitSerialReceive">确认收料</el-button>
      </span>
    </el-dialog>
    <system-record-picker :visible.sync="receiveUnitPicker" :request="loadReceiveUnitOptions" :params="{ operation_id: serialReceive.opId }" :value="serialReceive.unitRows" :columns="receiveUnitColumns" :config="{title: '选择本次领料的设备 / 子件', placeholder: '搜索设备编号 / 子件编号'}" :label="receiveUnitLabel" :selectable="receiveUnitSelectable" :multiple="true" @confirm="applyReceiveUnitSelection" />

    <el-dialog
      title="互换部件编号"
      :visible.sync="swap.visible"
      width="480px"
      custom-class="master-style-dialog work-order-detail-dialog"
      :close-on-click-modal="false"
    >
      <p v-if="swap.component" class="dialog-hint">
        {{ swap.unitSerial }} 当前装 {{ swap.component.component_item_name }} {{ swap.component.component_serial_no }}，与哪台设备互换？
      </p>
      <el-select v-model="swap.targetId" filterable size="small" placeholder="选择本工单另一台设备的同种部件">
        <el-option v-for="o in swapOptions" :key="o.id" :label="`${o.unit_serial} · ${o.component_serial_no}`" :value="o.id" />
      </el-select>
      <span slot="footer">
        <el-button size="small" @click="swap.visible = false">取消</el-button>
        <el-button size="small" type="success" class="btn-theme-create" :loading="saving" :disabled="!swap.targetId" @click="submitSwap">确认互换</el-button>
      </span>
    </el-dialog>

    <el-dialog
      title="登记部件编号"
      :visible.sync="assign.visible"
      width="480px"
      custom-class="master-style-dialog work-order-detail-dialog"
      :close-on-click-modal="false"
    >
      <p v-if="assign.component" class="dialog-hint">
        把 {{ assign.component.component_item_name }} {{ assign.component.serial_no }} 装到哪一台设备？
      </p>
      <el-select v-model="assign.unitId" filterable size="small" placeholder="选择本工单还在生产中的一台设备">
        <el-option v-for="u in assignUnits" :key="u.id" :label="`${u.serial_no || ('第 ' + u.unit_no + ' 台')} · ${u.status_label}`" :value="u.id" />
      </el-select>
      <span slot="footer">
        <el-button size="small" @click="assign.visible = false">取消</el-button>
        <el-button size="small" type="success" class="btn-theme-create" :loading="saving" :disabled="!assign.unitId" @click="submitAssign">确认登记</el-button>
      </span>
    </el-dialog>

    <el-dialog
      title="工序派工"
      :visible.sync="dispatch.visible"
      width="460px"
      custom-class="master-style-dialog work-order-detail-dialog"
      :close-on-click-modal="false"
    >
      <p class="dialog-hint">{{ dispatch.title }}。前道还没交过来也可以先派，设备到了接单人就能开始。</p>
      <production-person-select v-if="dispatch.visible" v-model="dispatch.employee" :operation-id="dispatch.op" size="small" />
      <span slot="footer">
        <el-button size="small" @click="dispatch.visible = false">取消</el-button>
        <el-button size="small" type="success" class="btn-theme-create" :loading="saving" :disabled="!dispatch.employee" @click="saveDispatch">确认派工</el-button>
      </span>
    </el-dialog>

    <el-dialog :title="`主管备注 · ${supervisorNote.operationName}`" :visible.sync="supervisorNote.visible" custom-class="work-order-detail-dialog" width="min(520px, calc(100vw - 32px))" append-to-body :close-on-click-modal="false" :show-close="!supervisorNote.saving" :close-on-press-escape="!supervisorNote.saving">
      <el-form label-position="top" size="small" class="supervisor-note-form">
        <el-form-item label="销售备注（只读）"><div class="operation-note-content">{{ supervisorNote.salesContent || '无' }}</div></el-form-item>
        <el-form-item label="主管备注"><el-input v-model="supervisorNote.content" type="textarea" :rows="4" maxlength="1000" show-word-limit :disabled="supervisorNote.saving" placeholder="选填，如有特殊要求写这里" /></el-form-item>
      </el-form>
      <span slot="footer">
        <el-button size="small" :disabled="supervisorNote.saving" @click="supervisorNote.visible = false">取消</el-button>
        <el-button size="small" type="success" class="btn-theme-create" :loading="supervisorNote.saving" @click="saveSupervisorNote">保存</el-button>
      </span>
    </el-dialog>

    <material-return-dialog
      :visible.sync="returnDialog.visible"
      :work-order-id="wo ? wo.id : 0"
      :operation-id="returnDialog.opId"
      :operation-name="returnDialog.opName"
      @done="load"
    />
    <semi-work-order-dialog v-if="wo" :key="wo.id" ref="semiDialog" :wo="wo" @created="applyWorkOrder" />
    <entity-detail-dialog-host entity="drawing-files" ref="drawingFile" />
    <file-preview-dialog ref="filePreview" />
  </div>
</template>

<script>
import salesRulesMixin from '@/components/sales/salesRulesMixin'
import { capabilitySummary } from '@/utils/shipmentCapabilities'
import { operationStageGroups, stageDisplayName } from '@/utils/operationStages'
import { createTabRefreshMixin } from '@/mixins/tabRefresh'
import EntityDetailDialogHost from '@/components/common/EntityDetailDialogHost.vue'
import FilePreviewDialog from '@/components/common/FilePreviewDialog.vue'
import { getWorkOrder, getWorkOrderOptions, updateWorkOrder, releaseWorkOrder, pauseWorkOrder, resumeWorkOrder, cancelWorkOrder, uploadWorkOrderDrawings, deleteWorkOrderDrawing, receiveOperationMaterials, getOperationSerialOptions, swapUnitComponents, assignUnitComponent, settleWorkOrderScrap, cancelMaterialReturn, materialDeliveryAction, taskAction, updateWorkOrderOperationSupervisorNote } from '../../../api/erp/production'
import { HERO_PILL, qty, money, shortDate, bomLabel, errorText, isCancel } from './mfg-helpers'
import ProductionPersonSelect from './ProductionPersonSelect.vue'
import WorkOrderCuttingPanel from './WorkOrderCuttingPanel.vue'
import WorkOrderDrawingFiles from './WorkOrderDrawingFiles.vue'
import SemiWorkOrderDialog from './SemiWorkOrderDialog.vue'
import CancellationDispositions from '@/components/production/CancellationDispositions.vue'
import WorkOrderStockReason from './WorkOrderStockReason.vue'
import SystemRecordPicker from '@/components/system/SystemRecordPicker.vue'
import MaterialReturnDialog from './MaterialReturnDialog.vue'
import ShortagePurchaseDialog from '../purchase/ShortagePurchaseDialog.vue'
import unitOptionsMixin from './unit-options-mixin'
import cachedPageRoute from '@/utils/cachedPageRoute'
import TechnicalDrawingSourcePanel from '@/components/technical-drawings/TechnicalDrawingSourcePanel.vue'


const STEPS = [
  { value: 'planned', label: '计划制令' },
  { value: 'released', label: '工单已下达' },
  { value: 'in_progress', label: '车间生产中' },
  { value: 'completed', label: '整机已完工' },
  { value: 'closed', label: '工单已关闭' }
]

export default {
  name: 'WorkOrderDetail',
  components: { EntityDetailDialogHost, FilePreviewDialog, CancellationDispositions, SystemRecordPicker, WorkOrderCuttingPanel, MaterialReturnDialog, ShortagePurchaseDialog, TechnicalDrawingSourcePanel, WorkOrderDrawingFiles, WorkOrderStockReason, SemiWorkOrderDialog, ProductionPersonSelect },
  mixins: [salesRulesMixin, unitOptionsMixin, cachedPageRoute, createTabRefreshMixin(function () {
    if (!this.loading && !this.workOrderEditing) this.load({ preserveView: true })
  })],
  data: () => ({
    loading: false,
    saving: false,
    drawingBusy: false,
    wo: null,
    supervisorNote: { visible: false, saving: false, workOrderId: null, operationId: null, operationName: '', salesContent: '', content: '' },
    unitLimit: 50,
    serialReceive: { visible: false, opId: null, unitRows: [], rows: [], picked: {}, loading: false, error: '' },
    receiveUnitPicker: false,
    receiveUnitColumns: [{ prop: 'serial_no', label: '设备 / 子件编号', width: 160 }, { prop: 'unit_no', label: '序号', width: 70 }, { prop: 'status_label', label: '当前进度', width: 110 }, { prop: 'disabled_reason', label: '不可选择原因', width: 160 }],
    swap: { visible: false, unitId: null, unitSerial: '', component: null, targetId: null },
    assign: { visible: false, component: null, unitId: null },
    returnDialog: { visible: false, opId: 0, opName: '' },
    dispatch: { visible: false, op: null, lane: null, title: '', employee: null },
    shortageDialog: false,
    steps: STEPS,
    today: new Date().toISOString().slice(0, 10),
    adjust: {
      visible: false,
      owner_legacy_id: null,
      planned_start_date: '',
      planned_finish_date: '',
      priority: 3,
      planned_qty: 1,
      bom_id: null,
      routing_id: null,
      remark: '',
      bomOptions: [],
      routingOptions: []
    }
  }),
  computed: {
    workOrderEditing() {
      return this.adjust.visible || this.saving || this.drawingBusy || this.supervisorNote.saving
    },
    pendingChange() { return this.wo?.order_info?.pending_change },
    pendingChangeSubmission() {
      const { submitted_by: by, submitted_at: at } = this.pendingChange || {}
      const name = by && by === this.wo?.order_info?.salesperson_name ? `销售 ${by}` : by
      return [name, at].filter(Boolean).join(' · ')
    },
    orderDrawings() { return this.wo?.work_order_drawings || [] },
    salesFiles() { return (this.wo?.workshop_reference?.files || []).filter(file => file.source_kind === 'order_upload') },
    customDescription() { return this.wo?.workshop_reference?.notes?.find(note => note.label === '定制要求')?.text },
    additionalTechDrawings() {
      const directIds = new Set(this.orderDrawings.map(drawing => drawing.id))
      return (this.wo?.tech?.drawings || []).filter(drawing => !directIds.has(drawing.id))
    },
    canManageDrawings() { return this.wo?.can_manage_drawings && this.canAdjust },
    canDeleteDrawings() { return this.wo?.can_delete_drawings && this.canAdjust },
    childOrders() { return this.wo?.child_work_orders || [] },
    showSemiOrders() { return this.wo?.can_create_semi_order || this.childOrders.length > 0 },
    canEditSupervisorNotes() {
      return !!this.wo && !['completed', 'closed', 'cancelled'].includes(this.wo.status) && this.$can('production.work_order.edit')
    },
    priorityLocked() {
      const wo = this.wo
      return !!wo && (!!wo.sales_order_id || (wo.source_type === 'work_order' && !!wo.sales_order_no))
    },
    canDispatch() {
      return !!this.wo && ['released', 'in_progress'].includes(this.wo.status) && this.$can('production.task.assign')
    },
    hasMixedDispatch() {
      return this.canDispatch && this.prodOps.some(row => row.status !== 'done' && this.dispatchLanes(row).length > 1)
    },
    operationActionWidth() {
      // 正常与返工可同时派工，按实际入口留宽，避免单权限时的空白固定列占用进度区域。
      if (!this.canDispatch) return 100
      if (!this.canEditSupervisorNotes) return this.hasMixedDispatch ? 138 : 84
      return this.hasMixedDispatch ? 214 : 154
    },
    swapOptions() {
      const c = this.swap.component
      if (!c || !this.wo) return []
      return (this.wo.units || []).filter(u => u.id !== this.swap.unitId && this.canSwap(u))
        .flatMap(u => (u.components || []).filter(x => x.component_item_id === c.component_item_id)
          .map(x => ({ id: x.id, unit_serial: u.serial_no, component_serial_no: x.component_serial_no })))
    },
    canAssign() {
      return !!this.wo && this.$can('production.serial.assign') && ['released', 'in_progress', 'paused'].includes(this.wo.status)
    },
    assignUnits() {
      return this.wo ? (this.wo.units || []).filter(u => this.canSwap(u)) : []
    },
    hasActualMaterialCost() {
      return this.wo && this.wo.actual_material_cost_amount !== null && this.wo.actual_material_cost_amount !== undefined
    },
    materialCostPerUnit() {
      return this.wo ? (this.hasActualMaterialCost ? this.wo.actual_material_cost_per_unit : this.wo.estimated_material_cost_per_unit) : null
    },
    materialCostTotal() {
      return this.wo ? (this.hasActualMaterialCost ? this.wo.actual_material_cost_amount : this.wo.estimated_material_cost_per_unit * this.wo.planned_qty) : null
    },
    canReceiveMaterials() {
      return this.$can('production.task.execute') || this.$can('production.work_order.edit')
    },
    canPurchaseShortage() {
      return this.wo && ['planned', 'released', 'in_progress', 'paused'].includes(this.wo.status) && this.$can('purchase.production_shortage.convert') &&
        ((this.wo.purchase_shortage || []).length > 0 || (this.wo.kitting || []).some(k => k.materials.some(m => m.purchasable && m.shortage_qty > 0)))
    },
    canReturnMaterials() {
      return this.wo && ['released', 'in_progress', 'paused'].includes(this.wo.status) &&
        (this.$can('production.material_return.request') || this.$can('production.material_return.approve'))
    },
    materialKittingOps() {
      if (!this.wo || !this.wo.kitting) return []
      return this.wo.kitting.filter(k => (k.materials && k.materials.length > 0) || k.receive_pending || this.kitIssued(k))
    },
    noMaterialKittingOps() {
      if (!this.wo || !this.wo.kitting) return []
      return this.wo.kitting.filter(k => (!k.materials || !k.materials.length) && !k.receive_pending && !this.kitIssued(k))
    },
    productName() {
      return this.wo ? (this.wo.product_name || this.wo.item_name) : ''
    },
    hasBom() {
      return Boolean(this.wo && (this.wo.has_bom || this.wo.bom))
    },
    workOrderBomText() {
      if (!this.hasBom) return '暂无 BOM（可在生产配料中按订单选料自动补录临时 BOM）'
      // 历史独立定制工单只有用料快照，没有关联 BOM 主档。
      const bom = this.wo.bom
      return bom ? bomLabel(bom.bom_name, bom.bom_no, bom.version) : '定制用料快照'
    },
    workOrderSpecText() {
      if (!this.wo) return '—'
      return this.wo.specification || this.wo.item_spec || this.wo.sku_name || '—'
    },
    heroPill() {
      return HERO_PILL[this.wo.status] || 'p-n'
    },
    stepValue() {
      return this.wo.status === 'paused' ? (this.wo.started ? 'in_progress' : 'released') : this.wo.status
    },
    stepIndex() {
      return STEPS.findIndex(s => s.value === this.stepValue)
    },
    prodOps() {
      return (this.wo.operations || []).filter(o => o.execution_context === 'production')
    },
    matrixColumns() {
      // 车间过站进度按车间工序索引计算，路线中的发货节点不占报工序号。
      const indices = new Map(this.prodOps.map((op, index) => [op.id, index]))
      return (this.wo.operations || []).map(op => ({ ...op, productionIndex: indices.get(op.id) ?? null }))
    },
    matrixStages() {
      return operationStageGroups(this.matrixColumns)
    },
    stagesByOperationKey() {
      return new Map(this.prodOps.map(op => [op.key, stageDisplayName(op)]))
    },
    visibleUnits() {
      return (this.wo.units || []).slice(0, this.unitLimit)
    },
    canAdjust() {
      return !['completed', 'closed', 'cancelled'].includes(this.wo.status)
    },
    returnsToTech() {
      const wo = this.wo
      return !!(wo && wo.tech && wo.tech.status === 'released' && wo.bom_id && this.adjust.bom_id
        && Number(this.adjust.bom_id) !== Number(wo.bom_id))
    },
    canCancel() {
      const orderOpen = this.wo.source_type === 'sales_order' && (!this.wo.sales_order || this.wo.sales_order.order_status === 'confirmed')
      return ['planned', 'released', 'paused'].includes(this.wo.status) && !this.wo.started && !orderOpen
    },
    dueDiff() {
      if (!this.wo.required_date || !this.wo.planned_finish_date) return null
      return Math.round((new Date(this.wo.required_date) - new Date(this.wo.planned_finish_date)) / 86400000)
    },
    barPercent() {
      const start = this.wo.planned_start_date && new Date(this.wo.planned_start_date)
      const end = (this.wo.required_date || this.wo.planned_finish_date) && new Date(this.wo.required_date || this.wo.planned_finish_date)
      if (!start || !end || end <= start) return 0
      return Math.max(0, Math.min(100, Math.round((new Date(this.today) - start) / (end - start) * 100)))
    }
  },
  watch: {
    'wo.kitting'(kitting) {
      this.ensureUnitOptions((kitting || []).flatMap(k => (k.materials || []).map(m => m.component_item_id)))
    }
  },
  created() {
    this.load()
  },
  methods: {
    capabilitySummary,
    stageDisplayName,
    kittingTitle(row) {
      return [this.stagesByOperationKey.get(row.operation_key), row.operation_name].filter(Boolean).join(' · ')
    },
    openSupervisorNote(row) {
      if (!this.canEditSupervisorNotes || row.status === 'done' || row.work_status === 'done') return
      this.supervisorNote = { visible: true, saving: false, workOrderId: this.wo.id, operationId: row.id, operationName: row.operation_name, salesContent: row.sales_note?.content || '', content: row.supervisor_note?.content || '' }
    },
    async saveSupervisorNote() {
      const form = this.supervisorNote
      if (form.saving || !this.isPageRouteActive || !this.canEditSupervisorNotes || form.workOrderId !== this.wo.id || Number(form.workOrderId) !== Number(this.pageRoute.params.id)) return
      form.saving = true
      try {
        await updateWorkOrderOperationSupervisorNote(form.workOrderId, form.operationId, { content: form.content.trim() || null })
        if (this._isDestroyed || Number(form.workOrderId) !== Number(this.pageRoute.params.id)) return
        form.visible = false
        if (this.isPageRouteActive) this.$message.success('主管备注已保存')
        await this.load()
      } catch (error) {
        if (!this._isDestroyed && this.isPageRouteActive && Number(form.workOrderId) === Number(this.pageRoute.params.id)) this.$message.error(errorText(error, '主管备注保存失败'))
      } finally { form.saving = false }
    },
    openDrawing(event, drawing) {
      event.preventDefault()
      if (drawing.technical_drawing) return this.$refs.drawingFile.open(drawing)
      this.$refs.filePreview.open({
        file: drawing,
        title: drawing.original_name || drawing.drawing_name,
        src: drawing.url,
        downloadUrl: drawing.url
      })
    },
    async uploadDrawings(files, replaceId) {
      if (this.saving || !this.isPageRouteActive || !this.canManageDrawings || !files.length || Number(this.wo.id) !== Number(this.pageRoute.params.id)) return
      const form = new FormData()
      files.forEach(file => form.append('files[]', file))
      if (replaceId) form.append('replace_drawing_id', replaceId)
      this.drawingBusy = true
      try {
        await this.run(() => uploadWorkOrderDrawings(this.wo.id, form), replaceId ? '图纸已替换' : '图纸已上传')
      } finally {
        this.drawingBusy = false
      }
    },
    async deleteDrawing(drawing) {
      if (this.saving || !this.canDeleteDrawings) return
      const id = this.wo.id
      try {
        await this.$confirm(`确定删除图纸「${drawing.drawing_name} V${drawing.version_no}」？`, '删除图纸', {
          type: 'warning', confirmButtonText: '删除', cancelButtonText: '取消'
        })
      } catch {
        return
      }
      if (this._isDestroyed || this.saving || !this.isPageRouteActive || !this.canDeleteDrawings || Number(id) !== Number(this.pageRoute.params.id)) return
      await this.run(() => deleteWorkOrderDrawing(id, drawing.id), '图纸已删除')
    },
    qty,
    money,
    shortDate,
    bomLabel,
    materialSpecText(m) {
      if (!m) return ''
      return m.specification || [m.component_item_spec, m.material_grade, m.cut_spec].filter(Boolean).join(' · ')
    },
    isFullSpanKittingCard(idx, k) {
      const total = this.materialKittingOps.length
      if (total === 1) return true
      if (total % 2 === 1 && idx === total - 1 && k.materials && k.materials.length > 2) return true
      return false
    },
    dispatchLanes(row) {
      return this.wo.rework_of_work_order_id ? ['rework'] : (row.dispatch_lanes || ['normal'])
    },
    dispatchLabel(row, lane) {
      if (lane === 'rework') return row.rework_owner_name ? '返工改派' : '返工派工'
      return (this.dispatchLanes(row).length > 1 ? '正常' : '') + (row.owner_name ? '改派' : '派工')
    },
    openDispatch(row, lane) {
      const owner = lane === 'rework' ? row.rework_owner_name : row.owner_name
      const title = `${row.operation_name}（${lane === 'rework' ? '返工' : '正常生产'}） · ${owner ? '现在是 ' + owner + ' 在做' : '还没人接'}`
      this.dispatch = { visible: true, op: row.id, lane, title, employee: null }
    },
    async saveDispatch() {
      this.saving = true
      try {
        const { data } = await taskAction(this.dispatch.op, { action: 'assign', lane: this.dispatch.lane, employee_legacy_id: this.dispatch.employee })
        this.$message.success(data.message || '已派工')
        this.dispatch.visible = false
        this.load()
      } catch (e) {
        this.$message.error(errorText(e, '派工失败'))
      } finally {
        this.saving = false
      }
    },
    applyWorkOrder(result) {
      // 工单 ID 属于标签路径。切走后仍可回填本单，但不能拿当前激活页的 ID 判断归属。
      if (!this._isDestroyed && Number(result.data?.id) === Number(this.pageRoute.params.id)) this.wo = result.data
    },
    async load(options) {
      if (this._isDestroyed) return
      this.loading = true
      const id = this.pageRoute.params.id
      try {
        const { data } = await getWorkOrder(id)
        // 调整弹窗按原工单版本计算差异，回切请求不能在填表期间替换它的比较基准。
        if (options?.preserveView && this.workOrderEditing) return
        this.applyWorkOrder(data)
      } catch (e) {
        if (!this._isDestroyed && this.isPageRouteActive) this.$message.error(errorText(e, '工单详情加载失败'))
      } finally {
        this.loading = false
      }
    },
    unitStatusType(status) {
      const map = {
        planned: 'info',
        released: 'success',
        in_progress: 'warning',
        paused: 'warning',
        completed: 'success',
        closed: 'info',
        cancelled: 'info'
      }
      return map[status] || 'info'
    },
    unitCount(status) {
      return (this.wo.units || []).filter(u => u.status === status).length
    },
    opTagType(row) {
      const s = row.work_status || row.status
      return ({ done: 'success', in_progress: 'warning', ready: 'success' })[s] || 'info'
    },
    opStatus(status) {
      return ({ pending: '未开工', in_progress: '在制加工', done: '已完工' })[status] || status
    },
    stdHours(minutes) {
      return Number((Number(minutes || 0) / 60).toFixed(2))
    },
    standardMinutesText(minutes) {
      return minutes === null || minutes === undefined ? '未设' : `每台设备 ${this.stdHours(minutes)} 小时`
    },
    hours(minutes) {
      return minutes >= 60 ? `${Number((minutes / 60).toFixed(1))} 小时` : `${Math.round(minutes)} 分钟`
    },
    unitOpIndex(u) {
      return this.prodOps.findIndex(o => o.id === u.current_operation_id)
    },
    cellState(u, i) {
      if (['stored', 'completed'].includes(u.status)) return 'done'
      if (u.status === 'scrapped' || u.status === 'cancelled') return 'off'
      if (u.status === 'waiting') return ''
      const cur = this.unitOpIndex(u)
      if (cur < 0) return i === 0 ? (u.status === 'rework' ? 'bad' : 'doing') : ''
      if (i < cur) return 'done'
      if (i === cur) return u.status === 'rework' ? 'bad' : 'doing'
      return ''
    },
    cellText(u, i) {
      const s = this.cellState(u, i)
      return ({ done: '✓ 合格', doing: '● 在制', bad: '返修中', off: u.status_label })[s] || '—'
    },
    kitLabel(k) {
      if (k.status === 'short') return `缺料 ${k.shortage_count} 项`
      return k.status === 'ready' ? '物料齐套' : '免领料工序'
    },
    openOrder() {
      if (this.wo.sales_order_id && this.$can('sales_order.view')) {
        this.$router.push(`/sales/orders/${this.wo.sales_order_id}/detail`)
      }
    },
    openWorkOrder(id) {
      if (id) this.$router.push(`/production/work-orders/${id}`)
    },
    async signDelivery(d) {
      if (this.saving || !this.canReceiveDelivery(d)) return
      try {
        await this.$confirm(`核对 ${d.delivery_no} 的实物：${d.summary}。数量和物料都对就签收。`, '签收仓库送料', { confirmButtonText: '签收', type: 'info' })
      } catch {
        return
      }
      await this.deliveryAction(d, 'sign', {})
    },
    async rejectDelivery(d) {
      if (this.saving || !this.canReceiveDelivery(d)) return
      let reason
      try {
        reason = (await this.$prompt(`${d.delivery_no}：${d.summary}。写明哪里不对（如少了几个、拿错型号），库管会补送或收回。`, '拒收', {
          inputValidator: v => !!(v && v.trim()) || '请写明拒收原因'
        })).value.trim()
      } catch {
        return
      }
      await this.deliveryAction(d, 'reject', { reason })
    },
    canReceiveDelivery(d) {
      if (!this.wo || d.status !== 'dispatched' || !this.canReceiveMaterials) return false
      if (this.$can('production.work_order.edit')) return true
      const me = JSON.parse(localStorage.getItem('erp_user') || '{}')
      const operation = (this.wo.operations || []).find(op => Number(op.id) === Number(d.operation_id))
      return Boolean(operation && (operation.active_participant_ids || []).some(id => Number(id) === Number(me.legacy_id || me.id || 0)))
    },
    async deliveryAction(d, action, data) {
      if (this.saving || !this.canReceiveDelivery(d)) return
      this.saving = true
      try {
        const res = await materialDeliveryAction(d.id, action, { ...data, with_detail: true })
        this.$message.success(res.data.message || '已处理')
        if (res.data.data && res.data.data.kitting) this.wo = res.data.data
        else this.load()
      } catch (e) {
        this.$message.error(errorText(e, '操作失败'))
      } finally {
        this.saving = false
      }
    },
    openPurchaseRequest(d) {
      if (d.purchase_request_id && d.request_status !== 'deleted' && this.$can('purchase.request')) this.$router.push(`/purchase/requests/${d.purchase_request_id}/detail`)
    },
    makeSemi(row) {
      if (this.saving || !this.wo.can_create_semi_order || (row && !row.can_order)) return
      if (this.isPageRouteActive && Number(this.wo.id) === Number(this.pageRoute.params.id)) this.$refs.semiDialog.open(row)
    },
    receiveMaterials(k) { this.openSerialReceive(k, false) },
    loadReceiveUnitOptions(params) { return getOperationSerialOptions(this.wo.id, this.serialReceive.opId, { ...params, scope: 'units' }) },
    receiveUnitLabel(unit) { return unit.serial_no || `第${unit.unit_no}个` },
    receiveUnitSelectable(unit) { return unit.selectable !== false },
    applyReceiveUnitSelection(rows) {
      const previous = this.serialReceive.unitRows.map(unit => unit.id)
      if (rows.length !== previous.length || rows.some(unit => !previous.includes(unit.id))) Object.keys(this.serialReceive.picked).forEach(id => { this.serialReceive.picked[id] = [] })
      this.serialReceive.unitRows = rows
    },
    async openSerialReceive(k, withMaterialSerials = true) {
      const opId = Number(String(k.operation_key).replace(/^o/, ''))
      const state = this.serialReceive = { visible: true, opId, unitRows: [], rows: [], picked: {}, loading: withMaterialSerials, error: '' }
      if (!withMaterialSerials) return
      try {
        const { data } = await getOperationSerialOptions(this.wo.id, opId)
        if (this.serialReceive !== state || !state.visible) return
        const rows = data.data || []
        const picked = {}
        rows.forEach(r => { picked[r.material_id] = [] })
        state.rows = rows; state.picked = picked
      } catch (e) {
        if (this.serialReceive === state) state.error = errorText(e, '读取可选编号失败')
      } finally { if (this.serialReceive === state) state.loading = false }
    },
    async submitSerialReceive() {
      const f = this.serialReceive
      if (this.saving || f.loading || f.error || !f.unitRows.length) return
      const selections = f.rows.filter(r => (f.picked[r.material_id] || []).length)
        .map(r => ({ material_id: r.material_id, serial_ids: f.picked[r.material_id] }))
      const payload = { unit_ids: f.unitRows.map(unit => unit.id) }
      if (selections.length) payload.serial_selections = selections
      if (await this.run(() => receiveOperationMaterials(this.wo.id, f.opId, payload), '已收料')) f.visible = false
    },
    kitIssued(k) {
      return (k.materials || []).some(m => !['sheet', 'length'].includes(m.cutting_mode) && m.issue_mode !== 'cutting' && Number(m.issued_qty) > 0)
    },
    canReceiveKit(k) {
      return k.receive_pending && (k.materials || []).some(m => !['sheet', 'length'].includes(m.cutting_mode) && m.issue_mode !== 'cutting' && m.participates_in_kitting && Number(m.required_qty) > Number(m.issued_qty))
    },
    openReturn(k) {
      this.returnDialog = { visible: true, opId: Number(String(k.operation_key).replace(/^o/, '')), opName: k.operation_name }
    },
    canCancelReturn(r) {
      const me = JSON.parse(localStorage.getItem('erp_user') || '{}')
      return this.$can('production.material_return.approve') || Number(me.legacy_id || me.id || 0) === Number(r.requested_by_legacy_id)
    },
    async cancelReturn(r) {
      try {
        await this.$confirm(`撤回退料申请 ${r.return_no}？`, '撤回退料', { type: 'warning' })
      } catch {
        return
      }
      try {
        const { data } = await cancelMaterialReturn(r.id, { expected_version: r.business_version })
        this.$message.success(data.message || '已撤回')
        this.load()
      } catch (e) {
        this.$message.error(errorText(e, '撤回失败'))
      }
    },
    queueHint(m) {
      if (!(m.queue_shortage_qty > 0) || m.shortage_qty > 0) return ''
      const row = (this.wo.purchase_shortage || []).find(r => r.item_id === m.component_item_id)
      const ahead = row && row.ahead.length ? `（库存先给 ${row.ahead.map(a => a.work_order_no).join('、')}）` : ''
      return `排队后缺 ${qty(m.queue_shortage_qty)}${ahead}`
    },
    canSwap(u) {
      return this.$can('production.serial.assign') && ['released', 'in_progress', 'paused'].includes(this.wo.status) &&
        ['waiting', 'in_progress', 'rework', 'completed'].includes(u.status)
    },
    openSwap(u, c) {
      this.swap = { visible: true, unitId: u.id, unitSerial: u.serial_no, component: c, targetId: null }
    },
    async submitSwap() {
      const ok = await this.run(() => swapUnitComponents(this.wo.id, { first_id: this.swap.component.id, second_id: this.swap.targetId }), '部件编号已互换')
      if (ok) this.swap.visible = false
    },
    openAssign(c) {
      this.assign = { visible: true, component: c, unitId: null }
    },
    async submitAssign() {
      const ok = await this.run(() => assignUnitComponent(this.wo.id, { serial_id: this.assign.component.serial_id, unit_id: this.assign.unitId }), '部件编号已登记')
      if (ok) this.assign.visible = false
    },
    async settleScrap() {
      let remark = ''
      try {
        const r = await this.$prompt('报废设备上的料已退料“报废设备拆回”，或确认没有可回收的料。可填写说明：', '结束工单', { inputPlaceholder: '选填', confirmButtonText: '确认', cancelButtonText: '取消' })
        remark = r.value || ''
      } catch {
        return
      }
      await this.run(() => settleWorkOrderScrap(this.wo.id, { remark }), '已确认')
    },
    openSerial(sn) {
      if (sn && this.$can('production.serial.view')) {
        this.$router.push({ path: '/production/serials', query: { sn } })
      }
    },
    async run(fn, okText) {
      this.saving = true
      try {
        const { data } = await fn()
        this.applyWorkOrder(data)
        this.$message.success(data.message || okText)
        return true
      } catch (e) {
        this.$message.error(errorText(e, '操作失败'))
        if (e && e.response && e.response.status === 409) this.load()
        return false
      } finally {
        this.saving = false
      }
    },
    async release() {
      try {
        await this.$confirm(
          '下达后将自动生成整机序列号并允许车间开展报工。缺料提示不阻断下达，确认下达？',
          '生产制令下达确认',
          { confirmButtonText: '确认下达', type: 'info' }
        )
      } catch {
        return
      }
      await this.run(() => releaseWorkOrder(this.wo.id, { expected_version: this.wo.business_version }), '工单已成功下达')
    },
    async pause() {
      let reason
      try {
        const res = await this.$prompt('暂停后车间将暂停报工过站，请录入暂停原因：', '暂停生产工单', {
          inputPlaceholder: '例如：客户临时申请变更外观配置',
          inputValidator: v => !!(v && v.trim()) || '请录入暂停原因'
        })
        reason = res.value
      } catch (e) {
        if (isCancel(e)) return
      }
      if (reason) {
        await this.run(() => pauseWorkOrder(this.wo.id, { expected_version: this.wo.business_version, reason: reason.trim() }), '工单已暂停生产')
      }
    },
    async resume() {
      await this.run(() => resumeWorkOrder(this.wo.id, { expected_version: this.wo.business_version }), '工单已恢复正常生产')
    },
    async cancel() {
      let reason
      try {
        const res = await this.$prompt('取消后关联序列号将作废终止，请填写取消原因：', '取消生产工单', {
          type: 'warning',
          inputPlaceholder: '请填写取消原因',
          inputValidator: v => !!(v && v.trim()) || '请填写取消原因'
        })
        reason = res.value
      } catch (e) {
        if (isCancel(e)) return
      }
      if (reason) {
        await this.run(() => cancelWorkOrder(this.wo.id, { expected_version: this.wo.business_version, reason: reason.trim() }), '工单已成功取消')
      }
    },
    async openAdjust() {
      const wo = this.wo
      Object.assign(this.adjust, {
        visible: true,
        owner_legacy_id: wo.owner_legacy_id,
        planned_start_date: wo.planned_start_date,
        planned_finish_date: wo.planned_finish_date,
        priority: wo.priority || 3,
        planned_qty: wo.planned_qty,
        bom_id: wo.bom_id,
        routing_id: wo.routing_id,
        remark: wo.remark || '',
        bomOptions: [],
        routingOptions: []
      })
      if (!wo.started) {
        try {
          const { data } = await getWorkOrderOptions(wo.id)
          this.adjust.bomOptions = data.data.bom_options || []
          this.adjust.routingOptions = data.data.routing_options || []
        } catch (e) {
          this.$message.warning(errorText(e, 'BOM / 工艺路线选项加载失败'))
        }
      }
    },
    async saveAdjust() {
      if (!this.$refs.owner.validateOwner()) return
      const a = this.adjust
      const wo = this.wo
      const payload = { expected_version: wo.business_version }
      if (a.owner_legacy_id !== wo.owner_legacy_id) {
        payload.owner_legacy_id = a.owner_legacy_id || null
      }
      ;['planned_start_date', 'planned_finish_date', 'remark'].forEach(f => {
        if ((a[f] || '') !== (wo[f] || '')) payload[f] = a[f] || null
      })
      if (!this.priorityLocked && a.priority !== (wo.priority || 3)) payload.priority = a.priority
      if (!wo.started) {
        if (a.bom_id !== wo.bom_id || (wo.status === 'planned' && (wo.block_reason || '').includes('虚拟件'))) payload.bom_id = a.bom_id
        if (a.routing_id !== wo.routing_id) payload.routing_id = a.routing_id
      }
      if (wo.source_type === 'stock' && wo.status === 'planned' && Number(a.planned_qty) !== Number(wo.planned_qty)) {
        payload.planned_qty = a.planned_qty
      }
      if (Object.keys(payload).length === 1) {
        this.$message.info('未检测到需要保存的修改项')
        return
      }
      const returnsToTech = this.returnsToTech
      if (await this.run(() => updateWorkOrder(wo.id, payload), '工单参数已成功调整')) {
        a.visible = false
        if (returnsToTech) await this.load()
      }
    }
  }
}
</script>

<style scoped>
.operation-note-content {
  white-space: pre-wrap;
  overflow-wrap: anywhere;
}
.supervisor-note-form,
.supervisor-note-form * {
  box-sizing: border-box;
  min-width: 0;
}
.table-wrap,
.ops-summary-table,
.operation-note-actions {
  min-width: 0;
  max-width: 100%;
  box-sizing: border-box;
}
.ops-summary-table ::v-deep .cell {
  white-space: normal;
  overflow-wrap: anywhere;
}
.table-wrap {
  container-type: inline-size;
}
.operation-label {
  display: none;
}
/* 明细列总宽超过容器时复用正文单元格。固定列的镜像要成对收起，避免覆盖原操作入口。 */
@container (max-width: 1364px) {
  .ops-summary-table ::v-deep .el-table__header-wrapper,
  .ops-summary-table ::v-deep colgroup,
  .ops-summary-table ::v-deep .el-table__fixed,
  .ops-summary-table ::v-deep .el-table__fixed-right,
  .ops-summary-table ::v-deep .el-table__fixed-right-patch {
    display: none;
  }
  .ops-summary-table ::v-deep .el-table__body,
  .ops-summary-table ::v-deep tbody {
    display: block;
    width: 100% !important;
  }
  .ops-summary-table ::v-deep .el-table__row {
    display: grid;
    grid-template-columns: repeat(4, minmax(0, 1fr)) var(--action-width);
    border-bottom: 1px solid #e2e8f0;
  }
  .ops-summary-table ::v-deep td {
    min-width: 0;
    padding: 5px 0;
    border: 0;
    text-align: left;
  }
  .ops-summary-table ::v-deep td.is-hidden > .cell {
    visibility: visible;
  }
  .ops-summary-table ::v-deep .operation-actions-cell {
    grid-column: 5;
    grid-row: 1 / 3;
    align-self: center;
  }
  .operation-label {
    display: block;
    color: #64748b;
    font-size: 12px;
  }
}
@container (max-width: 580px) {
  .ops-summary-table ::v-deep .el-table__row {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
  .ops-summary-table ::v-deep .operation-actions-cell {
    grid-column: 1 / -1;
    grid-row: auto;
  }
}
.operation-note-actions {
  display: flex;
  align-items: center;
  justify-content: center;
  gap: 12px;
  white-space: nowrap;
}
.operation-note-actions,
.operation-note-actions .el-button--text {
  font-size: 12px;
}
.operation-note-actions .el-button--text {
  margin: 0;
  color: #008b4b;
}
.field-hint { color: #909399; font-size: 12px; line-height: 1.6; }
.work-order-detail-page {
  position: relative;
  width: 100%;
  max-width: 100%;
  min-width: 0;
  padding: 16px 20px 28px;
  background: #f8fafc;
  min-height: calc(100vh - 90px);
  box-sizing: border-box;
  overflow-x: clip;
}

.pending-change,
.pending-change * {
  min-width: 0;
  box-sizing: border-box;
}

.pending-change {
  display: grid;
  grid-template-columns: auto minmax(0, 1fr);
  gap: 10px;
  margin-bottom: 14px;
  padding: 12px 16px;
  border-left: 4px solid #f59e0b;
  border-radius: 8px;
  background: #fffbeb;
  color: #92400e;
  font-size: 13px;
  line-height: 1.6;
  overflow-wrap: anywhere;
}

.pending-change > i {
  font-size: 18px;
  line-height: 24px;
}

.pending-change-body {
  display: grid;
  gap: 6px;
}

.pending-change-row {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 6px 8px;
}

.pending-change-row strong {
  font-size: 15px;
}

.pending-change-pill {
  padding: 1px 10px;
  border-radius: 999px;
  background: #fef3c7;
  font-size: 12px;
  font-weight: 600;
}

.pending-change-no {
  border: 1px solid #fcd34d;
  font-variant-numeric: tabular-nums;
}

.pending-change-submission {
  font-size: 12px;
  font-variant-numeric: tabular-nums;
}

.pending-change p {
  margin: 0;
}

/* 顶部标头卡片 */
.page-head {
  display: flex;
  justify-content: space-between;
  align-items: flex-start;
  flex-wrap: wrap;
  background: #ffffff;
  padding: 14px 20px;
  border-radius: 8px;
  box-shadow: 0 1px 3px rgba(0, 0, 0, 0.04);
  border: 1px solid #e2e8f0;
  margin-bottom: 14px;
  gap: 16px;
}

.head-left {
  display: flex;
  align-items: flex-start;
  gap: 12px;
  min-width: 0;
  flex: 1 1 420px;
}

.btn-back {
  background: #ffffff !important;
  border: 1px solid #dcdfe6 !important;
  color: #606266 !important;
  flex-shrink: 0;
}

.btn-back:hover {
  color: #008b4b !important;
  border-color: #bbf7d0 !important;
  background: #f0fdf4 !important;
}

.head-icon {
  width: 38px;
  height: 38px;
  background: linear-gradient(135deg, #e8f5e9 0%, #c8e6c9 100%);
  color: #008b4b;
  border-radius: 8px;
  display: flex;
  align-items: center;
  justify-content: center;
  font-size: 20px;
  flex-shrink: 0;
}

.head-title-wrap {
  display: flex;
  flex-direction: column;
  gap: 6px;
  flex: 1;
  min-width: 0;
}

.title-row {
  display: flex;
  align-items: center;
  gap: 8px;
  flex-wrap: wrap;
}

.head-sub-row {
  display: flex;
  align-items: center;
  gap: 8px;
  flex-wrap: wrap;
}

.page-title {
  margin: 0;
  font-size: 17px;
  font-weight: 700;
  color: #0f172a;
  line-height: 1.2;
}

.sku-code-tag {
  display: inline-flex;
  align-items: center;
  gap: 5px;
  padding: 2px 10px;
  background: #f0fdf4;
  border: 1px solid #bbf7d0;
  border-radius: 4px;
  color: #00763f;
  font-size: 13px;
  font-weight: 600;
  line-height: 1.4;
}

.urgent-tag {
  font-weight: 600;
}

.source-crumb-tag {
  font-size: 12px;
  color: #475569;
  background: #f8fafc;
  padding: 2px 8px;
  border-radius: 4px;
  border: 1px solid #e2e8f0;
  display: inline-block;
  line-height: 1.5;
  max-width: 100%;
  word-break: break-word;
}

.source-crumb-tag i {
  margin-right: 4px;
}

.head-actions {
  display: flex;
  align-items: center;
  gap: 8px;
  flex-wrap: wrap;
  flex: 0 1 auto;
  max-width: 100%;
}

.btn-refresh {
  background: #ffffff !important;
  border: 1px solid #dcdfe6 !important;
  color: #606266 !important;
}

.btn-refresh:hover {
  color: #008b4b !important;
  border-color: #bbf7d0 !important;
  background: #f0fdf4 !important;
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

.btn-action-light {
  border-radius: 4px;
  font-weight: 500;
}

/* 顶部生命周期进度与交期概览卡片 */
.overview-master-card {
  margin-bottom: 0;
  padding: 14px 18px;
}

.product-highlight-box {
  background: linear-gradient(135deg, #f0fdf4 0%, #f8fafc 100%);
  border: 1px solid #bbf7d0;
  border-radius: 6px;
  padding: 10px 12px;
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 10px;
  margin-bottom: 10px;
}

.product-title {
  font-size: 15px;
  font-weight: 700;
  color: #0f172a;
  line-height: 1.4;
  min-width: 0;
  word-break: break-word;
}

.qty-pill {
  background: #008b4b;
  color: #ffffff;
  font-size: 12px;
  font-weight: 600;
  padding: 2px 10px;
  border-radius: 999px;
  flex-shrink: 0;
}

/* 进度与交期横幅行 */
.schedule-stepper-row {
  display: flex;
  justify-content: space-between;
  align-items: center;
  gap: 18px;
}

.stepper-wrap {
  flex: 1;
  min-width: 0;
}

.stepper-title {
  font-size: 12px;
  font-weight: 600;
  color: #64748b;
  margin-bottom: 10px;
}

.stepper-flow {
  display: flex;
  align-items: center;
  width: 100%;
  gap: 6px 4px;
  flex-wrap: wrap;
}

.step-node {
  display: flex;
  align-items: center;
  gap: 6px;
  flex: 1 0 auto;
}

.step-node:last-child {
  flex: 0 0 auto;
}

.node-circle {
  width: 24px;
  height: 24px;
  border-radius: 50%;
  background: #f1f5f9;
  border: 1px solid #cbd5e1;
  color: #64748b;
  display: grid;
  place-items: center;
  font-size: 12px;
  font-weight: 700;
  flex-shrink: 0;
}

.node-label {
  font-size: 13px;
  color: #64748b;
  white-space: nowrap;
  flex-shrink: 0;
}

.step-completed .node-circle {
  background: #eaf7ef;
  border-color: #86efac;
  color: #008b4b;
}

.step-completed .node-label {
  color: #1e293b;
  font-weight: 500;
}

.step-active .node-circle {
  background: #008b4b;
  border-color: #008b4b;
  color: #ffffff;
  box-shadow: 0 0 0 3px rgba(0, 139, 75, 0.14);
}

.step-active .node-label {
  color: #008b4b;
  font-weight: 700;
}

.node-divider {
  flex: 1;
  min-width: 10px;
  height: 2px;
  background: #e2e8f0;
  margin: 0 4px;
}

.step-completed .node-divider {
  background: #86efac;
}

.due-summary-box {
  background: #f8fafc;
  border: 1px solid #e2e8f0;
  border-radius: 8px;
  padding: 10px 14px;
  width: 280px;
  flex-shrink: 0;
  box-sizing: border-box;
}

.due-box-header {
  display: flex;
  justify-content: space-between;
  align-items: center;
  font-size: 12px;
  margin-bottom: 4px;
}

.due-box-label {
  color: #64748b;
}

.due-diff-tag {
  font-size: 12px;
}

.due-main-date {
  font-size: 16px;
  font-weight: 700;
  color: #0f172a;
  margin-bottom: 6px;
}

.schedule-progress-bar {
  height: 6px;
  background: #e2e8f0;
  border-radius: 3px;
  overflow: hidden;
  margin-bottom: 6px;
}

.progress-fill {
  height: 100%;
  background: #008b4b;
  transition: width 0.3s ease;
}

.schedule-milestones {
  display: flex;
  justify-content: space-between;
  gap: 8px;
  font-size: 11px;
  color: #94a3b8;
}

/* 主内容双栏：左侧文字介绍栏 + 右侧进度与执行看板 */
.content-grid {
  display: grid;
  grid-template-columns: clamp(280px, 26vw, 350px) minmax(0, 1fr);
  gap: 16px;
  align-items: start;
}

.main-column {
  display: flex;
  flex-direction: column;
  gap: 16px;
  min-width: 0;
}

.side-column {
  display: flex;
  flex-direction: column;
  gap: 14px;
  min-width: 0;
}

.side-column .detail-card {
  padding: 14px 16px;
}

/* 详情卡片通用 */
.detail-card {
  min-width: 0;
  background: #ffffff;
  border: 1px solid #e2e8f0;
  border-radius: 8px;
  padding: 16px 20px;
  box-shadow: 0 1px 3px rgba(0, 0, 0, 0.02);
  box-sizing: border-box;
}

.card-header {
  display: flex;
  justify-content: space-between;
  align-items: center;
  padding-bottom: 12px;
  margin-bottom: 14px;
  border-bottom: 1px solid #f1f5f9;
  flex-wrap: wrap;
  gap: 8px;
}

.header-left-group {
  display: flex;
  align-items: baseline;
  gap: 10px;
  flex-wrap: wrap;
}

.header-title {
  display: flex;
  align-items: center;
  gap: 8px;
}

.header-title i {
  color: #008b4b;
  font-size: 17px;
}

.header-title h2 {
  margin: 0;
  font-size: 15px;
  font-weight: 700;
  color: #0f172a;
}

.header-desc-hint {
  font-size: 12px;
  color: #94a3b8;
}

.card-header-actions {
  display: flex;
  align-items: center;
  gap: 8px;
  flex-wrap: wrap;
}

.card-header-actions ::v-deep .cutting-panel .el-button {
  padding: 5px 10px;
  border: 1px solid #bbf7d0;
  background: #f0fdf4;
  color: #008b4b;
  border-radius: 4px;
  font-weight: 500;
}

.card-header-actions ::v-deep .cutting-panel .el-button:hover {
  background: #dcfce7;
  border-color: #86efac;
}

/* 序列号在制矩阵看板 */
.unit-status-counters {
  display: flex;
  align-items: center;
  gap: 6px;
  flex-wrap: wrap;
}

.counter-pill {
  font-size: 12px;
  color: #475569;
  background: #f8fafc;
  border: 1px solid #e2e8f0;
  padding: 2px 8px;
  border-radius: 999px;
  display: inline-flex;
  align-items: center;
  gap: 4px;
}

.counter-pill.pill-success {
  background: #f0fdf4;
  border-color: #bbf7d0;
}

.counter-pill.pill-primary {
  background: #f0fdf4;
  border-color: #bbf7d0;
}

.counter-pill.pill-danger {
  background: #fef2f2;
  border-color: #fecaca;
}

.counter-pill b {
  font-size: 13px;
}

.unit-table-container {
  overflow-x: auto;
}

.unit-matrix-table {
  width: 100%;
  border-collapse: separate;
  border-spacing: 0 4px;
  min-width: 600px;
}

.unit-matrix-table th {
  overflow-wrap: anywhere;
  font-size: 12px;
  color: #64748b;
  padding: 6px 8px;
  font-weight: 600;
}

.table-group-header th {
  background: #f8fafc;
  border-radius: 4px;
  text-align: center;
  font-size: 11px;
}

.table-group-header .col-sn,
.table-col-header .col-sn-sub {
  text-align: left;
}

.table-group-header .col-grp-prod {
  color: #008b4b;
}

.table-group-header .col-grp-ship {
  color: #0f766e;
}
.stage-name,
.capability-note {
  display: block;
  min-width: 0;
  font-size: 11px;
  overflow-wrap: anywhere;
  color: #008b4b;
}
.capability-note {
  color: #64748b;
  margin-top: 3px;
  font-weight: 400;
}

.table-col-header th {
  border-bottom: 1px solid #e2e8f0;
  text-align: center;
}

.unit-matrix-row td {
  border-bottom: 1px solid #f1f5f9;
  padding-top: 6px;
  padding-bottom: 6px;
}

.unit-sn-cell {
  vertical-align: middle;
  padding: 6px 10px 6px 6px;
  min-width: 180px;
  max-width: 280px;
}

.sn-head-line {
  display: flex;
  align-items: center;
  gap: 8px;
  flex-wrap: wrap;
}

.sn-text {
  font-size: 12px;
  font-weight: 700;
  color: #008b4b;
  cursor: pointer;
  display: inline-flex;
  align-items: center;
  gap: 4px;
}

.sn-text:hover {
  text-decoration: underline;
}

.unit-sub-status {
  font-size: 11px;
}

.unit-comp-tags {
  display: flex;
  flex-wrap: wrap;
  gap: 4px;
  margin-top: 4px;
}

.unit-comp-chip {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  background: #f8fafc;
  border: 1px solid #e2e8f0;
  border-radius: 4px;
  padding: 1px 6px;
  font-size: 11px;
  color: #475569;
}

.comp-swap-btn {
  padding: 0 2px !important;
  font-size: 11px !important;
}

.matrix-cell-td {
  vertical-align: middle;
  padding: 4px 3px;
}

.matrix-cell {
  border-radius: 4px;
  background: #f1f5f9;
  color: #94a3b8;
  padding: 6px;
  font-size: 11px;
  text-align: center;
  min-height: 30px;
  box-sizing: border-box;
  display: flex;
  align-items: center;
  justify-content: center;
}

.matrix-cell.done {
  background: #f0fdf4;
  border: 1px solid #bbf7d0;
  color: #00763f;
  font-weight: 600;
}

.matrix-cell.doing {
  background: #fffbeb;
  border: 1px solid #fde68a;
  color: #b45309;
  font-weight: 600;
}

.matrix-cell.bad {
  background: #fef2f2;
  border: 1px solid #fecaca;
  color: #dc2626;
  font-weight: 600;
}

.matrix-cell.cell-dash {
  background: #ffffff;
  border: 1px dashed #cbd5e1;
  color: #94a3b8;
}

.matrix-cell.off {
  background: #f1f5f9;
  color: #94a3b8;
  text-decoration: line-through;
}

.more-expand-bar {
  text-align: center;
  padding-top: 10px;
}

.unbound-comp-panel {
  margin-top: 10px;
  background: #fffbeb;
  border: 1px solid #fde68a;
  border-radius: 6px;
  padding: 8px 12px;
}

.unbound-panel-title {
  font-size: 12px;
  font-weight: 600;
  color: #b45309;
  display: flex;
  align-items: center;
  gap: 6px;
  margin-bottom: 6px;
}

.unbound-chip-list {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
}

.unbound-chip-item {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  flex-wrap: wrap;
  background: #ffffff;
  border: 1px solid #fcd34d;
  border-radius: 4px;
  padding: 2px 8px;
  font-size: 12px;
}

/* 工序工时看板 */
.op-status-tag {
  margin-left: 6px;
}

/* 齐套网格看板：单列全宽展开，确保4列物料明细表名称、规格、数量与状态宽敞对齐不挤压 */
.kitting-grid-wrap {
  display: grid;
  grid-template-columns: 1fr;
  gap: 12px;
}

.kitting-grid-wrap.kitting-grid-single {
  grid-template-columns: 1fr;
}

.kitting-op-card {
  border: 1px solid #e2e8f0;
  border-radius: 8px;
  padding: 12px 14px;
  background: #ffffff;
  display: flex;
  flex-direction: column;
  min-width: 0;
}

.kitting-op-card.kitting-op-span-full {
  grid-column: 1 / -1;
}

.kitting-op-card.kitting-shortage {
  border-color: #fca5a5;
  background: #fffafa;
}

.kitting-op-head {
  display: flex;
  justify-content: space-between;
  align-items: center;
  gap: 8px;
  padding-bottom: 8px;
  border-bottom: 1px solid #f1f5f9;
  margin-bottom: 8px;
  flex-wrap: wrap;
}

.kitting-op-title-group {
  display: flex;
  align-items: center;
  gap: 6px;
  flex-wrap: wrap;
  min-width: 0;
}

.op-mat-count {
  font-size: 11px;
  margin-left: 2px;
}

.kitting-op-actions {
  display: flex;
  align-items: center;
  gap: 6px;
  flex-shrink: 0;
}

.kitting-op-actions .el-button {
  padding: 2px 4px;
}

.op-title {
  font-size: 13px;
  color: #0f172a;
}

/* 工序齐套紧凑表格：让物料名称与数量紧邻对齐，告别左右大跨度空白 */
.materials-table-scroll {
  max-height: 260px;
  max-width: 100%;
  min-width: 0;
  overflow-x: auto;
  overflow-y: auto;
  border: 1px solid #eef2f6;
  border-radius: 5px;
  background: #ffffff;
}

.kitting-mat-table {
  width: 100%;
  min-width: 510px;
  border-collapse: collapse;
  font-size: 12px;
  table-layout: fixed;
  overflow-wrap: anywhere;
}

.kitting-mat-table th,
.kitting-mat-table td {
  box-sizing: border-box;
}

.kitting-mat-table thead th {
  position: sticky;
  top: 0;
  z-index: 1;
  background: #f8fafc;
  color: #64748b;
  font-weight: 600;
  font-size: 11px;
  text-align: left;
  padding: 6px 10px;
  border-bottom: 1px solid #e2e8f0;
}

.kitting-mat-table tbody td {
  padding: 6px 10px;
  border-bottom: 1px solid #f1f5f9;
  vertical-align: middle;
  color: #334155;
}

.kitting-mat-table tbody tr:last-child td {
  border-bottom: none;
}

.kitting-mat-table tbody tr:hover {
  background: #f8fafc;
}

.kitting-mat-table tbody tr.row-shortage {
  background: #fff5f5;
}

.mat-name-wrap {
  display: flex;
  align-items: center;
  gap: 6px;
  flex-wrap: wrap;
}

.mat-code-sub {
  font-size: 11px;
  color: #64748b;
}

.mat-spec-sub {
  display: inline-flex;
  max-width: 100%;
  box-sizing: border-box;
  align-items: center;
  gap: 5px;
  margin-top: 3px;
  font-size: 11px;
  color: #334155;
  background: #f8fafc;
  border: 1px solid #e2e8f0;
  border-radius: 3px;
  padding: 1px 6px;
  word-break: break-all;
}

.mat-spec-tag {
  font-size: 10px;
  color: #64748b;
  background: #e2e8f0;
  padding: 0 4px;
  border-radius: 2px;
  flex-shrink: 0;
}

.kitting-mat-table .col-mat-qty {
  width: 22%;
  white-space: normal;
}

.kitting-mat-table .col-mat-state {
  width: 24%;
}

.kitting-mat-table .col-mat-act {
  width: max(100px, 14%);
  text-align: right;
  white-space: nowrap;
}

.mat-name-text {
  font-weight: 500;
  color: #1e293b;
}

.mat-alt-qty { margin-top: 2px; font-size: 12px; }
.mat-qty-badge {
  display: inline-block;
  max-width: 100%;
  box-sizing: border-box;
  padding: 1px 7px;
  border-radius: 4px;
  font-size: 12px;
}

.mat-qty-badge.qty-ok {
  background: #f0fdf4;
  color: #00763f;
  font-weight: 600;
}

.mat-qty-badge.qty-short {
  background: #fef2f2;
  color: #dc2626;
  font-weight: 600;
}

.mat-auxiliary {
  font-size: 11px;
}

.material-sub-badges {
  display: flex;
  align-items: center;
  gap: 6px;
  flex-wrap: wrap;
}

.mat-sub-tag {
  background: #f0fdf4;
  color: #00763f;
  border: 1px solid #bbf7d0;
  padding: 0 5px;
  border-radius: 3px;
  font-size: 11px;
}

.mat-queue-hint {
  font-size: 11px;
}

.op-rework-owner {
  font-size: 12px;
  line-height: 18px;
}
.btn-make-semi {
  padding: 0 !important;
  font-size: 11px !important;
  color: #008b4b;
}

/* 免领料工序紧凑汇总条 */
.no-mat-ops-bar {
  margin-top: 10px;
  padding: 8px 12px;
  background: #f8fafc;
  border: 1px dashed #cbd5e1;
  border-radius: 6px;
  display: flex;
  align-items: center;
  gap: 8px;
  flex-wrap: wrap;
  font-size: 12px;
}

.no-mat-bar-label {
  color: #475569;
  font-weight: 500;
  display: inline-flex;
  align-items: center;
  gap: 4px;
}

.no-mat-bar-tags {
  display: flex;
  align-items: center;
  gap: 8px;
  flex-wrap: wrap;
}

.no-mat-op-pill {
  background: #ffffff;
  border: 1px solid #e2e8f0;
  border-radius: 4px;
  padding: 2px 8px;
  color: #334155;
  display: inline-flex;
  align-items: center;
  gap: 4px;
}

/* 关联单据分组区 */
.kitting-related-docs {
  margin-top: 14px;
  padding-top: 12px;
  border-top: 1px solid #e2e8f0;
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(min(100%, 320px), 1fr));
  gap: 10px;
}

.related-doc-block {
  min-width: 0;
  box-sizing: border-box;
  background: #f8fafc;
  border: 1px solid #e2e8f0;
  border-radius: 6px;
  padding: 8px 12px;
}

.related-doc-head {
  margin-bottom: 6px;
  padding-bottom: 4px;
  border-bottom: 1px solid #eef2f6;
}

.related-doc-title {
  font-size: 12px;
  font-weight: 600;
  color: #475569;
  display: inline-flex;
  align-items: center;
  gap: 5px;
}

.related-doc-title i {
  color: #008b4b;
}

.related-doc-list {
  display: flex;
  flex-direction: column;
  gap: 5px;
  max-height: 150px;
  overflow-y: auto;
}

.related-doc-row {
  display: flex;
  justify-content: space-between;
  align-items: center;
  gap: 10px;
  flex-wrap: wrap;
  font-size: 12px;
}

.related-doc-main {
  display: flex;
  align-items: center;
  gap: 8px;
  min-width: 0;
  flex: 1;
  flex-wrap: wrap;
}

.mat-name {
  color: #334155;
  font-weight: 500;
}

.mat-qty-inline {
  background: #ffffff;
  border: 1px solid #e2e8f0;
  border-radius: 4px;
  padding: 0 6px;
  color: #00763f;
  font-weight: 600;
  font-size: 11px;
}

.mat-qty {
  flex-shrink: 0;
  color: #475569;
}

.related-doc-right {
  display: flex;
  align-items: center;
  gap: 6px;
  flex-shrink: 0;
}

.semi-orders,
.semi-orders *,
.order-drawings,
.order-drawings * {
  box-sizing: border-box;
  min-width: 0;
  overflow-wrap: anywhere;
}

.semi-orders {
  grid-column: 1 / -1;
}

.semi-orders .related-doc-head,
.semi-tags,
.order-drawing,
.drawing-actions {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 6px;
}

.semi-orders .related-doc-head,
.order-drawing {
  justify-content: space-between;
  gap: 10px;
  padding-bottom: 8px;
}

.semi-orders .related-doc-list {
  max-height: 240px;
}

.semi-orders .related-doc-main {
  flex: 1 1 310px;
}

.semi-orders .related-doc-row,
.order-drawing {
  padding: 6px 0;
}

.semi-orders .related-doc-row + .related-doc-row,
.order-drawing + .order-drawing {
  border-top: 1px solid #e2e8f0;
}

.semi-empty,
.drawing-note,
.drawing-empty,
.drawing-meta {
  margin: 0;
  color: #64748b;
  font-size: 12px;
  line-height: 1.65;
}

.drawing-note {
  background: #f0fdf4;
  color: #00763f;
  border-radius: 6px;
  padding: 6px 10px;
  margin-bottom: 8px;
}

.drawing-info {
  flex: 1 1 170px;
  font-size: 13px;
  line-height: 1.6;
}

.drawing-meta {
  display: block;
}

.drawing-actions {
  gap: 12px;
  margin-left: auto;
  font-size: 12px;
}

.delete-drawing {
  color: #b42318;
}

/* 成本与日志卡片 */
.cost-stat-box {
  background: #f8fafc;
  border: 1px solid #e2e8f0;
  border-radius: 6px;
  padding: 12px 14px;
  margin-bottom: 12px;
}

.cost-lbl {
  font-size: 12px;
  color: #64748b;
}

.cost-num {
  font-size: 22px;
  font-weight: 700;
  line-height: 1.2;
  margin-top: 4px;
}

.cost-total-sub {
  font-size: 12px;
  margin-top: 4px;
}

.cost-footnote {
  font-size: 12px;
  line-height: 1.5;
  margin-top: 10px;
}

.logs-timeline-list {
  display: flex;
  flex-direction: column;
  gap: 8px;
  max-height: 220px;
  overflow-y: auto;
  padding-right: 4px;
}

.log-timeline-row {
  display: flex;
  align-items: flex-start;
  gap: 10px;
  font-size: 12px;
  padding-bottom: 6px;
  border-bottom: 1px dashed #f1f5f9;
}

.log-date {
  flex-shrink: 0;
  font-size: 11px;
}

.log-body {
  display: flex;
  gap: 6px;
  flex-wrap: wrap;
  min-width: 0;
  overflow-wrap: anywhere;
}

.log-operator {
  color: #334155;
}

.log-content {
  color: #64748b;
}

/* 左侧文字介绍栏样式：标签定宽、数值紧邻左对齐，消除名称与数值之间的大跨度空白 */
.spec-kv-list {
  display: flex;
  flex-direction: column;
}

.spec-kv-row {
  display: flex;
  justify-content: flex-start;
  align-items: flex-start;
  padding: 6px 0;
  border-bottom: 1px solid #f1f5f9;
  gap: 12px;
  font-size: 13px;
}

.spec-kv-row:last-child {
  border-bottom: none;
}

.change-time {
  display: inline-block;
  margin-left: 4px;
  color: #64748b;
  white-space: nowrap;
}

.kv-label {
  color: #64748b;
  width: 96px;
  flex-shrink: 0;
}

.kv-val {
  color: #0f172a;
  text-align: left;
  flex: 1;
  min-width: 0;
  word-break: break-all;
}

.bom-value {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 4px 6px;
  line-height: 1.6;
  word-break: normal;
  overflow-wrap: anywhere;
}

.bom-value > span {
  min-width: 0;
}

.alert-notice-box {
  background: #fffbeb;
  border: 1px solid #fde68a;
  border-radius: 6px;
  padding: 8px 10px;
  font-size: 12px;
  color: #92400e;
  display: flex;
  align-items: flex-start;
  gap: 6px;
  margin: 6px 0;
  line-height: 1.5;
}

.drawing-info button,
.drawing-link {
  max-width: 100%;
  padding: 0;
  border: 0;
  background: transparent;
  font: inherit;
  text-align: left;
  overflow-wrap: anywhere;
}

.drawing-link {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  margin-right: 8px;
}

.normal-status-box {
  display: flex;
  align-items: center;
  gap: 10px;
  padding: 12px 14px;
  background: #f0fdf4;
  border: 1px solid #bbf7d0;
  border-radius: 6px;
}

.normal-status-box i {
  font-size: 24px;
}

.normal-status-content strong {
  font-size: 13px;
  color: #00763f;
}

.normal-status-content p {
  margin: 2px 0 0;
  font-size: 12px;
  color: #15803d;
}

.attention-list {
  display: flex;
  flex-direction: column;
  gap: 8px;
}

.attention-item {
  border-radius: 6px;
  padding: 10px 12px;
  border-left: 3px solid;
}

.att-danger {
  border-left-color: #ef4444;
  background: #fef2f2;
}

.att-danger .att-head {
  color: #b91c1c;
}

.att-warning {
  border-left-color: #f59e0b;
  background: #fffbeb;
}

.att-warning .att-head {
  color: #b45309;
}

.att-head {
  display: flex;
  align-items: center;
  gap: 6px;
  font-size: 13px;
}

.att-text {
  margin: 4px 0 0 20px;
  font-size: 12px;
  color: #475569;
  line-height: 1.5;
}

.empty-state-notice {
  padding: 24px;
  text-align: center;
  color: #94a3b8;
  font-size: 13px;
  background: #f8fafc;
  border-radius: 6px;
  border: 1px dashed #e2e8f0;
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 8px;
}

.empty-state-notice i {
  font-size: 24px;
  color: #cbd5e1;
}

/* 弹窗调整表单 */
.adj-form {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 0 16px;
}

.adj-form .full {
  grid-column: 1 / -1;
}

.adj-form .el-select,
.adj-form .el-date-editor,
.adj-form .el-input-number {
  width: 100%;
}

.dialog-hint {
  font-size: 12px;
  margin-top: 8px;
  line-height: 1.5;
}

/* 通用工具类 */
.table-link {
  color: #008b4b;
  cursor: pointer;
  text-decoration: underline;
}

.lk-text {
  color: #008b4b;
  cursor: pointer;
  text-decoration: underline;
}

.action-link-theme {
  color: #008b4b;
  font-weight: 500;
  cursor: pointer;
}

.action-link-theme:hover {
  text-decoration: underline;
}

.code-mono,
.font-mono {
  font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "PingFang SC", "Hiragino Sans GB", "Microsoft YaHei", sans-serif;
  font-variant-numeric: tabular-nums;
  letter-spacing: 0.3px;
}

.font-medium {
  font-weight: 600;
}

.font-normal {
  font-weight: 400;
}

.text-success {
  color: #008b4b;
}

.text-warning {
  color: #d97706;
}

.text-primary {
  color: #008b4b;
}

.text-danger {
  color: #dc2626;
}

.text-muted {
  color: #94a3b8;
}

.text-truncate {
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.ml-1 {
  margin-left: 4px;
}

.p-2 {
  padding: 8px;
}

/* 响应式断点 */
@media (max-width: 1480px) {
  .schedule-stepper-row {
    flex-direction: column;
    align-items: stretch;
    gap: 14px;
  }
  .due-summary-box {
    width: 100%;
    min-width: 0;
  }
}

@media (max-width: 1280px) {
  .content-grid {
    grid-template-columns: minmax(0, 1fr);
  }
}

@media (max-width: 768px) {
  .work-order-detail-page {
    padding: 12px 10px 20px;
  }
  .page-head {
    flex-direction: column;
    align-items: flex-start;
    gap: 12px;
  }
  .head-actions {
    width: 100%;
    justify-content: flex-start;
  }
  .kitting-grid-wrap,
  .kitting-related-docs,
  .adj-form {
    grid-template-columns: minmax(0, 1fr);
  }
}

::v-deep .work-order-detail-dialog {
  max-width: calc(100vw - 32px);
  min-width: 0;
  box-sizing: border-box;
}
</style>
