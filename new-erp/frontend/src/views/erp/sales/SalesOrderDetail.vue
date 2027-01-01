<!--
Design reference: D:\codex-introduce\new_erp\docs\ui-reference\phase6\phase6-order-detail-one-page-design.png
Progress design: 用户确认的订单产品树、单台整链路与工单聚合视图。
-->
<template>
  <section class="sales-detail-page">
    <sales-order-cancellation-dialog v-if="!order.is_legacy_history" :visible.sync="cancelDialogVisible" :order-id="order.id" @changed="load" />
    <el-alert v-if="order.order_status === 'cancelled' && order.cancellation" :title="'订单已取消 · ' + (order.cancellation.finance_status === 'settled' ? '资金已结清' : '资金待处理') + (order.cancellation.production_pending ? ' · ' + order.cancellation.production_pending + '个编号待生产处理' : '')" type="warning" :closable="false" show-icon />
    <cancellation-dispositions v-if="!order.is_legacy_history && order.id && ($can('production.work_order.view') || $can('production.work_order.edit'))" :sales-order-id="order.id" @changed="load" />
    <aftersales-case-form v-if="canCreateAftersales" ref="caseForm" :order="order" @saved="onAftersalesSaved" />
    <!-- 顶部主控导航与操作栏 -->
    <div class="detail-header-card">
      <div class="header-main">
        <div class="crumb">销售管理 / 销售订单 / 订单详情</div>
        <div class="title-row">
          <h1 class="order-no-title">{{ order.sales_order_no || '-' }}</h1>
          <div class="header-tags">
            <el-tag v-if="order.is_legacy_history" size="small" type="info" effect="plain">历史订单</el-tag>
            <el-tag size="small" :type="orderStatusTag(order.order_status)" effect="light">{{ orderStatusText(order.order_status) }}</el-tag>
            <el-tag v-if="order.order_status !== 'cancelled'" size="small" :type="statusTag(order.shipment_status)" effect="plain">{{ shipmentStatusText(order.shipment_status) }}</el-tag>
            <el-tag v-if="order.aftersales_open_count > 0" size="small" type="warning" effect="plain">售后中 {{ order.aftersales_open_count }}</el-tag>
            <el-tag v-if="order.priority && order.priority !== 3" size="small" :type="priorityTagType(order.priority)" effect="plain">{{ priorityText(order) }}</el-tag>
          </div>
        </div>
      </div>
      <div class="header-actions">
        <el-button size="small" icon="el-icon-back" @click="returnToList">{{ embeddedOrderId ? '关闭' : '返回列表' }}</el-button>
        <el-button v-if="!order.is_legacy_history && $can('sales_order.shipment.view')" size="small" icon="el-icon-truck" @click="openRelatedRoute({ path: '/sales/shipments', query: { sales_order_id: order.id } })">发货单</el-button>
        <el-button v-if="canPrepareShipment" size="small" :loading="creatingPendingShipment" @click="prepareShipment">{{ openShipmentId ? '打开待发单' : '建立待发单' }}</el-button>
        <el-button v-if="canCreateAftersales" size="small" type="success" plain icon="el-icon-service" @click="$refs.caseForm.open()">售后</el-button>
        <el-button v-if="!order.is_legacy_history && order.allowed_actions && order.allowed_actions.edit" size="small" icon="el-icon-edit" @click="openRelatedRoute(`/sales/orders/${order.id}/edit`)">修改订单</el-button>
        <el-button v-if="!order.is_legacy_history && order.allowed_actions && order.allowed_actions.submit_confirmation" size="small" type="success" icon="el-icon-check" @click="doConfirm">确认订单</el-button>
        <el-button
          v-if="!order.is_legacy_history && order.allowed_actions && order.allowed_actions.confirm_production"
          size="small"
          type="success"
          icon="el-icon-s-operation"
          @click="openRelatedRoute(`/sales/orders/${order.id}/production-confirmation`)"
        >生产确认</el-button>
        <el-button v-if="canRequestInvoice" size="small" :type="hasStageAction ? '' : 'success'" icon="el-icon-tickets" @click="openInvoiceRequest">申请开票</el-button>
        <el-dropdown v-if="moreActions.length" trigger="click" @command="runMoreAction">
          <el-button size="small" :loading="shortClose.loading || cancelling">更多<i class="el-icon-arrow-down el-icon--right" /></el-button>
          <el-dropdown-menu slot="dropdown">
            <el-dropdown-item v-for="action in moreActions" :key="action.key" :command="action.key" :divided="action.divided" :class="{ 'more-danger': action.danger }">{{ action.label }}</el-dropdown-item>
          </el-dropdown-menu>
        </el-dropdown>
      </div>
    </div>

    <!-- 调整优先级 -->
    <el-dialog v-if="!order.is_legacy_history" title="调整订单优先级" :visible.sync="priority.visible" width="min(460px, calc(100vw - 32px))" :close-on-click-modal="false">
      <el-alert type="info" :closable="false" show-icon title="没做完的工单（含半成品、补做工单）会一起改，车间按优先级排先后，同级先建的先做。" />
      <el-form label-width="72px" class="priority-form">
        <el-form-item label="优先级">
          <el-select v-model="priority.value" style="width:100%">
              <el-option v-for="p in priorityOptions" :key="p.level" :value="p.level" :label="p.label" />
            </el-select>
            <div class="text-muted">{{ priorityRule(priority.value).description }}</div>
        </el-form-item>
        <el-form-item label="原因">
          <el-input v-model="priority.reason" type="textarea" :rows="2" maxlength="500" show-word-limit placeholder="例如：客户催货，月底前要发" />
        </el-form-item>
      </el-form>
      <span slot="footer">
        <el-button @click="priority.visible = false">取消</el-button>
        <el-button type="success" :loading="priority.saving" @click="savePriority">保存</el-button>
      </span>
    </el-dialog>

    <!-- 短交关闭弹窗：剩余未发不再发，应收改为实发金额 + 运费 -->
    <el-dialog v-if="!order.is_legacy_history" title="短交关闭" :visible.sync="shortClose.visible" width="min(720px, calc(100vw - 32px))" :close-on-click-modal="false" append-to-body>
      <template v-if="shortClose.preview">
        <el-alert v-if="shortClose.preview.blockers && shortClose.preview.blockers.length" type="error" :closable="false" show-icon title="当前不能短交关闭">
          <div v-for="item in shortClose.preview.blockers" :key="item">{{ item }}</div>
        </el-alert>
        <el-alert v-else type="warning" :closable="false" show-icon title="关闭后剩余未发数量不再发货，未开工的关联工单会取消，已占用库存会释放。此操作不能撤销。" />
        <el-table class="short-close-table" :data="shortCloseLines" border size="mini" max-height="260">
          <el-table-column prop="line_no" label="行" width="48" align="center" />
          <el-table-column label="产品" min-width="150" show-overflow-tooltip><template slot-scope="{row}">{{ row.name || row.sku_name || '-' }}</template></el-table-column>
          <el-table-column label="订单数" width="80" align="right"><template slot-scope="{row}">{{ numberText(row.order_qty) }}</template></el-table-column>
          <el-table-column label="已发" width="80" align="right"><template slot-scope="{row}">{{ numberText(row.shipped_qty) }}</template></el-table-column>
          <el-table-column label="关闭数量" width="90" align="right"><template slot-scope="{row}"><b class="orange">{{ numberText(row.close_qty) }}</b></template></el-table-column>
          <el-table-column v-if="shortClose.preview.receivable_after !== undefined" label="实发金额" width="110" align="right"><template slot-scope="{row}">{{ money(row.shipped_amount) }}</template></el-table-column>
        </el-table>
        <div v-if="shortClose.preview.receivable_after !== undefined" class="short-close-summary">
          <div><span>原应收</span><b>{{ money(shortClose.preview.receivable_before) }}</b></div>
          <div v-if="Number(shortClose.preview.rounding_adjustment)"><span>合计舍入尾差</span><b>{{ money(shortClose.preview.rounding_adjustment) }}</b></div>
          <div><span>新应收</span><b class="green">{{ money(shortClose.preview.receivable_after) }}</b></div>
          <div><span>短交关闭金额</span><b class="orange">{{ money(shortClose.preview.short_closed_amount) }}</b></div>
          <div><span>已收净额</span><b>{{ money(shortClose.preview.net_received_amount) }}</b></div>
        </div>
        <el-alert v-if="shortCloseOverpaid" class="short-close-overpaid" type="error" :closable="false" show-icon
          :title="shortClose.preview.overpaid_amount !== undefined ? `客户多付 ${money(shortClose.preview.overpaid_amount)}，关闭后需财务办理退款，订单才会完成。` : '客户已付款超过新应收，关闭后需财务办理退款，订单才会完成。'" />
        <el-input v-if="shortClose.preview.can_close" v-model="shortClose.reason" class="short-close-reason" type="textarea" :rows="3" maxlength="500" show-word-limit placeholder="请填写短交原因，例如：客户确认剩余不再需要" />
      </template>
      <span slot="footer">
        <el-button @click="shortClose.visible = false">返回</el-button>
        <el-button type="warning" :disabled="!shortClose.preview || !shortClose.preview.can_close" :loading="shortClose.saving" @click="confirmShortClose">确认短交关闭</el-button>
      </span>
    </el-dialog>

    <div ref="tabSection" class="detail-card tracking-console-card" :class="{ 'tracking-console-card--production': activeTab === 'production' }">
      <el-tabs v-model="activeTab" class="tracking-tabs">
        <el-tab-pane name="info">
          <span slot="label"><i class="el-icon-document" /> 订单信息</span>
    <!-- 订单阶段提示：让销售知道现在能不能直接修改，以及下一步该做什么 -->
    <div v-if="stageTip" :class="['erp-page-tip', `tip-${stageTip.type}`]">
      <i :class="stageTip.icon" />
      <span>{{ stageTip.text }}</span>
    </div>

    <!-- 状态与预警提示 -->
    <el-alert v-if="!order.is_legacy_history && order.order_status === 'confirmed' && order.change_eligibility && !order.change_eligibility.allowed" class="change-block-alert" type="warning" :closable="false" show-icon :title="`当前订单不能原地变更：${order.change_eligibility.reason}`" />
    <el-alert v-if="!order.is_legacy_history && pageRoute.query.changed" class="change-success-alert" type="success" :closable="false" show-icon title="订单已变更。如需重新安排备货或生产确认，可直接点击“生产确认”或交由生产主管/技术处理。" />
    <el-alert v-if="!order.is_legacy_history && order.pending_change_candidate" class="change-success-alert" type="warning" :closable="false" show-icon :title="`存在待审核 Candidate V${order.pending_change_candidate.candidate_version}：正式订单、库存预留以及生产和交付安排尚未变化。`" />

    <!-- 核心业务指标看板 (KPI Strip) -->
    <div class="kpi-metric-strip">
      <div class="kpi-card kpi-card--amount">
        <div class="kpi-label"><i class="el-icon-wallet" /> 订单金额<el-tag v-if="order.short_closed_at" class="short-closed-tag" size="mini" type="warning" effect="plain">已短交</el-tag></div>
        <div class="kpi-value amount">{{ money(order.total_amount) }}</div>
        <div v-if="order.short_closed_at && order.final_receivable_amount !== undefined" class="kpi-sub">短交关闭 {{ money(order.short_closed_amount) }} · 应收 {{ money(order.final_receivable_amount) }}</div>
        <div v-else-if="order.short_closed_at" class="kpi-sub">已短交关闭 · {{ date(order.short_closed_at) }}</div>
        <div v-else class="kpi-sub">共 {{ totalLineCount }} 项明细 · 总计 {{ totalOrderQty }} 件</div>
      </div>
      <div class="kpi-card kpi-card--receipt">
        <div class="kpi-label"><i class="el-icon-coin" /> {{ order.channel_type_snapshot === 'online_platform' ? 'ERP 核销进度' : '收款进度' }}{{ order.funding_status && order.funding_status.policy_name ? ` · ${order.funding_status.policy_name}` : '' }}</div>
        <div v-if="order.is_legacy_history" class="kpi-value text-muted">历史收款未迁入</div>
        <template v-else-if="order.funding_status && order.order_status !== 'cancelled'">
          <div class="kpi-value" :class="receiptProgress.done ? 'green' : 'orange'">{{ money(order.funding_status.net_received_amount) }}<small class="kpi-of">/ {{ money(receiptProgress.target) }}</small></div>
          <div class="kpi-bar"><i :style="{ width: receiptProgress.percent + '%' }" /></div>
          <div class="kpi-sub">{{ receiptProgress.text }}</div>
        </template>
        <div v-else class="kpi-value text-muted">-</div>
      </div>
      <div class="kpi-card">
        <div class="kpi-label"><i class="el-icon-truck" /> 发货进度</div>
        <template v-if="order.is_legacy_history">
          <div class="kpi-value">{{ shipmentStatusText(order.shipment_status) }}</div>
          <div class="kpi-sub">{{ order.legacy_shipping && order.legacy_shipping.shipped_at ? date(order.legacy_shipping.shipped_at) : '旧系统发货记录' }}</div>
        </template>
        <template v-else-if="shipmentProgress.total > 0">
          <div class="kpi-value">{{ numberText(shipmentProgress.shipped) }}<small class="kpi-of">/ {{ numberText(shipmentProgress.total) }} 需发</small></div>
          <div class="kpi-bar"><i :style="{ width: shipmentProgress.percent + '%' }" /></div>
          <div class="kpi-sub">{{ shipmentProgress.text }}</div>
        </template>
        <template v-else>
          <div class="kpi-value text-muted">无需发货</div>
          <div class="kpi-sub">本订单没有实物商品</div>
        </template>
      </div>
      <div class="kpi-card">
        <div class="kpi-label"><i class="el-icon-time" /> 要求交期</div>
        <div class="kpi-value" :class="{ 'text-muted': !order.required_delivery_date }">{{ dateOnly(order.required_delivery_date) }}</div>
        <div class="kpi-sub">下单 {{ date(orderTime) }} · 优先级 {{ priorityText(order) }}</div>
      </div>
    </div>

    <!-- 核心基本信息两栏平衡卡片 (消除冗余与空态割裂) -->
    <div class="overview-layout">
      <!-- 订单基本信息 -->
      <section class="detail-card">
        <div class="card-head">
          <div class="card-title"><i class="el-icon-document" /> 订单基本信息</div>
          <el-button v-if="changes.total" type="text" size="mini" @click="scrollToChanges">查看变更历史 ({{ changes.total }})</el-button>
        </div>
        <div class="kv-grid">
          <div class="kv-item">
            <span class="kv-label">销售人员</span>
            <span class="kv-value font-medium">{{ (order.sales_user && order.sales_user.display_name) || (order.sales_user_legacy_id ? `账号 ${order.sales_user_legacy_id}` : '-') }}</span>
          </div>
          <div class="kv-item">
            <span class="kv-label">创建者</span>
            <span class="kv-value font-medium">{{ (order.creator && order.creator.display_name) || (order.created_by_legacy_id ? `账号 ${order.created_by_legacy_id}` : '-') }}</span>
          </div>
          <div class="kv-item">
            <span class="kv-label">订单来源</span>
            <span class="kv-value">{{ orderSourceText }}</span>
          </div>
          <div class="kv-item">
            <span class="kv-label">贸易类型</span>
            <span class="kv-value">{{ order.trade_type === 'foreign' ? '外贸出口' : '国内贸易' }}</span>
          </div>
          <div class="kv-item">
            <span class="kv-label">成交平台</span>
            <span class="kv-value">{{ order.platform_label || '-' }}</span>
          </div>
          <div class="kv-item">
            <span class="kv-label">当前版本</span>
            <span class="kv-value font-semibold">V{{ currentVersion }}</span>
          </div>
          <div class="kv-item">
            <span class="kv-label">原始单号</span>
            <span class="kv-value font-mono">{{ originalOrderNo || '-' }}</span>
          </div>
          <div class="kv-item">
            <span class="kv-label">优先级</span>
            <span class="kv-value">
              <el-tag size="mini" :type="priorityTagType(order.priority)">{{ priorityText(order) }}</el-tag>
              <small v-if="order.priority_adjusted_by_name" class="text-muted">{{ order.priority_adjusted_by_name }} 调整{{ order.priority_reason ? `：${order.priority_reason}` : '' }}</small>
              <el-button v-if="!order.is_legacy_history && order.allowed_actions && order.allowed_actions.adjust_priority" type="text" size="mini" @click="openPriority">调整</el-button>
            </span>
          </div>
          <div class="kv-item">
            <span class="kv-label">生产确认状态</span>
            <span class="kv-value"><el-tag size="mini" :type="statusTag(order.production_confirm_status)">{{ order.order_status === 'cancelled' ? '-' : statusText(order.production_confirm_status) }}</el-tag></span>
          </div>
          <div class="kv-item">
            <span class="kv-label">付款方式</span>
            <span class="kv-value font-medium">{{ order.payment_method_name || (order.payment_method_snapshot && order.payment_method_snapshot.method_name) || order.pay_type || '-' }}</span>
          </div>
          <div class="kv-item">
            <span class="kv-label">付款条件</span>
            <span class="kv-value">{{ (order.funding_status && order.funding_status.policy_name) || '未配置' }}<small v-if="order.funding_status && order.funding_status.credit_shipment_enabled" class="kv-hint">账期发货</small></span>
          </div>
          <div v-if="platformPayment || (order.funding_status && order.funding_status.platform_payment_eligible)" class="kv-item">
            <span class="kv-label">平台付款确认</span>
            <span class="kv-value">
              <el-tag size="mini" :type="platformPayment ? 'success' : 'info'">{{ platformPayment ? '已确认平台付款' : '未确认平台付款' }}</el-tag>
              <el-button v-if="!order.is_legacy_history && order.allowed_actions && order.allowed_actions.platform_payment_confirm" type="text" size="mini" @click="openRelatedRoute({ path: `/sales/orders/${order.id}/edit`, query: { platform_payment: '1' } })">前往核对</el-button>
            </span>
            <small v-if="platformPayment" class="text-muted">{{ platformPayment.confirmed_by }} · {{ date(platformPayment.confirmed_at) }}</small>
          </div>
          <div class="kv-item">
            <span class="kv-label">备货组成</span>
            <span class="kv-value">{{ order.order_status === 'cancelled' ? '-' : (order.fulfillment_composition_label || '-') }}</span>
          </div>
          <div class="kv-item">
            <span class="kv-label">加急 / 延期</span>
            <span class="kv-value">
              <el-tag v-if="order.is_urgent" size="mini" type="danger">加急订单</el-tag>
              <el-tag v-if="order.is_delay" size="mini" type="warning">延期发货：{{ dateOnly(order.delay_date) }}</el-tag>
              <span v-if="!order.is_urgent && !order.is_delay" class="text-muted">正常</span>
            </span>
          </div>
          <div class="kv-item">
            <span class="kv-label">订单共享</span>
            <span class="kv-value">
              <template v-if="order.is_share">
                <span v-if="(order.share_users || []).length" class="share-users-tags">
                  <el-tag v-for="user in (order.share_users || [])" :key="user.user_id" size="mini" type="info">{{ user.display_name }}</el-tag>
                </span>
                <span v-else class="text-muted">已开启共享</span>
              </template>
              <span v-else class="text-muted">未开启共享</span>
            </span>
          </div>
          <div v-if="order.order_status !== 'cancelled' && order.funding_status && order.funding_status.agreed_deposit_supported" class="kv-item">
            <span class="kv-label">约定定金</span>
            <span class="kv-value">
              <template v-if="order.funding_status.production_required_amount !== undefined">
                {{ money(order.funding_status.production_required_amount) }}
                <small style="color: #909399">{{ order.funding_status.deposit_source === 'agreed' ? '（与客户约定）' : '（按付款条件默认）' }}</small>
              </template>
              <template v-else>{{ order.funding_status.deposit_source === 'agreed' ? '与客户约定' : '按付款条件默认' }}</template>
              <el-button v-if="!order.is_legacy_history && order.allowed_actions && order.allowed_actions.edit_agreed_deposit" type="text" size="mini" :loading="depositSaving" @click="editAgreedDeposit">修改</el-button>
            </span>
          </div>
          <div class="kv-item kv-item--full">
            <span class="kv-label">订单备注</span>
            <span class="kv-value remark-text" :class="{ 'text-muted': !order.remark }">{{ order.remark || '无备注' }}</span>
          </div>
        </div>
      </section>

      <!-- 客户与收货物流 -->
      <section ref="deliverySection" class="detail-card">
        <div class="card-head">
          <div class="card-title"><i class="el-icon-truck" /> 客户与收货物流</div>
        </div>
        <div class="kv-grid">
          <div class="kv-item">
            <span class="kv-label">客户名称</span>
            <span class="kv-value font-semibold">{{ order.customer_name || '-' }}</span>
          </div>
          <div class="kv-item">
            <span class="kv-label">客户类型</span>
            <span class="kv-value">{{ order.customer_kind === 'enterprise' ? '企业客户' : '个人客户' }}</span>
          </div>
          <div class="kv-item">
            <span class="kv-label">联系人</span>
            <span class="kv-value">{{ order.contact_name || (order.customer_snapshot && order.customer_snapshot.contact && order.customer_snapshot.contact.name) || '-' }}</span>
          </div>
          <div class="kv-item">
            <span class="kv-label">联系电话</span>
            <span class="kv-value font-mono">{{ order.customer_phone || order.contact_phone || '-' }}</span>
          </div>
          <div class="kv-item">
            <span class="kv-label">平台买家 ID</span>
            <span class="kv-value font-mono">{{ order.platform_buyer_id || (order.customer_snapshot && order.customer_snapshot.platform_buyer_id) || '-' }}</span>
          </div>
          <div class="kv-item">
            <span class="kv-label">配送方式</span>
            <span class="kv-value">
              <el-tag size="mini" :type="(order.shipping_snapshot && order.shipping_snapshot.is_self_pickup) ? 'warning' : 'info'">
                {{ (order.shipping_snapshot && order.shipping_snapshot.is_self_pickup) ? '客户自提' : '快递/物流承运' }}
              </el-tag>
            </span>
          </div>
          <div v-if="!(order.shipping_snapshot && order.shipping_snapshot.is_self_pickup)" class="kv-item">
            <span class="kv-label">客户指定物流</span>
            <span class="kv-value">{{ shippingCarrierName }}<small v-if="!order.is_legacy_history && shippingCarrierName !== '-'" class="kv-hint">发货时预填，可改</small></span>
          </div>
          <div v-if="order.customer_snapshot && order.customer_snapshot.name && order.customer_snapshot.name !== order.customer_name" class="kv-item">
            <span class="kv-label">客户历史快照</span>
            <span class="kv-value text-muted">{{ order.customer_snapshot.name }}</span>
          </div>
          <div v-if="order.shipping_snapshot && order.shipping_snapshot.customer_logistics_note" class="kv-item kv-item--full">
            <span class="kv-label">客户物流备注</span>
            <span class="kv-value text-muted">{{ order.shipping_snapshot.customer_logistics_note }}</span>
          </div>
          <!-- 详细收货地址 (全宽卡片) -->
          <div class="kv-item kv-item--full address-box">
            <span class="kv-label"><i class="el-icon-location-outline" /> 收货地址</span>
            <span class="kv-value address-text">{{ order.full_address || order.address || '-' }}</span>
          </div>
          <!-- 外贸附加单据字段 -->
          <template v-if="order.trade_type === 'foreign'">
            <div class="kv-item kv-item--full foreign-box">
              <span class="kv-label">外贸物流参数</span>
              <span class="kv-value">
                件数: {{ (order.logistics_snapshot && order.logistics_snapshot.pcs) || '-' }} | 
                毛重: {{ (order.logistics_snapshot && order.logistics_snapshot.gw) || '-' }} | 
                体积: {{ (order.logistics_snapshot && order.logistics_snapshot.vol) || '-' }}
              </span>
            </div>
            <div class="kv-item kv-item--full foreign-box">
              <span class="kv-label">关键节点</span>
              <span class="kv-value">
                截单: {{ dateOnly(order.logistics_snapshot && order.logistics_snapshot.si_date) }} | 
                截关: {{ dateOnly(order.logistics_snapshot && order.logistics_snapshot.cy_date) }} | 
                货好: {{ dateOnly(order.logistics_snapshot && order.logistics_snapshot.cargo_ready_date) }}
              </span>
            </div>
          </template>
        </div>
        <div class="dispatch-records">
          <div class="dispatch-records-head">
            <b>发货记录</b>
            <el-button v-if="!order.is_legacy_history && $can('sales_order.shipment.view') && dispatchRecords.length" type="text" size="mini" @click="openRelatedRoute({ path: '/sales/shipments', query: { sales_order_id: order.id } })">查看发货单</el-button>
          </div>
          <template v-if="order.is_legacy_history">
            <el-table v-if="order.legacy_shipping" :data="[order.legacy_shipping]" size="mini" border>
              <el-table-column label="快递公司" min-width="100"><template slot-scope="{row}">{{ row.carrier_name || '-' }}</template></el-table-column>
              <el-table-column label="运单号" min-width="130"><template slot-scope="{row}"><span class="font-mono">{{ row.tracking_no || '-' }}</span></template></el-table-column>
              <el-table-column label="发货时间" min-width="140"><template slot-scope="{row}">{{ date(row.shipped_at) }}</template></el-table-column>
              <el-table-column label="物流凭证" min-width="100">
                <template slot-scope="{row}">
                  <el-button v-for="(file, index) in row.images || []" :key="index" type="text" size="mini" class="legacy-shipping-file" @click="$refs.filePreview.open({ file, src: file.url, downloadUrl: file.url })">
                    凭证 {{ index + 1 }}
                  </el-button>
                  <span v-if="!(row.images || []).length" class="text-muted">-</span>
                </template>
              </el-table-column>
            </el-table>
            <div v-else class="dispatch-empty text-muted">旧系统未记录物流信息</div>
          </template>
          <template v-else>
            <el-table v-if="dispatchRecords.length" :data="dispatchRecords" size="mini" border>
              <el-table-column label="发货批次 / 方式" min-width="124">
                <template slot-scope="{row}"><div class="font-mono">{{ row.dispatch_no }}</div>{{ row.delivery_mode === 'pickup' ? '提货' : '发货' }} · {{ row.package_count }} 个包裹</template>
              </el-table-column>
              <el-table-column label="快递公司 / 运单号" min-width="124">
                <template slot-scope="{row}"><div>{{ row.carrier_name || (row.delivery_mode === 'pickup' ? '-' : '未填写') }}</div><span class="font-mono">{{ row.tracking_no || (row.delivery_mode === 'pickup' ? '-' : '未填写') }}</span></template>
              </el-table-column>
              <el-table-column label="发货时间" min-width="126"><template slot-scope="{row}">{{ date(row.dispatched_at) }}<div v-if="row.operator_name" class="text-muted">{{ row.operator_name }}</div></template></el-table-column>
          </el-table>
          <div v-else class="dispatch-empty text-muted">未发货。实际快递公司和运单号在每次发货时填写。</div>
          <div v-if="dispatchRecords.length > 1" class="dispatch-empty text-muted">共 {{ dispatchRecords.length }} 次发货 · {{ dispatchPackageCount }} 个包裹</div>
          </template>
        </div>
      </section>
    </div>

    <!-- 订单行商品明细表格 -->
    <section ref="orderLinesCard" class="detail-card order-lines-card">
      <div class="card-head">
        <div class="card-title">
          <i class="el-icon-goods" /> 订单商品明细
          <span class="title-sub-count">共 {{ (order.lines || []).length }} 项商品</span>
          <el-button v-if="canViewOperationNotes" type="text" size="mini" icon="el-icon-edit" class="operation-note-link" @click="openOperationNotes">工序备注</el-button>
          <span v-if="totalLineFilesCount" class="title-sub-count title-sub-count--drawing">图纸资料 {{ totalLineFilesCount }} 份</span>
        </div>
        <el-button
          v-if="linesWithFilesCount"
          type="text"
          size="mini"
          @click="toggleAllLineDrawings"
        >
          {{ allFileLinesExpanded ? '收起图纸明细' : `展开有图纸行 (${linesWithFilesCount})` }}
        </el-button>
      </div>
      <el-table
        ref="orderLinesTable"
        :key="compactOrderLines ? 'compact' : 'wide'"
        :data="order.lines || []"
        row-key="id"
        :expand-row-keys="expandedLineRowKeys"
        border
        size="mini"
        class="clean-order-table"
        highlight-current-row
        @expand-change="onLineExpandChange"
      >
        <el-table-column type="expand" width="42">
          <template slot-scope="{row, $index}">
            <div class="line-expand-box">
              <div class="line-expand-head">
                <span class="line-badge">行 {{ row.line_no || ($index + 1) }}</span>
                <span class="line-prod">{{ row.product_name }}</span>
                <span class="line-sku text-muted">/ {{ row.sku_name }}</span>
                <span class="line-expand-sub">订单行详细扩展信息</span>
              </div>

              <!-- 订单行详情：一块三列信息，数量进度已在表格列中直接显示 -->
              <div class="line-expand-compact">
                <div class="expand-kv"><span class="lbl">销售单位</span><span class="val">{{ row.unit_name_snapshot || '-' }}</span></div>
                <div class="expand-kv"><span class="lbl">库存物料</span><span class="val">{{ lineItem(row).item_name || '-' }} <small v-if="lineItem(row).item_code" class="text-muted font-mono">({{ lineItem(row).item_code }})</small></span></div>
                <div class="expand-kv"><span class="lbl">换算</span><span class="val font-mono">{{ row.item_base_unit_name_snapshot && row.fulfillment_factor_snapshot ? `1 ${row.unit_name_snapshot || ''} = ${Number(row.fulfillment_factor_snapshot)} ${row.item_base_unit_name_snapshot}` : '无需换算' }}</span></div>
                <div class="expand-kv"><span class="lbl">定制类型</span><span class="val">{{ row.is_special_customized ? '特殊定制' : (row.is_customized ? '普通定制' : '标准配置') }}</span></div>
                <template v-if="lineBomOptions[row.id].length">
                  <div v-for="option in lineBomOptions[row.id]" :key="option.code" class="expand-kv">
                    <span class="lbl">{{ option.name }}</span><span class="val">{{ option.text }}</span>
                  </div>
                </template>
                <template v-else>
                  <div class="expand-kv"><span class="lbl">工作电压</span><span class="val">{{ row.electric || '未选' }}</span></div>
                  <div class="expand-kv"><span class="lbl">原水泵</span><span class="val">{{ row.need_pump === true ? '需要' : (row.need_pump === false ? '不需要' : '未配置') }}</span></div>
                </template>
                <div class="expand-kv"><span class="lbl">报价有效期</span><span class="val">{{ (row.configuration_snapshot && row.configuration_snapshot.valid_days) ? `${row.configuration_snapshot.valid_days} 天` : '未设定' }}</span></div>
                <div class="expand-kv"><span class="lbl">库存余额</span><span class="val">{{ lineLockQuantities(row).requires_delivery ? `${numberText(lineLockQuantities(row).inventory_on_hand_qty)} ${row.unit_name_snapshot || ''}` : '—' }}</span></div>
                <div class="expand-kv"><span class="lbl">行备注</span><span class="val" :class="{ 'text-muted': !row.remark }">{{ row.remark || '无' }}</span></div>
                <div v-if="(row.configuration_snapshot && row.configuration_snapshot.special_custom_description) || row.customization_description" class="expand-kv expand-kv--full"><span class="lbl">定制说明</span><span class="val">{{ (row.configuration_snapshot && row.configuration_snapshot.special_custom_description) || row.customization_description }}</span></div>
              </div>

              <!-- 本行图纸与技术附件表格 -->
              <div class="line-expand-drawing-section">
                <sales-order-confirmed-drawings :line="row" :order-id="order.id" :customer-id="order.customer_id" :opportunity-id="order.opportunity_id" />
                <div class="drawing-section-title">
                  <i class="el-icon-paperclip" /> 本行设计图纸与技术附件
                  <span class="title-sub-count">共 {{ lineFiles(row).length }} 份</span>
                </div>
                <el-table :data="lineFiles(row)" border size="mini" empty-text="暂无图纸或技术附件" class="line-inline-file-table">
                  <el-table-column prop="file_name" label="文件名称" min-width="124">
                    <template slot-scope="scope">
                      <i class="el-icon-document text-muted" /> {{ scope.row.file_name }}
                      <div class="text-muted">V{{ scope.row.version_no || 1 }} · {{ fileSize(scope.row.file_size) }}</div>
                    </template>
                  </el-table-column>
                  <el-table-column label="说明 / 上传信息" min-width="126">
                    <template slot-scope="scope">{{ scope.row.remark || statusText(scope.row.file_type) }}<div class="text-muted">{{ scope.row.uploaded_by || '-' }} / {{ date(scope.row.uploaded_at) }}</div></template>
                  </el-table-column>
                  <el-table-column label="操作" width="136" align="center">
                    <template slot-scope="scope">
                      <el-button v-if="scope.row.attachment_id && previewable(scope.row)" type="text" size="mini" @click="previewAttachment(scope.row)">预览</el-button>
                      <el-button v-if="scope.row.attachment_id && scope.row.can_download !== false" type="text" size="mini" @click="downloadAttachment(scope.row)">下载</el-button>
                      <el-button v-if="canDeleteAttachment(scope.row)" type="text" size="mini" class="danger-link" @click="deleteAttachment(scope.row)">删除</el-button>
                      <span v-if="!scope.row.attachment_id" class="text-muted">-</span>
                    </template>
                  </el-table-column>
                </el-table>
              </div>
            </div>
          </template>
        </el-table-column>
        <template v-if="compactOrderLines">
          <el-table-column label="商品 / 规格 / 物料" min-width="140">
            <template slot-scope="{row, $index}">
              <div class="product-title">{{ row.line_no || ($index + 1) }} · {{ row.product_name }}</div>
              <div class="sku-subtitle">{{ row.sku_name }}</div>
              <div v-if="lineItem(row).status === 'matched'">{{ lineItem(row).item_name }} <span class="font-mono item-code-text">{{ lineItem(row).item_code }}</span></div>
              <span v-else-if="lineItem(row).status === 'not_required'" class="text-muted">无需 Item</span>
              <span v-else class="item-abnormal">Item 异常 · {{ lineItem(row).message }}</span>
              <div v-if="row.remark" class="text-muted">备注 · {{ row.remark }}</div>
            </template>
          </el-table-column>
          <el-table-column label="数量 / 单价 / 小计" min-width="118" align="right">
            <template slot-scope="{row}">
              <div>{{ row.order_qty }} {{ row.unit_name_snapshot }}<small v-if="row.commercial_role === 'gift'" class="text-muted"> 赠送</small></div>
              <div class="font-mono price-cell">{{ money(row.unit_price) }}</div>
              <b class="font-mono amount-cell" :class="{ 'item-abnormal': lineAmount(row) < 0 }">{{ money(lineAmount(row)) }}</b>
            </template>
          </el-table-column>
          <el-table-column label="备货 / 发货" min-width="105">
            <template slot-scope="{row}">
              <div>{{ row.fulfillment_type === 'mixed' ? '混合履约' : statusText(row.fulfillment_type) }}</div>
              <div>已发 {{ lineQty(row, 'shipped_qty') }} · 待发 {{ lineQty(row, 'pending_fulfillment_qty') }}</div>
              <div>已锁 {{ lineQty(row, 'locked_inventory_qty') }} · 待补 {{ lineShortText(row) }}</div>
              <span class="text-muted" :title="row.line_status === 'fulfillment_blocked' ? `确认时状态：${statusText(row.line_status)}` : undefined">{{ processingStatusText(row) }}</span>
            </template>
          </el-table-column>
        </template>
        <template v-else>
        <el-table-column label="行号" width="55" align="center">
          <template slot-scope="{row, $index}"><span class="line-index">{{ row.line_no || ($index + 1) }}</span></template>
        </el-table-column>
        <el-table-column prop="product_name" label="产品名称" width="155" show-overflow-tooltip>
          <template slot-scope="{row}">
            <span class="product-title">{{ row.product_name }}</span>
          </template>
        </el-table-column>
        <el-table-column prop="sku_name" label="SKU规格" width="145" show-overflow-tooltip>
          <template slot-scope="{row}">
            <span class="sku-subtitle">{{ row.sku_name }}</span>
          </template>
        </el-table-column>
        <el-table-column label="系统物料编码" width="120" show-overflow-tooltip>
          <template slot-scope="{row}">
            <span v-if="lineItem(row).status === 'matched'" class="font-mono item-code-text">{{ lineItem(row).item_code }}</span>
            <el-tag v-else-if="lineItem(row).status === 'not_required'" size="mini" type="info">无需 Item</el-tag>
            <el-tag v-else size="mini" type="danger">Item 异常</el-tag>
          </template>
        </el-table-column>
        <el-table-column label="系统物料名称" width="140" show-overflow-tooltip>
          <template slot-scope="{row}">
            <span v-if="lineItem(row).status === 'matched'">{{ lineItem(row).item_name }}</span>
            <span v-else-if="lineItem(row).status === 'not_required'" class="text-muted">—</span>
            <span v-else class="item-abnormal">{{ lineItem(row).message }}</span>
          </template>
        </el-table-column>
        <el-table-column prop="order_qty" label="订单数量" width="88" align="left">
          <template slot-scope="{row}">
            <b class="font-mono">{{ row.order_qty }}</b>
          </template>
        </el-table-column>
        <el-table-column label="销售单价" width="100" align="left">
          <template slot-scope="{row}">
            <span class="font-mono price-cell">{{ money(row.unit_price) }}<small v-if="row.commercial_role === 'gift'" class="text-muted"> 赠送</small></span>
          </template>
        </el-table-column>
        <el-table-column label="小计金额" width="115" align="left">
          <template slot-scope="{row}">
            <b class="font-mono amount-cell" :style="lineAmount(row) < 0 ? 'color:#dc2626' : ''">{{ money(lineAmount(row)) }}</b>
          </template>
        </el-table-column>
        <el-table-column label="已发" width="64" align="right">
          <template slot-scope="{row}"><span class="font-mono">{{ lineQty(row, 'shipped_qty') }}</span></template>
        </el-table-column>
        <el-table-column label="待发" width="64" align="right">
          <template slot-scope="{row}"><b class="font-mono">{{ lineQty(row, 'pending_fulfillment_qty') }}</b></template>
        </el-table-column>
        <el-table-column label="已锁" width="64" align="right">
          <template slot-scope="{row}"><span class="font-mono">{{ lineQty(row, 'locked_inventory_qty') }}</span></template>
        </el-table-column>
        <el-table-column label="待补" width="86" align="right">
          <template slot-scope="{row}"><span class="font-mono orange">{{ lineShortText(row) }}</span></template>
        </el-table-column>
        </template>
        <el-table-column label="配置摘要" :min-width="compactOrderLines ? 114 : 180">
          <template slot-scope="{row}">
            <div class="config-tags-cell">
              <el-tag v-if="row.is_customized" size="mini" effect="plain">定制</el-tag>
              <el-tag v-if="row.is_special_customized" size="mini" type="danger" effect="plain">特殊定制</el-tag>
              <template v-if="lineBomOptions[row.id].length">
                <span v-for="option in lineBomOptions[row.id]" :key="option.code" class="bom-option-tag">
                  <span>{{ option.name }}：</span><span>{{ option.text }}</span>
                </span>
              </template>
              <template v-else>
                <el-tag v-if="row.electric" size="mini" type="info" effect="plain">{{ row.electric }}</el-tag>
                <el-tag v-if="row.need_pump === true" size="mini" type="success" effect="plain">原水泵: 需要</el-tag>
                <el-tag v-else-if="row.need_pump === false" size="mini" type="info" effect="plain">原水泵: 不需要</el-tag>
              </template>
              <el-tag v-for="(cut,index) in ((row.configuration_snapshot || {}).cut_requirements || [])" :key="`${cut.component_item_id}-${index}`" size="mini" type="warning" effect="plain">{{ cut.component_item_name }} {{ Number(cut.cut_length_mm).toLocaleString('zh-CN') }}mm × {{ Number(cut.piece_qty).toLocaleString('zh-CN') }}段</el-tag>
              <span v-if="!lineBomOptions[row.id].length && !row.is_customized && !row.is_special_customized && !row.electric && !row.need_pump && row.need_pump !== false && !((row.configuration_snapshot || {}).cut_requirements || []).length" class="text-muted">标准配置</span>
            </div>
          </template>
        </el-table-column>
        <el-table-column label="图纸附件" width="84" align="center">
          <template slot-scope="{row}">
            <button
              type="button"
              class="drawing-count-badge is-clickable"
              :class="{ 'has-files': lineDrawingCount(row) > 0 }"
              title="点击展开/收起本行图纸与技术附件"
              @click.stop="toggleLineDrawingExpand(row)"
            >
              <i v-if="lineDrawingCount(row) > 0" class="el-icon-paperclip" />
              {{ lineDrawingCount(row) }}
              <i :class="isLineDrawingExpanded(row) ? 'el-icon-arrow-up' : 'el-icon-arrow-down'" class="drawing-badge-arrow" />
            </button>
          </template>
        </el-table-column>
        <template v-if="!compactOrderLines">
        <el-table-column label="备货方式" width="92" align="center">
          <template slot-scope="{row}">
            <el-tag size="mini" :type="statusTag(row.fulfillment_type)">{{ row.fulfillment_type === 'mixed' ? '混合履约' : statusText(row.fulfillment_type) }}</el-tag>
          </template>
        </el-table-column>
        <el-table-column prop="remark" label="行备注" min-width="110" show-overflow-tooltip>
          <template slot-scope="{row}">
            <span :class="{ 'text-muted': !row.remark }">{{ row.remark || '-' }}</span>
          </template>
        </el-table-column>
        <el-table-column label="处理状态" width="100" align="center">
          <template slot-scope="{row}">
            <el-tag size="mini" type="info" effect="plain" :title="row.line_status === 'fulfillment_blocked' ? `确认时状态：${statusText(row.line_status)}` : undefined">{{ processingStatusText(row) }}</el-tag>
          </template>
        </el-table-column>
        </template>
      </el-table>
      <div class="order-lines-total">
        <span>运费 {{ money(order.freight_amount) }}</span>
        <span>合计 <b>{{ money(order.total_amount) }}</b></span>
      </div>
    </section>

    <!-- 合同附件（公共整单附件，合入订单信息） -->
    <section ref="contractAttachmentSection" class="detail-card attachments-invoice-card">
      <div class="card-head is-clickable" @click="attachmentsOpen = !attachmentsOpen">
        <div class="card-title">
          <i class="el-icon-paperclip" /> {{ order.is_legacy_history ? '附件' : '附件与开票' }}
          <span class="title-sub-count">合同附件 {{ contractFiles.length }} 个</span>
          <span v-if="canViewInvoice" class="title-sub-count">开票申请 {{ invoiceRequestCount }} 笔</span>
          <span v-if="invoicePendingCount" class="title-sub-count title-sub-count--orange">{{ invoicePendingCount }} 笔待开票</span>
        </div>
        <el-button type="text" size="mini">{{ attachmentsOpen ? '收起' : '展开' }}<i :class="attachmentsOpen ? 'el-icon-arrow-up' : 'el-icon-arrow-down'" /></el-button>
      </div>
      <div v-show="attachmentsOpen" class="attachments-invoice-body">
      <h4 class="sub-section-title">合同附件</h4>
      <div v-if="contractFiles.length" class="compact-file-list">
        <div v-for="file in contractFiles" :key="file.attachment_id || file.file_hash || file.file_name" class="compact-file-row">
          <div class="compact-file-main">
            <b :title="file.file_name"><i class="el-icon-document" /> {{ file.file_name }}</b>
            <span>{{ statusText(file.file_type || 'other') }} · V{{ file.version_no || 1 }} · {{ fileSize(file.file_size) }} · {{ file.uploaded_by || '-' }} · {{ date(file.uploaded_at) }} · {{ statusText(file.status || 'active') }}</span>
          </div>
          <div class="compact-file-actions">
            <el-button v-if="file.attachment_id && previewable(file)" type="text" size="mini" @click="previewAttachment(file)">预览</el-button>
            <el-button v-if="file.attachment_id && file.can_download !== false" type="text" size="mini" @click="downloadAttachment(file)">下载</el-button>
            <el-button v-if="canDeleteAttachment(file)" type="text" size="mini" class="danger-link" @click="deleteAttachment(file)">删除</el-button>
            <span v-if="!file.attachment_id" class="text-muted">历史记录</span>
          </div>
        </div>
      </div>
      <div v-else class="contract-empty-inline text-muted">
        <i class="el-icon-folder-opened" /> 暂无合同附件
      </div>
      <div v-if="canViewInvoice" ref="invoiceSection" class="order-invoice-inline">
        <h4 class="sub-section-title">开票信息</h4>
        <sales-order-invoice-panel v-if="order.id" :key="order.id" ref="invoicePanel" :order-id="order.id" @loaded="onInvoiceLoaded" @availability="onInvoiceAvailability" />
      </div>
      </div>
    </section>

    <!-- 审核进度条 (存在审核任务时展开) -->
    <section v-if="!order.is_legacy_history && order.approval_task" class="detail-card approval-progress-strip">
      <div class="approval-status-block">
        <h3><i class="el-icon-s-check" /> 审核状态与进度</h3>
        <div>
          <span>审核状态：<el-tag size="mini" :type="approvalStatusTag(order.approval_task.task_status)">{{ approvalStatusText(order.approval_task.task_status) }}</el-tag></span>
          <span>Candidate：<b>V{{ (order.approval_task.business_snapshot && order.approval_task.business_snapshot.candidate_version) || '-' }}</b></span>
          <span>审核结果：<b>{{ order.approval_task.task_status === 'APPROVED' ? '已通过' : order.approval_task.task_status === 'REJECTED' ? '已驳回' : '—' }}</b></span>
        </div>
        <p>本页仅展示审核状态、结果与进度，不在订单内执行审核。</p>
      </div>
      <div class="approval-node-progress">
        <div v-for="(node, index) in orderApprovalSteps" :key="node.key" class="approval-node" :class="node.state">
          <i v-if="index" class="connector" />
          <em><i v-if="node.state==='done'" class="el-icon-check" /><template v-else>{{ index+1 }}</template></em>
          <b>{{ node.name }}</b>
        </div>
      </div>
      <div class="approval-current">
        <span>当前等待：</span>
        <b>{{ orderApprovalCurrent }}</b>
        <el-button type="text" size="mini" @click="openRelatedRoute(`/approvals/tasks/${order.approval_task.id}`)">
          进入审核中心 <i class="el-icon-right" />
        </el-button>
      </div>
    </section>

        </el-tab-pane>
        <el-tab-pane v-if="$can('sales_order.view') && (!order.is_legacy_history || $can('production.work_order.view'))" name="production">
          <span slot="label"><i class="el-icon-s-order" /> 生产与发货进度</span>
          <legacy-order-history v-if="order.is_legacy_history && activeTab === 'production' && order.id && $can('production.work_order.view')" ref="legacyHistory" :order-id="order.id" />
          <order-progress
            v-if="!order.is_legacy_history && activeTab === 'production' && order.id"
            ref="orderProgress"
            :order-id="order.id"
            @show-work-orders="loadWorkOrders()"
            @open-drawing="openProgressDrawing"
          >
            <template slot="work-orders">
              <el-table v-loading="workOrderLoading" :data="workOrders" size="small" border :empty-text="workOrderEmptyText">
                <el-table-column label="工单 / 订单行" min-width="190">
                  <template slot-scope="{ row }">
                    <div class="wo-hierarchy" :style="{ paddingLeft: Math.min(row.hierarchy_depth || 0, 4) * 12 + 'px' }">
                      <span class="wo-level" :class="{ 'is-child': row.is_sub_work_order }">
                        <i v-if="row.is_sub_work_order" class="el-icon-bottom-right" aria-hidden="true" />
                        {{ row.is_sub_work_order ? '子工单' : '主工单' }}
                        <template v-if="row.hierarchy_depth > 1"> · {{ row.hierarchy_depth }} 级</template>
                      </span>
                      <span v-if="row.sales_order_line_no">第 {{ row.sales_order_line_no }} 行</span>
                      <template v-if="$can('production.work_order.view') && row.work_order_no">
                        <el-button type="text" class="font-mono wo-link" @click="openRelatedRoute(`/production/work-orders/${row.id}`)">
                          {{ row.work_order_no }}
                        </el-button>
                        <small v-if="row.parent_work_order_no">上级 {{ row.parent_work_order_no }}</small>
                      </template>
                    </div>
                  </template>
                </el-table-column>
                <el-table-column label="产品 / 计划数量" min-width="140">
                  <template slot-scope="{ row }">
                    {{ row.product_name || row.item_name }} × {{ Number(row.planned_qty) }} {{ row.unit_name || '' }}
                  </template>
                </el-table-column>
                <el-table-column label="状态 / 计划完工" min-width="114">
                  <template slot-scope="{ row }">
                    <el-tag size="mini" :type="row.status === 'cancelled' ? 'info' : (row.status === 'paused' ? 'warning' : 'success')">{{ row.status_label }}</el-tag>
                    <div>{{ row.planned_finish_date || '-' }}</div>
                  </template>
                </el-table-column>
                <el-table-column label="工序进度 / 卡点" min-width="160">
                  <template slot-scope="{ row }">
                    <span v-for="(p, i) in row.progress" :key="i" class="wo-step">{{ p.operation_name }} {{ Number(p.completed_qty) }}/{{ Number(p.planned_qty) }}</span>
                    <span v-if="!row.progress.length">-</span>
                    <div v-if="row.stuck_reason" class="wo-stuck">{{ row.stuck_reason }}</div>
                  </template>
                </el-table-column>
              </el-table>
            </template>
          </order-progress>
          <sales-order-change-labor v-if="!order.is_legacy_history && activeTab === 'production' && order.id && $can('production.work_order.view')" ref="changeLabor" :order-id="order.id" />
        </el-tab-pane>
        <el-tab-pane v-if="!order.is_legacy_history && $can('sales_order.view')" label="采购关联" name="finance">
          <div class="tab-pane-content"><sales-order-finance-panel v-if="activeTab === 'finance' && order.id" ref="financePanel" :order-id="order.id" /></div>
        </el-tab-pane>

        <!-- 售后：本订单售后单 + 可售后商品 -->
        <el-tab-pane v-if="!order.is_legacy_history && $can('aftersales.view')" name="aftersales">
          <span slot="label"><i class="el-icon-service" /> 售后<template v-if="order.aftersales_open_count > 0"><em class="tab-badge-num">{{ order.aftersales_open_count }}</em></template></span>
          <div class="tab-pane-content">
            <template v-if="!hasShippedQty && !aftersales.rows.length">
              <div class="as-empty">订单尚未发货，暂无可售后商品。未发货的修改走订单变更。</div>
            </template>
            <template v-else>
              <div class="section-title-row aftersales-heading" style="margin-bottom:10px">
                <div><h4>本订单售后</h4></div>
                <el-button v-if="canCreateAftersales" size="small" type="success" plain icon="el-icon-plus" @click="$refs.caseForm.open()">新建售后单</el-button>
              </div>
              <div v-if="!aftersales.loading && !aftersales.rows.length" class="as-empty">暂无售后记录</div>
              <el-table v-else :key="compactAftersales ? 'as-compact' : 'as-wide'" v-loading="aftersales.loading" :data="aftersales.rows" border size="mini" class="order-aftersales-table">
                <el-table-column label="售后单号" :min-width="compactAftersales ? 124 : 150">
                  <template slot-scope="{ row }">
                    <span class="font-mono">{{ row.case_no }}</span>
                    <div v-if="compactAftersales" class="text-muted">{{ date(row.created_at) }}</div>
                  </template>
                </el-table-column>
                <el-table-column label="问题" :min-width="compactAftersales ? 134 : 140">
                  <template slot-scope="{ row }">
                    {{ aftersalesLabel(row, 'issue_type') }}
                    <div v-if="compactAftersales" class="text-muted as-description">{{ row.description || '—' }}</div>
                  </template>
                </el-table-column>
                <el-table-column v-if="!compactAftersales" label="问题描述" min-width="200"><template slot-scope="{ row }"><div class="as-description">{{ row.description || '—' }}</div></template></el-table-column>
                <el-table-column prop="items_summary" label="涉及商品" :min-width="compactAftersales ? 100 : 160" />
                <el-table-column label="处理" :width="compactAftersales ? 80 : 100">
                  <template slot-scope="{ row }">
                    <el-tag v-for="t in row.action_types" :key="t" size="mini" class="as-action-tag">{{ aftersalesActionLabel(t) }}</el-tag>
                    <span v-if="!(row.action_types || []).length" class="muted">未定</span>
                  </template>
                </el-table-column>
                <el-table-column :label="compactAftersales ? '状态 / 负责人' : '状态'" :width="compactAftersales ? 108 : 86">
                  <template slot-scope="{ row }">
                    <el-tag size="mini" :type="asStatusTag(row.status)">{{ asStatusLabel(row.status) }}</el-tag>
                    <div v-if="compactAftersales">{{ row.owner_name || '—' }}</div>
                  </template>
                </el-table-column>
                <el-table-column v-if="!compactAftersales" prop="owner_name" label="负责人" width="80" />
                <el-table-column v-if="!compactAftersales" label="创建时间" width="140"><template slot-scope="{ row }">{{ date(row.created_at) }}</template></el-table-column>
                <el-table-column label="操作" width="60"><template slot-scope="{ row }"><el-button type="text" size="mini" @click="viewAftersales(row.id)">查看</el-button></template></el-table-column>
              </el-table>

              <div class="section-title-row" style="margin:18px 0 8px"><div><h4>可售后商品</h4><p>只列已发货的数量；已在进行中售后里的设备会标出来。</p></div></div>
              <el-table :key="compactAftersales ? 'eligible-compact' : 'eligible-wide'" v-loading="eligible.loading" :data="eligible.rows" border size="mini" empty-text="暂无可售后商品" class="order-aftersales-table">
                <el-table-column prop="line_no" label="行号" width="48" />
                <el-table-column label="商品 / SKU" :min-width="compactAftersales ? 130 : 170"><template slot-scope="{ row }">{{ row.product_name || row.item_name }}<span v-if="row.sku_name" class="muted"> / {{ row.sku_name }}</span></template></el-table-column>
                <template v-if="compactAftersales">
                  <el-table-column label="发货情况" min-width="110" align="right">
                    <template slot-scope="{ row }">
                      <div>已发货 {{ row.shipped_qty }}</div>
                      <div>已补发 {{ row.reshipped_qty }}</div>
                      <div>退货占用 {{ row.returned_qty }}</div>
                    </template>
                  </el-table-column>
                  <el-table-column label="售后情况" min-width="120" align="right">
                    <template slot-scope="{ row }">
                      <div>售后中 {{ row.in_aftersales_qty }}</div>
                      <div>已完成售后 {{ row.completed_aftersales_qty }}</div>
                      <b>可售后 {{ row.available_qty }}</b>
                    </template>
                  </el-table-column>
                </template>
                <template v-else>
                  <el-table-column prop="shipped_qty" label="已发货" width="76" align="right" />
                  <el-table-column prop="reshipped_qty" label="已补发" width="76" align="right" />
                  <el-table-column prop="returned_qty" label="退货占用" width="86" align="right" />
                  <el-table-column prop="in_aftersales_qty" label="售后中" width="76" align="right" />
                  <el-table-column prop="completed_aftersales_qty" label="已完成售后" width="94" align="right" />
                  <el-table-column prop="available_qty" label="可售后" width="76" align="right" />
                </template>
                <el-table-column label="序列号" :min-width="compactAftersales ? 150 : 190"><template slot-scope="{ row }">
                  <template v-if="row.serial_tracked"><div v-for="s in row.serials" :key="s.inventory_serial_id" class="font-mono" style="line-height:20px">{{ s.serial_no }} <el-tag v-if="s.in_case" size="mini" type="warning">售后中</el-tag><el-tag v-else-if="s.completed_case" size="mini" type="info">已完成售后</el-tag></div></template>
                  <span v-else class="muted">不管理序列号</span>
                </template></el-table-column>
              </el-table>
            </template>
          </div>
        </el-tab-pane>

        <!-- Tab 3: 操作日志与版本记录 -->
        <el-tab-pane name="logs">
          <span slot="label">
            <i class="el-icon-time" /> 操作日志与版本
            <span v-if="(order.logs || []).length" class="tab-badge-num">{{ (order.logs || []).length }}</span>
          </span>
          <div ref="logsSection" class="tab-pane-content">
            <div class="log-grid">
              <section class="log-timeline-section">
                <div class="pane-sub-header"><h4>操作日志</h4><span class="text-muted">共 {{ (order.logs || []).length }} 条记录</span></div>
                <div class="sales-order-operation-log__body">
                  <el-timeline>
                    <el-timeline-item v-for="log in operationLogs" :key="log.id" :timestamp="date(log.created_at)">
                      <div class="timeline-log-title">
                        <b>{{ statusText(log.action) }}</b>
                        <span v-if="log.operator" class="log-operator-tag">{{ log.operator }}</span>
                      </div>
                      <p class="timeline-log-desc">{{ businessText(log.content) }}</p>
                    </el-timeline-item>
                  </el-timeline>
                </div>
              </section>
              <section class="version-table-section">
                <div class="pane-sub-header"><h4>版本快照记录</h4><span class="text-muted">共 {{ (order.versions || []).length }} 次版本</span></div>
                <div class="sales-order-version-list__body">
                  <el-table :data="orderVersions" border size="mini" :max-height="320">
                    <el-table-column prop="version_no" label="版本" width="60" align="center"><template slot-scope="{row}"><b class="font-mono">V{{ row.version_no }}</b></template></el-table-column>
                    <el-table-column label="变更类型" min-width="90" show-overflow-tooltip><template slot-scope="{row}">{{ statusText(row.change_type) }}</template></el-table-column>
                    <el-table-column prop="operator" label="操作人" width="75" show-overflow-tooltip />
                    <el-table-column label="时间" min-width="120" show-overflow-tooltip><template slot-scope="{row}">{{ date(row.created_at) }}</template></el-table-column>
                  </el-table>
                </div>
              </section>
            </div>
          </div>
        </el-tab-pane>

        <!-- Tab 4: 变更历史与审核 -->
        <el-tab-pane name="changes">
          <span slot="label">
            <i class="el-icon-refresh" /> 变更历史与审核
            <span v-if="changes.total || candidateHistory.length" class="tab-badge-num">{{ changes.total + candidateHistory.length }}</span>
          </span>
          <div ref="changeHistory" class="tab-pane-content">
            <div class="change-history-block">
              <div class="section-title-row">
                <div>
                  <h4>正式订单变更历史</h4>
                  <p>变更事实与操作日志分开留存；历史版本不会被后续变更覆盖。</p>
                </div>
              </div>
              <el-table v-loading="changeLoading" :data="changes.rows" border size="mini" empty-text="暂无订单变更记录">
                <el-table-column label="版本" width="76" align="center"><template slot-scope="{row}"><b class="font-mono">V{{ changeVersion(row) }}</b></template></el-table-column>
                <el-table-column prop="change_no" label="变更单号" min-width="150" />
                <el-table-column label="变更时间" min-width="154"><template slot-scope="{row}">{{ date(row.applied_at || row.created_at) }}</template></el-table-column>
                <el-table-column prop="operator" label="操作人" width="96" />
                <el-table-column prop="reason" label="变更原因" min-width="220" show-overflow-tooltip />
                <el-table-column label="金额变化" min-width="126" align="right"><template slot-scope="{row}">{{ changeAmountText(row) }}</template></el-table-column>
                <el-table-column label="状态" width="86" align="center"><template><el-tag size="mini" type="success">已生效</el-tag></template></el-table-column>
                <el-table-column label="操作" width="82" align="center"><template slot-scope="{row}"><el-button type="text" size="mini" @click="openChange(row)">查看详情</el-button></template></el-table-column>
              </el-table>
              <div v-if="changes.total" class="order-change-pagination">
                <span>共 {{ changes.total }} 条记录</span>
                <el-pagination background small layout="prev, pager, next" :current-page="changes.page" :page-size="changes.per_page" :total="changes.total" @current-change="loadChanges" />
              </div>
            </div>

            <div class="candidate-history-block">
              <div class="candidate-history-title">
                <h4>变更审核 Candidate 历史</h4>
                <span>Candidate 在审核通过前不会修改正式订单。</span>
              </div>
              <el-table :data="candidateHistory" border size="mini" empty-text="暂无变更审核记录">
                <el-table-column label="Candidate" width="126"><template slot-scope="{row}">V{{ row.candidate_version }} / {{ row.candidate_no }}</template></el-table-column>
                <el-table-column label="基准版本" width="86" align="center"><template slot-scope="{row}">V{{ row.base_version }}</template></el-table-column>
                <el-table-column prop="change_reason" label="变更原因" min-width="180" show-overflow-tooltip />
                <el-table-column prop="submitted_by" label="提交人" width="92" />
                <el-table-column label="提交时间" min-width="142"><template slot-scope="{row}">{{ date(row.submitted_at) }}</template></el-table-column>
                <el-table-column label="审核状态" width="96" align="center"><template slot-scope="{row}"><el-tag size="mini" :type="approvalStatusTag(row.candidate_status)">{{ approvalStatusText(row.candidate_status) }}</el-tag></template></el-table-column>
                <el-table-column label="审核进度" min-width="150" show-overflow-tooltip><template slot-scope="{row}">{{ candidateApprovalProgress(row) }}</template></el-table-column>
                <el-table-column label="操作" width="84" align="center"><template slot-scope="{row}"><el-button type="text" size="mini" @click="openCandidate(row)">查看详情</el-button></template></el-table-column>
              </el-table>
            </div>
          </div>
        </el-tab-pane>
      </el-tabs>
    </div>

    <!-- 附件预览弹窗组件 (保持测试契约) -->
    <sales-order-attachment-preview-dialog :visible.sync="previewVisible" :file="previewFile" />
    <file-preview-dialog ref="filePreview" />
    <technical-drawing-file-dialog ref="technicalDrawing" :show-source="false" />

    <el-dialog title="工序备注" :visible.sync="operationNotes.visible" width="min(820px, calc(100vw - 32px))" append-to-body :close-on-click-modal="false" :show-close="!operationNotes.saving" :close-on-press-escape="!operationNotes.saving" @closed="closeOperationNotes">
      <div v-loading="operationNotes.loading" class="order-operation-notes">
        <el-radio-group v-if="operationNotes.lines.length > 1" v-model="operationNotes.lineId" size="small" :disabled="operationNotes.saving" class="operation-note-lines">
          <el-radio-button v-for="line in operationNotes.lines" :key="line.sales_order_line_id" :label="line.sales_order_line_id">{{ line.line_no }} · {{ line.product_name }}{{ line.sku_name ? ' / ' + line.sku_name : '' }}</el-radio-button>
        </el-radio-group>
        <h4 v-else-if="activeNoteLine">{{ activeNoteLine.product_name }}{{ activeNoteLine.sku_name ? ' / ' + activeNoteLine.sku_name : '' }}</h4>
        <el-alert v-if="operationNotes.error" :title="operationNotes.error" type="error" :closable="false" />
        <template v-if="activeNoteLine">
          <el-table :data="activeNoteLine.operations" border size="small" class="operation-note-table">
            <el-table-column prop="operation_name" label="工序" width="90" />
            <el-table-column prop="progress_text" label="车间进度" width="120" />
            <el-table-column label="销售备注" min-width="200">
              <template slot-scope="{ row }">
                <el-input v-if="canEditOperationNotes && row.editable" v-model="row.content" type="textarea" :autosize="{ minRows: 1, maxRows: 5 }" maxlength="1000" :disabled="operationNotes.saving" :aria-label="`${row.operation_name}销售备注`" placeholder="选填，如有特殊要求写这里" />
                <div v-else class="operation-note-content" :class="{ 'operation-note-muted': !row.editable }">{{ row.note && row.note.content || '无' }}<span v-if="!row.editable">（已完工，不能修改）</span></div>
                <div v-if="row.note && row.note.is_modified" class="operation-note-history">
                  <el-tag size="mini" type="warning">已修改</el-tag>
                  <span>原内容：{{ row.note.previous_content || '无' }}</span>
                </div>
              </template>
            </el-table-column>
          </el-table>
          <el-form v-if="canEditActiveNotes" label-position="top" size="small" class="operation-note-reason">
            <el-form-item label="修改原因" required>
              <el-input v-model="activeNoteLine.reason" type="textarea" :rows="2" maxlength="500" show-word-limit :disabled="operationNotes.saving" placeholder="请填写修改原因" />
            </el-form-item>
            <p class="operation-note-tip">保存后：正在做或还没做的工序立即显示新备注，并标“销售已修改”和原内容</p>
          </el-form>
        </template>
        <el-empty v-else-if="!operationNotes.loading && !operationNotes.error" description="暂无可查看的工序备注" />
      </div>
      <span slot="footer">
        <el-button size="small" :disabled="operationNotes.saving" @click="operationNotes.visible = false">关闭</el-button>
        <el-button v-if="canEditActiveNotes" type="success" size="small" :loading="operationNotes.saving" :disabled="operationNotes.loading" @click="saveOperationNotes">保存</el-button>
      </span>
    </el-dialog>

    <!-- 订单变更详情弹窗 -->
    <el-dialog title="订单变更详情" :visible.sync="changeDetailVisible" width="900px" class="order-change-detail-dialog" append-to-body>
      <div v-if="selectedChange" class="change-detail-readonly">
        <div class="change-detail-meta">
          <span><b>变更单号</b>{{ selectedChange.change_no }}</span>
          <span><b>原版本</b>V{{ changeVersion(selectedChange) - 1 }}</span>
          <span><b>新版本</b>V{{ changeVersion(selectedChange) }}</span>
          <span><b>操作人</b>{{ selectedChange.operator || '-' }}</span>
        </div>
        <div class="change-detail-reason">
          <b>变更原因</b>
          <p>{{ selectedChange.reason }}</p>
        </div>
        <el-table :data="changeDiffRows(selectedChange)" border size="mini">
          <el-table-column prop="label" label="变更字段" min-width="130" />
          <el-table-column prop="before" label="修改前" min-width="150" show-overflow-tooltip />
          <el-table-column prop="after" label="修改后" min-width="150" show-overflow-tooltip />
          <el-table-column prop="business_impact_text" label="业务影响" min-width="150" show-overflow-tooltip />
          <el-table-column label="生效方式" width="92"><template slot-scope="{row}">{{ row.immediate_effect ? '立即生效' : '审核后生效' }}</template></el-table-column>
        </el-table>
        <el-alert type="warning" :closable="false" show-icon :title="changeEffectText(selectedChange)" />
      </div>
      <span slot="footer"><el-button @click="changeDetailVisible=false">关闭</el-button></span>
    </el-dialog>

    <!-- Candidate 审核详情弹窗 -->
    <el-dialog title="Candidate 审核详情" :visible.sync="candidateDetailVisible" width="900px" class="order-change-detail-dialog" append-to-body>
      <div v-if="selectedCandidate" class="change-detail-readonly">
        <div class="change-detail-meta">
          <span><b>Candidate</b>{{ selectedCandidate.candidate_no }}</span>
          <span><b>基准版本</b>V{{ selectedCandidate.base_version }}</span>
          <span><b>候选版本</b>V{{ selectedCandidate.candidate_version }}</span>
          <span><b>状态</b>{{ approvalStatusText(selectedCandidate.candidate_status) }}</span>
        </div>
        <div class="change-detail-reason">
          <b>变更原因</b>
          <p>{{ selectedCandidate.change_reason || '-' }}</p>
        </div>
        <el-table :data="selectedCandidate.structured_diffs || []" border size="mini">
          <el-table-column prop="label" label="变更字段" min-width="130" />
          <el-table-column prop="before" label="修改前" min-width="150" show-overflow-tooltip />
          <el-table-column prop="after" label="修改后" min-width="150" show-overflow-tooltip />
          <el-table-column prop="business_impact_text" label="业务影响" min-width="160" show-overflow-tooltip />
          <el-table-column label="审核要求" min-width="130"><template slot-scope="{row}">{{ (row.approval_requirements || []).map(approvalTypeText).join(' + ') || '无需审核' }}</template></el-table-column>
        </el-table>
        <el-alert v-if="selectedCandidate.conflict_reason" type="error" :closable="false" show-icon :title="selectedCandidate.conflict_reason" />
      </div>
      <span slot="footer"><el-button @click="candidateDetailVisible=false">关闭</el-button></span>
    </el-dialog>
  </section>
