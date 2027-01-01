<template>
  <main class="assembly-display">
    <!-- 1. 顶部公共看板导航栏 -->
    <header class="kanban-topbar">
      <div class="brand-box">
        <div class="brand-logo">{{ $brand.short_name }}</div>
        <div>
          <div class="brand-title">
            <h1>车间订单与生产看板</h1>
            <span class="public-badge">免登录公共屏 · 订单作业</span>
          </div>
          <div class="brand-sub">工单与发货进度 · 销售备注与定制要求 · 设计图纸</div>
        </div>
      </div>

      <!-- 生产阶段 / 类别切换页签 -->
      <nav class="stage-tabs" aria-label="展示阶段">
        <button
          v-for="item in categories"
          :key="item.value"
          type="button"
          class="stage-tab"
          :class="{ active: (filters.stage_id || filters.type) === item.value }"
          @click="selectStage(item.value)"
        >
          {{ item.label }}
        </button>
      </nav>

      <div class="topbar-right">
        <div class="stat-pill" title="当前分类今天新建的生产工单数">
          <span>今日工单</span>
          <strong class="code-mono">{{ stats ? stats.today_orders : '—' }} 单</strong>
        </div>
        <button
          v-if="pendingChanges.length"
          class="pending-changes-btn"
          type="button"
          @click="openPendingChange"
        >
          <i class="el-icon-warning" /> 待查看修改 {{ pendingChanges.length }}
        </button>
        <button
          class="voice-btn"
          :class="{ on: soundEnabled }"
          type="button"
          :title="soundError || (soundEnabled ? '声音已启用，点击关闭' : '点击启用声音提醒')"
          @click="toggleSound"
        >
          <i :class="soundEnabled ? 'el-icon-bell' : 'el-icon-close-notification'" />
          {{ soundEnabled ? '语音已开启' : '开启语音' }}
        </button>
        <div class="sync-status" role="status">
          <div class="sync-channel">
            <span class="pulse-dot" :class="{ disconnected: connectionState !== 'connected' || dataStale }" />
            <span>{{ connectionLabel }}</span>
            <strong v-if="dataStale">数据过期</strong>
          </div>
          <span>最后成功刷新 {{ formatDateTime(lastSuccessAt) }}</span>
        </div>
        <button v-if="connectionState === 'polling'" type="button" class="voice-btn" @click="connectRealtime">
          <i class="el-icon-refresh" /> 重连实时通道
        </button>
        <div class="live-clock">
          <span>{{ dateLabel }}</span>
          <b class="code-mono">{{ timeLabel }}</b>
        </div>
      </div>
    </header>

    <screen-notice-bar
      screen-key="assembly-display"
      :sound-enabled="soundEnabled"
      @select-work-order="openDetailById"
      @notice-changed="onScreenNoticeChanged"
    />

    <!-- 2. 当天交期 / 待接单语音催办提醒条 -->
    <div v-if="urgentOrders.length" class="urgent-alert-strip" role="status">
      <div class="urgent-left">
        <span class="urgent-tag"><i class="el-icon-warning" /> 当天交期 / 待接单催办 ({{ urgentOrders.length }})</span>
        <button
          v-for="order in urgentOrders"
          :key="order.id"
          type="button"
          class="urgent-chip"
          @click="openDetailById(order.id)"
        >
          <b v-if="order.sales_order_no" class="code-mono">{{ order.sales_order_no }}</b>
          <span class="code-mono">{{ order.work_order_no }}</span>
          <span v-if="order.product_name">({{ order.product_name }})</span>
          <span v-if="order.wait_seconds != null">已等待 <b>{{ waitMinutes(order) }}</b> 分钟</span>
          <span v-else>待接单</span>
        </button>
      </div>
    </div>

    <!-- 3. 状态筛选与综合搜索栏 -->
    <section class="toolbar-wrap" aria-label="订单与工单筛选">
      <div class="toolbar-top-row">
        <!-- 工单状态页签 -->
        <nav class="status-pills" aria-label="工单状态">
          <button
            v-for="item in statuses"
            :key="item.value"
            type="button"
            class="status-pill"
            :class="[item.value, { active: filters.status === item.value }]"
            @click="changeFilter('status', item.value)"
          >
            {{ item.label }}
            <template v-if="stats && ['blocked', 'paused'].includes(item.value)"> ({{ stats[item.value] || 0 }})</template>
          </button>
        </nav>

        <!-- 订单标记筛选 -->
        <div class="order-type-pills">
          <span class="filter-label">订单类型：</span>
          <button
            v-for="item in orderTypes"
            :key="item.value"
            type="button"
            class="type-pill"
            :class="{ active: filters.order_type === item.value }"
            @click="changeFilter('order_type', item.value)"
          >
            {{ item.label }}
          </button>
        </div>
      </div>

      <!-- 搜索表单 -->
      <form class="search-form-row" @submit.prevent="search">
        <el-input
          v-model="filters.order_no"
          size="small"
          clearable
          prefix-icon="el-icon-tickets"
          placeholder="订单号/工单号/发货单号"
          class="filter-input"
          @clear="search"
        />
        <el-input
          v-model="filters.customer"
          size="small"
          clearable
          prefix-icon="el-icon-user"
          placeholder="客户姓名 / 电话"
          class="filter-input"
          @clear="search"
        />
        <el-input
          v-model="filters.product_name"
          size="small"
          clearable
          prefix-icon="el-icon-box"
          placeholder="产品名称 / 半成品名称"
          class="filter-input"
          @clear="search"
        />
        <div class="date-range-box">
          <el-date-picker
            v-model="filters.create_from"
            size="small"
            type="date"
            value-format="yyyy-MM-dd"
            placeholder="创建开始日期"
            popper-class="assembly-date-picker"
            clearable
            @change="search"
          />
          <span class="date-sep">至</span>
          <el-date-picker
            v-model="filters.create_to"
            size="small"
            type="date"
            value-format="yyyy-MM-dd"
            placeholder="创建结束日期"
            popper-class="assembly-date-picker"
            clearable
            @change="search"
          />
        </div>
        <el-button size="small" type="success" icon="el-icon-search" native-type="submit" :loading="loading" class="btn-search">
          查询
        </el-button>
        <el-button size="small" icon="el-icon-refresh-left" @click="resetFilters">
          重置
        </el-button>
      </form>
    </section>

    <!-- 4. 主工作区：全宽以订单为主卡片，内部树形下挂主工单与半成品子工单 -->
    <section v-loading="loading" class="workspace-single">
      <div v-if="listError" class="display-error" role="alert">
        <i class="el-icon-warning-outline" /> {{ listError }}
        <el-button type="text" @click="loadList">重新加载</el-button>
      </div>

      <div v-else-if="!loading && !rows.length" class="empty-card">
        <i class="el-icon-document-Remove" />
        <p>{{ emptyMessage || '暂无符合筛选条件的订单与作业' }}</p>
        <el-button v-if="!emptyMessage" size="small" @click="resetFilters">清空筛选条件</el-button>
      </div>

      <article
        v-for="row in rows"
        :key="row.order_group_key || row.id"
        class="order-group-card"
        :class="[orderAlertClass(row), { 'is-new-order': isOrderNew(row) }]"
      >
        <!-- 4.1 订单卡片顶栏 -->
        <div class="order-card-header" :class="{ 'has-detail': firstWorkOrder(row) }" @click="openDetail(row, firstWorkOrder(row))">
          <div class="order-head-left">
            <span v-if="isOrderNew(row)" class="new-badge">新下达</span>
            <span class="order-source-badge" :class="{ stock: row.source_type === 'stock' }">
              {{ row.source_label || (row.sales_order_no ? '销售订单' : '库存备货') }}
            </span>
            <strong class="order-no-title code-mono">
              {{ row.display_order_no || row.sales_order_no || row.work_order_no || '—' }}
            </strong>

            <!-- 订单标签（加急 / 定制 / 延迟 / 普通） -->
            <span
              v-for="(tag, idx) in row.tags || []"
              :key="tag.code || idx"
              class="badge"
              :class="badgeClass(tag)"
            >
              {{ tag.label }}
            </span>

            <span v-if="row.salesperson" class="badge badge-sales">
              销售: {{ row.salesperson }}
            </span>
            <span v-if="row.customer_name" class="badge badge-customer">
              客户: {{ row.customer_name }}
            </span>
            <span v-if="row.platform_name" class="badge badge-platform">
              {{ row.platform_name }}
            </span>
          </div>

          <div class="order-head-right">
            <span
              v-if="row.required_delivery_date"
              class="delivery-pill code-mono"
              :class="{ 'urgent-due': row.is_overdue || hasUrgentTag(row) }"
            >
              <i class="el-icon-date" /> 交期: {{ row.required_delivery_date }}
              <template v-if="row.due_hint"> ({{ row.due_hint }})</template>
            </span>
            <span v-if="firstWorkOrder(row)" class="wo-summary-pill">
              主工单 {{ row.main_work_order_count != null ? row.main_work_order_count : 1 }} 张
              <template v-if="row.sub_work_order_count"> · 子工单 {{ row.sub_work_order_count }} 张</template>
              · 公开图纸 {{ (row.order_drawings || []).length }} 份
            </span>
            <span v-if="row.shipment_operations && row.shipment_operations.length" class="wo-summary-pill">
              发货作业 {{ row.shipment_operations.length }} 项
            </span>
            <button
              v-if="firstWorkOrder(row)"
              type="button"
              class="btn-open-modal"
              @click.stop="openDetail(row, firstWorkOrder(row))"
            >
              <i class="el-icon-view" /> 查看详情与图纸
            </button>
          </div>
        </div>

        <!-- 4.2 订单级醒目销售备注、关键技术配置与内联设计图缩略图 -->
        <div class="order-brief-banner">
          <div class="remarks-area">
            <div class="tech-spec-chips">
              <span v-if="row.electric_label" class="spec-chip voltage">
                ⚡ 电压: {{ row.electric_label }}
              </span>
              <span
                v-if="row.need_pump_label"
                class="spec-chip"
                :class="row.need_pump_label.includes('需要') ? 'pump-yes' : 'pump-no'"
              >
                💧 {{ row.need_pump_label }}
              </span>
              <span v-if="row.logistics_requirement" class="spec-chip logistics">
                🚚 物流/包装: {{ row.logistics_requirement }}
              </span>
              <button
                v-if="hasSalesOrder(row) && row.has_changed && row.latest_change_id"
                type="button"
                class="diff-alert-btn"
                @click.stop="openSpecificChange(row.latest_change_id)"
              >
                ⚠️ 销售已修改 ({{ row.change_count }}次<template v-if="row.latest_change_by"> · {{ row.latest_change_by }}</template>) · 点击查看修改对比 &gt;
              </button>
            </div>

            <div class="remark-line">
              <span class="remark-tag">{{ hasSalesOrder(row) ? '销售整单备注' : '备货备注' }}</span>
              <span :class="row.order_remark || row.order_note ? 'remark-text-strong' : 'text-muted'">
                {{ row.order_remark || row.order_note || '无整单特殊备注' }}
              </span>
            </div>

            <div v-if="row.customer_remark" class="remark-line">
              <span class="remark-tag">客户备注</span>
              <span class="remark-text-strong">{{ row.customer_remark }}</span>
            </div>

            <div
              v-for="(lineRem, lIdx) in row.line_remarks || []"
              :key="'lr-' + lIdx"
              class="remark-line"
            >
              <span class="remark-tag custom-tag">订单行与定制</span>
              <span>{{ lineRem }}</span>
            </div>
          </div>

          <!-- 订单及下挂工单设计图纸缩略图直出 -->
          <div v-if="firstWorkOrder(row)" class="inline-drawings-strip">
            <template v-if="(row.order_drawings || []).length">
              <div
                v-for="(drawing, dIdx) in (row.order_drawings || []).slice(0, 5)"
                :key="drawing.id || drawing.url || dIdx"
                class="drawing-mini-card"
                :title="'点击查看图纸：' + (drawing.name || '设计图')"
                @click.stop="openDetailWithDrawing(row, drawing)"
              >
                <div class="drawing-mini-thumb">
                  <span class="drawing-scope-tag" :class="{ sub: drawing.scope_type === 'sub' }">
                    {{ drawing.scope_type === 'sub' ? '子工单图' : (drawing.scope_type === 'main' ? '主工单图' : '订单图') }}
                  </span>
                  <img
                    v-if="isImageFile(drawing) && !failedThumbnails[drawing.url]"
                    :src="safeFileUrl(drawing)"
                    :alt="drawing.name"
                    @error="$set(failedThumbnails, drawing.url, true)"
                  >
                  <div v-else class="drawing-file-icon">
                    <i :class="isPdfFile(drawing) ? 'el-icon-document-checked' : 'el-icon-picture-outline'" />
                    <small>{{ fileExtLabel(drawing) }}</small>
                  </div>
                </div>
                <div class="drawing-mini-name">{{ drawing.name || '设计图纸' }}</div>
              </div>
              <button
                v-if="(row.order_drawings || []).length > 5"
                type="button"
                class="more-drawings-btn"
                @click.stop="openDetail(row, firstWorkOrder(row))"
              >
                +{{ row.order_drawings.length - 5 }} 份图纸
              </button>
            </template>
            <div v-else class="no-drawing-pill">
              <i class="el-icon-picture-outline" /> 暂无公开图纸
            </div>
          </div>
        </div>

        <!-- 4.3 订单下挂工单树（主工单 + 树形缩进半成品子工单） -->
        <div v-if="firstWorkOrder(row)" class="nested-workorders-section">
          <div class="nested-wo-header">
            <span>📋 下挂生产工单树（点击任意工单行弹出详情与对应图纸）</span>
            <span class="header-sub-meta">下单时间：{{ formatDateTime(row.created_at) }}</span>
          </div>

          <div class="wo-tree-list">
            <div
              v-for="wo in rowWorkOrders(row)"
              :key="wo.id"
              class="wo-node-card"
              :class="[wo.block_type, { 'is-child': wo.is_sub }]"
              @click="openDetail(row, wo)"
            >
              <div class="wo-top-row">
                <div class="wo-identity">
                  <span class="wo-role-tag" :class="wo.is_sub ? 'sub' : 'main'">
                    {{ wo.role_label || (wo.is_sub ? '子工单 · 半成品' : '主工单') }}
                  </span>
                  <span class="wo-no code-mono">{{ wo.work_order_no }}</span>
                  <span class="wo-product-name">{{ wo.product_name }}</span>
                  <span class="wo-qty-badge code-mono">× {{ wo.planned_qty }} {{ wo.unit_name }}</span>
                  <span v-if="wo.specification || wo.item_code" class="wo-spec-pill">
                    规格: {{ wo.specification || '标准' }}<template v-if="wo.item_code"> · {{ wo.item_code }}</template>
                  </span>
                </div>

                <div class="wo-status-group">
                  <span class="wo-state-badge" :class="wo.block_type || wo.tone || wo.status_code">
                    {{ wo.status_label }}
                    <template v-if="wo.todo_qty != null">
                      (待做 {{ wo.todo_qty }} / 已完成 {{ wo.completed_qty }})
                    </template>
                  </span>
                  <span v-if="wo.kitting_text" class="kitting-badge" :class="wo.kitting_type || 'ready'">
                    {{ wo.kitting_text }}
                  </span>
                </div>
              </div>

              <div v-if="alertReason(wo)" class="wo-alert" :class="wo.block_type">{{ alertReason(wo) }}</div>

              <div class="wo-ops-row">
                <div class="stage-groups">
                  <div v-for="stage in operationGroups(wo.operations)" :key="stage.key" class="ops-chain">
                    <strong class="stage-name">{{ stage.name }}</strong>
                    <span v-for="op in stage.operations" :key="op.id" class="op-step" :class="op.tone || op.status_code">
                      <b>{{ op.name }}</b>
                      <span class="code-mono">{{ op.completed }}/{{ op.planned }}</span>
                      <span>· {{ op.worker }}</span>
                    </span>
                  </div>
                  <span v-if="!wo.block_type && !(wo.operations || []).length" class="op-step pending">{{ row.stage_name || wo.status_label }}</span>
                </div>

                <div class="wo-meta-right">
                  <span v-if="wo.semi_text" class="semi-summary-text">{{ wo.semi_text }}</span>
                  <span v-if="wo.wo_remark" class="wo-inline-remark" :title="wo.wo_remark">
                    <i class="el-icon-warning-outline" /> {{ wo.wo_remark }}
                  </span>
                  <button
                    v-if="wo.units && wo.units.length"
                    type="button"
                    class="unit-sn-trigger code-mono"
                    @click.stop="toggleSnExpand(wo.id)"
                  >
                    编号({{ wo.units.length }}) {{ expandedSnWoIds[wo.id] ? '▲' : '▼' }}
                  </button>
                  <button
                    type="button"
                    class="btn-wo-detail"
                    @click.stop="openDetail(row, wo)"
                  >
                    详情与图纸 &gt;
                  </button>
                </div>
              </div>

              <!-- 单台/单件序列号 (SN) 展开抽屉 -->
              <div v-if="expandedSnWoIds[wo.id] && wo.units && wo.units.length" class="sn-drawer" @click.stop>
                <span class="sn-drawer-label">单件/单台追踪：</span>
                <span v-for="u in wo.units" :key="u.id || u.serial_no" class="sn-chip code-mono">
                  <b>{{ u.serial_no }}</b>
                  <span>工序: {{ u.current_op }}</span>
                  <span class="sn-state">{{ u.status_label }}</span>
                </span>
              </div>
            </div>
          </div>
        </div>
        <div v-if="row.shipment_operations && row.shipment_operations.length" class="nested-workorders-section">
          <div class="nested-wo-header">
            <span>发货作业</span>
            <span v-if="!firstWorkOrder(row)" class="header-sub-meta">下单时间：{{ formatDateTime(row.created_at) }}</span>
          </div>
          <div class="wo-tree-list">
            <div v-for="stage in operationGroups(row.shipment_operations)" :key="stage.key" class="shipment-stage">
              <div class="wo-identity">
                <strong class="stage-name">{{ stage.name }}</strong>
                <span class="wo-no code-mono">{{ stage.shipmentNo }} · {{ stage.packageNo }}</span>
              </div>
              <div v-for="op in stage.operations" :key="op.id" class="ops-chain">
                <span class="op-step" :class="op.tone || op.status_code">
                  <b>{{ op.operation_name }}</b>
                  <span class="code-mono">{{ op.completed }}/{{ op.planned }}</span>
                  <span>· {{ op.status_label }}</span>
                </span>
                <span>{{ op.product_name }}</span>
                <span v-if="op.work_order_nos && op.work_order_nos.length" class="wo-no code-mono">{{ op.work_order_nos.join('、') }}</span>
              </div>
            </div>
          </div>
        </div>
      </article>

      <!-- 底部分页栏 (默认 10 条/页) -->
      <footer class="display-pagination">
        <div>
          共 {{ total == null ? '—' : total }} 单
          <span class="page-size">10 单/页</span>
        </div>
        <el-pagination
          background
          :current-page="page"
          :page-size="10"
          :total="total || 0"
          :pager-count="5"
          layout="prev, pager, next"
          @current-change="changePage"
        />
      </footer>
    </section>

    <!-- 5. 居中大弹窗：订单/工单详情与设计图纸检视台 (原右侧详情页改为弹窗) -->
    <el-dialog
      :title="detailDialogTitle"
      :visible.sync="detailVisible"
      width="1180px"
      top="5vh"
      custom-class="assembly-dialog assembly-detail-dialog"
      :close-on-click-modal="false"
      @closed="afterDetailClosed"
    >
      <div v-loading="detailLoading" class="dialog-content">
        <div v-if="detailError" class="dialog-error" role="alert">
          {{ detailError }}
          <el-button type="text" @click="loadDetail()">重新加载</el-button>
        </div>

        <template v-else-if="detail">
          <!-- 弹窗顶部：同订单下主/子工单快速切换栏 -->
          <div v-if="detailWorkOrders.length > 1" class="modal-wo-switcher">
            <span class="switcher-label">切换本单下挂工单：</span>
            <button
              v-for="wo in detailWorkOrders"
              :key="wo.id"
              type="button"
              class="wo-switch-pill"
              :class="{ active: activeModalWo && activeModalWo.id === wo.id }"
              @click="selectModalWorkOrder(wo)"
            >
              <span class="role-dot" :class="wo.is_sub ? 'sub' : 'main'">{{ wo.is_sub ? '子' : '主' }}</span>
              <span class="code-mono">{{ wo.work_order_no }}</span>
              <b>{{ wo.product_name }}</b>
              <span class="code-mono">×{{ wo.planned_qty }}{{ wo.unit_name }}</span>
            </button>
          </div>

          <div class="modal-grid-2">
            <!-- 弹窗左栏：设计图纸高清预览区 -->
            <div class="modal-drawing-col">
              <div class="modal-section-head">
                <h4><i class="el-icon-picture-outline" /> 公开图纸与技术附件 ({{ modalDrawings.length }})</h4>
                <a
                  v-if="activeDrawing && safeFileUrl(activeDrawing)"
                  class="el-button el-button--mini el-button--success is-plain"
                  :href="safeFileUrl(activeDrawing)"
                  target="_blank"
                  rel="noopener noreferrer"
                >
                  新窗口打开原图
                </a>
              </div>

              <div v-if="modalDrawings.length" class="drawing-source-tabs">
                <button
                  v-for="(d, idx) in modalDrawings"
                  :key="`${d.work_order_id}-${d.scope_type}-${idx}`"
                  type="button"
                  class="ds-tab"
                  :class="{ active: activeDrawing === d }"
                  @click="pickModalDrawing(d)"
                >
                  [{{ drawingSource(d) }}] {{ d.name || `图纸${idx + 1}` }}
                </button>
              </div>

              <template v-if="activeDrawing">
                <div v-loading="drawingPreviewLoading" class="blueprint-stage">
                  <div v-if="drawingPreviewError" class="preview-error-box">
                    <i class="el-icon-warning-outline" />
                    <p>{{ drawingPreviewError }}</p>
                    <a
                      v-if="safeFileUrl(activeDrawing)"
                      class="el-button el-button--small"
                      :href="safeFileUrl(activeDrawing)"
                      target="_blank"
                      rel="noopener noreferrer"
                    >
                      直接打开原文件
                    </a>
                  </div>
                  <img
                    v-else-if="isImageFile(activeDrawing)"
                    :key="drawingLoadSeq"
                    :data-load-seq="drawingLoadSeq"
                    :src="safeFileUrl(activeDrawing)"
                    :alt="activeDrawing.name"
                    class="stage-image"
                    @load="onDrawingImageSettled"
                    @error="onDrawingImageSettled"
                  >
                  <iframe
                    v-else-if="isPdfFile(activeDrawing) && activePdfBlobUrl"
                    :key="activePdfBlobUrl"
                    :src="activePdfBlobUrl"
                    title="PDF 图纸预览"
                    class="stage-iframe"
                  />
                  <div v-else-if="!drawingPreviewLoading" class="preview-error-box">
                    <i class="el-icon-document" />
                    <p>{{ activeDrawing.name }}</p>
                    <a
                      v-if="safeFileUrl(activeDrawing)"
                      class="el-button el-button--small el-button--success"
                      :href="safeFileUrl(activeDrawing)"
                      target="_blank"
                      rel="noopener noreferrer"
                    >
                      下载 / 打开查看
                    </a>
                  </div>
                </div>
                <div class="blueprint-caption">
                  <span>[{{ drawingSource(activeDrawing) }}] {{ activeDrawing.name }}</span>
                  <span v-if="activeDrawing.updated_at" class="code-mono">{{ activeDrawing.updated_at }}</span>
                </div>
              </template>

              <div v-else class="empty-drawing-stage">
                <i class="el-icon-picture-outline" />
                <p>本工单暂无专属图纸</p>
              </div>

              <!-- 兼容展示整单商品与附件表 -->
              <div v-if="(detail.products || []).length" class="modal-products-box">
                <div class="modal-section-head" style="margin-top:12px;">
                  <h4><i class="el-icon-s-goods" /> 订单设备清单</h4>
                </div>
                <table class="detail-products">
                  <thead>
                    <tr>
                      <th>名称</th>
                      <th>数量</th>
                      <th>备注与配置</th>
                      <th>行附件</th>
                    </tr>
                  </thead>
                  <tbody>
                    <tr v-for="(product, index) in detail.products || []" :key="product.id || index">
                      <td>{{ text(product.name) }}</td>
                      <td>{{ text(product.quantity) }}{{ product.unit }}</td>
                      <td>{{ text(product.remark) }}</td>
                      <td><AssemblyAttachments :files="product.attachments || []" /></td>
                    </tr>
                  </tbody>
                </table>
              </div>
            </div>

            <!-- 弹窗右栏：销售订单备注 + 当前选中工单工序与用料明细 -->
            <div class="modal-info-col">
              <!-- 销售订单核心备注卡片 -->
              <div class="info-block highlight-sales">
                <div class="info-block-title">
                  <span>📌 {{ hasSalesOrder(detail) ? '销售订单核心信息与备注' : '备货工单信息与备注' }} ({{ detail.display_order_no || detail.sales_order_no || detail.work_order_no }})</span>
                  <div v-if="hasSalesOrder(detail)" class="title-actions">
                    <button
                      v-if="detail.latest_change_id"
                      type="button"
                      class="diff-alert-btn"
                      @click="openSpecificChange(detail.latest_change_id)"
                    >
                      最新修改对比
                    </button>
                    <button type="button" class="btn-history-link" @click="openHistory">
                      修改记录
                    </button>
                  </div>
                </div>
                <div class="kv-list">
                  <div class="kv-row">
                    <span class="kv-lbl">客户 / 销售</span>
                    <span class="kv-val">
                      {{ text(detail.customer_name) }}
                      <template v-if="detail.customer_phone"> ({{ detail.customer_phone }})</template>
                      ｜ 销售：{{ text(detail.salesperson) }}
                    </span>
                  </div>
                  <div class="kv-row">
                    <span class="kv-lbl">要求交期</span>
                    <span class="kv-val code-mono">
                      {{ text(detail.required_delivery_date) }}
                      <template v-if="detail.due_hint"> ({{ detail.due_hint }})</template>
                    </span>
                  </div>
                  <div class="kv-row">
                    <span class="kv-lbl">电压 / 水泵</span>
                    <span class="kv-val text-danger-strong">
                      {{ text(detail.electric_label) }} ｜ {{ text(detail.need_pump_label) }}
                    </span>
                  </div>
                  <div class="kv-row">
                    <span class="kv-lbl">整单备注</span>
                    <span class="kv-val remark-highlight">{{ text(detail.order_remark || detail.order_note) }}</span>
                  </div>
                  <div v-if="(detail.line_remarks || []).length" class="kv-row">
                    <span class="kv-lbl">行与定制要求</span>
                    <div class="kv-val">
                      <div v-for="(lr, i) in detail.line_remarks" :key="i">{{ lr }}</div>
                    </div>
                  </div>
                  <div class="kv-row">
                    <span class="kv-lbl">物流与地址</span>
                    <span class="kv-val">
                      {{ text(detail.logistics_requirement || (detail.production_remarks && detail.production_remarks.logistics)) }}
                      <template v-if="detail.address"> · {{ detail.address }}</template>
                    </span>
                  </div>
                </div>
              </div>

              <!-- 当前选中工单详情卡片 -->
              <div v-if="activeModalWo" class="info-block">
                <div class="info-block-title">
                  <span>🔧 当前工单执行详情 ({{ activeModalWo.work_order_no }})</span>
                  <span class="wo-role-tag" :class="activeModalWo.is_sub ? 'sub' : 'main'">
                    {{ activeModalWo.role_label }}
                  </span>
                </div>
                <div class="kv-list">
                  <div v-if="alertReason(activeModalWo)" class="wo-alert" :class="activeModalWo.block_type">{{ alertReason(activeModalWo) }}</div>
                  <div class="kv-row">
                    <span class="kv-lbl">产品与数量</span>
                    <span class="kv-val">
                      <b>{{ activeModalWo.product_name }}</b> × {{ activeModalWo.planned_qty }} {{ activeModalWo.unit_name }}
                      (已完成 {{ activeModalWo.completed_qty }} / 待做 {{ activeModalWo.todo_qty }})
                    </span>
                  </div>
                  <div class="kv-row">
                    <span class="kv-lbl">规格型号</span>
                    <span class="kv-val">
                      {{ text(activeModalWo.specification) }}
                      <template v-if="activeModalWo.item_code"> · {{ activeModalWo.item_code }}</template>
                    </span>
                  </div>
                  <div class="kv-row">
                    <span class="kv-lbl">齐套 / 交接</span>
                    <span class="kv-val">
                      <span class="kitting-badge" :class="activeModalWo.kitting_type || 'ready'">
                        {{ activeModalWo.kitting_text }}
                      </span>
                      <span v-if="activeModalWo.semi_text" style="margin-left:6px;">{{ activeModalWo.semi_text }}</span>
                    </span>
                  </div>
                  <div class="kv-row">
                    <span class="kv-lbl">工单工艺备注</span>
                    <span class="kv-val">{{ text(activeModalWo.wo_remark) }}</span>
                  </div>
                </div>

                <!-- 工序进度条 -->
                <div v-if="activeModalWo.operations && activeModalWo.operations.length" class="modal-ops-section">
                  <div class="sub-label">工序实时进度：</div>
                  <div v-for="stage in operationGroups(activeModalWo.operations)" :key="stage.key" class="ops-chain">
                    <strong class="stage-name">{{ stage.name }}</strong>
                    <span v-for="op in stage.operations" :key="op.id" class="op-step" :class="op.tone || op.status_code">
                      <b>{{ op.name }}</b>
                      <span v-if="op.planned !== '-'" class="code-mono">{{ op.completed }}/{{ op.planned }}</span>
                      <span>· {{ op.worker }}</span>
                    </span>
                  </div>
                </div>

                <div v-if="detail.shipment_operations && detail.shipment_operations.length" class="modal-ops-section">
                  <div class="sub-label">本订单发货作业</div>
                  <div v-for="stage in operationGroups(detail.shipment_operations)" :key="stage.key" class="ops-chain">
                    <strong class="stage-name">{{ stage.name }} · {{ stage.packageNo }}</strong>
                    <span v-for="op in stage.operations" :key="op.id" class="op-step" :class="op.tone || op.status_code">
                      <b>{{ op.operation_name }}</b>
                      <span class="code-mono">{{ op.completed }}/{{ op.planned }}</span>
                      <span>· {{ op.status_label }}</span>
                    </span>
                  </div>
                </div>
                <!-- 工单用料齐套表 -->
                <div v-if="activeModalWo.materials && activeModalWo.materials.length" class="modal-materials-section">
                  <div class="sub-label">本工单用料明细 ({{ activeModalWo.materials.length }} 项)：</div>
                  <div class="mini-table-scroll">
                    <table class="mini-mat-table">
                      <thead>
                        <tr>
                          <th>物料名称</th>
                          <th>规格 / 下料尺寸</th>
                          <th>已领 / 需求</th>
                          <th>状态</th>
                        </tr>
                      </thead>
                      <tbody>
                        <tr v-for="m in activeModalWo.materials" :key="m.id">
                          <td>{{ m.component_item_name }}</td>
                          <td>{{ m.specification || '—' }}</td>
                          <td class="code-mono">{{ m.issued_qty }} / {{ m.required_qty }} {{ m.unit_name }}</td>
                          <td>
                            <span :class="m.is_short ? 'mat-short' : 'mat-ok'">
                              {{ m.is_short ? '待领/缺料' : '已齐' }}
                            </span>
                          </td>
                        </tr>
                      </tbody>
                    </table>
                  </div>
                </div>
              </div>
            </div>
          </div>
        </template>
      </div>
      <span slot="footer">
        <el-button type="success" @click="detailVisible = false">关闭</el-button>
      </span>
    </el-dialog>

    <!-- 6. 历史修改记录弹窗 -->
    <el-dialog
      title="订单修改记录"
      :visible.sync="historyVisible"
      width="1100px"
      top="8vh"
      custom-class="assembly-dialog assembly-history-dialog"
      :close-on-click-modal="false"
      @closed="afterHistoryClosed"
    >
      <div v-loading="historyLoading" class="dialog-content">
        <p class="history-order">
          订单 / 工单 <span>{{ detail && (detail.display_order_no || detail.sales_order_no || detail.work_order_no) }}</span>
        </p>
        <div v-if="historyError" class="dialog-error" role="alert">
          {{ historyError }}
          <el-button type="text" @click="loadHistory">重新加载</el-button>
        </div>
        <template v-else-if="versions.length">
          <div class="version-tabs">
            <button
              v-for="(version, index) in versions"
              :key="version.id || index"
              type="button"
              :class="{ active: versionIndex === index }"
              @click="versionIndex = index"
            >
              {{ version.label || (version.is_original ? '原数据' : `第${index}次修改`) }}
            </button>
          </div>
          <div class="version-meta">
            <span>{{ currentVersion.is_original ? '创建人' : '修改人' }}</span>
            {{ text(currentVersion.actor_name) }}
            <span>{{ currentVersion.is_original ? '创建日期' : '修改日期' }}</span>
            {{ formatDateTime(currentVersion.occurred_at) }}
          </div>
          <AssemblySnapshot :snapshot="currentVersion.snapshot || {}" />
        </template>
        <div v-else-if="!historyLoading" class="display-empty">暂无修改记录</div>
      </div>
      <span slot="footer"><el-button type="success" @click="historyVisible = false">关闭</el-button></span>
    </el-dialog>

    <!-- 7. 订单修改前后对比提醒弹窗 -->
    <el-dialog
      :visible.sync="changeVisible"
      width="1020px"
      top="8vh"
      custom-class="assembly-dialog assembly-change-dialog"
      :close-on-click-modal="false"
      @closed="afterChangeClosed"
    >
      <template slot="title">
        <span class="change-title"><i class="el-icon-warning" /> 销售订单修改前后对比</span>
      </template>
      <div v-loading="changeLoading" class="dialog-content">
        <p class="change-order">
          {{ change ? `订单 ${change.sales_order_no || change.work_order_no || ''} 修改内容对比` : '订单修改提醒' }}
        </p>
        <div v-if="changeError" class="dialog-error" role="alert">
          {{ changeError }}
          <el-button type="text" @click="loadChange">重新加载</el-button>
        </div>
        <template v-else-if="change">
          <div class="version-tabs">
            <button type="button" :class="{ active: changeSide === 'before' }" @click="changeSide = 'before'">修改前</button>
            <button type="button" :class="{ active: changeSide === 'after' }" @click="changeSide = 'after'">修改后</button>
          </div>
          <div v-if="changeSummaries.length" class="change-summary">
            <div v-for="(item, index) in changeSummaries" :key="index">
              {{ item.label }}：<span>{{ item.before }}</span>
              <i class="el-icon-right" />
              <strong>{{ item.after }}</strong>
            </div>
          </div>
          <AssemblySnapshot :snapshot="change[changeSide] || {}" :previous="changeSide === 'after' ? change.before : null" show-headings />
        </template>
      </div>
      <span slot="footer"><el-button @click="changeVisible = false">关闭</el-button></span>
    </el-dialog>
  </main>
