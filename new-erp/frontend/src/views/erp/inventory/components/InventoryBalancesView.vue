<template>
  <div>
<stocktake-freeze-alert v-if="!showingTransit" :value="stocktakeFreezes" @page-change="loadFreezePage" />
    <section class="inventory-view">
      <div class="page-head">
        <div>
          <div class="head-left">
            <span class="head-icon"><i class="el-icon-box" /></span>
            <div class="head-title-wrap">
              <div class="title-row">
                <h1 class="page-title">库存余额</h1>
                <el-tag size="small" type="success" effect="plain" class="head-tag total-tag">共 {{ quantityNumber(showingTransit ? balanceStats.in_transit_item_count : balanceStats.item_count) }} 种物料</el-tag>
                <el-tag size="small" :type="showingTransit ? 'warning' : 'info'" effect="plain" class="sub-total-tag">{{ quantityNumber(showingTransit ? balanceStats.in_transit_transfer_count : balanceStats.batch_count) }} {{ showingTransit ? '张在途调拨' : '个在库批次' }}</el-tag>
              </div>
            </div>
          </div>

        </div>
        <div class="head-actions">
          <el-button size="small" icon="el-icon-refresh" class="btn-refresh" @click="loadBalances()">刷新</el-button>
        </div>
      </div>

      <div class="erp-page-tip">
        <i class="el-icon-info" />
        <span>库存余额按物料汇总展示，不合格与待处理数量不计入可用库存。点击下方统计卡片可快速筛选对应状态，点击物料编码或“详情”可查看基础信息、批次、库位分布、设备编号、质量处理与最新流水。</span>
      </div>
      <div v-if="!showingTransit" class="metric-grid four">
        <article class="clickable-card" :class="{ 'active-metric': !balanceQuery.status }" @click="filterBalanceByStatus('')"><i class="el-icon-box green" /><span>物料总数 <i class="el-icon-info" /></span><strong>{{ quantityNumber(balanceStats.item_count) }} <small class="unit-text">个</small></strong></article>
        <article class="clickable-card" :class="{ 'active-metric': balanceQuery.status === 'has_stock' }" @click="filterBalanceByStatus('has_stock')"><i class="el-icon-coin green" /><span>有库存物料 <i class="el-icon-info" /></span><strong>{{ quantityNumber(balanceStats.stock_item_count) }} <small class="unit-text">个</small></strong></article>
        <article class="clickable-card" @click="filterBalanceByStatus('')"><i class="el-icon-location-outline green" /><span>批次<template v-if="$can('inventory.amount.view')"> / 仓内存货</template></span><strong>{{ quantityNumber(balanceStats.batch_count) }} <small class="unit-text">批<template v-if="$can('inventory.amount.view')"> · ¥{{ money(balanceStats.warehouse_cost_amount) }}</template></small></strong></article>
        <article class="clickable-card" :class="{ 'active-metric': balanceQuery.status === 'has_quality' }" @click="filterBalanceByStatus('has_quality')"><i class="el-icon-warning orange" /><span>不合格/待处理物料 <i class="el-icon-info" /></span><strong>{{ quantityNumber(balanceStats.quality_item_count) }} <small class="unit-text">个</small></strong></article>
      </div>
      <div v-else class="metric-grid four">
        <article><i class="el-icon-box green" /><span>在途物料</span><strong>{{ quantityNumber(balanceStats.in_transit_item_count) }} <small class="unit-text">个</small></strong></article>
        <article><i class="el-icon-truck orange" /><span>在途调拨</span><strong>{{ quantityNumber(balanceStats.in_transit_transfer_count) }} <small class="unit-text">张</small></strong></article>
        <article><i class="el-icon-coin green" /><span>在途数量</span><strong class="transit-quantity">{{ transitQuantityText }}</strong></article>
        <article><i class="el-icon-warning orange" /><span>有接收异常</span><strong>{{ quantityNumber(balanceStats.in_transit_exception_count) }} <small class="unit-text">张</small></strong></article>
      </div>
      <div class="balance-asset-summary">
        <span v-if="$can('inventory.amount.view')">仓内存货 <b>¥{{ money(balanceStats.warehouse_cost_amount) }}</b></span>
        <el-button size="small" type="text" class="transit-link" @click="filterBalanceByStatus('in_transit')">调拨在途 {{ quantityNumber(balanceStats.in_transit_transfer_count) }} 张<template v-if="$can('inventory.amount.view')"> · ¥{{ money(balanceStats.in_transit_cost_amount) }}</template></el-button>
        <span v-if="$can('inventory.amount.view')">资产合计 <b>¥{{ money(balanceStats.asset_cost_amount) }}</b></span>
      </div>

      <section class="filter-panel balance-filter">
        <label>管理范围<el-select v-model="balanceQuery.management_scope" size="small" clearable placeholder="全部" @change="changeBalanceScope"><el-option label="工厂物料" value="factory" /><el-option label="办公用品" value="office" /></el-select></label>
        <label>物料编码/名称<el-input v-model="balanceQuery.keyword" size="small" placeholder="支持编码、名称模糊查询" @keyup.enter.native="searchBalances" /></label>
        <label>仓库<paged-record-select v-model="balanceQuery.warehouse" entity="warehouses" :params="{ management_scope: balanceQuery.management_scope || undefined }" title="选择仓库" placeholder="全部" @change="changeBalanceWarehouse" /></label>
        <label>库位<paged-record-select v-model="balanceQuery.location" entity="locations" :params="{ warehouse_id: balanceQuery.warehouse || undefined, management_scope: balanceQuery.management_scope || undefined }" title="选择库位" placeholder="全部" @change="searchBalances" /></label>
        <label>批次号<el-input v-model="balanceQuery.batch" size="small" placeholder="请输入批次号" @keyup.enter.native="searchBalances" /></label>
        <label>库存状态<el-select v-model="balanceQuery.status" size="small" clearable placeholder="全部状态" @change="changeBalanceStatus"><el-option label="有库存" value="has_stock" /><el-option label="有异常数量" value="has_quality" /><el-option label="调拨在途" value="in_transit" /></el-select></label>
        <label>调拨接收异常<el-select v-model="balanceQuery.has_exception" size="small" clearable placeholder="全部" @change="filterTransitException"><el-option label="有接收异常" :value="1" /><el-option label="无接收异常" :value="0" /></el-select></label>
        <div class="balance-actions">
          <el-button size="small" type="success" class="btn-green-search" @click="searchBalances">查询</el-button>
          <el-button size="small" @click="resetBalanceQuery">重置</el-button>
        </div>
      </section>

      <!-- Main Balance Table -->
      <div v-if="!showingTransit" class="balance-main-layout">
        <div class="table-card balance-item-table" v-loading="balanceLoading">
          <el-table
            ref="balanceTable"
            :data="filteredBalanceRows"
            size="mini"
            border
            highlight-current-row
            :row-class-name="balanceRowClass"
          >
            <el-table-column label="物料 / 规格型号" min-width="122">
              <template slot-scope="{ row }">
                <el-button size="mini" type="text" class="link-btn-green item-code-link" @click.stop="openBatchDialog(row)">{{ row.item_code }}</el-button>
                <div>{{ row.item_name }}</div>
                <div v-if="row.spec" class="balance-sub">{{ row.spec }}</div>
              </template>
            </el-table-column>
            <el-table-column label="批次/库位" min-width="82">
              <template slot-scope="{ row }">
                <div>{{ scopeLabel(row.management_scope) }}</div>
                <div>{{ row.batch_count }} 批</div>
                <div class="balance-sub">库位余额 {{ row.balance_count }}</div>
              </template>
            </el-table-column>
            <el-table-column label="库存数量" min-width="90" align="right">
              <template slot-scope="{ row }">
                <div class="text-green font-bold">可用 {{ row.quantity_available }} {{ row.unit }}</div>
                <div class="balance-sub">账面 {{ row.quantity_on_hand }}</div>
                <div class="balance-sub">锁定/预留 {{ row.quantity_locked }}</div>
              </template>
            </el-table-column>
            <el-table-column label="长度/面积" min-width="82" align="right">
              <template slot-scope="{ row }">
                <template v-if="row.measure">
                  <span class="measure-strong">{{ measureMain(row.measure) }}</span>
                  <div v-if="measureSub(row.measure)" class="measure-sub">{{ measureSub(row.measure) }}</div>
                </template>
                <span v-else class="muted-text">--</span>
              </template>
            </el-table-column>
            <el-table-column label="异常数量" min-width="76" align="right">
              <template slot-scope="{ row }">
                <div>不合格 {{ row.quantity_defective }}</div>
                <div>待处理 {{ row.quantity_pending }}</div>
              </template>
            </el-table-column>
            <el-table-column :label="$can('inventory.amount.view') ? '金额 / 变动' : '最近变动时间'" min-width="94" align="right">
              <template slot-scope="{ row }">
                <div v-if="$can('inventory.amount.view')">¥{{ money(row.inventory_value) }}</div>
                <div class="balance-sub">{{ dateTime(row.last_transaction_at) }}</div>
              </template>
            </el-table-column>
            <el-table-column label="操作" :width="68 + (canAdjustStock ? 32 : 0) + (canViewAlert ? 56 : 0)" align="center">
              <template slot-scope="{ row }">
                <div class="row-actions">
                  <el-button size="mini" type="text" class="link-btn-green" title="查看详情" @click.stop="openBatchDialog(row)">详情</el-button>
                  <el-button size="mini" type="text" class="link-btn-green" title="查看流水" @click.stop="openItemTransactionsDialog(row)">流水</el-button>
                  <el-button v-if="canAdjustStock" size="mini" type="text" class="link-btn-green" title="调整库存" @click.stop="openAdjustmentForBalance(row)">调整</el-button>
                  <el-button v-if="canViewAlert" size="mini" type="text" class="link-btn-green" @click.stop="openAlertConfigForRow(row)">{{ canConfigureAlert ? '预警配置' : '预警规则' }}</el-button>
                </div>
              </template>
            </el-table-column>
          </el-table>
          <div class="table-footer">
            <span class="footer-count">共 {{ balancePagination.total }} 条</span>
            <el-pagination
              small
              layout="sizes, prev, pager, next, jumper"
              :page-sizes="[10, 20, 50, 100]"
              :current-page.sync="balancePagination.page"
              :page-size.sync="balancePagination.per_page"
              :total="balancePagination.total"
              @current-change="loadBalances()"
              @size-change="handleBalanceSizeChange"
            />
          </div>
        </div>
      </div>
      <div v-else class="table-card transit-table">
        <el-table :data="transitRows" size="mini" border empty-text="暂无在途调拨">
          <el-table-column label="调拨单号 / 类型" min-width="126">
            <template slot-scope="{ row }">
              <div>{{ row.number }}</div>
              <div class="balance-sub">{{ row.kind === 'material_physical_transfer' ? '实物调拨' : '数量调拨' }}</div>
              <time class="balance-sub">调出 {{ dateTime(row.dispatched_at) }}</time>
            </template>
          </el-table-column>
          <el-table-column label="物料 / 规格 / 批次" min-width="128">
            <template slot-scope="{ row }">
              <strong>{{ row.item_code }} {{ row.item_name }}</strong>
              <div class="balance-sub">{{ row.spec }}</div>
              <div class="balance-sub">{{ row.batch_no || '-' }}</div>
            </template>
          </el-table-column>
          <el-table-column label="调出 / 目标仓库与库位" min-width="146">
            <template slot-scope="{ row }">
              <div>从 {{ row.source_warehouse_name }} / {{ row.source_location_code }}</div>
              <div>到 {{ row.target_warehouse_name }} / {{ row.target_location_code }}</div>
            </template>
          </el-table-column>
          <el-table-column :label="$can('inventory.amount.view') ? '在途数量 / 成本' : '在途数量'" min-width="106" align="right">
            <template slot-scope="{ row }">
              <div>{{ quantityNumber(row.quantity) }} {{ row.unit_name }}</div>
              <div v-if="$can('inventory.amount.view')" class="balance-sub">¥{{ money(row.cost_amount) }}</div>
            </template>
          </el-table-column>
          <el-table-column label="接收异常" min-width="98"><template slot-scope="{ row }"><span :class="{ 'orange-text': row.receipt_exception }">{{ row.receipt_exception || '无' }}</span></template></el-table-column>
          <el-table-column v-if="$can('inventory.inbound.confirm') || $can('inventory.transfer.view')" label="操作" width="80"><template slot-scope="{ row }"><el-button v-if="canViewTransit(row)" size="mini" type="text" @click="viewTransit(row)">查看调拨</el-button></template></el-table-column>
        </el-table>
        <div class="table-footer"><span>共 {{ balancePagination.total }} 条</span><el-pagination small layout="sizes, prev, pager, next" :page-sizes="[10,20,50,100]" :current-page.sync="balancePagination.page" :page-size.sync="balancePagination.per_page" :total="balancePagination.total" @current-change="loadBalances()" @size-change="handleBalanceSizeChange" /></div>
      </div>
    </section>

    <!-- Redesigned Alert Config Dialog -->
    <el-dialog
      :title="canConfigureAlert ? '配置库存预警' : '库存预警规则'"
      :visible.sync="alertConfigVisible"
      width="680px"
      top="10vh"
      append-to-body
      custom-class="balance-alert-config-dialog-v2"
      :close-on-click-modal="false"
      @closed="resetAlertConfig"
    >
      <div v-if="alertConfigItem" class="alert-dialog-body" v-loading="alertConfigLoading">
        <div class="alert-info-banner">
          <i class="el-icon-info alert-info-icon" />
          <span>基于可用库存进行预警，不影响现有库存数据。</span>
        </div>

        <!-- 1. 选中物料与仓库范围 -->
        <div class="alert-card-sec">
          <h4 class="alert-sec-title">选中物料与仓库范围</h4>
          <div class="alert-scope-grid">
            <div class="scope-row">
              <span class="scope-item"><label>物料</label> <strong>{{ alertConfigItem.item_code }} {{ alertConfigItem.item_name }}</strong></span>
              <span class="scope-item"><label>单位</label> <strong>{{ alertConfigItem.unit || '-' }}</strong></span>
            </div>
            <div class="scope-row">
              <span class="scope-item"><label>仓库范围</label> <strong>公司默认（覆盖 {{ quantityNumber(alertConfigItem.balance_count) }} 个库存余额）</strong></span>
              <span class="scope-item"><label>批次范围</label> <strong>{{ quantityNumber(alertConfigItem.batch_count) }} 个批次</strong></span>
            </div>
          </div>
        </div>

        <!-- 2. 当前库存情况 -->
        <div class="alert-card-sec">
          <h4 class="alert-sec-title">当前库存情况 <small class="sec-time-text">（截至 {{ alertStockTime }}）</small></h4>
          <div class="alert-stock-grid">
            <div class="stock-cell">
              <span class="stock-cell-label">账面库存</span>
              <strong class="stock-cell-val">{{ quantityNumber(alertConfigItem.quantity_on_hand) }} <small>{{ alertConfigItem.unit || '-' }}</small></strong>
            </div>
            <div class="stock-cell">
              <span class="stock-cell-label">锁定/预留库存</span>
              <strong class="stock-cell-val">{{ quantityNumber(alertConfigItem.quantity_locked) }} <small>{{ alertConfigItem.unit || '-' }}</small></strong>
            </div>
            <div class="stock-cell">
              <span class="stock-cell-label">不合格/待处理</span>
              <strong class="stock-cell-val">{{ quantityNumber(alertConfigItem.quantity_defective + alertConfigItem.quantity_pending) }} <small>{{ alertConfigItem.unit || '-' }}</small></strong>
            </div>
            <div class="stock-cell">
              <span class="stock-cell-label">可用库存</span>
              <strong class="stock-cell-val text-green">{{ quantityNumber(alertConfigItem.quantity_available) }} <small>{{ alertConfigItem.unit || '-' }}</small></strong>
            </div>
          </div>
        </div>

        <!-- 3. 预警配置 -->
        <div class="alert-card-sec">
          <h4 class="alert-sec-title">公司默认预警规则</h4>
          <div v-if="canConfigureAlert" class="alert-inputs-row">
            <div class="input-col">
              <label class="required-lbl">最低库存</label>
              <div class="input-with-unit">
                <el-input-number v-model="alertConfig.min_stock" :min="0" controls-position="right" size="small" />
                <span class="unit-tag">{{ alertConfigItem.unit || '-' }}</span>
              </div>
            </div>

            <div class="input-col">
              <label class="required-lbl">安全库存</label>
              <div class="input-with-unit">
                <el-input-number v-model="alertConfig.safety_stock" :min="0" controls-position="right" size="small" />
                <span class="unit-tag">{{ alertConfigItem.unit || '-' }}</span>
              </div>
            </div>

            <div class="input-col">
              <label>最高库存</label>
              <div class="input-with-unit">
                <el-input-number v-model="alertConfig.max_stock" :min="0" controls-position="right" size="small" />
                <span class="unit-tag">{{ alertConfigItem.unit || '-' }}</span>
              </div>
            </div>

            <div class="input-col">
              <label class="required-lbl">建议补货量</label>
              <div class="input-with-unit">
                <el-input-number v-model="alertConfig.suggested_replenishment_qty" :min="0" controls-position="right" size="small" />
                <span class="unit-tag">{{ alertConfigItem.unit || '-' }}</span>
              </div>
            </div>

            <div class="input-col switch-col">
              <label>预警启用状态</label>
              <div class="switch-wrap">
                <el-switch v-model="alertConfig.enabled" active-color="#008b4b" inactive-color="#dcdfe6" />
              </div>
            </div>
          </div>
          <div v-else-if="alertConfig.id" class="alert-scope-grid">
            <div class="scope-row">
              <span>最低库存&emsp;{{ alertConfig.min_stock == null ? '—' : quantityNumber(alertConfig.min_stock) }}</span>
              <span>安全库存&emsp;{{ alertConfig.safety_stock == null ? '—' : quantityNumber(alertConfig.safety_stock) }}</span>
              <span>最高库存&emsp;{{ alertConfig.max_stock == null ? '—' : quantityNumber(alertConfig.max_stock) }}</span>
              <span>建议补货量&emsp;{{ alertConfig.suggested_replenishment_qty == null ? '—' : quantityNumber(alertConfig.suggested_replenishment_qty) }}</span>
              <span>{{ alertConfig.enabled ? '已启用' : '已停用' }}</span>
            </div>
          </div>
          <span v-else-if="!alertConfigLoading">尚未配置公司默认预警规则</span>
        </div>

        <!-- 4. 预警状态说明 -->
        <div class="alert-card-sec no-border-bottom">
          <h4 class="alert-sec-title">预警状态说明 <small class="sec-help-text">（基于可用库存）</small></h4>
          <div class="alert-rules-bullets">
            <div class="rule-bullet rule-normal"><span class="dot green-dot-v2" /> <strong>正常：</strong>高于安全库存且未超储</div>
            <div class="rule-bullet rule-out"><span class="dot orange-dot-v2" /> <strong>缺货：</strong>可用库存 ≤ 0</div>
            <div class="rule-bullet rule-low"><span class="dot yellow-dot-v2" /> <strong>库存偏低：</strong>0 &lt; 可用库存 ≤ 安全库存</div>
            <div class="rule-bullet rule-over"><span class="dot" /> <strong>库存超高：</strong>可用库存 &gt; 最高库存（如设置）</div>
          </div>
        </div>
      </div>
      <span slot="footer" class="dialog-footer-v2">
        <el-button size="small" @click="alertConfigVisible = false">{{ canConfigureAlert ? '取消' : '关闭' }}</el-button>
        <el-button v-if="canConfigureAlert" size="small" type="success" class="btn-green-submit" :disabled="alertConfigLoading" :loading="alertConfigSaving" @click="saveAlertConfig">保存配置</el-button>
      </span>
    </el-dialog>

    <el-dialog :title="measureEdit.type === 'lot' ? '修改每根长度' : '修改板材尺寸'" :visible.sync="measureEditVisible" width="460px" append-to-body :close-on-click-modal="false">
      <el-form label-width="96px" size="small">
        <el-form-item :label="measureEdit.type === 'lot' ? '批次' : '实物编号'"><span>{{ measureEdit.label }}</span></el-form-item>
        <template v-if="measureEdit.type === 'lot'">
          <el-form-item label="每根长度"><el-input v-model="measureEdit.length_mm" inputmode="decimal"><template slot="append">mm</template></el-input></el-form-item>
          <p class="measure-sub">这一批所有的根都按这个长度算米数；开料领料时也按这个长度。</p>
        </template>
        <template v-else>
          <el-form-item label="长"><el-input v-model="measureEdit.length_mm" inputmode="decimal"><template slot="append">mm</template></el-input></el-form-item>
          <el-form-item label="宽"><el-input v-model="measureEdit.width_mm" inputmode="decimal"><template slot="append">mm</template></el-input></el-form-item>
          <el-form-item label="厚"><el-input v-model="measureEdit.thickness_mm" inputmode="decimal"><template slot="append">mm</template></el-input></el-form-item>
        </template>
        <el-form-item label="修改原因"><el-input v-model="measureEdit.reason" maxlength="200" placeholder="如：入库时量错了" /></el-form-item>
      </el-form>
      <p class="measure-sub">只改尺寸，数量和金额不变。修改会留记录。</p>
      <span slot="footer">
        <el-button size="small" @click="measureEditVisible = false">取消</el-button>
        <el-button size="small" type="success" :loading="measureEditSaving" @click="saveMeasureEdit">保存</el-button>
      </span>
    </el-dialog>

    <el-dialog
      :visible.sync="batchDialogVisible"
      width="min(1180px, 94vw)"
      :show-close="false"
      append-to-body
      custom-class="item-batch-dialog"
      :close-on-click-modal="false"
      @closed="resetBatchDialog"
    >
      <div v-if="selectedBalance" class="detail-modal-shell" v-loading="batchDialogLoading">
        <!-- 左侧固定物料档案栏（方案 3） -->
        <aside class="detail-profile-aside">
          <div class="profile-aside-top">
            <div class="profile-badges">
              <span class="scope-pill">{{ scopeLabel(selectedBalance.management_scope) }}</span>
              <span class="type-caption">{{ itemTypeLabel(selectedBalance.category) }}</span>
            </div>

            <h2 class="profile-item-title">{{ selectedBalance.item_name }}</h2>
            <div class="profile-item-code">{{ selectedBalance.item_code }}</div>
            <div v-if="selectedBalance.spec" class="profile-item-spec">{{ selectedBalance.spec }}</div>

            <div class="profile-stock-card">
              <div class="stock-card-head">
                <span>当前可用库存</span>
                <small>账面 {{ quantityNumber(selectedBalance.quantity_on_hand) }} {{ selectedBalance.unit || '' }}</small>
              </div>
              <div class="stock-hero-num">
                <strong>{{ quantityNumber(selectedBalance.quantity_available) }}</strong>
                <span>{{ selectedBalance.unit || '-' }}</span>
              </div>
              <div v-if="selectedBalance.measure" class="stock-hero-measure">
                <span>{{ selectedBalance.measure.mode === 'length' ? '可用总长度' : '可用总面积' }}：<strong>{{ measureMain(selectedBalance.measure) }}</strong></span>
                <small v-if="measureSub(selectedBalance.measure)">{{ measureSub(selectedBalance.measure) }}</small>
              </div>
              <div class="stock-mini-grid">
                <div>
                  <span>锁定</span>
                  <strong :class="{ 'val-active': Number(selectedBalance.quantity_locked || 0) > 0 }">{{ quantityNumber(selectedBalance.quantity_locked) }}</strong>
                </div>
                <div>
                  <span>不合格</span>
                  <strong :class="{ 'val-warn': Number(selectedBalance.quantity_defective || 0) > 0 }">{{ quantityNumber(selectedBalance.quantity_defective) }}</strong>
                </div>
                <div>
                  <span>待处理</span>
                  <strong :class="{ 'val-warn': Number(selectedBalance.quantity_pending || 0) > 0 }">{{ quantityNumber(selectedBalance.quantity_pending) }}</strong>
                </div>
              </div>
            </div>

            <dl class="profile-meta-dl">
              <div v-if="$can('inventory.amount.view')" class="meta-row">
                <dt>库存价值</dt>
                <dd class="val-strong tabular">¥{{ money(selectedBalance.inventory_value) }}</dd>
              </div>
              <div class="meta-row">
                <dt>在库分布</dt>
                <dd class="tabular">{{ quantityNumber(selectedBalance.batch_count) }} 批 · {{ quantityNumber(selectedBalance.balance_count) }} 条库位余额</dd>
              </div>
              <div class="meta-row">
                <dt>计量单位</dt>
                <dd>{{ selectedBalance.unit || '-' }}</dd>
              </div>
              <div class="meta-row">
                <dt>安全库存</dt>
                <dd class="tabular">{{ selectedBalance.safety_stock === null || selectedBalance.safety_stock === undefined ? '--' : quantityNumber(selectedBalance.safety_stock) }}</dd>
              </div>
              <div class="meta-block">
                <dt>关联产品 / SKU（参考）</dt>
                <dd>{{ detailProductSkuText }}</dd>
              </div>
              <div class="meta-block">
                <dt>最近变动</dt>
                <dd class="muted-meta tabular">{{ dateTime(selectedBalance.last_transaction_at) }}</dd>
              </div>
            </dl>
          </div>

          <button type="button" class="profile-all-tx-btn" @click="openItemTransactionsDialog(selectedBalance)">
            <i class="el-icon-tickets" />
            <span>查看全部库存流水</span>
          </button>
        </aside>

        <!-- 右侧宽屏工作区（方案 3） -->
        <section class="detail-workspace-main">
          <header class="detail-workspace-head">
            <nav class="detail-tabs-nav" aria-label="物料详情标签页">
              <button
                type="button"
               class="detail-tab-btn"
                :class="{ active: detailActiveTab === 'distribution' }"
                @click="detailActiveTab = 'distribution'"
              >
                <span>库存分布</span>
                <span class="tab-count-pill">{{ distPagination.total }}</span>
              </button>
              <button
                type="button"
               class="detail-tab-btn"
                :class="{ active: detailActiveTab === 'batches' }"
                @click="detailActiveTab = 'batches'"
              >
                <span>批次与溯源</span>
                <span class="tab-count-plain">({{ batchPagination.total }})</span>
              </button>
              <button
                v-if="batchProfile && batchProfile.mode === 'sheet'"
                type="button"
               class="detail-tab-btn"
                :class="{ active: detailActiveTab === 'physicals' }"
                @click="detailActiveTab = 'physicals'"
              >
                <span>板材实物</span>
                <span class="tab-count-plain">({{ physicalPagination.total }})</span>
              </button>
              <button
                type="button"
               class="detail-tab-btn"
                :class="{ active: detailActiveTab === 'quality' }"
                @click="detailActiveTab = 'quality'"
              >
                <span>质量记录</span>
                <span class="tab-count-plain">({{ qualityEventPagination.total }})</span>
              </button>
              <button
                type="button"
               class="detail-tab-btn"
                :class="{ active: detailActiveTab === 'recent_tx' }"
                @click="detailActiveTab = 'recent_tx'"
              >
                <span>最近流水</span>
              </button>
            </nav>

            <button type="button" class="detail-close-btn" aria-label="关闭" @click="batchDialogVisible = false">
              <i class="el-icon-close" />
            </button>
          </header>

          <div class="detail-workspace-body">
            <!-- Tab 1: 库存分布（默认首屏直接呈现全部库位与操作按钮） -->
            <div v-show="detailActiveTab === 'distribution'" class="detail-tab-pane" v-loading="distLoading">
              <div class="detail-toolbar-row">
                <div class="detail-pill-filters">
                  <template v-if="batchPagination.total <= 5">
                    <button
                      type="button"
                     class="batch-filter-pill"
                      :class="{ active: !detailBatchFilter }"
                      @click="filterDetailByBatch('')"
                    >全部批次 ({{ batchPagination.total }})</button>
                    <button
                      v-for="batch in batchRows"
                      :key="batch.batch_no"
                      type="button"
                     class="batch-filter-pill tabular"
                      :class="{ active: detailBatchFilter === batch.batch_no }"
                      @click="filterDetailByBatch(batch.batch_no)"
                    >{{ batch.batch_no }}</button>
                  </template>
                  <template v-else>
                    <el-select
                      v-model="detailBatchFilter"
                      size="mini"
                      clearable
                      filterable
                      placeholder="按批次筛选"
                     class="detail-batch-select"
                      @change="filterDetailByBatch"
                    >
                      <el-option v-for="batch in batchRows" :key="batch.batch_no" :label="batch.batch_no" :value="batch.batch_no" />
                    </el-select>
                  </template>
                </div>
                <span class="detail-record-count">共 {{ distPagination.total }} 条库位记录</span>
              </div>

              <el-table :data="distRows" size="mini" class="detail-clean-table" empty-text="当前筛选下暂无库位库存">
                <el-table-column label="批次 / 仓库" min-width="136">
                  <template slot-scope="{ row }">
                    <div class="cell-primary tabular">{{ row.batch_no || '-' }}</div>
                    <div class="cell-secondary">{{ row.warehouse_name || '-' }}</div>
                  </template>
                </el-table-column>
                <el-table-column label="库位" min-width="88">
                  <template slot-scope="{ row }">
                    <span class="loc-pill">{{ row.location_name || '-' }}</span>
                  </template>
                </el-table-column>
                <el-table-column label="可用编号/档案" width="102" align="center">
                  <template slot-scope="{ row }">
                    <span class="tabular muted-meta">{{ Number(row.available_serials_count || 0) }} / {{ Number(row.serials_count || 0) }}</span>
                  </template>
                </el-table-column>
                <el-table-column label="账面" width="66" align="right">
                  <template slot-scope="{ row }"><span class="tabular">{{ quantityNumber(row.quantity_on_hand) }}</span></template>
                </el-table-column>
                <el-table-column label="可用" width="72" align="right">
                  <template slot-scope="{ row }"><span class="avail-pill tabular">{{ quantityNumber(row.quantity_available) }}</span></template>
                </el-table-column>
                <el-table-column label="锁定" width="58" align="right">
                  <template slot-scope="{ row }"><span class="tabular" :class="{ 'muted-meta': Number(row.quantity_locked || 0) === 0 }">{{ quantityNumber(row.quantity_locked) }}</span></template>
                </el-table-column>
                <el-table-column label="待处理" width="62" align="right">
                  <template slot-scope="{ row }"><span class="tabular" :class="Number(row.quantity_pending || 0) > 0 ? 'warn-num' : 'muted-meta'">{{ quantityNumber(row.quantity_pending) }}</span></template>
                </el-table-column>
                <el-table-column label="操作" width="198" align="right">
                  <template slot-scope="{ row }">
                    <div class="detail-row-actions">
                      <el-button v-if="Number(row.serials_count || 0) > 0" size="mini" type="text" class="detail-action-link" @click="openBalanceSerials(row)">查看编号</el-button>
                      <el-button v-if="canAdjustStock" size="mini" type="text" class="detail-action-link" :disabled="Number(row.quantity_on_hand || 0) <= 0" @click="openAdjustmentFromBalance(row)">库存调整</el-button>
                      <el-button v-if="canHandleQuality" size="mini" type="text" class="detail-action-link" :disabled="Number(row.quantity_available || 0) <= 0" @click="openBatchBalanceQuality(row)">质量处理</el-button>
                    </div>
                  </template>
                </el-table-column>
              </el-table>

              <div class="detail-table-footer">
                <span>共 {{ distPagination.total }} 条</span>
                <el-pagination
                  small
                  background
                  layout="sizes, prev, pager, next"
                  :page-sizes="[10, 20, 50]"
                  :current-page.sync="distPagination.page"
                  :page-size.sync="distPagination.per_page"
                  :total="distPagination.total"
                  @current-change="loadDetailDistributions"
                  @size-change="handleDistSizeChange"
                />
              </div>
            </div>

            <!-- Tab 2: 批次与采购溯源（卡片化清爽排版，无“查看处理”冗余按钮） -->
            <div v-show="detailActiveTab === 'batches'" class="detail-tab-pane">
              <div v-if="batchRows.length" class="batch-trace-list">
                <article v-for="batch in batchRows" :key="batch.batch_no" class="batch-trace-card">
                  <div class="trace-card-head">
                    <div class="trace-card-title">
                      <span class="trace-dot" />
                      <strong class="tabular">{{ batch.batch_no || '-' }}</strong>
                      <span class="trace-card-sub">{{ quantityNumber(batch.warehouse_count) }} 仓 · {{ quantityNumber(batch.location_count) }} 库位</span>
                      <span v-if="batch.quality_event_count > 0" class="trace-warn-tag">{{ batch.quality_event_count }} 条处理中质量事件</span>
                    </div>
                    <div class="trace-card-right">
                      <span class="trace-qty-summary tabular">
                        账面 <b>{{ quantityNumber(batch.quantity_on_hand) }}</b> · 可用 <b class="text-green">{{ quantityNumber(batch.quantity_available) }}</b>
                        <template v-if="Number(batch.quantity_locked || 0) > 0"> · 锁定 <b>{{ quantityNumber(batch.quantity_locked) }}</b></template>
                        <template v-if="Number(batch.quantity_pending || 0) > 0"> · 待处理 <b class="warn-num">{{ quantityNumber(batch.quantity_pending) }}</b></template>
                      </span>
                      <el-button size="mini" type="text" class="detail-action-link" @click="filterDetailByBatch(batch.batch_no)">查看库位 ›</el-button>
                    </div>
                  </div>

                  <div v-if="batch.measure" class="trace-measure-bar">
                    <span>{{ batchProfile && batchProfile.mode === 'length' ? '批次总长度' : '批次可用面积' }}：<strong class="measure-strong">{{ measureMain(batch.measure) }}</strong></span>
                    <span v-if="batch.measure.mode === 'sheet' && measureSub(batch.measure)" class="measure-sub">{{ measureSub(batch.measure) }}</span>
                    <span v-if="batch.measure.per_unit_m" class="muted-meta">{{ batch.measure.material_form === 'REMNANT' ? '余料 · ' : '' }}每{{ selectedBalance.unit || '根' }} {{ meters(batch.measure.per_unit_m) }}</span>
                    <el-button v-if="batch.measure.length_editable && $can('inventory.physical.manage')" size="mini" type="text" class="detail-action-link" @click="openLotLengthEdit(batch)">修改每根长度</el-button>
                  </div>

                  <dl class="trace-source-grid">
                    <div><dt>采购到货单</dt><dd class="tabular">{{ (batch.source && batch.source.receipt_no) || '--' }}</dd></div>
                    <div><dt>采购订单</dt><dd class="tabular">{{ (batch.source && batch.source.purchase_order_no) || '--' }}</dd></div>
                    <div><dt>供应商</dt><dd>{{ (batch.source && batch.source.supplier_name) || '--' }}</dd></div>
                    <div><dt>到货日期</dt><dd class="tabular">{{ (batch.source && batch.source.receipt_date) || '--' }}</dd></div>
                    <div><dt>最近变动</dt><dd class="tabular">{{ dateTime(batch.last_transaction_at) }}</dd></div>
                  </dl>
                </article>
              </div>
              <el-empty v-else description="当前物料暂无在库批次记录" :image-size="60" />

              <div v-if="batchPagination.total > 0" class="detail-table-footer">
                <span>共 {{ batchPagination.total }} 批</span>
                <el-pagination
                  small
                  background
                  layout="sizes, prev, pager, next"
                  :page-sizes="[10, 20, 50]"
                  :current-page.sync="batchPagination.page"
                  :page-size.sync="batchPagination.per_page"
                  :total="batchPagination.total"
                  @current-change="loadBatchRows"
                  @size-change="handleBatchSizeChange"
                />
              </div>
            </div>

            <!-- Tab 3: 板材实物（仅板材物料显示） -->
            <div v-if="batchProfile && batchProfile.mode === 'sheet'" v-show="detailActiveTab === 'physicals'" class="detail-tab-pane" v-loading="physicalLoading">
              <div class="detail-toolbar-row">
                <div class="detail-pill-filters">
                  <label class="inline-filter-label">批次
                    <el-select v-model="physicalBatchFilter" size="mini" placeholder="选择批次" class="detail-batch-select" @change="handlePhysicalBatchChange">
                      <el-option v-for="batch in batchRows" :key="batch.batch_no" :label="batch.batch_no" :value="batch.batch_no" />
                    </el-select>
                  </label>
                </div>
                <el-button size="mini" icon="el-icon-printer" :disabled="!selectedLabelPhysicals.length" @click="openInventoryLabelPrint('physical')">打印标签</el-button>
              </div>

              <el-table ref="physicalLabelTable" :data="batchPhysicals" row-key="id" size="mini" class="detail-clean-table warehouse-label-source" empty-text="当前批次没有在库的板材实物" @selection-change="selectedLabelPhysicals = $event">
                <el-table-column type="selection" width="44" :reserve-selection="true" />
                <el-table-column prop="physical_no" label="实物编号" min-width="136" />
                <el-table-column label="长 × 宽 × 厚（mm）" min-width="156">
                  <template slot-scope="{ row }">
                    <span class="measure-strong">{{ physicalSize(row) }}</span>
                    <div v-if="row.material_form === 'REMNANT'" class="measure-sub">余料</div>
                  </template>
                </el-table-column>
                <el-table-column label="面积" width="96" align="right"><template slot-scope="{ row }"><span class="tabular">{{ quantityNumber(row.area_m2) }} m²</span></template></el-table-column>
                <el-table-column label="位置" min-width="130"><template slot-scope="{ row }">{{ row.warehouse_name }} / {{ row.location_name }}</template></el-table-column>
                <el-table-column label="操作" width="84" align="right">
                  <template slot-scope="{ row }">
                    <el-button v-if="row.editable && $can('inventory.physical.manage')" size="mini" type="text" class="detail-action-link" @click="openPhysicalEdit(row)">改尺寸</el-button>
                  </template>
                </el-table-column>
              </el-table>

              <div class="detail-table-footer">
                <span>共 {{ physicalPagination.total }} 条</span>
                <el-pagination
                  small
                  background
                  layout="sizes, prev, pager, next"
                  :page-sizes="[10, 20, 50, 100]"
                  :current-page.sync="physicalPagination.page"
                  :page-size.sync="physicalPagination.per_page"
                  :total="physicalPagination.total"
                  @current-change="loadBatchPhysicals"
                  @size-change="handlePhysicalSizeChange"
                />
              </div>
            </div>

            <!-- Tab 4: 质量记录（彻底删除底部重复“质量处理（退供应商/换货）”区域） -->
            <div v-show="detailActiveTab === 'quality'" class="detail-tab-pane" v-loading="qualityEventLoading">
              <div class="detail-toolbar-row">
                <div class="detail-pill-filters">
                  <el-select
                    v-model="qualityBatchFilter"
                    size="mini"
                    clearable
                    filterable
                    placeholder="全部批次质量记录"
                   class="detail-batch-select"
                    @change="handleQualityBatchChange"
                  >
                    <el-option v-for="batch in batchRows" :key="batch.batch_no" :label="batch.batch_no" :value="batch.batch_no" />
                  </el-select>
                </div>
                <span v-if="canHandleQuality" class="detail-record-count">如需发起质量处理，请在「库存分布」对应库位行操作</span>
              </div>

              <el-table :data="qualityEventRows" size="mini" class="detail-clean-table" empty-text="当前物料暂无质量处理记录">
                <el-table-column label="处理单号 / 问题分类" min-width="140">
                  <template slot-scope="{ row }">
                    <div>{{ row.event_no }}</div>
                    <div class="balance-sub">{{ qualityLabel(qualityCategories, row.issue_category) }}</div>
                  </template>
                </el-table-column>
                <el-table-column prop="batch_no" label="批次号" min-width="140" />
                <el-table-column label="方式 / 责任方" width="104">
                  <template slot-scope="{ row }">
                    <span class="warn-pill">{{ qualityHandlingText(row.handling_method) }}</span>
                    <div class="balance-sub">{{ qualityLabel(qualityParties, row.responsible_party) }}</div>
                  </template>
                </el-table-column>
                <el-table-column label="数量" width="60" align="right"><template slot-scope="{ row }"><span class="tabular">{{ quantityNumber(row.issue_qty) }}</span></template></el-table-column>
                <el-table-column label="状态" width="78"><template slot-scope="{ row }">{{ qualityStatusText(row.event_status) }}</template></el-table-column>
                <el-table-column label="处理时间" width="112"><template slot-scope="{ row }"><span class="tabular muted-meta">{{ dateTime(row.created_at) }}</span></template></el-table-column>
                <el-table-column label="关联单证" min-width="152" align="right">
                  <template slot-scope="{ row }">
                    <el-button v-if="row.business_doc_id" size="mini" type="text" class="detail-action-link quality-document" @click="viewQualityBusinessDocument(row)">{{ row.business_doc_no || '查看处理单' }}</el-button>
                    <span v-else class="muted-meta">--</span>
                  </template>
                </el-table-column>
              </el-table>

              <div class="detail-table-footer">
                <span>共 {{ qualityEventPagination.total }} 条</span>
                <el-pagination
                  small
                  background
                  layout="sizes, prev, pager, next"
                  :page-sizes="[10, 20, 50]"
                  :current-page.sync="qualityEventPagination.page"
                  :page-size.sync="qualityEventPagination.per_page"
                  :total="qualityEventPagination.total"
                  @current-change="loadDetailQualityEvents"
                  @size-change="handleQualityEventSizeChange"
                />
              </div>
            </div>

            <!-- Tab 5: 最近流水（近 10 条） -->
            <div v-show="detailActiveTab === 'recent_tx'" class="detail-tab-pane" v-loading="recentTxLoading">
              <el-alert v-if="!$can('inventory.transaction.view')" title="当前账号暂无查看库存流水的权限，请联系管理员授权“库存流水查看”后再试。" type="info" :closable="false" show-icon />
              <template v-else>
                <el-table :data="balanceRecentTransactions" size="mini" class="detail-clean-table" empty-text="当前物料暂无库存流水">
                  <el-table-column label="变动时间" width="112"><template slot-scope="{ row }"><span class="tabular muted-meta">{{ dateTime(row.posted_at) }}</span></template></el-table-column>
                  <el-table-column label="事务类型" min-width="112">
                    <template slot-scope="{ row }"><span class="loc-pill">{{ row.transaction_type_text || (row.change_qty >= 0 ? '采购入库' : '库存变动') }}</span></template>
                  </el-table-column>
                  <el-table-column label="批次 / 库位" min-width="165">
                    <template slot-scope="{ row }">
                      <div class="cell-primary tabular">{{ row.batch_no || '-' }}</div>
                      <div class="cell-secondary">{{ row.warehouse_name || '-' }} / {{ row.location_name || '-' }}</div>
                    </template>
                  </el-table-column>
                  <el-table-column label="变动" width="96" align="right">
                    <template slot-scope="{ row }">
                      <strong class="tabular" :class="row.change_qty >= 0 ? 'text-green' : 'delta-out'">{{ row.change_qty > 0 ? '+' : '' }}{{ quantityNumber(row.change_qty) }}</strong>
                      <div v-if="row.change_length_m !== null" class="measure-strong tabular">{{ signedMeters(row.change_length_m) }}</div>
                    </template>
                  </el-table-column>
                  <el-table-column label="结存" width="82" align="right">
                    <template slot-scope="{ row }"><span class="tabular">{{ quantityNumber(row.balance_qty) }}</span></template>
                  </el-table-column>
                  <el-table-column label="来源单号" min-width="118"><template slot-scope="{ row }"><span class="tabular">{{ row.source_no || '-' }}</span></template></el-table-column>
                  <el-table-column prop="posted_by_name" label="经办人" width="84" />
                </el-table>
                <div class="detail-tx-more">
                  <el-button size="small" type="success" plain @click="openItemTransactionsDialog(selectedBalance)">查看全部库存流水</el-button>
                </div>
              </template>
            </div>
          </div>

          <footer class="detail-workspace-footer">
            <span>左栏固定物料档案与可用库存，右侧按场景切换查看库位分布、批次溯源与质量记录</span>
            <el-button size="small" @click="batchDialogVisible = false">关闭</el-button>
          </footer>
        </section>
      </div>
    </el-dialog>

    <el-dialog
      title="物料库存流水"
      :visible.sync="itemTxDialogVisible"
      width="min(1240px, 94vw)"
      top="5vh"
      append-to-body
      custom-class="item-tx-dialog"
      :close-on-click-modal="false"
      @closed="resetItemTxDialog"
    >
      <div v-if="itemTxTarget" class="item-tx-dialog-body">
        <div class="item-tx-summary">
          <div><span>物料编码</span><strong>{{ itemTxTarget.item_code }}</strong></div>
          <div><span>物料名称</span><strong>{{ itemTxTarget.item_name }}{{ itemTxTarget.spec ? '（' + itemTxTarget.spec + '）' : '' }}</strong></div>
          <div><span>单位</span><strong>{{ itemTxTarget.unit || '-' }}</strong></div>
          <div><span>当前账面</span><strong>{{ quantityNumber(itemTxTarget.quantity_on_hand) }}</strong></div>
          <div><span>当前可用</span><strong class="text-green">{{ quantityNumber(itemTxTarget.quantity_available) }}</strong></div>
        </div>

        <section class="filter-panel item-tx-filter">
          <label>事务类型
            <el-select v-model="itemTxQuery.type" size="small" clearable placeholder="全部">
              <el-option label="采购到货入库" value="purchase_receipt_posting" />
              <el-option label="不合格品转合格补入库" value="purchase_receipt_quality_release" />
              <el-option label="采购成本补差" value="purchase_receipt_cost_adjustment" />
              <el-option label="手工库存调整" value="manual_adjustment" />
              <el-option label="库存调拨" value="inventory_transfer" />
            </el-select>
          </label>
          <label>来源单号<el-input v-model="itemTxQuery.sourceNo" size="small" clearable placeholder="请输入来源单号" /></label>
          <label>仓库<paged-record-select v-model="itemTxQuery.warehouse" entity="warehouses" title="选择仓库" placeholder="全部" @change="itemTxQuery.location = ''" /></label>
          <label>库位<paged-record-select v-model="itemTxQuery.location" entity="locations" :params="{ warehouse_id: itemTxQuery.warehouse || undefined }" title="选择库位" placeholder="全部" /></label>
          <label>批次号<el-input v-model="itemTxQuery.batch" size="small" clearable placeholder="请输入批次号" /></label>
          <label>过账日期<el-date-picker v-model="itemTxQuery.dateRange" type="daterange" size="small" range-separator="至" start-placeholder="开始日期" end-placeholder="结束日期" value-format="yyyy-MM-dd" /></label>
          <el-button size="small" type="success" class="btn-green-search" @click="searchItemTransactions">查询</el-button>
          <el-button size="small" @click="resetItemTxQuery">重置</el-button>
        </section>

        <el-table v-loading="itemTxLoading" :data="itemTxRows" size="mini" border max-height="440" empty-text="当前物料暂无匹配的库存流水">
          <el-table-column prop="tx_no" label="流水号" min-width="132" show-overflow-tooltip />
          <el-table-column prop="transaction_type_text" label="事务类型" min-width="116" show-overflow-tooltip />
          <el-table-column prop="source_no" label="来源单号" min-width="124" show-overflow-tooltip />
          <el-table-column prop="warehouse_name" label="仓库" min-width="96" show-overflow-tooltip />
          <el-table-column prop="location_name" label="库位" min-width="88" show-overflow-tooltip />
          <el-table-column prop="batch_no" label="批次号" min-width="112" show-overflow-tooltip />
          <el-table-column prop="change_qty" label="变动" width="108" align="right">
            <template slot-scope="{ row }"><span :class="row.change_qty >= 0 ? 'green-text' : 'red-text'">{{ row.change_qty > 0 ? '+' : '' }}{{ row.change_qty }}</span><div v-if="row.change_length_m !== null" class="measure-strong">{{ signedMeters(row.change_length_m) }}</div></template>
          </el-table-column>
          <el-table-column label="库位结存" width="108" align="right">
            <template slot-scope="{ row }">{{ row.balance_qty }}<div v-if="row.balance_after_length_m !== null" class="measure-strong">{{ meters(row.balance_after_length_m) }}</div></template>
          </el-table-column>
          <el-table-column prop="unit" label="单位" width="60" align="center" />
          <el-table-column v-if="$can('inventory.amount.view')" label="金额" min-width="96" align="right"><template slot-scope="{ row }">¥{{ money(row.cost_amount) }}</template></el-table-column>
          <el-table-column prop="posted_by_name" label="经办人" width="90" show-overflow-tooltip />
          <el-table-column label="状态" width="82"><template slot-scope="{ row }"><el-tag size="mini" type="success">{{ row.posting_status_text }}</el-tag></template></el-table-column>
          <el-table-column prop="posted_at" label="过账时间" min-width="136" show-overflow-tooltip />
        </el-table>
        <div class="table-footer">
          <span class="footer-count">共 {{ itemTxPagination.total }} 条</span>
          <el-pagination small layout="sizes, prev, pager, next, jumper" :page-sizes="[10, 20, 50, 100]" :current-page.sync="itemTxPagination.page" :page-size.sync="itemTxPagination.per_page" :total="itemTxPagination.total" @current-change="loadItemTransactions" @size-change="handleItemTxSizeChange" />
        </div>
      </div>
      <span slot="footer"><el-button size="small" @click="itemTxDialogVisible = false">关闭</el-button></span>
    </el-dialog>

    <el-dialog
      title="库位设备编号 / 序列号"
      :visible.sync="serialDialogVisible"
      width="min(760px, 92vw)"
      append-to-body
      custom-class="inventory-serial-dialog"
      @close="clearSerialLabelContext"
    >
      <div v-if="serialDialogBalance" class="inventory-serial-dialog-body">
        <div class="serial-locator-summary">
          <div><span>物料</span><strong>{{ serialDialogBalance.item_code }} / {{ serialDialogBalance.item_name }}</strong></div>
          <div><span>批次</span><strong>{{ serialDialogBalance.batch_no || '-' }}</strong></div>
          <div><span>仓库</span><strong>{{ serialDialogBalance.warehouse_name || '-' }}</strong></div>
          <div><span>库位</span><strong>{{ serialDialogBalance.location_name || '-' }}</strong></div>
        </div>
        <div class="inventory-label-toolbar"><el-input v-model="serialKeyword" size="small" clearable prefix-icon="el-icon-search" placeholder="输入设备编号 / 序列号查询" @keyup.enter.native="searchBalanceSerials" @clear="searchBalanceSerials" /><el-button size="small" icon="el-icon-printer" :disabled="!selectedLabelSerials.length" @click="openInventoryLabelPrint('serial')">打印标签</el-button></div>
        <el-table ref="serialLabelTable" v-loading="serialDialogLoading" :data="serialRows" row-key="id" size="mini" border max-height="430" class="warehouse-label-source" empty-text="当前库位没有匹配编号" @selection-change="selectedLabelSerials = $event">
          <el-table-column type="selection" width="45" :reserve-selection="true" />
          <el-table-column type="index" label="#" width="48" />
          <el-table-column prop="serial_no" label="设备编号 / 序列号" min-width="210" />
          <el-table-column label="状态" width="96"><template slot-scope="{row}">{{ serialStatusText(row.serial_status) }}</template></el-table-column>
          <el-table-column label="到货登记" width="150"><template slot-scope="{row}">{{ dateTime(row.received_at || row.registered_at) }}</template></el-table-column>
          <el-table-column label="库存过账" width="150"><template slot-scope="{row}">{{ dateTime(row.posted_at) }}</template></el-table-column>
        </el-table>
        <el-pagination class="serial-pagination" small layout="total, sizes, prev, pager, next" :page-sizes="[10,20,50,100]" :current-page.sync="serialPagination.page" :page-size.sync="serialPagination.per_page" :total="serialPagination.total" @current-change="loadBalanceSerials" @size-change="handleSerialSizeChange" />
      </div>
      <span slot="footer"><el-button size="small" @click="serialDialogVisible=false">关闭</el-button></span>
    </el-dialog>
    <el-dialog
      :visible.sync="qualityDrawerVisible"
      width="min(620px, calc(100vw - 32px))"
      top="5vh"
      append-to-body
      custom-class="quality-dialog"
      :close-on-click-modal="false"
    >
      <div slot="title" class="quality-dialog-title">
        <h3>库存质量处理</h3>
        <small>定位实物、冻结库存并生成正式处理单</small>
      </div>
      <div class="quality-dialog-body">
        <el-alert title="入库后发现的质量问题从这里发起。创建后对应数量立即转为待处理，不再参与销售履约或领料。" type="warning" :closable="false" show-icon />

        <section class="quality-card">
          <h4><b>1</b> 实物定位</h4>
          <dl class="quality-locator">
            <dt>物料</dt><dd>{{ qualityForm.item_code }} / {{ qualityForm.item_name }}</dd>
            <dt>仓库 / 库位</dt><dd>{{ qualityForm.warehouse_name }} / {{ qualityForm.location_name }}</dd>
            <dt>批次号</dt><dd>{{ qualityForm.batch_no || '-' }}</dd>
            <dt>当前可用</dt><dd class="green-text">{{ qualityForm.current_available }} {{ qualityForm.unit_name }}</dd>
          </dl>
          <label class="quality-field">设备编号 / 序列号（优先定位单件实物）
            <el-select v-model="qualityForm.serial_no" class="full-control" size="small" clearable filterable
              :disabled="qualitySerials.length === 0"
              :placeholder="qualitySerialPlaceholder">
              <el-option v-for="serial in qualitySerials" :key="serial.id" :label="serial.serial_no" :value="serial.serial_no" />
            </el-select>
            <small :class="{ 'orange-text': qualityForm.serial_tracking_mode !== 'none' && qualitySerials.length === 0 }">{{ qualitySerialHint }}</small>
          </label>
        </section>

        <section class="quality-card">
          <h4><b>2</b> 来源追溯</h4>
          <dl class="quality-locator">
            <dt>采购到货单</dt><dd>{{ qualitySource.receipt_no || '未找到采购来源' }}</dd>
            <dt>采购订单</dt><dd>{{ qualitySource.purchase_order_no || '-' }}</dd>
            <dt>供应商</dt><dd>{{ qualitySource.supplier_name || '-' }}</dd>
          </dl>
          <el-alert v-if="qualityContextReady && !qualitySource.receipt_no" title="当前批次没有可追溯的采购入库来源，无法发起退供应商或换货。" type="info" :closable="false" show-icon />
        </section>

        <section v-if="qualityEvents.length" class="quality-card active-quality-card">
          <h4><b>!</b> 当前处理中质量事件</h4>
          <article v-for="event in qualityEvents" :key="event.id" class="quality-event-row">
            <div>
              <strong>{{ event.event_no }}</strong>
              <span>{{ qualityHandlingText(event.handling_method) }} · {{ qualityStatusText(event.event_status) }}</span>
              <small>问题分类：{{ qualityLabel(qualityCategories, event.issue_category) }}&emsp;责任方：{{ qualityLabel(qualityParties, event.responsible_party) }}</small>
              <small>处理单：{{ event.business_doc_no }}&emsp;数量：{{ Number(event.issue_qty) }} {{ event.unit_name_snapshot }}</small>
            </div>
            <div class="quality-event-actions">
              <span class="readonly-text">请在对应采购退回/换货单中继续处理</span>
            </div>
          </article>
        </section>

        <section class="quality-card">
          <h4><b>3</b> 问题与处理</h4>
          <div class="quality-form-grid">
            <label>问题数量 <em>*</em>
              <el-input-number v-model="qualityForm.issue_qty" class="full-control" size="small" :min="0.00000001" :max="qualityForm.serial_no ? 1 : qualityForm.current_available" :precision="4" controls-position="right" />
            </label>
            <label>问题类别 <em>*</em>
              <el-select v-model="qualityForm.issue_category" class="full-control" size="small" placeholder="请选择问题类别" :disabled="!qualityContextReady">
                <el-option v-for="row in enabledQualityCategories" :key="row.code" :value="row.code" :label="row.label" />
              </el-select>
            </label>
            <label class="span-two">问题描述 <em>*</em>
              <el-input v-model.trim="qualityForm.issue_description" class="full-control" type="textarea" :rows="3" maxlength="1000" show-word-limit placeholder="请描述故障现象、发现时间和检查结果" />
            </label>
            <label>处理方式 <em>*</em>
              <el-select v-model="qualityForm.handling_method" class="full-control" size="small" placeholder="请选择实际处理方式" :disabled="!qualityContextReady">
                <el-option label="退供应商" value="return_supplier" />
                <el-option label="换货" value="exchange" :disabled="!!exchangeBlockReason" />
              </el-select>
            </label>
            <label>责任方 <em>*</em>
              <el-select v-model="qualityForm.responsible_party" class="full-control" size="small" placeholder="请选择责任方" :disabled="!qualityContextReady">
                <el-option v-for="row in enabledQualityParties" :key="row.code" :value="row.code" :label="row.label" />
              </el-select>
            </label>
          </div>
          <el-alert v-if="exchangeBlockReason" class="rule-alert" :title="exchangeBlockReason" type="warning" :closable="false" show-icon />
          <div v-else class="quality-action-note">
            <strong>{{ qualityMethodTitle }}</strong>
            <span>{{ qualityMethodDescription }}</span>
          </div>
        </section>
      </div>
      <span slot="footer">
        <el-button size="small" @click="qualityDrawerVisible = false">取消</el-button>
        <el-button v-if="canHandleQuality" size="small" type="success" :loading="qualitySaving" :disabled="!qualityContextReady" @click="submitQualityEvent">创建质量事件</el-button>
      </span>
    </el-dialog>
    <warehouse-label-print-dialog :visible.sync="labelPrintVisible" :labels="printLabels" />
  </div>
