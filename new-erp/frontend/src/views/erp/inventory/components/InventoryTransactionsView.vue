<template>
  <div>
    <section class="inventory-view">
      <div class="page-head">
        <div>
          <div class="head-left">
            <span class="head-icon"><i :class="'el-icon-tickets'" /></span>
            <div class="head-title-wrap">
              <div class="title-row">
                <h1 class="page-title">库存流水</h1>
                <el-tag size="small" type="success" effect="plain" class="head-tag total-tag">共 {{ txPagination.total }} 条流水记录</el-tag>

              </div>
            </div>
          </div>

        </div>
        <div class="head-actions">
          <el-button size="small" icon="el-icon-refresh" class="btn-refresh" @click="loadTransactions()">刷新</el-button>
          <el-button v-if="$can('inventory.adjustment.create')" size="small" type="success" class="btn-theme-create" icon="el-icon-plus" @click="openAdjustmentDrawer()">手工调整</el-button>
        </div>
      </div>

      <div class="erp-page-tip">
        <i class="el-icon-info" />
        <span>库存流水为库存变化唯一依据，生成后只读不可编辑或删除；手工调整按审批设置办理，无需审批且有过账权限时提交即过账，后续反过账只能通过反向事务处理。</span>
      </div>

      <div class="metric-grid four">
        <article><i class="el-icon-download green" /><span>今日入库流水</span><strong>{{ transactionStats.today_in_count }}</strong></article>
        <article><i class="el-icon-refresh orange" /><span>今日调整流水</span><strong>{{ transactionStats.today_adjust_count }}</strong></article>
        <article><i class="el-icon-time orange" /><span>待过账调整</span><strong>{{ transactionStats.pending_adjustment_count }}</strong></article>
        <article><i class="el-icon-refresh-left neutral" /><span>今日出库流水</span><strong>{{ transactionStats.today_out_count || 0 }}</strong></article>
      </div>

      <section class="filter-panel tx-filter">
        <label>事务类型
          <el-select v-model="txQuery.type" size="small" clearable placeholder="全部">
            <el-option label="期初入库" value="opening_inbound" />
            <el-option label="采购到货入库" value="purchase_receipt_posting" />
            <el-option label="不合格品转合格补入库" value="purchase_receipt_quality_release" />
            <el-option label="采购成本补差" value="purchase_receipt_cost_adjustment" />
            <el-option label="手工库存调整" value="manual_adjustment" />
            <el-option label="库存调拨" value="inventory_transfer" />
          </el-select>
        </label>
        <label>来源单号<el-input v-model="txQuery.sourceNo" size="small" placeholder="请输入来源单号" /></label>
        <label>物料编码/名称<el-input v-model="txQuery.keyword" size="small" placeholder="支持编码/名称查询" /></label>
        <label>仓库<paged-record-select v-model="txQuery.warehouse" entity="warehouses" title="选择仓库" placeholder="全部" @change="txQuery.location = ''" /></label>
        <label>库位<paged-record-select v-model="txQuery.location" entity="locations" :params="{ warehouse_id: txQuery.warehouse || undefined }" title="选择库位" placeholder="全部" /></label>
        <label>批次号<el-input v-model="txQuery.batch" size="small" placeholder="请输入批次号" /></label>
        <label>过账日期<el-date-picker v-model="txQuery.dateRange" type="daterange" size="small" range-separator="至" start-placeholder="开始日期" end-placeholder="结束日期" value-format="yyyy-MM-dd" /></label>
        <div class="filter-actions">
          <el-button size="small" type="success" @click="searchTransactions">查询</el-button>
          <el-button size="small" @click="resetTxQuery">重置</el-button>
        </div>
        <el-tag v-if="txQuery.itemId" size="small" type="success" closable @close="clearTxItemFilter">当前仅看指定物料流水（{{ txQuery.keyword || `物料ID #${txQuery.itemId}` }}）</el-tag>
      </section>

      <div class="disabled-legend">事务类型图例：
        <b class="green-text">期初入库</b>
        <b class="green-text">采购到货入库</b>
        <b class="manual-adjustment">手工库存调整</b>
      </div>

      <section class="tx-layout">
        <div class="table-card">
          <el-table class="transaction-table" :data="filteredTransactions" size="mini" border>
            <el-table-column label="流水号 / 事务类型" min-width="164">
              <template slot-scope="{ row }">
                <strong>{{ row.tx_no }}</strong>
                <div :class="{ 'manual-adjustment': row.transaction_type === 'manual_adjustment', 'green-text': ['purchase_receipt_posting', 'opening_inbound'].includes(row.transaction_type) }">
                  {{ row.transaction_type_text }}
                </div>
              </template>
            </el-table-column>
            <el-table-column label="来源单号 / 批次号" min-width="150">
              <template slot-scope="{ row }">
                <div>{{ row.source_no || '—' }}</div>
                <div class="tx-sub">{{ row.batch_no || '—' }}</div>
              </template>
            </el-table-column>
            <el-table-column label="物料编码 / 名称" min-width="152">
              <template slot-scope="{ row }">
                <strong>{{ row.item_code }}</strong>
                <div>{{ row.item_name }}</div>
              </template>
            </el-table-column>
            <el-table-column label="仓库 / 库位" min-width="110">
              <template slot-scope="{ row }">
                <div>{{ row.warehouse_name || '—' }}</div>
                <div class="tx-sub">{{ row.location_name || '—' }}</div>
              </template>
            </el-table-column>
            <el-table-column prop="change_qty" label="变动" min-width="105" align="right">
              <template slot-scope="{ row }">
                <span :class="row.change_qty >= 0 ? 'green-text' : 'red-text'">{{ row.change_qty > 0 ? '+' : '' }}{{ row.change_qty }} {{ row.unit }}</span>
                <div v-if="row.change_length_m !== null" class="measure-strong">{{ signedMeters(row.change_length_m) }}</div>
              </template>
            </el-table-column>
            <el-table-column label="库位结存" min-width="105" align="right">
              <template slot-scope="{ row }">
                {{ row.balance_qty }} {{ row.unit }}
                <div v-if="row.balance_after_length_m !== null" class="measure-strong">{{ meters(row.balance_after_length_m) }}</div>
              </template>
            </el-table-column>
            <el-table-column v-if="$can('inventory.amount.view')" label="金额" min-width="102" align="right">
              <template slot-scope="{ row }">{{ row.cost_amount == null ? '—' : '¥' + money(row.cost_amount) }}</template>
            </el-table-column>
            <el-table-column label="经办人 / 状态" min-width="96">
              <template slot-scope="{ row }">
                <div>{{ row.posted_by_name }}</div>
                <el-tag size="mini" type="success">{{ row.posting_status_text }}</el-tag>
              </template>
            </el-table-column>
            <el-table-column prop="posted_at" label="过账时间" width="102" />
          </el-table>

          <div class="table-footer">
            <span />
            <el-pagination background small layout="total, sizes, prev, pager, next" :page-sizes="[10, 20, 50, 100]" :current-page.sync="txPagination.page" :page-size.sync="txPagination.per_page" :total="txPagination.total" @current-change="loadTransactions" @size-change="handleTxSizeChange" />
          </div>

        </div>
      </section>
    </section>
  </div>
