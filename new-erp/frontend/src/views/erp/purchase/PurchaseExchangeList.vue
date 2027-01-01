<template>
  <section class="exchange-list">
    <div class="crumb">采购管理&emsp;/&emsp;不合格品处理&emsp;/&emsp;<b>采购换货单</b></div>
    <div class="page-actions">
      <el-button v-if="$can('purchase.quality.view')" size="small" icon="el-icon-back" @click="$router.push('/purchase/defects')">返回不合格品处理</el-button>
      <el-button size="small" icon="el-icon-refresh" @click="load">刷新</el-button>
    </div>

    <section>
      <div class="erp-page-tip">
        <i class="el-icon-info" />
        <span>替换到货不新增应付，库存物料按原采购成本入库。</span>
      </div>
      <div class="stats">
        <div v-for="card in statCards" :key="card.key" class="stat-card">
          <i :class="card.icon" :style="{color:card.color,background:card.bg}" />
          <span>{{ card.label }}<b>{{ stats[card.key] || 0 }}</b></span>
        </div>
      </div>
      <div class="filters">
        <label>管理类型<el-select v-model="query.management_scope" size="small" clearable placeholder="全部管理类型" @change="search"><el-option v-for="scope in scopeOptions" :key="scope.value" :label="scope.label" :value="scope.value" /></el-select></label><label>换货单号<el-input v-model="query.exchange_no" size="small" placeholder="请输入换货单号" clearable /></label>
        <label>原到货单号<el-input v-model="query.source_receipt_no" size="small" placeholder="请输入原到货单号" clearable /></label>
        <label>采购订单号<el-input v-model="query.purchase_order_no" size="small" placeholder="请输入采购订单号" clearable /></label>
        <label>供应商<paged-record-select v-model="query.supplier_id" entity="suppliers" title="选择供应商" placeholder="请选择供应商" /></label>
        <label>物料/SKU<el-input v-model="query.keyword" size="small" placeholder="请输入物料名称或SKU" clearable /></label>
        <label>状态<el-select v-model="query.current_step" size="small" clearable placeholder="请选择状态"><el-option v-for="o in stepOptions" :key="o.value" :label="o.label" :value="o.value" /></el-select></label>
        <label class="date">日期<el-date-picker v-model="query.dateRange" size="small" type="daterange" range-separator="~" start-placeholder="开始日期" end-placeholder="结束日期" value-format="yyyy-MM-dd" /></label>
        <div class="filter-buttons"><el-button size="small" type="success" @click="search">查询</el-button><el-button size="small" @click="reset">重置</el-button></div>
      </div>
      <div class="table-card">
        <el-table v-loading="loading" :data="rows" border size="mini" empty-text="暂无采购换货单">
          <el-table-column label="换货单 / 处理单" min-width="120">
            <template slot-scope="{row}">
              <strong>{{ row.exchange_no }}</strong>
              <div class="secondary">{{ row.handling && row.handling.handling_no || '--' }}</div>
              <el-tag size="mini" :type="row.management_scope === 'office' ? 'info' : 'success'">{{ scopeLabel(row.management_scope) }}</el-tag>
            </template>
          </el-table-column>
          <el-table-column label="原订单 / 到货单" min-width="120">
            <template slot-scope="{row}">
              <div>{{ row.purchase_order && row.purchase_order.purchase_order_no || '--' }}</div>
              <div class="secondary">{{ row.source_receipt && row.source_receipt.receipt_no || '--' }}</div>
            </template>
          </el-table-column>
          <el-table-column label="物料 / 供应商" min-width="104">
            <template slot-scope="{row}">
              <div>{{ row.item && row.item.item_name || '--' }}</div>
              <span class="secondary">{{ row.supplier && row.supplier.supplier_name || '--' }}</span>
            </template>
          </el-table-column>
          <el-table-column label="换货数量" min-width="72" align="right">
            <template slot-scope="{row}">{{ qty(row.exchange_base_qty) }} {{ row.base_unit_name_snapshot }}</template>
          </el-table-column>
          <el-table-column label="物流 / 替换到货单" min-width="128">
            <template slot-scope="{row}">
              <div class="shipment-status">
                <span :class="tone(row.returned_at)">{{ row.returned_at ? '已退回' : '待退回' }}</span>
                <span :class="tone(hasReplacementShipped(row))">{{ hasReplacementShipped(row) ? '已补发' : '待补发' }}</span>
              </div>
              <router-link v-if="receiptRoute(row.replacement_receipt)" :to="receiptRoute(row.replacement_receipt)">{{ row.replacement_receipt.receipt_no }}</router-link>
              <span v-else>{{ row.replacement_receipt && row.replacement_receipt.receipt_no || '--' }}</span>
            </template>
          </el-table-column>
          <el-table-column label="节点 / 更新时间" min-width="108">
            <template slot-scope="{row}">
              <strong>{{ stepText(row.current_step) }}</strong>
              <div class="secondary">{{ dateTime(row.updated_at) }}</div>
            </template>
          </el-table-column>
          <el-table-column label="操作" width="64" fixed="right" align="center">
            <template slot-scope="{row}">
              <el-button type="text" size="mini" @click="$router.push(`/purchase/exchanges/${row.id}`)">{{ row.current_step === 'completed' || !$can('purchase.exchange.manage') ? '查看' : '处理' }}</el-button>
            </template>
          </el-table-column>
        </el-table>
        <div class="pager">
          <span>共 {{ pagination.total }} 条</span>
          <el-pagination background small layout="sizes, prev, pager, next, jumper" :page-sizes="[10,20,50,100]" :current-page.sync="pagination.page" :page-size.sync="pagination.per_page" :total="pagination.total" @current-change="load" @size-change="sizeChange" />
        </div>
      </div>
    </section>
  </section>