</template>

<script>
import salesRulesMixin from '@/components/sales/salesRulesMixin'
import { erpDateTime } from '../../../utils/dateTime'
import { confirmSalesOrder, previewShortCloseSalesOrder, shortCloseSalesOrder, deleteSalesOrderAttachment, deleteSalesOrderDraft, downloadSalesOrderAttachment, getSalesOrder, listSalesOrderChanges, adjustSalesOrderPriority, getSalesOrderOperationNotes, updateSalesOrderLineOperationNotes } from '@/api/erp/sales'
import { createPendingShipment } from '@/api/erp/shipment-packing'
import SalesOrderCancellationDialog from '@/components/sales/SalesOrderCancellationDialog.vue'
import CancellationDispositions from '@/components/production/CancellationDispositions.vue'
import SalesOrderChangeLabor from '@/components/sales/SalesOrderChangeLabor.vue'
import SalesOrderAttachmentPreviewDialog from '@/components/sales/SalesOrderAttachmentPreviewDialog.vue'
import FilePreviewDialog from '@/components/common/FilePreviewDialog.vue'
import TechnicalDrawingFileDialog from '@/components/technical-drawings/TechnicalDrawingFileDialog.vue'
import SalesOrderConfirmedDrawings from '@/components/sales/SalesOrderConfirmedDrawings.vue'
import { confirmedFileCount } from '@/components/sales/ConfirmedDrawingFilePicker.vue'
import { selectedBomOptions } from '@/components/sales/orderLineOptions'
import SalesOrderFinancePanel from '@/components/sales/SalesOrderFinancePanel.vue'
import SalesOrderInvoicePanel from '@/components/sales/SalesOrderInvoicePanel.vue'
import OrderProgress from './components/OrderProgress.vue'
import LegacyOrderHistory from './components/LegacyOrderHistory.vue'
import AftersalesCaseForm from '../aftersales/AftersalesCaseForm.vue'
import { listOrderAftersales, getAftersalesEligible } from '@/api/erp/aftersales'
import aftersalesRulesMixin from '@/components/sales/aftersalesRulesMixin'
import { promptAgreedDeposit, salesMoney } from '@/utils/salesAgreedDeposit'
import { salesOrderOriginalNo } from '@/utils/salesOrderOriginalNo'
import { checkPlatformPaymentBeforeConfirm } from '@/utils/salesOrderPlatformPayment'
import { statusTag, statusText, shipmentStatusText, orderStatusText, orderStatusTag } from '@/utils/erpStatus'
import { listSalesOrderWorkOrders } from '@/api/erp/production'