</template>

<script>
import { getAssemblyChange, getAssemblyHistory, getAssemblyWorkOrder, listAssemblyWorkOrders, readAssemblyPdf, safeAssemblyFileUrl } from '@/api/erp/assemblyDisplay'
import { connectAssemblyDisplay } from '@/services/assemblyDisplayRealtime'
import ScreenNoticeBar from '@/components/common/ScreenNoticeBar.vue'
import AssemblyAttachments from './AssemblyAttachments.vue'
import AssemblySnapshot from './AssemblySnapshot.vue'

const POLL_INTERVAL_MS = 60000
const localDate = date => `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}-${String(date.getDate()).padStart(2, '0')}`

const defaultFilters = () => ({
  type: 'all',
  stage_id: null,
  status: 'all',
  create_from: '',
  create_to: '',
  customer: '',
  product_name: '',
  order_no: '',
  order_type: 'all'
})

export default {
  name: 'AssemblyDisplay',
  components: { AssemblyAttachments, AssemblySnapshot, ScreenNoticeBar },
  data() {
    return {
      filters: defaultFilters(),
      displayStages: [],
      emptyMessage: '',
      orderTypes: [
        { value: 'all', label: '全部' },
        { value: 'urgent', label: '加急订单' },
        { value: 'customized', label: '定制订单' },
        { value: 'delayed', label: '延迟订单' },
        { value: 'ordinary', label: '普通订单' }
      ],
      statuses: [
        { value: 'all', label: '全部' },
        { value: 'blocked', label: '生产受阻' },
        { value: 'wait', label: '待接单' },
        { value: 'accept', label: '进行中' },
        { value: 'paused', label: '已暂停' },
        { value: 'complete', label: '已完成' },
        { value: 'cancel', label: '已取消' }
      ],
      rows: [],
      stats: null,
      total: 0,
      page: 1,
      loading: false,
      listError: '',
      listRequest: 0,
      urgentOrders: [],
      lastSuccessAt: 0,
      urgentSignature: '',
      now: Date.now(),
      connectionState: 'connecting',
      soundEnabled: false,
      soundError: '',
      pendingChanges: [],
      activeChangeEvent: null,
      newWorkOrderIds: [],
      expandedSnWoIds: {},
      failedThumbnails: {},

      // 详情与图纸居中弹窗状态
      detailVisible: false,
      detailLoading: false,
      detailError: '',
      detail: null,
      detailId: null,
      detailRequest: 0,
      activeModalWo: null,
      activeDrawing: null,
      activePdfBlobUrl: '',
      drawingPreviewLoading: false,
      drawingPreviewError: '',
      drawingLoadSeq: 0,

      // 历史版本与变更对比弹窗状态
      historyVisible: false,
      historyLoading: false,
      historyError: '',
      versions: [],
      versionIndex: 0,
      changeVisible: false,
      changeLoading: false,
      changeError: '',
      change: null,
      changeSide: 'after'
    }
  },
  computed: {
    categories() {
      const tabs = [
        { value: 'all', label: '全部阶段' },
        ...this.displayStages.map(stage => ({ value: stage.id, label: stage.name }))
      ]
      if (this.displayStages.some(stage => stage.execution_context === 'production')) {
        tabs.push({ value: 'stock', label: '常规备货单' })
      }
      return tabs
    },
    dateLabel() {
      const date = new Date(this.now)
      return `${localDate(date)} 星期${'日一二三四五六'[date.getDay()]}`
    },
    timeLabel() {
      const date = new Date(this.now)
      return `${String(date.getHours()).padStart(2, '0')}:${String(date.getMinutes()).padStart(2, '0')}:${String(date.getSeconds()).padStart(2, '0')}`
    },
    connectionLabel() {
      return ({
        connected: '实时已订阅',
        reconnecting: '通道重连中',
        polling: '仅定时轮询（实时通道未连接）'
      })[this.connectionState] || '实时通道连接中'
    },
    dataStale() {
      // 刷新失败立即提示。后台休眠可能暂停定时器，超过一轮轮询加 HTTP 超时也不能视作最新数据。
      return Boolean(this.listError || (this.lastSuccessAt && this.now - this.lastSuccessAt > POLL_INTERVAL_MS + 20000))
    },
    currentVersion() {
      return this.versions[this.versionIndex] || {}
    },
    detailWorkOrders() {
      if (!this.detail) return []
      return this.rowWorkOrders(this.detail)
    },
    modalDrawings() {
      if (!this.detail) return []
      const list = [...(this.detail.order_drawings || [])]
      if (!list.length) {
        ;(this.detail.products || []).forEach(product => list.push(...(product.attachments || [])))
      }
      // 整单按 URL 去重可能抹去同一文件的其他工单来源。节点 drawings 也混有订单行附件，
      // 只补回服务端明确标识的工单图，不能把整组附件当作该工单专属图。
      const known = new Set(list.map(d => d.id))
      this.detailWorkOrders.forEach(wo => {
        for (const file of wo.drawings || []) {
          if (!String(file.id).startsWith('wo-drawing-') || known.has(file.id)) continue
          known.add(file.id)
          list.push({
            ...file,
            work_order_id: wo.id,
            scope_type: wo.is_sub ? 'sub' : 'main',
            scope_label: `${wo.is_sub ? '子工单' : '主工单'} ${wo.work_order_no}`
          })
        }
      })
      return list
    },
    detailDialogTitle() {
      if (!this.detail) return '订单与工单详情 · 设计图纸'
      const orderNo = this.detail.display_order_no || this.detail.sales_order_no || this.detail.work_order_no || ''
      const wo = this.activeModalWo
      const source = this.hasSalesOrder(this.detail) ? `订单 ${orderNo}` : '备货'
      return wo ? `${source} · 工单 ${wo.work_order_no} (${wo.product_name || ''}) 详情与设计图` : `${source} 详情与设计图`
    },
    changeSummaries() {
      if (!this.change) return []
      const before = this.change.before || {}
      const after = this.change.after || {}
      const summary = []
      const add = (label, oldValue, value) => {
        if (JSON.stringify(oldValue == null ? '' : oldValue) !== JSON.stringify(value == null ? '' : value)) {
          summary.push({ label, before: this.text(oldValue), after: this.text(value) })
        }
      }
      ;[
        ['customer_name', '客户名'],
        ['customer_phone', '手机号'],
        ['address', '客户地址'],
        ['order_note', '工单备注']
      ].forEach(([field, label]) => add(label, before[field], after[field]))
      const previousProducts = before.products || []
      ;(after.products || []).forEach((product, index) => {
        const previous = (product.id != null ? previousProducts.find(item => String(item.id) === String(product.id)) : previousProducts[index]) || {}
        if (!Object.keys(previous).length) {
          summary.push({
            label: '新增设备',
            before: '—',
            after: `${product.name || '设备'} × ${product.quantity == null ? '—' : product.quantity}${product.unit || ''}`
          })
          return
        }
        ;[
          ['name', '设备名称'],
          ['quantity', '设备数量'],
          ['unit', '设备单位'],
          ['remark', '设备备注']
        ].forEach(([field, label]) => add(label, previous[field], product[field]))
        const fileNames = files => (files || []).map(file => file.name || '附件').join('、') || '—'
        if (JSON.stringify(previous.attachments || []) !== JSON.stringify(product.attachments || [])) {
          summary.push({ label: '设备图纸', before: fileNames(previous.attachments), after: fileNames(product.attachments) })
        }
      })
      previousProducts.forEach((product, index) => {
        const found = product.id != null ? (after.products || []).some(item => String(item.id) === String(product.id)) : (after.products || [])[index]
        if (!found) {
          summary.push({
            label: '移除设备',
            before: `${product.name || '设备'} × ${product.quantity == null ? '—' : product.quantity}${product.unit || ''}`,
            after: '—'
          })
        }
      })
      return summary
    }
  },
  created() {
    this.seenEvents = new Set()
    this.changeNotifications = new Map()
    this.realtimeSession = 0
    this.historyRequest = 0
    this.changeRequest = 0
    this.speechQueue = []
    this.nextUrgentAt = 0
    this.loadList()
    this.clockTimer = window.setInterval(() => {
      this.now = Date.now()
    }, 1000)
    this.connectRealtime()
  },
  beforeDestroy() {
    this.destroyed = true
    this.listRequest += 1
    this.detailRequest += 1
    this.clearDrawingPreview()
    this.changeNotifications.forEach(notification => notification.close())
    this.realtimeSession += 1
    window.clearInterval(this.clockTimer)
    window.clearTimeout(this.urgentTimer)
    window.clearTimeout(this.refreshTimer)
    window.clearTimeout(this.speechTimer)
    if (this.speaking && window.speechSynthesis) window.speechSynthesis.cancel()
    if (this.stopRealtime) this.stopRealtime()
  },
  methods: {
    text(value) {
      return value === null || value === undefined || value === '' ? '—' : value
    },
    orderAlertClass(row) {
      const wos = this.rowWorkOrders(row)
      if (wos.some(wo => wo.block_type === 'blocked')) return 'has-blocked'
      return wos.some(wo => wo.block_type === 'paused') ? 'has-paused' : ''
    },
    alertReason(wo) {
      if (wo.block_type === 'blocked' && wo.block_reason) return '阻断原因：' + wo.block_reason
      if (wo.block_type === 'paused' && wo.pause_reason) return '暂停原因：' + wo.pause_reason
      return ''
    },
    formatDateTime(value) {
      if (!value) return '—'
      const date = new Date(value)
      if (Number.isNaN(date.getTime())) return String(value)
      return `${localDate(date)} ${[date.getHours(), date.getMinutes(), date.getSeconds()].map(number => String(number).padStart(2, '0')).join(':')}`
    },
    rowWorkOrders(row) {
      // 直发订单没有生产工单，显式的空数组必须保留，不能把销售单号当成工单编号。
      if (Array.isArray(row.work_orders)) {
        return row.work_orders
      }
      return [
        {
          id: row.id,
          work_order_no: row.work_order_no,
          is_sub: false,
          role_label: '主工单',
          product_name: row.device_name || '生产设备',
          planned_qty: row.quantity != null ? row.quantity : 1,
          completed_qty: 0,
          todo_qty: row.quantity != null ? row.quantity : 1,
          unit_name: row.unit || '台',
          status_label: row.status_label || row.stage_name || '待处理',
          block_type: row.block_type,
          block_reason: row.block_reason,
          pause_reason: row.pause_reason,
          kitting_text: '',
          kitting_type: 'ready',
          operations: [],
          units: [],
          materials: [],
          drawings: []
        }
      ]
    },
    firstWorkOrder(row) {
      const list = this.rowWorkOrders(row)
      return list[0] || null
    },
    operationGroups(operations) {
      const groups = new Map()
      for (const op of operations || []) {
        const key = [op.stage_id, op.stage_name, op.package_id].join(':')
        if (!groups.has(key)) {
          groups.set(key, {
            key, name: op.stage_name, shipmentNo: op.shipment_no, packageNo: op.package_no, operations: []
          })
        }
        groups.get(key).operations.push(op)
      }
      return Array.from(groups.values())
    },
    isOrderNew(row) {
      const wos = this.rowWorkOrders(row)
      return wos.some(w => this.newWorkOrderIds.includes(String(w.id))) || this.newWorkOrderIds.includes(String(row.id))
    },
    hasUrgentTag(row) {
      return (row.tags || []).some(t => t.code === 'urgent')
    },
    hasSalesOrder(row) {
      return Boolean(row && row.source_type !== 'stock' && row.sales_order_id)
    },
    badgeClass(tag) {
      return ({ urgent: 'badge-urgent', customized: 'badge-custom', delayed: 'badge-delay' })[tag.code] || 'badge-ordinary'
    },
    safeFileUrl(file) {
      return file ? safeAssemblyFileUrl(file.url) : ''
    },
    isImageFile(file) {
      if (!file) return false
      const mime = String(file.mime_type || '').toLowerCase()
      return /^image\/(png|jpeg|gif|webp|bmp)$/.test(mime) || /\.(png|jpe?g|gif|webp|bmp)$/i.test(file.name || file.url || '')
    },
    isPdfFile(file) {
      if (!file) return false
      const mime = String(file.mime_type || '').toLowerCase()
      return mime === 'application/pdf' || /\.pdf$/i.test(file.name || file.url || '')
    },
    fileExtLabel(file) {
      if (!file) return 'FILE'
      if (this.isPdfFile(file)) return 'PDF'
      const m = String(file.name || file.url || '').match(/\.([a-z0-9]{2,5})(?:$|\?)/i)
      return m ? m[1].toUpperCase() : '图纸'
    },
    toggleSnExpand(woId) {
      this.$set(this.expandedSnWoIds, woId, !this.expandedSnWoIds[woId])
    },
    selectStage(value) {
      if ((this.filters.stage_id || this.filters.type) === value) return
      this.filters.stage_id = typeof value === 'number' ? value : null
      this.filters.type = value === 'stock' ? 'stock' : 'all'
      this.search()
    },
    changeFilter(field, value) {
      if (this.filters[field] === value) return
      this.filters[field] = value
      this.search()
    },
    resetFilters() {
      this.filters = defaultFilters()
      this.page = 1
      this.loadList()
    },
    search() {
      if (this.filters.create_from && this.filters.create_to && this.filters.create_from > this.filters.create_to) {
        this.$message.warning('开始日期不能晚于结束日期')
        return
      }
      this.page = 1
      this.loadList()
    },
    changePage(page) {
      this.page = page
      this.loadList()
    },
    async loadList(refreshUrgentTimer = true) {
      const request = ++this.listRequest
      this.loading = true
      try {
        const params = { ...this.filters, page: this.page, per_page: 10 }
        Object.keys(params).forEach(k => {
          if (params[k] === '' || params[k] === null) delete params[k]
        })
        const response = await listAssemblyWorkOrders(params)
        if (request !== this.listRequest || this.destroyed) return false
        const data = response.data.data
        this.displayStages = data.display_stages || []
        this.emptyMessage = data.empty_message || ''
        // 轮询期间阶段可能被管理员关闭。清除已失效的选项并重新读取当前可见范围。
        if (!this.categories.some(item => item.value === (this.filters.stage_id || this.filters.type))) {
          this.filters.stage_id = null
          this.filters.type = 'all'
          this.page = 1
          return this.loadList(refreshUrgentTimer)
        }
        const list = data.list
        const lastPage = Math.max(1, Number(list.last_page) || 1)
        if (this.page > lastPage) {
          this.page = lastPage
          return this.loadList(refreshUrgentTimer)
        }
        this.rows = list.data || []
        this.total = Number(list.total) || 0
        this.stats = data.stats || null
        this.urgentOrders = data.urgent_orders || []
        this.lastSuccessAt = Date.now()
        this.listError = ''
        const signature = this.urgentOrders.map(order => `${order.id}:${order.work_order_no}`).join('|')
        const changed = signature !== this.urgentSignature
        this.urgentSignature = signature
        if (refreshUrgentTimer) this.scheduleUrgent(changed)
        return true
      } catch (error) {
        if (request !== this.listRequest || this.destroyed) return false
        this.listError = error.userMessage || '看板数据加载失败，请稍后重试'
        this.rows = []
        this.stats = null
        this.total = null
        this.urgentOrders = []
        this.urgentSignature = ''
        if (refreshUrgentTimer) this.scheduleUrgent()
        return false
      } finally {
        if (request === this.listRequest) this.loading = false
      }
    },
    openDetailById(woId) {
      this.openDetail({ id: woId }, { id: woId })
    },
    async openDetail(orderRow, targetWo = null, preferredDrawing = null) {
      const id = (targetWo && targetWo.id) || orderRow.id
      if (!id) return
      this.clearDrawingPreview()
      this.detailId = id
      this.detail = null
      this.activeModalWo = null
      this.detailVisible = true
      const clearIds = this.rowWorkOrders(orderRow).map(w => String(w.id))
      this.newWorkOrderIds = this.newWorkOrderIds.filter(item => !clearIds.includes(item) && item !== String(id))
      await this.loadDetail(preferredDrawing)
    },
    openDetailWithDrawing(orderRow, drawing) {
      const targetWo = this.rowWorkOrders(orderRow).find(w => Number(w.id) === Number(drawing.work_order_id)) || this.firstWorkOrder(orderRow)
      this.openDetail(orderRow, targetWo, drawing)
    },
    async loadDetail(preferredDrawing = null, selectedId = null) {
      const id = this.detailId
      const request = ++this.detailRequest
      this.detailLoading = true
      this.detailError = ''
      try {
        const response = await getAssemblyWorkOrder(id)
        if (request !== this.detailRequest || !this.detailVisible) return
        this.detail = response.data.data
        const wos = this.detailWorkOrders
        const selected = wos.find(w => String(w.id) === String(selectedId || id))
        if (!selected) {
          this.clearDrawingPreview()
          this.detailError = '当前工单不在返回的工单清单中，请重新加载'
          return
        }
        this.selectModalWorkOrder(selected, preferredDrawing)
      } catch (error) {
        if (request === this.detailRequest) {
          this.detailError = error.userMessage || '详情加载失败'
        }
      } finally {
        if (request === this.detailRequest) this.detailLoading = false
      }
    },
    drawingSource(drawing) {
      const labels = { main: '主工单', sub: '子工单', order: '订单', shared: '共享图纸' }
      return drawing.scope_label || labels[drawing.scope_type] || '设备附件'
    },
    selectModalWorkOrder(wo, preferredDrawing = null) {
      const drawings = this.modalDrawings
      // 订单图也会带主工单 ID，只有用户主动点了具体缩略图才按该订单来源打开。
      // 列表和详情分别签发短时图纸链接，刷新后仍按同一附件及所属工单定位。
      const requested = preferredDrawing && drawings.find(d =>
        (d.id ? d.id === preferredDrawing.id : d.url === preferredDrawing.url) && d.scope_type === preferredDrawing.scope_type &&
        String(d.work_order_id) === String(preferredDrawing.work_order_id)
      )
      const own = wo && drawings.find(d => ['main', 'sub'].includes(d.scope_type) && String(d.work_order_id) === String(wo.id))
      this.pickModalDrawing(requested || own || drawings.find(d => d.scope_type === 'shared'), wo)
    },
    clearDrawingPreview() {
      // 无图工单也必须作废上次请求，防止旧 PDF 或图片回调在新工单下回填。
      this.drawingLoadSeq += 1
      this.clearPdfBlob()
      this.activeDrawing = null
      this.drawingPreviewLoading = false
      this.drawingPreviewError = ''
    },
    async pickModalDrawing(drawing, wo = this.activeModalWo) {
      this.clearDrawingPreview()
      this.activeModalWo = wo
      if (!drawing) return
      const seq = this.drawingLoadSeq
      this.activeDrawing = drawing
      const url = this.safeFileUrl(drawing)
      if (!url) {
        this.drawingPreviewError = '图纸地址不可用'
        return
      }
      if (this.isImageFile(drawing)) {
        this.drawingPreviewLoading = true
        return
      }
      if (this.isPdfFile(drawing)) {
        this.drawingPreviewLoading = true
        try {
          const blobUrl = await readAssemblyPdf(url)
          if (seq !== this.drawingLoadSeq || this.destroyed) {
            URL.revokeObjectURL(blobUrl)
            return
          }
          this.activePdfBlobUrl = blobUrl
        } catch {
          if (seq === this.drawingLoadSeq) {
            this.drawingPreviewError = 'PDF 预览加载失败，请点击右上角打开原图'
          }
        } finally {
          if (seq === this.drawingLoadSeq) {
            this.drawingPreviewLoading = false
          }
        }
      }
    },
    onDrawingImageSettled(event) {
      if (Number(event.target.dataset.loadSeq) !== this.drawingLoadSeq) return
      this.drawingPreviewLoading = false
      if (event.type === 'error') this.drawingPreviewError = '图纸加载失败，请点击右上角新窗口打开原图'
    },
    clearPdfBlob() {
      if (this.activePdfBlobUrl) {
        URL.revokeObjectURL(this.activePdfBlobUrl)
        this.activePdfBlobUrl = ''
      }
    },
    openSpecificChange(changeId) {
      const key = String(changeId)
      const index = this.pendingChanges.findIndex(item => String(item.change_id) === key)
      const event = index === -1 ? { change_id: changeId } : this.pendingChanges.splice(index, 1)[0]
      const notification = this.changeNotifications.get(key)
      if (notification) notification.close()
      // 另一张通知可直接点开。原通知若尚未加载出内容，需要保留在待查看队列中。
      const previous = this.activeChangeEvent
      if (previous && previous.event_id && !this.change && String(previous.change_id) !== key) {
        this.pendingChanges.unshift(previous)
      }
      this.activeChangeEvent = event
      this.change = null
      this.changeSide = 'after'
      this.changeVisible = true
      this.loadChange()
    },
    openHistory() {
      if (!this.hasSalesOrder(this.detail)) return
      this.historyVisible = true
      this.versions = []
      this.versionIndex = 0
      this.loadHistory()
    },
    async loadHistory() {
      const id = this.detailId || (this.detail && this.detail.id)
      if (!id) return
      const request = ++this.historyRequest
      const current = () => request === this.historyRequest && this.historyVisible && !this.destroyed
      this.historyLoading = true
      this.historyError = ''
      try {
        const response = await getAssemblyHistory(id)
        if (current()) this.versions = response.data.data.versions || []
      } catch (error) {
        if (current()) this.historyError = error.userMessage || '修改记录加载失败'
      } finally {
        if (current()) this.historyLoading = false
      }
    },
    afterDetailClosed() {
      if (this.detailVisible) return
      this.detailRequest += 1
      this.clearDrawingPreview()
      this.detailId = null
      this.detail = null
      this.activeModalWo = null
      this.openPendingChange()
    },
    afterHistoryClosed() {
      this.openPendingChange()
    },
    connectRealtime() {
      const session = ++this.realtimeSession
      const stop = this.stopRealtime
      this.stopRealtime = null
      this.connectionState = session === 1 ? 'connecting' : 'reconnecting'
      try {
        if (stop) stop()
        this.stopRealtime = connectAssemblyDisplay(
          event => {
            if (session === this.realtimeSession) this.onRealtimeEvent(event)
          },
          state => {
            if (session === this.realtimeSession) this.onConnectionState(state)
          }
        )
      } catch {
        // 构造失败后没有客户端负责重连。忽略半初始化通道的迟到回调，保留独立的 HTTP 刷新。
        this.realtimeSession += 1
        this.connectionState = 'polling'
      }
    },
    onConnectionState(state) {
      // 连接建立后 Echo 仍要订阅频道，只有订阅回调才会发出 connected。
      if (state === 'connected') {
        if (this.connectionState !== 'connected') this.scheduleRefresh()
        this.connectionState = 'connected'
      } else if (['connecting', 'unavailable'].includes(state)) {
        if (state === 'unavailable' || this.connectionState !== 'connecting') this.connectionState = 'reconnecting'
      } else {
        this.connectionState = 'polling'
      }
    },
    onScreenNoticeChanged(id) {
      // 告警与旧改单事件可能来自同一次提交，合并刷新且不打断当前筛选和翻页。
      if (this.detailVisible && (!id || this.detailWorkOrders.some(wo => String(wo.id) === String(id)))) {
        this.refreshOpenDetail = true
      }
      this.scheduleRefresh()
    },
    scheduleRefresh() {
      window.clearTimeout(this.refreshTimer)
      this.refreshTimer = window.setTimeout(() => {
        if (this.destroyed) return
        this.loadList()
        if (this.refreshOpenDetail && this.detailVisible) {
          this.loadDetail(this.activeDrawing, this.activeModalWo && this.activeModalWo.id)
        }
        this.refreshOpenDetail = false
      }, 250)
    },
    onRealtimeEvent(event) {
      if (!event || !event.event_id || this.seenEvents.has(String(event.event_id))) return
      this.seenEvents.add(String(event.event_id))
      if (this.seenEvents.size > 300) this.seenEvents.delete(this.seenEvents.values().next().value)
      this.scheduleRefresh()
      if (event.type === 'work_order.created') {
        this.newWorkOrderIds = [...new Set([...this.newWorkOrderIds, ...(event.work_order_ids || []).map(String)])].slice(-100)
        this.$notify({ title: '新工单已生成', message: '', type: 'success', duration: 7500 })
        this.speak('新工单已生成')
      } else if (event.type === 'order.changed' && event.change_id) {
        if (this.activeChangeEvent && String(this.activeChangeEvent.change_id) === String(event.change_id)) return
        if (this.pendingChanges.some(item => String(item.change_id) === String(event.change_id))) return
        this.pendingChanges.push(event)
        this.speak('有工单被修改，请查看修改内容')
        this.openPendingChange()
        // 已自动打开的首条不再产生常驻通知；其余通知只能打开自己的记录。
        if (this.activeChangeEvent === event) return
        const changeId = event.change_id
        const key = String(changeId)
        const notification = this.$notify({
          title: '有订单被修改',
          message: `修改记录 #${changeId} · 点击查看修改内容`,
          type: 'warning',
          duration: 0,
          onClick: () => this.openSpecificChange(changeId),
          onClose: () => this.changeNotifications.delete(key)
        })
        this.changeNotifications.set(key, notification)
      }
    },
    openPendingChange() {
      if (this.detailVisible || this.historyVisible || this.changeVisible || !this.pendingChanges.length) return
      this.openSpecificChange(this.pendingChanges[0].change_id)
    },
    async loadChange() {
      const event = this.activeChangeEvent
      if (!event) return
      // 途中切换后同一事件对象可能重新入队，不能只比较对象引用。
      const request = ++this.changeRequest
      const current = () => request === this.changeRequest && this.changeVisible && !this.destroyed
      this.changeLoading = true
      this.changeError = ''
      try {
        const response = await getAssemblyChange(event.change_id)
        if (current()) this.change = response.data.data
      } catch (error) {
        if (current()) this.changeError = error.userMessage || '修改内容加载失败，请重试'
      } finally {
        if (current()) this.changeLoading = false
      }
    },
    afterChangeClosed() {
      if (this.changeVisible) return
      this.activeChangeEvent = null
      this.change = null
      this.openPendingChange()
    },
    toggleSound() {
      if (this.soundEnabled) {
        this.soundEnabled = false
        this.speechQueue = []
        this.scheduleUrgent()
        if (window.speechSynthesis) window.speechSynthesis.cancel()
        return
      }
      if (!window.speechSynthesis || !window.SpeechSynthesisUtterance) {
        this.soundError = '当前浏览器不支持声音播报'
        this.$message.warning(this.soundError)
        return
      }
      this.soundError = ''
      this.speak('声音提醒已开启', true)
    },
    speak(message, enable = false) {
      if ((!this.soundEnabled && !enable) || !window.speechSynthesis || this.destroyed) return
      if (this.speaking) {
        if (!enable && !this.speechQueue.includes(message)) this.speechQueue.push(message)
        return
      }
      const utterance = new window.SpeechSynthesisUtterance(message)
      utterance.lang = 'zh-CN'
      this.speaking = true
      let done = false
      const finish = (error, canceled = false) => {
        if (done) return
        done = true
        window.clearTimeout(this.speechTimer)
        this.speaking = false
        if (canceled) return
        if (error) {
          this.soundEnabled = false
          this.speechQueue = []
          this.soundError = '声音播放失败，请点击重新启用'
          if (!this.destroyed) this.$message.warning(this.soundError)
        } else if (enable) {
          this.soundEnabled = true
          this.soundError = ''
          this.scheduleUrgent(true)
        }
        if (this.soundEnabled && this.speechQueue.length) this.speak(this.speechQueue.shift())
      }
      utterance.onend = () => finish(false)
      utterance.onerror = event => finish(true, ['canceled', 'interrupted'].includes(event.error) && (!this.soundEnabled || this.destroyed))
      this.speechTimer = window.setTimeout(() => finish(true), 20000)
      try {
        window.speechSynthesis.speak(utterance)
      } catch {
        finish(true)
      }
    },
    waitSeconds(order) {
      return Math.max(0, Number(order.wait_seconds) || 0) + Math.max(0, Math.floor((this.now - this.lastSuccessAt) / 1000))
    },
    waitMinutes(order) {
      return Math.floor(this.waitSeconds(order) / 60)
    },
    urgentDelay() {
      const longest = Math.max(0, ...this.urgentOrders.map(this.waitSeconds))
      return (longest >= 3600 ? 30 : longest >= 1800 ? 60 : longest >= 900 ? 120 : longest >= 300 ? 180 : 300) * 1000
    },
    scheduleUrgent(immediate = false) {
      window.clearTimeout(this.urgentTimer)
      if (this.destroyed) return
      const audible = this.soundEnabled && this.urgentOrders.length
      if (!audible) this.nextUrgentAt = 0
      else if (immediate || !this.nextUrgentAt) this.nextUrgentAt = Date.now() + 1000
      const delay = audible ? Math.min(POLL_INTERVAL_MS, Math.max(1000, this.nextUrgentAt - Date.now())) : POLL_INTERVAL_MS
      this.urgentTimer = window.setTimeout(async () => {
        const fresh = await this.loadList(false)
        if (this.destroyed) return
        if (fresh && this.soundEnabled && this.urgentOrders.length && Date.now() >= this.nextUrgentAt) {
          const numbers = this.urgentOrders.slice(0, 3).map(order => order.work_order_no).join('，')
          this.speak(`当天发货有${this.urgentOrders.length}张工单待接单。${numbers}${this.urgentOrders.length > 3 ? '等工单' : ''}，请及时处理`)
          this.nextUrgentAt = Date.now() + this.urgentDelay()
        }
        this.scheduleUrgent()
      }, delay)
    }
  }
}
</script>

