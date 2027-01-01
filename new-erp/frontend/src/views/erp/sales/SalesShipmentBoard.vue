<template>
  <section class="shipment-board">
    <section v-if="stationOpen" class="station-panel" v-loading="stationBusy">
      <header class="shipment-header">
        <h1>发货作业</h1>
        <el-button size="small" icon="el-icon-back" @click="closeStations">{{ executionOnly ? '全部作业' : '返回发货单' }}</el-button>
      </header>
      <div class="station-options">
        <el-button v-for="station in stationOptions" :key="station.key" size="small"
          :type="stationKey === station.key ? 'success' : 'default'" @click="chooseStation(station)">
          {{ [station.stage_name, station.name].filter(Boolean).join(' · ') }}（{{ station.count }}）
        </el-button>
      </div>
      <form class="shipment-filter" @submit.prevent="loadStations(1)">
        <el-select v-if="canFilterStations" v-model="stationStage" size="small" clearable placeholder="按阶段筛选" @change="changeScope">
          <el-option v-for="item in stationStages" :key="item.stage_id" :value="item.stage_id" :label="item.stage_name" />
        </el-select>
        <el-select v-if="canFilterStations" v-model="stationCapability" size="small" clearable placeholder="按能力筛选" @change="changeScope">
          <el-option v-for="item in stationCapabilities" :key="item.key" :value="item.key" :label="item.summary" />
        </el-select>
        <el-input v-model.trim="stationKeyword" clearable size="small" maxlength="100" placeholder="发货单号 / 订单号 / 产品" @clear="loadStations(1)" />
        <el-button type="success" size="small" native-type="submit" icon="el-icon-search">查询</el-button>
        <el-button size="small" icon="el-icon-refresh" @click="openStations">重置</el-button>
      </form>
      <el-alert v-if="stationError" type="error" :title="stationError" :closable="false" />
      <div v-else-if="stationRows.length" class="station-grid">
        <article v-for="task in stationRows" :key="task.key" class="station-task">
          <div class="station-title">
            <strong>{{ task.shipment_no || task.sales_order_no }}</strong>
            <el-button v-if="!executionOnly" type="text" size="small" icon="el-icon-view" @click="openDetail(task.shipment_id)">发货单详情</el-button>
          </div>
          <div>{{ [task.sales_order_no, task.customer_name, task.product_name || task.item_name].filter(Boolean).join(' · ') }}</div>
          <div v-for="(op, index) in task.steps" :key="index" class="station-step">
            <div class="station-title">
              <strong>{{ [op.stage_name, op.operation_name].filter(Boolean).join(' · ') }}</strong>
              <el-button v-if="op.id && canOpenOperation" type="text" size="small" @click="$refs.stationOperation.openOperation(op)">查看作业</el-button>
            </div>
            <div v-if="op.package_no">{{ op.package_no }}</div>
            <div v-for="(content, i) in op.contents" :key="'line-' + i">{{ content.product_name || content.item_name }} × {{ qty(content.base_qty) }}</div>
            <el-tag v-for="label in op.labels" :key="label" type="success" size="mini" effect="plain">{{ label }}</el-tag>
            <div v-if="op.next_step" class="station-next">
              {{ op.next_step.preview ? '后续工序' : '下一步' }} · {{ op.next_step.label || op.next_step.operation_name || op.next_step.button_text }}
            </div>
          </div>
          <div v-if="task.labor_summary && task.labor_summary.text">{{ task.labor_summary.text }}</div>
          <div v-for="(block, idx) in task.route_blockers" :key="'block-' + idx" class="station-block">{{ block.message || block.reason || block.item_name }}</div>
        </article>
      </div>
      <el-empty v-else-if="!stationBusy" description="当前筛选范围暂无待办" :image-size="80" />
      <div class="shipment-pager"><el-pagination background :page-size="10" :current-page="stationPage" :total="stationTotal" layout="total, prev, pager, next" @current-change="loadStations" /></div>
      <shipment-packing-panel v-if="canOpenOperation" ref="stationOperation" operation-only @refresh="refreshStations" />
    </section>
    <el-button v-if="executionOnly && !stationOpen" size="small" type="success" icon="el-icon-s-grid" @click="openStations">按工位查看</el-button>
    <shipment-packing-panel v-if="executionOnly" v-show="!stationOpen" ref="executionPanel" execution-only />
    <template v-else>
    <div v-show="!stationOpen">
    <stocktake-freeze-alert />
    <header class="shipment-header"><h1>{{ currentMenuTitle() || '销售发货单' }}</h1><div class="shipment-actions"><el-button size="small" icon="el-icon-s-grid" @click="openStations">发货作业</el-button><el-button v-if="$can('sales_order.shipment.post')" size="small" icon="el-icon-check" @click="reviewOpen = true">出库申请审核</el-button><el-button v-if="$can('sales_order.shipment.create')" type="success" size="small" icon="el-icon-plus" @click="openCreate()">新建发货单</el-button></div></header>
    <shipment-outbound-review-dialog :visible="isActiveTab && isPageRouteActive && reviewOpen" @update:visible="reviewOpen = $event" @reviewed="reviewedOutbound" />
    <form class="shipment-filter" @submit.prevent="search"><el-input v-model.trim="query.keyword" size="small" clearable placeholder="发货单号 / 运单号" /><el-select v-model="query.shipment_status" size="small" clearable placeholder="发货状态"><el-option v-for="state in states" :key="state.value" :value="state.value" :label="state.label" /></el-select><el-button type="success" size="small" native-type="submit" icon="el-icon-search">查询</el-button><el-button size="small" icon="el-icon-refresh" @click="reset">重置</el-button></form>
    <div class="shipment-card">
      <el-alert v-if="error" type="error" :title="error" :closable="false" />
      <el-table v-loading="loading" :data="rows" border size="small">
        <el-table-column label="发货单号 / 销售订单" min-width="145">
          <template slot-scope="{ row }">
            <strong>{{ row.shipment_no }}</strong>
            <small class="shipment-order">{{ row.order && row.order.sales_order_no || '—' }}</small>
          </template>
        </el-table-column>
        <el-table-column label="客户" min-width="90"><template slot-scope="{ row }">{{ row.order && row.order.customer_name }}</template></el-table-column>
        <el-table-column label="发货明细" min-width="134"><template slot-scope="{ row }"><span v-if="isAwaitingGoods(row)">待备实物</span><div v-for="line in currentShipmentLines(row.lines)" :key="line.id">{{ line.order_line && (line.order_line.item_name || line.order_line.product_name) }} · {{ qty(line.base_qty) }}</div></template></el-table-column>
        <el-table-column label="状态" width="100"><template slot-scope="{ row }"><el-tag size="mini" :type="(row.shipment_progress_status || row.shipment_status) === 'shipped' ? 'success' : 'warning'">{{ isAwaitingGoods(row) ? '待备货' : statusText(row.shipment_progress_status || row.shipment_status) }}</el-tag></template></el-table-column>
        <el-table-column label="运单号" min-width="90"><template slot-scope="{ row }">{{ trackingText(row) }}</template></el-table-column>
        <el-table-column label="操作" width="86" fixed="right" align="center">
          <template slot-scope="{ row }">
            <el-button type="text" size="mini" icon="el-icon-view" @click="openDetail(row.id)">详情</el-button>
          </template>
        </el-table-column>
      </el-table>
      <div class="shipment-pager"><el-pagination background :current-page="query.page" :page-size="query.per_page" :total="total" layout="total, sizes, prev, pager, next, jumper" @current-change="changePage" @size-change="changeSize" /></div>
    </div>

    </div>
    <el-dialog title="发货单详情" :visible="isActiveTab && isPageRouteActive && detailOpen" @update:visible="detailOpen = $event" append-to-body width="min(1180px, calc(100vw - 32px))" top="5vh" custom-class="sales-shipment-dialog" :close-on-click-modal="false">
      <el-alert v-if="detailError" :title="detailError" type="error" :closable="false" show-icon>
        <el-button v-if="!detailReady" type="text" size="small" @click="openDetail(detailId)">重新加载</el-button>
      </el-alert>
      <div v-loading="detailLoading" :class="{ 'shipment-detail-loading': detailLoading }">
        <template v-if="detail.shipment_no">
        <div class="shipment-detail-head"><div><h2>{{ detail.shipment_no }}</h2><div>{{ detail.order && detail.order.sales_order_no }} / {{ detail.order && detail.order.customer_name }}</div></div><el-tag>{{ isAwaitingGoods(detail) ? '待备货' : statusText(detail.shipment_progress_status || detail.shipment_status) }}</el-tag></div>
        <div class="shipment-kv"><div>承运商：{{ carrierText(detail) }}</div><div>运单号：{{ trackingText(detail) }}</div><div>确认时间：{{ time(detail.confirmed_at) }}</div><div>移入待发：{{ time(detail.staged_at) }}</div><div>正式出库：{{ time(detail.outbound_posted_at) }}</div><div>发货时间：{{ time(detail.shipped_at) }}</div></div>
        </template>
        <template v-if="detailReady">
        <template v-if="(detail.pending_lines || []).length">
          <h4>订单待发产品</h4>
          <el-table :data="detail.pending_lines" border size="small">
            <el-table-column label="产品 / 物料" min-width="160"><template slot-scope="{ row }">{{ row.item_name || row.product_name }}<small v-if="row.sku_name && row.sku_name !== (row.item_name || row.product_name)"> · {{ row.sku_name }}</small></template></el-table-column>
            <el-table-column prop="unit_name" label="销售单位" width="85" />
            <el-table-column label="待发总数" min-width="90"><template slot-scope="{ row }">{{ qty(row.remaining_qty) }}</template></el-table-column>
            <el-table-column label="已加入发货单" min-width="110"><template slot-scope="{ row }">{{ qty(row.in_progress_qty) }}</template></el-table-column>
            <el-table-column label="可加入库存" min-width="100"><template slot-scope="{ row }">{{ qty(row.available_qty) }}</template></el-table-column>
            <el-table-column label="待备实物" min-width="90"><template slot-scope="{ row }">{{ qty(row.waiting_qty) }}</template></el-table-column>
          </el-table>
          <div v-if="detail.can_append && (detail.pending_lines || []).some(row => Number(row.available_qty) > 0)" class="shipment-remedy">
            <el-button type="text" :disabled="busy || !!pendingAction" @click="openCreate(detail.order)">选择已备库存加入本单</el-button>
            <small>正常由系统自动带入，仅补救使用</small>
          </div>
        </template>
        <h4 v-if="detail.pending_lines && currentShipmentLines(detail.lines).length">已加入的发货明细</h4>
        <el-table v-if="currentShipmentLines(detail.lines).length" :data="currentShipmentLines(detail.lines)" border size="small"><el-table-column label="产品" min-width="160"><template slot-scope="{ row }">{{ row.order_line && (row.order_line.item_name || row.order_line.product_name) }}</template></el-table-column><el-table-column prop="batch_no" label="来源批次" min-width="160" /><el-table-column prop="base_qty" label="本次发货基础数量" min-width="135" /><el-table-column prop="sales_qty" label="销售数量" min-width="100" /><el-table-column label="状态" min-width="100"><template slot-scope="{ row }">{{ lineStatusText(row.line_status) }}</template></el-table-column></el-table>
        <h4 v-if="(detail.dispatches || []).length">发货记录</h4>
        <el-table v-if="(detail.dispatches || []).length" :data="detail.dispatches" border size="small">
          <el-table-column prop="dispatch_no" label="发货批次号" min-width="160" />
          <el-table-column label="次序" width="70"><template slot-scope="{ $index }">第 {{ $index + 1 }} 次</template></el-table-column>
          <el-table-column label="方式" width="95"><template slot-scope="{ row }">{{ row.delivery_mode === 'pickup' ? '客户提货' : '公司发货' }}</template></el-table-column>
          <el-table-column label="快递公司" min-width="120"><template slot-scope="{ row }">{{ row.carrier_name || '—' }}</template></el-table-column>
          <el-table-column label="运单号" min-width="150"><template slot-scope="{ row }">
            <el-button v-if="!row.tracking_no && row.delivery_mode === 'dispatch' && detail.can_add_tracking" type="text" :disabled="busy || !!pendingAction" @click="addTracking(row)">补录运单号</el-button>
            <span v-else>{{ row.tracking_no || (row.delivery_mode === 'dispatch' ? '待补录' : '—') }}</span>
          </template></el-table-column>
          <el-table-column label="包裹" min-width="160"><template slot-scope="{ row }">{{ packageNos(row.package_ids) }}</template></el-table-column>
          <el-table-column label="发出时间" min-width="150"><template slot-scope="{ row }">{{ time(row.dispatched_at) }} {{ row.operator_name || '' }}</template></el-table-column>
        </el-table>
        <h4 v-if="(detail.serial_results || []).length">设备去向与作业结果</h4>
        <el-table v-if="(detail.serial_results || []).length" :data="detail.serial_results" border size="small">
          <el-table-column prop="serial_no" label="设备序列号" min-width="165" />
          <el-table-column label="状态" min-width="110"><template slot-scope="{ row }">{{ serialStatus(row.status) }}</template></el-table-column>
          <el-table-column label="检验结果" min-width="100"><template slot-scope="{ row }">{{ qualityText(row.quality_result) }}</template></el-table-column>
          <el-table-column prop="location_name" label="当前位置" min-width="130" />
          <el-table-column label="更换设备" min-width="165"><template slot-scope="{ row }">{{ replacementSerialNo(row) }}</template></el-table-column>
          <el-table-column v-if="detail.can_post" label="操作" min-width="150"><template slot-scope="{ row }"><el-button v-if="row.allowed_actions && row.allowed_actions.repair_return" type="text" :disabled="busy || !!pendingAction" @click="openSerialAction(row, 'repair-return')">返修合格返回</el-button><el-button v-if="row.allowed_actions && row.allowed_actions.replace" type="text" :disabled="busy || !!pendingAction" @click="openSerialAction(row, 'replace')">换机</el-button></template></el-table-column>
        </el-table>
        <shipment-packing-panel v-if="detail.id && $can('sales_order.shipment.packing.view')" :key="detail.id + ':' + packingRefresh" class="shipment-packing-section" :shipment-id="Number(detail.id)" :shipment-status="detail.shipment_status" @refresh="refreshDetail" />
        </template>
      </div>
      <div slot="footer" class="shipment-actions">
        <el-button size="small" :disabled="busy" @click="detailOpen = false">关闭</el-button>
        <el-button v-if="pendingAction" type="success" size="small" :loading="busy" @click="shipmentAction(pendingAction, {}, true)">重试原发货操作</el-button>
        <template v-else-if="detailReady">
          <el-button v-if="canPrepare && detail.can_post" size="small" type="success" :loading="busy" @click="openPrepare">移至待发区</el-button>
          <el-button v-if="detail.can_dispatch" size="small" type="success" :loading="busy" @click="openDispatch">确认发货 / 提货</el-button>
          <el-button v-if="detail.can_cancel" size="small" :loading="busy" @click="cancelShipment">取消发货单</el-button>
          <el-button v-if="detail.can_cancel_remaining" size="small" :loading="busy" @click="cancelRemaining">取消剩余未发</el-button>
        </template>
      </div>
    </el-dialog>

    <el-dialog title="移至待发区" :visible="isActiveTab && isPageRouteActive && prepare.visible" @update:visible="prepare.visible = $event" append-to-body top="8vh" width="min(900px, calc(100vw - 32px))" custom-class="sales-shipment-dialog" :close-on-click-modal="false" :close-on-press-escape="!busy" :show-close="!busy">
      <template v-if="prepareGroups.length > 1">
        <el-alert title="该发货单涉及多个来源仓，请按仓分批移至待发区" type="warning" :closable="false" show-icon />
        <div class="shipment-sources" role="group" aria-label="选择来源仓">
          <button v-for="group in prepareGroups" :key="group.id" type="button"
            :aria-pressed="group.id === prepare.sourceId" :disabled="busy || !!pendingAction"
            @click="prepare.sourceId = group.id; detailError = ''">
            {{ group.label }} · 待移位 {{ group.lines.length }} 行
          </button>
        </div>
      </template>
      <strong v-else-if="prepareGroup">来源仓 {{ prepareGroup.label }} · 待移位 {{ prepareGroup.lines.length }} 行</strong>
      <el-alert v-if="prepareGroup && prepareGroup.lines.length > prepareLines.length" :title="'本次移位前 ' + prepareLines.length + ' 行，其余明细请在本批完成后继续移位。'" type="warning" :closable="false" />
      <el-table :data="prepareLines" size="small" border row-key="id" class="shipment-prepare-lines">
        <el-table-column label="产品 / 物料" min-width="160"><template slot-scope="{ row }">{{ row.order_line && (row.order_line.item_name || row.order_line.product_name) }}</template></el-table-column>
        <el-table-column prop="batch_no" label="来源批次" min-width="140" />
        <el-table-column label="本次数量" min-width="100"><template slot-scope="{ row }">{{ qty(row.base_qty) }}</template></el-table-column>
        <el-table-column label="序列号" min-width="220">
          <template slot-scope="{ row }">
            <template v-if="needsSerialSelection(row)">
              <el-button type="text" :disabled="busy || !!pendingAction" @click="openPrepareSerialPicker(row)">
                选择序列号（{{ (prepare.serials[row.id] || []).length }} / {{ qty(row.base_qty) }}{{ row.serial_tracking_mode === 'optional' ? '，可选' : '' }}）
              </el-button>
              <div>{{ (prepare.serials[row.id] || []).map(serial => serial.serial_no).join('、') }}</div>
            </template>
            <span v-else>{{ row.serial_tracking_mode === 'none' ? '无需序列号' : '已绑定' }}</span>
          </template>
        </el-table-column>
      </el-table>
      <el-form label-position="top" size="small" class="shipment-staging-target">
        <el-form-item label="待发仓库"><el-button class="shipment-locator" :disabled="busy" @click="openLocator(prepare, 'warehouses', 'shipping_staging')">{{ prepare.warehouse_name || '选择仓库' }}<i class="el-icon-search" /></el-button></el-form-item>
        <el-form-item label="待发库位"><el-button class="shipment-locator" :disabled="busy || !prepare.warehouse_id" @click="openLocator(prepare, 'locations', 'shipping_staging')">{{ prepare.location_name || '选择待发库位' }}<i class="el-icon-search" /></el-button></el-form-item>
      </el-form>
      <el-alert v-if="detailError" :title="detailError" type="error" :closable="false" />
      <span slot="footer"><el-button size="small" :disabled="busy" @click="prepare.visible = false">取消</el-button><el-button v-if="pendingAction" type="success" size="small" :loading="busy" @click="shipmentAction(pendingAction, {}, true)">重试原移库操作</el-button><el-button v-else type="success" size="small" :loading="busy" :disabled="!prepare.location_id || !prepareSerialsReady" @click="stageShipment">确认移至待发区</el-button></span>
    </el-dialog>

    <el-dialog title="确认发货 / 提货" :visible="isActiveTab && isPageRouteActive && dispatchForm.visible" @update:visible="dispatchForm.visible = $event" append-to-body top="8vh" width="min(780px, calc(100vw - 32px))" custom-class="sales-shipment-dialog" :close-on-click-modal="false">
      <el-alert v-if="fundingBlocked" :title="'订单资金尚未放行：' + (detail.funding_gate.message || '请先核对收款及放行状态。')" type="warning" :closable="false" show-icon />
      <el-button size="small" type="text" :loading="detailLoading" :disabled="busy" @click="refreshFunding">刷新资金状态</el-button>
      <el-radio-group v-model="dispatchForm.delivery_mode" size="small" :disabled="busy"><el-radio label="dispatch">公司发货</el-radio><el-radio label="pickup">客户提货</el-radio></el-radio-group>
      <div v-if="dispatchForm.delivery_mode === 'dispatch'" class="shipment-form-grid">
        <label>快递公司<el-input v-model.trim="dispatchForm.carrier_name" size="small" maxlength="120" placeholder="如：顺丰速运" :disabled="busy" /></label>
        <label>运单号<el-input v-model.trim="dispatchForm.tracking_no" size="small" maxlength="120" placeholder="选中的包裹共用这个单号" :disabled="busy" @input="dispatchForm.trackingEdited = true" /></label>
      </div>
      <el-alert v-if="dispatchForm.delivery_mode === 'dispatch' && selectedTrackingNos.length > 1" title="所选包裹的运单号不同，请分批发货或填写本批共用的运单号。" type="warning" :closable="false" show-icon />
      <h4>本次发出的包裹（已选 {{ dispatchForm.package_ids.length }} 件）<el-button type="text" :disabled="busy" @click="selectAllReady">全选就绪</el-button></h4>
      <el-table :data="openPackages" border size="small">
        <el-table-column width="55"><template slot-scope="{ row }"><el-checkbox :value="dispatchForm.package_ids.includes(row.id)" :disabled="busy || !row.ready" @change="togglePackage(row, $event)" /></template></el-table-column>
        <el-table-column prop="package_no" label="包裹编号" min-width="120" />
        <el-table-column label="包裹内容" min-width="220"><template slot-scope="{ row }">{{ row.contents_text || '—' }}</template></el-table-column>
        <el-table-column label="发货条件" min-width="200"><template slot-scope="{ row }">{{ row.ready ? '已就绪' : (row.blockers || []).join('；') }}</template></el-table-column>
      </el-table>
      <el-alert v-if="detailError" :title="detailError" type="error" :closable="false" />
      <span slot="footer"><el-button size="small" :disabled="busy" @click="dispatchForm.visible = false">取消</el-button><el-button v-if="detail.can_dispatch" type="success" size="small" :loading="busy" :disabled="!dispatchForm.package_ids.length || fundingBlocked || fundingLoadFailed || detailLoading" @click="shipmentAction('dispatch', dispatchPayload())">{{ dispatchForm.delivery_mode === 'pickup' ? '确认提货并出库' : '确认发货并出库' }}</el-button></span>
    </el-dialog>

    <el-dialog :title="serialAction.type === 'replace' ? '更换发货设备' : '返修合格返回'" :visible="isActiveTab && isPageRouteActive && serialAction.visible" @update:visible="serialAction.visible = $event" append-to-body top="8vh" width="min(850px, calc(100vw - 32px))" custom-class="sales-shipment-dialog" :close-on-click-modal="false">
      <p>原设备：{{ serialAction.row.serial_no }}</p>
      <template v-if="serialAction.type === 'replace'">
        <div class="shipment-filter"><el-input v-model.trim="replacementQuery.keyword" size="small" clearable placeholder="设备序列号" @keyup.enter.native="searchReplacements" /><el-button size="small" type="success" @click="searchReplacements">查询</el-button></div>
        <el-table v-loading="replacementLoading" :data="replacementRows" border size="small" @row-click="serialAction.replacement = $event">
          <el-table-column width="55"><template slot-scope="{ row }"><el-radio :value="serialAction.replacement && serialAction.replacement.id" :label="row.id" @change="serialAction.replacement = row">&nbsp;</el-radio></template></el-table-column>
          <el-table-column prop="serial_no" label="新设备序列号" min-width="170" />
          <el-table-column prop="batch_no" label="批次" min-width="160" />
          <el-table-column prop="location_name" label="库位" min-width="130" />
        </el-table>
        <el-pagination background :current-page="replacementQuery.page" :page-size="10" :total="replacementTotal" layout="total, prev, pager, next" @current-change="replacementPage" />
      </template>
      <el-form v-else label-position="top" size="small">
        <el-form-item label="返回成品仓库"><el-button class="shipment-locator" :disabled="busy" @click="openLocator(serialAction, 'warehouses', 'finished')">{{ serialAction.warehouse_name || '选择仓库' }}<i class="el-icon-search" /></el-button></el-form-item>
        <el-form-item label="返回成品库位"><el-button class="shipment-locator" :disabled="busy || !serialAction.warehouse_id" @click="openLocator(serialAction, 'locations', 'finished')">{{ serialAction.location_name || '选择成品库位' }}<i class="el-icon-search" /></el-button></el-form-item>
      </el-form>
      <el-input v-model.trim="serialAction.reason" type="textarea" :rows="2" maxlength="500" placeholder="操作原因" :disabled="busy" />
      <el-alert v-if="detailError" :title="detailError" type="error" :closable="false" />
      <span slot="footer"><el-button size="small" :disabled="busy" @click="serialAction.visible = false">取消</el-button><el-button size="small" type="success" :loading="busy" :disabled="!serialAction.reason || (serialAction.type === 'replace' ? !serialAction.replacement : !serialAction.location_id)" @click="saveSerialAction">确认</el-button></span>
    </el-dialog>
    <system-record-picker :visible="isActiveTab && isPageRouteActive && locator.visible" @update:visible="locator.visible = $event" :type="locator.type" :multiple="false" :value="locatorValue" :warehouse-id="locator.row ? Number(locator.row.warehouse_id || 0) : 0" :location-purpose="locator.purpose" :management-scope="detail.management_scope || ''" @confirm="selectLocator" />

    <el-dialog :title="addingStock ? '选择已备库存加入本单' : '新建发货单'" :visible="isActiveTab && isPageRouteActive && createOpen" @update:visible="createOpen = $event" append-to-body width="min(1050px, calc(100vw - 32px))" top="5vh" custom-class="sales-shipment-dialog" :close-on-click-modal="false">
      <el-alert v-if="pendingCreate" title="上次保存的结果待确认，请重试原操作。" type="warning" :closable="false" />
      <fieldset :disabled="busy || pendingCreate" class="shipment-create-fields">
      <div class="shipment-form-grid"><label>销售订单<el-input :value="selectedOrder.sales_order_no" readonly size="small"><el-button v-if="!addingStock" slot="append" icon="el-icon-search" @click="openOrderPicker">选择订单</el-button></el-input></label><label v-if="!addingStock">承运商<el-input v-model.trim="createForm.carrier_name" size="small" maxlength="120" /></label><label v-if="!addingStock">运单号<el-input v-model.trim="createForm.tracking_no" size="small" maxlength="120" /></label></div>
      <el-table v-loading="sourceLoading" :data="sourceRows" border size="small"><el-table-column label="选择" width="55"><template slot-scope="{ row }"><el-checkbox :value="Boolean(sourceSelected[row.id])" @change="toggleSource(row, $event)" /></template></el-table-column><el-table-column label="产品 / 物料" min-width="190"><template slot-scope="{ row }">{{ row.item_name || row.product_name }}</template></el-table-column><el-table-column label="预留批次" min-width="170"><template slot-scope="{ row }">{{ row.batch_nos.join('、') }}</template></el-table-column><el-table-column prop="available_base_qty" label="可发基础数量" width="120" /><el-table-column label="本次发货基础数量" width="165"><template slot-scope="{ row }"><el-input-number v-if="sourceSelected[row.id]" v-model="sourceSelected[row.id].base_qty" size="mini" :controls="false" :min="0" :max="Number(row.available_base_qty)" :precision="8" :disabled="row.serial_tracking_mode === 'required'" /></template></el-table-column><el-table-column label="设备编号 / 序列号" min-width="175"><template slot-scope="{ row }"><el-button v-if="sourceSelected[row.id] && row.serial_tracking_mode !== 'none'" type="text" @click="openSerialPicker(row)">选择序列号（{{ sourceSelected[row.id].serials.length }}）</el-button></template></el-table-column></el-table>
      <el-pagination background :current-page="sourcePage" :page-size="10" :total="sourceTotal" layout="total, prev, pager, next" @current-change="changeSourcePage" />
      <div class="shipment-selected"><el-tag v-for="row in Object.values(sourceSelected)" :key="row.id" closable @close="$delete(sourceSelected, row.id)">{{ row.item_name || row.product_name }} · {{ qty(row.base_qty) }}</el-tag></div>
      <label v-if="!addingStock" class="shipment-remark">备注<el-input v-model.trim="createForm.remark" type="textarea" :rows="2" maxlength="2000" /></label>
      <el-alert v-if="createError" :title="createError" type="error" :closable="false" />
      </fieldset>
      <span slot="footer"><el-button size="small" :disabled="busy" @click="createOpen = false">取消</el-button><el-button size="small" type="success" :loading="busy" @click="saveCreate">{{ pendingCreate ? '重试原操作' : addingStock ? '加入本单' : '保存发货单' }}</el-button></span>
    </el-dialog>

    <el-dialog title="选择销售订单" :visible="isActiveTab && isPageRouteActive && orderPickerOpen" @update:visible="orderPickerOpen = $event" append-to-body width="min(900px, calc(100vw - 32px))" top="8vh" custom-class="sales-shipment-dialog" :close-on-click-modal="false">
      <form class="shipment-filter" @submit.prevent="searchOrders"><el-input v-model.trim="orderQuery.keyword" size="small" placeholder="订单号 / 客户名称" /><el-button size="small" type="success" native-type="submit">查询</el-button></form>
      <el-table v-loading="orderLoading" :data="orderRows" border size="small"><el-table-column prop="sales_order_no" label="订单号" min-width="190" /><el-table-column prop="customer_name" label="客户名称" min-width="170" /><el-table-column prop="order_date" label="订单日期" min-width="110" /><el-table-column label="选择" width="95"><template slot-scope="{ row }"><el-button type="text" @click="chooseOrder(row)">选择</el-button></template></el-table-column></el-table>
      <el-pagination background :current-page="orderQuery.page" :page-size="10" :total="orderTotal" layout="total, prev, pager, next" @current-change="changeOrderPage" />
      <span slot="footer"><el-button size="small" @click="orderPickerOpen = false">取消</el-button></span>
    </el-dialog>

    <el-dialog title="选择发货序列号" :visible="isActiveTab && isPageRouteActive && serialOpen" @update:visible="serialOpen = $event" append-to-body width="min(850px, calc(100vw - 32px))" top="8vh" custom-class="sales-shipment-dialog" :close-on-click-modal="false">
      <form class="shipment-filter" @submit.prevent="searchSerials"><el-input v-model.trim="serialKeyword" size="small" placeholder="设备编号 / 序列号" /><el-button size="small" type="success" native-type="submit">查询</el-button></form>
      <el-alert v-if="serialError" :title="serialError" type="error" :closable="false" />
      <el-table v-loading="serialLoading" :data="serialRows" border size="small"><el-table-column label="选择" width="55"><template slot-scope="{ row }"><el-checkbox :value="Boolean(serialSelected[row.id])" :disabled="serialUnavailable(row)" @change="toggleSerial(row, $event)" /></template></el-table-column><el-table-column prop="serial_no" label="设备编号 / 序列号" min-width="180" /><el-table-column prop="batch_no" label="来源批次" min-width="180" /></el-table>
      <el-pagination background :current-page="serialPage" :page-size="10" :total="serialTotal" layout="total, prev, pager, next" @current-change="changeSerialPage" />
      <div class="shipment-selected"><el-tag v-for="serial in Object.values(serialSelected)" :key="serial.id" closable @close="$delete(serialSelected, serial.id)">{{ serial.serial_no }}</el-tag></div>
      <span slot="footer"><el-button size="small" @click="serialOpen = false">取消</el-button><el-button size="small" type="success" :disabled="serialLoading || !!serialError" @click="confirmSerials">确认选择</el-button></span>
    </el-dialog>
    </template>
  </section>