export default {
  mixins: [salesRulesMixin, aftersalesRulesMixin],
  props: { embeddedOrderId: { type: [Number, String], default: null }, initialTab: { type: String, default: '' } },
  components: { SalesOrderCancellationDialog, CancellationDispositions, SalesOrderChangeLabor, SalesOrderAttachmentPreviewDialog, FilePreviewDialog, TechnicalDrawingFileDialog, SalesOrderConfirmedDrawings, SalesOrderFinancePanel, SalesOrderInvoicePanel, OrderProgress, LegacyOrderHistory, AftersalesCaseForm },
  data() { return {
    pageRoute: this.embeddedOrderId ? { ...this.$route, params: { id: this.embeddedOrderId }, query: { tab: this.initialTab } } : this.$route,
    cancelDialogVisible: false,
    invoicePendingCount: 0,
    invoiceAvailableFor: null,
    invoiceRequestCount: 0,
    attachmentsOpen: false,
    activeTab: 'info',
    order: {},
    operationNotes: { visible: false, loading: false, saving: false, lines: [], lineId: null, orderId: null, error: '' },
    operationNotesSequence: 0,
    workOrders: [],
    workOrderLoading: false,
    workOrderSequence: 0,
    aftersalesSequence: 0,
    previewVisible: false,
    previewFile: null,
    changeLoading: false,
    changes: { rows: [], total: 0, page: 1, per_page: 10 },
    selectedChange: null,
    changeDetailVisible: false,
    selectedCandidate: null,
    candidateDetailVisible: false,
    cancelling: false,
    creatingPendingShipment: false,
    shortClose: { visible: false, loading: false, saving: false, preview: null, reason: '' },
    depositSaving: false,
    priority: { visible: false, saving: false, value: 3, reason: '' },
    expandedLineRowKeys: [],
    compactOrderLines: true,
    compactAftersales: true,
    aftersales: { rows: [], loading: false, loaded: false },
    eligible: { rows: [], loading: false },
    loadSequence: 0,
    orderPending: false,
    initialSectionOpened: false
  } },
  computed: {
    lineBomOptions() {
      return Object.fromEntries((this.order.lines || []).map(line => [line.id, selectedBomOptions(line)]))
    },
    canViewOperationNotes() { return !!this.order.allowed_actions?.can_view_operation_notes },
    canEditOperationNotes() { return this.canViewOperationNotes && this.order.allowed_actions.can_edit_operation_notes },
    activeNoteLine() { return this.operationNotes.lines.find(line => line.sales_order_line_id === this.operationNotes.lineId) },
    canEditActiveNotes() { return this.canEditOperationNotes && this.activeNoteLine?.operations.some(op => op.editable) },
    isPageRouteActive() { return !!this.embeddedOrderId || this.$route.path === this.pageRoute.path },
    canViewInvoice() { return !this.order.is_legacy_history && this.$can('sales_order.view') },
    hasShippedQty() { return (this.order.lines || []).some(line => Number(line.shipped_qty || 0) > 0) },
    canCreateAftersales() { return this.$can('aftersales.create') && !!this.order.allowed_actions?.can_create_aftersales },
    hasStageAction() {
      const actions = this.order.allowed_actions
      return actions && (actions.submit_confirmation || actions.confirm_production)
    },
    canRequestInvoice() { return this.canViewInvoice && !!this.order.id && this.invoiceAvailableFor === this.order.id },
    openShipmentId() {
      const open = (this.order.shipments || []).filter(row => ['draft', 'pending_outbound', 'prepared', 'partially_shipped'].includes(row.shipment_status) || (row.shipment_status === 'shipped' && !row.cancel_reason))
      return open.reduce((latest, row) => Math.max(latest, row.id), 0)
    },
    canPrepareShipment() {
      if (this.order.is_legacy_history) return false
      if (this.openShipmentId) return this.$can('sales_order.shipment.view')
      return this.order.allowed_actions?.can_create_shipment && (this.order.lines || []).some(line =>
        !['service', 'no_delivery', 'fee', 'auxiliary', 'deduction'].includes(line.line_type) && !['cancelled', 'removed', 'replaced'].includes(line.line_status)
        && Number(line.order_qty) > Number(line.cancelled_qty || 0) + Number(line.shipped_qty || 0))
    },
    canShortClose() { return !!this.order.allowed_actions?.can_short_close },
    moreActions() {
      if (this.order.is_legacy_history) return []
      const actions = this.order.allowed_actions || {}
      const list = []
      if (actions.adjust_priority) list.push({ key: 'priority', label: '调整优先级' })
      if (this.canShortClose) list.push({ key: 'short_close', label: '短交关闭' })
      const danger = []
      if (actions.cancel) danger.push({ key: 'cancel', label: '取消订单', danger: true })
      if (actions.delete_draft) danger.push({ key: 'delete_draft', label: '删除草稿', danger: true })
      if (danger.length && list.length) danger[0].divided = true
      return [...list, ...danger]
    },
    originalOrderNo() {
      return salesOrderOriginalNo(this.order)
    },
    platformPayment() {
      return this.order.funding_status?.platform_payment || null
    },
    receiptProgress() {
      const f = this.order.funding_status || {}
      const target = Number(f.net_receivable_amount != null ? f.net_receivable_amount : (f.contract_amount || 0))
      const received = Number(f.net_received_amount || 0)
      const percent = target > 0 ? Math.min(100, Math.max(0, (received / target) * 100)) : 0
      // 平台核对可放行，ERP 核销进度仍展示实际净收款。授信放行不能消除欠款。
      const settled = f.full_payment_settled ?? (f.payment_status === 'paid')
      let text
      if (f.platform_payment) text = '平台已付，满足发货款项要求'
      else if (settled) text = '款项已结清'
      else if (f.shipment_funds_satisfied) text = `授信允许账期发货，尚欠回款 ${this.money(f.outstanding_amount)}`
      else if (f.platform_payment_required || f.credit_shipment_enabled) text = f.shipment_block_message || '尚未达到约定的发货门槛'
      else text = `款项未齐，暂不能发货（未收 ${this.money(f.outstanding_amount)}）`
      return { target, percent, text, done: received >= target && settled }
    },
    shipmentProgress() {
      const lines = (this.fulfillmentQuantities.lines || []).filter(line => line.requires_delivery !== false && Number(line.order_qty || 0) > 0 && (line.pending_fulfillment_qty > 0 || line.shipped_qty > 0))
      const shipped = lines.reduce((sum, line) => sum + Number(line.shipped_qty || 0), 0)
      const pending = lines.reduce((sum, line) => sum + Number(line.pending_fulfillment_qty || 0), 0)
      const production = lines.reduce((sum, line) => sum + Number(line.pending_production_qty || 0), 0)
      const purchase = lines.reduce((sum, line) => sum + Number(line.pending_purchase_qty || 0), 0)
      const total = shipped + pending
      const parts = []
      if (production > 0) parts.push(`生产待补 ${this.numberText(production)}`)
      if (purchase > 0) parts.push(`外购待补 ${this.numberText(purchase)}`)
      return { shipped, total, percent: total > 0 ? Math.min(100, (shipped / total) * 100) : 0,
        text: pending <= 0 ? '已全部发出' : (parts.join(' · ') || `待发 ${this.numberText(pending)}，库存已备`) }
    },
    dispatchRecords() { return this.order.dispatch_records || [] },
    dispatchPackageCount() { return this.dispatchRecords.reduce((sum, row) => sum + Number(row.package_count || 0), 0) },
    shortCloseLines() {
      return ((this.shortClose.preview && this.shortClose.preview.lines) || []).filter(line => line.is_physical)
    },
    shortCloseOverpaid() {
      const preview = this.shortClose.preview || {}
      if (preview.overpaid_amount !== undefined) return Number(preview.overpaid_amount) > 0
      return Boolean(preview.has_overpaid)
    },
    shippingCarrierName() {
      const name = this.order.default_carrier_name_snapshot || (this.order.shipping_snapshot && (this.order.shipping_snapshot.default_carrier_name || this.order.shipping_snapshot.carrier_name))
      if (name) return name
      if (this.order.carrier_id) return `承运商 (ID: ${this.order.carrier_id})`
      return '-'
    },
    orderSourceText() {
      const source = String(this.order.order_source || '').trim()
      if (!source) return '-'
      const names = {
        legacy: '历史同步',
        legacy_sync: '历史迁移',
        legacy_reference: '历史系统导入',
        manual: '手工录入',
        crm: '客户管理转单',
        crm_clue: this.order.opportunity_id ? '商机转化' : '线索转单',
        opportunity: '商机转化',
        import: '表格导入'
      }
      return names[source.toLowerCase()] || (/[\u4e00-\u9fff]/.test(source) ? source : '其他来源')
    },
    totalLineCount() {
      return (this.order.lines || []).length
    },
    totalOrderQty() {
      // 扣减项、费用不是商品件数，不计入总数量
      const total = (this.order.lines || []).filter(line => !['deduction', 'fee'].includes(line.line_type)).reduce((sum, line) => sum + Number(line.order_qty || 0), 0)
      return this.numberText(total)
    },
    totalAttachmentsCount() {
      let count = this.contractFiles.length
      ;(this.order.lines || []).forEach(line => {
        count += this.lineFiles(line).length
      })
      return count
    },
    totalLineFilesCount() {
      return (this.order.lines || []).reduce((sum, line) => sum + this.lineDrawingCount(line), 0)
    },
    drawingLineIds() {
      return (this.order.lines || []).filter(line => line.id != null && this.lineDrawingCount(line) > 0).map(line => line.id)
    },
    linesWithFilesCount() {
      return this.drawingLineIds.length
    },
    allFileLinesExpanded() {
      const fileLineKeys = this.drawingLineIds
      if (!fileLineKeys.length) return false
      return fileLineKeys.every(id => this.expandedLineRowKeys.some(key => String(key) === String(id)))
    },
    contractFiles() {
      return this.mergeAttachmentFiles(
        this.parseContractAttachments(this.order.contract_attachments),
        (this.order.attachments || []).map(this.mapAttachment)
      )
    },
    // 生产审核以受影响主子工单实际工时为界，财务仍按金额和结算影响判断。
    stageTip() {
      if (this.order.is_legacy_history) return { type: 'info', icon: 'el-icon-document', text: '旧系统历史记录；未完成工单需核对后接续' }
      const actions = this.order.allowed_actions || {}
      if (this.order.order_status === 'draft') return { type: 'info', icon: 'el-icon-edit-outline', text: '草稿阶段：订单可随意修改。核对无误后点击“确认订单”，确认不会生成工单。' }
      if (this.order.order_status !== 'confirmed') return null
      if (actions.production_released) return { type: 'warning', icon: 'el-icon-lock', text: '可申请修改剩余未发部分，已发商品、配置、单价及退货事实保留。受影响主、子工单尚未开工免生产审核，已有工时须审核；金额及结算条件按财务规则审核。' }
      if (['pending', 'blocked'].includes(this.order.production_confirm_status)) {
        const text = actions.confirm_production
          ? '核实期：订单已确认生效，尚未生成工单。你可直接点击“生产确认”核对 BOM 并下达工单，也可等待生产主管或技术处理。'
          : '核实期：订单已确认生效，尚未生成工单，已流转至生产管理「订单生产确认」由生产主管或技术核对 BOM 并下达工单。'
        return { type: 'success', icon: 'el-icon-s-flag', text }
      }
      if (this.order.production_confirm_status === 'confirmed') return { type: 'warning', icon: 'el-icon-lock', text: '生产确认完成：受影响主、子工单均未开工时免生产审核；已有实际工时的修改须审核，正式生效后由接单人处理原工单。金额及结算条件按财务规则审核。' }
      return null
    },
    orderTime() { return this.order.order_time || this.order.channel_ordered_at || this.order.order_date || this.order.created_at },
    operationLogs() { return [...(this.order.logs || [])].sort((a, b) => erpDateTime(b.created_at).localeCompare(erpDateTime(a.created_at)) || Number(b.id || 0) - Number(a.id || 0)) },
    orderVersions() { return [...(this.order.versions || [])].sort((a, b) => Number(b.version_no || 0) - Number(a.version_no || 0) || Number(b.id || 0) - Number(a.id || 0)) },
    currentVersion() { return Math.max(1, ...(this.order.versions || []).map(item => Number(item.version_no || 0))) },
    orderApprovalSteps() { const task=this.order.approval_task||{}; const steps=[{key:'submit',name:'发起提交',state:'done'},...(task.nodes||[]).map(n=>({key:n.node_key,name:n.node_name,state:n.node_status==='APPROVED'?'done':n.node_status==='PENDING'?'active':n.node_status==='REJECTED'?'failed':'wait'})),{key:'finish',name:'审核完成',state:task.task_status==='APPROVED'?'done':task.task_status==='REJECTED'?'failed':'wait'}]; return steps },
    orderApprovalCurrent() { const task=this.order.approval_task||{}; const node=(task.nodes||[]).find(n=>n.node_status==='PENDING'); return node ? node.node_name : (task.task_status==='APPROVED'?'审核完成':task.task_status==='REJECTED'?'已驳回':'—') },
    candidateHistory() { return [...(this.order.change_candidates || [])].sort((a, b) => Number(b.candidate_version || 0) - Number(a.candidate_version || 0)) },
    fulfillmentQuantities() { return this.order.fulfillment_quantities || { totals: {}, lines: [] } },
    workOrderEmptyText() {
      if (this.order.order_status === 'confirmed' && ['pending', 'blocked'].includes(this.order.production_confirm_status)
        && Number(this.fulfillmentQuantities.totals?.pending_production_qty) > 0) return '待生产确认（尚未下达工单）'
      return '这张订单没有生产工单（全部用库存、外购或服务）'
    },
    lockLines() { return this.fulfillmentQuantities.lines || [] }
  },
  async created() {
    await this.load()
  },
  mounted() {
    // 详情也会嵌入弹窗。根据明细区实宽切换列组，展开状态由行 ID 保留。
    if (typeof ResizeObserver === 'undefined') return
    this.lineSizeObserver = new ResizeObserver(([entry]) => {
      cancelAnimationFrame(this._lineSizeFrame)
      const width = entry.contentRect.width
      if (width > 0) this._lineSizeFrame = requestAnimationFrame(() => {
        this.compactOrderLines = width < 1820
        this.compactAftersales = width < 1160
      })
    })
    this.lineSizeObserver.observe(this.$refs.orderLinesCard)
  },
  activated() {
    // 回切时更新单据，保留正在查看的页签及明细展开状态。
    if (this.order.id && !this.orderPending && !this.changeLoading) {
      this.load({ preserveView: true }).catch(error => {
        if (!this._isDestroyed && this.isPageRouteActive) this.$message.error(error.userMessage || '订单详情刷新失败')
      })
    }
  },
  beforeDestroy() {
    this.lineSizeObserver?.disconnect()
    cancelAnimationFrame(this._lineSizeFrame)
    this.loadSequence += 1
    this.operationNotesSequence += 1
    this.workOrderSequence += 1
    this.aftersalesSequence += 1
  },
  watch: {
    $route(route) {
      if (!this.embeddedOrderId && route.path === this.pageRoute.path) this.pageRoute = route
    },
    'pageRoute.params.id'(next, previous) { if (next !== previous) { this.closeOperationNotes(); this.load() } },
    activeTab(tab) { if (tab === 'aftersales') this.loadAftersalesTab() }
  },
  methods: {
    closeOperationNotes() {
      this.operationNotesSequence += 1
      this.operationNotes.visible = false
    },
    async openOperationNotes() {
      if (!this.canViewOperationNotes) return
      const sequence = ++this.operationNotesSequence
      const orderId = this.order.id
      this.operationNotes = { visible: true, loading: true, saving: false, lines: [], lineId: null, orderId, error: '' }
      try {
        const { data } = await getSalesOrderOperationNotes(orderId)
        if (sequence !== this.operationNotesSequence || orderId !== this.order.id) return
        this.operationNotes.lines = (data.data || []).map(line => ({ ...line, reason: '', operations: this.editableNoteRows(line.operations) }))
        this.operationNotes.lineId = this.operationNotes.lines[0]?.sales_order_line_id || null
      } catch (error) {
        if (sequence === this.operationNotesSequence) this.operationNotes.error = error.userMessage || '工序备注加载失败，请关闭后重试'
      } finally {
        if (sequence === this.operationNotesSequence) this.operationNotes.loading = false
      }
    },
    editableNoteRows(operations) { return (operations || []).map(op => ({ ...op, content: op.note?.content || '' })) },
    async saveOperationNotes() {
      const dialog = this.operationNotes
      const line = this.activeNoteLine
      if (dialog.loading || dialog.saving || !this.canEditActiveNotes || dialog.orderId !== this.order.id) return
      const notes = line.operations.filter(op => op.editable && op.content.trim() !== (op.note?.content || '').trim())
        .map(op => ({ operation_key: op.operation_key, content: op.content.trim() }))
      if (!notes.length) return this.$message.info('当前商品行的备注没有变化')
      if (!line.reason.trim()) return this.$message.warning('请填写修改原因')
      const sequence = this.operationNotesSequence
      dialog.saving = true; dialog.error = ''
      try {
        const { data } = await updateSalesOrderLineOperationNotes(dialog.orderId, line.sales_order_line_id, { notes, reason: line.reason.trim() })
        if (sequence !== this.operationNotesSequence || dialog.orderId !== this.order.id) return
        line.operations = this.editableNoteRows(data.data)
        line.reason = ''
        this.$message.success('工序备注已保存')
      } catch (error) {
        if (sequence === this.operationNotesSequence) dialog.error = error.userMessage || '工序备注保存失败'
      } finally { dialog.saving = false }
    },
    returnToList() { if (this.embeddedOrderId) this.$emit('close'); else this.$router.push('/sales/orders') },
    async prepareShipment() {
      if (!this.canPrepareShipment || this.creatingPendingShipment) return
      const orderId = this.order.id
      this.creatingPendingShipment = true
      try {
        let id = this.openShipmentId
        if (!id) {
          const { data } = await createPendingShipment(orderId)
          if (orderId !== this.order.id) return
          this.$message.success(data.message)
          id = data.data.id
        }
        if (this.$can('sales_order.shipment.view')) this.openRelatedRoute({ path: '/sales/shipments', query: { sales_order_id: orderId, shipment_id: id } })
        else await this.load()
      } catch (error) { this.$message.error(error.userMessage || '待发单读取或建立失败') }
      finally { this.creatingPendingShipment = false }
    },
    openRelatedRoute(location) {
      if (this.embeddedOrderId) window.open(this.$router.resolve(location).href, '_blank', 'noopener')
      else this.$router.push(location)
    },
    viewAftersales(id) { if (this.embeddedOrderId) this.$emit('open-aftersales', id); else this.$router.push('/sales/aftersales/' + id + '/detail') },
    async loadAftersalesTab() {
      if (!this.order.id || !this.$can('aftersales.view')) return
      const sequence = ++this.aftersalesSequence
      const id = this.order.id
      this.aftersales.loading = true
      this.eligible.loading = false
      try {
        const [{ data }] = await Promise.all([listOrderAftersales(id), this.refreshAftersalesRules()])
        if (sequence !== this.aftersalesSequence || id !== this.order.id) return
        this.aftersales.rows = data.data || []; this.aftersales.loaded = true
        this.aftersales.loading = false
        this.eligible.loading = true
        const eligible = await getAftersalesEligible(id)
        if (sequence === this.aftersalesSequence && id === this.order.id) this.eligible.rows = eligible.data.data || []
      } catch (error) {
        if (sequence !== this.aftersalesSequence || id !== this.order.id) return
        if (this.aftersales.loading) this.aftersales.rows = []
        this.eligible.rows = []
        if (this.isPageRouteActive) this.$message.error(error.userMessage || '订单售后信息加载失败')
      } finally {
        if (sequence === this.aftersalesSequence) {
          this.aftersales.loading = false
          this.eligible.loading = false
        }
      }
    },
    onAftersalesSaved() { this.load(); if (this.activeTab === 'aftersales') this.loadAftersalesTab() },
    asStatusLabel: v => ({ pending: '待受理', processing: '处理中', ready_to_close: '待关闭', closed: '已关闭', cancelled: '已取消' })[v] || v,
    asStatusTag: v => ({ pending: 'info', processing: 'warning', ready_to_close: '', closed: 'info', cancelled: 'info' })[v] || 'info',
    onInvoiceAvailability(orderId, available) {
      if (orderId === this.order.id) this.invoiceAvailableFor = available ? orderId : null
    },
    onInvoiceLoaded(info) {
      const requests = (info && info.requests) || []
      this.invoiceRequestCount = requests.length
      this.invoicePendingCount = requests.filter(row => row.status === 'pending').length
    },
    runMoreAction(key) {
      if (key === 'priority') this.openPriority()
      else if (key === 'short_close') this.openShortClose()
      else if (key === 'cancel') this.cancelOrder()
      else if (key === 'delete_draft') this.deleteDraft()
    },
    lineAmount(row) {
      const amount = row.amount_incl_tax != null ? row.amount_incl_tax : row.amount
      return amount != null ? Number(amount) : Number(row.order_qty || 0) * Number(row.unit_price || 0)
    },
    lineQty(row, key) {
      const q = this.lineLockQuantities(row)
      return q.requires_delivery === false || q[key] == null ? '—' : this.numberText(q[key])
    },
    lineShortText(row) {
      const q = this.lineLockQuantities(row)
      if (q.requires_delivery === false) return '—'
      const parts = []
      if (Number(q.pending_production_qty) > 0) parts.push(`生产 ${this.numberText(q.pending_production_qty)}`)
      if (Number(q.pending_purchase_qty) > 0) parts.push(`外购 ${this.numberText(q.pending_purchase_qty)}`)
      return parts.join(' / ') || '0'
    },
    openInvoiceRequest() {
      if (!this.canRequestInvoice) return
      this.activeTab = 'info'
      this.attachmentsOpen = true
      this.$nextTick(() => {
        const panel = this.$refs.invoicePanel
        if (!panel || !this.canRequestInvoice || panel.orderId !== this.order.id) return
        panel.openCreate()
        const target = this.$refs.invoiceSection || this.$refs.tabSection
        if (target && target.scrollIntoView) target.scrollIntoView({ behavior: 'smooth', block: 'start' })
      })
    },
    isLineDrawingExpanded(row) {
      if (!row || row.id == null) return false
      return this.expandedLineRowKeys.some(key => String(key) === String(row.id))
    },
    lineLockQuantities(row) {
      if (!row || !row.id) return {}
      return (this.lockLines || []).find(item => item.sales_order_line_id === row.id) || {}
    },
    toggleLineDrawingExpand(row) {
      if (!row || row.id == null) return
      const exists = this.isLineDrawingExpanded(row)
      if (exists) {
        this.expandedLineRowKeys = this.expandedLineRowKeys.filter(key => String(key) !== String(row.id))
      } else {
        this.expandedLineRowKeys = [...this.expandedLineRowKeys, row.id]
      }
    },
    onLineExpandChange(row, expandedRows) {
      this.expandedLineRowKeys = (expandedRows || []).map(item => item.id).filter(id => id != null)
    },
    toggleAllLineDrawings() {
      if (this.allFileLinesExpanded) {
        this.expandedLineRowKeys = []
      } else {
        this.expandedLineRowKeys = [...this.drawingLineIds]
      }
    },
    processingStatusText(row) {
      const original = statusText(row.line_status)
      if (row.line_status !== 'fulfillment_blocked') return original
      const quantities = this.lockLines.find(line => line.sales_order_line_id === row.id)
      if (!quantities || ['order_qty', 'shipped_qty'].some(key => quantities[key] == null || String(quantities[key]).trim() === '' || !Number.isFinite(Number(quantities[key])))) return original
      const effectiveQty = Number(quantities.order_qty)
      const shippedQty = Number(quantities.shipped_qty)
      if (effectiveQty <= 0 || shippedQty < 0) return original
      // 保留确认时标签，当前显示只采纳服务端实际数量。
      if (shippedQty >= effectiveQty) return '已发货'
      if (shippedQty > 0) return '部分发货'
      if (row.fulfillment_type !== 'production' || ['pending_production_qty', 'pending_purchase_qty', 'production_replenished_qty', 'locked_inventory_qty'].some(key => quantities[key] == null || String(quantities[key]).trim() === '' || !Number.isFinite(Number(quantities[key])))) return original
      if (Number(quantities.pending_production_qty) === 0 && Number(quantities.pending_purchase_qty) === 0 && Number(quantities.production_replenished_qty) >= effectiveQty && Number(quantities.locked_inventory_qty) >= effectiveQty) return '生产已回补'
      return original
    },
    async load(options) {
      if (this._isDestroyed) return
      const preserveView = options?.preserveView
      const sequence = ++this.loadSequence
      const id = this.pageRoute.params.id
      this.orderPending = true
      let data
      try {
        data = (await getSalesOrder(id)).data
      } finally {
        if (sequence === this.loadSequence) this.orderPending = false
      }
      if (sequence !== this.loadSequence) return
      const { invoicePanel, changeLabor, orderProgress, legacyHistory, financePanel } = this.$refs
      if (!preserveView || (!invoicePanel?.loading && !invoicePanel?.dialogVisible)) {
        this.invoiceAvailableFor = null
        if (invoicePanel?.orderId === data.id) invoicePanel.load()
      }
      const orderChanged = this.order.id !== data.id
      this.order = data
      if (data.is_legacy_history && (['finance', 'aftersales'].includes(this.activeTab) || (this.activeTab === 'production' && !this.$can('production.work_order.view')))) this.activeTab = 'info'
      // 用户可在订单首屏返回前切到售后。此时页签监听还拿不到订单 ID，收到主单后补拉一次。
      if (!preserveView && orderChanged && this.activeTab === 'aftersales') this.loadAftersalesTab()
      if (changeLabor && !changeLabor.loading) changeLabor.load()
      if (!preserveView) {
        if (this.contractFiles.length) this.attachmentsOpen = true
        this.expandedLineRowKeys = [...this.drawingLineIds]
      }
      if (orderProgress?.orderId === data.id && !data.is_legacy_history) {
        orderProgress.loadTree({ preserveView })
        if (preserveView && orderProgress.showWorkOrders) this.loadWorkOrders(true)
      }
      if (preserveView) {
        if (this.activeTab === 'production' && legacyHistory && !legacyHistory.loading) legacyHistory.load()
        if (this.activeTab === 'finance' && financePanel && !financePanel.loading && !financePanel.busy) financePanel.load()
        if (this.activeTab === 'aftersales' && !this.aftersales.loading && !this.eligible.loading) this.loadAftersalesTab()
      }
      await this.loadChanges(preserveView ? this.changes.page : 1)
      if (preserveView || sequence !== this.loadSequence) return
      if (this.embeddedOrderId && !this.initialSectionOpened && this.initialTab === 'delivery') {
        this.initialSectionOpened = true
        this.activeTab = 'info'
        this.$nextTick(() => { if (this.$refs.deliverySection) this.$refs.deliverySection.scrollIntoView({ block: 'start' }) })
      } else if (this.pageRoute.query.tab === 'production' && (!data.is_legacy_history || this.$can('production.work_order.view'))) {
        this.activeTab = 'production'
      } else if (this.pageRoute.query.tab === 'logs') {
        this.activeTab = 'logs'
        this.scrollToLogs()
      } else if (this.pageRoute.query.tab === 'changes') {
        this.activeTab = 'changes'
        this.scrollToChanges()
      }
    },
    async loadWorkOrders(preserveView = false) {
      // 工单列表和订单头可独立刷新，订单头更新不能让工单的 loading 永久挂起。
      if (this.workOrderLoading) return
      const sequence = ++this.workOrderSequence
      const id = this.order.id
      const canView = this.$can('sales_order.view')
      if (!preserveView || !canView) this.workOrders = []
      if (!canView) return
      this.workOrderLoading = true
      try {
        const { data } = await listSalesOrderWorkOrders(id)
        if (sequence === this.workOrderSequence && id === this.order.id) this.workOrders = data.data || []
      } catch {
        if (sequence === this.workOrderSequence && id === this.order.id) this.workOrders = []
      } finally {
        if (sequence === this.workOrderSequence) this.workOrderLoading = false
      }
    },
    async doConfirm() {
      const orderId = this.order.id
      if (!await checkPlatformPaymentBeforeConfirm(this, this.order, this.openRelatedRoute)) return
      // 一步确认：服务端先做确认前检查，通过后立即正式确认；未通过不改变订单状态。
      try {
        await this.$confirm('确认后将锁定本次销售单位、默认库存物料、物料基本单位和单位换算比例，订单进入核实期：此时不会生成工单，金额及结算条件修改需财务审核，其他修改按实际影响处理。系统会先自动检查，是否继续？', '确认订单', { type: 'warning' })
      } catch {
        return
      }
      if (this.order.id !== orderId) return
      const response = await confirmSalesOrder(orderId)
      const result = response.data && response.data.data ? response.data.data : response.data
      const blocked = (result.checks || []).find(item => item.status === 'blocked')
      const passed = Boolean(result.passed) && !blocked
      if (passed) {
        this.$message.success(result.message || '订单已确认，可直接进行生产确认，或等待生产端核对排产。')
        await this.load()
        return
      }
      // 检查结果含可维护的选配名称，按普通文本展示。
      const h = this.$createElement
      const items = (result.checks || []).map(item => h('li', { class: item.status }, [
        h('b', item.status === 'passed' ? '通过' : '阻塞'), ` ${item.message}`
      ]))
      if (!items.length) items.push(h('li', { class: 'blocked' }, '服务端未返回逐项检查结果，请勿进入下一阶段。'))
      const content = h('div', [h('p', result.message), h('ul', { class: 'sales-precheck-list' }, items)])
      const canEdit = result.can_edit && this.order.allowed_actions?.edit
      try {
        await this.$alert(content, '订单暂不能确认', {
          confirmButtonText: canEdit ? '返回编辑' : '关闭'
        })
      } catch {
        return
      }
      if (!canEdit || this.order.id !== orderId) return
      this.openRelatedRoute({
        path: `/sales/orders/${orderId}/edit`,
        query: blocked && blocked.field ? { focus: blocked.field } : {}
      })
    },
    openPriority() {
      this.priority = { visible: true, saving: false, value: this.order.priority || 3, reason: '' }
    },
    async savePriority() {
      if (this.priority.saving) return
      const orderId = this.order.id
      this.priority.saving = true
      try {
        const res = await adjustSalesOrderPriority(orderId, { priority: this.priority.value, reason: this.priority.reason.trim() })
        this.$message.success((res.data && res.data.message) || '优先级已调整')
        this.priority.visible = false
        if (this.isPageRouteActive && String(this.pageRoute.params.id) === String(orderId)) await this.load()
      } catch (error) {
        this.$message.error(error.userMessage || '优先级调整失败')
      } finally { this.priority.saving = false }
    },
    async editAgreedDeposit() {
      if (this.depositSaving) return
      const orderId = this.order.id
      this.depositSaving = true
      try {
        await promptAgreedDeposit(this, orderId, this.order.funding_status, this.order.currency)
        if (this.isPageRouteActive && String(this.pageRoute.params.id) === String(orderId)) await this.load()
      } catch (error) {
        if (!['cancel', 'close'].includes(error)) this.$message.error(error.userMessage || '约定定金保存失败')
      } finally { this.depositSaving = false }
    },
    async cancelOrder() {
      if (this.order.allowed_actions?.cancel) this.cancelDialogVisible = true
    },
    async openShortClose() {
      if (!this.canShortClose || this.shortClose.loading) return
      const orderId = this.order.id
      this.shortClose.loading = true
      try {
        const res = await previewShortCloseSalesOrder(orderId)
        if (!this.isPageRouteActive || String(this.pageRoute.params.id) !== String(orderId)) return
        this.shortClose.preview = res.data.data
        this.shortClose.reason = ''
        this.shortClose.visible = true
      } catch (error) {
        this.$message.error(error.userMessage || '短交关闭预览加载失败')
      } finally { this.shortClose.loading = false }
    },
    async confirmShortClose() {
      if (!this.canShortClose) return
      const reason = String(this.shortClose.reason || '').trim()
      if (!reason) return this.$message.warning('请填写短交原因')
      if (this.shortClose.saving) return
      const orderId = this.order.id
      let closed = false
      this.shortClose.saving = true
      try {
        const res = await shortCloseSalesOrder(orderId, { reason })
        closed = true
        this.shortClose.visible = false
        this.$message.success((res.data && res.data.message) || '订单已短交关闭')
        if (this.isPageRouteActive && String(this.pageRoute.params.id) === String(orderId)) await this.load()
      } catch (error) {
        this.$message.error(closed ? '订单已短交关闭，详情刷新失败，请重新打开本单核对' : (error.userMessage || '短交关闭失败'))
      } finally { this.shortClose.saving = false }
    },
    async deleteDraft() {
      await this.$confirm('删除后草稿及其订单行将不能恢复，附件绑定会保留审计记录。确认删除？', '删除销售订单草稿', { type: 'warning' })
      await deleteSalesOrderDraft(this.order.id)
      this.$message.success('销售订单草稿已删除')
      this.returnToList()
    },
    async loadChanges(page = this.changes.page) {
      if (!this.order.id) return
      this.changeLoading = true
      try {
        const { data } = await listSalesOrderChanges(this.order.id, { page, per_page: this.changes.per_page })
        this.changes = { rows: data.data || [], total: Number(data.total || 0), page: Number(data.current_page || page), per_page: Number(data.per_page || this.changes.per_page) }
      } finally { this.changeLoading = false }
    },
    approvalStatusText(v) { return ({PENDING:'待审核',APPROVED:'已通过',REJECTED:'已驳回',CONFLICTED:'版本冲突',CANCELLED:'已取消'})[v]||v||'-' },
    approvalStatusTag(v) { return ({PENDING:'warning',APPROVED:'success',REJECTED:'danger',CONFLICTED:'info',CANCELLED:'info'})[v]||'info' },
    scrollToChanges() {
      this.activeTab = 'changes'
      this.$nextTick(() => {
        const el = this.$refs.changeHistory || this.$refs.tabSection
        if (el) el.scrollIntoView({ behavior: 'smooth', block: 'start' })
      })
    },
    scrollToLogs() {
      this.activeTab = 'logs'
      this.$nextTick(() => {
        const el = this.$refs.logsSection || this.$refs.tabSection
        if (el) el.scrollIntoView({ behavior: 'smooth', block: 'start' })
      })
    },
    changeVersion(row) {
      if (row && row.version_no) return Number(row.version_no)
      return Math.max(1, ...(this.order.versions || []).filter(item => String(item.remark || '').includes(row.change_no)).map(item => Number(item.version_no || 0)))
    },
    changeAmountText(row) { const before = this.changeSnapshotTotal(row.before_snapshot); const after = this.changeSnapshotTotal(row.after_snapshot); const diff = after - before; return `${diff >= 0 ? '+' : '-'}${this.money(Math.abs(diff))}` },
    changeSnapshotTotal(snapshot) { return ((snapshot && snapshot.lines) || []).reduce((sum, line) => sum + Number(line.amount_incl_tax || line.amount || 0), 0) },
    openChange(row) { this.selectedChange = row; this.changeDetailVisible = true },
    changeDiffRows(row) { return row && Array.isArray(row.structured_diffs) ? row.structured_diffs : [] },
    approvalTypeText(value) { return ({business:'业务审核',finance:'财务审核',fulfillment:'库存交付审核'})[value] || value },
    candidateApprovalProgress(row) { const task=row.approval_task||{}; const nodes=task.nodes||[]; if (!nodes.length) return (row.approvals||[]).map(item=>`${this.approvalTypeText(item.approval_type)}：${this.approvalStatusText(item.approval_status)}`).join('；') || '-'; return nodes.map(item=>`${item.node_name}：${this.approvalStatusText(item.node_status)}`).join('；') },
    openCandidate(row) { this.selectedCandidate = row; this.candidateDetailVisible = true },
    changeEffectText(row) {
      const before = (row && row.before_snapshot) || {}
      const after = (row && row.after_snapshot) || {}
      const beforeLines = (before.lines || []).map(line => [line.id, line.sku_id, line.item_id, Number(line.order_qty || 0), line.fulfillment_method || '', JSON.stringify(line.configuration_snapshot || {})])
      const afterLines = (after.lines || []).map(line => [line.id, line.sku_id, line.item_id, Number(line.order_qty || 0), line.fulfillment_method || '', JSON.stringify(line.configuration_snapshot || {})])
      const affectsFulfillment = JSON.stringify(beforeLines) !== JSON.stringify(afterLines)
        || String(before.required_delivery_date || '') !== String(after.required_delivery_date || '')
      return affectsFulfillment
        ? '该变更已生效：受影响的旧库存预留、生产和交付安排已废止，订单须按新版本重新规划。'
        : '该变更已生效：订单商业信息已更新，原库存预留、生产和交付安排保持不变。'
    },
    businessText(value) {
      return String(value || '')
        .replace(/履约换算快照/g, '单位换算信息')
        .replace(/履约需求/g, '备货与生产需求')
        .replace(/锁定履约/g, '锁定备货数量')
        .replace(/履约计划/g, '生产和交付安排')
        .replace(/履约/g, '交付')
    },
    percent(v) { return `${(Number(v || 0) * 100).toFixed(2)}%` },
    money(v) {
      return salesMoney(v || 0, this.order.currency)
    },
    numberText(v) { return Number(v || 0).toLocaleString('zh-CN', { maximumFractionDigits: 8 }) },
    date(v) {
      return v ? erpDateTime(v, 16) : '-'
    },
    dateOnly(v) {
      return v ? erpDateTime(v, 10) : '-'
    },
    snapshotName(v) {
      if (!v) return '未锁定'
      return v.name || v.bom_name || v.version || '已锁定'
    },
    statusText,
    orderStatusText,
    orderStatusTag,
    statusTag,
    shipmentStatusText,
    fulfillmentStatusText(value) { return ({ pending: '待交付', partial: '部分交付', fulfilled: '已交付', cancelled: '已取消' })[value] || value || '-' },
    fulfillmentStatusTag(value) { return ({ pending: 'warning', partial: 'warning', fulfilled: 'success', cancelled: 'danger' })[value] || 'info' },
    lineItem(line) {
      if (line.system_item) return line.system_item
      const lineType = line.line_type || (line.sku_snapshot && (line.sku_snapshot.order_line_type || line.sku_snapshot.fulfillment_type)) || 'physical'
      if (['service', 'no_delivery', 'fee', 'auxiliary', 'deduction'].includes(lineType)) {
        return { status: 'not_required', item_code: null, item_name: null, message: '无需 Item' }
      }
      const snapshot = line.item_snapshot || {}
      const item = line.item || {}
      const itemCode = snapshot.item_code || item.item_code
      const itemName = snapshot.item_name || item.item_name
      if (line.item_match_status === 'matched' && itemCode && itemName) {
        return { status: 'matched', item_code: itemCode, item_name: itemName, message: null }
      }
      return {
        status: 'abnormal',
        item_code: itemCode || null,
        item_name: itemName || null,
        message: line.item_match_block_reason || '历史订单行缺少有效系统 Item 快照'
      }
    },
    lineDrawingCount(line) {
      return this.lineFiles(line).length + confirmedFileCount(line.drawing_snapshot?.confirmed_versions || [])
    },
    lineFiles(line) {
      return this.mergeAttachmentFiles(
        (line.technical_attachment_snapshot && line.technical_attachment_snapshot.files) || [],
        (line.attachments || []).map(this.mapAttachment)
      )
    },
    mapAttachment(item) {
      return {
        attachment_id: item.attachment_id || item.id,
        file_name: item.file_name || item.original_name,
        file_type: item.file_type || item.attachment_type || '其他附件',
        url: item.url,
        uploaded_at: item.uploaded_at,
        file_hash: item.file_hash,
        version_no: item.version_no || '-',
        file_size: item.file_size,
        mime_type: item.mime_type,
        uploaded_by: item.uploaded_by || '-',
        status: item.status || 'active',
        temporary: Boolean(item.temporary),
        can_preview: item.can_preview === true,
        can_download: item.can_download !== false,
        can_delete: item.can_delete === true,
        is_main: Boolean(item.is_main),
        locked: Boolean(item.locked),
        remark: item.remark || ''
      }
    },
    mergeAttachmentFiles(snapshot, actual) {
      const result = []
      const actualFiles = actual || []
      const actualIds = new Set(
        actualFiles
          .map(file => file.attachment_id || file.id)
          .filter(id => id !== null && id !== undefined)
          .map(String)
      )
      const snapshotFiles = (snapshot || []).filter(file => {
        const id = file.attachment_id || file.id
        return id === null || id === undefined || actualIds.has(String(id))
      })
      ;[...snapshotFiles, ...actualFiles].forEach(file => {
        const normalized = file.attachment_id || file.id ? this.mapAttachment(file) : file
        const key = normalized.attachment_id || normalized.file_hash || `${normalized.file_name || ''}-${normalized.uploaded_at || ''}`
        const index = result.findIndex(item => (item.attachment_id || item.file_hash || `${item.file_name || ''}-${item.uploaded_at || ''}`) === key)
        if (index === -1) result.push(normalized)
        else result.splice(index, 1, { ...result[index], ...normalized })
      })
      return result
    },
    parseContractAttachments(value) {
      if (!value) return []
      if (Array.isArray(value)) return value
      try {
        const parsed = JSON.parse(value)
        return Array.isArray(parsed) ? parsed : []
      } catch {
        return String(value).split(',').map((name, index) => ({
          uid: `legacy-contract-${index}`,
          file_name: name.trim(),
          file_type: '历史合同附件',
          uploaded_at: ''
        })).filter(item => item.file_name)
      }
    },
    previewable(file) {
      return Boolean(file && file.can_preview === true)
    },
    fileSize(size) {
      const bytes = Number(size || 0)
      if (!bytes) return '-'
      if (bytes < 1024) return `${bytes} B`
      if (bytes < 1024 * 1024) return `${(bytes / 1024).toFixed(1)} KB`
      return `${(bytes / 1024 / 1024).toFixed(1)} MB`
    },
    openProgressDrawing(file) {
      // 受控技术图与订单附件各走原鉴权接口，不能把下载地址当成公开链接交给浏览器。
      if (file.technical_drawing) return this.$refs.technicalDrawing.open(file)
      if (file.attachment_id) {
        if (this.previewable(file)) return this.previewAttachment(file)
        if (file.can_download) return this.downloadAttachment(file)
        return
      }
      if (file.url) this.$refs.filePreview.open({ file, src: file.url, downloadUrl: file.can_download ? file.url : null })
    },
    previewAttachment(file) {
      this.previewFile = file
      this.previewVisible = true
    },
    async downloadAttachment(file) {
      const { data } = await downloadSalesOrderAttachment(file.attachment_id)
      const url = URL.createObjectURL(new Blob([data], { type: file.mime_type || 'application/octet-stream' }))
      const link = document.createElement('a')
      link.href = url
      link.download = file.file_name || '附件'
      link.style.display = 'none'
      document.body.appendChild(link)
      link.click()
      link.remove()
      window.setTimeout(() => URL.revokeObjectURL(url), 30 * 1000)
      this.$message.success(`附件“${file.file_name}”已开始下载`)
    },
    canDeleteAttachment(file) {
      return Boolean(
        !this.order.is_legacy_history &&
        file.attachment_id &&
        this.order.allowed_actions &&
        this.order.allowed_actions.delete_attachment &&
        file.can_delete === true
      )
    },
    async deleteAttachment(file) {
      await this.$confirm(`确认删除附件“${file.file_name}”？删除后列表将保留审计状态。`, '删除附件', { type: 'warning' })
      await deleteSalesOrderAttachment(file.attachment_id)
      this.$message.success('附件已删除')
      await this.load()
    }
  }
}
</script>

