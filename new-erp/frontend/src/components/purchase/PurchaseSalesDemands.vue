<template>
  <section v-loading="loading" class="purchase-sales-demands">
    <div class="purchase-sales-demands__filters">
      <el-input v-model="keyword" size="small" clearable placeholder="订单号 / 客户 / 物料 / 定制说明" prefix-icon="el-icon-search" @keyup.enter.native="search" @clear="search" />
      <el-checkbox v-model="specialOnly" @change="search">仅看定制需求</el-checkbox>
      <el-button size="small" type="success" icon="el-icon-search" @click="search">搜索</el-button>
      <el-button size="small" icon="el-icon-refresh" @click="reset">重置</el-button>
    </div>
    <el-alert v-if="error" :title="error" type="warning" :closable="false" show-icon />
    <div v-if="$can('purchase.request.create')" class="purchase-sales-demands__batch">
      <span v-if="selected.length">已选 {{ selected[0].sales_order_no }} 共 {{ selected.length }} 项</span>
      <span v-else>同一销售订单的待采需求可跨页合并</span>
      <el-button size="small" :disabled="!selected.length" @click="selected = []">清空已选</el-button>
      <el-button size="small" type="success" icon="el-icon-plus" :disabled="!selected.length || loading || !!error" @click="mergeRequest">合并转采购申请</el-button>
    </div>
    <purchase-sales-custom-context :rows="rows" title="">
      <template slot="action" slot-scope="{ row }">
        <div v-if="$can('purchase.request.create')" class="purchase-sales-demands__actions">
          <el-checkbox
            :value="selectedIds.has(row.fulfillment_id)"
            :disabled="!canRequest(row) || otherOrder(row)"
            @change="toggleDemand(row, $event)"
          >{{ otherOrder(row) ? '不同订单请分开办理' : '勾选' }}</el-checkbox>
          <el-button size="mini" type="success" plain icon="el-icon-plus" :disabled="!canRequest(row)" @click="createRequest(row)">转采购申请</el-button>
        </div>
      </template>
    </purchase-sales-custom-context>
    <el-empty v-if="!loading && !error && !rows.length" description="暂无销售外购待采需求" :image-size="72" />
    <el-pagination background :current-page="page" :page-size="perPage" :total="total" :page-sizes="[10, 20, 50]" layout="total, prev, pager, next, sizes" @current-change="changePage" @size-change="changeSize" />
  </section>
</template>

<script>
import { listPurchaseSalesDemands } from '@/api/erp/purchase'
import PurchaseSalesCustomContext from './PurchaseSalesCustomContext.vue'