</template>

<script>
import { createTabRefreshMixin } from '@/mixins/tabRefresh'
import cachedPageRoute from '@/utils/cachedPageRoute'
import { erpDateTime } from '../../../utils/dateTime'
import ShipmentPackingPanel from './ShipmentPackingPanel.vue'
import ShipmentOutboundReviewDialog from './ShipmentOutboundReviewDialog.vue'
import SystemRecordPicker from '@/components/system/SystemRecordPicker.vue'
import StocktakeFreezeAlert from '@/components/common/StocktakeFreezeAlert.vue'
import { capabilityLabels, capabilityOptions } from '@/utils/shipmentCapabilities'
import { listShipmentWorkstations, listShipments, getShipment, createShipment, actShipment, listShipmentOrderSources, listShipmentSources, listShipmentSourceSerials, listShipmentReplacementSerials, listShipmentPickSerials, pickAndStageShipment, pendingPackingCommand } from '@/api/erp/shipment-packing'
import { pendingProductionDecision } from '@/api/erp/production-decisions'

export default {
  inject: ['currentMenuTitle'],
  name: 'SalesShipmentBoard',
  mixins: [
    cachedPageRoute,
    createTabRefreshMixin(function () {
      if (this.stationOpen) return this.refreshStations()
      if (this.executionOnly) {
        const panel = this.$refs.executionPanel
        if (panel && !panel.loading && !panel.busy) panel.load()
      } else if (!this.loading && !this.busy) this.load()
    })
  ],
  components: { ShipmentPackingPanel, ShipmentOutboundReviewDialog, SystemRecordPicker, StocktakeFreezeAlert },
  data: () => ({ loading: false, busy: false, error: '', rows: [], total: 0, query: { keyword: '', shipment_status: '', sales_order_id: '', page: 1, per_page: 10 },
    states: [{ value: 'draft', label: '草稿' }, { value: 'pending_outbound', label: '待移待发区' }, { value: 'prepared', label: '待发作业' }, { value: 'partially_shipped', label: '部分发货' }, { value: 'outbound_posted', label: '已出库待发货' }, { value: 'shipped', label: '已发货' }, { value: 'cancelled', label: '已取消' }],
    isActiveTab: true, detailId: null, detailReady: false,
    detailOpen: false, detailLoading: false, detailSequence: 0, detail: {}, detailError: '', createOpen: false, createError: '', pendingCreate: false, selectedOrder: {}, addingStock: false, createForm: { carrier_name: '', tracking_no: '', remark: '' },
    orderPickerOpen: false, orderLoading: false, orderSequence: 0, sourceSequence: 0, orderRows: [], orderTotal: 0, orderQuery: { keyword: '', page: 1, per_page: 10 },
    sourceLoading: false, sourceRows: [], sourceSelected: {}, sourcePage: 1, sourceTotal: 0,
    serialOpen: false, serialRows: [], serialSelected: {}, serialSource: {}, serialPage: 1, serialTotal: 0, serialKeyword: '', serialMode: 'create', serialLoading: false, serialError: '', serialSequence: 0, loadSequence: 0,
    stationOpen: false, stationBusy: false, stationError: '', stationSequence: 0, stations: [], stationKey: '',
    stationStage: '', stationCapability: '', stationKeyword: '', stationPage: 1, stationTotal: 0, stationRows: [],
    stationCapabilities: [...capabilityOptions, { key: 'custom', summary: '自定义发货作业' }],
    reviewOpen: false, packingRefresh: 0, fundingLoadFailed: false,
    pendingAction: '', prepare: { visible: false, sourceId: null, warehouse_id: null, warehouse_name: '', location_id: null, location_name: '', serials: {} },
    dispatchForm: { visible: false, package_ids: [], delivery_mode: 'dispatch', carrier_name: '', tracking_no: '', trackingEdited: false },
    serialAction: { visible: false, type: '', row: {}, replacement: null, reason: '', warehouse_id: null, warehouse_name: '', location_id: null, location_name: '' },
    locator: { visible: false, type: 'warehouses', purpose: '', row: null },
    replacementRows: [], replacementTotal: 0, replacementLoading: false, replacementSequence: 0, replacementQuery: { keyword: '', page: 1 } }),
  computed: {
    canOpenOperation () {
      return this.$can(['sales_order.shipment.packing.view', 'sales_order.shipment.packing.execute', 'sales_order.shipment.packing.quality', 'sales_order.shipment.post'])
    },
    canFilterStations () {
      return this.canOpenOperation || this.$can('sales_order.shipment.dispatch')
    },
    stationOptions () {
      const rows = this.stations.slice()
      if (this.$can(['sales_order.shipment.dispatch', 'sales_order.shipment.packing.execute', 'sales_order.shipment.packing.view'])
        && !rows.some(row => row.station === 'dispatch')) {
        rows.push({ key: 'dispatch', station: 'dispatch', name: '待发运', count: 0 })
      }
      return rows
    },
    stationStages () {
      return Array.from(new Map(this.stations.filter(s => s.stage_id).map(s => [s.stage_id, s])).values())
    },
    // 一个订单一张发货单：后来追加的明细是“待移待发区”，先移位再发
    canPrepare () { return ['pending_outbound', 'prepared', 'partially_shipped'].includes(this.detail.shipment_status) && this.prepareGroups.length > 0 },
    openPackages () { return (this.detail.dispatchable_packages || []).filter(row => row.package_status !== 'shipped') },
    shipmentTracking () {
      const tracking = this.detail.tracking_no || ''
      return (this.detail.dispatches || []).some(batch => batch.tracking_no === tracking) ? '' : tracking
    },
    selectedTrackingNos () {
      const selected = this.openPackages.filter(row => this.dispatchForm.package_ids.includes(row.id))
      return [...new Set(selected.map(row => (row.tracking_no || '').trim()).filter(Boolean))]
    },
    fundingBlocked () { return this.detail.funding_gate && this.detail.funding_gate.can_ship === false },
    prepareGroups () {
      const groups = new Map()
      for (const line of this.detail.lines || []) {
        if (line.line_status !== 'pending_outbound') continue
        const id = Number(line.warehouse_id)
        if (!groups.has(id)) {
          const label = [line.warehouse_name, line.warehouse_code].filter(Boolean).join(' · ') || ('仓库 #' + id)
          groups.set(id, { id, label, lines: [] })
        }
        groups.get(id).lines.push(line)
      }
      return Array.from(groups.values())
    },
    prepareGroup () { return this.prepareGroups.find(group => group.id === this.prepare.sourceId) },
    // 每次拣配接口最多接收 200 行，界面、选码校验和提交必须用同一批明细。
    prepareLines () { return this.prepareGroup ? this.prepareGroup.lines.slice(0, 200) : [] },
    unboundSerialLines () { return this.prepareLines.filter(this.needsSerialSelection) },
    prepareSerialsReady () { return this.prepareLines.length > 0 && this.unboundSerialLines.every(line => line.serial_tracking_mode !== 'required' || (this.prepare.serials[line.id] || []).length === Number(line.base_qty)) },
    executionOnly () { return !this.$can('sales_order.shipment.view') && this.$can(['sales_order.shipment.packing.execute', 'sales_order.shipment.packing.quality']) },
    locatorValue () {
      const row = this.locator.row
      if (!row) return []
      return this.locator.type === 'warehouses'
        ? (row.warehouse_id ? [{ id: row.warehouse_id, warehouse_name: row.warehouse_name }] : [])
        : (row.location_id ? [{ id: row.location_id, location_name: row.location_name }] : [])
    }
  },
  created () {
    // 发货单和订单参数均参与实例键，已关闭的详情在标签回切时不应再次弹出。
    const { sales_order_id, shipment_id } = this.pageRoute.query
    this.query.sales_order_id = sales_order_id || ''
    const id = Number(shipment_id)
    if (Number.isSafeInteger(id) && id > 0 && this.$can('sales_order.shipment.view')) this.openDetail(id)
    this.load()
  },
  // 同一路径的不同订单会分别缓存，挂在 body 的弹窗必须跟随实例停用。
  activated () { this.isActiveTab = true },
  deactivated () { this.isActiveTab = false },
  beforeDestroy () { this.stationSequence++; this.loadSequence++; this.serialSequence++; this.detailSequence++ },
  methods: {
    openStations () {
      this.stationOpen = true
      this.stationKeyword = this.stationKey = this.stationStage = this.stationCapability = ''
      this.loadStations(1, true)
    },
    closeStations () {
      this.stationSequence++
      this.stationOpen = false
      this.stationBusy = false
      if (this.executionOnly) this.$refs.executionPanel.load()
      else this.load()
    },
    refreshStations () {
      if (this.stationOpen) this.loadStations(this.stationPage, !this.stationKey && !this.stationStage && !this.stationCapability)
    },
    chooseStation (station) {
      this.stationKey = station.key
      this.stationStage = this.stationCapability = ''
      this.loadStations(1)
    },
    changeScope () {
      this.stationKey = ''
      this.loadStations(1, !this.stationStage && !this.stationCapability)
    },
    stationTask (row) {
      // 每张单可能有多件包裹。未建包时只展示各候选方案的首道工序，不拿主档 ID 打开实际作业。
      const delivery = row.dispatch_operations ?? row.loading_labor?.operations ?? []
      const steps = row.operation_name || (row.id && row.stage_name) ? [row] : [...(row.active_packing_operations || []), ...delivery]
      for (const line of row.ready_lines || []) {
        for (const scheme of line.schemes || []) {
          const first = scheme.operations?.[0]
          if (first) steps.push({ ...first, id: null, package_no: [line.item_name, scheme.name].filter(Boolean).join(' · '), next_step: scheme.next_step })
        }
      }
      if (!steps.length) steps.push({ operation_name: this.stationOptions.find(item => item.station === row.station && !item.operation_id)?.name
        || (row.station === 'dispatch' ? '待发运' : '发货作业'), next_step: row.next_step })
      return { ...row, key: [row.station, row.shipment_id, row.shipment_line_id, row.id].join(':'),
        steps: steps.map(op => ({ ...op, labels: op.capabilities && !Array.isArray(op.capabilities) ? capabilityLabels(op) : [] })) }
    },
    async loadStations (page, initial = false) {
      const sequence = ++this.stationSequence
      this.stationBusy = true
      this.stationError = ''
      this.stationPage = page
      const selected = this.stationOptions.find(s => s.key === this.stationKey)
      const params = { page, per_page: 10, keyword: this.stationKeyword || undefined }
      if (this.stationStage || this.stationCapability) {
        params.stage_id = this.stationStage || undefined
        params.capability = this.stationCapability || undefined
      } else {
        // 首次用账号有权访问的入口取全工位概览。随后按阶段和工序主档联合筛选，保留无独立工序的拣配和待发运。
        params.station = selected?.station || (this.$can(['sales_order.shipment.view', 'sales_order.shipment.packing.execute']) ? 'pick' : 'pack')
        params.stage_id = selected?.stage_id || undefined
        params.operation_id = selected?.operation_id || undefined
      }
      try {
        const { data: { data } } = await listShipmentWorkstations(params)
        if (sequence !== this.stationSequence) return
        this.stations = data.stations || []
        if (initial || (selected && !this.stationOptions.some(s => s.key === selected.key))) {
          const first = this.stationOptions.find(s => s.count > 0) || this.stationOptions[0]
          this.stationKey = first?.key || ''
          if (first && (first.station !== params.station || (first.operation_id || null) !== (params.operation_id || null)
            || (first.stage_id || null) !== (params.stage_id || null))) return this.loadStations(1)
        }
        if (page > 1 && page > data.last_page) return this.loadStations(Math.max(1, data.last_page))
        this.stationTotal = data.total
        this.stationRows = data.data.map(this.stationTask)
      } catch (error) {
        if (sequence !== this.stationSequence) return
        this.stationRows = []
        this.stationTotal = 0
        this.stationError = error.userMessage || '工位待办读取失败'
      } finally {
        if (sequence === this.stationSequence) this.stationBusy = false
      }
    },
    qty (value) { return Number(value || 0).toLocaleString('zh-CN', { maximumFractionDigits: 8 }) },
    isAwaitingGoods (shipment) { return shipment.shipment_status === 'draft' && Array.isArray(shipment.lines) && !this.currentShipmentLines(shipment.lines).length },
    currentShipmentLines (lines) { return (lines || []).filter(line => !['replaced', 'cancelled'].includes(line.line_status)) },
    time (value) { return value ? erpDateTime(value, 19) : '—' },
    statusText (value) { const status = this.states.find(row => row.value === value); return status ? status.label : value || '—' },
    serialStatus (value) { return ({ allocated: '已选设备', prepared: '待发区', repair: '返修中', shipped: '已发货', replaced: '已换机', cancelled: '已取消' })[value] || value || '—' },
    qualityText (value) { return ({ passed: '合格', failed: '不合格' })[value] || '暂无结果' },
    replacementSerialNo (row) { const replacement = (this.detail.serial_results || []).find(serial => serial.inventory_serial_id === row.replaced_by_serial_id); return replacement ? replacement.serial_no : '—' },
    async load () { if (this.executionOnly) return; const sequence = ++this.loadSequence; this.loading = true; this.error = ''; try { const { data } = await listShipments(this.query); if (sequence !== this.loadSequence) return; this.rows = data.data.data; this.total = data.data.total } catch (e) { this.error = e.userMessage || '发货单读取失败' } finally { if (sequence === this.loadSequence) this.loading = false } },
    search () { this.query.page = 1; this.load() },
    reset () { this.query = { keyword: '', shipment_status: '', sales_order_id: '', page: 1, per_page: 10 }; this.load() },
    changePage (page) { this.query.page = page; this.load() },
    changeSize (size) { this.query.per_page = size; this.search() },
    async openDetail (id) {
      const sequence = ++this.detailSequence
      this.detailId = id
      this.detailReady = false
      this.detail = this.rows.find(row => Number(row.id) === Number(id)) || {}
      this.detailOpen = true; this.detailLoading = true; this.detailError = ''; this.pendingAction = ''
      try {
        const { data } = await getShipment(id)
        if (sequence !== this.detailSequence || !this.detailOpen) return
        if (!data.data || Number(data.data.id) !== Number(id)) throw new Error('发货单详情与请求不一致')
        this.detail = data.data; this.detailReady = true; this.readPendingAction()
      } catch (e) {
        if (sequence !== this.detailSequence || !this.detailOpen) return
        const status = e.response?.status
        const message = status && status < 500 ? e.userMessage : ''
        this.detailError = status === 404 ? '发货单不存在或无权查看。' : message || '发货详情读取失败，请重试。'
      } finally {
        if (sequence === this.detailSequence) this.detailLoading = false
      }
    },
    async refreshDetail () {
      const id = this.detail.id; const sequence = ++this.detailSequence
      if (!id) return false
      const { data } = await getShipment(id)
      if (sequence !== this.detailSequence || !this.detailOpen || this.detail.id !== id) return false
      this.detail = data.data; this.readPendingAction(); this.refreshStations(); await this.load(); return true
    },
    async reviewedOutbound () {
      try { if (this.detailOpen && this.detail.id) { await this.refreshDetail(); this.packingRefresh++ } else await this.load() }
      catch (e) { this.detailError = e.userMessage || '审核已完成，发货单刷新失败，请重新打开详情' }
    },
    canRunAction (action, replay = false) {
      if (action === 'dispatch') return replay ? this.detail.can_retry_dispatch : this.detail.can_dispatch
      if (action === 'cancel') return replay ? this.detail.can_retry_cancel : this.detail.can_cancel
      if (action === 'cancel-remaining') return replay ? this.detail.can_retry_cancel : this.detail.can_cancel_remaining
      if (action.endsWith('/tracking')) return this.detail.can_add_tracking
      return this.detail.can_post
    },
    readPendingAction () {
      const actions = ['post-outbound', 'dispatch', 'cancel', 'cancel-remaining']
      for (const batch of this.detail.dispatches || []) actions.push('dispatches/' + batch.id + '/tracking')
      for (const row of this.detail.serial_results || []) actions.push('serials/' + row.shipment_line_id + '/repair-return', 'serials/' + row.shipment_line_id + '/replace')
      this.pendingAction = actions.find(action => this.canRunAction(action, true) && pendingProductionDecision('shipment_' + this.detail.id + '_' + action)) || ''
      if (this.detail.can_post && !this.pendingAction && pendingPackingCommand('pick-and-stage', this.detail.id)) this.pendingAction = 'pick-and-stage'
    },
    needsSerialSelection (line) { return ['required', 'optional'].includes(line.serial_tracking_mode) && !(line.serial_snapshot?.inventory_serial_ids || []).length },
    openPrepare () {
      if (!this.canPrepare || this.busy || this.pendingAction) return
      this.detailError = ''
      this.prepare = { visible: true, sourceId: this.prepareGroups[0].id, warehouse_id: null, warehouse_name: '', location_id: null, location_name: '', serials: {} }
    },
    stageShipment () {
      if (!this.prepareSerialsReady || !this.prepare.location_id) return
      const ids = this.prepareLines.map(line => line.id)
      // 单仓已绑码或无需选码沿用销售移库权限。前批移位会改写仓库，判断原仓须取移位前快照。
      const singleSource = this.currentShipmentLines(this.detail.lines).every(line =>
        Number(line.preparation_snapshot?.warehouse_id || line.warehouse_id) === this.prepare.sourceId)
      if (singleSource && !this.unboundSerialLines.length) {
        return this.shipmentAction('post-outbound', { staging_location_id: this.prepare.location_id, line_ids: ids })
      }
      this.shipmentAction('pick-and-stage', {
        staging_location_id: this.prepare.location_id,
        expected_version: this.detail.business_version,
        shipment_line_ids: ids,
        line_serials: this.unboundSerialLines.map(line => ({ shipment_line_id: line.id, picked_serial_ids: (this.prepare.serials[line.id] || []).map(serial => serial.id) }))
      })
    },
    async openDispatch () {
      if (this.busy || this.detailLoading || this.pendingAction) return
      if (!await this.refreshFunding() || !this.detail.can_dispatch) return
      const carrier = this.carrierText(this.detail)
      this.dispatchForm = { visible: true, package_ids: [], delivery_mode: 'dispatch', carrier_name: carrier === '—' ? '' : carrier, tracking_no: this.shipmentTracking, trackingEdited: false }
    },
    async refreshFunding () {
      this.detailLoading = true; this.detailError = ''; this.fundingLoadFailed = false
      try { return await this.refreshDetail() }
      catch (e) { this.fundingLoadFailed = true; this.detailError = e.userMessage || '资金状态读取失败，请刷新后重试'; return false }
      finally { this.detailLoading = false }
    },
    selectAllReady () {
      const ready = this.openPackages.filter(row => row.ready).map(row => row.id)
      this.setDispatchPackages(ready.every(id => this.dispatchForm.package_ids.includes(id)) ? [] : ready)
    },
    setDispatchPackages (ids) {
      this.dispatchForm.package_ids = ids
      if (this.dispatchForm.trackingEdited) return
      const numbers = this.selectedTrackingNos
      this.dispatchForm.tracking_no = numbers.length > 1 ? '' : numbers[0] || this.shipmentTracking
    },
    dispatchPayload () {
      const form = this.dispatchForm
      const payload = { package_ids: form.package_ids, delivery_mode: form.delivery_mode }
      if (form.delivery_mode === 'dispatch') {
        payload.carrier_name = form.carrier_name
        payload.tracking_no = form.tracking_no
        if (form.trackingEdited && !form.tracking_no) payload.clear_tracking_no = true
      }
      return payload
    },
    carrierText (row) {
      const latest = (row.dispatches || []).reduce((last, batch) => {
        if (batch.delivery_mode === 'pickup' || !String(batch.carrier_name || '').trim()) return last
        return !last || Number(batch.id) > Number(last.id) ? batch : last
      }, null)
      return latest ? latest.carrier_name : row.carrier_name_snapshot || '—'
    },
    trackingText (row) {
      const numbers = (row.dispatches || []).map(batch => batch.tracking_no).filter(Boolean)
      return [...new Set(numbers)].join('、') || row.tracking_no || '—'
    },
    packageNos (ids) { const map = Object.fromEntries((this.detail.dispatchable_packages || []).map(row => [row.id, row.package_no])); return (ids || []).map(id => map[id] || ('#' + id)).join('、') },
    lineStatusText (value) { return ({ draft: '草稿', pending_outbound: '待移待发区', prepared: '待发区', shipped: '已发货' })[value] || value || '—' },
    togglePackage (row, selected) {
      const ids = this.dispatchForm.package_ids
      this.setDispatchPackages(selected ? [...ids, row.id] : ids.filter(id => id !== row.id))
    },
    openLocator (row, type, purpose) { this.locator = { visible: true, row, type, purpose } },
    selectLocator (rows) {
      const selected = rows[0]; const row = this.locator.row
      if (!selected || !row) return
      if (this.locator.type === 'warehouses') { if (row.warehouse_id !== selected.id) { row.location_id = null; row.location_name = '' }; row.warehouse_id = selected.id; row.warehouse_name = selected.warehouse_name }
      else { row.location_id = selected.id; row.location_name = [selected.location_code, selected.location_name].filter(Boolean).join(' ') }
    },
    openSerialAction (row, type) {
      this.detailError = ''
      this.serialAction = { visible: true, type, row, replacement: null, reason: '', warehouse_id: row.warehouse_id, warehouse_name: row.warehouse_name, location_id: null, location_name: '' }
      if (type === 'replace') { this.replacementQuery = { keyword: '', page: 1 }; this.replacementRows = []; this.loadReplacements() }
    },
    async loadReplacements () {
      const sequence = ++this.replacementSequence; const lineId = this.serialAction.row.shipment_line_id
      this.replacementLoading = true
      try { const { data } = await listShipmentReplacementSerials(this.detail.id, lineId, { ...this.replacementQuery, per_page: 10 }); if (sequence !== this.replacementSequence || !this.serialAction.visible || lineId !== this.serialAction.row.shipment_line_id) return; this.replacementRows = data.data.data; this.replacementTotal = Number(data.data.total) }
      catch (e) { if (sequence === this.replacementSequence) this.detailError = e.userMessage || '可更换设备加载失败' }
      finally { if (sequence === this.replacementSequence) this.replacementLoading = false }
    },
    searchReplacements () { this.replacementQuery.page = 1; this.loadReplacements() },
    replacementPage (page) { this.replacementQuery.page = page; this.loadReplacements() },
    saveSerialAction () {
      const form = this.serialAction
      if (!form.reason || (form.type === 'replace' ? !form.replacement : !form.location_id)) return
      this.shipmentAction('serials/' + form.row.shipment_line_id + '/' + form.type, { reason: form.reason, ...(form.type === 'replace' ? { replacement_inventory_serial_id: form.replacement.id } : { finished_location_id: form.location_id }) })
    },
    async addTracking (batch) {
      try {
        const { value } = await this.$prompt('填写批次 ' + batch.dispatch_no + ' 的运单号或柜号', '补录运单号', {
          inputValidator: text => Boolean(text && text.trim() && text.trim().length <= 120) || '请输入 1 至 120 个字符的运单号'
        })
        await this.shipmentAction('dispatches/' + batch.id + '/tracking', { tracking_no: value.trim() }, true)
      } catch (error) { if (!['cancel', 'close'].includes(error)) this.detailError = error.userMessage || '补录运单号失败' }
    },
    async shipmentAction (action, payload = {}, retry = false) {
      if (this.busy || !this.canRunAction(action, retry && action === this.pendingAction) || this.pendingAction && !retry) return
      if (action === 'dispatch' && !retry && (this.fundingBlocked || this.fundingLoadFailed || this.detailLoading)) return
      const label = { 'post-outbound': '移至待发区', 'pick-and-stage': '拣配并移至待发区', dispatch: payload.delivery_mode === 'pickup' ? '确认提货并出库' : '确认发货并出库', cancel: '取消发货单', 'cancel-remaining': '取消剩余未发' }[action] || (action.endsWith('/tracking') ? '补录运单号' : action.endsWith('/replace') ? '更换发货设备' : '返修合格返回')
      this.busy = true
      try {
        if (!retry) await this.$confirm('确认执行“' + label + '”？', label, { type: 'warning' })
        this.detailError = ''
        if (action === 'pick-and-stage') await pickAndStageShipment(this.detail.id, payload)
        else await actShipment(this.detail.id, action, { expected_version: this.detail.business_version, ...payload })
        this.prepare.visible = false; this.dispatchForm.visible = false; this.serialAction.visible = false
        this.$message.success(label + '已完成')
        if (await this.refreshDetail() && ['pick-and-stage', 'post-outbound', 'dispatch'].includes(action)) this.packingRefresh++
      } catch (e) { if (!['cancel', 'close'].includes(e)) { this.detailError = e.userMessage || '发货操作失败'; this.readPendingAction() } }
      finally { this.busy = false }
    },
    async cancelShipment () { try { const result = await this.$prompt('请填写取消原因', '取消发货单', { inputValidator: value => Boolean(value && value.trim()) || '请填写取消原因', inputType: 'textarea' }); await this.shipmentAction('cancel', { reason: result.value }) } catch { /* User cancelled. */ } },
    // 部分发货后不再发剩余部分：未发设备退回原库位并恢复订单占用，发货单收口为已发货。
    async cancelRemaining () { try { const result = await this.$prompt('剩余未发的明细将取消，设备退回原库位并恢复订单库存锁定。请填写原因', '取消剩余未发', { inputValidator: value => Boolean(value && value.trim()) || '请填写取消原因', inputType: 'textarea' }); await this.shipmentAction('cancel-remaining', { reason: result.value }, false) } catch { /* User cancelled. */ } },
    async openCreate (order) {
      if (!this.$can('sales_order.shipment.create') || (order && !this.detail.can_append)) return
      const sequence = ++this.orderSequence
      this.sourceSequence++; this.sourceLoading = false
      this.createOpen = true; this.addingStock = Boolean(order); this.createError = ''; this.pendingCreate = false
      this.selectedOrder = {}; this.sourceSelected = {}; this.sourceRows = []; this.sourcePage = 1; this.sourceTotal = 0
      this.createForm = { carrier_name: '', tracking_no: '', remark: '' }
      if (order) return this.chooseOrder(order)
      if (this.query.sales_order_id) {
        try {
          const { data } = await listShipmentOrderSources({ sales_order_id: this.query.sales_order_id })
          if (sequence !== this.orderSequence || !this.createOpen) return
          if (data.data?.length) await this.chooseOrder(data.data[0])
          else this.createError = '原订单当前不可发货，请重新选择'
        } catch (error) { if (sequence === this.orderSequence) this.createError = error.userMessage || '订单读取失败' }
      }
    },
    openOrderPicker () { this.orderQuery = { keyword: '', page: 1, per_page: 10 }; this.orderPickerOpen = true; this.loadOrders() },
    async loadOrders () {
      const sequence = ++this.orderSequence
      this.orderRows = []; this.orderLoading = true
      try {
        const { data } = await listShipmentOrderSources(this.orderQuery)
        if (sequence !== this.orderSequence) return
        this.orderRows = data.data || []; this.orderTotal = data.total || 0
      } catch (e) {
        if (sequence === this.orderSequence) this.$message.error(e.userMessage || '订单读取失败')
      } finally { if (sequence === this.orderSequence) this.orderLoading = false }
    },
    searchOrders () { this.orderQuery.page = 1; this.loadOrders() },
    changeOrderPage (page) { this.orderQuery.page = page; this.loadOrders() },
    async chooseOrder (row) {
      this.selectedOrder = row; this.orderPickerOpen = false; this.sourceSelected = {}; this.sourcePage = 1; this.sourceTotal = 0
      this.createForm.carrier_name = row.default_carrier_name_snapshot || ''
      this.pendingCreate = Boolean(pendingProductionDecision('shipment_create_' + row.id))
      await this.loadSources()
    },
    async loadSources () {
      if (!this.selectedOrder.id) return
      const sequence = ++this.sourceSequence
      this.sourceRows = []; this.sourceLoading = true; this.createError = ''
      try {
        const { data } = await listShipmentSources({ sales_order_id: this.selectedOrder.id, page: this.sourcePage, per_page: 10 })
        if (sequence !== this.sourceSequence) return
        this.sourceRows = data.data.data; this.sourceTotal = data.data.total
      } catch (e) {
        if (sequence === this.sourceSequence) this.createError = e.userMessage || '预留库存读取失败'
      } finally { if (sequence === this.sourceSequence) this.sourceLoading = false }
    },
    changeSourcePage (page) { this.sourcePage = page; this.loadSources() },
    toggleSource (row, selected) { if (this.busy || this.pendingCreate) return; if (selected) this.$set(this.sourceSelected, row.id, { ...row, base_qty: row.serial_tracking_mode === 'required' ? 0 : Number(row.available_base_qty), serials: [] }); else this.$delete(this.sourceSelected, row.id) },
    async openSerialPicker (row) { this.serialMode = 'create'; this.serialSource = row; this.serialSelected = Object.fromEntries(this.sourceSelected[row.id].serials.map(serial => [serial.id, serial])); this.serialPage = 1; this.serialKeyword = ''; this.serialOpen = true; await this.loadSerials() },
    async openPrepareSerialPicker (row) { this.serialMode = 'prepare'; this.serialSource = row; this.serialSelected = Object.fromEntries((this.prepare.serials[row.id] || []).map(serial => [serial.id, serial])); this.serialPage = 1; this.serialKeyword = ''; this.serialOpen = true; await this.loadSerials() },
    async loadSerials () {
      const sequence = ++this.serialSequence
      this.serialLoading = true; this.serialError = ''; this.serialRows = []
      try {
        const params = { page: this.serialPage, per_page: 10, keyword: this.serialKeyword }
        const { data } = this.serialMode === 'prepare' ? await listShipmentPickSerials(this.detail.id, this.serialSource.id, params) : await listShipmentSourceSerials(this.serialSource.id, params)
        if (sequence !== this.serialSequence || !this.serialOpen) return
        this.serialRows = data.data.data; this.serialTotal = Number(data.data.total)
      } catch (e) { if (sequence === this.serialSequence) this.serialError = e.userMessage || '发货序列号读取失败' }
      finally { if (sequence === this.serialSequence) this.serialLoading = false }
    },
    searchSerials () { this.serialPage = 1; this.loadSerials() },
    changeSerialPage (page) { this.serialPage = page; this.loadSerials() },
    serialUnavailable (row) {
      if (this.serialMode !== 'prepare' || this.serialSelected[row.id]) return false
      return Object.keys(this.serialSelected).length >= Number(this.serialSource.base_qty)
        || Object.entries(this.prepare.serials).some(([id, serials]) => Number(id) !== Number(this.serialSource.id) && serials.some(serial => serial.id === row.id))
    },
    toggleSerial (row, selected) { if (selected && !this.serialUnavailable(row)) this.$set(this.serialSelected, row.id, row); else if (!selected) this.$delete(this.serialSelected, row.id) },
    confirmSerials () {
      if (this.serialMode === 'prepare') this.$set(this.prepare.serials, this.serialSource.id, Object.values(this.serialSelected))
      else { const row = this.sourceSelected[this.serialSource.id]; row.serials = Object.values(this.serialSelected); if (row.serial_tracking_mode === 'required') row.base_qty = row.serials.length }
      this.serialOpen = false
    },
    async saveCreate () {
      if (this.busy) return
      const selected = Object.values(this.sourceSelected)
      if (!this.selectedOrder.id) { this.createError = '请选择销售订单'; return }
      if (!this.pendingCreate && ((this.addingStock && !selected.length) || selected.some(row => Number(row.base_qty) <= 0))) {
        this.createError = '请选择预留库存并填写大于零的数量'; return
      }
      this.busy = true; this.createError = ''
      try {
        const { data } = await createShipment({
          sales_order_id: this.selectedOrder.id, ...(this.addingStock ? { shipment_id: this.detail.id } : this.createForm),
          lines: selected.map(row => ({ sales_order_fulfillment_id: row.id, base_qty: row.base_qty, inventory_serial_ids: row.serials.map(serial => serial.id) }))
        })
        this.pendingCreate = false; this.createOpen = false
        this.$message.success(data.message); await this.load(); await this.openDetail(data.data.id)
      } catch (error) { this.pendingCreate = Boolean(error.pendingCommand); this.createError = error.userMessage || '发货单保存失败' }
      finally { this.busy = false }
    }
  }
}
</script>

