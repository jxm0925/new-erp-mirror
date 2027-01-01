<template>
  <div>
<stocktake-freeze-alert />
    <section class="inventory-view posting-view">
      <div class="page-head">
        <div>
          <div class="head-left">
            <span class="head-icon"><i class="el-icon-document-checked" /></span>
            <div class="head-title-wrap">
              <div class="title-row">
                <h1 class="page-title">库存过账</h1>
                <el-tag size="small" type="success" effect="plain" class="head-tag total-tag">共 {{ postingPagination.total }} 张待过账到货单</el-tag>
              </div>
            </div>
          </div>

        </div>
        <div class="head-actions">
          <el-button v-if="$can($router.resolve('/inventory/inbound').route.meta.permission)" size="small" type="success" plain icon="el-icon-truck" @click="$router.push('/inventory/inbound')">前往仓库入库工作台</el-button>
          <el-button size="small" icon="el-icon-refresh" class="btn-refresh" :loading="postingLoading" @click="resetPostingRows">刷新</el-button>
        </div>
      </div>

      <div class="erp-page-tip">
        <i class="el-icon-info" />
        <span>承接采购到货的待库存过账，按到货确认的库存管理要求核对库位、批次及设备编号后写入正常库存；未完成库位分配的单据可直接点击“补充分配”在当前页弹窗补齐。</span>
      </div>

      <div class="metric-grid posting-metrics">
        <article><i class="el-icon-document-checked green" /><span>待过账到货单</span><strong>{{ postingPagination.total }}</strong></article>
        <article><i class="el-icon-circle-check green" /><span>今日已过账</span><strong>{{ postedTodayCount }}</strong></article>
        <article><i class="el-icon-warning-outline orange" /><span>本页不合格行</span><strong>{{ totalDefectiveQty }}</strong></article>
      </div>

      <section class="filter-panel posting-filter">
        <label>到货日期：<el-date-picker v-model="postingQuery.dateRange" size="small" type="daterange" start-placeholder="开始日期" end-placeholder="结束日期" /></label>
        <label>供应商：<paged-record-select v-model="postingQuery.supplier_id" entity="suppliers" title="选择供应商" placeholder="全部供应商" /></label>
        <label>仓库：<paged-record-select v-model="postingQuery.warehouse" entity="warehouses" title="选择仓库" placeholder="请选择" /></label>
        <label>单据号：<el-input v-model="postingQuery.keyword" size="small" placeholder="到货或来源单号" @keyup.enter.native="searchPostingRows" /></label>
        <div class="posting-filter-actions">
          <el-button size="small" type="success" @click="searchPostingRows">查询</el-button>
          <el-button size="small" @click="resetPostingQuery">重置</el-button>
        </div>
      </section>

      <section class="posting-layout">
        <div class="table-card">
          <el-table class="erp-scroll-columns" :data="filteredPostingRows" size="mini" border highlight-current-row empty-text="暂无待过账到货单" @current-change="selectReceipt">
            <el-table-column width="32">
              <template slot-scope="{ row }"><span class="row-radio" :class="{ active: selectedReceipt && selectedReceipt.id === row.id }" /></template>
            </el-table-column>
            <el-table-column label="到货单号" min-width="110">
              <template slot-scope="{ row }">
                <strong>{{ row.receipt_no }}</strong>
                <span class="receipt-meta">{{ row.receipt_date }}</span>
              </template>
            </el-table-column>
            <el-table-column label="来源" min-width="115">
              <template slot-scope="{ row }">
                {{ row.receipt_source_label }}
                <span class="receipt-meta">{{ row.receipt_source_no || '--' }}</span>
                <span v-if="row.related_order_no" class="receipt-meta">采购订单 {{ row.related_order_no }}</span>
              </template>
            </el-table-column>
            <el-table-column prop="supplier_name" label="供应商" min-width="80" />
            <el-table-column label="验收数量" min-width="94">
              <template slot-scope="{ row }">
                <div>合格 {{ row.qualified_display }}</div>
                <div>不合格 {{ row.defective_display }}</div>
                <div>待处理 {{ row.pending_display }}</div>
              </template>
            </el-table-column>
            <el-table-column label="过账检查" min-width="108">
              <template slot-scope="{ row }">
                <div v-if="postingBlockedReason(row)" class="posting-check posting-check-blocked">
                  <el-tag size="mini" type="danger">不可过账</el-tag>
                  <span>{{ postingBlockedReason(row) }}</span>
                </div>
                <!-- 合格部分可先过账，不合格部分另行处理：给出提醒但不阻断。 -->
                <div v-else-if="postingNotice(row)" class="posting-check posting-check-passed">
                  <el-tag size="mini" type="warning">合格部分可过账</el-tag>
                  <span>{{ postingNotice(row) }}</span>
                </div>
                <div v-else class="posting-check posting-check-passed">
                  <el-tag size="mini" type="success">检查通过</el-tag>
                  <span>仓库、库位、批次及编号资料完整</span>
                </div>
              </template>
            </el-table-column>
            <el-table-column label="操作" width="170" align="center">
              <template slot-scope="{ row }">
                <div class="row-actions row-actions-wide">
                  <el-button size="mini" type="text" @click.stop="showReceiptSource(row)">查看来源</el-button>
                  <!-- 被不合格品处理卡住时，补充库位分配解决不了问题，引导到不合格品处理或提示等待采购。 -->
                  <template v-if="postingBlockedByDefect(row)">
                    <el-button v-if="$can('purchase.quality.view')" size="mini" type="warning" plain @click.stop="$router.push({ path: '/purchase/defects', query: { receipt_no: row.receipt_no } })">
                      {{ $can('purchase.quality.handle') ? '处理不合格品' : '查看不合格品' }}
                    </el-button>
                    <el-tag v-else size="mini" type="warning">等待采购处理</el-tag>
                  </template>
                  <el-button v-else-if="postingBlockedReason(row) && $can('inventory.post.repair')" size="mini" type="warning" plain @click.stop="openPostingRepair(row)">补充分配</el-button>
                  <el-button v-else-if="!postingBlockedReason(row) && $can('inventory.post.execute')" size="mini" type="success" :disabled="postingSubmitting" @click.stop="openPostingConfirm(row)">确认入库过账</el-button>
                </div>
              </template>
            </el-table-column>
          </el-table>
          <div class="table-footer">
            <span />
            <el-pagination small layout="total, sizes, prev, pager, next" :page-sizes="[10,20,50,100]" :current-page.sync="postingPagination.page" :page-size.sync="postingPagination.per_page" :total="postingPagination.total" @current-change="loadPostingRows" @size-change="handlePostingSizeChange" />
          </div>
        </div>

        <aside ref="receiptDetail" class="side-card">
          <h3>到货单详情</h3>
          <dl v-if="selectedReceipt" class="detail-dl">
            <dt>到货单号</dt><dd>{{ selectedReceipt.receipt_no }}</dd>
            <dt>来源类型</dt><dd>{{ selectedReceipt.receipt_source_label }}</dd>
            <dt>来源单号</dt><dd>{{ selectedReceipt.receipt_source_no || '--' }}</dd>
            <template v-if="selectedReceipt.related_order_no">
              <dt>采购订单号</dt><dd>{{ selectedReceipt.related_order_no }}</dd>
            </template>
            <dt>供应商</dt><dd>{{ selectedReceipt.supplier_name }}</dd>
            <dt>到货日期</dt><dd>{{ selectedReceipt.receipt_date }}</dd>
            <dt>单据状态</dt><dd><el-tag size="mini" :type="postingStatusType(selectedReceipt.posting_status)">{{ postingStatusText(selectedReceipt.posting_status) }}</el-tag></dd>
          </dl>
          <h4>到货明细</h4>
          <el-alert v-if="selectedReceipt && postingBlockedReason(selectedReceipt)" class="posting-blocked-alert" :title="postingBlockedReason(selectedReceipt)" type="error" :closable="false" show-icon>
            <template slot="default"><el-button v-if="!postingBlockedByDefect(selectedReceipt) && $can('inventory.post.repair')" size="mini" type="warning" plain @click="openPostingRepair(selectedReceipt)">补充仓库/库位分配</el-button></template>
          </el-alert>
          <el-table v-if="selectedReceipt" :data="selectedReceipt.items" size="mini" border>
            <el-table-column label="物料编码/名称" min-width="140">
              <template slot-scope="{ row }"><strong>{{ row.item_code }}</strong><br><span>{{ row.item_name }}</span></template>
            </el-table-column>
            <el-table-column label="入库分配" min-width="126"><template slot-scope="{row}">{{ postingAllocationSummary(row) }}</template></el-table-column>
            <el-table-column prop="batch_no" label="批次号" width="112" />
            <el-table-column prop="stockable_display" label="实际入库数量" width="104" align="right" />
            <el-table-column label="不入库数量说明" min-width="120">
              <template slot-scope="{ row }"><span v-if="row.is_stock_item_snapshot === false">无需入库 {{ row.non_stock_display }}</span><span v-else>不合格 {{ row.defective_display }} / 待处理 {{ row.pending_display }}</span></template>
            </el-table-column>
          </el-table>
          <el-alert class="rule-alert" title="非库存物料、不合格品与待处理数量不进入正常库存。" type="warning" :closable="false" show-icon />
          <el-alert class="rule-alert" title="已过账单据不可重复过账。" type="info" :closable="false" show-icon />
          <div class="operation-note">
            <b>操作说明</b>
            <p>1. 仓库、库位及设备编号在到货入库环节确定；库存过账只核对并引用。</p>
            <p>2. 按到货确认的库存管理要求入库，非库存物料不产生库存；不合格和待处理数量留在采购侧处理。</p>
            <p>3. 过账成功后生成库存流水，并更新库存余额。</p>
          </div>
        </aside>
      </section>
    </section>
    <el-dialog
      title="确认入库过账"
      :visible.sync="postingDialogVisible"
      width="760px"
      class="posting-dialog"
      :show-close="!postingSubmitting"
      :close-on-click-modal="!postingSubmitting"
      :close-on-press-escape="!postingSubmitting"
    >
      <div v-if="postingCandidate">
        <el-alert title="本次按到货确认的库存管理要求入库。非库存物料、不合格和待处理数量不会进入正常库存。过账后会生成库存流水，并更新库存余额。同一到货单不能重复过账。" type="warning" :closable="false" show-icon />
        <el-alert v-if="postingNotice(postingCandidate)" class="posting-notice-alert" :title="postingNotice(postingCandidate)" type="info" :closable="false" show-icon />
        <dl class="confirm-grid">
          <dt>到货单号</dt><dd>{{ postingCandidate.receipt_no }}</dd>
          <dt>来源类型</dt><dd>{{ postingCandidate.receipt_source_label }}</dd>
          <dt>来源单号</dt><dd>{{ postingCandidate.receipt_source_no || '--' }}</dd>
          <template v-if="postingCandidate.related_order_no">
            <dt>采购订单号</dt><dd>{{ postingCandidate.related_order_no }}</dd>
          </template>
          <dt>供应商</dt><dd>{{ postingCandidate.supplier_name }}</dd>
          <dt>到货日期</dt><dd>{{ postingCandidate.receipt_date }}</dd>
          <dt>合格数量</dt><dd>{{ postingCandidate.qualified_display }}</dd>
          <dt>不合格数量</dt><dd>{{ postingCandidate.defective_display }}</dd>
          <dt>待处理数量</dt><dd>{{ postingCandidate.pending_display }}</dd>
          <dt>本次进入正常库存数量</dt><dd class="green-text">{{ postingCandidate.stockable_display }}</dd>
          <dt>本次不进入正常库存数量</dt><dd class="orange-text">{{ postingCandidate.non_stock_display }}</dd>
        </dl>
        <div class="posting-assignment-list">
          <section v-for="line in postingCandidate.items" :key="line.id" class="posting-assignment-line">
            <strong>{{ line.item_code }} / {{ line.item_name }}{{ line.item_spec ? '（' + line.item_spec + '）' : '' }}</strong>
            <div v-if="line.is_stock_item_snapshot === false">无需入库，实际入库 {{ line.stockable_display }}</div>
            <div v-if="postingLineNeedsAllocation(line) && !(line.allocations || []).length" class="posting-allocation-missing">未完成入库库位分配，禁止过账</div>
            <label v-if="postingLineNeedsAllocation(line)">批次号<el-input :value="line.batch_no || (line.allocations || []).map(a => a.batch_no).filter(Boolean)[0] || '过账时自动生成'" size="small" disabled class="erp-system-number" /></label>
            <div v-if="postingLineNeedsAllocation(line) && (line.allocations || []).length" class="posting-allocation-review">
              <div v-for="allocation in line.allocations" :key="allocation.id || `${allocation.warehouse_id}-${allocation.location_id}`">
                <strong>{{ allocation.warehouse ? allocation.warehouse.warehouse_name : '-' }} / {{ allocation.location ? allocation.location.location_name : '-' }}</strong>
                <span>{{ quantityNumber(allocation.base_qty) }} {{ line.base_unit }} · {{ (allocation.serial_nos || []).length }} 个编号</span>
              </div>
            </div>
            <div v-if="postingLineNeedsAllocation(line) && line.is_serial_managed" class="posting-serial-field">
              <span>已在实物入库环节登记的设备编号</span>
              <div class="posting-serial-tags"><el-tag v-for="serial in serialNumberList(line.serial_text)" :key="serial" size="mini" type="success">{{ serial }}</el-tag></div>
              <small>库存过账仅关联已登记编号，不允许在此首次录入。</small>
            </div>
          </section>
        </div>
      </div>
      <span slot="footer">
        <el-button size="small" :disabled="postingSubmitting" @click="postingDialogVisible = false">取消</el-button>
        <el-button size="small" type="success" :loading="postingSubmitting" :disabled="!postingCandidate" @click="confirmPosting">确认过账</el-button>
      </span>
    </el-dialog>

    <el-dialog title="补充入库分配" :visible.sync="postingRepairVisible" width="860px" class="posting-repair-dialog" :close-on-click-modal="false">
      <div v-if="postingRepairCandidate" v-loading="postingRepairSaving">
        <el-alert v-if="postingRepairConflict" class="posting-repair-conflict" :title="postingRepairConflict" type="error" :closable="false" show-icon />
        <el-alert v-else title="补充分配只调整仓库、库位及对应的设备编号和实物明细，不修改原到货数量、质量结果、采购金额和确认记录。" type="warning" :closable="false" show-icon />
        <div class="posting-repair-summary">
          <span>到货单号<strong>{{ postingRepairCandidate.receipt_no }}</strong></span>
          <span>当前阻断原因<strong class="red-text">{{ postingBlockedReason(postingRepairCandidate) }}</strong></span>
        </div>
        <section v-for="line in postingRepairCandidate.items" :key="line.id" class="posting-repair-line">
          <header>
            <div><strong>{{ line.item_code }} / {{ line.item_name }}</strong><span>实际入库 {{ line.stockable_display }}&emsp;批次 {{ line.batch_no || '-' }}<b v-if="line.stock_length_mm" class="measure-strong">&emsp;每{{ line.base_unit || '件' }} {{ Number(line.stock_length_mm) }} mm</b></span></div>
            <el-button size="mini" type="success" plain @click="addPostingRepairAllocation(line)">添加库位</el-button>
          </header>
          <div v-for="(allocation,index) in line.allocations" :key="allocation.id || allocation.localKey" class="posting-repair-allocation">
            <label>仓库<paged-record-select v-model="allocation.warehouse_id" entity="warehouses" :selected-rows="allocation.warehouse ? [allocation.warehouse] : []" title="选择仓库" placeholder="请选择仓库" :clearable="false" @change="allocation.location_id = null" /></label>
            <label>库位<paged-record-select v-model="allocation.location_id" entity="locations" :params="{ warehouse_id: allocation.warehouse_id, statuses: ['active', 'enabled'] }" :selected-rows="allocation.location ? [allocation.location] : []" :disabled="!allocation.warehouse_id" title="选择库位" placeholder="请选择库位" :clearable="false" /></label>
            <label>分配基本数量<el-input-number :value="allocation.base_qty" size="small" :min="0.00000001" :max="line.stockable_qty" :precision="8" controls-position="right" @change="allocation.base_qty = $event" /></label>
            <label v-if="line.serial_tracking_mode !== 'none'" class="posting-repair-serials">设备编号<el-select v-model="allocation.serial_nos" size="small" multiple filterable placeholder="选择分配到该库位的编号"><el-option v-for="serial in serialNumberList(line.serial_text)" :key="serial" :label="serial" :value="serial" :disabled="postingSerialAssignedElsewhere(line, allocation, serial)" /></el-select></label>
            <el-button size="mini" type="text" class="posting-repair-remove" :disabled="line.allocations.length === 1" @click="removePostingRepairAllocation(line,index)">删除</el-button>
            <details v-if="line.physical_profile" class="posting-repair-physicals" :open="allocation.showEntries" @toggle="allocation.showEntries = $event.target.open">
              <summary>实物明细 · {{ allocation.physical_entries.length }} {{ physicalCountUnit(line) }}</summary>
              <receipt-physical-entries
                v-if="allocation.showEntries"
                :entries="allocation.physical_entries" :quantity="Number(allocation.base_qty || 0)"
                :mode="line.physical_profile.mode" :material="line.physical_profile"
                :unit="line.physical_profile" :count-unit="physicalCountUnit(line)"
                @change="allocation.physical_entries = $event"
              />
            </details>
          </div>
          <div class="posting-repair-progress" :class="{ danger: !postingRepairLineComplete(line) }">
            已分配 {{ quantityNumber((line.allocations || []).reduce((sum,row) => sum + Number(row.base_qty || 0), 0)) }} / {{ line.stockable_display }}
          </div>
        </section>
      </div>
      <span slot="footer">
        <el-button size="small" @click="postingRepairVisible = false">取消</el-button>
        <el-button size="small" type="success" :disabled="!!postingRepairConflict" :loading="postingRepairSaving" @click="savePostingRepair">保存分配并重新检查</el-button>
      </span>
    </el-dialog>
  </div>