export default {
  components: { PurchaseSalesCustomContext },
  data: () => ({ keyword: '', specialOnly: false, rows: [], selected: [], page: 1, perPage: 10, total: 0, loading: false, error: '', revision: 0 }),
  computed: {
    selectedIds() { return new Set(this.selected.map(row => row.fulfillment_id)) }
  },
  created() { this.load() },
  beforeDestroy() { this.revision++ },
  methods: {
    async load() {
      const revision = ++this.revision
      this.loading = true; this.error = ''
      try {
        const { data } = await listPurchaseSalesDemands({ keyword: this.keyword.trim(), special_custom_only: this.specialOnly ? 1 : 0, page: this.page, per_page: this.perPage })
        if (revision !== this.revision) return
        this.total = Number(data.total || 0)
        // 末页最后一行转完后，按新总数直接回到有效页，保留原筛选和页大小。
        const lastPage = Math.max(1, Math.ceil(this.total / this.perPage))
        if (this.page > lastPage) {
          this.page = lastPage
          if (this.total > 0) return this.load()
        }
        this.rows = data.data || []
        if (!this.$can('purchase.request.create')) this.selected = []
      } catch (error) {
        if (revision !== this.revision) return
        this.rows = []
        this.total = 0
        if ([401, 403].includes(error.response?.status)) this.selected = []
        this.error = error.userMessage || '销售外购需求加载失败'
      } finally { if (revision === this.revision) this.loading = false }
    },
    search() { this.page = 1; this.load() },
    reset() { this.keyword = ''; this.specialOnly = false; this.selected = []; this.perPage = 10; this.search() },
    changePage(page) {
      if (page === this.page) return
      this.page = page
      this.load()
    },
    changeSize(size) { this.perPage = size; this.search() },
    canRequest(row) {
      return !!row.item && Number(row.pending_base_qty) > 0 && row.item.management_scope === 'factory'
    },
    otherOrder(row) {
      return this.selected.length > 0 && this.selected[0].sales_order_id !== row.sales_order_id
    },
    toggleDemand(row, checked) {
      if (!checked) {
        this.selected = this.selected.filter(item => item.fulfillment_id !== row.fulfillment_id)
        return
      }
      if (!this.canRequest(row) || this.otherOrder(row) || this.selectedIds.has(row.fulfillment_id)) return
      const { fulfillment_id, sales_order_id, sales_order_no } = row
      this.selected.push({ fulfillment_id, sales_order_id, sales_order_no })
    },
    mergeRequest() {
      if (!this.selected.length || this.loading || this.error || !this.$can('purchase.request.create')) return
      const ids = this.selected.map(row => row.fulfillment_id).join(',')
      this.$router.push({ path: '/purchase/requests/create', query: { sales_demand_ids: ids } }, () => { this.selected = [] })
    },
    createRequest(row) {
      if (this.loading || this.error || !this.$can('purchase.request.create') || !this.canRequest(row)) return
      this.$router.push({ path: '/purchase/requests/create', query: { sales_demand_id: String(row.fulfillment_id) } })
    }
  }
}
</script>

<style scoped>
.purchase-sales-demands {
  box-sizing: border-box;
  min-width: 0;
}
.purchase-sales-demands ::v-deep .el-loading-spinner .path {
  stroke: #008b4b;
}
.purchase-sales-demands__filters {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 12px;
  padding: 16px;
  background: #fff;
  border-radius: 8px;
  box-sizing: border-box;
}
.purchase-sales-demands__filters .el-input {
  flex: 1 1 240px;
  min-width: 0;
}
.purchase-sales-demands__batch,
.purchase-sales-demands__actions {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  min-width: 0;
  gap: 10px;
  box-sizing: border-box;
}
.purchase-sales-demands__batch {
  margin-top: 12px;
  color: #475569;
  font-size: 13px;
}
.purchase-sales-demands__batch > span {
  margin-right: auto;
  overflow-wrap: anywhere;
}
.purchase-sales-demands__actions .el-checkbox {
  margin-right: 0;
}
.purchase-sales-demands__filters .el-button + .el-button,
.purchase-sales-demands__batch .el-button + .el-button {
  margin-left: 0;
}
.purchase-sales-demands ::v-deep .el-pagination {
  display: flex;
  justify-content: flex-end;
  flex-wrap: wrap;
  gap: 6px;
  padding: 12px 0;
}
.purchase-sales-demands ::v-deep .el-pagination.is-background .el-pager li:not(.disabled).active {
  background: #008b4b;
}
.purchase-sales-demands ::v-deep .el-checkbox__input.is-checked .el-checkbox__inner {
  background: #008b4b;
  border-color: #008b4b;
}
.purchase-sales-demands ::v-deep .el-checkbox__input.is-checked + .el-checkbox__label {
  color: #008b4b;
}
.purchase-sales-demands ::v-deep .el-input__inner:focus,
.purchase-sales-demands ::v-deep .el-select .el-input.is-focus .el-input__inner,
.purchase-sales-demands ::v-deep .el-checkbox__inner:hover,
.purchase-sales-demands ::v-deep .el-checkbox__input.is-focus .el-checkbox__inner {
  border-color: #008b4b;
}
</style>