<style scoped>
.operation-note-link {
  color: #008b4b;
}
.order-operation-notes,
.order-operation-notes * {
  min-width: 0;
  box-sizing: border-box;
}
.operation-note-lines {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  margin-bottom: 12px;
}
.operation-note-lines ::v-deep .el-radio-button__inner {
  white-space: normal;
  overflow-wrap: anywhere;
  border-left: 1px solid #dcdfe6;
  border-radius: 4px;
}
.operation-note-content,
.operation-note-history {
  white-space: pre-wrap;
  overflow-wrap: anywhere;
}
.operation-note-muted,
.operation-note-history,
.operation-note-tip {
  color: #94a3b8;
  font-size: 12px;
}
.operation-note-history {
  margin-top: 6px;
}
.operation-note-history .el-tag {
  margin-right: 6px;
}
.operation-note-reason {
  margin-top: 12px;
}
.operation-note-reason .el-form-item {
  margin-bottom: 8px;
}
.legacy-shipping-file {
  display: inline-block;
  margin: 0 12px 0 0;
  padding: 0;
  color: #008b4b;
}
/* 全局容器与版心 */
.sales-detail-page {
  min-width: 0;
  padding: 14px 16px 28px;
  min-height: calc(100vh - 52px);
  overflow-x: hidden;
  background: #f4f6f9;
  color: #1e293b;
  box-sizing: border-box;
}