</template>

<script>
import inventoryViewHelpers from './inventoryViewHelpers'
import PagedRecordSelect from '@/components/common/PagedRecordSelect.vue'
import StocktakeFreezeAlert from '@/components/common/StocktakeFreezeAlert.vue'
import WarehouseLabelPrintDialog from '@/components/common/WarehouseLabelPrintDialog.vue'
import { createWarehouseLabel } from '@/utils/warehouseLabels'
import { listInventoryBalances, listInventoryItemBatches, listInventoryBalanceSerials, listInventoryTransactions, getInventoryDictionaries, getInventoryQualityContext, listInventoryQualityEvents, createInventoryQualityEvent, getInventoryAlertPolicy, activateInventoryAlertPolicy, disableInventoryAlertPolicy, listInventoryItemPhysicals, updatePhysicalDimensions, updateMaterialLotLength } from '@/api/erp/inventory'

const emptyBalanceQuery = () => ({ management_scope: '', keyword: '', warehouse: '', location: '', batch: '', status: '', has_exception: '' })

export default {
  name: 'InventoryBalancesView',
  components: { PagedRecordSelect, StocktakeFreezeAlert, WarehouseLabelPrintDialog },
  props: {
    pageRoute: { type: Object, required: true }
  },
  data() {
    return {
      stocktakeFreezes: { data: [], total: 0, current_page: 1, overdue: false },
      balanceQuery: emptyBalanceQuery(),
      appliedBalanceQuery: emptyBalanceQuery(),
      lastBalanceQuery: null,
      transitRows: [],
      balanceRequestSeq: 0,
      balancePagination: { page: 1, per_page: 10, total: 0 },
      selectedBalance: null,
      detailActiveTab: 'distribution',
      detailBatchFilter: '',
      distRows: [],
      distLoading: false,
      distRequestSeq: 0,
      distPagination: { page: 1, per_page: 10, total: 0 },
      qualityEventRows: [],
      qualityEventLoading: false,
      qualityEventRequestSeq: 0,
      qualityEventPagination: { page: 1, per_page: 10, total: 0 },
      qualityBatchFilter: '',
      physicalBatchFilter: '',
      recentTxLoading: false,
      recentTxRequestVersion: 0,
      balanceRecentTransactions: [],
      itemTxDialogVisible: false,
      itemTxLoading: false,
      itemTxTarget: null,
      itemTxRows: [],
      itemTxRequestSeq: 0,
      itemTxQuery: { type: '', sourceNo: '', warehouse: '', location: '', batch: '', dateRange: [] },
      itemTxPagination: { page: 1, per_page: 10, total: 0 },
      alertConfigVisible: false,
      alertConfigLoading: false,
      alertConfigSaving: false,
      alertConfigItem: null,
      alertConfig: this.defaultAlertConfig(),
      batchDialogVisible: false,
      batchDialogLoading: false,
      batchRequestSeq: 0,
      batchRows: [],
      batchPagination: { page: 1, per_page: 10, total: 0 },
      batchProfile: null,
      batchPhysicals: [],
      physicalPagination: { page: 1, per_page: 10, total: 0 },
      physicalRequestVersion: 0,
      selectedLabelPhysicals: [],
      selectedLabelSerials: [],
      labelPrintVisible: false,
      printLabels: [],
      physicalLoading: false,
      measureEditVisible: false,
      measureEditSaving: false,
      measureEdit: { type: 'physical', id: null, label: '', length_mm: '', width_mm: '', thickness_mm: '', reason: '', expected_version: null },
      serialDialogVisible: false,
      serialDialogBalance: null,
      serialKeyword: '',
      serialDialogLoading: false,
      serialRequestVersion: 0,
      serialRows: [],
      serialPagination: { page: 1, per_page: 10, total: 0 },
      qualityDrawerVisible: false,
      qualitySaving: false,
      qualityContextReady: false,
      qualityCategories: [],
      qualityParties: [],
      qualityDictionarySeq: 0,
      exchangeBlockReason: '',
      qualitySource: {},
      qualitySerials: [],
      qualityEvents: [],
      qualityForm: this.defaultQualityForm(),
      balanceRows: [],
      balanceStats: { item_count: 0, stock_item_count: 0, batch_count: 0, quality_item_count: 0, inventory_value: 0 },
      balanceLoading: false
    }
  },
  computed: {
    canHandleQuality() { return this.$can('inventory.quality.handle') },
    enabledQualityCategories() { return this.qualityCategories.filter(row => row.enabled) },
    enabledQualityParties() { return this.qualityParties.filter(row => row.enabled) },
    canAdjustStock() { return this.$can('inventory.adjustment.view') && this.$can('inventory.adjustment.create') },
    canViewAlert() { return this.$can('inventory.alert.view') },
    canConfigureAlert() { return this.canViewAlert && this.$can('inventory.alert.configure') },
    showingTransit() { return this.balanceQuery.status === 'in_transit' },
    transitQuantityText() { return (this.balanceStats.in_transit_quantity_by_unit || []).map(row => `${this.quantityNumber(row.quantity)} ${row.unit_name}`).join(' / ') || '0' },
    filteredBalanceRows() {
      return this.balanceRows
    },
    alertStockTime() {
      return this.selectedBalance ? this.dateTime(this.selectedBalance.last_transaction_at) : '-'
    },
    detailProductSkuText() {
      if (!this.selectedBalance) return '--'
      const parts = [this.selectedBalance.product_code, this.selectedBalance.sku_code].filter(Boolean)
      return parts.length ? parts.join(' / ') : '--'
    },
    qualityMethodTitle() {
      return ({ return_supplier: '冻结后转采购退回处理', exchange: '冻结后转采购换货处理' })[this.qualityForm.handling_method] || '请选择实际处理方式'
    },
    qualityMethodDescription() {
      return ({ return_supplier: '只处理已入库库存，并引用该批次采购来源；未入库不合格品仍在采购到货环节处理。', exchange: '问题实物保持冻结，后续对接正式采购换货单，跟踪原品退回和替换品到货。' })[this.qualityForm.handling_method] || '已入库库存不适用让步接收；返修、报废暂不开放。'
    },
    qualitySerialPlaceholder() {
      if (this.qualityForm.serial_tracking_mode === 'none') return '该物料无需序列号，按批次处理'
      if (!this.qualitySerials.length) return '当前批次没有可用序列号'
      return '请选择或搜索设备编号 / 序列号'
    },
    qualitySerialHint() {
      if (this.qualityForm.serial_tracking_mode === 'none') return '该物料的序列号策略为“无需编号”，本次按批次和数量定位。'
      if (!this.qualitySerials.length) return '当前批次没有可用编号；请先核对到货入库时的编号登记，不能凭空补录。'
      return '已加载当前库位、当前批次的 ' + this.qualitySerials.length + ' 个可用编号。'
    },
    alertThresholdValid() {
      const form = this.alertConfig
      const required = [form.min_stock, form.safety_stock, form.suggested_replenishment_qty]
        .every(value => value !== null && value !== '' && Number(value) >= 0)
      const maxEmpty = form.max_stock == null || form.max_stock === ''
      return required && Number(form.min_stock) <= Number(form.safety_stock) && (maxEmpty || Number(form.safety_stock) <= Number(form.max_stock))
    }
  },
  watch: {
    'pageRoute.fullPath': { immediate: true, handler() { this.loadBalances() } }
  },
  beforeDestroy() {
    ++this.balanceRequestSeq
    ++this.distRequestSeq
    ++this.qualityEventRequestSeq
    ++this.qualityDictionarySeq
    ++this.recentTxRequestVersion
    ++this.itemTxRequestSeq
    ++this.batchRequestSeq
    ++this.physicalRequestVersion
    ++this.serialRequestVersion
  },
  methods: {
    ...inventoryViewHelpers,
    async loadFreezePage(page) {
      try { await this.loadBalances(page) } catch (error) { this.$message.error(error.userMessage || '盘点状态加载失败') }
    },
    async loadBalances(freezePage = 1) {
      const seq = ++this.balanceRequestSeq
      // 输入框可继续编辑，分布和批次只跟随本次实际查询；失败时仍沿用旧行的条件。
      this.appliedBalanceQuery = { ...this.balanceQuery }
      this.balanceLoading = true
      try {
        const res = await listInventoryBalances({ ...this.balanceParams(), freeze_page: freezePage })
        if (seq !== this.balanceRequestSeq) return
        this.transitRows = this.showingTransit ? res.data.data || [] : []
        this.balanceRows = this.showingTransit ? [] : (res.data.data || []).map(this.mapBalance)
        this.lastBalanceQuery = this.appliedBalanceQuery
        this.balanceStats = res.data.stats || this.balanceStats
        this.stocktakeFreezes = res.data.stocktake_freezes || { data: [], total: 0, current_page: 1, overdue: false }
        this.applyPagination(this.balancePagination, res.data)
        if (this.selectedBalance) {
          const matched = this.balanceRows.find(r => Number(r.item_id) === Number(this.selectedBalance.item_id))
          if (matched) this.selectedBalance = matched
          else if (!this.batchDialogVisible) this.selectedBalance = null
        }
      } catch (error) {
        if (seq === this.balanceRequestSeq) {
          this.appliedBalanceQuery = this.lastBalanceQuery || emptyBalanceQuery()
          this.$message.error(error.userMessage || '列表加载失败，请重试。')
        }
      } finally {
        if (seq === this.balanceRequestSeq) this.balanceLoading = false
      }
    },
    async loadDetailDistributions() {
      if (!this.selectedBalance) return
      const seq = ++this.distRequestSeq
      this.distLoading = true
      try {
        const res = await listInventoryBalances({
          item_id: this.selectedBalance.item_id,
          batch_no: this.detailBatchFilter || this.appliedBalanceQuery.batch || undefined,
          exact_batch: this.detailBatchFilter ? 1 : undefined,
          warehouse_id: this.appliedBalanceQuery.warehouse || undefined,
          location_id: this.appliedBalanceQuery.location || undefined,
          inventory_status: this.appliedBalanceQuery.status && this.appliedBalanceQuery.status !== 'in_transit' ? this.appliedBalanceQuery.status : undefined,
          management_scope: this.appliedBalanceQuery.management_scope || undefined,
          page: this.distPagination.page,
          per_page: this.distPagination.per_page
        })
        if (seq !== this.distRequestSeq) return
        this.distRows = (res.data.data || []).map(row => ({
          ...this.mapBalance(row),
          serials_count: Number(row.serials_count || 0),
          available_serials_count: Number(row.available_serials_count || 0)
        }))
        this.applyPagination(this.distPagination, res.data)
      } catch (error) {
        if (seq === this.distRequestSeq) this.$message.error(error.userMessage || '库位分布加载失败')
      } finally {
        if (seq === this.distRequestSeq) this.distLoading = false
      }
    },
    async loadDetailQualityEvents() {
      if (!this.selectedBalance) return
      const seq = ++this.qualityEventRequestSeq
      this.qualityEventLoading = true
      try {
        const res = await listInventoryQualityEvents({
          item_id: this.selectedBalance.item_id,
          batch_no: this.qualityBatchFilter || undefined,
          page: this.qualityEventPagination.page,
          per_page: this.qualityEventPagination.per_page
        })
        if (seq !== this.qualityEventRequestSeq) return
        this.qualityEventRows = res.data.data || []
        this.applyPagination(this.qualityEventPagination, res.data)
      } catch (error) {
        if (seq === this.qualityEventRequestSeq) this.$message.error(error.userMessage || '质量处理记录加载失败')
      } finally {
        if (seq === this.qualityEventRequestSeq) this.qualityEventLoading = false
      }
    },
    async loadBatchRows() {
      if (!this.selectedBalance) return
      const seq = ++this.batchRequestSeq
      this.batchDialogLoading = true
      try {
        const res = await listInventoryItemBatches(this.selectedBalance.item_id, {
          page: this.batchPagination.page,
          per_page: this.batchPagination.per_page,
          warehouse_id: this.appliedBalanceQuery.warehouse,
          location_id: this.appliedBalanceQuery.location,
          batch_no: this.appliedBalanceQuery.batch,
          inventory_status: this.appliedBalanceQuery.status,
          management_scope: this.appliedBalanceQuery.management_scope || undefined
        })
        if (seq !== this.batchRequestSeq) return
        this.batchRows = (res.data.data || []).map(row => ({
          ...row,
          quantity_on_hand: Number(row.quantity_on_hand || 0),
          quantity_available: Number(row.quantity_available || 0),
          quantity_locked: Number(row.quantity_locked || 0),
          quantity_pending: Number(row.quantity_pending || 0),
          inventory_value: row.inventory_value == null ? null : Number(row.inventory_value),
          warehouse_count: Number(row.warehouse_count || 0),
          location_count: Number(row.location_count || 0),
          source: row.source || {}
        }))
        this.batchProfile = res.data.measure_profile || null
        this.applyPagination(this.batchPagination, res.data)
        if (this.batchProfile && this.batchProfile.mode === 'sheet') {
          if (!this.physicalBatchFilter || !this.batchRows.some(r => r.batch_no === this.physicalBatchFilter)) {
            this.physicalBatchFilter = this.batchRows[0] ? this.batchRows[0].batch_no : ''
          }
          await this.loadBatchPhysicals()
        }
      } finally {
        if (seq === this.batchRequestSeq) this.batchDialogLoading = false
      }
    },
    balanceParams() {
      return {
        view: 'item',
        page: this.balancePagination.page,
        per_page: this.balancePagination.per_page,
        keyword: this.appliedBalanceQuery.keyword,
        warehouse_id: this.appliedBalanceQuery.warehouse,
        location_id: this.appliedBalanceQuery.location,
        batch_no: this.appliedBalanceQuery.batch,
        inventory_status: this.appliedBalanceQuery.status,
        has_exception: this.showingTransit && this.appliedBalanceQuery.has_exception !== '' ? this.appliedBalanceQuery.has_exception : undefined,
        management_scope: this.appliedBalanceQuery.management_scope || undefined
      }
    },
    searchBalances() {
      this.balancePagination.page = 1
      this.loadBalances()
    },
    scopeLabel(scope) { return scope === 'office' ? '办公用品' : '工厂物料' },
    itemTypeLabel(type) {
      return ({
        finished_product: '成品',
        semi_finished: '半成品',
        raw_material: '原材料',
        packaging: '包材',
        service: '服务',
        office_consumable: '办公消耗品',
        inventory_material: '库存物料',
        low_value_custody: '低值易耗品',
        fixed_asset_pending: '固定资产备库',
        direct_non_stock: '采购直用',
        inventory_goods: '库存商品',
        inventory_expense: '费用物资'
      })[type] || type || '-'
    },
    filterBalanceByStatus(status) {
      this.balanceQuery.status = this.balanceQuery.status === status ? '' : status
      this.changeBalanceStatus()
    },
    changeBalanceStatus() {
      if (!this.showingTransit) this.balanceQuery.has_exception = ''
      this.selectedBalance = null
      this.batchDialogVisible = false
      this.searchBalances()
    },
    filterTransitException() { this.balanceQuery.status = 'in_transit'; this.changeBalanceStatus() },
    canViewTransit(row) { return this.$can('inventory.inbound.confirm') || (row.kind === 'inventory_transfer' && this.$can('inventory.transfer.view')) },
    viewTransit(row) {
      if (this.$can('inventory.inbound.confirm')) this.$router.push({ path: '/inventory/inbound-confirmations', query: { kind: row.kind, id: row.id } })
      else if (row.kind === 'inventory_transfer' && this.$can('inventory.transfer.view')) this.$router.push({ path: '/inventory/transfers', query: { id: row.id } })
    },
    changeBalanceWarehouse() {
      this.balanceQuery.location = ''
      this.searchBalances()
    },
    changeBalanceScope() {
      this.balanceQuery.warehouse = ''
      this.balanceQuery.location = ''
      this.selectedBalance = null
      this.batchDialogVisible = false
      this.balanceRecentTransactions = []
      this.searchBalances()
    },
    resetBalanceQuery() {
      this.balanceQuery = emptyBalanceQuery()
      this.changeBalanceScope()
    },
    handleBalanceSizeChange(size) {
      this.balancePagination.per_page = size
      this.balancePagination.page = 1
      this.loadBalances()
    },
    async loadBalanceRecentTransactions(row) {
      const version = ++this.recentTxRequestVersion
      if (!row || !row.item_id || !this.$can('inventory.transaction.view')) {
        this.balanceRecentTransactions = []
        this.recentTxLoading = false
        return
      }
      this.recentTxLoading = true
      try {
        const res = await listInventoryTransactions({ item_id: row.item_id, per_page: 10, view: 'lines' })
        if (version !== this.recentTxRequestVersion) return
        this.balanceRecentTransactions = (res.data.data || []).map(this.mapTransactionLine)
      } catch {
        if (version === this.recentTxRequestVersion) this.balanceRecentTransactions = []
      } finally {
        if (version === this.recentTxRequestVersion) this.recentTxLoading = false
      }
    },
    balanceRowClass({ row }) {
      return this.selectedBalance && Number(row.item_id) === Number(this.selectedBalance.item_id) ? 'current-balance-row' : ''
    },
    defaultAlertConfig() {
      return { id: null, enabled: true, min_stock: undefined, safety_stock: undefined, max_stock: undefined, suggested_replenishment_qty: undefined }
    },
    openAlertConfigForRow(row) {
      if (!this.canViewAlert || !row?.item_id) return
      this.selectedBalance = row
      this.openAlertConfig()
    },
    async openAlertConfig() {
      if (!this.canViewAlert) return
      if (!this.selectedBalance || !this.selectedBalance.item_id) return this.$message.warning('请先在库存余额列表选择一个物料。')
      const item = this.selectedBalance
      const form = this.defaultAlertConfig()
      this.alertConfigItem = item
      this.alertConfig = form
      this.alertConfigVisible = true
      this.alertConfigLoading = true
      try {
        const response = await getInventoryAlertPolicy(item.item_id)
        if (this.alertConfig !== form) return
        const policies = response.data.policies || []
        const company = policies.find(policy => policy.scope_key === 'company')
        if (company) Object.assign(form, {
          ...company,
          max_stock: company.max_stock ?? undefined,
          enabled: Boolean(company.is_enabled)
        })
      } catch (error) {
        if (this.alertConfig !== form) return
        this.alertConfigVisible = false
        this.$message.error(error.userMessage || '库存预警配置加载失败。')
      } finally {
        if (this.alertConfig === form) this.alertConfigLoading = false
      }
    },
    resetAlertConfig() {
      this.alertConfigItem = null
      this.alertConfig = this.defaultAlertConfig()
      this.alertConfigLoading = false
      this.alertConfigSaving = false
    },
    async saveAlertConfig() {
      if (!this.canConfigureAlert || !this.alertConfigItem || !this.alertConfigVisible || this.alertConfigLoading || this.alertConfigSaving) return
      if (!this.alertThresholdValid) return this.$message.error('最低库存、安全库存、建议补货数量为必填；最高库存为空或不得低于安全库存。')
      this.alertConfigSaving = true
      try {
        if (this.alertConfig.enabled) {
          await activateInventoryAlertPolicy(this.alertConfigItem.item_id, { ...this.alertConfig, max_stock: this.alertConfig.max_stock ?? null, enabled: true })
        } else {
          await disableInventoryAlertPolicy(this.alertConfigItem.item_id)
        }
        this.$message.success(this.alertConfig.enabled ? '库存预警配置已保存并启用。' : '库存预警已停用，历史记录仍可追溯。')
        this.alertConfigVisible = false
      } catch (error) {
        this.$message.error(error.userMessage || '库存预警配置保存失败。')
      } finally {
        this.alertConfigSaving = false
      }
    },
    async refreshDetailDialog() {
      if (!this.selectedBalance) return
      await Promise.all([
        this.loadQualityDictionaries(),
        this.loadDetailDistributions(),
        this.loadBatchRows(),
        this.loadDetailQualityEvents(),
        this.loadBalanceRecentTransactions(this.selectedBalance)
      ])
    },
    async openBatchDialog(row) {
      if (!row) return
      this.selectedBalance = row
      this.detailActiveTab = 'distribution'
      this.detailBatchFilter = ''
      this.qualityBatchFilter = ''
      this.physicalBatchFilter = ''
      this.distPagination = { page: 1, per_page: 10, total: 0 }
      this.batchPagination = { page: 1, per_page: 10, total: 0 }
      this.qualityEventPagination = { page: 1, per_page: 10, total: 0 }
      this.physicalPagination = { page: 1, per_page: 10, total: 0 }
      this.distRows = []
      this.batchRows = []
      this.qualityEventRows = []
      this.batchPhysicals = []
      this.selectedLabelPhysicals = []
      this.balanceRecentTransactions = []
      this.batchDialogVisible = true
      await this.refreshDetailDialog()
    },
    async openAdjustmentForBalance(row) {
      if (!this.canAdjustStock || !row?.item_id) return
      await this.openBatchDialog(row)
      // 只有一条库位余额时，库存对象是确定的，直接打开调整单，不再让用户多选一步。
      if (this.distPagination.total === 1 && this.distRows.length === 1 && Number(this.distRows[0].quantity_on_hand || 0) > 0) {
        this.batchDialogVisible = false
        return this.openAdjustmentFromBalance(this.distRows[0])
      }
      this.$message.info('该物料有多个批次或库位，请在“库存分布”中选择实际仓库与库位后，再执行库存调整。')
    },
    filterDetailByBatch(batchNo) {
      this.detailBatchFilter = batchNo || ''
      this.distPagination.page = 1
      this.detailActiveTab = 'distribution'
      this.loadDetailDistributions()
    },
    handleDistSizeChange(size) {
      this.distPagination.per_page = size
      this.distPagination.page = 1
      this.loadDetailDistributions()
    },
    handleQualityBatchChange() {
      this.qualityEventPagination.page = 1
      this.loadDetailQualityEvents()
    },
    handleQualityEventSizeChange(size) {
      this.qualityEventPagination.per_page = size
      this.qualityEventPagination.page = 1
      this.loadDetailQualityEvents()
    },
    handlePhysicalBatchChange() {
      this.selectedLabelPhysicals = []
      if (this.$refs.physicalLabelTable) this.$refs.physicalLabelTable.clearSelection()
      this.physicalPagination.page = 1
      this.loadBatchPhysicals()
    },
    async loadBatchPhysicals() {
      const version = ++this.physicalRequestVersion
      this.batchPhysicals = []
      if (!this.batchProfile || this.batchProfile.mode !== 'sheet' || !this.physicalBatchFilter || !this.selectedBalance) { this.physicalLoading = false; return }
      this.physicalLoading = true
      try {
        const res = await listInventoryItemPhysicals(this.selectedBalance.item_id, { batch_no: this.physicalBatchFilter, management_scope: this.balanceQuery.management_scope || undefined, pagination: 1, page: this.physicalPagination.page, per_page: this.physicalPagination.per_page })
        if (version !== this.physicalRequestVersion) return
        const page = res.data.data || {}
        if (!Array.isArray(page.data)) throw new Error('实物列表读取失败，请刷新后重试。')
        this.batchPhysicals = page.data
        this.physicalPagination.total = Number(page.total || 0)
        this.physicalPagination.page = Number(page.current_page || 1)
      } catch (error) {
        if (version === this.physicalRequestVersion) this.$message.error(error.userMessage || error.message || '实物列表读取失败')
      } finally {
        if (version === this.physicalRequestVersion) this.physicalLoading = false
      }
    },
    handlePhysicalSizeChange(size) {
      this.physicalPagination.per_page = size
      this.physicalPagination.page = 1
      this.loadBatchPhysicals()
    },
    openInventoryLabelPrint(type) {
      const rows = type === 'physical' ? this.selectedLabelPhysicals : this.selectedLabelSerials
      const item = (type === 'serial' ? this.serialDialogBalance : this.selectedBalance) || {}
      try {
        this.printLabels = rows.map(row => createWarehouseLabel(type, row, { item_code: item.item_code, item_name: item.item_name, spec: item.spec }))
        this.labelPrintVisible = true
      } catch (error) { this.$message.error(error.message || '标签数据不完整，请刷新后重试。') }
    },
    measureMain(measure) {
      if (!measure) return ''
      if (measure.mode === 'length') return measure.available_length_m === null || measure.available_length_m === undefined ? '缺少长度' : this.meters(measure.available_length_m)
      return measure.available_area_m2 == null ? '面积待核实' : `${this.quantityNumber(measure.available_area_m2)} m²`
    },
    measureSub(measure) {
      if (measure && measure.mode === 'sheet' && measure.area_m2 != null && measure.area_m2 !== measure.available_area_m2) {
        return `账面 ${this.quantityNumber(measure.area_m2)} m²`
      }
      if (!measure || measure.mode !== 'length' || measure.length_m === null || measure.length_m === undefined) return ''
      return Number(measure.length_m) !== Number(measure.available_length_m) ? `账面 ${this.meters(measure.length_m)}` : ''
    },
    physicalSize(row) {
      const d = row.dimensions || {}
      if (String(row.shape).toUpperCase() === 'AREA_ONLY') return `面积 ${this.quantityNumber(d.area_m2)} m²${d.thickness_mm ? ' · 厚 ' + d.thickness_mm : ''}`
      return [d.length_mm, d.width_mm, d.thickness_mm].filter(v => v !== null && v !== undefined).map(v => Number(v)).join(' × ')
    },
    openPhysicalEdit(row) {
      const d = row.dimensions || {}
      this.measureEdit = { type: 'physical', id: row.id, label: row.physical_no, length_mm: d.length_mm ? String(Number(d.length_mm)) : '', width_mm: d.width_mm ? String(Number(d.width_mm)) : '', thickness_mm: d.thickness_mm ? String(Number(d.thickness_mm)) : '', reason: '', expected_version: row.business_version }
      this.measureEditVisible = true
    },
    openLotLengthEdit(row) {
      this.measureEdit = { type: 'lot', id: row.measure.lot_id, label: row.batch_no, length_mm: String(Number(row.measure.lot_length_mm || 0)), width_mm: '', thickness_mm: '', reason: '', expected_version: null }
      this.measureEditVisible = true
    },
    async saveMeasureEdit() {
      const form = this.measureEdit
      const fields = form.type === 'lot' ? ['length_mm'] : ['length_mm', 'width_mm', 'thickness_mm']
      if (fields.some(key => !/^\d+(\.\d{1,2})?$/.test(String(form[key]).trim()) || Number(form[key]) <= 0)) return this.$message.warning('尺寸要大于 0，单位毫米，最多两位小数')
      this.measureEditSaving = true
      try {
        if (form.type === 'lot') await updateMaterialLotLength(form.id, { length_mm: String(form.length_mm).trim(), reason: form.reason || undefined })
        else await updatePhysicalDimensions(form.id, { expected_version: form.expected_version, length_mm: String(form.length_mm).trim(), width_mm: String(form.width_mm).trim(), thickness_mm: String(form.thickness_mm).trim(), reason: form.reason || undefined })
        this.$message.success('尺寸已修改')
        this.measureEditVisible = false
        await this.loadBalances()
        if (this.batchDialogVisible && this.selectedBalance) await this.refreshDetailDialog()
      } catch (error) {
        this.$message.error(error.userMessage || '修改失败')
      } finally {
        this.measureEditSaving = false
      }
    },
    handleBatchSizeChange(size) {
      this.batchPagination.per_page = size
      this.batchPagination.page = 1
      this.loadBatchRows()
    },
    resetBatchDialog() {
      if (this.batchDialogVisible) return
      ++this.distRequestSeq
      ++this.batchRequestSeq
      ++this.qualityEventRequestSeq
      ++this.physicalRequestVersion
      ++this.recentTxRequestVersion
      this.distLoading = false
      this.batchDialogLoading = false
      this.qualityEventLoading = false
      this.physicalLoading = false
      this.recentTxLoading = false
      this.detailActiveTab = 'distribution'
      this.detailBatchFilter = ''
      this.qualityBatchFilter = ''
      this.physicalBatchFilter = ''
      this.distPagination = { page: 1, per_page: 10, total: 0 }
      this.batchPagination = { page: 1, per_page: 10, total: 0 }
      this.qualityEventPagination = { page: 1, per_page: 10, total: 0 }
      this.physicalPagination = { page: 1, per_page: 10, total: 0 }
      this.selectedLabelPhysicals = []
      if (this.$refs.physicalLabelTable) this.$refs.physicalLabelTable.clearSelection()
      this.distRows = []
      this.batchRows = []
      this.qualityEventRows = []
      this.batchProfile = null
      this.batchPhysicals = []
      this.balanceRecentTransactions = []
    },
    async openItemTransactionsDialog(row) {
      if (!row || !row.item_id) return
      if (!this.$can('inventory.transaction.view')) return this.$message.warning('当前账号暂无查看库存流水的权限。')
      this.itemTxTarget = row
      this.itemTxQuery = { type: '', sourceNo: '', warehouse: '', location: '', batch: '', dateRange: [] }
      this.itemTxPagination = { page: 1, per_page: 10, total: 0 }
      this.itemTxRows = []
      this.itemTxDialogVisible = true
      await this.loadItemTransactions()
    },
    async loadItemTransactions() {
      if (!this.itemTxTarget || !this.itemTxTarget.item_id) return
      const seq = ++this.itemTxRequestSeq
      this.itemTxLoading = true
      try {
        const res = await listInventoryTransactions({
          view: 'lines',
          page: this.itemTxPagination.page,
          per_page: this.itemTxPagination.per_page,
          item_id: this.itemTxTarget.item_id,
          transaction_type: this.itemTxQuery.type,
          source_no: this.itemTxQuery.sourceNo,
          warehouse_id: this.itemTxQuery.warehouse,
          location_id: this.itemTxQuery.location,
          batch_no: this.itemTxQuery.batch,
          date_from: this.itemTxQuery.dateRange?.[0] || '',
          date_to: this.itemTxQuery.dateRange?.[1] || ''
        })
        if (seq !== this.itemTxRequestSeq) return
        this.itemTxRows = (res.data.data || []).map(this.mapTransactionLine)
        this.applyPagination(this.itemTxPagination, res.data)
      } catch (error) {
        if (seq === this.itemTxRequestSeq) this.$message.error(error.userMessage || '物料库存流水加载失败')
      } finally {
        if (seq === this.itemTxRequestSeq) this.itemTxLoading = false
      }
    },
    searchItemTransactions() {
      this.itemTxPagination.page = 1
      this.loadItemTransactions()
    },
    resetItemTxQuery() {
      this.itemTxQuery = { type: '', sourceNo: '', warehouse: '', location: '', batch: '', dateRange: [] }
      this.searchItemTransactions()
    },
    handleItemTxSizeChange(size) {
      this.itemTxPagination.per_page = size
      this.itemTxPagination.page = 1
      this.loadItemTransactions()
    },
    resetItemTxDialog() {
      ++this.itemTxRequestSeq
      this.itemTxLoading = false
      this.itemTxTarget = null
      this.itemTxRows = []
      this.itemTxQuery = { type: '', sourceNo: '', warehouse: '', location: '', batch: '', dateRange: [] }
      this.itemTxPagination = { page: 1, per_page: 10, total: 0 }
    },
    async openBalanceSerials(row) {
      this.clearSerialLabelContext()
      this.serialDialogBalance = { ...row }
      this.serialKeyword = ''
      this.serialRows = []
      this.serialPagination.page = 1
      this.serialPagination.total = 0
      this.serialDialogVisible = true
      await this.loadBalanceSerials()
    },
    async loadBalanceSerials() {
      const version = ++this.serialRequestVersion
      const balance = this.serialDialogBalance
      if (!balance || !this.serialDialogVisible) return
      this.serialDialogLoading = true
      try {
        const response = await listInventoryBalanceSerials(balance.id, {
          keyword: String(this.serialKeyword || '').trim(),
          page: this.serialPagination.page,
          per_page: this.serialPagination.per_page
        })
        if (version !== this.serialRequestVersion || this.serialDialogBalance !== balance || !this.serialDialogVisible) return
        const page = response.data || {}
        this.serialRows = page.data || []
        this.serialPagination.total = Number(page.total || 0)
        this.serialPagination.page = Number(page.current_page || 1)
      } catch (error) {
        if (version === this.serialRequestVersion) this.$message.error(error.userMessage || '序列号列表读取失败，请刷新后重试。')
      } finally {
        if (version === this.serialRequestVersion) this.serialDialogLoading = false
      }
    },
    clearSerialLabelContext() {
      ++this.serialRequestVersion
      this.serialDialogLoading = false
      this.serialDialogBalance = null
      this.serialRows = []
      this.selectedLabelSerials = []
      if (this.$refs.serialLabelTable) this.$refs.serialLabelTable.clearSelection()
    },
    searchBalanceSerials() {
      this.serialPagination.page = 1
      this.loadBalanceSerials()
    },
    handleSerialSizeChange(size) {
      this.serialPagination.per_page = size
      this.serialPagination.page = 1
      this.loadBalanceSerials()
    },
    serialStatusText(value) {
      if (value === 'adjusted_out') return '已调整出库'
      return ({ pending_posting: '待过账', available: '可用', reserved: '已锁定', outbound: '已出库', quality_hold: '质量冻结', returned: '已退回', scrapped: '已报废' })[value] || value || '-'
    },
    async openBatchBalanceQuality(row, method = '') {
      await this.openQualityDrawer(row, method)
    },
    qualityLabel(options, code) {
      return options.find(row => row.code === code)?.label || code || '-'
    },
    async loadQualityDictionaries() {
      const seq = ++this.qualityDictionarySeq
      try {
        const { data } = await getInventoryDictionaries()
        if (seq !== this.qualityDictionarySeq) return false
        this.qualityCategories = data.data.quality_issue_categories
        this.qualityParties = data.data.quality_responsible_parties
        return true
      } catch (error) {
        if (seq === this.qualityDictionarySeq) this.$message.error(error.userMessage || '质检字典加载失败，请重新打开后重试。')
        return false
      }
    },
    defaultQualityForm() {
      return { inventory_balance_id: null, item_code: '', item_name: '', unit_name: '', warehouse_name: '', location_name: '', batch_no: '', current_available: 0, serial_tracking_mode: 'none', serial_no: '', issue_qty: 1, issue_category: '', issue_description: '', handling_method: '', responsible_party: '', attachments: [] }
    },
    async openQualityDrawer(row, method = '') {
      if (!this.canHandleQuality) return
      if (!row || Number(row.quantity_available || 0) <= 0) return this.$message.warning('当前库存没有可用数量，不能重复发起质量处理。')
      this.qualityForm = { ...this.defaultQualityForm(), inventory_balance_id: row.id, item_code: row.item_code, item_name: row.item_name, unit_name: row.unit, warehouse_name: row.warehouse_name, location_name: row.location_name, batch_no: row.batch_no, current_available: Number(row.quantity_available || 0), issue_qty: 1, handling_method: method }
      const form = this.qualityForm
      this.qualityContextReady = false
      this.exchangeBlockReason = ''
      this.qualitySource = {}
      this.qualitySerials = []
      this.qualityEvents = []
      this.qualityDrawerVisible = true
      try {
        const [response, dictionariesReady] = await Promise.all([getInventoryQualityContext(row.id), this.loadQualityDictionaries()])
        if (this.qualityForm !== form) return
        this.exchangeBlockReason = response.data.exchange_block_reason || ''
        if (this.exchangeBlockReason && form.handling_method === 'exchange') form.handling_method = ''
        this.qualitySource = response.data.source || {}
        this.qualitySerials = response.data.balance?.serials || []
        this.qualityForm.serial_tracking_mode = response.data.balance?.item?.serial_tracking_mode
          || (response.data.balance?.item?.is_serial_managed ? 'required' : 'none')
        this.qualityEvents = response.data.active_events || []
        if (!dictionariesReady) return
        form.responsible_party = this.enabledQualityParties.find(row => row.code === 'undetermined')?.code || ''
        this.qualityContextReady = true
      } catch (error) {
        if (this.qualityForm !== form) return
        this.$message.error(error.userMessage || '库存来源追溯加载失败')
      }
    },
    async submitQualityEvent() {
      if (!this.canHandleQuality || !this.qualityForm.inventory_balance_id || !this.qualityContextReady || this.qualitySaving) return
      if (this.qualityForm.handling_method === 'exchange' && this.exchangeBlockReason) return this.$message.warning(this.exchangeBlockReason)
      if (!this.qualityForm.issue_category || !this.qualityForm.issue_description || !this.qualityForm.handling_method || !this.qualityForm.responsible_party) return this.$message.warning('请完整填写问题类别、问题描述、处理方式和责任方。')
      if (['return_supplier', 'exchange'].includes(this.qualityForm.handling_method) && !this.qualitySource.receipt_no) return this.$message.warning('当前库存没有可追溯采购来源，不能发起退供应商或换货。')
      this.qualitySaving = true
      try {
        const response = await createInventoryQualityEvent({ inventory_balance_id: this.qualityForm.inventory_balance_id, serial_no: this.qualityForm.serial_no || null, issue_qty: Number(this.qualityForm.issue_qty), issue_category: this.qualityForm.issue_category, issue_description: this.qualityForm.issue_description, handling_method: this.qualityForm.handling_method, responsible_party: this.qualityForm.responsible_party, attachments: this.qualityForm.attachments })
        const event = response.data.data
        const returnProgress = event.business_doc_type === 'purchase_return'
          ? (event.purchase_return_status === 'pending_outbound' ? '退货单已通过审核，等待出库。' : (event.approval_task ? '退货单等待审批。' : '退货单等待审核。'))
          : ''
        this.$message.success(`质量事件 ${event.event_no} 已创建，处理单 ${event.business_doc_no}，问题库存已冻结。${returnProgress}`)
        this.qualityDrawerVisible = false
        await this.loadBalances()
        if (this.batchDialogVisible && this.selectedBalance) {
          await this.refreshDetailDialog()
        }
      } catch (error) {
        this.$message.error(error.userMessage || '库存质量事件创建失败')
      } finally {
        this.qualitySaving = false
      }
    },
    qualityHandlingText(method) {
      return ({ return_supplier: '退供应商', exchange: '换货' })[method] || method
    },
    qualityStatusText(status) {
      return ({ pending_supplier_return: '待退供应商', processing_return_supplier: '退供处理中', pending_exchange: '待换货', processing_exchange: '换货中', completed: '已完成', cancelled: '已取消' })[status] || status
    },
    viewQualityBusinessDocument(row) {
      if (!row || !row.business_doc_id) return this.$message.warning('当前质量事件尚未生成正式处理单据。')
      this.batchDialogVisible = false
      if (row.business_doc_type === 'purchase_return') {
        this.$router.push('/purchase/returns/' + row.business_doc_id + '/detail')
      } else if (row.business_doc_type === 'purchase_exchange_order') {
        this.$router.push('/purchase/exchanges/' + row.business_doc_id)
      } else {
        this.$message.warning('当前处理单据类型暂未配置查看入口。')
      }
    },
    openAdjustmentFromBalance(row) {
      if (this.canAdjustStock && Number(row?.quantity_on_hand || 0) > 0) this.$emit('open-adjustment', row)
    },
    async refreshBalanceInventory(posted = false) {
      const requests = []
      if (this.$can('inventory.balance.view')) requests.push(this.loadBalances())
      const results = await Promise.allSettled(requests)
      if (posted && this.batchDialogVisible && this.selectedBalance && this.$can('inventory.balance.view')
        && !this.balanceRows.some(row => Number(row.item_id) === Number(this.selectedBalance.item_id))) {
        const target = this.selectedBalance
        const version = this.balanceRequestSeq
        const [summary] = await Promise.allSettled([listInventoryBalances({
          ...this.balanceParams(), item_id: target.item_id, page: 1, per_page: 10
        })])
        results.push(summary)
        if (summary.status === 'fulfilled' && this.batchDialogVisible && this.selectedBalance === target && version === this.balanceRequestSeq) {
          const row = (summary.value.data.data || []).find(item => Number(item.item_id) === Number(target.item_id))
          if (row) this.selectedBalance = this.mapBalance(row)
          else this.batchDialogVisible = false
        }
      }
      if (this.batchDialogVisible && this.selectedBalance && this.$can('inventory.balance.view')) {
        results.push(...await Promise.allSettled([this.refreshDetailDialog()]))
      }
      if (results.some(result => result.status === 'rejected')) this.$message.warning('操作已完成，部分库存信息刷新失败，请手动刷新。')
    }
  }
}
</script>