<style scoped>
.assembly-display {
  display: flex;
  flex-direction: column;
  width: 100%;
  min-width: 0;
  overflow-wrap: anywhere;
  min-height: 100vh;
  background: #f1f5f9;
  color: #0f172a;
  font-size: 13px;
}

.code-mono {
  font-family: "JetBrains Mono", Consolas, Monaco, monospace;
}

/* 1. 顶部导航栏 */
.kanban-topbar {
  background: #fff;
  color: #0f172a;
  padding: 14px 20px;
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px 16px;
  flex-wrap: wrap;
  position: sticky;
  top: 0;
  z-index: 100;
  border-bottom: 1px solid #e2e8f0;
}

.brand-box {
  display: flex;
  min-width: 0;
  align-items: center;
  gap: 12px;
}

.brand-logo {
  min-width: 38px;
  padding: 0 5px;
  box-sizing: border-box;
  white-space: nowrap;
  height: 38px;
  border-radius: 8px;
  background: linear-gradient(135deg, #10b981 0%, #008b4b 100%);
  display: flex;
  align-items: center;
  justify-content: center;
  font-weight: 800;
  font-size: 15px;
  color: #fff;
  flex-shrink: 0;
}

.brand-title {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 8px;
}

.brand-title h1 {
  margin: 0;
  font-size: 17px;
  font-weight: 700;
  color: #0f172a;
}

.public-badge {
  font-size: 11px;
  font-weight: 600;
  padding: 2px 8px;
  border-radius: 999px;
  background: #f0fdf4;
  color: #006334;
  border: 1px solid #bbf7d0;
}

.brand-sub {
  font-size: 11px;
  color: #64748b;
  margin-top: 2px;
}

.stage-tabs {
  display: flex;
  min-width: 0;
  max-width: 100%;
  box-sizing: border-box;
  border: 1px solid #e2e8f0;
  padding: 2px;
  border-radius: 18px;
  gap: 2px;
  flex-wrap: wrap;
}

.stage-tab {
  min-width: 0;
  overflow-wrap: anywhere;
  border: none;
  background: transparent;
  color: #475569;
  padding: 6px 9px;
  border-radius: 16px;
  font-size: 12px;
  font-weight: 600;
  cursor: pointer;
  transition: all 0.16s;
}

.stage-tab:hover,
.stage-tab.active {
  background: #f0fdf4;
  color: #006334;
  box-shadow: inset 0 0 0 1px #bbf7d0;
}

.topbar-right {
  display: flex;
  flex: 1 1 auto;
  justify-content: flex-end;
  min-width: 0;
  align-items: center;
  gap: 8px 12px;
  flex-wrap: wrap;
}

.stat-pill {
  background: #f8fafc;
  border: 1px solid #e2e8f0;
  padding: 5px 10px;
  border-radius: 16px;
  display: flex;
  align-items: baseline;
  gap: 6px;
}

.stat-pill span {
  font-size: 12px;
  color: #475569;
}

.stat-pill strong {
  font-size: 13px;
  color: #0f172a;
}

.pending-changes-btn {
  background: #f59e0b;
  color: #fff;
  border: none;
  padding: 5px 12px;
  border-radius: 6px;
  font-size: 12px;
  font-weight: 700;
  cursor: pointer;
}

.voice-btn {
  border: 1px solid #cbd5e1;
  background: #fff;
  color: #334155;
  padding: 5px 11px;
  border-radius: 6px;
  font-size: 12px;
  font-weight: 600;
  cursor: pointer;
  display: inline-flex;
  align-items: center;
  gap: 5px;
}

.voice-btn.on {
  border-color: #008b4b;
  color: #fff;
  background: #008b4b;
}

.voice-btn:hover {
  border-color: #00763f;
  color: #fff;
  background: #00763f;
}

.sync-status {
  font-size: 11px;
  color: #64748b;
}

.sync-channel {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 8px;
  color: #006334;
}

.sync-channel strong {
  color: #b45309;
}

.live-clock {
  font-size: 12px;
  color: #0f172a;
  display: flex;
  align-items: center;
  gap: 6px;
}

.live-clock b {
  font-size: 14px;
  color: #0f172a;
}

.pulse-dot {
  width: 8px;
  height: 8px;
  border-radius: 50%;
  background: #10b981;
  box-shadow: 0 0 0 3px rgba(16, 185, 129, 0.28);
}

.pulse-dot.disconnected {
  background: #f59e0b;
  box-shadow: 0 0 0 3px rgba(245, 158, 11, 0.28);
}

/* 2. 当天交期/待接单语音催办条 */
.urgent-alert-strip {
  background: linear-gradient(90deg, #fef2f2 0%, #fff7ed 100%);
  border-bottom: 1px solid #fecaca;
  padding: 8px 20px;
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  flex-wrap: wrap;
}

.urgent-left {
  display: flex;
  min-width: 0;
  align-items: center;
  gap: 8px;
  flex-wrap: wrap;
}

.urgent-tag {
  background: #dc2626;
  color: #fff;
  font-weight: 700;
  font-size: 12px;
  padding: 3px 9px;
  border-radius: 5px;
  display: inline-flex;
  align-items: center;
  gap: 4px;
}

.urgent-chip {
  max-width: 100%;
  flex-wrap: wrap;
  background: #fff;
  border: 1px solid #fca5a5;
  color: #b91c1c;
  padding: 3px 10px;
  border-radius: 999px;
  font-weight: 600;
  font-size: 12px;
  cursor: pointer;
  display: inline-flex;
  align-items: center;
  gap: 6px;
}

.urgent-chip:hover {
  background: #fee2e2;
}

/* 3. 筛选与工具栏 */
.toolbar-wrap {
  background: #fff;
  border: 1px solid #e2e8f0;
  border-radius: 10px;
  margin: 16px auto 0;
  width: min(1680px, calc(100% - 40px));
  box-sizing: border-box;
  padding: 12px 16px;
  display: flex;
  flex-direction: column;
  gap: 10px;
}

.toolbar-top-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  flex-wrap: wrap;
}

.status-pills,
.order-type-pills {
  display: flex;
  align-items: center;
  gap: 6px;
  flex-wrap: wrap;
}

.filter-label {
  font-size: 12px;
  color: #64748b;
  font-weight: 600;
}

.status-pill,
.type-pill {
  border: 1px solid #e2e8f0;
  background: #fff;
  color: #334155;
  padding: 5px 12px;
  border-radius: 16px;
  font-size: 12.5px;
  font-weight: 600;
  cursor: pointer;
  transition: all 0.15s;
}

.status-pill.blocked {
  color: #b91c1c;
  background: #fef2f2;
  border-color: #fca5a5;
}

.status-pill.paused {
  color: #b45309;
  background: #fffbeb;
  border-color: #fcd34d;
}

.status-pill:hover,
.type-pill:hover {
  border-color: #00763f;
  color: #00763f;
}

.status-pill.active,
.type-pill.active {
  background: #008b4b;
  border-color: #008b4b;
  color: #fff;
}

.search-form-row {
  display: flex;
  align-items: center;
  gap: 10px;
  flex-wrap: wrap;
}

.filter-input {
  width: 210px;
}

.date-range-box {
  display: flex;
  align-items: center;
  gap: 6px;
}

.date-range-box ::v-deep .el-date-editor.el-input {
  width: 160px;
}

.date-sep {
  color: #64748b;
  font-size: 12px;
}

.btn-search {
  background: #008b4b;
  border-color: #008b4b;
}

/* 4. 全宽主工作区：以订单为主，内部树形下挂工单 */
.workspace-single {
  flex: 1;
  min-width: 0;
  box-sizing: border-box;
  padding: 14px 20px 24px;
  max-width: 1720px;
  width: 100%;
  margin: 0 auto;
  display: flex;
  flex-direction: column;
  gap: 14px;
}

.display-error,
.dialog-error {
  display: flex;
  align-items: center;
  justify-content: center;
  gap: 10px;
  padding: 18px;
  border-radius: 8px;
  background: #fffbeb;
  border: 1px solid #fde68a;
  color: #b45309;
}

.empty-card {
  background: #fff;
  border: 1px solid #e2e8f0;
  border-radius: 10px;
  padding: 48px 20px;
  text-align: center;
  color: #64748b;
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 10px;
}

.empty-card i {
  font-size: 36px;
  color: #94a3b8;
}

.order-group-card {
  background: #ffffff;
  border: 1.5px solid #cbd5e1;
  border-radius: 10px;
  box-shadow: 0 1px 3px rgba(15, 23, 42, 0.05);
  overflow: hidden;
  transition: all 0.16s ease;
}

.order-group-card:hover {
  border-color: #008b4b;
  box-shadow: 0 4px 12px rgba(15, 23, 42, 0.08);
}

.order-group-card.is-new-order {
  border-color: #10b981;
  box-shadow: 0 0 0 2px rgba(16, 185, 129, 0.18);
}

.order-group-card.has-blocked {
  border-left: 5px solid #dc4747;
}

.order-group-card.has-paused {
  border-left: 5px solid #d97706;
}

.order-card-header {
  background: linear-gradient(90deg, #f8fafc 0%, #f1f5f9 100%);
  padding: 10px 16px;
  border-bottom: 1px solid #e2e8f0;
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 10px;
  flex-wrap: wrap;
}

.order-card-header.has-detail {
  cursor: pointer;
}

.order-head-left,
.order-head-right {
  display: flex;
  min-width: 0;
  align-items: center;
  gap: 8px;
  flex-wrap: wrap;
}

.new-badge {
  background: #10b981;
  color: #fff;
  font-size: 11px;
  font-weight: 700;
  padding: 2px 7px;
  border-radius: 4px;
}

.order-source-badge {
  background: #dc2626;
  color: #fff;
  font-size: 11px;
  font-weight: 700;
  padding: 2px 7px;
  border-radius: 4px;
}

.order-source-badge.stock {
  background: #475569;
}

.order-no-title {
  font-size: 16px;
  font-weight: 800;
  color: #0f172a;
}

.badge {
  font-size: 11.5px;
  font-weight: 700;
  padding: 2px 8px;
  border-radius: 4px;
  display: inline-flex;
  align-items: center;
}

.badge-urgent {
  background: #fef2f2;
  color: #dc2626;
  border: 1px solid #fca5a5;
}

.badge-custom {
  background: #f5f3ff;
  color: #7c3aed;
  border: 1px solid #ddd6fe;
}

.badge-delay {
  background: #fffbeb;
  color: #d97706;
  border: 1px solid #fde68a;
}

.badge-ordinary {
  background: #f0fdf4;
  color: #008b4b;
  border: 1px solid #bbf7d0;
}

.badge-sales {
  background: #fff1f2;
  color: #be123c;
  border: 1px solid #fecdd3;
}

.badge-customer {
  background: #f1f5f9;
  color: #1e293b;
  border: 1px solid #cbd5e1;
}

.badge-platform {
  background: #f1f5f9;
  color: #475569;
  border: 1px solid #cbd5e1;
}

.delivery-pill {
  font-size: 12px;
  font-weight: 700;
  padding: 3px 9px;
  border-radius: 5px;
  background: #fff;
  border: 1px solid #cbd5e1;
  color: #334155;
}

.delivery-pill.urgent-due {
  background: #fef2f2;
  border-color: #fca5a5;
  color: #dc2626;
}

.wo-summary-pill {
  font-size: 12px;
  font-weight: 600;
  color: #0f172a;
  background: #e2e8f0;
  padding: 3px 9px;
  border-radius: 5px;
}

.btn-open-modal {
  border: 1px solid #008b4b;
  background: #e8f5e9;
  color: #008b4b;
  padding: 4px 11px;
  border-radius: 5px;
  font-size: 12px;
  font-weight: 700;
  cursor: pointer;
  transition: all 0.15s;
}

.btn-open-modal:hover {
  background: #008b4b;
  color: #ffffff;
}

/* 订单销售备注与图纸直出条 */
.order-brief-banner {
  padding: 10px 16px;
  background: #fffdf5;
  border-bottom: 1px solid #fde68a;
  display: grid;
  grid-template-columns: minmax(0, 1fr) auto;
  gap: 16px;
  align-items: center;
}

.remarks-area {
  display: flex;
  flex-direction: column;
  gap: 6px;
}

.tech-spec-chips {
  display: flex;
  align-items: center;
  gap: 6px;
  flex-wrap: wrap;
}

.spec-chip {
  font-size: 12px;
  font-weight: 800;
  padding: 2px 9px;
  border-radius: 5px;
  display: inline-flex;
  align-items: center;
  gap: 4px;
}

.spec-chip.voltage {
  background: #00763f;
  color: #ffffff;
}

.spec-chip.pump-yes {
  background: #b91c1c;
  color: #ffffff;
}

.spec-chip.pump-no {
  background: #e2e8f0;
  color: #475569;
  font-weight: 600;
}

.spec-chip.logistics {
  background: #0f766e;
  color: #ffffff;
}

.diff-alert-btn {
  background: #fff1f2;
  border: 1px solid #f43f5e;
  color: #e11d48;
  font-size: 11.5px;
  font-weight: 700;
  padding: 2px 9px;
  border-radius: 999px;
  cursor: pointer;
}

.diff-alert-btn:hover {
  background: #ffe4e6;
}

.remark-line {
  font-size: 13px;
  color: #1e293b;
  display: flex;
  align-items: baseline;
  gap: 6px;
}

.remark-tag {
  font-size: 11px;
  font-weight: 700;
  padding: 1px 6px;
  border-radius: 4px;
  background: #fef3c7;
  color: #92400e;
  border: 1px solid #fcd34d;
  flex-shrink: 0;
}

.remark-tag.custom-tag {
  background: #ede9fe;
  color: #5b21b6;
  border-color: #c4b5fd;
}

.remark-text-strong {
  font-weight: 700;
  color: #9a3412;
  white-space: pre-wrap;
}

.text-muted {
  color: #94a3b8;
}

/* 内联图纸缩略图 */
.inline-drawings-strip {
  display: flex;
  align-items: center;
  gap: 8px;
  flex-wrap: wrap;
}

.drawing-mini-card {
  width: 116px;
  background: #ffffff;
  border: 1.5px solid #cbd5e1;
  border-radius: 6px;
  padding: 4px;
  cursor: pointer;
  transition: all 0.15s;
  display: flex;
  flex-direction: column;
  gap: 3px;
}

.drawing-mini-card:hover {
  border-color: #008b4b;
  background: #f0fdf4;
  transform: translateY(-1px);
}

.drawing-mini-thumb {
  height: 54px;
  border-radius: 4px;
  background: #0f172a;
  display: flex;
  align-items: center;
  justify-content: center;
  position: relative;
  overflow: hidden;
}

.drawing-mini-thumb img {
  width: 100%;
  height: 100%;
  object-fit: cover;
}

.drawing-file-icon {
  display: flex;
  flex-direction: column;
  align-items: center;
  color: #6ee7b7;
}

.drawing-file-icon i {
  font-size: 20px;
}

.drawing-file-icon small {
  font-size: 10px;
  font-weight: 700;
}

.drawing-scope-tag {
  position: absolute;
  top: 2px;
  left: 2px;
  font-size: 9px;
  font-weight: 700;
  padding: 0 4px;
  border-radius: 3px;
  background: rgba(0, 139, 75, 0.9);
  color: #fff;
  z-index: 1;
}

.drawing-scope-tag.sub {
  background: rgba(217, 119, 6, 0.92);
}

.drawing-mini-name {
  font-size: 11px;
  font-weight: 600;
  color: #1e293b;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

.more-drawings-btn {
  border: 1px dashed #008b4b;
  background: #f0fdf4;
  color: #008b4b;
  padding: 8px 10px;
  border-radius: 6px;
  font-size: 12px;
  font-weight: 700;
  cursor: pointer;
}

.no-drawing-pill {
  font-size: 12px;
  color: #94a3b8;
  background: #f8fafc;
  border: 1px dashed #cbd5e1;
  padding: 8px 12px;
  border-radius: 6px;
}

/* 下挂生产工单树 */
.nested-workorders-section {
  padding: 10px 16px 14px;
  background: #ffffff;
}

.nested-wo-header {
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding-bottom: 6px;
  margin-bottom: 8px;
  border-bottom: 1px dashed #e2e8f0;
  font-size: 12px;
  color: #64748b;
  font-weight: 600;
}

.wo-tree-list {
  display: flex;
  flex-direction: column;
  gap: 8px;
}

.wo-node-card {
  border: 1px solid #e2e8f0;
  border-radius: 8px;
  padding: 9px 12px;
  background: #f8fafc;
  transition: all 0.15s;
  cursor: pointer;
}

.wo-node-card:hover {
  border-color: #008b4b;
  background: #f0fdf4;
}

.wo-node-card.is-child {
  margin-left: 28px;
  position: relative;
  background: #fffbeb;
  border-color: #fde68a;
}

.wo-node-card.is-child:hover {
  border-color: #008b4b;
  background: #f0fdf4;
}

.wo-node-card.is-child::before {
  content: "";
  position: absolute;
  left: -16px;
  top: -10px;
  width: 14px;
  height: 28px;
  border-left: 2px solid #94a3b8;
  border-bottom: 2px solid #94a3b8;
  border-bottom-left-radius: 4px;
}

.wo-node-card.blocked,
.wo-alert.blocked {
  background: #fef2f2;
  border-color: #fecaca;
  color: #b91c1c;
}

.wo-node-card.paused,
.wo-alert.paused {
  background: #fffbeb;
  border-color: #fde68a;
  color: #92400e;
}

.wo-alert {
  box-sizing: border-box;
  min-width: 0;
  padding: 6px 10px;
  border: 1px solid;
  border-radius: 6px;
  overflow-wrap: anywhere;
  white-space: pre-wrap;
  line-height: 1.6;
}

.wo-node-card .wo-alert {
  padding: 0 0 6px;
  border: 0;
}

.wo-top-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 10px;
  flex-wrap: wrap;
  margin-bottom: 7px;
}

.wo-identity,
.wo-status-group {
  display: flex;
  min-width: 0;
  align-items: center;
  gap: 8px;
  flex-wrap: wrap;
}

.wo-role-tag {
  font-size: 11px;
  font-weight: 700;
  padding: 2px 7px;
  border-radius: 4px;
}

.wo-role-tag.main {
  background: #dcfce7;
  color: #15803d;
  border: 1px solid #86efac;
}

.wo-role-tag.sub {
  background: #fef3c7;
  color: #b45309;
  border: 1px solid #fcd34d;
}

.wo-no {
  font-weight: 700;
  color: #334155;
  font-size: 12.5px;
}

.wo-product-name {
  font-size: 14px;
  font-weight: 800;
  color: #0f172a;
}

.wo-qty-badge {
  font-size: 13px;
  font-weight: 800;
  color: #dc2626;
  background: #fef2f2;
  padding: 1px 7px;
  border-radius: 4px;
  border: 1px solid #fecaca;
}

.wo-spec-pill {
  font-size: 11.5px;
  color: #475569;
  background: #e2e8f0;
  padding: 1px 7px;
  border-radius: 4px;
}

.wo-state-badge {
  font-size: 11.5px;
  font-weight: 700;
  padding: 2px 8px;
  border-radius: 4px;
  background: #f1f5f9;
  color: #475569;
  border: 1px solid #cbd5e1;
}

.wo-state-badge.completed {
  background: #ecfdf5;
  color: #047857;
  border-color: #a7f3d0;
}

.wo-state-badge.in_progress {
  background: #f0fdf4;
  color: #008b4b;
  border-color: #bbf7d0;
}

.wo-state-badge.pending {
  background: #fffbeb;
  color: #b45309;
  border-color: #fde68a;
}

.wo-state-badge.rework,
.wo-state-badge.blocked,
.wo-state-badge.paused {
  background: #dc4747;
  color: #fff;
  border-color: transparent;
  border-radius: 12px;
}

.wo-state-badge.paused {
  background: #c36509;
}

.kitting-badge {
  font-size: 11.5px;
  font-weight: 700;
  padding: 2px 8px;
  border-radius: 4px;
}

.kitting-badge.short {
  background: #fef2f2;
  color: #dc2626;
  border: 1px solid #fca5a5;
}

.kitting-badge.ready {
  background: #ecfdf5;
  color: #047857;
  border: 1px solid #a7f3d0;
}

.wo-ops-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 10px;
  flex-wrap: wrap;
}

.stage-groups,
.shipment-stage {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  min-width: 0;
  gap: 6px;
}

.shipment-stage {
  padding: 9px 12px;
  border: 1px solid #e2e8f0;
  border-radius: 8px;
  background: #f8fafc;
}

.stage-name {
  min-width: 0;
  color: #334155;
  font-size: 12px;
}

.modal-ops-section .ops-chain + .ops-chain {
  margin-top: 6px;
}

.ops-chain {
  display: flex;
  min-width: 0;
  align-items: center;
  gap: 6px;
  flex-wrap: wrap;
}

.op-step {
  display: inline-flex;
  flex-wrap: wrap;
  min-width: 0;
  align-items: center;
  gap: 5px;
  padding: 3px 9px;
  border-radius: 6px;
  font-size: 12px;
  border: 1px solid #cbd5e1;
  background: #ffffff;
  color: #475569;
}

.op-step.completed {
  background: #ecfdf5;
  border-color: #6ee7b7;
  color: #065f46;
}

.op-step.rework,
.op-step.blocked {
  background: #fff1f2;
  border-color: #f43f5e;
  color: #be123c;
  font-weight: 700;
}

.op-step.in_progress {
  background: #f0fdf4;
  border-color: #bbf7d0;
  color: #008b4b;
  font-weight: 600;
}

.op-step.paused {
  color: #92400e;
  background: #fffbeb;
  border-color: #fde68a;
}

.wo-meta-right {
  display: flex;
  min-width: 0;
  align-items: center;
  gap: 8px;
  flex-wrap: wrap;
  font-size: 11.5px;
  color: #64748b;
}

.semi-summary-text {
  font-weight: 600;
  color: #334155;
}

.wo-inline-remark {
  max-width: 260px;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
  color: #b45309;
  background: #fef3c7;
  padding: 1px 6px;
  border-radius: 4px;
}

.unit-sn-trigger,
.btn-wo-detail {
  border: 1px solid #cbd5e1;
  background: #fff;
  color: #334155;
  padding: 2px 8px;
  border-radius: 4px;
  font-size: 11px;
  font-weight: 600;
  cursor: pointer;
}

.unit-sn-trigger:hover,
.btn-wo-detail:hover {
  border-color: #008b4b;
  color: #008b4b;
}

.sn-drawer {
  margin-top: 7px;
  padding-top: 7px;
  border-top: 1px dashed #cbd5e1;
  display: flex;
  align-items: center;
  gap: 8px;
  flex-wrap: wrap;
}

.sn-drawer-label {
  font-size: 11px;
  color: #64748b;
  font-weight: 600;
}

.sn-chip {
  font-size: 11.5px;
  padding: 2px 8px;
  border-radius: 4px;
  background: #ffffff;
  border: 1px solid #cbd5e1;
  display: inline-flex;
  align-items: center;
  gap: 5px;
}

.sn-chip .sn-state {
  color: #008b4b;
  font-weight: 600;
}

/* 底部分页 */
.display-pagination {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  align-items: center;
  justify-content: space-between;
  padding: 12px 16px;
  background: #fff;
  border: 1px solid #e2e8f0;
  border-radius: 8px;
  color: #475569;
}

.page-size {
  margin-left: 12px;
  padding: 3px 10px;
  border: 1px solid #cbd5e1;
  border-radius: 4px;
  font-size: 12px;
}

/* 5. 详情与设计图纸居中大弹窗样式 */
.assembly-display ::v-deep .assembly-dialog {
  max-width: calc(100vw - 48px);
}

.modal-wo-switcher {
  display: flex;
  align-items: center;
  gap: 8px;
  flex-wrap: wrap;
  padding: 8px 12px;
  margin-bottom: 12px;
  background: #f8fafc;
  border: 1px solid #e2e8f0;
  border-radius: 8px;
}

.switcher-label {
  font-size: 12px;
  font-weight: 700;
  color: #475569;
}

.wo-switch-pill {
  max-width: 100%;
  flex-wrap: wrap;
  overflow-wrap: anywhere;
  border: 1px solid #cbd5e1;
  background: #fff;
  color: #334155;
  padding: 4px 10px;
  border-radius: 6px;
  font-size: 12px;
  cursor: pointer;
  display: inline-flex;
  align-items: center;
  gap: 5px;
}

.wo-switch-pill.active {
  border-color: #008b4b;
  background: #e8f5e9;
  color: #008b4b;
}

.role-dot {
  font-size: 10px;
  font-weight: 800;
  padding: 1px 4px;
  border-radius: 3px;
}

.role-dot.main {
  background: #dcfce7;
  color: #15803d;
}

.role-dot.sub {
  background: #fef3c7;
  color: #b45309;
}

.modal-grid-2 {
  display: grid;
  grid-template-columns: minmax(0, 1.25fr) minmax(0, 1fr);
  gap: 16px;
  align-items: start;
}

.modal-section-head {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  align-items: center;
  justify-content: space-between;
  margin-bottom: 8px;
}

.modal-section-head h4 {
  margin: 0;
  font-size: 14px;
  font-weight: 700;
  color: #0f172a;
}

.drawing-source-tabs {
  display: flex;
  gap: 6px;
  flex-wrap: wrap;
  margin-bottom: 8px;
}

.ds-tab {
  max-width: 100%;
  overflow-wrap: anywhere;
  border: 1px solid #cbd5e1;
  background: #fff;
  color: #475569;
  padding: 5px 10px;
  border-radius: 5px;
  font-size: 12px;
  font-weight: 600;
  cursor: pointer;
}

.ds-tab.active {
  background: #008b4b;
  color: #fff;
  border-color: #008b4b;
}

.blueprint-stage {
  background: #0b1324;
  height: 390px;
  border-radius: 8px;
  position: relative;
  display: flex;
  align-items: center;
  justify-content: center;
  overflow: auto;
  border: 1px solid #1e293b;
}

.stage-image {
  max-width: 100%;
  max-height: 100%;
  object-fit: contain;
}

.stage-iframe {
  width: 100%;
  height: 100%;
  border: 0;
  background: #fff;
}

.preview-error-box,
.empty-drawing-stage {
  padding: 36px 20px;
  text-align: center;
  color: #94a3b8;
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 8px;
}

.empty-drawing-stage {
  background: #f8fafc;
  border: 1px dashed #cbd5e1;
  border-radius: 8px;
  height: 220px;
  justify-content: center;
}

.empty-drawing-stage i,
.preview-error-box i {
  font-size: 32px;
}

.blueprint-caption {
  color: #475569;
  padding: 5px 10px;
  font-size: 11.5px;
  display: flex;
  flex-wrap: wrap;
  gap: 4px 8px;
  justify-content: space-between;
}

.modal-grid-2 > * {
  min-width: 0;
}

.modal-info-col {
  display: flex;
  flex-direction: column;
  gap: 12px;
}

.info-block {
  border: 1px solid #e2e8f0;
  border-radius: 8px;
  padding: 12px 14px;
  background: #f8fafc;
}

.info-block.highlight-sales {
  background: #fffbeb;
  border-color: #fde68a;
}

.info-block-title {
  flex-wrap: wrap;
  font-size: 13px;
  font-weight: 700;
  color: #0f172a;
  margin-bottom: 8px;
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
}

.title-actions {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 6px;
}

.btn-history-link {
  border: 1px solid #008b4b;
  background: #fff;
  color: #008b4b;
  padding: 2px 8px;
  border-radius: 4px;
  font-size: 11.5px;
  font-weight: 600;
  cursor: pointer;
}

.kv-list {
  display: flex;
  flex-direction: column;
  gap: 6px;
  font-size: 12.5px;
}

.kv-row {
  display: grid;
  grid-template-columns: 88px minmax(0, 1fr);
  gap: 8px;
}

.kv-lbl {
  color: #64748b;
  font-weight: 600;
}

.kv-val {
  color: #0f172a;
  font-weight: 600;
  word-break: break-word;
  white-space: pre-wrap;
}

.text-danger-strong {
  color: #b91c1c;
  font-weight: 800;
}

.remark-highlight {
  color: #9a3412;
  font-weight: 700;
}

.modal-ops-section,
.modal-materials-section {
  margin-top: 10px;
  padding-top: 10px;
  border-top: 1px dashed #cbd5e1;
}

.sub-label {
  font-size: 12px;
  font-weight: 700;
  color: #334155;
  margin-bottom: 6px;
}

.mini-table-scroll {
  max-height: 180px;
  overflow: auto;
}

.mini-mat-table,
.detail-products {
  width: 100%;
  border-collapse: collapse;
  font-size: 12px;
  background: #fff;
}

.mini-mat-table th,
.mini-mat-table td,
.detail-products th,
.detail-products td {
  border: 1px solid #e2e8f0;
  padding: 6px 8px;
  text-align: left;
}

.mini-mat-table th,
.detail-products th {
  background: #f1f5f9;
  font-weight: 700;
}

.mat-short {
  color: #dc2626;
  font-weight: 700;
}

.mat-ok {
  color: #047857;
  font-weight: 600;
}

.version-tabs {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  margin-bottom: 14px;
  border-bottom: 1px solid #e2e8f0;
  padding-bottom: 8px;
}

.version-tabs button {
  border: 1px solid #cbd5e1;
  background: #fff;
  padding: 6px 14px;
  border-radius: 6px;
  cursor: pointer;
  font-weight: 600;
}

.version-tabs button.active {
  background: #008b4b;
  color: #fff;
  border-color: #008b4b;
}

.version-meta {
  display: flex;
  flex-wrap: wrap;
  gap: 16px;
  padding: 10px 14px;
  background: #f8fafc;
  border-radius: 6px;
  margin-bottom: 14px;
}

.change-title {
  display: flex;
  align-items: center;
  gap: 8px;
  font-weight: 700;
}

.change-title i {
  color: #f59e0b;
}

.change-summary {
  display: flex;
  flex-wrap: wrap;
  gap: 10px 20px;
  margin-bottom: 14px;
  padding: 12px 16px;
  border: 1px solid #fde68a;
  border-radius: 6px;
  background: #fffbeb;
}

@media (max-width: 1180px) {
  .topbar-right {
    justify-content: flex-start;
  }

  .stage-tab {
    padding: 5px 8px;
    font-size: 12px;
  }

  .filter-input {
    flex: 1 1 28%;
  }

  .order-brief-banner,
  .modal-grid-2 {
    grid-template-columns: minmax(0, 1fr);
  }
}

@media (max-width: 780px) {
  .kanban-topbar {
    position: static;
  }

  .search-form-row > *,
  .filter-input {
    min-width: 0;
    max-width: 100%;
    flex: 1 1 100%;
  }

  .date-range-box,
  .nested-wo-header {
    flex-wrap: wrap;
  }
}
</style>