/* 顶部主控导航卡片 */
.detail-header-card {
  flex-wrap: wrap;
  background: #ffffff;
  border: 1px solid #e2e8f0;
  border-radius: 8px;
  padding: 14px 18px;
  margin-bottom: 12px;
  display: flex;
  justify-content: space-between;
  align-items: center;
  gap: 16px;
  box-shadow: 0 1px 3px rgba(0, 0, 0, 0.04);
}

/* 订单阶段提示条（基础档案风格） */
.erp-page-tip { display: flex; align-items: flex-start; gap: 8px; padding: 9px 14px; background: #f0fdf4; border: 1px solid #bbf7d0; border-radius: 6px; color: #00763f; font-size: 13px; line-height: 1.5; margin-bottom: 14px; }
.erp-page-tip i { font-size: 15px; color: #008b4b; flex-shrink: 0; margin-top: 2px; }
.erp-page-tip.tip-warning { background: #fffbeb; border-color: #fde68a; color: #92400e; }
.erp-page-tip.tip-warning i { color: #d97706; }
.erp-page-tip.tip-info { background: #f8fafc; border-color: #e2e8f0; color: #475569; }
.erp-page-tip.tip-info i { color: #64748b; }

.crumb {
  color: #64748b;
  font-size: 12px;
  margin-bottom: 4px;
}

.title-row {
  display: flex;
  align-items: center;
  gap: 12px;
  flex-wrap: wrap;
}

.order-no-title {
  margin: 0;
  font-size: 20px;
  font-weight: 700;
  color: #0f172a;
  letter-spacing: -0.2px;
}

.header-tags {
  display: flex;
  align-items: center;
  gap: 8px;
  flex-wrap: wrap;
}

.header-pill {
  display: inline-flex;
  align-items: center;
  padding: 2px 8px;
  border-radius: 4px;
  font-size: 11px;
  line-height: 16px;
  font-weight: 500;
}

.header-pill--composition {
  background: #eef2f6;
  color: #475569;
  border: 1px solid #cbd5e1;
}

.header-pill--version {
  background: #f1f5f9;
  color: #0284c7;
  border: 1px solid #bae6fd;
  font-weight: 600;
}

.header-main,
.header-actions,
.order-no-title {
  min-width: 0;
  overflow-wrap: anywhere;
}
.header-actions {
  display: flex;
  box-sizing: border-box;
  max-width: 100%;
  gap: 8px;
  flex-wrap: wrap;
  justify-content: flex-end;
}
.header-actions .el-button {
  margin-left: 0;
}

.kpi-of {
  margin-left: 4px;
  color: #94a3b8;
  font-size: 12px;
  font-weight: 400;
}
.kpi-value.green { color: #008b4b; }
.kpi-value.orange { color: #d97706; }
.kpi-bar {
  height: 6px;
  margin-top: 6px;
  overflow: hidden;
  border-radius: 3px;
  background: #f1f5f9;
}
.kpi-bar i {
  display: block;
  height: 100%;
  background: #10a65e;
}
.kv-hint {
  margin-left: 6px;
  color: #94a3b8;
  font-size: 11px;
  font-weight: 400;
}
.remark-text {
  white-space: pre-wrap;
}
.dispatch-records {
  margin-top: 12px;
  padding-top: 10px;
  border-top: 1px dashed #e2e8f0;
}
.dispatch-records-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  margin-bottom: 6px;
}
.dispatch-records-head b {
  font-size: 13px;
  color: #1e293b;
}
.dispatch-empty {
  padding: 4px 0;
  font-size: 12px;
}
.line-expand-compact {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  gap: 8px 24px;
  margin: 8px 0 12px;
}
.line-expand-compact .expand-kv {
  display: flex;
  gap: 8px;
  min-width: 0;
  font-size: 12px;
}
.line-expand-compact .lbl {
  flex: none;
  width: 84px;
  overflow-wrap: anywhere;
  color: #64748b;
}
.line-expand-compact .val {
  min-width: 0;
  color: #1e293b;
  overflow-wrap: anywhere;
}
.line-expand-compact .expand-kv--full {
  grid-column: 1 / -1;
}
.order-lines-total {
  display: flex;
  justify-content: flex-end;
  gap: 20px;
  padding: 10px 4px 0;
  color: #64748b;
  font-size: 12px;
}
.order-lines-total b {
  color: #008b4b;
  font-size: 14px;
}
.card-head.is-clickable {
  cursor: pointer;
}
.attachments-invoice-body {
  padding-top: 4px;
}
.sub-section-title {
  margin: 10px 0 8px;
  color: #475569;
  font-size: 13px;
  font-weight: 600;
}
.more-danger {
  color: #ef4444 !important;
}
@media (max-width: 780px) {
  .line-expand-compact {
    grid-template-columns: minmax(0, 1fr);
  }
}

/* 预警与通知栏 */
.change-block-alert,
.change-success-alert {
  margin: 0 0 12px;
  border-radius: 6px;
}

/* 核心关键指标看板 (KPI Strip) */
.kpi-metric-strip {
  display: grid;
  grid-template-columns: 1.3fr 1.2fr 1fr 1fr;
  gap: 12px;
  margin-bottom: 12px;
}

.kpi-card {
  background: #ffffff;
  border: 1px solid #e2e8f0;
  border-radius: 8px;
  padding: 12px 16px;
  box-shadow: 0 1px 2px rgba(0, 0, 0, 0.03);
  display: flex;
  flex-direction: column;
  justify-content: center;
  min-width: 0;
}

.short-close-table { margin-top: 12px; }
.short-close-summary { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 8px; margin-top: 12px; }
.short-close-summary div { display: flex; flex-direction: column; gap: 4px; padding: 8px 10px; background: #f7f8fa; border-radius: 6px; }
.short-close-summary span { color: #909399; font-size: 12px; }
.short-close-overpaid, .short-close-reason { margin-top: 12px; }
.short-closed-tag { margin-left: 6px; }
.kpi-card--amount {
  border-left: 3px solid #008b4b;
}

.kpi-label {
  font-size: 12px;
  color: #64748b;
  display: flex;
  align-items: center;
  gap: 5px;
  font-weight: 500;
}

.kpi-value {
  margin: 4px 0 2px;
  font-size: 16px;
  font-weight: 700;
  color: #0f172a;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

.kpi-value.amount {
  font-size: 20px;
  color: #008b4b;
  letter-spacing: -0.3px;
}

.kpi-value.primary {
  color: #1e293b;
}

.kpi-sub {
  font-size: 11px;
  color: #94a3b8;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

.kpi-card--receipt .kpi-label,
.kpi-card--receipt .kpi-value,
.kpi-card--receipt .kpi-sub,
.kpi-card--amount .kpi-value,
.kpi-card--amount .kpi-sub {
  white-space: normal;
  overflow-wrap: anywhere;
}
.kpi-card--receipt .kpi-sub {
  color: #64748b;
  line-height: 1.5;
}

/* 通用详情卡片 */
.detail-card {
  min-width: 0;
  background: #ffffff;
  border: 1px solid #e2e8f0;
  border-radius: 8px;
  padding: 16px 18px;
  margin-bottom: 12px;
  box-shadow: 0 1px 2px rgba(0, 0, 0, 0.03);
  box-sizing: border-box;
}

.card-head {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  justify-content: space-between;
  align-items: center;
  margin-bottom: 14px;
  padding-bottom: 10px;
  border-bottom: 1px solid #f1f5f9;
}

.card-title {
  min-width: 0;
  flex-wrap: wrap;
  font-size: 15px;
  font-weight: 600;
  color: #0f172a;
  display: flex;
  align-items: center;
  gap: 8px;
}

.card-title i {
  color: #008b4b;
  font-size: 16px;
}

.title-sub-count {
  font-size: 12px;
  font-weight: 400;
  color: #64748b;
  margin-left: 6px;
}

/* 两栏基本信息卡片网格 */
.overview-layout {
  display: grid;
  grid-template-columns: minmax(0, 1fr) minmax(0, 1fr);
  gap: 12px;
  margin-bottom: 12px;
}

.kv-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 12px 18px;
}

.kv-item {
  display: flex;
  flex-direction: column;
  gap: 3px;
  min-width: 0;
}

.kv-item--full {
  grid-column: 1 / -1;
}

.kv-label {
  font-size: 12px;
  color: #64748b;
  font-weight: 500;
}

.kv-value {
  font-size: 13px;
  color: #1e293b;
  line-height: 1.4;
  word-break: break-all;
}

.address-box {
  background: #f8fafc;
  border: 1px solid #edf2f7;
  border-radius: 6px;
  padding: 8px 10px;
  margin-top: 2px;
}

.address-text {
  color: #334155;
  font-weight: 500;
}

.foreign-box {
  background: #f8fafc;
  border: 1px solid #edf2f7;
  border-radius: 6px;
  padding: 6px 10px;
  font-size: 12px;
}

/* 订单行表格定制 */
.order-lines-card {
  padding-bottom: 12px;
}

.clean-order-table {
  container-type: inline-size;
  border-radius: 6px;
  overflow: hidden;
}

.clean-order-table ::v-deep th {
  background: #f8fafc !important;
  color: #334155;
  font-weight: 600;
  font-size: 12px;
}

.line-index {
  color: #64748b;
  font-weight: 600;
}

.product-title {
  font-weight: 600;
  color: #0f172a;
}

.sku-subtitle {
  color: #475569;
}

.item-code-text {
  color: #008b4b;
  font-size: 12px;
}

.price-cell {
  color: #334155;
}

.amount-cell {
  color: #008b4b;
  font-size: 13px;
}

.config-tags-cell {
  min-width: 0;
  display: flex;
  flex-wrap: wrap;
  gap: 4px;
}
.config-tags-cell .el-tag {
  max-width: 100%;
  height: auto;
  white-space: normal;
  overflow-wrap: anywhere;
}
.amount-cell.item-abnormal {
  color: #dc2626;
}
.bom-option-tag {
  display: inline-flex;
  flex-wrap: wrap;
  box-sizing: border-box;
  min-width: 0;
  max-width: 100%;
  padding: 1px 6px;
  border-radius: 5px;
  color: #00763f;
  background: #f0fdf4;
  font-size: 12px;
  line-height: 18px;
  white-space: normal;
}
.bom-option-tag > span {
  min-width: 0;
  max-width: 100%;
  word-break: normal;
  overflow-wrap: anywhere;
}
.order-aftersales-table ::v-deep .cell {
  padding-inline: 6px;
  word-break: normal;
  overflow-wrap: anywhere;
}
.aftersales-heading {
  display: flex;
  justify-content: space-between;
  align-items: center;
  flex-wrap: wrap;
  gap: 8px;
}
.aftersales-heading h4 {
  margin: 0;
}
.as-description {
  white-space: pre-wrap;
}
.as-action-tag {
  margin-block: 2px;
  color: #00763f;
  border-color: #bbf7d0;
  background: #f0fdf4;
}

.drawing-count-badge {
  display: inline-flex;
  align-items: center;
  gap: 3px;
  padding: 2px 8px;
  border-radius: 10px;
  font-size: 11px;
  color: #64748b;
  background: #f1f5f9;
  border: 1px solid #e2e8f0;
}

.drawing-count-badge.is-clickable {
  cursor: pointer;
  transition: all 0.15s ease;
}

.drawing-count-badge.is-clickable:hover {
  border-color: #94a3b8;
  background: #e2e8f0;
}

.drawing-count-badge.has-files {
  color: #00763f;
  background: #f0fdf4;
  border-color: #bbf7d0;
  font-weight: 600;
}

.drawing-count-badge.has-files.is-clickable:hover {
  background: #dcfce7;
  border-color: #008b4b;
}

.drawing-badge-arrow {
  font-size: 10px;
  margin-left: 1px;
}

.title-sub-count--drawing {
  background: #f0fdf4;
  color: #00763f;
}

.title-sub-count--orange {
  background: #ffedd5;
  color: #ea580c;
}

.clean-order-table ::v-deep .el-table__expanded-cell {
  padding: 0;
  overflow: visible;
}

/* 展开的图纸资料跟随明细表可见宽度。 */
.line-expand-box {
  box-sizing: border-box;
  position: sticky;
  left: 12px;
  width: calc(100cqw - 24px);
  margin: 8px 12px 10px;
  padding: 12px 14px;
  background: #f8fafc;
  border: 1px solid #e2e8f0;
  border-left: 3px solid #008b4b;
  border-radius: 6px;
  box-shadow: 0 1px 3px rgba(0, 0, 0, 0.03);
}

.line-expand-head {
  display: flex;
  flex-wrap: wrap;
  overflow-wrap: anywhere;
  align-items: center;
  gap: 8px;
  margin-bottom: 12px;
  padding-bottom: 8px;
  border-bottom: 1px dashed #e2e8f0;
  font-size: 13px;
}

.line-expand-sub {
  margin-left: auto;
  font-size: 12px;
  color: #64748b;
  font-weight: 500;
}

.line-expand-grid {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  gap: 12px;
  margin-bottom: 14px;
}

.expand-info-card {
  background: #ffffff;
  border: 1px solid #e2e8f0;
  border-radius: 6px;
  padding: 10px 12px;
}

.expand-card-title {
  font-size: 12px;
  font-weight: 600;
  color: #1e293b;
  margin-bottom: 8px;
  display: flex;
  align-items: center;
  gap: 5px;
  padding-bottom: 6px;
  border-bottom: 1px solid #f1f5f9;
}

.expand-card-title i {
  color: #008b4b;
}

.expand-kv-list {
  display: flex;
  flex-direction: column;
  gap: 6px;
}

.expand-kv {
  display: flex;
  align-items: flex-start;
  font-size: 12px;
  line-height: 1.4;
}

.expand-kv .lbl {
  color: #64748b;
  width: 76px;
  flex-shrink: 0;
}

.expand-kv .val {
  color: #334155;
  word-break: break-all;
  flex: 1;
}

.expand-kv--full {
  margin-top: 2px;
  padding-top: 6px;
  border-top: 1px dashed #f1f5f9;
}

.line-expand-drawing-section {
  background: #ffffff;
  border: 1px solid #e2e8f0;
  border-radius: 6px;
  padding: 10px 12px;
}

.drawing-section-title {
  font-size: 12px;
  font-weight: 600;
  color: #1e293b;
  margin-bottom: 8px;
  display: flex;
  align-items: center;
  gap: 5px;
}

.drawing-section-title i {
  color: #008b4b;
}

@container (max-width: 800px) {
  .line-expand-compact {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
}
@container (max-width: 540px) {
  .line-expand-compact {
    grid-template-columns: minmax(0, 1fr);
  }
}

.share-users-tags {
  display: inline-flex;
  flex-wrap: wrap;
  gap: 4px;
}

.contract-empty-inline {
  display: flex;
  align-items: center;
  gap: 6px;
  padding: 10px 12px;
  background: #f8fafc;
  border: 1px dashed #cbd5e1;
  border-radius: 6px;
  font-size: 12px;
}

/* 审核进度条卡片 */
.approval-progress-strip {
  display: grid;
  grid-template-columns: minmax(0, 380px) minmax(0, 1fr) minmax(0, 180px);
  align-items: center;
  gap: 16px;
}

.approval-status-block h3 {
  margin: 0 0 6px;
  font-size: 14px;
  color: #0f172a;
}

.approval-status-block > div {
  display: flex;
  gap: 16px;
  font-size: 12px;
  margin-bottom: 4px;
}

.approval-status-block p {
  margin: 0;
  color: #94a3b8;
  font-size: 11px;
}

.approval-node-progress {
  display: flex;
  min-width: 0;
  overflow-x: auto;
  align-items: flex-start;
  padding-top: 2px;
}

.approval-node {
  position: relative;
  flex: 1;
  text-align: center;
}

.approval-node em {
  position: relative;
  z-index: 2;
  display: grid;
  place-items: center;
  width: 22px;
  height: 22px;
  margin: auto;
  border: 1px solid #cbd5e1;
  border-radius: 50%;
  background: #fff;
  font-size: 11px;
  font-style: normal;
  color: #64748b;
}

.approval-node b {
  display: block;
  margin-top: 6px;
  font-size: 11px;
  color: #475569;
}

.approval-node .connector {
  position: absolute;
  right: 50%;
  left: -50%;
  top: 10px;
  height: 2px;
  background: #e2e8f0;
}

.approval-node.done em {
  color: #fff;
  background: #10a65e;
  border-color: #10a65e;
}

.approval-node.done .connector,
.approval-node.active .connector {
  background: #10a65e;
}

.approval-node.active em {
  color: #0284c7;
  border-color: #0284c7;
  background: #f0f9ff;
}

.approval-node.failed em {
  color: #dc2626;
  border-color: #dc2626;
}

.approval-current {
  font-size: 11px;
  text-align: right;
}

.approval-current b {
  display: block;
  margin: 4px 0;
  color: #0284c7;
  font-size: 12px;
}

/* 追踪与审计控制台 (Tabs) */
.wo-children { margin-top: 10px; padding-top: 8px; border-top: 1px dashed #e4e7ed; }
.wo-children-title { font-size: 12px; color: #909399; margin-bottom: 4px; }
.wo-child-row { display: flex; align-items: center; gap: 8px; min-width: 0; padding: 2px 0; font-size: 12px; flex-wrap: wrap; }
.wo-child-row .el-button { padding: 0; }
.wo-child-no { font-size: 12px; }
.wo-child-item { flex: 1 1 120px; min-width: 0; color: #606266; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.wo-child-progress { color: #909399; white-space: nowrap; }
.tracking-console-card {
  padding: 6px 16px 16px;
  scroll-margin-top: 12px;
}

.tracking-console-card--production {
  background: transparent;
  padding: 0;
  border: 0;
  box-shadow: none;
}

.tracking-console-card--production > .tracking-tabs ::v-deep > .el-tabs__header {
  background: #fff;
  border: 1px solid #e2e8f0;
  border-radius: 5px;
  padding: 0 16px;
}

.tracking-tabs ::v-deep .el-tabs__header {
  margin-bottom: 16px;
}

.tracking-tabs ::v-deep .el-tabs__item {
  font-size: 13px;
  font-weight: 500;
  color: #475569;
  height: 44px;
  line-height: 44px;
}

.tracking-tabs ::v-deep .el-tabs__item.is-active {
  color: #008b4b;
  font-weight: 600;
}

.tracking-tabs ::v-deep .el-tabs__active-bar {
  background-color: #008b4b;
}

.tab-badge-num {
  display: inline-block;
  padding: 0 6px;
  height: 16px;
  line-height: 16px;
  border-radius: 8px;
  background: #e2e8f0;
  color: #334155;
  font-size: 10px;
  font-weight: 600;
  margin-left: 4px;
  vertical-align: middle;
}

.tracking-tabs ::v-deep .el-tabs__item.is-active .tab-badge-num {
  background: #eaf7ef;
  color: #008b4b;
}

.tab-pane-content {
  min-height: 180px;
}

.tab-pane-header {
  margin-bottom: 12px;
}

.pane-subtitle {
  color: #64748b;
  font-size: 12px;
}

/* 工单列表卡片 */
.work-order-grid {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(280px, 1fr));
  gap: 12px;
}

.work-order-card-item {
  background: #f8fafc;
  border: 1px solid #e2e8f0;
  border-radius: 6px;
  padding: 12px 14px;
  display: flex;
  flex-direction: column;
  gap: 8px;
}

.wo-head {
  display: flex;
  justify-content: space-between;
  align-items: center;
  border-bottom: 1px solid #edf2f7;
  padding-bottom: 8px;
}

.wo-no {
  color: #0f172a;
  font-size: 13px;
}

.wo-body {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 8px;
}

.wo-field {
  display: flex;
  flex-direction: column;
  gap: 2px;
}

.wo-field .label {
  font-size: 11px;
  color: #64748b;
}

.wo-field .value {
  font-size: 12px;
  color: #1e293b;
}

/* 附件与图纸区 */
.attachments-tab-body {
  display: flex;
  flex-direction: column;
  gap: 20px;
}

.sub-section-title {
  margin-bottom: 10px;
}

.sub-section-title h4 {
  margin: 0;
  font-size: 13px;
  font-weight: 600;
  color: #1e293b;
  display: flex;
  align-items: center;
  gap: 6px;
}

.compact-file-list {
  border: 1px solid #e2e8f0;
  border-radius: 6px;
  overflow: hidden;
}

.compact-file-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  padding: 10px 14px;
  border-bottom: 1px solid #f1f5f9;
  background: #ffffff;
}

.compact-file-row:last-child {
  border-bottom: 0;
}

.compact-file-row:hover {
  background: #f8fafc;
}

.compact-file-main {
  min-width: 0;
}

.compact-file-main b {
  display: block;
  font-size: 13px;
  color: #1e293b;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.compact-file-main span {
  display: block;
  margin-top: 4px;
  color: #64748b;
  font-size: 11px;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.compact-file-actions {
  flex: none;
  white-space: nowrap;
  display: flex;
  align-items: center;
  gap: 8px;
}

.line-file-block {
  margin-bottom: 14px;
}

.line-file-block:last-child {
  margin-bottom: 0;
}

.line-file-title {
  margin-bottom: 8px;
  display: flex;
  align-items: center;
  gap: 8px;
  font-size: 13px;
}

.line-badge {
  background: #e2e8f0;
  color: #334155;
  font-size: 11px;
  font-weight: 600;
  padding: 1px 6px;
  border-radius: 4px;
}

.line-prod {
  font-weight: 600;
  color: #0f172a;
}

/* 操作日志与版本记录 */
.log-grid {
  display: grid;
  grid-template-columns: minmax(0, 1.25fr) minmax(0, 0.95fr);
  gap: 20px;
}

.pane-sub-header {
  display: flex;
  justify-content: space-between;
  align-items: center;
  margin-bottom: 12px;
  padding-bottom: 6px;
  border-bottom: 1px solid #f1f5f9;
}

.pane-sub-header h4 {
  margin: 0;
  font-size: 13px;
  font-weight: 600;
  color: #1e293b;
}

/* 严格满足测试契约的 CSS 规则 */
.sales-order-operation-log__body{max-height:320px;overflow-y:auto;overflow-x:hidden;padding-right:8px}

.sales-order-version-list__body {
  max-width: 100%;
  overflow-x: auto;
  overflow-y: hidden;
}

.sales-order-version-list__body ::v-deep .el-table__header-wrapper {
  position:sticky;top:0;z-index:2;background:#fff;
}

.timeline-log-title {
  display: flex;
  align-items: center;
  gap: 8px;
}

.timeline-log-title b {
  color: #0f172a;
  font-size: 13px;
}

.log-operator-tag {
  background: #f1f5f9;
  color: #475569;
  font-size: 10px;
  padding: 1px 6px;
  border-radius: 4px;
}

.timeline-log-desc {
  margin: 4px 0 0;
  color: #475569;
  font-size: 12px;
  line-height: 1.5;
  word-break: break-word;
}

/* 变更与审核历史 */
.change-history-block {
  margin-bottom: 24px;
}

.section-title-row p {
  margin: 2px 0 10px;
  color: #64748b;
  font-size: 12px;
}

.candidate-history-title {
  display: flex;
  align-items: center;
  gap: 12px;
  margin-bottom: 10px;
}

.candidate-history-title h4 {
  margin: 0;
  font-size: 13px;
  color: #1e293b;
}

.candidate-history-title span {
  color: #64748b;
  font-size: 11px;
}

.order-change-pagination {
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding-top: 10px;
  color: #64748b;
  font-size: 12px;
}

/* 弹窗及公共样式 */
.change-detail-readonly {
  display: grid;
  gap: 12px;
}

.change-detail-meta {
  display: grid;
  grid-template-columns: repeat(4, minmax(0, 1fr));
  border: 1px solid #e2e8f0;
  border-radius: 6px;
  overflow: hidden;
}

.change-detail-meta span {
  display: grid;
  gap: 4px;
  padding: 9px 10px;
  border-right: 1px solid #e2e8f0;
  font-size: 12px;
  color: #334155;
}

.change-detail-meta span:last-child {
  border-right: 0;
}

.change-detail-meta b {
  color: #64748b;
  font-weight: 500;
}

.change-detail-reason {
  border: 1px solid #e2e8f0;
  border-radius: 6px;
  padding: 9px 10px;
  color: #334155;
  font-size: 12px;
}

.change-detail-reason b {
  color: #64748b;
}

.change-detail-reason p {
  margin: 5px 0 0;
  white-space: pre-wrap;
  line-height: 1.6;
}

.green { color: #008b4b; }
.orange { color: #ea580c; }
.danger-link { color: #dc2626 !important; }
.text-muted { color: #94a3b8; }
.font-mono { font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace; }
.font-medium { font-weight: 500; }
.font-semibold { font-weight: 600; }

.sales-detail-page ::v-deep .el-timeline {
  padding-left: 6px;
}

.sales-detail-page ::v-deep .el-timeline-item {
  padding-bottom: 14px;
}

.sales-detail-page ::v-deep .el-timeline-item__wrapper {
  padding-left: 20px;
}

.sales-detail-page ::v-deep .el-timeline-item__timestamp {
  font-size: 11px;
  color: #94a3b8;
}

.sales-detail-page ::v-deep .el-empty {
  padding: 16px 0 12px;
}

.sales-detail-page ::v-deep .el-button--success {
  background: #008b4b;
  border-color: #008b4b;
}
.sales-detail-page ::v-deep .el-button--success.is-plain {
  background: #f0fdf4;
  color: #00763f;
  border-color: #bbf7d0;
}
.sales-detail-page ::v-deep .el-button--success.is-plain:enabled:hover {
  border-color: #008b4b;
}
@media (max-width: 1100px) {
  .tracking-tabs ::v-deep .el-tabs__item {
    padding-inline: 9px;
  }
  .header-actions .el-button {
    padding-inline: 9px;
  }
}

/* ==========================================================================
   全分辨率响应式断点 (自适应 1366px 笔记本、1200px 平板、768px 及 375px 移动端)
   ========================================================================== */
@media (max-width: 1280px) {
  .kpi-metric-strip {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
  .approval-progress-strip {
    grid-template-columns: minmax(0, 1fr);
    gap: 12px;
  }
  .approval-current {
    text-align: left;
  }
  .approval-node-progress {
    overflow-x: auto;
    padding-bottom: 8px;
  }
  .approval-node {
    min-width: 90px;
  }
}

@media (max-width: 1180px) {
  .overview-layout {
    grid-template-columns: minmax(0, 1fr);
  }
  .log-grid {
    grid-template-columns: minmax(0, 1fr);
  }
}

@media (max-width: 768px) {
  .sales-detail-page {
    padding: 10px;
  }
  .detail-header-card {
    flex-direction: column;
    align-items: flex-start;
    padding: 12px;
  }
  .header-actions {
    width: 100%;
    justify-content: flex-start;
  }
  .kpi-metric-strip {
    grid-template-columns: 1fr;
  }
  .kv-grid {
    grid-template-columns: 1fr;
  }
  .change-detail-meta {
    grid-template-columns: 1fr;
  }
  .change-detail-meta span {
    border-right: 0;
    border-bottom: 1px solid #e2e8f0;
  }
  .order-change-pagination {
    flex-direction: column;
    align-items: flex-start;
    gap: 8px;
  }
}

@media (max-width: 480px) {
  .order-no-title {
    font-size: 18px;
  }
  .header-actions .el-button {
    margin-left: 0;
    margin-bottom: 4px;
  }
}
.wo-hierarchy {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 4px 8px;
  color: #64748b;
  line-height: 1.5;
}
.wo-level {
  padding: 1px 7px;
  border-radius: 5px;
  background: #eaf7ef;
  color: #00763f;
  font-weight: 600;
}
.wo-level.is-child {
  background: #eef4f5;
  color: #36656d;
}
.wo-hierarchy .wo-link,
.wo-hierarchy small {
  min-width: 0;
  flex: 1 0 100%;
  overflow-wrap: anywhere;
  white-space: normal;
}
.wo-hierarchy .wo-link {
  color: #008b4b;
  padding: 0;
  text-align: left;
  font-size: 13px;
}
.wo-step {
  display: inline-block;
  max-width: 100%;
  margin: 0 6px 2px 0;
  padding: 1px 6px;
  border-radius: 4px;
  background: #f3f5f9;
  font-size: 12px;
  overflow-wrap: anywhere;
}
.wo-stuck {
  color: #d92d20;
}
</style>