<style scoped src="./inventory-board.css"></style>
<style scoped>
.balance-asset-summary .transit-link {
  color: #008b4b;
  white-space: normal;
  line-height: 1.5;
}
.balance-asset-summary .transit-link:hover,
.balance-asset-summary .transit-link:focus {
  color: #00763f;
}
.balance-actions {
  display: flex;
  flex: none;
}
@media (max-width: 960px) {
  /* 上下排列时按档案内容留足高度，明细独立滚动，避免表格覆盖底栏按钮。 */
  .item-batch-dialog .detail-modal-shell {
    grid-template-columns: minmax(0, 1fr);
    grid-template-rows: max-content minmax(320px, 1fr);
  }
  .item-batch-dialog .detail-workspace-body {
    overflow: auto;
  }
}
@media (min-width: 760px) and (max-width: 960px) {
  .item-batch-dialog .profile-aside-top {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    column-gap: 24px;
  }
  .item-batch-dialog .profile-meta-dl {
    grid-column: 2;
    grid-row: 1 / span 5;
    margin-top: 0;
  }
}
.balance-filter,
.balance-filter > label {
  min-width: 0;
  max-width: 100%;
}
.balance-item-table ::v-deep .cell,
.transit-table ::v-deep .cell {
  padding-inline: 4px;
  line-height: 1.55;
  word-break: normal;
  overflow-wrap: anywhere;
  font-variant-numeric: tabular-nums;
}
.table-card ::v-deep .el-table__empty-block {
  position: sticky;
  left: 0;
  max-width: 100%;
}
.item-batch-dialog .quality-document,
.balance-item-table .item-code-link {
  max-width: 100%;
  white-space: normal;
  text-align: left;
  line-height: inherit;
  overflow-wrap: anywhere;
}
.balance-item-table .row-actions {
  gap: 6px;
  min-width: 0;
}
.balance-item-table .link-btn-green {
  margin: 0;
  border: 0;
}
.balance-sub,
.table-card time {
  word-break: normal;
}
.balance-sub {
  color: #64748b;
  font-size: 12px;
}
.scope-item,
.scope-row > span,
.alert-inputs-row > *,
.alert-stock-grid > * {
  min-width: 0;
  overflow-wrap: anywhere;
}
.head-actions .el-button {
  white-space: nowrap;
  flex-shrink: 0;
}
</style>