</template>

<script>
import inventoryViewHelpers from './inventoryViewHelpers'
import PagedRecordSelect from '@/components/common/PagedRecordSelect.vue'
import ReceiptPhysicalEntries from '@/components/purchase/ReceiptPhysicalEntries.vue'
import { cuttingUnitRole } from '@/utils/cutting-quantity.mjs'
import StocktakeFreezeAlert from '@/components/common/StocktakeFreezeAlert.vue'
import { listPendingReceipts, repairPostingReceiptAllocations, postPostingReceipt } from '@/api/erp/inventory'

export default {
  name: 'InventoryPostingView',
  components: { PagedRecordSelect, StocktakeFreezeAlert, ReceiptPhysicalEntries },
  props: {
    pageRoute: { type: Object, required: true },
    refreshInventory: { type: Function, required: true }
  },
  data() {
    return {
      postingRows: [],
      postingReqSeq: 0,
      postingStats: { posted_today: 0 },
      postingQuery: { dateRange: [], supplier_id: '', warehouse: '', keyword: '' },
      postingPagination: { page: 1, per_page: 10, total: 0 },
      selectedReceipt: null,
      postingDialogVisible: false,
      postingSubmitting: false,
      postingCandidate: null,
      postingRepairVisible: false,
      postingRepairCandidate: null,
      postingRepairSaving: false,
      postingRepairConflict: '',
      allocationKey: 0,
      postingLoading: false
    }
  },
  computed: {
    filteredPostingRows() {
      return this.postingRows
    },
    postedTodayCount() { return Number(this.postingStats.posted_today || 0) },
    totalDefectiveQty() { return this.postingRows.reduce((sum, row) => sum + row.items.filter(item => Number(item.defective_qty || 0) > 0).length, 0) }
  },
  watch: {
    'pageRoute.fullPath': {
      immediate: true,
      handler() {
        const query = this.pageRoute.query || {}
        if (query.receipt_id && query.keyword) {
          this.postingQuery.keyword = String(query.keyword)
          this.postingPagination.page = 1
        }
        this.loadPostingRows()
      }
    }
  },
  beforeDestroy() {
    ++this.postingReqSeq
  },
  methods: {
    ...inventoryViewHelpers,
    async loadPostingRows() {
      const seq = ++this.postingReqSeq
      this.postingLoading = true
      try {
        const res = await listPendingReceipts({
          page: this.postingPagination.page,
          per_page: this.postingPagination.per_page,
          keyword: this.postingQuery.keyword,
          warehouse_id: this.postingQuery.warehouse,
          supplier_id: this.postingQuery.supplier_id || undefined,
          date_from: this.postingQuery.dateRange?.[0] || '',
          date_to: this.postingQuery.dateRange?.[1] || ''
        })
        if (seq !== this.postingReqSeq) return
        this.postingRows = (res.data.data || []).map(this.mapReceipt)
        this.postingStats = res.data.stats || { posted_today: 0 }
        this.applyPagination(this.postingPagination, res.data)
        const targetId = Number(this.pageRoute.query?.receipt_id || this.selectedReceipt?.id || 0)
        this.selectedReceipt = this.postingRows.find(r => r.id === targetId) || null
        return true
      } catch (error) {
        if (seq === this.postingReqSeq) this.$message.error(error.userMessage || error.response?.data?.message || error.message || '列表加载失败，请重试。')
        return false
      } finally {
        if (seq === this.postingReqSeq) this.postingLoading = false
      }
    },
    searchPostingRows() {
      this.postingPagination.page = 1
      this.loadPostingRows()
    },
    resetPostingQuery() {
      this.postingQuery = { dateRange: [], supplier_id: '', warehouse: '', keyword: '' }
      this.searchPostingRows()
    },
    handlePostingSizeChange(size) {
      this.postingPagination.per_page = size
      this.postingPagination.page = 1
      this.loadPostingRows()
    },
    mapReceipt(row) {
      const items = (row.items || []).map(line => {
        const actualBase = Number(line.actual_base_qty ?? line.standard_base_qty ?? line.receipt_qty ?? 0)
        const qualifiedBase = Number(line.qualified_base_qty ?? line.qualified_qty ?? 0)
        const defectiveBase = Number(line.unqualified_base_qty ?? line.unqualified_qty ?? 0)
        const pending = Math.max(0, actualBase - qualifiedBase - defectiveBase)
        const baseUnit = line.base_unit_name_snapshot || line.item?.unit?.unit_name || ''
        const snapshot = {
          item_code: line.item?.item_code || '',
          actual_base_qty: actualBase,
          is_stock_item_snapshot: this.postingStockSnapshot(line.is_stock_item_snapshot),
          final_stockable_base_qty: line.final_stockable_base_qty ?? null
        }
        const policyIssue = this.postingPolicyIssue(snapshot)
        const stockableQty = policyIssue ? null : this.postingFrozenQuantity(snapshot.final_stockable_base_qty)
        const nonStockQty = policyIssue ? null : Math.max(0, actualBase - stockableQty)
        return {
          ...snapshot,
          id: line.id,
          item_id: line.item_id,
          item_code: line.item?.item_code || '',
          item_name: line.item?.item_name || '',
          item_spec: [line.item?.spec, line.item?.model].filter(Boolean).join(' / '),
          is_serial_managed: Boolean(line.item?.is_serial_managed),
          serial_tracking_mode: line.item?.serial_tracking_mode || (line.item?.is_serial_managed ? 'required' : 'none'),
          serial_text: line.serial_text || '',
          allocation_revision: line.allocation_revision,
          physical_profile: line.physical_profile || null,
          purchase_unit: line.purchase_unit,
          purchase_unit_name: line.purchase_unit_name_snapshot,
          allocations: (line.allocations || []).map(allocation => ({ ...allocation })),
          warehouse_id: line.warehouse_id,
          warehouse_name: line.warehouse?.warehouse_name || '',
          location_id: line.location_id,
          location_name: line.location?.location_name || '',
          batch_no: line.batch_no || '',
          stock_length_mm: line.stock_length_mm ? Number(line.stock_length_mm) : null,
          base_unit: baseUnit,
          qualified_qty: qualifiedBase,
          defective_qty: defectiveBase,
          pending_qty: pending,
          stockable_qty: stockableQty,
          non_stock_qty: nonStockQty,
          stockable_display: policyIssue ? '待校验' : `${this.quantityNumber(stockableQty)} ${baseUnit}`.trim(),
          non_stock_display: policyIssue ? '待校验' : `${this.quantityNumber(nonStockQty)} ${baseUnit}`.trim(),
          qualified_display: `${this.quantityNumber(qualifiedBase)} ${baseUnit}`.trim(),
          defective_display: `${this.quantityNumber(defectiveBase)} ${baseUnit}`.trim(),
          pending_display: `${this.quantityNumber(pending)} ${baseUnit}`.trim()
        }
      })
      const qualifiedQty = items.reduce((n, i) => n + i.qualified_qty, 0)
      const defectiveQty = items.reduce((n, i) => n + i.defective_qty, 0)
      const pendingQty = items.reduce((n, i) => n + i.pending_qty, 0)
      const policyUnknown = items.some(line => this.postingPolicyIssue(line))
      const stockableQty = policyUnknown ? null : items.reduce((n, line) => n + line.stockable_qty, 0)
      return {
        id: row.id || `item-${row.item_id}`,
        receipt_no: row.receipt_no,
        receipt_source_label: row.receipt_source_label || '--',
        receipt_source_no: row.receipt_source_no,
        related_order_no: row.receipt_source_type === 'replacement' ? row.order?.purchase_order_no : null,
        supplier_name: row.supplier?.supplier_name || '',
        receipt_date: row.receipt_date || '',
        qualified_qty: qualifiedQty,
        defective_qty: defectiveQty,
        pending_qty: pendingQty,
        stockable_qty: stockableQty,
        qualified_display: this.quantityBreakdown(items, 'qualified_qty'),
        defective_display: this.quantityBreakdown(items, 'defective_qty'),
        pending_display: this.quantityBreakdown(items, 'pending_qty'),
        stockable_display: policyUnknown ? '待校验' : this.quantityBreakdown(items, 'stockable_qty'),
        non_stock_display: policyUnknown ? '待校验' : this.quantityBreakdown(items, 'non_stock_qty'),
        posting_status: row.stock_post_status || 'pending',
        posting_eligibility: row.posting_eligibility || null,
        items
      }
    },
    selectReceipt(row) { if (row) this.selectedReceipt = row },
    showReceiptSource(row) {
      this.selectReceipt(row)
      this.$nextTick(() => this.$refs.receiptDetail.scrollIntoView({ block: 'nearest' }))
    },
    async resetPostingRows() {
      if (await this.loadPostingRows()) this.$message.success('待过账列表已刷新')
    },
    postingStatusType(status) {
      return ({ pending: 'warning', posted: 'success', failed: 'danger', cancelled: 'info' })[status] || 'info'
    },
    openPostingConfirm(row) {
      if (this.postingSubmitting) return
      this.selectReceipt(row)
      if (row.posting_status !== 'pending') return this.$message.warning('该到货单已过账，不能重复过账。')
      const blocked = this.postingBlockedReason(row)
      if (blocked) return this.$message.warning(blocked)
      this.postingCandidate = { ...row, items: row.items.map(item => ({ ...item })) }
      this.postingDialogVisible = true
    },
    postingStockSnapshot(value) {
      if (value === true || value === 1 || value === '1') return true
      if (value === false || value === 0 || value === '0') return false
      return null
    },
    postingFrozenQuantity(value) {
      if (typeof value !== 'number' && !(typeof value === 'string' && /^\d+(?:\.\d+)?$/.test(value.trim()))) return null
      const quantity = Number(value)
      return Number.isFinite(quantity) && quantity >= 0 ? quantity : null
    },
    postingPolicyIssue(line) {
      const name = line.item_code || '该物料'
      const stock = this.postingStockSnapshot(line.is_stock_item_snapshot)
      if (stock === null) return `${name} 库存管理要求待校验，请核对到货确认记录`
      const quantity = this.postingFrozenQuantity(line.final_stockable_base_qty)
      if (quantity === null || (stock === false && quantity !== 0)
        || !Number.isFinite(line.actual_base_qty) || quantity - line.actual_base_qty > 0.00000001) {
        return `${name} 实际入库数量待校验，请核对到货确认记录`
      }
      return ''
    },
    postingLineNeedsAllocation(line) {
      return this.postingStockSnapshot(line.is_stock_item_snapshot) === true
        && !this.postingPolicyIssue(line) && Number(line.stockable_qty) > 0
    },
    postingNotice(row) {
      const notices = (row && row.posting_eligibility && row.posting_eligibility.notices) || []
      return notices.map(notice => notice.message).filter(Boolean).join('；')
    },
    postingBlockedByDefect(row) {
      const code = row?.posting_eligibility?.reason_code
      return code ? code.startsWith('quality_pending_') : /不合格品处理/.test(this.postingBlockedReason(row) || '')
    },
    postingBlockedReason(row) {
      if (!row || row.posting_status !== 'pending') return row && row.posting_status !== 'pending' ? (row.posting_status === 'not_required' ? '该到货单无需库存过账' : '该到货单已过账') : ''
      if (row.posting_eligibility && row.posting_eligibility.can_post === false) return row.posting_eligibility.reason_text || '到货入库资料不完整'
      const unknown = (row.items || []).find(line => this.postingPolicyIssue(line))
      if (unknown) return this.postingPolicyIssue(unknown)
      if (!(row.items || []).some(line => this.postingLineNeedsAllocation(line))) return '本次没有需要进入正常库存的数量，无需库存过账'
      const missing = (row.items || []).find(item => this.postingLineNeedsAllocation(item) && !(item.allocations || []).length)
      if (missing) return `${missing.item_code || '该物料'} 尚未完成入库库位分配`
      const incomplete = row.items.find(line => this.postingLineNeedsAllocation(line) && line.physical_profile &&
        line.allocations.some(allocation => !allocation.physical_entries?.length))
      return incomplete ? `${incomplete.item_code || '该物料'} 尚未登记分配库位的实物明细` : ''
    },
    openPostingRepair(row) {
      this.selectReceipt(row)
      const unknown = (row.items || []).find(line => this.postingPolicyIssue(line))
      if (unknown) return this.$message.warning(this.postingBlockedReason(row) || this.postingPolicyIssue(unknown))
      const candidate = JSON.parse(JSON.stringify(row))
      candidate.items = (candidate.items || []).filter(line => this.postingLineNeedsAllocation(line)).map(line => ({
        ...line,
        allocations: (line.allocations || []).length ? line.allocations.map(allocation => ({
          ...allocation,
          serial_nos: allocation.serial_nos || [],
          showEntries: !allocation.physical_entries?.length,
          physical_entries: allocation.physical_entries || []
        })) : [this.newPostingAllocation(line.stockable_qty)]
      }))
      if (!candidate.items.length) return this.$message.warning('该到货单没有需要补充分配的库存物料。')
      this.postingRepairCandidate = candidate
      this.postingRepairConflict = ''
      this.postingRepairVisible = true
    },
    physicalCountUnit(line) {
      const profile = line.physical_profile
      if (['length_piece', 'area_piece'].includes(cuttingUnitRole(profile))) return line.base_unit || profile.unit_name || '件'
      if (['length_piece', 'area_piece'].includes(cuttingUnitRole(line.purchase_unit))) return line.purchase_unit_name || line.purchase_unit.unit_name
      return '件'
    },
    newPostingAllocation(quantity) {
      return { localKey: 'new-' + (++this.allocationKey), warehouse_id: null, location_id: null, base_qty: quantity, serial_nos: [], physical_entries: [], showEntries: true }
    },
    addPostingRepairAllocation(line) {
      line.allocations.push(this.newPostingAllocation())
    },
    removePostingRepairAllocation(line, index) {
      if (line.allocations.length > 1) line.allocations.splice(index, 1)
    },
    postingSerialAssignedElsewhere(line, current, serial) {
      return (line.allocations || []).some(allocation => allocation !== current && (allocation.serial_nos || []).includes(serial))
    },
    postingRepairLineComplete(line) {
      if (!this.postingLineNeedsAllocation(line)) return false
      const allocations = line.allocations || []
      if (!allocations.length || allocations.some(row => !row.warehouse_id || !row.location_id || Number(row.base_qty || 0) <= 0)) return false
      const allocated = allocations.reduce((sum, row) => sum + Number(row.base_qty || 0), 0)
      if (Math.abs(allocated - line.stockable_qty) > 0.00000001) return false
      if (line.serial_tracking_mode !== 'none' && this.serialNumberList(line.serial_text).length) {
        const assigned = allocations.reduce((all, row) => all.concat(row.serial_nos || []), [])
        if (new Set(assigned).size !== assigned.length || assigned.length !== this.serialNumberList(line.serial_text).length) return false
        if (allocations.some(row => (row.serial_nos || []).length !== Math.round(Number(row.base_qty || 0)))) return false
      }
      return true
    },
    async savePostingRepair() {
      const row = this.postingRepairCandidate
      if (!row || !(row.items || []).length || this.postingRepairSaving || this.postingRepairConflict) return
      const missingEntries = row.items.find(line => line.physical_profile && line.allocations.some(allocation => !allocation.physical_entries.length))
      if (missingEntries) return this.$message.warning((missingEntries.item_code || '该物料') + ' 请补齐每个分配库位的实物尺寸。')
      const invalid = row.items.find(line => !this.postingRepairLineComplete(line))
      if (invalid) return this.$message.warning(`请完整分配 ${invalid.item_code || '物料'} 的仓库、库位和数量。`)
      this.postingRepairSaving = true
      try {
        await repairPostingReceiptAllocations(row.id, {
          items: row.items.map(line => ({
            receipt_item_id: line.id,
            expected_revision: line.allocation_revision,
            allocations: line.allocations.map(allocation => ({
              warehouse_id: allocation.warehouse_id,
              location_id: allocation.location_id,
              base_qty: allocation.base_qty,
              serial_nos: allocation.serial_nos || [],
              physical_entries: allocation.physical_entries.map(entry => ({ dimensions: { ...entry.dimensions } }))
            }))
          }))
        })
        this.postingRepairVisible = false
        this.$message.success('入库分配已补充，正在重新检查过账条件。')
        await this.loadPostingRows()
        const refreshed = this.postingRows.find(item => Number(item.id) === Number(row.id))
        if (refreshed) this.selectedReceipt = refreshed
      } catch (error) {
        if (error.response?.status === 409 && row === this.postingRepairCandidate) {
          // 保留弹窗里的原版本及本地输入，只更新背后的列表，避免以新版本重放旧内容。
          this.postingRepairConflict = (error.userMessage || '入库分配已变化。') + '本次未保存，填写内容已保留。请核对后关闭弹窗，从最新列表重新打开。'
          this.$message.error(this.postingRepairConflict)
          await this.loadPostingRows()
          return
        }
        this.$message.error(error.userMessage || '入库分配保存失败')
      } finally {
        this.postingRepairSaving = false
      }
    },
    postingAllocationSummary(line) {
      if (this.postingPolicyIssue(line)) return '待校验'
      if (line.is_stock_item_snapshot === false || line.stockable_qty === 0) return '无需入库'
      const allocations = line.allocations || []
      if (!allocations.length) return `${line.warehouse_name || '-'} / ${line.location_name || '-'}`
      return `${allocations.length} 个库位 / ${allocations.reduce((sum, row) => sum + Number(row.base_qty || 0), 0)} ${line.base_unit}`
    },
    quantityBreakdown(items, keys) {
      const fields = Array.isArray(keys) ? keys : [keys]
      const groups = items.reduce((map, item) => {
        const unit = item.base_unit || '基本单位'
        const qty = fields.reduce((sum, key) => sum + Number(item[key] || 0), 0)
        map[unit] = Number(map[unit] || 0) + qty
        return map
      }, {})
      const nonZero = Object.entries(groups).filter(([, qty]) => Number(qty) !== 0)
      if (!nonZero.length) return '0'
      return nonZero.map(([unit, qty]) => `${this.quantityNumber(qty)} ${unit}`).join(' + ')
    },
    async confirmPosting() {
      const row = this.postingCandidate
      if (!row || !this.postingDialogVisible || this.postingSubmitting) return
      if (row.posting_status !== 'pending') {
        this.postingDialogVisible = false
        return this.$message.warning('该到货单已过账，不能重复过账。')
      }
      const blocked = this.postingBlockedReason(row)
      if (blocked) return this.$message.warning(blocked)
      if (row.items.some(item => this.postingLineNeedsAllocation(item) && !String(item.batch_no || '').trim())) return this.$message.warning('库存物料缺少批次号，不能过账。')
      // 锁住请求和列表回刷之间的旧入口，跨页面的重复过账仍由服务端锁内校验拦截。
      this.postingSubmitting = true
      try {
        await postPostingReceipt(row.id)
        this.postingDialogVisible = false
        this.postingCandidate = null
        this.$message.success('库存过账完成：已生成库存流水并更新库存余额。')
        await this.loadPostingRows()
        await this.refreshInventory(true)
      } catch (error) {
        if ((error.userMessage || '').includes('已过账')) {
          this.postingDialogVisible = false
          this.postingCandidate = null
          await this.loadPostingRows()
        }
        this.$message.error(error.userMessage || '库存过账失败')
      } finally {
        this.postingSubmitting = false
      }
    }
  }
}
</script>