</template>

<script>
import { createTabRefreshMixin } from '@/mixins/tabRefresh'
import PagedRecordSelect from '@/components/common/PagedRecordSelect.vue'
import { erpDateTime } from '../../../utils/dateTime'
import { purchaseScopes, purchaseScopeLabel } from '@/utils/purchaseManagementScope.mjs'
import { listPurchaseExchangeOrders } from '@/api/erp/purchase'
import { purchaseReceiptRoute } from '@/utils/purchaseDocumentAccess'
export default {
  mixins: [createTabRefreshMixin(function () {
    if (!this.loading) this.load()
  })],
  components: { PagedRecordSelect },
  name: 'PurchaseExchangeList',
  data() { return { loading:false, listRevision:0, rows:[], stats:{}, query:{management_scope:'',exchange_no:'',source_receipt_no:'',purchase_order_no:'',supplier_id:'',keyword:'',current_step:'',dateRange:[]}, pagination:{page:1,per_page:10,total:0}, statCards:[{key:'pending_original_return',label:'待原货退回',icon:'el-icon-position',color:'#ee9d22',bg:'#fff1d9'},{key:'supplier_receipt_pending',label:'待供应商收货',icon:'el-icon-truck',color:'#008b4b',bg:'#f0fdf4'},{key:'pending_replacement_shipment',label:'待补发',icon:'el-icon-s-promotion',color:'#37a64a',bg:'#e7f7ea'},{key:'pending_replacement_acceptance',label:'待替换品验收',icon:'el-icon-s-claim',color:'#7255d9',bg:'#f0ebff'},{key:'completed',label:'已完成',icon:'el-icon-circle-check',color:'#2ab0aa',bg:'#e4f8f6'}], stepOptions:[{value:'pending_original_return',label:'待原货退回'},{value:'supplier_receipt_pending',label:'待供应商收货'},{value:'pending_replacement_shipment',label:'待补发'},{value:'replacement_in_transit',label:'替换品运输中'},{value:'pending_replacement_acceptance',label:'替换品待验收'},{value:'completed',label:'已完成'}] } },
  computed:{scopeOptions(){return purchaseScopes}},
  created(){ this.load() },
  methods: {
    scopeLabel: purchaseScopeLabel,
    receiptRoute(receipt) { return purchaseReceiptRoute(receipt, this.$can, true) },
    async load() {
      const revision = ++this.listRevision
      this.loading = true
      try {
        const r = await listPurchaseExchangeOrders({
          ...this.query,
          page: this.pagination.page,
          per_page: this.pagination.per_page,
          date_from: this.query.dateRange?.[0],
          date_to: this.query.dateRange?.[1]
        })
        if (revision !== this.listRevision) return
        this.stats = r.data.stats || {}
        const p = r.data.data || {}
        this.rows = p.data || []
        this.pagination.total = Number(p.total || 0)
        this.pagination.page = Number(p.current_page || 1)
      } catch (error) {
        if (revision !== this.listRevision || this._isDestroyed || this._inactive || error.code === 'ERR_CANCELED') return
        this.$message.error(error.userMessage || '采购换货单加载失败')
      } finally {
        if (revision === this.listRevision) this.loading = false
      }
    },
    search() { this.pagination.page = 1; this.load() },
    reset() {
      this.query = { management_scope: '', exchange_no: '', source_receipt_no: '', purchase_order_no: '', supplier_id: '', keyword: '', current_step: '', dateRange: [] }
      this.search()
    },
    sizeChange(v) { this.pagination.per_page = v; this.search() },
    qty(v) { return Number(v || 0).toLocaleString('zh-CN', { maximumFractionDigits: 8 }) },
    dateTime(v) { return v ? erpDateTime(v, 19) : '--' },
    tone(v) { return v ? 'ok' : 'wait' },
    hasReplacementShipped(row) {
      return Boolean(row.replacement_shipped_at || row.replacement_receipt_id || row.replacement_receipt || ['replacement_in_transit', 'pending_replacement_acceptance', 'completed'].includes(row.current_step))
    },
    stepText(v) { return this.stepOptions.find(step => step.value === v)?.label || v || '--' }
  }
}
</script>