</template>

<script>
import inventoryViewHelpers from './inventoryViewHelpers'
import PagedRecordSelect from '@/components/common/PagedRecordSelect.vue'
import { listInventoryTransactions } from '@/api/erp/inventory'

export default {
  name: 'InventoryTransactionsView',
  components: { PagedRecordSelect },
  props: {
    pageRoute: { type: Object, required: true }
  },
  data() {
    return {
      txQuery: { type: '', sourceNo: '', keyword: '', warehouse: '', location: '', batch: '', dateRange: [], itemId: null },
      txPagination: { page: 1, per_page: 10, total: 0 },
      transactionStats: { today_in_count: 0, today_adjust_count: 0, pending_adjustment_count: 0, reversed_count: 0 },
      transactions: [],
      transactionReqSeq: 0,
      transactionLoading: false
    }
  },
  computed: {
    filteredTransactions() {
      return this.transactions
    }
  },
  watch: {
    'pageRoute.fullPath': { immediate: true, handler() { this.loadTransactions() } }
  },
  beforeDestroy() {
    ++this.transactionReqSeq
  },
  methods: {
    ...inventoryViewHelpers,
    async loadTransactions() {
      const seq = ++this.transactionReqSeq
      this.transactionLoading = true
      try {
        const routeItemId = Number(this.pageRoute.query.item_id || 0) || null
        if (routeItemId) this.txQuery.itemId = routeItemId
        const res = await listInventoryTransactions({
          view: 'lines',
          page: this.txPagination.page,
          per_page: this.txPagination.per_page,
          transaction_type: this.txQuery.type,
          source_no: this.txQuery.sourceNo,
          keyword: this.txQuery.keyword,
          item_id: this.txQuery.itemId,
          warehouse_id: this.txQuery.warehouse,
          location_id: this.txQuery.location,
          batch_no: this.txQuery.batch,
          date_from: this.txQuery.dateRange?.[0] || '',
          date_to: this.txQuery.dateRange?.[1] || ''
        })
        if (seq !== this.transactionReqSeq) return
        this.transactions = (res.data.data || []).map(this.mapTransactionLine)
        this.applyPagination(this.txPagination, res.data)
        this.transactionStats = { ...this.transactionStats, ...(res.data.stats || {}) }
      } catch (error) {
        if (seq === this.transactionReqSeq) this.$message.error(error.userMessage || '列表加载失败，请重试。')
      } finally {
        if (seq === this.transactionReqSeq) this.transactionLoading = false
      }
    },
    clearTxItemFilter() {
      this.txQuery.itemId = null
      this.txQuery.keyword = ''
      if (this.$route.query && (this.$route.query.item_id || this.$route.query.item_code)) {
        this.$router.replace({ path: '/inventory/transactions', query: {} })
        return
      }
      this.searchTransactions()
    },
    searchTransactions() {
      this.txPagination.page = 1
      this.loadTransactions()
    },
    resetTxQuery() {
      this.txQuery = { type: '', sourceNo: '', keyword: this.pageRoute.query.item_code || '', warehouse: '', location: '', batch: '', dateRange: [], itemId: Number(this.pageRoute.query.item_id || 0) || null }
      this.searchTransactions()
    },
    handleTxSizeChange(size) {
      this.txPagination.per_page = size
      this.txPagination.page = 1
      this.loadTransactions()
    },
    openAdjustmentDrawer() { this.$emit('open-adjustment') }
  }
}
</script>

<style scoped src="./inventory-board.css"></style>
<style scoped>
.manual-adjustment {
  color: #b45309;
}
.transaction-table ::v-deep .cell {
  padding-inline: 6px;
  line-height: 1.6;
  font-variant-numeric: tabular-nums;
  word-break: normal;
  overflow-wrap: anywhere;
}
.tx-sub {
  color: #64748b;
}
.tx-filter > label {
  min-width: 0;
  max-width: 100%;
}
.tx-filter .el-date-editor {
  width: 260px;
}
.filter-actions {
  display: inline-flex;
  flex-wrap: nowrap;
  gap: 8px;
  flex-shrink: 0;
}
.filter-actions .el-button {
  margin: 0;
  white-space: nowrap;
  flex-shrink: 0;
}
</style>