<style scoped src="./inventory-board.css"></style>
<style scoped>
.posting-metrics {
  grid-template-columns: repeat(3, minmax(0, 1fr));
}
.posting-metrics article {
  min-width: 0;
  overflow-wrap: anywhere;
}
.posting-filter {
  display: grid;
  grid-template-columns: minmax(0, 1.55fr) repeat(3, minmax(0, 1fr)) auto;
  align-items: center;
}
.posting-filter label {
  min-width: 0;
}
.posting-filter .el-date-editor,
.posting-filter .el-input,
.posting-filter .paged-record-select {
  flex: 1;
  min-width: 0;
  width: 100%;
}
.posting-filter-actions {
  display: flex;
}
.posting-view .head-actions .el-button--success {
  color: #008b4b;
  background: #f0fdf4;
  border-color: #bbf7d0;
}
.posting-view .head-actions .el-button--success:hover {
  color: #fff;
  background: #008b4b;
  border-color: #008b4b;
}
.posting-layout ::v-deep .el-table__empty-block {
  position: sticky;
  left: 0;
  max-width: 100%;
}
.posting-layout ::v-deep .el-table__empty-text {
  width: auto;
  line-height: 1.6;
}
.posting-layout ::v-deep .cell {
  padding-inline: 6px;
  overflow-wrap: anywhere;
  white-space: normal;
}
.receipt-meta {
  display: block;
  color: #64748b;
}
.posting-layout .detail-dl dd {
  min-width: 0;
  overflow-wrap: anywhere;
}
.posting-layout .row-actions-wide {
  gap: 6px;
  flex-wrap: nowrap;
}
.posting-layout .row-actions-wide .el-button {
  margin: 0;
  padding-inline: 4px;
}
.posting-layout .row-actions-wide .el-button--text {
  color: #008b4b;
  padding-inline: 0;
}
@media (max-width: 1800px) {
  .posting-layout {
    grid-template-columns: minmax(0, 1fr);
  }
}
@media (max-width: 1320px) {
  .posting-filter {
    grid-template-columns: minmax(0, 1.15fr) minmax(0, 1fr) auto;
  }
  .posting-filter label:nth-child(3) {
    grid-column: 1;
  }
}
@media (max-width: 920px) {
  .posting-filter {
    grid-template-columns: minmax(0, 1fr);
  }
}
@media (max-width: 660px) {
  .posting-metrics {
    grid-template-columns: minmax(0, 1fr);
  }
}
</style>