<style scoped>
.exchange-list {
  box-sizing: border-box;
  width: 100%;
  min-width: 0;
  min-height: calc(100vh - 52px);
  padding: 14px 18px;
  background: #f7f8fa;
  color: #27323b;
}
.crumb {
  min-height: 28px;
  color: #6e7a85;
  font-size: 12px;
}
.page-actions {
  min-height: 48px;
  display: flex;
  flex-wrap: wrap;
  gap: 10px;
  align-items: center;
  border-bottom: 1px solid #e6eaed;
  margin-bottom: 14px;
}
.stats,
.filters {
  display: grid;
  grid-template-columns: repeat(5, minmax(0, 1fr));
  gap: 14px;
}
.stat-card,
.filters,
.table-card {
  box-sizing: border-box;
  min-width: 0;
  background: #fff;
  border: 1px solid #dde4e8;
  border-radius: 4px;
}
.stat-card {
  min-height: 76px;
  padding: 10px 16px;
  display: flex;
  align-items: center;
  gap: 14px;
}
.stat-card i {
  width: 42px;
  height: 42px;
  flex: 0 0 42px;
  border-radius: 50%;
  display: grid;
  place-items: center;
  font-size: 22px;
}
.stat-card span {
  min-width: 0;
  font-size: 12px;
  overflow-wrap: anywhere;
}
.stat-card b {
  display: block;
  margin-top: 4px;
  font-size: 22px;
}
.filters {
  margin: 12px 0;
  padding: 14px 16px;
}
.filters label {
  min-width: 0;
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: 6px;
  font-size: 12px;
  font-weight: 600;
}
.filters .date {
  grid-column: span 2;
}
.filters .date .el-date-editor {
  width: 100%;
}
.filter-buttons {
  align-self: end;
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
}
.filter-buttons .el-button + .el-button {
  margin-left: 0;
}
.table-card ::v-deep .cell {
  padding: 0 6px;
  line-height: 21px;
  overflow-wrap: anywhere;
}
.table-card ::v-deep .el-table__fixed-right {
  background: #fff;
}
.shipment-status {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  column-gap: 8px;
}
.table-card a,
.table-card .el-button--text,
.ok {
  color: #008b4b;
}
.secondary {
  color: #64748b;
}
.wait {
  color: #d97706;
}
.pager {
  min-height: 48px;
  padding: 0 14px;
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  flex-wrap: wrap;
}
.pager ::v-deep .el-pagination {
  display: flex;
  flex-wrap: wrap;
  min-width: 0;
  row-gap: 6px;
}
@media (max-width: 1400px) {
  .filters {
    grid-template-columns: repeat(4, minmax(0, 1fr));
  }
}
@media (max-width: 1180px) {
  .exchange-list {
    padding: 12px;
  }
  .stats,
  .filters {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
}

@media (max-width: 780px) {
  .filters {
    grid-template-columns: minmax(0, 1fr);
  }
  .filters .date {
    grid-column: auto;
  }
  .page-actions {
    height: auto;
    gap: 8px;
    padding: 10px 0;
  }
}
</style>