<style scoped>
.station-options,
.station-title {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
  min-width: 0;
}
.station-title {
  justify-content: space-between;
  color: #1e293b;
}
.station-options {
  margin-top: 16px;
}
.station-options .el-button {
  margin: 0;
  max-width: 100%;
  overflow-wrap: anywhere;
  white-space: normal;
}
.station-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(min(100%, 320px), 1fr));
  gap: 12px;
}
.station-task {
  min-width: 0;
  padding: 14px 18px;
  background: #fff;
  color: #475569;
  line-height: 1.8;
  overflow-wrap: anywhere;
  font-size: 13px;
  border: 1px solid #e2e8f0;
  border-radius: 8px;
}
.station-title strong {
  min-width: 0;
  font-size: 15px;
}
.station-step {
  margin: 10px 0;
  padding-top: 8px;
  border-top: 1px solid #edf1f5;
}
.station-step .el-tag {
  margin-right: 6px;
}
.station-next {
  margin-top: 4px;
  color: #00763f;
}
.station-block {
  color: #b45309;
}
.shipment-remedy {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 8px;
  min-width: 0;
  box-sizing: border-box;
}
.shipment-remedy small {
  font-size: 12px;
  color: #94a3b8;
}
.shipment-board,
.shipment-board * { box-sizing: border-box; }
.shipment-board { min-width: 0; padding: 20px; background: #f8fafc; }
.shipment-header { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 12px; background: #fff; padding: 18px 20px; border-radius: 8px; }
.shipment-header h1 { color: #1e293b; font-size: 20px; margin: 0; }
.shipment-filter { display: flex; align-items: center; gap: 12px; flex-wrap: wrap; background: #fff; border-radius: 8px; padding: 16px 20px; margin: 16px 0; }
.shipment-filter .el-input { width: 260px; max-width: 100%; }
.shipment-filter .el-select { width: 160px; max-width: 100%; }
.shipment-filter .el-button { margin: 0; }
.shipment-card { min-width: 0; background: #fff; padding: 16px; border-radius: 8px; }
.shipment-order {
  display: block;
  color: #64748b;
  font-size: 12px;
}
.shipment-card ::v-deep .cell {
  padding-inline: 7px;
  line-height: 20px;
  overflow-wrap: anywhere;
}
.shipment-card ::v-deep .el-table__fixed-right {
  background: #fff;
}
.shipment-card ::v-deep .el-table__empty-block {
  position: sticky;
  left: 0;
  max-width: 100%;
}
.shipment-card ::v-deep .el-table__empty-text {
  width: auto;
}
.shipment-board .el-button--text { color: #008b4b; }
.shipment-pager { display: flex; justify-content: flex-end; padding-top: 16px; min-width: 0; }
.shipment-pager ::v-deep .el-pagination {
  display: flex;
  flex-wrap: wrap;
  justify-content: flex-end;
  min-width: 0;
  row-gap: 8px;
}
.shipment-detail-loading {
  min-height: 160px;
}
.shipment-detail-head { display: flex; align-items: center; justify-content: space-between; gap: 14px; flex-wrap: wrap; margin-bottom: 14px; }
.shipment-detail-head h2 { margin: 0 0 8px; font-size: 18px; }
.shipment-kv,
.shipment-form-grid { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 14px; margin: 14px 0; }
.shipment-kv > *,
.shipment-form-grid > * { min-width: 0; overflow-wrap: anywhere; }
.shipment-form-grid label,
.shipment-remark { display: flex; flex-direction: column; gap: 8px; }
.shipment-selected { display: flex; flex-wrap: wrap; gap: 8px; padding: 14px 0; }
.shipment-sources {
  display: flex;
  flex-wrap: wrap;
  gap: 10px;
  margin-top: 12px;
}
.shipment-sources button {
  min-width: 0;
  max-width: 100%;
  box-sizing: border-box;
  padding: 8px 12px;
  border: 1px solid #e2e8f0;
  border-radius: 6px;
  color: #475569;
  background: #fff;
  cursor: pointer;
  overflow-wrap: anywhere;
}
.shipment-sources button[aria-pressed="true"] {
  border-color: #008b4b;
  background: #f0fdf4;
  color: #00763f;
  font-weight: 600;
}
.shipment-prepare-lines {
  margin: 12px 0;
}
.shipment-prepare-lines .el-button {
  max-width: 100%;
  white-space: normal;
  overflow-wrap: anywhere;
  line-height: 1.5;
}
.shipment-staging-target {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 12px;
}
.shipment-staging-target .el-form-item {
  min-width: 0;
  margin-bottom: 0;
}
.shipment-locator {
  width: 100%;
  text-align: left;
  white-space: normal;
}
.shipment-locator i {
  margin-left: 10px;
}
.shipment-create-fields {
  border: 0;
  margin: 0;
  padding: 0;
  min-width: 0;
}
.shipment-packing-section { border-top: 1px solid #e2e8f0; margin-top: 20px; padding-top: 18px; }
.shipment-actions { display: flex; justify-content: flex-end; flex-wrap: wrap; gap: 8px; }
.shipment-actions .el-button { margin: 0; }
@media (max-width: 780px) {
  .shipment-board { padding: 12px; }
  .shipment-kv,
  .shipment-staging-target,
  .shipment-form-grid { grid-template-columns: minmax(0, 1fr); }
  .shipment-filter .el-input,
  .shipment-filter .el-select { width: 100%; }
}
</style>
<style>
.sales-shipment-dialog { max-width: calc(100vw - 32px); }
.sales-shipment-dialog .el-dialog__body { max-height: 65vh; overflow: auto; }
.sales-shipment-dialog .el-dialog__footer { border-top: 1px solid #e2e8f0; }
.sales-shipment-dialog .el-button--text { color: #008b4b; }
</style>
